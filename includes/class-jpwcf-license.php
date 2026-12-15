<?php
/**
 * License adapter
 *
 * Thin wrapper over the shared JezPress licensing library in
 * includes/jezpress-licensing/. The library owns the key, the licence state,
 * the update hooks, the licence panel and the WP-CLI command; this class keeps
 * the method names plugin code already calls.
 *
 * FAIL-OPEN: no feature may depend on the licence. A lapsed or unreachable
 * licence pauses updates and support, nothing else. `is_valid()` therefore
 * always returns true - see its docblock.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * License class
 *
 * @since 1.0.0
 */
class JPWCF_License {

	/**
	 * Plugin slug on JezPress.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private string $slug;

	/**
	 * Plugin display name.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private string $plugin_name;

	/**
	 * Main plugin file.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private string $plugin_file;

	/**
	 * Library client for this plugin, once registered.
	 *
	 * @since 1.1.0
	 * @var \JezPress\Licensing\Client|null
	 */
	private ?\JezPress\Licensing\Client $client = null;

	/**
	 * Singleton instance.
	 *
	 * @since 1.0.0
	 * @var JPWCF_License|null
	 */
	private static ?JPWCF_License $instance = null;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param string $plugin_file Plugin main file path.
	 * @param string $slug        Plugin slug on JezPress.
	 * @param string $plugin_name Plugin display name.
	 */
	public function __construct( string $plugin_file, string $slug, string $plugin_name ) {
		$this->plugin_file = $plugin_file;
		$this->slug        = sanitize_title( $slug );
		$this->plugin_name = sanitize_text_field( $plugin_name );
	}

	/**
	 * Get singleton instance.
	 *
	 * @since 1.0.0
	 *
	 * @param string $plugin_file Plugin main file path.
	 * @param string $slug        Plugin slug on JezPress.
	 * @param string $plugin_name Plugin display name.
	 * @return JPWCF_License|null License instance or null if not initialized.
	 */
	public static function get_instance( string $plugin_file = '', string $slug = '', string $plugin_name = '' ): ?JPWCF_License {
		if ( null === self::$instance && '' !== $plugin_file ) {
			self::$instance = new self( $plugin_file, $slug, $plugin_name );
		}
		return self::$instance;
	}

	/**
	 * Register with the library: key, licence checks and updates.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function init(): void {
		$this->client();

		add_filter( 'plugin_action_links_' . plugin_basename( $this->plugin_file ), array( $this, 'plugin_action_links' ) );

		// A plugin updated in place from a pre-library release never runs its
		// deactivation hook, so its old per-plugin cron event would linger.
		if ( is_admin() && false !== wp_next_scheduled( 'jpwcf_license_check' ) ) {
			$this->cleanup();
		}
	}

	/**
	 * The library client, registering on first use.
	 *
	 * @since 1.1.0
	 *
	 * @return \JezPress\Licensing\Client
	 */
	public function client(): \JezPress\Licensing\Client {
		if ( null === $this->client ) {
			// Covers activation after `plugins_loaded`, when the registry has not
			// loaded a copy yet.
			\JezPress_Licensing_Versions::load();

			$this->client = \JezPress\Licensing\Library::register(
				array(
					'slug'             => $this->slug,
					'file'             => $this->plugin_file,
					'name'             => $this->plugin_name,
					'version'          => JPWCF_VERSION,
					'requires_license' => true,
					'settings_url'     => JPWCF_Admin::page_url( 'license' ),
				)
			);
		}

		return $this->client;
	}

	/**
	 * The address this install reports to the licence and update servers.
	 *
	 * The stored `home` option, never the filtered `home_url()`. Kept for code
	 * that called it here; the filter is now `jezpress_licensing_site_url`.
	 *
	 * @since 1.0.4
	 *
	 * @return string
	 */
	public static function canonical_site_url(): string {
		\JezPress_Licensing_Versions::load();

		return \JezPress\Licensing\Library::site_url();
	}

	/**
	 * May the plugin's features run? Always yes.
	 *
	 * This used to report the licence state, and plugins used it to switch
	 * features off - so a lapsed key, a failed check or a rekey done in the wrong
	 * order broke live sites (wp-plugin-template#3). Features never depend on the
	 * licence now. For what to tell the admin, use get_status() or
	 * has_update_access().
	 *
	 * @since 1.0.0
	 * @deprecated 1.1.0 Do not gate features on the licence.
	 *
	 * @param bool $force_check Ignored.
	 * @return bool Always true.
	 */
	public function is_valid( bool $force_check = false ): bool {
		static $warned = false;

		if ( ! $warned && function_exists( '_deprecated_function' ) ) {
			$warned = true;
			_deprecated_function( __METHOD__, '1.1.0', 'get_status() for display; never gate a feature on the licence' );
		}

		return true;
	}

