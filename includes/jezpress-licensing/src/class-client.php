<?php
/**
 * One registered plugin: its key, its licence state and its update hooks.
 *
 * FAIL-OPEN. Nothing here, and nothing a plugin builds on it, may switch a
 * feature off. The licence state decides two things only: what the admin is
 * told, and - on the server - whether a new version is handed out. A lapsed,
 * revoked, unrecognised or unreachable licence leaves every feature running.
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
 * Client class
 *
 * @since 1.0.0
 */
final class Client {

	/**
	 * Revalidate a licence when its last check is older than this.
	 *
	 * @var int
	 */
	public const RECHECK_AFTER = 43200;

	/**
	 * Update-info cache lifetime.
	 *
	 * @var int
	 */
	private const UPDATE_CACHE = 43200;

	/**
	 * How long a failed or refused update check is remembered. The check runs
	 * inside wp_update_plugins(), which admin-ajax requests can trigger; without
	 * this, an outage costs a 10-second wait per JezPress plugin each time.
	 *
	 * @var int
	 */
	private const REFUSAL_CACHE = 3600;

	/**
	 * Error codes that mean "this key is not good for this plugin". '' covers a
	 * plain `valid: false` with no code.
	 *
	 * @var array<int, string>
	 */
	private const REFUSALS = array( '', 'invalid_license', 'license_revoked', 'license_not_found', 'plugin_not_licensed', 'plugin_not_covered', 'activation_limit_reached', 'activation_limit', 'license_disabled' );

	/**
	 * Plugin slug on JezPress.
	 *
	 * @var string
	 */
	private string $slug;

	/**
	 * Absolute path to the main plugin file.
	 *
	 * @var string
	 */
	private string $file;

	/**
	 * Display name.
	 *
	 * @var string
	 */
	private string $name;

	/**
	 * Installed version.
	 *
	 * @var string
	 */
	private string $version;

	/**
	 * Does the plugin's catalogue entry need a key for updates?
	 *
	 * @var bool
	 */
	private bool $requires_license;

	/**
	 * Server base URL.
	 *
	 * @var string
	 */
	private string $api_url;

	/**
	 * Option holding the pre-library per-plugin record.
	 *
	 * @var string
	 */
	private string $legacy_option;

	/**
	 * Optional reader for a non-standard legacy record.
	 *
	 * @var callable|null
	 */
	private $legacy_reader;

	/**
	 * Where the plugin's licence panel lives.
	 *
	 * @var string
	 */
	private string $settings_url;

	/**
	 * Memoised legacy key for this request.
	 *
	 * @var string|null
	 */
	private ?string $legacy_key = null;

	/**
	 * In-memory update info for this request.
	 *
	 * @var \stdClass|null
	 */
	private ?\stdClass $update_info = null;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args See Library::register().
	 */
	public function __construct( array $args ) {
		$this->slug             = sanitize_title( (string) ( $args['slug'] ?? '' ) );
		$this->file             = (string) ( $args['file'] ?? '' );
		$this->name             = sanitize_text_field( (string) ( $args['name'] ?? $this->slug ) );
		$this->version          = sanitize_text_field( (string) ( $args['version'] ?? '' ) );
		$this->requires_license = (bool) ( $args['requires_license'] ?? true );
		$this->settings_url     = (string) ( $args['settings_url'] ?? '' );
		$this->legacy_option    = (string) ( $args['legacy_option'] ?? Legacy_Record::option_name( $this->slug ) );
		$this->legacy_reader    = isset( $args['legacy_key'] ) && is_callable( $args['legacy_key'] ) ? $args['legacy_key'] : null;

		$api_url       = isset( $args['api_url'] ) ? esc_url_raw( (string) $args['api_url'] ) : '';
		$this->api_url = 0 === strpos( $api_url, 'https://' ) ? rtrim( $api_url, '/' ) : Api::DEFAULT_URL;
	}

