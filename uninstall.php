<?php
/**
 * Uninstall handler for JezPress Woo Custom Fees.
 *
 * Removes the plugin's options, transients, product customs fields and licence
 * state (options and product fields only while jpwcf_uninstall_remove_data /
 * cfwc_uninstall_remove_data allow it). Kept on purpose:
 * - order history: the `_jpwcf_fees_breakdown` order meta and the fee items'
 *   `_jpwcf_breakdown` meta, so past orders still explain their fees;
 * - every `cfwc_*` / `_cfwc_*` row of Customs Fees for WooCommerce, which this
 *   plugin only ever copied from;
 * - the shared `jezpress_licensing_site_key` and the library's daily cron,
 *   which belong to every JezPress plugin on the site.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// A request-scoped lock, never data: always removed.
delete_option( 'jpwcf_import_lock' );

// Transients (jpwcf_rules_dependency_error, jpwcf_products_with_origin, ...).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_jpwcf_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_jpwcf_' ) . '%'
	)
);
delete_transient( 'jpwcf_rules_dependency_error' );
delete_transient( 'jpwcf_products_with_origin' );

/**
 * Keep this plugin's data on uninstall: settings, rules, the import record and
 * the product HS codes and countries of origin. Transients and licence state
 * are removed either way, and order history always stays.
 *
 * @since 1.0.0
 *
 * @param bool $remove Default true: remove it, as Customs Fees for
 *                     WooCommerce removed its own. False keeps everything,
 *                     as false did for that plugin's filter.
 */
$jpwcf_remove_data = apply_filters( 'jpwcf_uninstall_remove_data', true );
if ( has_filter( 'cfwc_uninstall_remove_data' ) ) {
	// The name Customs Fees for WooCommerce used: a store that kept its data there keeps it here.
	$jpwcf_remove_data = apply_filters_deprecated( 'cfwc_uninstall_remove_data', array( $jpwcf_remove_data ), '1.0.0', 'jpwcf_uninstall_remove_data' );
}
if ( $jpwcf_remove_data ) {
	$jpwcf_options = array(
		'jpwcf_settings',
		'jpwcf_rules',
		'jpwcf_version',
		'jpwcf_migration',
		'jpwcf_dismissed_notices',
		'jpwcf_activated_at',
		'jpwcf_migration_meta',
	);
	foreach ( $jpwcf_options as $jpwcf_option ) {
		delete_option( $jpwcf_option );
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_jpwcf_hs_code' ) );
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_jpwcf_country_of_origin' ) );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
	if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
		wp_cache_flush_group( 'post_meta' );
	} else {
		wp_cache_flush();
	}
}

// Pre-library per-plugin cron event, if one is left.
wp_clear_scheduled_hook( 'jpwcf_license_check' );

// This plugin's licence state and update cache (shared library).
delete_option( 'jezpress_lic_state_jezpress-woo-custom-fees' );
delete_transient( 'jezpress_lic_upd_jezpress-woo-custom-fees' );

// Pre-library per-plugin licence row (hashed name), if one is left.
delete_option( 'jzwb_lic_' . substr( md5( 'jezpress-woo-custom-fees' ), 0, 8 ) );

// Licence admin-notice transient (shared `jezweb_license_message_` prefix, so
// the jpwcf_ sweep above does not catch it).
delete_transient( 'jezweb_license_message_jezpress-woo-custom-fees' );
