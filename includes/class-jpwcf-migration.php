<?php
/**
 * Switch-over from Customs Fees for WooCommerce
 *
 * Copies the old plugin's settings, rules, notice dismissals and product
 * HS code / origin meta into this plugin's own storage, and makes sure the two
 * plugins never charge a cart at the same time.
 *
 * Import is a COPY. Legacy rows are never modified or deleted, so the old
 * plugin can be switched back on at any time with its data intact.
 *
 * When it runs:
 * - On activation, if the old plugin is active (it was the live one, so its
 *   data is the truth: import and overwrite), or if nothing was imported yet.
 * - From the "Switch now" / "Re-import" buttons on the Overview tab.
 *
 * After importing on activation, the old plugin is deactivated in the same
 * request (filter `jpwcf_auto_deactivate_legacy`). While the old plugin is
 * active this plugin stays passive: no fee, no settings section, no fields.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Migration class
 *
 * @since 1.0.0
 */
final class JPWCF_Migration {

	/**
	 * Import receipt option.
	 *
	 * @var string
	 */
	public const RECEIPT_OPTION = 'jpwcf_migration';

	/**
	 * Admin-post action for "Switch now" / "Re-import".
	 *
	 * @var string
	 */
	public const ACTION = 'jpwcf_legacy_import';

	/**
	 * Row claimed while a pending import runs (never read through get_option()).
	 *
	 * @var string
	 */
	public const LOCK_OPTION = 'jpwcf_import_lock';

	/**
	 * Seconds after which a lock is taken over (a failed attempt keeps its lock,
	 * so this is also the retry back-off).
	 *
	 * @var int
	 */
	private const LOCK_TTL = 300;

	/**
	 * The old plugin's product values as of the last import, per post (not
	 * autoloaded): what a later run compares with to find what changed there.
	 *
	 * @var string
	 */
	public const MAP_OPTION = 'jpwcf_migration_meta';

	/**
	 * Modes of sync().
	 *
	 * @var string
	 */
	public const MODE_FIRST   = 'first';
	public const MODE_CHANGES = 'changes';
	public const MODE_ALL     = 'all';

	/**
	 * The old plugin's main file name.
	 *
	 * @var string
	 */
	private const LEGACY_FILE = 'customs-fees-for-woocommerce.php';

	/**
	 * Is the old plugin running in this request?
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function legacy_running(): bool {
		return defined( 'CFWC_VERSION' ) || class_exists( 'Customs_Fees_WooCommerce', false );
	}

	/**
	 * The old plugin's basename if it is active, else ''.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function legacy_basename(): string {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		foreach ( $active as $basename ) {
			if ( is_string( $basename ) && self::LEGACY_FILE === basename( $basename ) ) {
				return $basename;
			}
		}

		return '';
	}

	/**
	 * Does the old plugin's data exist on this site?
	 *
	 * `cfwc_rules` is the marker: the old plugin creates it on activation and its
	 * uninstall deletes it (with its product meta), while settings such as
	 * `cfwc_default_origin` outlive the uninstall. Importing from that remnant
	 * would replace live rules with an empty list and mirror empty product data.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function has_legacy_data(): bool {
		return false !== get_option( 'cfwc_rules', false );
	}

	/**
	 * Is the old plugin network-activated (multisite)?
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function legacy_network_active(): bool {
		if ( ! is_multisite() ) {
			return false;
		}

		foreach ( array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) as $basename ) {
			if ( is_string( $basename ) && self::LEGACY_FILE === basename( $basename ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The import receipt (empty when never imported).
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public static function receipt(): array {
		$receipt = get_option( self::RECEIPT_OPTION, array() );
		return is_array( $receipt ) ? $receipt : array();
	}

	/**
	 * Activation step: bring over the old plugin's data (everything the first
	 * time, afterwards only what changed there since the last import), then
	 * switch the old plugin off.
	 *
	 * @since 1.0.0
	 */
	public static function on_activation(): void {
		$legacy_active = '' !== self::legacy_basename();

		if ( self::has_legacy_data() ) {
			$mode = empty( self::receipt() ) ? self::MODE_FIRST : self::MODE_CHANGES;
			if ( empty( self::sync( $mode, $legacy_active ) ) ) {
				// The copy did not persist: keep the old plugin charging the fees.
				// This one stays paused, and "Switch now" retries.
				return;
			}
		}

		if ( $legacy_active && ! self::deactivate_legacy() ) {
			// Still live (network-activated, or kept on by the filter): its data
			// may change before it goes, so check again once this plugin takes over.
			self::flag_refresh();
		}
	}

