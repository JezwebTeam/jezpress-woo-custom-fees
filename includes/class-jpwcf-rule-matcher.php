<?php
/**
 * Rule matcher
 *
 * Decides which rules apply to one product for one origin/destination pair:
 * country match (with the `EU` pseudo-code), product match (all, category,
 * HS code, or both), ordering by priority then specificity, and the stacking
 * modes. Ported from Customs Fees for WooCommerce 1.3.5 behaviour for behaviour,
 * so an imported rule set produces the same fees.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rule matcher class
 *
 * @since 1.0.0
 */
final class JPWCF_Rule_Matcher {

	/**
	 * EU member states, for the `EU` pseudo-country.
	 *
	 * @var array<int, string>
	 */
	public const EU_COUNTRIES = array(
		'AT',
		'BE',
		'BG',
		'HR',
		'CY',
		'CZ',
		'DK',
		'EE',
		'FI',
		'FR',
		'DE',
		'GR',
		'HU',
		'IE',
		'IT',
		'LV',
		'LT',
		'LU',
		'MT',
		'NL',
		'PL',
		'PT',
		'RO',
		'SK',
		'SI',
		'ES',
		'SE',
	);

	/**
	 * Rule ids that matched but were removed by stacking in the last call.
	 *
	 * @var array<int, string>
	 */
	private array $last_stacking_dropped = array();

	/**
	 * Rules matching a product, sorted and stacked.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product                       $product      Product (or variation).
	 * @param string                           $from_country Origin country.
	 * @param string                           $to_country   Destination country.
	 * @param array<int, array<string, mixed>> $rules        All rules.
	 * @param string                           $hs_code      The product's HS code ('' when none).
	 * @return array<int, array<string, mixed>>
	 */
	public function find_matching_rules( WC_Product $product, string $from_country, string $to_country, array $rules, string $hs_code ): array {
		$matching = array();

		foreach ( $rules as $key => $rule ) {
			if ( $this->does_rule_match( $rule, $product, $from_country, $to_country, $hs_code ) ) {
				if ( empty( $rule['rule_id'] ) ) {
					$rule['rule_id'] = (string) $key;
				}
				$matching[] = $rule;
			}
		}

		usort( $matching, array( $this, 'sort_by_priority' ) );

		$final = self::apply_stacking_modes( $matching );
		$this->record_stacking_dropped( $matching, $final );

		return $final;
	}

	/**
	 * Rule ids dropped by stacking during the last find_matching_rules() call.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, string>
	 */
	public function get_last_stacking_dropped(): array {
		return $this->last_stacking_dropped;
	}

	/**
	 * Does one rule apply?
	 *
	 * @param array<string, mixed> $rule         Rule.
	 * @param WC_Product           $product      Product.
	 * @param string               $from_country Origin.
	 * @param string               $to_country   Destination.
	 * @param string               $hs_code      Product HS code.
	 * @return bool
	 */
	private function does_rule_match( array $rule, WC_Product $product, string $from_country, string $to_country, string $hs_code ): bool {
		if ( ! self::country_matches( (string) ( $rule['from_country'] ?? '' ), $from_country )
			|| ! self::country_matches( (string) ( $rule['to_country'] ?? '' ), $to_country ) ) {
			return false;
		}

		switch ( $rule['match_type'] ?? 'all' ) {
			case 'all':
				return true;
			case 'category':
				return $this->category_matches( $rule, $product );
			case 'hs_code':
				return self::hs_matches( (string) ( $rule['hs_code_pattern'] ?? '' ), $hs_code );
			case 'combined':
				return $this->category_matches( $rule, $product )
					&& self::hs_matches( (string) ( $rule['hs_code_pattern'] ?? '' ), $hs_code );
			default:
				return false;
		}
	}

	/**
	 * Country match: '' is any, `EU` is any member state, otherwise exact.
	 *
	 * @param string $rule_country Rule side.
	 * @param string $country      Actual country.
	 * @return bool
	 */
	private static function country_matches( string $rule_country, string $country ): bool {
		if ( '' === $rule_country ) {
			return true;
		}
		if ( 'EU' === $rule_country ) {
			return in_array( $country, self::EU_COUNTRIES, true );
		}
		return $rule_country === $country;
	}