	/**
	 * Register this plugin's WordPress hooks.
	 *
	 * Not wrapped in is_admin(): WP-Cron auto-updates need the update filters.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function hook(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_package_options', array( $this, 'refresh_package' ) );
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'handle_manual_check' ) );
		add_action( 'upgrader_process_complete', array( $this, 'after_upgrade' ), 10, 2 );
	}

	/**
	 * Slug on JezPress.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function slug(): string {
		return $this->slug;
	}

	/**
	 * Display name.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * Licence panel URL, or '' when the plugin did not give one.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function settings_url(): string {
		return $this->settings_url;
	}

	/**
	 * Does the catalogue entry need a key?
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function requires_license(): bool {
		return $this->requires_license;
	}

	/**
	 * Installed version.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function version(): string {
		if ( '' === $this->version ) {
			$header        = $this->header();
			$this->version = '' !== $header['Version'] ? $header['Version'] : '0.0.0';
		}

		return $this->version;
	}

	/**
	 * Plugin basename, e.g. slug/slug.php.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function basename(): string {
		return plugin_basename( $this->file );
	}

	/**
	 * The key this plugin uses right now.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function key(): string {
		return $this->resolve()['key'];
	}

	/**
	 * Where the key comes from: site, legacy or none.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function key_source(): string {
		return $this->resolve()['source'];
	}

	/**
	 * The pre-library per-plugin key, read-only.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function legacy_key(): string {
		if ( null === $this->legacy_key ) {
			$key = '';

			if ( null !== $this->legacy_reader ) {
				$read = call_user_func( $this->legacy_reader );
				$key  = is_string( $read ) ? Library::sanitize_key( $read ) : '';
			}

			$this->legacy_key = '' !== $key ? $key : Legacy_Record::key( $this->slug, $this->legacy_option );
		}

		return $this->legacy_key;
	}

	/**
	 * Option holding the pre-library record.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function legacy_option(): string {
		return $this->legacy_option;
	}

	/**
	 * Pick the key: the site-wide key first, this plugin's earlier key as fallback.
	 *
	 * The site key is skipped only when the server has refused it FOR THIS PLUGIN
	 * and an earlier key exists - e.g. a key scoped to a different plugin. Then
	 * this plugin keeps updating on the key it already had instead of stopping.
	 * The refusal is forgotten when the site key is set again.
	 *
	 * @since 1.0.0
	 *
	 * @return array{key: string, source: string}
	 */
	private function resolve(): array {
		$site   = Library::site_key();
		$legacy = $this->legacy_key();

		if ( '' !== $site && ! ( '' !== $legacy && self::hash( $site ) === $this->stored()['site_refused'] ) ) {
			return array(
				'key'    => $site,
				'source' => 'site',
			);
		}

		if ( '' !== $legacy ) {
			return array(
				'key'    => $legacy,
				'source' => 'legacy',
			);
		}

		return array(
			'key'    => '',
			'source' => 'none',
		);
	}

	/**
	 * Licence status, for display. Never gates a feature.
	 *
	 * active    - the server confirmed the key, unexpired.
	 * expired   - the expiry date has passed (from the server's date, not a guess).
	 * invalid   - the server refused the key (revoked, unknown, wrong plugin).
	 * mismatch  - the key is fine but not activated for this site's address.
	 * unknown   - the server has not answered for longer than the offline grace.
	 * unchecked - a key is present but has not been checked yet.
	 * none      - no key on this site.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function status(): string {
		$resolved = $this->resolve();

		if ( '' === $resolved['key'] ) {
			return 'none';
		}

		$stored = $this->stored();

		if ( self::hash( $resolved['key'] ) !== $stored['key_hash'] || '' === $stored['state'] ) {
			return 'unchecked';
		}

		if ( $stored['last_ok'] > 0 && time() - $stored['last_ok'] > Library::OFFLINE_GRACE ) {
			return 'unknown';
		}

		// Only an active record is aged by date. A refusal says what it is; a key
		// revoked after an old expiry passed is revoked, not expired.
		if ( 'active' === $stored['state'] && Api::is_past( $stored['expires_at'] ) ) {
			return 'expired';
		}

		return $stored['state'];
	}

	/**
	 * Status in the three values JezPress Manager understands.
	 *
	 * @since 1.0.0
	 *
	 * @return string active|expired|inactive
	 */
	public function manager_status(): string {
		$status = $this->status();

		if ( in_array( $status, array( 'active', 'unchecked' ), true ) ) {
			return 'active';
		}

		return 'expired' === $status ? 'expired' : 'inactive';
	}

	/**
	 * Will the server most likely hand this site new versions?
	 *
	 * Display only. Optimistic while unchecked or unreachable.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function has_update_access(): bool {
		if ( ! $this->requires_license ) {
			return true;
		}

		return in_array( $this->status(), array( 'active', 'unchecked', 'unknown' ), true );
	}

	/**
	 * The stored state record, with defaults filled in.
	 *
	 * @since 1.0.0
	 *
	 * @return array{key_hash: string, source: string, state: string, expires_at: string, customer: string, email: string, error: string, message: string, transport_error: string, site_url: string, last_check: int, last_ok: int, activation_tried: string, tried_url: string, site_refused: string, activation: string}
	 */
	public function stored(): array {
		$defaults = array(
			'key_hash'         => '',
			'source'           => '',
			'state'            => '',
			'expires_at'       => '',
			'customer'         => '',
			'email'            => '',
			'error'            => '',
			'message'          => '',
			'transport_error'  => '',
			'site_url'         => '',
			'last_check'       => 0,
			'last_ok'          => 0,
			'activation_tried' => '',
			'tried_url'        => '',
			'site_refused'     => '',
			'activation'       => '',
		);

		$stored = get_option( $this->state_option() );
		$stored = is_array( $stored ) ? array_intersect_key( $stored, $defaults ) : array();

		foreach ( $defaults as $field => $default ) {
			$stored[ $field ] = is_int( $default )
				? (int) ( $stored[ $field ] ?? 0 )
				: ( is_scalar( $stored[ $field ] ?? null ) ? (string) $stored[ $field ] : '' );
		}

		return $stored;
	}

