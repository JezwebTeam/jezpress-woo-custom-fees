<?php
/**
 * Order admin: the "Customs & Import Fees" meta box and HS code / origin rows
 * under each order item. HPOS and legacy order screens alike.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Order admin class
 *
 * @since 1.0.0
 */
final class JPWCF_Order_Admin {

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'woocommerce_before_order_itemmeta', array( $this, 'item_customs_meta' ), 10, 3 );
	}

	/**
	 * Register the meta box on the order screen (HPOS or posts).
	 *
	 * @since 1.0.0
	 */
	public function add_meta_box(): void {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';

		add_meta_box(
			'jpwcf_order_customs_fees',
			__( 'Customs & Import Fees', 'jezpress-woo-custom-fees' ),
			array( $this, 'render_meta_box' ),
			$screen,
			'side',
			'default'
		);
	}

	/**
	 * Meta box content.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $post_or_order Post (legacy screen) or order (HPOS).
	 */
	public function render_meta_box( $post_or_order ): void {
		$order = $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$args  = array( 'currency' => $order->get_currency() );
		$total = 0.0;
		$found = false;

		foreach ( $order->get_fees() as $fee ) {
			$lower = strtolower( $fee->get_name() );
			if ( JPWCF_Cart::is_our_fee_name( $fee->get_name() ) || false !== strpos( $lower, 'customs' ) || false !== strpos( $lower, 'import' ) || false !== strpos( $lower, 'duty' ) ) {
				$total += (float) $fee->get_total();
				$found  = true;
			}
		}

		if ( $found ) {
			$rows = JPWCF_Cart::order_breakdown( $order );
			if ( ! empty( $rows ) ) {
				echo '<strong>' . esc_html__( 'Fees Breakdown:', 'jezpress-woo-custom-fees' ) . '</strong>';
				echo '<ul class="jpwcf-fees-breakdown-list">';
				foreach ( $rows as $row ) {
					echo '<li>' . esc_html( $row['label'] ) . ': <strong>' . wp_kses_post( wc_price( $row['amount'], $args ) ) . '</strong></li>';
				}
				echo '</ul><hr class="jpwcf-fees-divider">';
				echo '<p><strong>' . esc_html__( 'Total:', 'jezpress-woo-custom-fees' ) . '</strong> ' . wp_kses_post( wc_price( $total, $args ) ) . '</p>';
			} else {
				echo '<p><strong>' . esc_html__( 'Total Customs Fees:', 'jezpress-woo-custom-fees' ) . '</strong> ' . wp_kses_post( wc_price( $total, $args ) ) . '</p>';
			}
			echo '<p class="description">' . esc_html__( 'These fees were calculated based on the destination country and cart value.', 'jezpress-woo-custom-fees' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'No customs fees applied to this order.', 'jezpress-woo-custom-fees' ) . '</p>';
		}

		$lines = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			$data = JPWCF_Product_Data::get_customs_data( $product );
			if ( '' === $data['hs_code'] && '' === $data['origin'] ) {
				continue;
			}

			$parts = array();
			if ( '' !== $data['hs_code'] ) {
				$parts[] = esc_html__( 'HS Code:', 'jezpress-woo-custom-fees' ) . ' ' . esc_html( $data['hs_code'] );
			}
			if ( '' !== $data['origin'] ) {
				$parts[] = esc_html__( 'Origin:', 'jezpress-woo-custom-fees' ) . ' ' . esc_html( $data['origin'] );
			}
			$lines[] = '<li><strong>' . esc_html( $item->get_name() ) . '</strong><br>' . implode( ' | ', $parts ) . '</li>';
		}

		if ( ! empty( $lines ) ) {
			echo '<hr class="jpwcf-section-divider">';
			echo '<p><strong>' . esc_html__( 'Product Customs Information:', 'jezpress-woo-custom-fees' ) . '</strong></p>';
			echo '<ul class="jpwcf-product-customs-list">' . implode( '', $lines ) . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each part escaped above.
		}
	}

	/**
	 * HS code / origin rows under an order item, like SKU.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $item_id Item id (unused).
	 * @param mixed $item    Item.
	 * @param mixed $product Product.
	 */
	public function item_customs_meta( $item_id, $item, $product ): void {
		unset( $item_id );

		if ( ! $item instanceof WC_Order_Item_Product ) {
			return;
		}
		if ( ! $product instanceof WC_Product ) {
			$product = $item->get_product();
		}
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$data = JPWCF_Product_Data::get_customs_data( $product );
		if ( '' === $data['hs_code'] && '' === $data['origin'] ) {
			return;
		}

		echo '<div class="jpwcf-order-item-meta"><table cellspacing="0" class="display_meta">';
		if ( '' !== $data['hs_code'] ) {
			echo '<tr><th>' . esc_html__( 'HS Code:', 'jezpress-woo-custom-fees' ) . '</th><td><p>' . esc_html( $data['hs_code'] ) . '</p></td></tr>';
		}
		if ( '' !== $data['origin'] ) {
			echo '<tr><th>' . esc_html__( 'Origin:', 'jezpress-woo-custom-fees' ) . '</th><td><p>' . esc_html( $data['origin'] ) . '</p></td></tr>';
		}
		echo '</table></div>';
	}
}
