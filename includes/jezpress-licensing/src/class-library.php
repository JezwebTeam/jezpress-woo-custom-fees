<?php
/**
 * Site-wide entry point: plugin registration, the one site key, site identity.
 *
 * @package JezPress\Licensing
 * @since   1.0.0
 */

declare(strict_types=1);

namespace JezPress\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Library class
 *
 * @since 1.0.0
 */
final class Library {

	/**
	 * Option holding the site-wide key. One per site, shared by every plugin.
	 *
	 * Stored as a plain, autoloaded string (JezPress Manager asks for the status
	 * on every request, so a non-autoloaded read would be a query per page). It
	 * is not obfuscated or signed:
	 * local state gates no feature, and the server refuses updates to a key it
	 * does not recognise, so there is nothing a local edit could unlock. That also
	 * removes the failure class where a signature mismatch destroyed a key.
	 *
	 * @var string
	 */
	public const SITE_KEY_OPTION = 'jezpress_licensing_site_key';

	/**
	 * Daily licence check for every registered plugin.
	 *
	 * @var string
	 */
	public const CRON_HOOK = 'jezpress_licensing_daily';

	/**
	 * How long the last known state stands while the server is unreachable:
	 * 30 days. After that the status reads "unknown". Features run regardless.
	 *
	 * @var int
	 */
	public const OFFLINE_GRACE = 2592000;

	/**
	 * Registered plugins, by slug.
	 *
	 * @var array<string, Client>
	 */
	private static array $clients = array();

	/**
	 * Hooks registered?
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Register the site-wide hooks. Called once, by the loaded copy's bootstrap.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}

		self::$booted = true;

		add_action( self::CRON_HOOK, array( self::class, 'daily_check' ) );
		add_action( 'admin_init', array( self::class, 'schedule' ) );

		Admin::boot();

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'jezpress-license', CLI_Command::class );
		}
	}

	/**
	 * Register a plugin.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args {
	 *     @type string   $slug             Required. Slug on JezPress.
	 *     @type string   $file             Required. Main plugin file (__FILE__).
	 *     @type string   $name             Display name.
	 *     @type string   $version          Installed version; read from the header when omitted.
	 *     @type bool     $requires_license Whether the catalogue entry needs a key. Default true.
	 *     @type string   $settings_url     URL of the plugin's licence panel.
	 *     @type string   $api_url          Server base URL (https only).
	 *     @type string   $legacy_option    Option holding the pre-library record.
	 *     @type callable $legacy_key       Returns the pre-library key, for a non-standard record.
	 * }
	 * @return Client
	 */
	public static function register( array $args ): Client {
		$client = new Client( $args );
		$slug   = $client->slug();

		if ( isset( self::$clients[ $slug ] ) ) {
			return self::$clients[ $slug ];
		}

		self::$clients[ $slug ] = $client;
		$client->hook();

		return $client;
	}

	/**
	 * A registered plugin.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug Slug.
	 * @return Client|null
	 */
	public static function client( string $slug ): ?Client {
		return self::$clients[ sanitize_title( $slug ) ] ?? null;
	}

	/**
	 * Every registered plugin.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, Client>
	 */
	public static function clients(): array {
		return self::$clients;
	}