	/**
	 * Alias of is_valid(). Always true.
	 *
	 * @since 1.0.0
	 * @deprecated 1.1.0 Do not gate features on the licence.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return $this->is_valid();
	}

	/**
	 * Will the server most likely hand this site new versions? Display only.
	 *
	 * @since 1.1.0
	 *
	 * @return bool
	 */
	public function has_update_access(): bool {
		return $this->client()->has_update_access();
	}

	/**
	 * Licence status for JezPress Manager: active, expired or inactive.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_status(): string {
		return $this->client()->manager_status();
	}

	/**
	 * The key this plugin uses: the site key, else its earlier per-plugin key.
	 *
	 * @since 1.0.0
	 *
	 * @return string License key or empty string.
	 */
	public function get_license_key(): string {
		return $this->client()->key();
	}

	/**
	 * Stored licence state, for display.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $force_check Check with the server first (admin, cron or CLI only).
	 * @return array<string, mixed>
	 */
	public function get_license_data( bool $force_check = false ): array {
		$client = $this->client();

		if ( $force_check && \JezPress\Licensing\Library::may_call_remote() ) {
			$client->check();
		}

		$stored = $client->stored();

		// `key` and `expires` are the pre-1.1.0 field names retrofitted plugins read.
		return array_merge(
			$stored,
			array(
				'key'     => $client->key(),
				'expires' => $stored['expires_at'],
				'status'  => $client->status(),
				'source'  => $client->key_source(),
			)
		);
	}

	/**
	 * Save a key as the site key and activate it for every JezPress plugin.
	 *
	 * @since 1.0.0
	 *
	 * @param string $license_key License key.
	 * @return array{success: bool, message: string}
	 */
	public function activate( string $license_key ): array {
		$this->client();
		$result = \JezPress\Licensing\Library::set_site_key( $license_key );

		return array(
			'success' => $result['ok'],
			'message' => $result['message'],
		);
	}

	/**
	 * Release THIS plugin's activation on the server.
	 *
	 * Deliberately not site-wide: the key is shared by every JezPress plugin on
	 * the site, and a plugin's own "deactivate licence" path must not take it
	 * from the others. Removing the site key is the License tab's "Remove key"
	 * or `wp jezpress-license clear`.
	 *
	 * @since 1.0.0
	 *
	 * @return array{success: bool, message: string}
	 */
	public function deactivate(): array {
		$outcome = $this->client()->deactivate_here();

		return array(
			'success' => 'released' === $outcome,
			'message' => match ( $outcome ) {
				'released'  => __( 'License deactivated for this plugin on this site.', 'jezpress-woo-custom-fees' ),
				'subfolder' => __( 'Not deactivated: this site lives in a subfolder, and the license server would release the activation of the site at the root of the domain instead. Use the JezPress dashboard.', 'jezpress-woo-custom-fees' ),
				'no_key'    => __( 'No license key to deactivate.', 'jezpress-woo-custom-fees' ),
				default     => __( 'The license server did not confirm the deactivation. Nothing was changed.', 'jezpress-woo-custom-fees' ),
			},
		);
	}

	/**
	 * Add Settings and License links to plugin action links.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string> $links Plugin action links.
	 * @return array<int, string> Modified links.
	 */
	public function plugin_action_links( array $links ): array {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			// While Customs Fees for WooCommerce is running, the Tax section is
			// its screen, so point at the Overview with the "Switch now" step.
			esc_url( JPWCF_Migration::legacy_running() ? JPWCF_Admin::page_url( 'overview' ) : JPWCF_WC_Settings::url() ),
			esc_html__( 'Settings', 'jezpress-woo-custom-fees' )
		);
		$license_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( JPWCF_Admin::page_url( 'license' ) ),
			esc_html__( 'License', 'jezpress-woo-custom-fees' )
		);

		array_unshift( $links, $license_link );
		array_unshift( $links, $settings_link );

		return $links;
	}

	/**
	 * Render the License tab (no page wrap - embedded in the admin tab).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render_tab_content(): void {
		\JezPress\Licensing\Admin::render_panel( $this->client() );
	}

	/**
	 * Clear the pre-1.1.0 per-plugin cron event. The library runs one daily
	 * check for every JezPress plugin instead.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function cleanup(): void {
		wp_clear_scheduled_hook( 'jpwcf_license_check' );
	}
}