	/**
	 * Is the last check older than RECHECK_AFTER?
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_stale(): bool {
		return '' !== $this->key() && time() - $this->stored()['last_check'] > self::RECHECK_AFTER;
	}

	/**
	 * Validate the current key with the server and store what it says.
	 *
	 * A site key is activated automatically, once, when the server says this
	 * plugin has no activation for it - so a plugin installed after
	 * `wp jezpress-license set` picks the key up on its first check. Once more
	 * after the site's address changes only in scheme or `www.` (a move to
	 * https), never after a change of host (a staging clone). A staff (legacy)
	 * key is never auto-activated.
	 *
	 * @since 1.0.0
	 *
	 * @return string The status afterwards.
	 */
	public function check(): string {
		$resolved = $this->resolve();

		if ( '' === $resolved['key'] ) {
			return 'none';
		}

		$hash   = self::hash( $resolved['key'] );
		$stored = $this->stored();

		// A record written before `tried_url` existed knows only `site_url`, the
		// address of its last check. Move it into `tried_url` now, before record()
		// overwrites `site_url` - even an outage on this check would otherwise lose
		// the old address and with it the one https/www recovery.
		if ( '' === $stored['tried_url'] && '' !== $stored['site_url'] && ( $hash === $stored['activation_tried'] || in_array( $this->activation_known( $resolved['key'] ), array( 'held', 'pending' ), true ) ) ) {
			$this->patch( array( 'tried_url' => $stored['site_url'] ) );
		}

		$reply = Api::licence( $this->api_url, 'validate', $resolved['key'], $this->slug, $this->version() );

		if ( 'site' === $resolved['source'] && $reply instanceof \stdClass && $this->may_auto_activate( $hash ) ) {
			$parsed = Api::parse_licence_reply( $reply );

			if ( in_array( $parsed['state'], array( 'invalid', 'mismatch' ), true ) ) {
				$this->patch(
					array(
						'activation_tried' => $hash,
						'tried_url'        => Library::site_url(),
					)
				);
				$reply = $this->send_activation( $resolved['key'] );
			}
		}

		return $this->record( $resolved, $reply );
	}

	/**
	 * May check() activate this key itself?
	 *
	 * @since 1.0.0
	 *
	 * @param string $hash Key fingerprint.
	 * @return bool
	 */
	private function may_auto_activate( string $hash ): bool {
		$stored = $this->stored();
		$here   = Library::site_url();
		$tried  = $stored['tried_url'];

		// Never on a different site. Whatever else the record says, an attempt
		// recorded at another host is a database copied to a clone, and a clone
		// must not take an activation by itself.
		if ( '' !== $tried && self::identity( $tried ) !== self::identity( $here ) ) {
			return false;
		}

		// Not attempted for this key here yet: a plugin installed after the key
		// was set, or a key renewed after being saved while expired.
		if ( $stored['activation_tried'] !== $hash ) {
			return true;
		}

		// Attempted already: once more only after an http->https or `www` move.
		return '' !== $tried && $tried !== $here;
	}

	/**
	 * A site address without its scheme or a leading `www.`: what stays the same
	 * when a site moves to https or adds `www`, and changes for a clone.
	 *
	 * @since 1.0.0
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function identity( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );

		return preg_replace( '/^www\./', '', $host ) . $path;
	}

	/**
	 * Activate a key for this plugin now. Used by Library::set_site_key(),
	 * BEFORE the key is saved: the key is only kept once the server accepts it.
	 *
	 * @since 1.0.0
	 *
	 * @param string|null $key Key to activate; null means the saved site key.
	 * @return array{state: string, message: string, transport: bool}
	 */
	public function activate_site_key( ?string $key = null ): array {
		$key = null === $key ? Library::site_key() : $key;

		if ( '' === $key ) {
			return array(
				'state'     => 'none',
				'message'   => '',
				'transport' => false,
			);
		}

		$reply  = $this->send_activation( $key );
		$status = $this->record(
			array(
				'key'    => $key,
				'source' => 'site',
			),
			$reply,
			false
		);
		$stored = $this->stored();

		// Remember the attempt only when the server gave a definite answer. After
		// an expired key's refusal, renewal must still be able to activate it.
		$fields = array();

		if ( '' === $stored['transport_error'] ) {
			if ( in_array( $stored['state'], array( 'active', 'invalid', 'mismatch' ), true ) ) {
				$fields['activation_tried'] = self::hash( $key );
				$fields['tried_url']        = Library::site_url();
			} elseif ( 'expired' === $stored['state'] ) {
				// Saved while expired: whatever an earlier attempt concluded, the first
				// check after renewal must be free to activate it - here only, because
				// `tried_url` still pins the attempt to this site (may_auto_activate()).
				$fields['activation_tried'] = '';
				$fields['tried_url']        = Library::site_url();
			}

			// The server recognises a key it refused before (its scope was widened,
			// say) - active, or expired and awaiting renewal. Lift the refusal, or
			// resolve() keeps choosing the earlier key and this plugin never moves
			// onto the site key.
			if ( in_array( $stored['state'], array( 'active', 'expired' ), true ) && self::hash( $key ) === $stored['site_refused'] ) {
				$fields['site_refused'] = '';
			}

		}

		if ( array() !== $fields ) {
			$this->patch( $fields );
		}

		return array(
			'state'     => '' !== $stored['transport_error'] ? 'unchecked' : $stored['state'],
			'message'   => '' !== $stored['transport_error'] ? $stored['transport_error'] : $stored['message'],
			'transport' => '' !== $stored['transport_error'],
		);
	}

