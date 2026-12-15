<?php
/**
 * Customs information box (order received / view order)
 *
 * Override by copying to `{theme}/jezpress-woo-custom-fees/order-customs-info.php`.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 *
 * @var WC_Order $order Order.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="jpwcf-order-info-box cfwc-order-info-box">
	<h3><?php esc_html_e( 'Customs & Import Information', 'jezpress-woo-custom-fees' ); ?></h3>
	<p class="jpwcf-disclaimer cfwc-disclaimer"><?php esc_html_e( 'The customs and import fees shown above are estimated based on current rates. Actual fees may vary depending on customs regulations and carrier handling charges.', 'jezpress-woo-custom-fees' ); ?></p>
</div>
