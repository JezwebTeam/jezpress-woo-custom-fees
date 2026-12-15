<?php
/**
 * Plugin Name: JezPress Woo Custom Fees
 * Plugin URI: https://jezpress.com/plugins/jezpress-woo-custom-fees
 * Description: Adds customs and import fees to WooCommerce orders based on destination country, product origin, category and HS code.
 * Version: 1.0.0
 * Author: Jezweb
 * Author URI: https://jezpress.com
 * License: GPL-2.0+
 * License URI: http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain: jezpress-woo-custom-fees
 * Domain Path: /languages
 * Requires at least: 6.0
 * Tested up to: 7.1
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 11.3
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Check PHP version before doing anything else
 *
 * @since 1.0.0
 */
function jpwcf_check_php_version(): void {
	if ( version_compare( PHP_VERSION, '8.1.0', '<' ) ) {
		add_action( 'admin_notices', 'jpwcf_php_version_notice' );
		return;
	}
}
add_action( 'admin_init', 'jpwcf_check_php_version' );

/**
 * Display admin notice for PHP version requirement
 *
 * @since 1.0.0
 */
function jpwcf_php_version_notice(): void {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	$message = sprintf(
		/* translators: 1: Required PHP version, 2: Current PHP version */
		__( 'JezPress Woo Custom Fees requires PHP version %1$s or higher. You are running version %2$s. Please upgrade PHP to activate this plugin.', 'jezpress-woo-custom-fees' ),
		'8.1.0',
		PHP_VERSION
	);

	printf(
		'<div class="notice notice-error"><p>%s</p></div>',
		esc_html( $message )
	);

	deactivate_plugins( plugin_basename( __FILE__ ) );
}

/**
 * Stop execution if PHP version is too low
 */
if ( version_compare( PHP_VERSION, '8.1.0', '<' ) ) {
	return;
}

/**
 * Plugin constants
 *
 * @since 1.0.0
 */
define( 'JPWCF_VERSION', '1.0.0' );
define( 'JPWCF_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'JPWCF_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'JPWCF_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'JPWCF_PLUGIN_FILE', __FILE__ );

/**
 * Shared JezPress licensing library.
 *
 * Required at include time, not on a hook: it registers this copy's version so
 * the newest copy among all active JezPress plugins loads on `plugins_loaded`
 * priority 1. Never edit the folder here - it is copied from wp-plugin-template.
 *
 * @since 1.1.0
 */
require_once JPWCF_PLUGIN_DIR . 'includes/jezpress-licensing/load.php';

/**
 * Declare HPOS and Cart/Checkout block compatibility.
 *
 * @since 1.0.0
 */
function jpwcf_declare_wc_compatibility(): void {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', JPWCF_PLUGIN_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', JPWCF_PLUGIN_FILE, true );
	}
}
add_action( 'before_woocommerce_init', 'jpwcf_declare_wc_compatibility' );

/**
 * Include the class files (idempotent; also used by the activation hook, which
 * runs after plugins_loaded and so before jpwcf_init() ever does).
 *
 * @since 1.0.0
 */
function jpwcf_include_files(): void {
	$files = array(
		'includes/jpwcf-functions.php',
		'includes/class-jpwcf-loader.php',
		'includes/class-jpwcf-settings.php',
		'includes/class-jpwcf-product-data.php',
		'includes/class-jpwcf-rule-matcher.php',
		'includes/class-jpwcf-calculator.php',
		'includes/class-jpwcf-cart.php',
		'includes/class-jpwcf-display.php',
		'includes/class-jpwcf-order-admin.php',
		'includes/class-jpwcf-presets.php',
		'includes/class-jpwcf-notices.php',
		'includes/class-jpwcf-wc-settings.php',
		'includes/class-jpwcf-migration.php',
		'includes/class-jpwcf-admin.php',
		'includes/class-jpwcf-license.php',
	);
	foreach ( $files as $file ) {
		require_once JPWCF_PLUGIN_DIR . $file;
	}
}

/**
 * Activation: copy the data of Customs Fees for WooCommerce and switch it off.
 *
 * @since 1.0.0
 */
