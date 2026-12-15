<?php
/**
 * Fee calculator
 *
 * Works out the customs fees for a cart, one product line at a time:
 *
 * 1. Skip virtual lines and lines that need no shipping.
 * 2. Resolve the line's origin (variation → parent → default origin).
 * 3. Find the matching rules (JPWCF_Rule_Matcher) for origin → destination.
 * 4. Compute each rule's fee on its customs value (FOB, CIF, CIF + insurance),
 *    resolving `base_includes` dependencies in rounds so a rule can compound on
 *    another rule's fee (e.g. import GST on value + duty). Cycles and missing
 *    dependencies fall back to the rule's own base so checkout always works.
 * 5. Group the results by label for the breakdown (`Label (10%) x 2`).
 *
 * Ported from Customs Fees for WooCommerce 1.3.5 so imported rules produce the
 * same amounts and the same breakdown labels.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calculator class
 *
 * @since 1.0.0
 */
final class JPWCF_Calculator {

	/**
	 * Transient holding the labels of rules caught in a dependency cycle.
	 *
	 * @var string
	 */
	public const CYCLE_TRANSIENT = 'jpwcf_rules_dependency_error';

	/**
	 * Logger source.
	 *
	 * @var string
	 */
	private const LOG_SOURCE = 'jezpress-woo-custom-fees';

	/**
	 * Calculate the fees for a cart.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Cart $cart Cart.
	 * @return array<int, array{label: string, amount: float, taxable: bool, tax_class: string}>
	 */
	public function calculate_fees( WC_Cart $cart ): array {
		$destination = self::customer_country();
		$rules       = JPWCF_Settings::get_rules();

		if ( '' === $destination || empty( $rules ) ) {
			return array();
		}

		$matcher            = new JPWCF_Rule_Matcher();
		$use_original_price = 'yes' === JPWCF_Settings::value( 'use_original_price' );
		$shippable_subtotal = self::shippable_subtotal( $cart );
		$grouped            = array();

		foreach ( $cart->get_cart() as $cart_item ) {
			$product = $cart_item['data'] ?? null;
			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			if ( $product->is_virtual() || ! $product->needs_shipping() ) {
				continue;
			}

			$data       = JPWCF_Product_Data::get_customs_data( $product );
			$product_id = (int) ( ! empty( $cart_item['variation_id'] ) ? $cart_item['variation_id'] : $cart_item['product_id'] );
			$origin     = '' !== $data['origin'] ? $data['origin'] : JPWCF_Settings::default_origin_country();

			/**
			 * Filter a product's origin country.
			 *
			 * @since 1.0.0
			 *
			 * @param string     $origin     Origin country code.
			 * @param int        $product_id Product or variation id.
			 * @param WC_Product $product    Product.
			 */
			$origin = (string) jpwcf_apply_filters( 'product_origin', 'cfwc_product_origin', $origin, $product_id, $product );

			if ( '' === $origin ) {
				$this->log( sprintf( 'Skipped "%s" (#%d): no origin and no default origin.', $product->get_name(), $product_id ) );
				continue;
			}

			$matching = $matcher->find_matching_rules( $product, $origin, $destination, $rules, $data['hs_code'] );
			if ( empty( $matching ) ) {
				continue;
			}

			$line_total = (float) ( $cart_item['line_total'] ?? 0 );
			if ( $use_original_price ) {
				$regular = $product->get_regular_price();
				// As the original: a regular price of 0 (or none) keeps the line total.
				if ( ! empty( $regular ) ) {
					$line_total = (float) $regular * (float) $cart_item['quantity'];
				}
			}

			$this->warn_dropped_dependencies( $matching, $matcher->get_last_stacking_dropped() );
			$this->calculate_line( $matching, $line_total, $shippable_subtotal, $cart_item, $cart, $destination, $origin, $grouped );
		}

		$fees = self::finalise_groups( $grouped );

		/**
		 * Filter the calculated fee breakdown.
		 *
		 * @since 1.0.0
		 *
		 * @param array   $fees        Breakdown rows (label, amount, taxable, tax_class).
		 * @param string  $destination Destination country.
		 * @param WC_Cart $cart        Cart.
		 */
		$fees = jpwcf_apply_filters( 'calculated_fees', 'cfwc_calculated_fees', $fees, $destination, $cart );

		return is_array( $fees ) ? array_values( $fees ) : array();
	}