	/**
	 * Release this plugin's activation of its current key, leaving the site key
	 * and every other plugin alone. It is not re-activated automatically; the
	 * panel's "Activate for this site" or `wp jezpress-license set` does that.
	 *
	 * @since 1.0.0
	 *
	 * @return string released | not_confirmed | subfolder | no_key
	 */
	public function deactivate_here(): string {
		$key = $this->key();

		if ( '' === $key ) {
			return 'no_key';
		}

		if ( ! Library::release_is_safe() ) {
			return 'subfolder';
		}

		if ( ! $this->release( $key ) ) {
			return 'not_confirmed';
		}

		$this->mark_released( $key );

		return 'released';
	}

	/**
	 * Record that the server no longer holds this site's activation of a key:
	 * confirmed released, or a validate answered "not activated here".
	 *
	 * The display state reads 'mismatch' and check() does not re-activate it by
	 * itself. The knowledge 'none' (see activation_known()) is what a retried
	 * removal reads to skip this plugin.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Key.
	 * @return void
	 */
	public function mark_released( string $key ): void {
		$this->patch(
			array(
				'key_hash'         => self::hash( $key ),
				'state'            => 'mismatch',
				'activation_tried' => self::hash( $key ),
				'tried_url'        => Library::site_url(),
				'site_url'         => Library::site_url(),
				'last_check'       => time(),
				'activation'       => $this->with_knowledge( $key, 'none' ),
			)
		);
		$this->clear_update_cache();
	}

	/**
	 * Mark an activation of a key as possibly held: sent, answer unknown.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Key.
	 * @param bool   $pin Also pin the attempt to this address (a rollback, where
	 *                    the snapshot it restored may predate the attempt).
	 * @return void
	 */
	public function mark_pending( string $key, bool $pin = false ): void {
		$fields = array( 'activation' => $this->with_knowledge( $key, 'pending' ) );

		if ( $pin ) {
			$fields['tried_url'] = Library::site_url();
			$fields['site_url']  = Library::site_url();
		}

		$this->patch( $fields );
	}

	/**
	 * Record that the server holds no activation of a key here, touching nothing
	 * else - for a replaced key, whose release must not rewrite the display
	 * state that now describes the new key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Key.
	 * @return void
	 */
	public function mark_gone( string $key ): void {
		$this->patch( array( 'activation' => $this->with_knowledge( $key, 'none' ) ) );
	}

	/**
	 * What this site knows about its activation of a key, at its current address.
	 *
	 * held    - the server confirmed it (an active reply).
	 * pending - an activation was sent and no answer arrived; the server may hold it.
	 * none    - never activated, refused, or confirmed released.
	 * ''      - nothing recorded for this key at this address.
	 *
	 * Kept in its own field. Licence checks set it only from an answer that
	 * proves something ("active" -> held, "not activated here" -> none). An
	 * expired or invalid answer proves neither, so it leaves the knowledge alone.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public function activation_known( string $key ): string {
		$stored  = $this->stored();
		$entries = self::knowledge_entries( $stored['activation'] );
		$marker  = self::hash( $key . '|' . Library::site_url() );

		if ( isset( $entries[ $marker ] ) ) {
			return $entries[ $marker ];
		}

		// A record written before this field existed: an activation attempt for
		// this key here means the server may hold one. Removal must ask.
		if ( self::hash( $key ) === $stored['activation_tried'] && self::hash( $key ) === $stored['key_hash'] ) {
			return 'pending';
		}

		return '';
	}

	/**
	 * The knowledge field with one key/address pair updated. Each pair has its
	 * own entry, so recording an attempt with key B never overwrites what is
	 * known about key A (a failed replacement keeps A).
	 *
	 * @since 1.0.0
	 *
	 * @param string      $key   Key.
	 * @param string      $what  held | pending | none.
	 * @param string|null $field Field to update; null reads the stored one.
	 * @return string
	 */
	private function with_knowledge( string $key, string $what, ?string $field = null ): string {
		$entries = self::knowledge_entries( null === $field ? $this->stored()['activation'] : $field );
		$marker  = self::hash( $key . '|' . Library::site_url() );

		unset( $entries[ $marker ] );
		$entries[ $marker ] = $what;

		// Bounded history, but an entry saying the server holds or may hold an
		// activation ('held', 'pending') is never dropped: losing it would let
		// "Remove key" skip a live activation. Oldest 'none' entries go first, and
		// only a site with more than 32 possibly-held pairs ever drops one of those.
		foreach ( array( 'none', 'pending' ) as $evictable ) {
			foreach ( $entries as $m => $w ) {
				if ( count( $entries ) <= ( 'none' === $evictable ? 8 : 32 ) ) {
					break;
				}
				if ( $w === $evictable && $m !== $marker ) {
					unset( $entries[ $m ] );
				}
			}
		}

		$out = array();

		foreach ( $entries as $m => $w ) {
			$out[] = $m . ':' . $w;
		}

		return implode( ';', $out );
	}