	/**
	 * Is an import owed on this site? Either nothing was imported yet, or the
	 * old plugin was live after the last import (receipt `refresh`), so its data
	 * has to be checked for changes.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function needs_import(): bool {
		$receipt = self::receipt();
		return self::has_legacy_data() && ( empty( $receipt ) || ! empty( $receipt['refresh'] ) );
	}

	/**
	 * The import owed by needs_import(), on `init` (priority 1, after
	 * WooCommerce's own init and before any cart is calculated) of whatever
	 * request comes first once this plugin is running, so checkout never waits
	 * for an admin visit. One request at a time; a failed attempt is retried
	 * after LOCK_TTL.
	 *
	 * A first import copies everything (filling gaps). A refresh applies only
	 * what changed in the old plugin while it was live, so edits made here
	 * after switching survive it being switched on and off again. A request
	 * that cannot finish the import charges from the old plugin's data for
	 * exactly the parts the import is bringing over.
	 *
	 * @since 1.0.0
	 */
	public static function run_pending(): void {
		if ( ! self::needs_import() ) {
			return;
		}

		$receipt = self::receipt();
		$changes = empty( $receipt ) ? null : self::changes( $receipt );

		if ( ! empty( $receipt ) && ! self::has_changes( $changes ) ) {
			unset( $receipt['refresh'] );
			update_option( self::RECEIPT_OPTION, $receipt, true );
			return;
		}

		if ( self::lock() ) {
			// Decide again now that this request holds the lock: another one may
			// have finished the import while this one waited, and edits made here
			// since then must not be overwritten with changes worked out before.
			if ( ! self::needs_import() ) {
				self::unlock();
				return;
			}
			$receipt = self::receipt();
			$changes = empty( $receipt ) ? null : self::changes( $receipt );
			if ( ! empty( $receipt ) && ! self::has_changes( $changes ) ) {
				unset( $receipt['refresh'] );
				update_option( self::RECEIPT_OPTION, $receipt, true );
				self::unlock();
				return;
			}

			$done = empty( $receipt ) ? self::sync( self::MODE_FIRST ) : self::sync( self::MODE_CHANGES, false, $changes );
			if ( ! empty( $done ) ) {
				self::unlock();
				return;
			}
		}

		// Another request is importing, a failed attempt is backing off, or this
		// one failed.
		if ( empty( $receipt ) ) {
			// First import: the stored settings and rules are not complete yet.
			// Product reads need nothing - ours where present, else the old key,
			// is exactly what a gap-filling copy produces.
			JPWCF_Settings::use_snapshot( self::legacy_settings(), self::legacy_rules() );
		} else {
			JPWCF_Settings::use_snapshot(
				$changes['settings'] ? self::legacy_settings() : null,
				$changes['rules'] ? self::legacy_rules() : null
			);
			// Unknown product changes (the read failed): product values stay as
			// stored - reading only the old keys would also blank every product the
			// old plugin never had.
			$only = array();
			foreach ( $changes['meta'] ?? array() as $key => $posts ) {
				foreach ( $posts as $post_id => $change ) {
					if ( null !== $change['from'] ) {
						// Changed or removed there: ours is stale until written.
						$only[ $key ][ (int) $post_id ] = true;
					}
				}
			}
			JPWCF_Product_Data::use_legacy_only( $only );
		}
	}

	/**
	 * Paused-mode hook: the old plugin is live, so whatever was imported may go
	 * stale. Flag it once; run_pending() checks when this plugin takes over.
	 *
	 * @since 1.0.0
	 */
	public static function note_legacy_live(): void {
		$receipt = self::receipt();
		if ( ! empty( $receipt ) && empty( $receipt['refresh'] ) ) {
			self::flag_refresh();
		}
	}

	/**
	 * Mark the receipt for a refresh (see needs_import()).
	 */
	private static function flag_refresh(): void {
		$receipt = self::receipt();
		if ( ! empty( $receipt ) ) {
			$receipt['refresh'] = true;
			update_option( self::RECEIPT_OPTION, $receipt, true );
		}
	}

