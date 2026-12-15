<?php
/**
 * Template helpers
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Locate a template: child theme → parent theme → plugin.
 *
 * Themes override a template by copying it to
 * `{theme}/jezpress-woo-custom-fees/{name}`.
 *
 * @since 1.0.0
 *
 * @param string $name Template file name, e.g. `cart-fee-breakdown.php`.
 * @return string Absolute path, or '' when not found.
 */
function jpwcf_locate_template( string $name ): string {
	// Plain file names only: no directory traversal from a caller-supplied name.
	$name = basename( $name );
	if ( '.php' !== substr( $name, -4 ) ) {
		return '';
	}

	$theme = locate_template( array( 'jezpress-woo-custom-fees/' . $name ) );
	$path  = '' !== $theme ? $theme : JPWCF_PLUGIN_DIR . 'templates/' . $name;

	/**
	 * Filter the resolved template path.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Path.
	 * @param string $name Template name.
	 */
	$path = (string) apply_filters( 'jpwcf_template_path', $path, $name );

	return is_readable( $path ) ? $path : '';
}

/**
 * Render a template to a string.
 *
 * @since 1.0.0
 *
 * @param string               $name Template file name.
 * @param array<string, mixed> $args Variables made available to the template.
 * @return string
 */
function jpwcf_get_template( string $name, array $args = array() ): string {
	$path = jpwcf_locate_template( $name );
	if ( '' === $path ) {
		return '';
	}

	ob_start();
	( static function ( string $jpwcf_template_path, array $args ): void {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Template variables, keys controlled by the caller.
		extract( $args, EXTR_SKIP );
		include $jpwcf_template_path;
	} )( $path, $args );

	return (string) ob_get_clean();
}

/**
 * Apply one of this plugin's filters, then the same filter under the name
 * Customs Fees for WooCommerce used, so a store's existing snippets keep
 * changing the fees after the switch. The old name runs only when something
 * is hooked to it, and then reports itself as deprecated (WP_DEBUG).
 *
 * @since 1.0.0
 *
 * @param string $hook   Our hook name without the `jpwcf_` prefix.
 * @param string $legacy The old hook name (`cfwc_...`).
 * @param mixed  ...$args Value to filter, then the extra arguments.
 * @return mixed
 */
function jpwcf_apply_filters( string $hook, string $legacy, ...$args ) {
	$args[0] = apply_filters_ref_array( 'jpwcf_' . $hook, $args );

	if ( has_filter( $legacy ) ) {
		$args[0] = apply_filters_deprecated(
			$legacy,
			$args,
			'1.0.0',
			'jpwcf_' . $hook,
			__( 'Customs Fees for WooCommerce was replaced by JezPress Woo Custom Fees.', 'jezpress-woo-custom-fees' )
		);
	}

	return $args[0];
}
