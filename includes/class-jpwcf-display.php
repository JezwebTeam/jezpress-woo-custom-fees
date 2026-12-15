<?php
/**
 * Customer-facing display: cart, checkout, order pages and emails
 *
 * - Cart/checkout (classic): the fee amount cell shows the per-rule breakdown.
 * - Order totals (thank-you, My Account, emails): the fee row shows the breakdown.
 * - Order item names: HS code and origin under each product (order pages, emails).
 * - Order received and emails: the "Customs & Import Information" box.
 * - Admin emails: a fee summary.
 *
 * Orders placed under Customs Fees for WooCommerce keep their breakdown: it is
 * read from the legacy order meta when ours is absent.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Display class
 *
 * @since 1.0.0
 */
final class JPWCF_Display {

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_filter( 'woocommerce_cart_totals_fee_html', array( $this, 'cart_fee_html' ), 10, 2 );
		add_filter( 'woocommerce_get_order_item_totals', array( $this, 'order_item_totals' ), 20, 2 );
		add_filter( 'woocommerce_order_item_name', array( $this, 'order_item_name' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_customer_details', array( $this, 'order_info_box' ), 10, 1 );
		add_action( 'woocommerce_email_after_order_table', array( $this, 'email_info_box' ), 10, 3 );
		add_action( 'woocommerce_email_order_meta', array( $this, 'admin_email_summary' ), 10, 3 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Cart/checkout fee cell: breakdown instead of the plain total.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $html Fee HTML.
	 * @param mixed $fee  Cart fee object.
	 * @return mixed
	 */
	public function cart_fee_html( $html, $fee ) {
		if ( ! is_object( $fee ) || ! isset( $fee->name ) || ! JPWCF_Cart::is_our_fee_name( (string) $fee->name ) ) {
			return $html;
		}

		$rows = JPWCF_Cart::session_breakdown();
		if ( empty( $rows ) ) {
			return $html;
		}

		$out = jpwcf_get_template(
			'cart-fee-breakdown.php',
			array(
				'breakdown'  => $rows,
				'price_args' => array(),
				'context'    => 'cart',
			)
		);

		return '' !== $out ? $out : $html;
	}

	/**
	 * Order totals: show the breakdown in our fee row.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $totals Totals rows.
	 * @param mixed $order  Order.
	 * @return mixed
	 */
	public function order_item_totals( $totals, $order ) {
		if ( ! is_array( $totals ) || ! $order instanceof WC_Order ) {
			return $totals;
		}

		$rows = null;

		foreach ( $totals as $key => $total ) {
			if ( ! is_array( $total ) || ! isset( $total['label'] ) || ! JPWCF_Cart::is_our_fee_name( (string) $total['label'] ) ) {
				continue;
			}

			if ( null === $rows ) {
				$rows = JPWCF_Cart::order_breakdown( $order );
			}
			if ( empty( $rows ) ) {
				return $totals;
			}

			$price_args = array( 'currency' => $order->get_currency() );

			if ( self::in_email() ) {
				$value = '<table cellspacing="0" cellpadding="0" style="width: 100%; border: none;">';
				foreach ( $rows as $row ) {
					$value .= '<tr>';
					$value .= '<td style="padding: 2px 0; border: none; text-align: left;">' . esc_html( $row['label'] ) . ':</td>';
					$value .= '<td style="padding: 2px 0 2px 10px; border: none; text-align: right;"><strong>' . wp_kses_post( wc_price( $row['amount'], $price_args ) ) . '</strong></td>';
					$value .= '</tr>';
				}
				$value .= '</table>';
			} else {
				$value = jpwcf_get_template(
					'cart-fee-breakdown.php',
					array(
						'breakdown'  => $rows,
						'price_args' => $price_args,
						'context'    => 'order',
					)
				);
			}

			if ( '' !== $value ) {
				$totals[ $key ]['value'] = $value;
			}
		}

		return $totals;
	}

	/**
	 * HS code and origin under each product: compact in emails, one line each on
	 * the order-received and view-order pages.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $name Item name HTML.
	 * @param mixed $item Order item.
	 * @return mixed
	 */
	public function order_item_name( $name, $item ) {
		if ( ! is_string( $name ) || ! $item instanceof WC_Order_Item_Product ) {
			return $name;
		}

		$in_email = self::in_email();
		if ( ! $in_email && ( is_admin() || ! ( is_order_received_page() || is_wc_endpoint_url( 'view-order' ) ) ) ) {
			return $name;
		}

		$product = $item->get_product();
		if ( ! $product instanceof WC_Product ) {
			return $name;
		}

		$data = JPWCF_Product_Data::get_customs_data( $product );

		if ( $in_email ) {
			/**
			 * Show the HS code in order emails.
			 *
			 * @since 1.0.0
			 *
			 * @param bool                  $show    Default true.
			 * @param WC_Order_Item_Product $item    Item.
			 * @param WC_Product            $product Product.
			 */
			$hs_code = jpwcf_apply_filters( 'show_hs_code_in_email', 'cfwc_show_hs_code_in_email', true, $item, $product ) ? $data['hs_code'] : '';

			/**
			 * Show the country of origin in order emails.
			 *
			 * @since 1.0.0
			 *
			 * @param bool                  $show    Default true.
			 * @param WC_Order_Item_Product $item    Item.
			 * @param WC_Product            $product Product.
			 */
			$origin = jpwcf_apply_filters( 'show_origin_in_email', 'cfwc_show_origin_in_email', true, $item, $product ) ? $data['origin'] : '';

			$parts = array();
			if ( '' !== $hs_code ) {
				$parts[] = esc_html__( 'HS Code', 'jezpress-woo-custom-fees' ) . ': ' . esc_html( $hs_code );
			}
			if ( '' !== $origin ) {
				$parts[] = esc_html__( 'Origin', 'jezpress-woo-custom-fees' ) . ': ' . esc_html( substr( $origin, 0, 2 ) );
			}

			if ( ! empty( $parts ) ) {
				$name .= '<br><small style="color: #666; font-size: 0.9em;">' . implode( ' | ', $parts ) . '</small>';
			}

			return $name;
		}

		if ( '' !== $data['hs_code'] ) {
			$name .= '<br><small class="jpwcf-order-customs cfwc-order-customs">' . esc_html__( 'HS Code:', 'jezpress-woo-custom-fees' ) . ' ' . esc_html( $data['hs_code'] ) . '</small>';
		}
		if ( '' !== $data['origin'] ) {
			$countries = WC()->countries->get_countries();
			$name     .= '<br><small class="jpwcf-order-customs cfwc-order-customs">' . esc_html__( 'Origin:', 'jezpress-woo-custom-fees' ) . ' ' . esc_html( $countries[ $data['origin'] ] ?? $data['origin'] ) . '</small>';
		}

		return $name;
	}

	/**
	 * Info box on the order-received / view-order page.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $order Order or id.
	 */
	public function order_info_box( $order ): void {
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( (int) $order );
		}
		if ( ! $order instanceof WC_Order || self::customs_total( $order ) <= 0 ) {
			return;
		}

		echo jpwcf_get_template( 'order-customs-info.php', array( 'order' => $order ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Template escapes its own output.
	}

	/**
	 * Info box in order emails (HTML and plain text).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $order         Order.
	 * @param mixed $sent_to_admin Admin email (unused).
	 * @param mixed $plain_text    Plain-text email.
	 */
	public function email_info_box( $order, $sent_to_admin = false, $plain_text = false ): void {
		unset( $sent_to_admin );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$total = self::customs_total( $order );
		if ( $total <= 0 ) {
			return;
		}

		$amount = wc_price( $total, array( 'currency' => $order->get_currency() ) );

		if ( $plain_text ) {
			echo "\n========================================\n";
			echo esc_html__( 'Customs & Import Information', 'jezpress-woo-custom-fees' ) . "\n";
			echo "========================================\n";
			echo esc_html__( 'Estimated import duties and taxes based on destination country.', 'jezpress-woo-custom-fees' ) . "\n\n";
			echo esc_html__( 'Total customs fees:', 'jezpress-woo-custom-fees' ) . ' ' . esc_html( html_entity_decode( wp_strip_all_tags( $amount ) ) ) . "\n\n";
			echo esc_html__( 'These are estimated fees based on current rates. Actual fees may vary depending on customs regulations and carrier handling charges.', 'jezpress-woo-custom-fees' ) . "\n\n";
			return;
		}

		echo '<table cellspacing="0" cellpadding="0" style="width: 100%; margin: 30px 0;">';
		echo '<tr><td style="background-color: #e8f4f8; border-left: 4px solid #0073aa; padding: 20px;">';
		echo '<h3 style="margin: 0 0 10px; color: #0073aa; font-size: 16px;">' . esc_html__( 'Customs & Import Information', 'jezpress-woo-custom-fees' ) . '</h3>';
		echo '<p style="margin: 0 0 10px; color: #666; font-size: 14px;">' . esc_html__( 'Estimated import duties and taxes based on destination country.', 'jezpress-woo-custom-fees' ) . '</p>';
		echo '<p style="margin: 0 0 10px; color: #333; font-size: 14px;"><strong>' . esc_html__( 'Total customs fees:', 'jezpress-woo-custom-fees' ) . '</strong> ' . wp_kses_post( $amount ) . '</p>';
		echo '<p style="margin: 0; color: #999; font-size: 12px; font-style: italic;">' . esc_html__( 'These are estimated fees based on current rates. Actual fees may vary depending on customs regulations and carrier handling charges.', 'jezpress-woo-custom-fees' ) . '</p>';
		echo '</td></tr></table>';
	}

	/**
	 * Fee summary in admin emails. Matches customs/import/duty fee names, as
	 * the original did.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $order         Order.
	 * @param mixed $sent_to_admin Admin email.
	 * @param mixed $plain_text    Plain-text email.
	 */
	public function admin_email_summary( $order, $sent_to_admin = false, $plain_text = false ): void {
		if ( ! $sent_to_admin || ! $order instanceof WC_Order ) {
			return;
		}

		$total   = 0.0;
		$details = array();

		foreach ( $order->get_fees() as $fee ) {
			$lower = strtolower( $fee->get_name() );
			if ( false !== strpos( $lower, 'customs' ) || false !== strpos( $lower, 'import' ) || false !== strpos( $lower, 'duty' ) ) {
				$total    += (float) $fee->get_total();
				$details[] = array(
					'name'   => $fee->get_name(),
					'amount' => (float) $fee->get_total(),
				);
			}
		}

		if ( $total <= 0 ) {
			return;
		}

		$args = array( 'currency' => $order->get_currency() );

		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Customs Fees Applied:', 'jezpress-woo-custom-fees' ) . ' ' . esc_html( html_entity_decode( wp_strip_all_tags( wc_price( $total, $args ) ) ) ) . "\n";
			foreach ( $details as $detail ) {
				echo '- ' . esc_html( $detail['name'] ) . ': ' . esc_html( html_entity_decode( wp_strip_all_tags( wc_price( $detail['amount'], $args ) ) ) ) . "\n";
			}
			return;
		}

		echo '<div style="margin: 15px 0; padding: 10px; background: #f9f9f9; border-left: 3px solid #007cba;">';
		echo '<p style="margin: 0 0 10px;"><strong>' . esc_html__( 'Customs Fees Applied:', 'jezpress-woo-custom-fees' ) . '</strong> ' . wp_kses_post( wc_price( $total, $args ) ) . '</p>';
		if ( count( $details ) > 1 ) {
			echo '<ul style="margin: 0; padding-left: 20px; font-size: 14px;">';
			foreach ( $details as $detail ) {
				echo '<li>' . esc_html( $detail['name'] ) . ': ' . wp_kses_post( wc_price( $detail['amount'], $args ) ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Front-end stylesheet on WooCommerce pages.
	 *
	 * @since 1.0.0
	 */
	public function enqueue_assets(): void {
		if ( ! ( is_cart() || is_checkout() || is_account_page() || is_woocommerce() || is_order_received_page() ) ) {
			return;
		}

		wp_enqueue_style( 'jpwcf-frontend', JPWCF_PLUGIN_URL . 'assets/css/jpwcf-frontend.css', array(), JPWCF_VERSION );
	}

	/**
	 * Total of our fee lines on an order.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Order $order Order.
	 * @return float
	 */
	public static function customs_total( WC_Order $order ): float {
		$total = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			if ( JPWCF_Cart::is_our_fee_name( $fee->get_name() ) ) {
				$total += (float) $fee->get_total();
			}
		}
		return $total;
	}

	/**
	 * Is an email being rendered?
	 *
	 * @return bool
	 */
	private static function in_email(): bool {
		return did_action( 'woocommerce_email_header' ) > 0;
	}
}