	/**
	 * Decode the activation knowledge field.
	 *
	 * @since 1.0.0
	 *
	 * @param string $field Stored field.
	 * @return array<string, string> Marker => held|pending|none.
	 */
	private static function knowledge_entries( string $field ): array {
		$entries = array();

		foreach ( array_filter( explode( ';', $field ) ) as $entry ) {
			$parts = explode( ':', $entry, 2 );

			if ( 2 === count( $parts ) && in_array( $parts[1], array( 'held', 'pending', 'none' ), true ) ) {
				$entries[ $parts[0] ] = $parts[1];
			}
		}

		return $entries;
	}

	/**
	 * Send an activation, keeping the activation knowledge honest.
	 *
	 * 'pending' is written BEFORE the request: once it is sent the server may
	 * hold the activation even if the reply never arrives. An active reply makes
	 * it 'held'. A definite refusal (expired, invalid, not covered) restores what
	 * was known before - it proves no activation was ADDED, not that an earlier
	 * one is absent. A transport failure leaves it 'pending'.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Key.
	 * @return \stdClass|\WP_Error
	 */
	private function send_activation( string $key ): \stdClass|\WP_Error {
		$before = $this->activation_known( $key );

		// Where the attempt came from is recorded BEFORE it is sent, like the
		// pending mark: a lost reply must still pin it to this site, or a clone of
		// this database could pass may_auto_activate()'s same-site rule.
		$this->patch(
			array(
				'activation' => $this->with_knowledge( $key, 'pending' ),
				'tried_url'  => Library::site_url(),
			)
		);

		$reply = Api::licence( $this->api_url, 'activate', $key, $this->slug, $this->version() );

		if ( $reply instanceof \stdClass ) {
			$state = Api::parse_licence_reply( $reply )['state'];

			if ( 'active' === $state ) {
				$this->patch( array( 'activation' => $this->with_knowledge( $key, 'held' ) ) );
			} elseif ( 'unreadable' !== $state ) {
				$this->patch( array( 'activation' => $this->with_knowledge( $key, '' === $before ? 'none' : $before ) ) );
			}
		}

		return $reply;
	}

	/**
	 * Does the server still hold this site's activation of a key? Validate only:
	 * never activates.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Key.
	 * @return bool|null Null when the server could not give an answer.
	 */
	public function is_activated_here( string $key ): ?bool {
		$reply = Api::licence( $this->api_url, 'validate', $key, $this->slug, $this->version() );

		if ( ! $reply instanceof \stdClass ) {
			return null;
		}

		$state = Api::parse_licence_reply( $reply )['state'];

		if ( 'mismatch' === $state ) {
			return false;
		}

		return 'unreadable' === $state ? null : true;
	}

	/**
	 * Free this site's activation of a key on the server.
	 *
	 * The server keys activations on scheme and host only, so callers must check
	 * Library::release_is_safe() first: from a subfolder install this would free
	 * the activation of whatever site owns that host - production, for a clone.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Key to release.
	 * @return bool True when the server confirmed it.
	 */
	public function release( string $key ): bool {
		$reply = Api::licence( $this->api_url, 'deactivate', $key, $this->slug, $this->version() );

		return $reply instanceof \stdClass && ! empty( $reply->success );
	}

