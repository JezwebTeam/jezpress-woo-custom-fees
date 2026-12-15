<?php
/**
 * Customs fee breakdown (cart, checkout, order details)
 *
 * Override by copying to `{theme}/jezpress-woo-custom-fees/cart-fee-breakdown.php`.
 *
 * The `cfwc-*` classes are kept beside ours so theme CSS written for
 * Customs Fees for WooCommerce keeps applying.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 *
 * @var array<int, array{label: string, amount: float}> $breakdown Rows.
 * @var array<string, mixed>                            $price_args wc_price() args (currency).
 * @var string                                          $context    'cart' or 'order'.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$jpwcf_is_order = isset( $context ) && 'order' === $context;
$jpwcf_wrapper  = $jpwcf_is_order ? 'jpwcf-fees-breakdown-wrapper cfwc-fees-breakdown-wrapper' : 'jpwcf-fees-breakdown cfwc-fees-breakdown';
$jpwcf_args     = isset( $price_args ) && is_array( $price_args ) ? $price_args : array();
?>
<div<?php echo $jpwcf_is_order ? '' : ' id="jpwcf_fees_breakdown"'; ?> class="<?php echo esc_attr( $jpwcf_wrapper ); ?>">
	<?php foreach ( (array) $breakdown as $jpwcf_row ) : ?>
		<div class="jpwcf-fee-item cfwc-fee-item">
			<?php if ( $jpwcf_is_order ) : ?>
				<span class="jpwcf-fee-label cfwc-fee-label"><?php echo esc_html( $jpwcf_row['label'] ); ?>:</span>
				<strong><?php echo wp_kses_post( wc_price( $jpwcf_row['amount'], $jpwcf_args ) ); ?></strong>
			<?php else : ?>
				<span class="jpwcf-fee-label cfwc-fee-label"><?php echo esc_html( $jpwcf_row['label'] ); ?></span>
				<span class="jpwcf-fee-amount cfwc-fee-amount"><strong><?php echo wp_kses_post( wc_price( $jpwcf_row['amount'], $jpwcf_args ) ); ?></strong></span>
			<?php endif; ?>
		</div>
	<?php endforeach; ?>
</div>