	/**
	 * Loaded library version.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function version(): string {
		return (string) \JezPress_Licensing_Versions::loaded();
	}

	/**
	 * The site-wide key, or ''.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function site_key(): string {
		$key = get_option( self::SITE_KEY_OPTION, '' );

		return is_string( $key ) ? self::sanitize_key( $key ) : '';
	}

	/**
	 * Activate a key for every registered plugin, and save it as the site key
	 * only once the server has accepted it for at least one of them.
	 *
	 * Nothing is saved until then, so a request that dies part-way (one 10-second
	 * timeout per plugin adds up in an outage) leaves the working key in place.
	 * A mistyped key never replaces a working one, and an outage is reported as
	 * an outage, not as "the key was not accepted". A plugin that refuses the new
	 * key (scoped to another plugin, say) carries on with its earlier key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Key.
	 * @return array{ok: bool, message: string, results: array<string, array{state: string, message: string, transport: bool}>}
	 */
	public static function set_site_key( string $key ): array {
		$key = self::sanitize_key( $key );

		if ( '' === $key ) {
			return array(
				'ok'      => false,
				'message' => __( 'That does not look like a licence key.', 'jezpress-licensing' ),
				'results' => array(),
			);
		}

		if ( array() === self::$clients ) {
			update_option( self::SITE_KEY_OPTION, $key, true );

			return array(
				'ok'      => true,
				'message' => __( 'Licence key saved. No JezPress plugin on this site uses it yet.', 'jezpress-licensing' ),
				'results' => array(),
			);
		}

		$previous = self::site_key();
		$states   = array();

		// Activating writes each plugin's state record. Snapshot them, so a key
		// that is not kept leaves every plugin exactly as it was - including one
		// that was updating on its earlier key.
		foreach ( self::$clients as $slug => $client ) {
			$states[ $slug ] = get_option( $client->state_option() );
		}

		$results   = array();
		$accepted  = false;
		$reachable = false;

		foreach ( self::$clients as $slug => $client ) {
			$results[ $slug ] = $client->activate_site_key( $key );
			$accepted         = $accepted || in_array( $results[ $slug ]['state'], array( 'active', 'expired' ), true );
			$reachable        = $reachable || ! $results[ $slug ]['transport'];
		}

		if ( ! $accepted ) {
			foreach ( self::$clients as $slug => $client ) {
				if ( false === $states[ $slug ] ) {
					$client->forget_state();
				} else {
					update_option( $client->state_option(), $states[ $slug ], true );
				}

				// Restored - except that an activation whose reply never came may be
				// held on the server, so removal must still ask about it, and the
				// attempt stays pinned to this address (a clone must not take it).
				if ( $results[ $slug ]['transport'] ) {
					$client->mark_pending( $key, true );
				}
			}

			return array(
				'ok'      => false,
				'message' => $reachable
					? __( 'The licence server did not accept that key for any JezPress plugin on this site. Nothing was changed.', 'jezpress-licensing' )
					: __( 'The licence server could not be reached, so the key could not be checked. Nothing was changed; try again later.', 'jezpress-licensing' ),
				'results' => $results,
			);
		}

		update_option( self::SITE_KEY_OPTION, $key, true );

		// The key it replaces would otherwise keep holding activations for this
		// site on the server, counting against that licence's limit. Not from a
		// subfolder install (see release_is_safe()), and not for a plugin still
		// relying on that key: one the new key was refused for, or one whose
		// earlier per-plugin key it is.
		$unreleased = array();

		if ( '' !== $previous && $previous !== $key && self::release_is_safe() ) {
			foreach ( self::$clients as $client ) {
				if ( 'site' !== $client->key_source() || $previous === $client->legacy_key() ) {
					continue;
				}

				if ( $client->release( $previous ) || false === $client->is_activated_here( $previous ) ) {
					$client->mark_gone( $previous );
				} else {
					$unreleased[] = $client->name();
				}
			}
		}

		self::flush_update_caches();

		$message = __( 'Licence key saved for every JezPress plugin on this site.', 'jezpress-licensing' );

		// Said out loud rather than swallowed: the old key still counts against its
		// licence's limit until someone frees it.
		if ( array() !== $unreleased ) {
			/* translators: %s: plugin names. */
			$message .= ' ' . sprintf( __( 'The previous key could not be released on the server for: %s. Free those activations from the JezPress dashboard.', 'jezpress-licensing' ), implode( ', ', $unreleased ) );
		}

		return array(
			'ok'      => true,
			'message' => $message,
			'results' => $results,
		);
	}

	/**
	 * Remove the site key, by default releasing its activations on the server
	 * first. Plugins fall back to their earlier per-plugin key, if they have one.
	 *
	 * The key is deleted locally only once every release the server should
	 * confirm has been confirmed; otherwise nothing changes and the result says
	 * which plugin failed. From a subfolder install nothing is released (see
	 * release_is_safe()) and the result says so.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $release Free the server activations first.
	 * @return array{ok: bool, message: string, results: array<string, string>}
	 */
	public static function clear_site_key( bool $release = true ): array {
		$key = self::site_key();

		if ( '' === $key ) {
			return array(
				'ok'      => true,
				'message' => __( 'No site key is set.', 'jezpress-licensing' ),
				'results' => array(),
			);
		}

		$results = array();
		$failed  = array();
		$skipped = $release && ! self::release_is_safe();

		if ( $release && ! $skipped ) {
			foreach ( self::$clients as $slug => $client ) {
				// Release what the server holds or may hold ('held', 'pending'). Skip
				// what is known absent ('none'), and a plugin with no record for this
				// key - it never sent an activation - unless the key is also its old
				// per-plugin key, which the pre-library class activated here.
				// Decided by what is known about THIS key, not by the key the plugin
				// resolves to now: a plugin that fell back to its staff key may still
				// hold an activation of the site key.
				$known = $client->activation_known( $key );

				if ( 'none' === $known || ( '' === $known && $client->legacy_key() !== $key ) ) {
					continue;
				}

				if ( $client->release( $key ) ) {
					$results[ $slug ] = 'released';
				} elseif ( false === $client->is_activated_here( $key ) ) {
					// Already gone on the server (an earlier attempt, or freed from the
					// dashboard): nothing left to release.
					$results[ $slug ] = 'already released';
				} else {
					$results[ $slug ] = 'not confirmed';
					$failed[]         = $client->name();
					continue;
				}

				// Recorded at once, so a retry after another plugin's failure skips
				// this one rather than asking the server to release it twice.
				$client->mark_released( $key );
			}
		}

		if ( array() !== $failed ) {
			return array(
				'ok'      => false,
				/* translators: %s: plugin names. */
				'message' => sprintf( __( 'The licence server did not confirm releasing this site for: %s. The key was kept; try again, or free the activation from the JezPress dashboard.', 'jezpress-licensing' ), implode( ', ', $failed ) ),
				'results' => $results,
			);
		}

		delete_option( self::SITE_KEY_OPTION );
		self::flush_update_caches();

		return array(
			'ok'      => true,
			'message' => $skipped
				? __( 'Licence key removed from this site. Its activations were NOT released on the server, because this site lives in a subfolder and the server cannot tell it apart from the site at the root of the domain. Free them from the JezPress dashboard if needed.', 'jezpress-licensing' )
				: __( 'Licence key removed from this site. The plugins keep working; updates resume once a key is saved again.', 'jezpress-licensing' ),
			'results' => $results,
		);
	}