	/**
	 * Store a server reply against the key it was about.
	 *
	 * A transport failure keeps the last known state: an outage must not change
	 * what the site believes. Only `last_check` moves, so the next check waits
	 * its turn instead of firing on every request.
	 *
	 * @since 1.0.0
	 *
	 * @param array{key: string, source: string} $resolved The key used.
	 * @param \stdClass|\WP_Error                $reply    Server reply.
	 * @param bool                               $fallback Retry on the legacy key when the site key is refused.
	 * @return string Status afterwards.
	 */
	private function record( array $resolved, \stdClass|\WP_Error $reply, bool $fallback = true ): string {
		$hash   = self::hash( $resolved['key'] );
		$stored = $this->stored();

		if ( $stored['key_hash'] !== $hash ) {
			// A different key: the old answer says nothing about this one.
			$stored = array_merge(
				$stored,
				array(
					'key_hash'   => $hash,
					'state'      => '',
					'expires_at' => '',
					'customer'   => '',
					'email'      => '',
					'error'      => '',
					'message'    => '',
					'last_ok'    => 0,
				)
			);
		}

		$stored['source']     = $resolved['source'];
		$stored['site_url']   = Library::site_url();
		$stored['last_check'] = time();

		$parsed = $reply instanceof \stdClass ? Api::parse_licence_reply( $reply ) : null;

		if ( $reply instanceof \WP_Error || null === $parsed || 'unreadable' === $parsed['state'] ) {
			$stored['transport_error'] = $reply instanceof \WP_Error
				? sanitize_text_field( $reply->get_error_message() )
				: 'The licence server sent a reply with no licence answer in it.';
			$this->save( $stored );

			return $this->status();
		}

		$stored['transport_error'] = '';
		$stored['last_ok']         = time();
		$stored['state']           = $parsed['state'];
		$stored['error']           = $parsed['error'];
		$stored['message']         = $parsed['message'];

		// Only answers that prove something change the activation knowledge:
		// "active" means the server holds it here, "not activated here" means it
		// does not. Expired and invalid answers prove neither.
		if ( 'active' === $parsed['state'] ) {
			$stored['activation'] = $this->with_knowledge( $resolved['key'], 'held', $stored['activation'] );
		} elseif ( 'mismatch' === $parsed['state'] ) {
			$stored['activation'] = $this->with_knowledge( $resolved['key'], 'none', $stored['activation'] );
		}

		// A refusal often carries no licence object. Keep the expiry we already
		// knew, so an expired key still reads as expired rather than just invalid.
		if ( '' !== $parsed['expires_at'] || 'active' === $parsed['state'] ) {
			$stored['expires_at'] = $parsed['expires_at'];
		}

		foreach ( array( 'customer', 'email' ) as $field ) {
			if ( '' !== $parsed[ $field ] ) {
				$stored[ $field ] = $parsed[ $field ];
			}
		}

		// Only a definite refusal moves this plugin back onto its earlier key; an
		// unfamiliar error code (a rate limit sent as HTTP 200, say) must not lock
		// it there until the next `set`.
		$refused = 'site' === $resolved['source']
			&& 'invalid' === $parsed['state']
			&& in_array( $parsed['error'], self::REFUSALS, true )
			&& '' !== $this->legacy_key();

		if ( $refused ) {
			$stored['site_refused'] = $hash;
		}

		$this->save( $stored );

		// Recurse only once the refusal really took: if the write was dropped (a
		// read-only database, a pre_update_option filter) resolve() still returns
		// the site key and this would call itself for ever.
		if ( $refused && $fallback && 'legacy' === $this->resolve()['source'] ) {
			// resolve() now returns the legacy key; check it so the panel is current.
			return $this->check();
		}

		return $this->status();
	}

	/**
	 * Merge fields into the stored record.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $fields Fields.
	 * @return void
	 */
	private function patch( array $fields ): void {
		$this->save( array_merge( $this->stored(), $fields ) );
	}

	/**
	 * Write the state record. Autoloaded: it is small, written at most a few
	 * times a day, and read on every request by the JezPress Manager status.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $record Record.
	 * @return void
	 */
	private function save( array $record ): void {
		update_option( $this->state_option(), $record, true );
	}

	/**
	 * Forget the stored state (the key changed or was removed).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function forget_state(): void {
		delete_option( $this->state_option() );
	}

	/**
	 * Option holding this plugin's state.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function state_option(): string {
		return 'jezpress_lic_state_' . $this->slug;
	}

	/**
	 * Short, non-reversible fingerprint of a key, so the state record can say
	 * which key it describes without storing the key twice.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function hash( string $key ): string {
		return '' === $key ? '' : substr( hash( 'sha256', $key ), 0, 16 );
	}

	/* -------------------------------------------------------------------------
	 * Updates
	 * ---------------------------------------------------------------------- */

