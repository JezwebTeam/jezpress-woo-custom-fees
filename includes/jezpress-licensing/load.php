<?php
/**
 * JezPress Licensing - version registration.
 *
 * Every JezPress plugin bundles a copy of this folder and requires this file
 * from its main plugin file, at include time. Only the NEWEST copy on the site
 * is executed (on `plugins_loaded` priority 1), so the site-wide key, the WP-CLI
 * command, the cron check and the combined notice exist exactly once, whichever
 * plugins carry them. This is the Action Scheduler pattern.
 *
 * This folder is copied byte-for-byte between plugins. It carries no
 * placeholders and no plugin prefix. Change it here, in wp-plugin-template, and
 * bump the version below - never edit a copy inside a plugin.
 *
 * The public API (`Library::register()` and the `Client` methods the plugin
 * adapters call) is append-only: the newest copy serves every plugin on the
 * site, including plugins built against an older copy.
 *
 * @package JezPress\Licensing
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'JezPress_Licensing_Versions', false ) ) {

	/**
	 * Registry of the library copies bundled by the active plugins.
	 *
	 * Whichever copy is included first defines this class, so it must stay small
	 * and its behaviour must never change between library versions.
	 *
	 * @since 1.0.0
	 */
	final class JezPress_Licensing_Versions {

		/**
		 * Bootstrap file per registered version.
		 *
		 * @var array<string, string>
		 */
		private static array $versions = array();

		/**
		 * The version that was loaded, once one has been.
		 *
		 * @var string|null
		 */
		private static ?string $loaded = null;

		/**
		 * Record a bundled copy.
		 *
		 * @param string $version   Library version of this copy.
		 * @param string $bootstrap Absolute path to that copy's src/bootstrap.php.
		 * @return void
		 */
		public static function register( string $version, string $bootstrap ): void {
			if ( ! isset( self::$versions[ $version ] ) ) {
				self::$versions[ $version ] = $bootstrap;
			}
		}

		/**
		 * Load the newest registered copy. Idempotent.
		 *
		 * Normally runs on `plugins_loaded` priority 1. Plugin adapters also call it
		 * before first use, which covers a plugin being activated after
		 * `plugins_loaded` has already fired.
		 *
		 * @return string|null The loaded version, or null when nothing is registered.
		 */
		public static function load(): ?string {
			if ( null !== self::$loaded || array() === self::$versions ) {
				return self::$loaded;
			}

			uksort(
				self::$versions,
				static fn( $a, $b ): int => version_compare( (string) $a, (string) $b )
			);

			$version      = (string) array_key_last( self::$versions );
			self::$loaded = $version;

			require_once self::$versions[ $version ];

			return $version;
		}

		/**
		 * The loaded version, or null before load().
		 *
		 * @return string|null
		 */
		public static function loaded(): ?string {
			return self::$loaded;
		}
	}

	add_action( 'plugins_loaded', array( 'JezPress_Licensing_Versions', 'load' ), 1 );
}

JezPress_Licensing_Versions::register( '1.0.1', __DIR__ . '/src/bootstrap.php' );