	/**
	 * Fees for one cart line, dependency rounds included.
	 *
	 * @param array<int, array<string, mixed>>    $matching           Matching rules (stacked).
	 * @param float                               $line_total         Value the fee is computed on.
	 * @param float                               $shippable_subtotal Sum of shippable line totals.
	 * @param array<string, mixed>                $cart_item          Cart item.
	 * @param WC_Cart                             $cart               Cart.
	 * @param string                              $destination        Destination.
	 * @param string                              $origin             Origin.
	 * @param array<string, array<string, mixed>> $grouped         Accumulator.
	 */
	private function calculate_line( array $matching, float $line_total, float $shippable_subtotal, array $cart_item, WC_Cart $cart, string $destination, string $origin, array &$grouped ): void {
		$by_id = array();
		foreach ( $matching as $rule ) {
			$by_id[ (string) $rule['rule_id'] ] = $rule;
		}

		$in_cycle = array();
		foreach ( array_keys( $by_id ) as $id ) {
			if ( self::has_cycle( $matching, (string) $id ) ) {
				$in_cycle[ (string) $id ] = true;
			}
		}

		$calculated = array();
		$pending    = $matching;
		$max_rounds = count( $matching ) + 1;
		$round      = 0;

		while ( ! empty( $pending ) && $round < $max_rounds ) {
			++$round;
			$progress      = false;
			$still_pending = array();

			foreach ( $pending as $rule ) {
				$rule_id = (string) $rule['rule_id'];
				$deps    = array_filter(
					(array) ( $rule['base_includes'] ?? array() ),
					static function ( $dep ) use ( $by_id ): bool {
						return isset( $by_id[ (string) $dep ] );
					}
				);

				$ready = true;
				foreach ( $deps as $dep ) {
					if ( ! isset( $calculated[ (string) $dep ] ) ) {
						$ready = false;
						break;
					}
				}

				if ( ! $ready ) {
					$still_pending[] = $rule;
					continue;
				}

				$value = $this->customs_value( $line_total, $shippable_subtotal, $cart_item, $cart, $rule );

				if ( ! isset( $in_cycle[ $rule_id ] ) ) {
					foreach ( $deps as $dep ) {
						if ( (string) $dep !== $rule_id ) {
							$value += $calculated[ (string) $dep ];
						}
					}
				}

				// Only a positive fee counts as calculated (as in the original): a
				// rule depending on a zero-fee rule never becomes ready, so it and
				// everything still pending fall to the own-base fallback below.
				// Fees depend on this - do not "fix" it without a migration.
				$fee = $this->single_fee( $rule, $value );
				if ( $fee > 0 ) {
					$calculated[ $rule_id ] = $fee;
					$this->accumulate( $grouped, $rule, $fee, $destination, $origin );
				}
				$progress = true;
			}

			$pending = $still_pending;

			if ( ! $progress ) {
				// Unresolvable (cycle or a dependency outside this line's matches):
				// compute what is left on its own base so the cart still works.
				foreach ( $pending as $rule ) {
					$value = $this->customs_value( $line_total, $shippable_subtotal, $cart_item, $cart, $rule );
					$fee   = $this->single_fee( $rule, $value );
					if ( $fee > 0 ) {
						$this->accumulate( $grouped, $rule, $fee, $destination, $origin );
					}
				}
				break;
			}
		}
	}

	/**
	 * Log a warning when a surviving rule depends on one stacking removed.
	 *
	 * @param array<int, array<string, mixed>> $matching Survivors.
	 * @param array<int, string>               $dropped  Dropped ids.
	 */
	private function warn_dropped_dependencies( array $matching, array $dropped ): void {
		if ( empty( $dropped ) ) {
			return;
		}
		$lookup = array_flip( $dropped );
		foreach ( $matching as $rule ) {
			foreach ( (array) ( $rule['base_includes'] ?? array() ) as $dep ) {
				if ( isset( $lookup[ (string) $dep ] ) ) {
					$this->log(
						sprintf(
							'Rule "%s" depends on rule "%s", which a higher-priority override/exclusive rule removed; its fee is calculated on an un-compounded base.',
							'' !== (string) ( $rule['label'] ?? '' ) ? $rule['label'] : $rule['rule_id'],
							$dep
						),
						'warning'
					);
				}
			}
		}
	}