	/**
	 * Transient holding the cached update info.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function update_transient(): string {
		return 'jezpress_lic_upd_' . $this->slug;
	}

	/**
	 * Fetch update info, cached for 12 hours.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $force Bypass both caches.
	 * @return \stdClass|null Null on failure or refusal.
	 */
	public function update_info( bool $force = false, bool $allow_remote = true ): ?\stdClass {
		if ( ! $force && null !== $this->update_info ) {
			return $this->update_info;
		}

		if ( ! $force ) {
			$cached = get_transient( $this->update_transient() );

			if ( $cached instanceof \stdClass && ! empty( $cached->version ) ) {
				$this->update_info = $cached;
				return $cached;
			}

			if ( $cached instanceof \stdClass && ! empty( $cached->refused ) ) {
				return null;
			}
		}

		if ( ! $allow_remote ) {
			return null;
		}

		$reply = Api::update_info( $this->api_url, $this->slug, $this->version(), $this->key() );

		if ( $reply instanceof \WP_Error ) {
			$this->log( 'update check failed: ' . $reply->get_error_message() );
			$this->remember_refusal( $reply->get_error_code() );
			return null;
		}

		$info = Api::parse_update_reply( $reply );

		if ( null === $info ) {
			$error = isset( $reply->error ) && is_scalar( $reply->error ) ? (string) $reply->error : 'no version in reply';
			$this->log( 'update check refused: ' . $error );
			$this->remember_refusal( $error );
			return null;
		}

		$this->update_info = $info;
		set_transient( $this->update_transient(), $info, self::UPDATE_CACHE );

		return $info;
	}

	/**
	 * Remember a failed or refused update check for REFUSAL_CACHE seconds.
	 *
	 * @since 1.0.0
	 *
	 * @param string $error Why.
	 * @return void
	 */
	private function remember_refusal( string $error ): void {
		set_transient(
			$this->update_transient(),
			(object) array(
				'refused' => true,
				'error'   => sanitize_key( $error ),
			),
			self::REFUSAL_CACHE
		);
	}

	/**
	 * Drop the cached update info.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function clear_update_cache(): void {
		delete_transient( $this->update_transient() );
		$this->update_info = null;
	}

	/**
	 * Add this plugin to the update_plugins transient.
	 *
	 * @since 1.0.0
	 * @since 1.0.1 An entry offering the version already installed is never
	 *              carried over or left behind (the "update to 1.2.1" banner
	 *              on a site running 1.2.1, after the upgrade's own rebuild).
	 *
	 * @param mixed $transient The transient.
	 * @return mixed
	 */
	public function inject_update( mixed $transient ): mixed {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		$basename  = $this->basename();
		$installed = $this->version();

		// WordPress can rebuild `update_plugins` on any request that fires
		// admin_init, admin-ajax.php included. Never fetch on one of those: carry
		// the entry WordPress already had, so the update banner is not lost, and
		// let the next admin page load or cron run ask the server.
		$info = $this->update_info( false, Library::may_call_remote() );

		if ( null === $info ) {
			$previous = get_site_transient( 'update_plugins' );

			foreach ( array( 'response', 'no_update' ) as $bucket ) {
				if ( is_object( $previous ) && isset( $previous->{$bucket}[ $basename ] ) ) {
					$transient->{$bucket}[ $basename ] = $previous->{$bucket}[ $basename ];
				}
			}

			// The rebuild right after an upgrade runs on admin-ajax, so the entry
			// it carries was written for the version that has just been replaced
			// and now offers the one running. Drop it instead of carrying it: the
			// next fetch writes the real no_update entry.
			$carried = $transient->response[ $basename ] ?? null;

			if ( is_object( $carried ) && ! version_compare( (string) ( $carried->new_version ?? '' ), $installed, '>' ) ) {
				unset( $transient->response[ $basename ] );
			}

			return $transient;
		}

		$entry    = array(
			'id'          => $basename,
			'slug'        => dirname( $basename ),
			'plugin'      => $basename,
			'new_version' => $installed,
			'url'         => '',
			'package'     => '',
		);

		// No package, no update: WordPress would offer a button that cannot work.
		if ( version_compare( $info->version, $installed, '>' ) && '' !== $info->download_url ) {
			$entry['new_version']  = $info->version;
			$entry['package']      = $info->download_url;
			$entry['icons']        = array();
			$entry['banners']      = array();
			$entry['tested']       = $info->tested_wp;
			$entry['requires_php'] = $info->requires_php;
			$entry['requires']     = $info->requires_wp;

			$transient->response[ $basename ] = (object) $entry;
			unset( $transient->no_update[ $basename ] );
		} else {
			$transient->no_update[ $basename ] = (object) $entry;
			unset( $transient->response[ $basename ] );
		}

		return $transient;
	}

	/**
	 * Fetch a fresh download URL just before WordPress downloads the package.
	 *
	 * The server builds the download URL from the key the update check sent, and
	 * WordPress keeps that URL in `update_plugins` for up to 12 hours. If the
	 * site's key changed in between (set, replaced or removed), the stored URL
	 * carries the old key and the download is refused. Asking again here means
	 * the URL always matches the current key - and keeps working unchanged if the
	 * server moves to short-lived signed links (jezpress-update-server#7).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $options Upgrader package options.
	 * @return mixed
	 */
	public function refresh_package( mixed $options ): mixed {
		if ( ! is_array( $options ) || ! isset( $options['hook_extra'] ) || ! is_array( $options['hook_extra'] ) ) {
			return $options;
		}

		if ( ( $options['hook_extra']['plugin'] ?? '' ) !== $this->basename() ) {
			return $options;
		}

		$info = $this->update_info( true );

		if ( null !== $info && '' !== $info->download_url && version_compare( $info->version, $this->version(), '>' ) ) {
			$options['package'] = $info->download_url;
		}

		return $options;
	}