function jpwcf_activate(): void {
	global $wp_version;
	if ( version_compare( (string) $wp_version, '6.0', '<' ) ) {
		deactivate_plugins( JPWCF_PLUGIN_BASENAME );
		wp_die(
			esc_html__( 'JezPress Woo Custom Fees requires WordPress 6.0 or higher.', 'jezpress-woo-custom-fees' ),
			esc_html__( 'Plugin Activation Error', 'jezpress-woo-custom-fees' ),
			array( 'back_link' => true )
		);
	}

	jpwcf_include_files();
	JPWCF_Settings::register();

	// Never add licence options here: the licence lives in the shared library.
	if ( class_exists( 'WooCommerce' ) ) {
		JPWCF_Migration::on_activation();
	}

	// A fresh install (nothing imported) gets the ten-minute setup reminder.
	if ( empty( JPWCF_Migration::receipt() ) && ! JPWCF_Migration::has_legacy_data() && false === get_option( JPWCF_Notices::ACTIVATED_OPTION, false ) ) {
		update_option( JPWCF_Notices::ACTIVATED_OPTION, time(), false );
	}

	update_option( 'jpwcf_version', JPWCF_VERSION, false );
}
register_activation_hook( __FILE__, 'jpwcf_activate' );

/**
 * Deactivation: drop this plugin's transients. Settings, rules and product
 * data stay.
 *
 * @since 1.0.0
 */
function jpwcf_deactivate(): void {
	global $wpdb;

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

	wp_clear_scheduled_hook( 'jpwcf_license_check' );
}
register_deactivation_hook( __FILE__, 'jpwcf_deactivate' );

/**
 * Load plugin text domain for translations.
 *
 * @since 1.0.0
 */
function jpwcf_load_textdomain(): void {
	load_plugin_textdomain( 'jezpress-woo-custom-fees', false, dirname( JPWCF_PLUGIN_BASENAME ) . '/languages' );
}
add_action( 'init', 'jpwcf_load_textdomain' );

/**
 * Initialise the plugin.
 *
 * While Customs Fees for WooCommerce is running, only the admin page, the
 * licence and the "switch now" notice load, so the fee is never added twice
 * and the two plugins never fight over the same settings section.
 *
 * @since 1.0.0
 */
function jpwcf_init(): void {
	jpwcf_include_files();
	JPWCF_Settings::register();

	$loader = new JPWCF_Loader();
	$admin  = new JPWCF_Admin();

	$loader->add_action( 'admin_menu', $admin, 'register_menu' );
	$loader->add_action( 'admin_enqueue_scripts', $admin, 'enqueue_admin_assets', 10, 1 );
	add_action( 'admin_post_' . JPWCF_Migration::ACTION, array( 'JPWCF_Migration', 'handle_admin_post' ) );

	$license = JPWCF_License::get_instance( __FILE__, 'jezpress-woo-custom-fees', 'JezPress Woo Custom Fees' );
	$license->init();

	if ( JPWCF_Admin::manager_active() ) {
		JezPress_Manager::register(
			array(
				'slug'           => JPWCF_Admin::PAGE,
				'name'           => 'JezPress Woo Custom Fees',
				// Plain string, like name and description: this runs on plugins_loaded,
				// and a translation call before init triggers WordPress 6.7's
				// "translation loading triggered too early" notice on every request.
				'menu_title'     => 'Woo Custom Fees',
				'version'        => JPWCF_VERSION,
				'description'    => 'Adds customs and import fees to WooCommerce orders based on destination country, product origin, category and HS code.',
				'icon'           => 'dashicons-airplane',
				'license_status' => $license->get_status(),
				'capability'     => JPWCF_Admin::CAPABILITY,
				'callback'       => array( $admin, 'render_page' ),
				'settings_url'   => JPWCF_Admin::page_url(),
			)
		);
	}

	$loader->run();

	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}

	if ( JPWCF_Migration::legacy_running() ) {
		add_action( 'admin_notices', array( 'JPWCF_Migration', 'paused_notice' ) );
		JPWCF_Migration::note_legacy_live();
		return;
	}

	// Data of Customs Fees for WooCommerce not imported yet (this plugin was
	// activated without WooCommerce, say), or that plugin was live after the
	// last import: settle it before any cart is calculated.
	JPWCF_Migration::note_legacy_gone();
	if ( JPWCF_Migration::needs_import() ) {
		add_action( 'init', array( 'JPWCF_Migration', 'run_pending' ), 1 );
	}

	( new JPWCF_Product_Data() )->register();
	( new JPWCF_Cart( new JPWCF_Calculator() ) )->register();
	( new JPWCF_Display() )->register();

	if ( is_admin() ) {
		( new JPWCF_Order_Admin() )->register();
		( new JPWCF_Notices() )->register();
		( new JPWCF_WC_Settings() )->register();
	}
}
add_action( 'plugins_loaded', 'jpwcf_init', 20 );