	/**
	 * May this install release activations on the server?
	 *
	 * The server records an activation by scheme and host only. From an install
	 * in a subfolder (`example.com/staging`, typically a clone) a release would
	 * free the activation of the site at the root of that host - production.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function release_is_safe(): bool {
		$path = (string) wp_parse_url( self::site_url(), PHP_URL_PATH );

		return '' === trim( $path, '/' );
	}

	/**
	 * Drop every cached update answer, ours and WordPress's.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function flush_update_caches(): void {
		foreach ( self::$clients as $client ) {
			$client->clear_update_cache();
		}

		delete_site_transient( 'update_plugins' );
	}

	/**
	 * Normalise a key as typed or pasted.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Raw key.
	 * @return string
	 */
	public static function sanitize_key( string $key ): string {
		return (string) preg_replace( '/[^A-Z0-9\-]/', '', strtoupper( trim( $key ) ) );
	}

	/**
	 * Show the first and last four characters only.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function mask( string $key ): string {
		$length = strlen( $key );

		if ( $length <= 8 ) {
			return str_repeat( '*', $length );
		}

		return substr( $key, 0, 4 ) . str_repeat( '*', $length - 8 ) . substr( $key, -4 );
	}

	/**
	 * The address this install reports to the server.
	 *
	 * `home_url()` runs through a filter that multi-domain plugins (Multiple
	 * Domain, WPML domain-per-language, Mercator, domain mapping) use to return
	 * whichever domain served the current request. The server records an
	 * activation against ONE `site_url` and treats scheme and `www.` as part of
	 * it, so a check from the second domain is refused for a licence that is
	 * fine. The stored `home` option gives the same answer on every request.
	 *
	 * The stored scheme wins: deriving it from is_ssl() would make an admin
	 * request over TLS and a WP-Cron run over http report two identities.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function site_url(): string {
		$stored = get_option( 'home' );

		if ( ! is_string( $stored ) || '' === $stored ) {
			return home_url();
		}

		/**
		 * Filter the address reported to the licence and update servers.
		 *
		 * `get_option( 'home' )` itself passes through `option_home`, where some
		 * domain-mapping plugins hook. This lets support pin the value to whatever
		 * the activation was recorded against.
		 *
		 * @since 1.0.0
		 *
		 * @param string $stored The address read from the `home` option.
		 */
		$filtered = apply_filters( 'jezpress_licensing_site_url', $stored );
		$stored   = is_string( $filtered ) && '' !== $filtered ? $filtered : $stored;

		$scheme = wp_parse_url( $stored, PHP_URL_SCHEME );

		if ( is_string( $scheme ) && '' !== $scheme ) {
			return $stored;
		}

		return set_url_scheme( $stored, is_ssl() ? 'https' : 'http' );
	}

	/**
	 * May this request make a blocking call to the server?
	 *
	 * Never on a visitor's page view, and never on admin-ajax.php - that is
	 * where cart fragments arrive, logged-out shoppers included.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function may_call_remote(): bool {
		return wp_doing_cron()
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( is_admin() && ! wp_doing_ajax() );
	}

	/**
	 * Schedule the daily check.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Check every registered plugin.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function daily_check(): void {
		foreach ( self::$clients as $client ) {
			$client->check();
		}
	}

	/**
	 * Installed plugins that hold a pre-library licence row but do not run this
	 * library - the ones a staff key must not be taken from yet.
	 *
	 * Detected by the template's option name, `jzwb_lic_<md5(slug)[0..8]>`, with
	 * the plugin's folder name as the slug.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array{slug: string, name: string, active: bool}>
	 */
	public static function unmigrated_plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$migrated = array();

		foreach ( self::$clients as $client ) {
			$migrated[ $client->slug() ] = true;
			$migrated[ dirname( $client->basename() ) ] = true;
		}

		$out = array();

		foreach ( get_plugins() as $basename => $data ) {
			$slug = false === strpos( $basename, '/' ) ? basename( $basename, '.php' ) : dirname( $basename );
			$slug = sanitize_title( $slug );

			if ( isset( $migrated[ $slug ] ) || false === get_option( Legacy_Record::option_name( $slug ) ) ) {
				continue;
			}

			$out[] = array(
				'slug'   => $slug,
				'name'   => isset( $data['Name'] ) && is_string( $data['Name'] ) ? $data['Name'] : $slug,
				'active' => is_plugin_active( $basename ),
			);
		}

		return $out;
	}
}