	/**
	 * "View details" popup.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $result Result so far.
	 * @param string $action Requested action.
	 * @param mixed  $args   Arguments.
	 * @return mixed
	 */
	public function plugin_info( mixed $result, string $action, mixed $args ): mixed {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || dirname( $this->basename() ) !== $args->slug ) {
			return $result;
		}

		$info = $this->update_info();

		if ( null === $info ) {
			return $result;
		}

		$header = $this->header();

		return (object) array(
			'name'              => '' !== $info->name ? $info->name : $header['Name'],
			'slug'              => dirname( $this->basename() ),
			'version'           => $info->version,
			'author'            => '' !== $info->author ? $info->author : $header['AuthorName'],
			'author_profile'    => $header['AuthorURI'],
			'last_updated'      => $info->last_updated,
			'homepage'          => $header['PluginURI'],
			'short_description' => $header['Description'],
			'sections'          => array(
				'description' => '' !== $info->description ? $info->description : $header['Description'],
				'changelog'   => $info->changelog,
			),
			'download_link'     => $info->download_url,
			'requires'          => $info->requires_wp,
			'requires_php'      => $info->requires_php,
			'tested'            => $info->tested_wp,
		);
	}

	/**
	 * "Check for updates" link, plus a quiet note when updates are paused.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string> $links Row meta.
	 * @param string             $file  Plugin basename.
	 * @return array<int, string>
	 */
	public function row_meta( array $links, string $file ): array {
		if ( $file !== $this->basename() || ! current_user_can( 'update_plugins' ) ) {
			return $links;
		}

		$url = wp_nonce_url(
			add_query_arg( 'jezpress_lic_check', $this->slug, admin_url( 'plugins.php' ) ),
			'jezpress_lic_check_' . $this->slug,
			'jezpress_lic_nonce'
		);

		$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Check for updates', 'jezpress-licensing' ) . '</a>';

		if ( ! $this->has_update_access() ) {
			$links[] = '<span>' . esc_html( Admin::short_reason( $this ) ) . '</span>';
		}

		return $links;
	}

	/**
	 * Handle a "Check for updates" click.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_manual_check(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified below once the request is known to be ours.
		$slug = isset( $_GET['jezpress_lic_check'] ) && is_string( $_GET['jezpress_lic_check'] ) ? sanitize_title( wp_unslash( $_GET['jezpress_lic_check'] ) ) : '';

		if ( $slug !== $this->slug ) {
			return;
		}

		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'jezpress-licensing' ), 403 );
		}

		$nonce = isset( $_GET['jezpress_lic_nonce'] ) && is_string( $_GET['jezpress_lic_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['jezpress_lic_nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'jezpress_lic_check_' . $this->slug ) ) {
			wp_die( esc_html__( 'Security check failed.', 'jezpress-licensing' ), 403 );
		}

		$this->check();
		$this->clear_update_cache();
		delete_site_transient( 'update_plugins' );

		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Clear the cache once this plugin has been updated.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $upgrader Upgrader.
	 * @param mixed $options  Options.
	 * @return void
	 */
	public function after_upgrade( mixed $upgrader, mixed $options ): void {
		if ( ! is_array( $options ) || 'update' !== ( $options['action'] ?? '' ) || 'plugin' !== ( $options['type'] ?? '' ) ) {
			return;
		}

		// Bulk updates pass `plugins`; a single update passes `plugin`.
		$updated = array_merge( (array) ( $options['plugins'] ?? array() ), (array) ( $options['plugin'] ?? array() ) );

		if ( in_array( $this->basename(), $updated, true ) ) {
			$this->clear_update_cache();
		}
	}

	/**
	 * Plugin header fields, read lazily.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	private function header(): array {
		$fields = array( 'Name', 'Version', 'AuthorName', 'AuthorURI', 'PluginURI', 'Description' );
		$header = array();

		if ( '' !== $this->file && is_readable( $this->file ) ) {
			if ( ! function_exists( 'get_plugin_data' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$header = get_plugin_data( $this->file, false, false );
		}

		$out = array();

		foreach ( $fields as $field ) {
			$out[ $field ] = isset( $header[ $field ] ) && is_string( $header[ $field ] ) ? $header[ $field ] : '';
		}

		if ( '' === $out['Name'] ) {
			$out['Name'] = $this->name;
		}

		return $out;
	}

	/**
	 * Log when WP_DEBUG_LOG is on.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Message.
	 * @return void
	 */
	private function log( string $message ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( '[JezPress Licensing] ' . $this->slug . ': ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}
}
