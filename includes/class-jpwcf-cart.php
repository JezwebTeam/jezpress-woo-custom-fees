<?php
/**
 * Cart fee and order persistence
 *
 * Adds the single combined "Customs & Import Fees" line to the cart (classic and
 * block checkout both go through `woocommerce_cart_calculate_fees`), keeps the
 * per-rule breakdown in the session, and copies it onto the order and the fee
 * item when the order is created.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cart class
 *
 * @since 1.0.0
 */
final class JPWCF_Cart {

	/**
	 * Untranslated fee name. Kept identical to Customs Fees for WooCommerce:
	 * accounting and shipping integrations (Xero, ShipStation) read the order's
	 * fee lines by name.
	 *
	 * @var string
	 */
	public const FEE_NAME = 'Customs & Import Fees';

	/**
	 * Session key holding the current breakdown.
	 *
	 * @var string
	 */
	public const SESSION_KEY = 'jpwcf_fees_breakdown';

	/**
	 * Order meta key for the breakdown.
	 *
	 * @var string
	 */
	public const ORDER_META = '_jpwcf_fees_breakdown';

	/**
	 * Fee item meta key for the breakdown.
	 *
	 * @var string
	 */
	public const ITEM_META = '_jpwcf_breakdown';

	/**
	 * Legacy order meta key (Customs Fees for WooCommerce).
	 *
	 * @var string
	 */
	public const LEGACY_ORDER_META = '_cfwc_fees_breakdown';

	/**
	 * Legacy fee item meta key (Customs Fees for WooCommerce).
	 *
	 * @var string
	 */
	public const LEGACY_ITEM_META = '_cfwc_breakdown';

	/**
	 * Calculator.
	 *
	 * @var JPWCF_Calculator
	 */
	private JPWCF_Calculator $calculator;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param JPWCF_Calculator $calculator Calculator.
	 */
	public function __construct( JPWCF_Calculator $calculator ) {
		$this->calculator = $calculator;
	}

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'add_fees' ), 10, 1 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_breakdown_to_order' ), 10, 1 );
		add_action( 'woocommerce_checkout_create_order_fee_item', array( $this, 'save_breakdown_to_fee_item' ), 10, 4 );
	}

	/**
	 * The fee name as shown (translated).
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function fee_name(): string {
		return __( 'Customs & Import Fees', 'jezpress-woo-custom-fees' );
	}

	/**
	 * Is a fee name (or a totals label such as "Name:") ours?
	 *
	 * @since 1.0.0
	 *
	 * @param string $name Fee name or label.
	 * @return bool
	 */
	public static function is_our_fee_name( string $name ): bool {
		$name = wp_strip_all_tags( $name );
		return false !== strpos( $name, self::FEE_NAME ) || false !== strpos( $name, self::fee_name() );
	}

	/**
	 * Add the combined fee.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $cart Cart.
	 */
	public function add_fees( $cart ): void {
		if ( ! $cart instanceof WC_Cart ) {
			return;
		}
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}

		$session = WC()->session;
		$fees    = $cart->is_empty() ? array() : $this->calculator->calculate_fees( $cart );

		if ( empty( $fees ) ) {
			if ( $session ) {
				$session->set( self::SESSION_KEY, array() );
			}
			return;
		}

		if ( $session ) {
			$session->set( self::SESSION_KEY, $fees );
		}

		$total       = 0.0;
		$any_taxable = false;
		$tax_class   = '';

		foreach ( $fees as $fee ) {
			$total += (float) $fee['amount'];
			if ( ! empty( $fee['taxable'] ) ) {
				$any_taxable = true;
			}
			// The first non-empty class is used, as in the original.
			if ( '' === $tax_class && isset( $fee['tax_class'] ) ) {
				$tax_class = (string) $fee['tax_class'];
			}
		}

		$cart->add_fee( self::fee_name(), $total, $any_taxable, $tax_class );
	}

	/**
	 * The breakdown currently in the session.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array{label: string, amount: float}>
	 */
	public static function session_breakdown(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return array();
		}
		return self::clean_rows( WC()->session->get( self::SESSION_KEY, array() ) );
	}

	/**
	 * An order's breakdown: ours, else the legacy plugin's.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Order $order Order.
	 * @return array<int, array{label: string, amount: float}>
	 */
	public static function order_breakdown( WC_Order $order ): array {
		foreach ( array( self::ORDER_META, self::LEGACY_ORDER_META ) as $key ) {
			$rows = self::clean_rows( $order->get_meta( $key, true ) );
			if ( ! empty( $rows ) ) {
				return $rows;
			}
		}
		return array();
	}

	/**
	 * Save the breakdown on the order (classic checkout).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $order Order.
	 */
	public function save_breakdown_to_order( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$rows = self::session_breakdown();
		if ( ! empty( $rows ) ) {
			$order->update_meta_data( self::ORDER_META, $rows );
		}
	}

	/**
	 * Save the breakdown on our fee item and the order. Fires for the classic
	 * and the block checkout alike.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $item    Fee item.
	 * @param mixed $fee_key Fee key (unused).
	 * @param mixed $fee     Cart fee.
	 * @param mixed $order   Order.
	 */
	public function save_breakdown_to_fee_item( $item, $fee_key, $fee, $order ): void {
		unset( $fee_key );

		if ( ! $item instanceof WC_Order_Item_Fee || ! is_object( $fee ) || ! isset( $fee->name ) || ! self::is_our_fee_name( (string) $fee->name ) ) {
			return;
		}

		$rows = self::session_breakdown();
		if ( empty( $rows ) ) {
			return;
		}

		$item->add_meta_data( self::ITEM_META, $rows, true );
		if ( $order instanceof WC_Order ) {
			$order->update_meta_data( self::ORDER_META, $rows );
		}
	}

	/**
	 * Keep only well-formed rows: a string label and a numeric amount.
	 *
	 * @param mixed $rows Raw rows.
	 * @return array<int, array{label: string, amount: float}>
	 */
	private static function clean_rows( $rows ): array {
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$clean = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && isset( $row['label'], $row['amount'] ) && is_scalar( $row['label'] ) && is_numeric( $row['amount'] ) ) {
				$clean[] = array(
					'label'     => (string) $row['label'],
					'amount'    => (float) $row['amount'],
					'taxable'   => ! empty( $row['taxable'] ),
					'tax_class' => isset( $row['tax_class'] ) && is_scalar( $row['tax_class'] ) ? (string) $row['tax_class'] : '',
				);
			}
		}
		return $clean;
	}
}