	/**
	 * Add one fee to the by-label grouping.
	 *
	 * @param array<string, array<string, mixed>> $grouped     Accumulator.
	 * @param array<string, mixed>                $rule        Rule.
	 * @param float                               $fee         Fee.
	 * @param string                              $destination Destination.
	 * @param string                              $origin      Origin.
	 */
	private function accumulate( array &$grouped, array $rule, float $fee, string $destination, string $origin ): void {
		$base_label = $this->fee_label( $rule, $destination, $origin );
		$type       = (string) ( $rule['type'] ?? 'flat' );
		$rate       = $rule['rate'] ?? '';
		$label      = $base_label;

		if ( ! self::has_percentage( $base_label ) && 'percentage' === $type && ! empty( $rate ) ) {
			$label = sprintf( '%s (%s%%)', $base_label, self::format_rate( $rate ) );
		}

		$key = $base_label . '|' . $type . '|' . self::format_rate( $rate );

		if ( ! isset( $grouped[ $key ] ) ) {
			$grouped[ $key ] = array(
				'base_label' => $base_label,
				'label'      => $label,
				'amount'     => 0.0,
				'count'      => 0,
				'rate'       => $rate,
				'type'       => $type,
				'taxable'    => self::is_taxable( $rule ),
				'tax_class'  => self::tax_class( $rule ),
			);
		}

		$grouped[ $key ]['amount'] += $fee;
		++$grouped[ $key ]['count'];
	}

	/**
	 * Turn the grouping into breakdown rows (`x N` when several lines matched).
	 *
	 * @param array<string, array<string, mixed>> $grouped Accumulator.
	 * @return array<int, array{label: string, amount: float, taxable: bool, tax_class: string}>
	 */
	private static function finalise_groups( array $grouped ): array {
		$fees = array();

		foreach ( $grouped as $row ) {
			$label = (string) $row['label'];

			if ( $row['count'] > 1 ) {
				if ( self::has_percentage( $label ) ) {
					$label = sprintf( '%s x %d', $label, $row['count'] );
				} elseif ( 'percentage' === $row['type'] && ! empty( $row['rate'] ) ) {
					$label = sprintf( '%s (%s%%) x %d', $row['base_label'], self::format_rate( $row['rate'] ), $row['count'] );
				} else {
					$label = sprintf( '%s x %d', $row['base_label'], $row['count'] );
				}
			}

			$fees[] = array(
				'label'     => $label,
				'amount'    => (float) $row['amount'],
				'taxable'   => (bool) $row['taxable'],
				'tax_class' => (string) $row['tax_class'],
			);
		}

		return $fees;
	}

	/**
	 * Does a label already carry a "(N%)"?
	 *
	 * @param string $label Label.
	 * @return bool
	 */
	private static function has_percentage( string $label ): bool {
		return (bool) preg_match( '/\(\d+(?:\.\d+)?%\)/', $label );
	}

	/**
	 * A rate as the original printed it: `10`, `17.5`.
	 *
	 * @param mixed $rate Rate.
	 * @return string
	 */
	private static function format_rate( $rate ): string {
		if ( is_float( $rate ) && floor( $rate ) === $rate ) {
			return (string) (int) $rate;
		}
		return (string) $rate;
	}

	/**
	 * Fee for one rule on one value.
	 *
	 * @param array<string, mixed> $rule  Rule.
	 * @param float                $value Customs value.
	 * @return float
	 */
	private function single_fee( array $rule, float $value ): float {
		$fee  = 0.0;
		$type = (string) ( $rule['type'] ?? '' );

		if ( 'percentage' === $type ) {
			$rate = (float) ( $rule['rate'] ?? 0 );
			if ( $rate > 0 ) {
				$fee = ( $value * $rate ) / 100;
			}
		} elseif ( 'flat' === $type ) {
			$fee = (float) ( $rule['amount'] ?? 0 );
		}

		/**
		 * Filter one rule's fee for one cart line.
		 *
		 * @since 1.0.0
		 *
		 * @param float $fee   Fee.
		 * @param array $rule  Rule.
		 * @param float $value Customs value it was computed on.
		 */
		$fee = jpwcf_apply_filters( 'calculated_single_fee', 'cfwc_calculated_single_fee', $fee, self::filter_rule( $rule ), $value );

		return is_numeric( $fee ) ? (float) $fee : 0.0;
	}