	/**
	 * What changed in the old plugin since this receipt's import: its settings,
	 * its rules, and per post and key its product values (posts that no longer
	 * exist are left out - a deleted product is not a change to bring over).
	 * `meta` and `now` are null when a product query failed; the settings and
	 * rules flags are always computed.
	 *
	 * @param array<string, mixed> $receipt   Receipt.
	 * @param int|null             $legacy_id The `cfwc_rules` row id already read by the caller (see legacy_identity()); null reads it.
	 * @return array{settings: bool, rules: bool, meta: array<string, array<int, array{from: ?string, to: ?string}>>|null, now: array<string, array<int, string>>|null, reset: bool, legacy_id: int|null}
	 */
	private static function changes( array $receipt, ?int $legacy_id = null ): array {
		// One read of the old plugin's identity for the whole comparison. A failed
		// read is a failed comparison (meta null): never a reset, which would hold
		// real deletions back and then record them as the baseline.
		$legacy_id = $legacy_id ?? self::legacy_identity();
		if ( null === $legacy_id ) {
			return array(
				'settings'  => false,
				'rules'     => false,
				'meta'      => null,
				'now'       => null,
				'reset'     => false,
				'legacy_id' => null,
			);
		}

		// The old plugin's data was deleted (its uninstall) since the last import,
		// and possibly re-created by a reinstall. What it holds now still counts
		// (the merchant may have set it up again), but nothing missing there is a
		// deletion: a reinstall's empty rule list never replaces ours, and a
		// product value it no longer has is never removed here. sync() records
		// the new state as the baseline either way.
		$reset = self::legacy_reset( $receipt, $legacy_id );

		$changes = array(
			'settings'  => ! hash_equals( (string) ( $receipt['settings_hash'] ?? '' ), self::settings_hash() ),
			'rules'     => ! hash_equals( (string) ( $receipt['rules_hash'] ?? '' ), self::rules_hash() ),
			'meta'      => null,
			'now'       => null,
			'reset'     => $reset,
			'legacy_id' => $legacy_id,
		);
		if ( $reset && $changes['rules'] ) {
			$legacy_rules     = get_option( 'cfwc_rules', array() );
			$changes['rules'] = is_array( $legacy_rules ) && ! empty( $legacy_rules );
		}

		$now = self::legacy_meta_map();
		if ( null === $now ) {
			return $changes;
		}

		$was = get_option( self::MAP_OPTION, array() );
		$was = is_array( $was ) ? $was : array();

		$meta = array();
		foreach ( $now as $key => $values ) {
			$before = isset( $was[ $key ] ) && is_array( $was[ $key ] ) ? $was[ $key ] : array();
			foreach ( array_keys( $values + $before ) as $post_id ) {
				$from = isset( $before[ $post_id ] ) ? (string) $before[ $post_id ] : null;
				$to   = $values[ $post_id ] ?? null;
				if ( $reset && null === $to ) {
					continue;
				}
				if ( $from !== $to ) {
					$meta[ $key ][ (int) $post_id ] = array(
						'from' => $from,
						'to'   => $to,
					);
				}
			}
		}

		$meta = self::existing_posts_only( $meta );
		if ( null !== $meta ) {
			$changes['meta'] = $meta;
			$changes['now']  = $now;
		}

		return $changes;
	}

	/**
	 * Anything to bring over? Unknown product changes (a failed read) count as
	 * changes, so the refresh stays pending.
	 *
	 * @param array<string, mixed> $changes From changes().
	 * @return bool
	 */
	private static function has_changes( array $changes ): bool {
		return ! empty( $changes['reset'] ) || ! empty( $changes['settings'] ) || ! empty( $changes['rules'] ) || null === $changes['meta'] || ! empty( $changes['meta'] );
	}

	/**
	 * Was the old plugin's data deleted since the last import? Either this
	 * plugin saw it gone (receipt `legacy_gone`, see note_legacy_gone()), or its
	 * `cfwc_rules` row is not the one imported from: its uninstall deletes that
	 * row and a reinstall creates a new one, with a new option_id.
	 *
	 * @param array<string, mixed> $receipt   Import receipt.
	 * @param int                  $legacy_id Current `cfwc_rules` row id (legacy_identity()).
	 * @return bool
	 */
	private static function legacy_reset( array $receipt, int $legacy_id ): bool {
		if ( ! empty( $receipt['legacy_gone'] ) ) {
			return true;
		}
		return isset( $receipt['legacy_id'] ) && (int) $receipt['legacy_id'] !== $legacy_id;
	}