	/**
	 * Category match, ancestors included. Variations use their parent's terms.
	 * A rule with no categories places no restriction.
	 *
	 * @param array<string, mixed> $rule    Rule.
	 * @param WC_Product           $product Product.
	 * @return bool
	 */
	private function category_matches( array $rule, WC_Product $product ): bool {
		$wanted = isset( $rule['category_ids'] ) && is_array( $rule['category_ids'] ) ? array_map( 'intval', $rule['category_ids'] ) : array();
		if ( empty( $wanted ) ) {
			return true;
		}

		$product_id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$terms      = get_the_terms( $product_id, 'product_cat' );
		$have       = array();

		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$have[] = (int) $term->term_id;
				foreach ( get_ancestors( (int) $term->term_id, 'product_cat' ) as $ancestor ) {
					$have[] = (int) $ancestor;
				}
			}
		}

		return ! empty( array_intersect( $have, $wanted ) );
	}

	/**
	 * HS code match. Empty pattern places no restriction; a product with no HS
	 * code never matches a pattern. Comma-separated alternatives; `*` wildcard;
	 * without a wildcard the pattern also matches as a prefix.
	 *
	 * @since 1.0.0
	 *
	 * @param string $pattern Pattern.
	 * @param string $hs_code Product HS code.
	 * @return bool
	 */
	public static function hs_matches( string $pattern, string $hs_code ): bool {
		if ( '' === $pattern ) {
			return true;
		}
		if ( '' === $hs_code ) {
			return false;
		}

		foreach ( array_map( 'trim', explode( ',', $pattern ) ) as $single ) {
			if ( '' !== $single && self::hs_single_matches( $single, $hs_code ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * One HS pattern against one code.
	 *
	 * @param string $pattern Pattern.
	 * @param string $hs_code Code.
	 * @return bool
	 */
	private static function hs_single_matches( string $pattern, string $hs_code ): bool {
		if ( false !== strpos( $pattern, '*' ) ) {
			$regex = str_replace( '\*', '.*', preg_quote( $pattern, '/' ) );
			return (bool) preg_match( '/^' . $regex . '/i', $hs_code );
		}

		return $hs_code === $pattern || 0 === strpos( $hs_code, $pattern );
	}

	/**
	 * Higher priority first; on a tie, more specific first.
	 *
	 * @param array<string, mixed> $a Rule.
	 * @param array<string, mixed> $b Rule.
	 * @return int
	 */
	private function sort_by_priority( array $a, array $b ): int {
		$priority_a = (int) ( $a['priority'] ?? 0 );
		$priority_b = (int) ( $b['priority'] ?? 0 );

		if ( $priority_a === $priority_b ) {
			return self::specificity( $b ) - self::specificity( $a );
		}

		return $priority_b - $priority_a;
	}

	/**
	 * Specificity score, as the original computed it.
	 *
	 * @param array<string, mixed> $rule Rule.
	 * @return int
	 */
	private static function specificity( array $rule ): int {
		$score   = 0;
		$pattern = (string) ( $rule['hs_code_pattern'] ?? '' );

		if ( '' !== $pattern ) {
			if ( false !== strpos( $pattern, ',' ) ) {
				$patterns = array_map( 'trim', explode( ',', $pattern ) );
				$score   += 80 + ( count( $patterns ) * 5 );
				foreach ( $patterns as $single ) {
					$star   = strpos( $single, '*' );
					$score += ( false === $star ) ? 10 : $star * 2;
				}
			} elseif ( false === strpos( $pattern, '*' ) ) {
				$score += 100;
			} else {
				$score += 50 + ( (int) strpos( $pattern, '*' ) * 5 );
			}
		}

		if ( ! empty( $rule['category_ids'] ) ) {
			$score += 25;
		}

		// Country part. The original read raw fields: +10 for a non-empty
		// `to_country`, +5 for a non-empty `from_country` or legacy `country`. Its
		// editor always saved `country` = `to_country`, so for every rule saved
		// there that is "+10 if to, +5 if from or to". Rules it stored in another
		// shape (a preset applied but never re-saved, a pre-1.1.4 rule) keep their
		// original score in `legacy_spec`, set at import, so ties break the same.
		if ( isset( $rule['legacy_spec'] ) ) {
			return $score + (int) $rule['legacy_spec'];
		}

		$has_to   = '' !== (string) ( $rule['to_country'] ?? '' );
		$has_from = '' !== (string) ( $rule['from_country'] ?? '' );

		if ( $has_to ) {
			$score += 10;
		}
		if ( $has_from || $has_to ) {
			$score += 5;
		}

		return $score;
	}

	/**
	 * Stacking: `exclusive` returns only itself; `override` replaces everything
	 * before it but lets later rules add; `add` appends.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array<string, mixed>> $rules Sorted rules.
	 * @return array<int, array<string, mixed>>
	 */
	public static function apply_stacking_modes( array $rules ): array {
		$final = array();

		foreach ( $rules as $rule ) {
			$mode = $rule['stacking_mode'] ?? 'add';

			if ( 'exclusive' === $mode ) {
				return array( $rule );
			}

			if ( 'override' === $mode ) {
				$final = array( $rule );
			} else {
				$final[] = $rule;
			}
		}

		return $final;
	}

	/**
	 * Record the matched-but-dropped rule ids.
	 *
	 * @param array<int, array<string, mixed>> $matched   Before stacking.
	 * @param array<int, array<string, mixed>> $survivors After stacking.
	 */
	private function record_stacking_dropped( array $matched, array $survivors ): void {
		$surviving = array();
		foreach ( $survivors as $rule ) {
			$surviving[ (string) ( $rule['rule_id'] ?? '' ) ] = true;
		}

		$dropped = array();
		foreach ( $matched as $rule ) {
			$id = (string) ( $rule['rule_id'] ?? '' );
			if ( '' !== $id && ! isset( $surviving[ $id ] ) ) {
				$dropped[ $id ] = true;
			}
		}

		$this->last_stacking_dropped = array_keys( $dropped );
	}

	/**
	 * Labels of general rules whose `base_includes` dependency is provably
	 * removed by a higher-priority override/exclusive rule for the same
	 * destination and an overlapping origin. Save-time check for the notice.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array<string, mixed>> $rules Rules.
	 * @return array<int, string>
	 */
	public static function detect_broken_dependencies( array $rules ): array {
		$matcher        = new self();
		$by_destination = array();

		foreach ( $rules as $key => $rule ) {
			if ( 'all' !== ( $rule['match_type'] ?? 'all' ) ) {
				continue;
			}
			$dest = (string) ( $rule['to_country'] ?? '' );
			if ( '' === $dest ) {
				continue;
			}
			if ( empty( $rule['rule_id'] ) ) {
				$rule['rule_id'] = (string) $key;
			}
			$by_destination[ $dest ][] = $rule;
		}

		$broken = array();

		foreach ( $by_destination as $group ) {
			$any_origin = array();
			$by_origin  = array();
			foreach ( $group as $rule ) {
				$from = (string) ( $rule['from_country'] ?? '' );
				if ( '' === $from ) {
					$any_origin[] = $rule;
				} else {
					$by_origin[ $from ][] = $rule;
				}
			}

			$sets = array();
			if ( empty( $by_origin ) ) {
				$sets[] = $any_origin;
			} else {
				foreach ( $by_origin as $origin_rules ) {
					$sets[] = array_merge( $any_origin, $origin_rules );
				}
			}

			foreach ( $sets as $set ) {
				foreach ( $matcher->broken_in_set( $set ) as $label ) {
					$broken[] = $label;
				}
			}
		}

		return array_values( array_unique( $broken ) );
	}

	/**
	 * Surviving rules in one co-occurring set whose dependency stacking removed.
	 *
	 * @param array<int, array<string, mixed>> $set Rules.
	 * @return array<int, string>
	 */
	private function broken_in_set( array $set ): array {
		if ( count( $set ) < 2 ) {
			return array();
		}

		usort( $set, array( $this, 'sort_by_priority' ) );
		$survivors = self::apply_stacking_modes( $set );

		$surviving = array();
		foreach ( $survivors as $rule ) {
			$surviving[ (string) $rule['rule_id'] ] = true;
		}

		$dropped = array();
		foreach ( $set as $rule ) {
			if ( ! isset( $surviving[ (string) $rule['rule_id'] ] ) ) {
				$dropped[ (string) $rule['rule_id'] ] = true;
			}
		}

		if ( empty( $dropped ) ) {
			return array();
		}

		$found = array();
		foreach ( $survivors as $rule ) {
			foreach ( (array) ( $rule['base_includes'] ?? array() ) as $dep ) {
				if ( isset( $dropped[ (string) $dep ] ) ) {
					$found[] = '' !== (string) ( $rule['label'] ?? '' ) ? (string) $rule['label'] : (string) $rule['rule_id'];
					break;
				}
			}
		}

		return $found;
	}

	/**
	 * Order-independent signature of a set of labels (notice dismissal key).
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string> $labels Labels.
	 * @return string
	 */
	public static function signature( array $labels ): string {
		$labels = array_map( 'strval', $labels );
		if ( empty( $labels ) ) {
			return '';
		}
		sort( $labels );
		return md5( implode( '|', $labels ) );
	}
}