	/**
	 * Customs value of a line for a rule (FOB / CIF / CIF + insurance).
	 *
	 * @param float                $line_total         Value the fee is computed on.
	 * @param float                $shippable_subtotal Sum of shippable line totals.
	 * @param array<string, mixed> $cart_item          Cart item.
	 * @param WC_Cart              $cart               Cart.
	 * @param array<string, mixed> $rule               Rule.
	 * @return float
	 */
	private function customs_value( float $line_total, float $shippable_subtotal, array $cart_item, WC_Cart $cart, array $rule ): float {
		$method = (string) ( $rule['valuation_method'] ?? 'inherit' );
		if ( ! in_array( $method, JPWCF_Settings::VALUATION_METHODS, true ) ) {
			$method = (string) JPWCF_Settings::value( 'valuation_method' );
		}

		if ( 'fob' === $method ) {
			return $line_total;
		}

		$value    = $line_total;
		$shipping = (float) $cart->get_shipping_total();

		if ( $shippable_subtotal > 0 && $shipping > 0 ) {
			// The original computed the share from the value being taxed (which is
			// the regular price when "original price" is on); kept for parity.
			$value += ( $line_total / $shippable_subtotal ) * $shipping;
		}

		if ( 'cif_insurance' === $method ) {
			$value += $this->insurance_value( $line_total );
		}

		/**
		 * Filter a line's customs value.
		 *
		 * @since 1.0.0
		 *
		 * @param float  $value      Customs value.
		 * @param float  $line_total Line value before freight/insurance.
		 * @param array  $cart_item  Cart item.
		 * @param string $method     Valuation method.
		 * @param array  $rule       Rule.
		 */
		$value = jpwcf_apply_filters( 'customs_value', 'cfwc_customs_value', $value, $line_total, $cart_item, $method, self::filter_rule( $rule ) );

		return is_numeric( $value ) ? (float) $value : $line_total;
	}

	/**
	 * Insurance added to the customs value under CIF + insurance.
	 *
	 * @param float $product_value Line value.
	 * @return float
	 */
	private function insurance_value( float $product_value ): float {
		$method = (string) JPWCF_Settings::value( 'insurance_method' );
		$value  = 0.0;

		if ( 'percentage' === $method ) {
			$value = ( $product_value * (float) JPWCF_Settings::value( 'insurance_percentage' ) ) / 100;
		}

		/**
		 * Filter the insurance value (lets a shipping-insurance plugin supply it).
		 *
		 * @since 1.0.0
		 *
		 * @param float  $value         Insurance value.
		 * @param float  $product_value Line value.
		 * @param string $method        Insurance method setting.
		 */
		$value = jpwcf_apply_filters( 'insurance_value', 'cfwc_insurance_value', $value, $product_value, $method );

		return is_numeric( $value ) ? (float) $value : 0.0;
	}

	/**
	 * Sum of the line totals that need shipping (CIF share denominator).
	 *
	 * @param WC_Cart $cart Cart.
	 * @return float
	 */
	private static function shippable_subtotal( WC_Cart $cart ): float {
		$total = 0.0;
		foreach ( $cart->get_cart() as $item ) {
			$product = $item['data'] ?? null;
			if ( $product instanceof WC_Product && ! $product->is_virtual() && $product->needs_shipping() ) {
				$total += (float) ( $item['line_total'] ?? 0 );
			}
		}
		return $total;
	}

	/**
	 * Breakdown label for a rule.
	 *
	 * @param array<string, mixed> $rule        Rule.
	 * @param string               $destination Destination.
	 * @param string               $origin      Origin.
	 * @return string
	 */
	private function fee_label( array $rule, string $destination, string $origin ): string {
		$label = (string) ( $rule['label'] ?? '' );

		if ( '' === $label ) {
			$countries = WC()->countries->get_countries();
			$dest_name = $countries[ $destination ] ?? $destination;

			if ( '' !== $origin && 'unknown' !== $origin ) {
				$label = sprintf(
					/* translators: 1: destination country, 2: origin country */
					__( 'Import Fees (%1$s from %2$s)', 'jezpress-woo-custom-fees' ),
					$dest_name,
					$countries[ $origin ] ?? $origin
				);
			} else {
				$label = sprintf(
					/* translators: %s: destination country */
					__( 'Customs & Import Fees (%s)', 'jezpress-woo-custom-fees' ),
					$dest_name
				);
			}
		}

		/**
		 * Filter a breakdown label.
		 *
		 * @since 1.0.0
		 *
		 * @param string $label       Label.
		 * @param array  $rule        Rule.
		 * @param string $destination Destination.
		 * @param string $origin      Origin.
		 */
		return (string) jpwcf_apply_filters( 'fee_label', 'cfwc_fee_label', $label, self::filter_rule( $rule ), $destination, $origin );
	}