	/**
	 * The option_id of the old plugin's `cfwc_rules` row, 0 when there is none,
	 * null when the query failed.
	 *
	 * @return int|null
	 */
	private static function legacy_identity(): ?int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The row id is not in the options cache.
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", 'cfwc_rules' ) );
		return '' !== (string) $wpdb->last_error ? null : (int) $id;
	}

	/**
	 * Running-mode check (cheap: both options are loaded already): after an
	 * import, the old plugin's data is gone (it was uninstalled). Mark the
	 * receipt, so a later reinstall of that plugin is never read as "everything
	 * was deleted there" (see changes()).
	 *
	 * @since 1.0.0
	 */
	public static function note_legacy_gone(): void {
		$receipt = self::receipt();
		if ( ! empty( $receipt ) && empty( $receipt['legacy_gone'] ) && ! self::has_legacy_data() ) {
			$receipt['legacy_gone'] = true;
			update_option( self::RECEIPT_OPTION, $receipt, true );
		}
	}

	/**
	 * Drop changes for posts that no longer exist. Null when a query failed.
	 *
	 * @param array<string, array<int, mixed>> $meta Changes by key and post.
	 * @return array<string, array<int, mixed>>|null
	 */
	private static function existing_posts_only( array $meta ): ?array {
		global $wpdb;

		$ids = array();
		foreach ( $meta as $posts ) {
			$ids += array_fill_keys( array_keys( $posts ), true );
		}
		if ( empty( $ids ) ) {
			return $meta;
		}

		$exists = array();
		foreach ( array_chunk( array_keys( $ids ), 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders built above.
			$found = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID IN ( {$placeholders} )", $chunk ) );
			if ( '' !== $wpdb->last_error ) {
				return null;
			}
			$exists += array_fill_keys( array_map( 'intval', (array) $found ), true );
		}

		foreach ( $meta as $key => $posts ) {
			$meta[ $key ] = array_intersect_key( $posts, $exists );
			if ( empty( $meta[ $key ] ) ) {
				unset( $meta[ $key ] );
			}
		}

		return $meta;
	}

	/**
	 * Hash of the old plugin's settings.
	 *
	 * @return string
	 */
	private static function settings_hash(): string {
		return md5( serialize( self::legacy_settings() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hash input only.
	}

	/**
	 * Hash of the old plugin's stored rules.
	 *
	 * @return string
	 */
	private static function rules_hash(): string {
		return md5( serialize( get_option( 'cfwc_rules', array() ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hash input only.
	}

	/**
	 * Claim the import lock (INSERT IGNORE: exactly one request wins). A lock
	 * older than LOCK_TTL is taken over, by one request only.
	 *
	 * @return bool
	 */
	private static function lock(): bool {
		global $wpdb;

		$now = (string) time();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock must bypass the options cache.
		$claimed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_OPTION, $now ) );
		if ( 1 === (int) $claimed ) {
			self::forget_cached_state();
			return true;
		}

		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
		if ( null === $held || ( (int) $now - (int) $held ) < self::LOCK_TTL ) {
			return false;
		}

		$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, self::LOCK_OPTION, (string) $held ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( 1 !== (int) $taken ) {
			return false;
		}
		self::forget_cached_state();
		return true;
	}

	/**
	 * Drop this request's cached copies of the import state, so the lock holder
	 * reads what the previous holder wrote rather than what this request saw
	 * when it started. (A persistent object cache was already updated by that
	 * write; this clears the per-request copies.)
	 */
	private static function forget_cached_state(): void {
		wp_cache_delete( 'alloptions', 'options' ); // The receipt is autoloaded.
		wp_cache_delete( self::RECEIPT_OPTION, 'options' );
		wp_cache_delete( self::MAP_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		JPWCF_Settings::flush_cache();
	}

	/**
	 * Release the import lock.
	 */
	private static function unlock(): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See lock().
	}

	/**
	 * Deactivate the old plugin on this site (filterable).
	 *
	 * Never network-wide: the import covers this site only, so switching the
	 * network off would leave every other site without fees. A network-activated
	 * old plugin is left to the network administrator.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when it was deactivated.
	 */
	public static function deactivate_legacy(): bool {
		$basename = self::legacy_basename();
		if ( '' === $basename ) {
			return false;
		}

		/**
		 * Deactivate Customs Fees for WooCommerce when switching over.
		 *
		 * @since 1.0.0
		 *
		 * @param bool $deactivate Default true.
		 */
		if ( ! apply_filters( 'jpwcf_auto_deactivate_legacy', true ) ) {
			return false;
		}

		if ( self::legacy_network_active() ) {
			return false;
		}

		if ( ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		deactivate_plugins( $basename, false, false );

		return '' === self::legacy_basename();
	}

	/**
	 * Bring the old plugin's data over.
	 *
	 * - MODE_FIRST (nothing imported yet): settings, rules, notice dismissals
	 *   and every product value. Product values fill gaps, or replace ours for
	 *   the posts the old plugin has a value for when it is the live one.
	 * - MODE_CHANGES: only what changed there since the last import - settings
	 *   and rules if they changed; per post and key, a changed value replaces
	 *   ours, a removed one removes ours, a new one fills a gap.
	 * - MODE_ALL ("Import again"): settings and rules replaced, every product
	 *   value the old plugin has replaces ours, and a value removed there since
	 *   the last import is removed here.
	 *
	 * No mode removes a value of ours for a product the old plugin never had.
	 *
	 * @since 1.0.0
	 *
	 * @param string                    $mode        A MODE_* constant.
	 * @param bool                      $legacy_live The old plugin is the live one (MODE_FIRST only).
	 * @param array<string, mixed>|null $changes     Precomputed changes() (MODE_CHANGES / MODE_ALL).
	 * @return array<string, mixed> The receipt, or an empty array when a read or
	 *                              write failed (no receipt change, so it is retried).
	 */
	public static function sync( string $mode, bool $legacy_live = false, ?array $changes = null ): array {
		// Without WooCommerce (a WordPress before 6.5 that does not enforce
		// Requires Plugins) tax classes and countries cannot be validated, so the
		// rules would be stored wrong. Not imported; retried once it is active.
		if ( ! class_exists( 'WooCommerce' ) ) {
			return array();
		}

		JPWCF_Settings::register();

		// Which `cfwc_rules` row this import reads (see legacy_reset()). Read
		// first: a baseline must never be recorded without it.
		$legacy_id = self::legacy_identity();
		if ( null === $legacy_id ) {
			return self::failed( 'data of Customs Fees for WooCommerce (read)' );
		}

		$receipt = self::receipt();
		if ( empty( $receipt ) || ! in_array( $mode, array( self::MODE_CHANGES, self::MODE_ALL ), true ) ) {
			$mode = self::MODE_FIRST;
		}

		if ( self::MODE_FIRST !== $mode ) {
			// Changes worked out by the caller are used only when they were read
			// against the same `cfwc_rules` row as this sync.
			if ( null === $changes || ( $changes['legacy_id'] ?? null ) !== $legacy_id ) {
				$changes = self::changes( $receipt, $legacy_id );
			}
			if ( null === $changes['meta'] || null === $changes['now'] ) {
				return self::failed( 'data of Customs Fees for WooCommerce (read)' );
			}
			$now = $changes['now'];
		} else {
			$now = self::legacy_meta_map();
			if ( null === $now ) {
				return self::failed( 'data of Customs Fees for WooCommerce (read)' );
			}
		}

		$partial = self::MODE_CHANGES === $mode;

		// Global settings.
		if ( ! $partial || $changes['settings'] ) {
			$settings = self::legacy_settings();
			update_option( JPWCF_Settings::OPTION, $settings );
			JPWCF_Settings::flush_cache();
			if ( ! self::persisted( JPWCF_Settings::OPTION, $settings ) ) {
				return self::failed( 'settings' );
			}
		}

		// Rules, normalised here rather than only by the option sanitiser on the
		// way in: a rule without a rule_id gets a random one, so the value
		// persisted() compares must be the one that was written.
		$write_rules = ! $partial || $changes['rules'];
		if ( ( ! empty( $changes['reset'] ) || self::MODE_ALL === $mode ) && empty( get_option( 'cfwc_rules', array() ) ) ) {
			// An empty rule list there never replaces ours after a reinstall, and
			// never on "Import again" (which has no other way to tell a reinstall
			// it already settled from a deliberate clear-out; rules here are
			// deleted in the editor).
			$write_rules = false;
		}
		if ( $write_rules ) {
			$rules = self::legacy_rules();
			update_option( JPWCF_Settings::RULES_OPTION, $rules );
			JPWCF_Settings::flush_cache();
			if ( ! self::persisted( JPWCF_Settings::RULES_OPTION, $rules ) ) {
				return self::failed( 'rules' );
			}
			JPWCF_Calculator::refresh_cycle_notice( JPWCF_Settings::get_rules() );
		}

		// Notice dismissals, so nothing the merchant already closed comes back.
		if ( self::MODE_FIRST === $mode ) {
			$dismissed = JPWCF_Notices::dismissed();
			if ( get_option( 'cfwc_dismissed_setup_notice' ) ) {
				$dismissed['setup'] = true;
			}
			if ( get_option( 'cfwc_dismissed_setup_status_notice' ) ) {
				$dismissed['setup_status'] = true;
			}
			$signature = get_option( 'cfwc_dismissed_broken_dependency', '' );
			if ( is_string( $signature ) && '' !== $signature ) {
				$dismissed['broken_dependency'] = sanitize_key( $signature );
			}
			update_option( JPWCF_Notices::OPTION, $dismissed, false );
		}

		// Product values.
		$written = array();
		foreach ( array_keys( self::meta_keys() ) as $key ) {
			$replace = array();
			$fill    = array();
			$remove  = array();

			if ( self::MODE_FIRST === $mode ) {
				if ( $legacy_live ) {
					$replace = $now[ $key ];
				} else {
					$fill = $now[ $key ];
				}
			} else {
				foreach ( $changes['meta'][ $key ] ?? array() as $post_id => $change ) {
					if ( null === $change['to'] ) {
						$remove[] = (int) $post_id;
					} elseif ( null === $change['from'] && ! $partial ) {
						$replace[ (int) $post_id ] = $change['to'];
					} elseif ( null === $change['from'] ) {
						$fill[ (int) $post_id ] = $change['to'];
					} else {
						$replace[ (int) $post_id ] = $change['to'];
					}
				}
				if ( ! $partial ) {
					// "Import again": every value the old plugin has wins.
					$replace += $now[ $key ];
				}
			}

			$a = self::write_meta( $key, $replace, $remove, false );
			$b = null === $a ? null : self::write_meta( $key, $fill, array(), true );
			if ( null === $a || null === $b ) {
				delete_transient( JPWCF_Notices::STATS_TRANSIENT );
				return self::failed( 'product values' );
			}
			$written[ $key ] = $a + $b;
		}

		delete_transient( JPWCF_Notices::STATS_TRANSIENT );

		update_option( self::MAP_OPTION, $now, false );
		if ( ! self::persisted( self::MAP_OPTION, $now ) ) {
			return self::failed( 'import record' );
		}

		$base = $partial ? $receipt : array(
			'imported_at'    => time(),
			'source_version' => sanitize_text_field( (string) get_option( 'cfwc_version', '' ) ),
			'hs_codes'       => $written[ JPWCF_Product_Data::META_HS ],
			'origins'        => $written[ JPWCF_Product_Data::META_ORIGIN ],
		);
		unset( $base['refresh'], $base['fingerprint'], $base['legacy_gone'] );
		$base['legacy_id'] = $legacy_id;
		if ( $partial ) {
			$base['refreshed_at'] = time();
		}
		$base['rules']         = count( JPWCF_Settings::get_rules() );
		$base['settings_hash'] = self::settings_hash();
		$base['rules_hash']    = self::rules_hash();

		update_option( self::RECEIPT_OPTION, $base, true );
		if ( ! self::persisted( self::RECEIPT_OPTION, $base ) ) {
			return self::failed( 'import receipt' );
		}

		return $base;
	}

	/**
	 * The old plugin's global settings in this plugin's shape (unsanitised).
	 *
	 * @return array<string, mixed>
	 */
	private static function legacy_settings(): array {
		return array(
			'default_origin'        => (string) get_option( 'cfwc_default_origin', 'store' ),
			'custom_default_origin' => (string) get_option( 'cfwc_custom_default_origin', '' ),
			'use_original_price'    => (string) get_option( 'cfwc_use_original_price', 'no' ),
			'valuation_method'      => (string) get_option( 'cfwc_valuation_method', 'fob' ),
			'insurance_method'      => (string) get_option( 'cfwc_insurance_method', 'disabled' ),
			'insurance_percentage'  => get_option( 'cfwc_insurance_percentage', 2 ),
		);
	}

	/**
	 * The old plugin's rules, normalised (tie-break scores kept).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function legacy_rules(): array {
		$legacy = get_option( 'cfwc_rules', array() );
		return JPWCF_Settings::sanitize_rules( is_array( $legacy ) ? self::with_legacy_spec( $legacy ) : array() );
	}

	/**
	 * Does the stored option hold what was written? update_option() returns
	 * false both for a failed write and for an unchanged value, so compare what
	 * is stored with the value after the option's own sanitiser. The value must
	 * already be sanitised wherever the sanitiser is not deterministic (new
	 * rule ids), so that a second pass leaves it unchanged.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Value written.
	 * @return bool
	 */
	private static function persisted( string $option, $value ): bool {
		// phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Serialised scalars may come back as strings.
		return get_option( $option ) == sanitize_option( $option, $value );
	}

	/**
	 * Log a failed import step.
	 *
	 * @param string $step What failed.
	 * @return array<string, mixed> Empty (no receipt).
	 */
	private static function failed( string $step ): array {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error(
				sprintf( 'Import from Customs Fees for WooCommerce stopped: the %s could not be saved, so nothing was switched over and the import will be retried.', $step ),
				array( 'source' => 'jezpress-woo-custom-fees' )
			);
		}
		return array();
	}

	/**
	 * Tag each legacy rule whose tie-break score the normalised rule would not
	 * reproduce (a preset applied but never re-saved, a pre-1.1.4 rule) with the
	 * original score, so matching rules keep their old order.
	 *
	 * @param array<int|string, mixed> $rules Legacy rules.
	 * @return array<int|string, mixed>
	 */
	private static function with_legacy_spec( array $rules ): array {
		foreach ( $rules as $key => $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}

			// What the original scored, from the raw fields.
			$legacy = ( ! empty( $rule['to_country'] ) ? 10 : 0 ) + ( ( ! empty( $rule['from_country'] ) || ! empty( $rule['country'] ) ) ? 5 : 0 );

			// What the normalised rule scores (same precedence as normalize_rule()).
			$to       = (string) ( $rule['to_country'] ?? $rule['country'] ?? '' );
			$from     = (string) ( $rule['from_country'] ?? $rule['origin_country'] ?? '' );
			$computed = ( '' !== $to ? 10 : 0 ) + ( ( '' !== $from || '' !== $to ) ? 5 : 0 );

			if ( $legacy !== $computed ) {
				$rules[ $key ]['legacy_spec'] = $legacy;
			}
		}
		return $rules;
	}

	/**
	 * Our meta key => the old plugin's.
	 *
	 * @return array<string, string>
	 */
	private static function meta_keys(): array {
		return array(
			JPWCF_Product_Data::META_HS     => JPWCF_Product_Data::LEGACY_META_HS,
			JPWCF_Product_Data::META_ORIGIN => JPWCF_Product_Data::LEGACY_META_ORIGIN,
		);
	}

	/**
	 * The old plugin's product values, by our key and post (lowest meta_id per
	 * post, the row get_post_meta( ..., true ) returns). Null when a query failed.
	 *
	 * @return array<string, array<int, string>>|null
	 */
	private static function legacy_meta_map(): ?array {
		global $wpdb;

		$map = array();
		foreach ( self::meta_keys() as $key => $legacy ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bulk read of one key.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY meta_id ASC", $legacy ), ARRAY_A );
			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				return null;
			}

			$map[ $key ] = array();
			foreach ( $rows as $row ) {
				$post_id = (int) $row['post_id'];
				if ( $post_id > 0 && ! isset( $map[ $key ][ $post_id ] ) ) {
					$map[ $key ][ $post_id ] = (string) $row['meta_value'];
				}
			}
		}

		return $map;
	}

	/**
	 * Write one of our product meta keys in bulk: replace (or, with $fill_only,
	 * add only where a post has no row of ours) the values in $set, and remove
	 * ours for the posts in $remove. Posts in neither are never touched.
	 *
	 * @param string             $key       Our meta key.
	 * @param array<int, string> $set       Post id => value.
	 * @param array<int, int>    $remove    Post ids.
	 * @param bool               $fill_only Only add where ours is missing.
	 * @return int|null Rows inserted, or null when a query failed.
	 */
	private static function write_meta( string $key, array $set, array $remove, bool $fill_only ): ?int {
		global $wpdb;

		$touched = array_values( array_unique( array_merge( array_map( 'intval', array_keys( $set ) ), array_map( 'intval', $remove ) ) ) );
		if ( empty( $touched ) ) {
			return 0;
		}

		try {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Bulk write; placeholders built per chunk; caches invalidated in finally.
			$have = array();
			foreach ( array_chunk( $touched, 500 ) as $chunk ) {
				$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$params       = array_merge( array( $key ), $chunk );
				if ( $fill_only ) {
					$found = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ( {$placeholders} )", $params ) );
					if ( '' !== $wpdb->last_error ) {
						return null;
					}
					$have += array_fill_keys( array_map( 'intval', (array) $found ), true );
				} elseif ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ( {$placeholders} )", $params ) ) ) {
					return null;
				}
			}

			$copied = 0;
			foreach ( array_chunk( array_diff_key( $set, $have ), 200, true ) as $chunk ) {
				$values = array();
				$params = array();
				foreach ( $chunk as $post_id => $value ) {
					$values[] = '(%d, %s, %s)';
					array_push( $params, (int) $post_id, $key, (string) $value );
				}
				$sql = "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ',', $values );
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built above, one set per row.
				$result = $wpdb->query( $wpdb->prepare( $sql, $params ) );
				if ( false === $result ) {
					return null;
				}
				$copied += (int) $result;
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			return $copied;
		} finally {
			// The rows changed under the object cache (persistent caches included).
			if ( function_exists( 'wp_cache_delete_multiple' ) ) {
				wp_cache_delete_multiple( $touched, 'post_meta' );
			} else {
				foreach ( $touched as $post_id ) {
					wp_cache_delete( $post_id, 'post_meta' );
				}
			}
		}
	}

	/**
	 * Admin-post handler: "Switch now" / "Re-import".
	 *
	 * @since 1.0.0
	 */
	public static function handle_admin_post(): void {
		check_admin_referer( self::ACTION );

		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'jezpress-woo-custom-fees' ), '', array( 'response' => 403 ) );
		}

		$status        = 'nothing';
		$legacy_active = '' !== self::legacy_basename();

		if ( self::has_legacy_data() ) {
			if ( ! self::lock() ) {
				wp_safe_redirect( add_query_arg( 'jpwcf_import', 'busy', JPWCF_Admin::page_url( 'overview' ) ) );
				exit;
			}
			// "Switch now" brings over what changed there since the last import;
			// "Import again" (old plugin already off) takes all of its values.
			$mode   = $legacy_active ? self::MODE_CHANGES : self::MODE_ALL;
			$status = empty( self::sync( $mode, $legacy_active ) ) ? 'failed' : 'imported';
			self::unlock();
		}

		if ( 'failed' !== $status && '' !== self::legacy_basename() ) {
			if ( self::deactivate_legacy() ) {
				$status = 'switched';
			} else {
				self::flag_refresh();
				if ( self::legacy_network_active() ) {
					$status = 'network';
				}
			}
		}

		wp_safe_redirect( add_query_arg( 'jpwcf_import', $status, JPWCF_Admin::page_url( 'overview' ) ) );
		exit;
	}

	/**
	 * Notice while the old plugin is still active (this plugin is paused).
	 *
	 * @since 1.0.0
	 */
	public static function paused_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'JezPress Woo Custom Fees is paused.', 'jezpress-woo-custom-fees' ); ?></strong>
				<?php if ( self::legacy_network_active() ) : ?>
					<?php esc_html_e( 'Customs Fees for WooCommerce is network-activated, so it keeps calculating the fees on every site. To switch over, activate this plugin on each site that charges customs fees, then have a network administrator deactivate Customs Fees for WooCommerce in Network Admin > Plugins. Each site then brings over whatever changed there on its next page load.', 'jezpress-woo-custom-fees' ); ?>
				<?php else : ?>
					<?php esc_html_e( 'Customs Fees for WooCommerce is still active, so it keeps calculating the fees. Switch over to import its latest rules and products and deactivate it in one step.', 'jezpress-woo-custom-fees' ); ?>
				<?php endif; ?>
			</p>
			<?php if ( current_user_can( 'activate_plugins' ) && ! self::legacy_network_active() ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
					<?php wp_nonce_field( self::ACTION ); ?>
					<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Switch now', 'jezpress-woo-custom-fees' ); ?></button></p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}