	/**
	 * The rule as filters receive it: ours plus the original's raw `country` /
	 * `origin_country` fields ('' when the rule never had them, as a rule the
	 * original's editor created), so a callback written for Customs Fees for
	 * WooCommerce that reads `$rule['country']` still sees what it saw there.
	 *
	 * @param array<string, mixed> $rule Rule.
	 * @return array<string, mixed>
	 */
	private static function filter_rule( array $rule ): array {
		$legacy = isset( $rule['legacy_fields'] ) && is_array( $rule['legacy_fields'] ) ? $rule['legacy_fields'] : array();
		return $rule + array(
			'country'        => (string) ( $legacy['country'] ?? '' ),
			'origin_country' => (string) ( $legacy['origin_country'] ?? '' ),
		);
	}

	/**
	 * Is a rule's fee taxable?
	 *
	 * @param array<string, mixed> $rule Rule.
	 * @return bool
	 */
	private static function is_taxable( array $rule ): bool {
		if ( isset( $rule['taxable'] ) ) {
			return (bool) $rule['taxable'];
		}
		return (bool) jpwcf_apply_filters( 'fee_taxable_default', 'cfwc_fee_taxable_default', true, self::filter_rule( $rule ) );
	}

	/**
	 * A rule's tax class.
	 *
	 * @param array<string, mixed> $rule Rule.
	 * @return string
	 */
	private static function tax_class( array $rule ): string {
		if ( ! empty( $rule['tax_class'] ) ) {
			return (string) $rule['tax_class'];
		}
		return (string) jpwcf_apply_filters( 'fee_tax_class_default', 'cfwc_fee_tax_class_default', '', self::filter_rule( $rule ) );
	}

	/**
	 * Customer destination: shipping country, else billing country.
	 *
	 * @return string
	 */
	private static function customer_country(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
			return '';
		}
		$country = (string) WC()->customer->get_shipping_country();
		if ( '' === $country ) {
			$country = (string) WC()->customer->get_billing_country();
		}
		return $country;
	}

	/**
	 * Is a rule part of a `base_includes` cycle (does a path lead back to it)?
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array<string, mixed>> $rules    Rules.
	 * @param string                           $start_id Rule id.
	 * @return bool
	 */
	public static function has_cycle( array $rules, string $start_id ): bool {
		$map = array();
		foreach ( $rules as $rule ) {
			$id = (string) ( $rule['rule_id'] ?? '' );
			if ( '' !== $id ) {
				$map[ $id ] = (array) ( $rule['base_includes'] ?? array() );
			}
		}

		if ( ! isset( $map[ $start_id ] ) ) {
			return false;
		}

		$queue = array_values( $map[ $start_id ] );
		$seen  = array();
		$head  = 0;

		while ( isset( $queue[ $head ] ) ) {
			$current = (string) $queue[ $head++ ];
			if ( $current === $start_id ) {
				return true;
			}
			if ( isset( $seen[ $current ] ) || ! isset( $map[ $current ] ) ) {
				continue;
			}
			$seen[ $current ] = true;
			foreach ( $map[ $current ] as $dep ) {
				$queue[] = $dep;
			}
		}

		return false;
	}

	/**
	 * Labels of every rule caught in a dependency cycle.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array<string, mixed>> $rules Rules.
	 * @return array<int, string>
	 */
	public static function detect_cycle_labels( array $rules ): array {
		$labels = array();
		foreach ( $rules as $rule ) {
			$id = (string) ( $rule['rule_id'] ?? '' );
			if ( '' !== $id && self::has_cycle( $rules, $id ) ) {
				$labels[] = '' !== (string) ( $rule['label'] ?? '' ) ? (string) $rule['label'] : $id;
			}
		}
		return array_values( array_unique( $labels ) );
	}

	/**
	 * Keep the cycle-warning transient in step with the saved rules.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array<string, mixed>> $rules Rules just saved.
	 */
	public static function refresh_cycle_notice( array $rules ): void {
		$labels = self::detect_cycle_labels( $rules );
		if ( ! empty( $labels ) ) {
			set_transient( self::CYCLE_TRANSIENT, $labels, DAY_IN_SECONDS );
		} else {
			delete_transient( self::CYCLE_TRANSIENT );
		}
	}

	/**
	 * Debug log (WP_DEBUG only), to WooCommerce → Status → Logs.
	 *
	 * @param string $message Message.
	 * @param string $level   Level.
	 */
	private function log( string $message, string $level = 'debug' ): void {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->log( $level, $message, array( 'source' => self::LOG_SOURCE ) );
	}
}
