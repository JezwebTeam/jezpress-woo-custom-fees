<?php
/**
 * Licensing test cases, run by licensing_test.py inside WordPress Playground.
 *
 * Each blueprint step defines JZFX_CASE and JZFX_SLUG and requires this file, so
 * every case is its own PHP request with fresh in-memory state. The case writes
 * /jzfx-results/<case>.json: {"case", "checks": [{"ok", "what", "got"}], "error"}.
 *
 * @package JezPress\Licensing\Tests
 */

// phpcs:disable

require_once '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use JezPress\Licensing\Admin;
use JezPress\Licensing\Client;
use JezPress\Licensing\Library;

const JZFX_KEY    = 'FX-SITE-KEY-0001';
const JZFX_STAFF  = 'FX-STAFF-KEY-0002';
const JZFX_OTHER  = 'FX-OTHER-PLUGIN-03';
const JZFX_LIBTWO = 'jezpress-libtwo';

$jzfx_checks = array();

function jzfx_check( bool $ok, string $what, $got = null ): void {
	global $jzfx_checks;
	$jzfx_checks[] = array(
		'ok'   => $ok,
		'what' => $what,
		'got'  => is_scalar( $got ) || null === $got ? $got : wp_json_encode( $got ),
	);
}

/** Fixture state with the given keys; activations start empty. */
function jzfx_server( array $keys, array $extra = array() ): void {
	$state = array_merge( jzfx_default_state(), $extra );
	foreach ( $keys as $key => $licence ) {
		$state['keys'][ $key ] = array_merge(
			array(
				'status'     => 'active',
				'expires_at' => '',
				'plugins'    => array( '*' ),
				'limit'      => 0,
			),
			$licence
		);
	}
	update_option( 'jzfx_state', $state, false );
	update_option( 'jzfx_log', array(), false );
}

function jzfx_activate_on_server( string $key, string $plugin, ?string $site = null ): void {
	$state = jzfx_state();
	$state['activations'][ $key ][ jzfx_origin( $site ?? Library::site_url() ) . '|' . $plugin ] = true;
	update_option( 'jzfx_state', $state, false );
}

function jzfx_log(): array {
	$log = get_option( 'jzfx_log', array() );
	return is_array( $log ) ? $log : array();
}

/** Write a pre-library per-plugin row exactly as template 1.0.4 (or 1.0.3, with a host) did. */
function jzfx_write_legacy( string $slug, string $key, ?string $host = null ): void {
	$parts = array( defined( 'AUTH_KEY' ) ? AUTH_KEY : 'jzwb', sanitize_title( $slug ) );
	if ( null !== $host ) {
		$parts[] = $host;
	}
	$salt = hash( 'sha256', implode( '|', $parts ) );
	$data = array(
		'key'        => $key,
		'status'     => 'active',
		'domain'     => 'example.com',
		'expires'    => 'lifetime',
		'last_check' => time(),
	);
	$data['_sig'] = hash( 'sha256', implode( '|', array( $key, 'active', 'example.com', $salt ) ) );
	$cipher       = '';
	for ( $i = 0, $n = strlen( $key ); $i < $n; $i++ ) {
		$cipher .= $key[ $i ] ^ $salt[ $i % strlen( $salt ) ];
	}
	$data['key']  = base64_encode( $cipher );
	$data['_enc'] = true;
	update_option( 'jzwb_lic_' . substr( md5( sanitize_title( $slug ) ), 0, 8 ), $data );
}

function jzfx_notice(): string {
	wp_set_current_user( 1 );
	set_current_screen( 'plugins' );
	ob_start();
	Admin::notice();
	return (string) ob_get_clean();
}

/** A fresh, unregistered client for one plugin, so memoised state cannot leak between steps. */
function jzfx_client( string $slug ): Client {
	$registered = Library::client( $slug );
	return new Client(
		array(
			'slug'    => $slug,
			'file'    => WP_PLUGIN_DIR . '/' . $registered->basename(),
			'name'    => $registered->name(),
			'version' => '1.0.0',
		)
	);
}

function jzfx_reset(): void {
	delete_option( Library::SITE_KEY_OPTION );
	foreach ( Library::clients() as $client ) {
		$client->forget_state();
		$client->clear_update_cache();
		delete_option( $client->legacy_option() );
	}
	delete_option( 'jzfx_second_domain' );
	delete_option( 'jzfx_site_url' );
	delete_option( 'jzwb_lic_' . substr( md5( 'jezpress-oldone' ), 0, 8 ) );
}

$case  = JZFX_CASE;
$slug  = JZFX_SLUG;
$error = null;

try {
	switch ( $case ) {

		case 'registry':
			jzfx_check( JZFX_LIBTWO_VERSION === Library::version(), 'the newest bundled copy (libtwo, ' . JZFX_LIBTWO_VERSION . ') is the one loaded', Library::version() );
			jzfx_check( null !== Library::client( $slug ), "plugin under test registered ($slug)" );
			jzfx_check( null !== Library::client( JZFX_LIBTWO ), 'second library plugin registered' );
			$adapter = null;
			foreach ( get_declared_classes() as $class ) {
				if ( str_ends_with( $class, '_License' ) && method_exists( $class, 'get_instance' ) && method_exists( $class, 'client' ) ) {
					$adapter = $class::get_instance();
				}
			}
			jzfx_check( null !== $adapter, 'template licence adapter found' );
			if ( null !== $adapter ) {
				jzfx_check( true === @$adapter->is_valid(), 'is_valid() is true with no key at all (fail-open)' );
			}
			break;

		case 'cli_setup':
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			jzfx_check( true, 'fixture ready for `wp jezpress-license set`' );
			break;

		case 'cli_after_set':
			// #1 done-when 2: one command stores one key every library plugin uses.
			jzfx_check( JZFX_KEY === Library::site_key(), 'site key stored by WP-CLI', Library::site_key() );
			foreach ( array( $slug, JZFX_LIBTWO ) as $s ) {
				$client = Library::client( $s );
				jzfx_check( JZFX_KEY === $client->key() && 'site' === $client->key_source(), "$s uses the site key", $client->key_source() );
				jzfx_check( 'active' === $client->status(), "$s active after set", $client->status() );
				$state = jzfx_state();
				jzfx_check( ! empty( $state['activations'][ JZFX_KEY ][ jzfx_origin( Library::site_url() ) . '|' . $s ] ), "$s activated on the server for the stored home address" );
			}
			break;

		case 'expiry_next_year':
			// #2: a key expiring next year stores that date and shows no notice.
			jzfx_reset();
			$date = gmdate( 'Y-m-d', strtotime( '+1 year' ) );
			jzfx_server( array( JZFX_KEY => array( 'expires_at' => $date ) ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			$client = jzfx_client( $slug );
			$client->check();
			jzfx_check( $date === $client->stored()['expires_at'], 'stored expiry is the server date, not "lifetime"', $client->stored()['expires_at'] );
			jzfx_check( 'active' === $client->status(), 'status active', $client->status() );
			jzfx_check( false === strpos( jzfx_notice(), 'paused' ), 'no paused notice on Plugins' );
			break;

		case 'expired_yesterday':
			// #2 against the real refusal: `expired_license`, flat, no date. The
			// date shown is the one stored by the last successful check.
			jzfx_reset();
			$date = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
			jzfx_server( array( JZFX_KEY => array( 'expires_at' => $date ) ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			jzfx_activate_on_server( JZFX_KEY, $slug );
			$registered = Library::client( $slug );
			update_option(
				$registered->state_option(),
				array(
					'key_hash'         => Client::hash( JZFX_KEY ),
					'source'           => 'site',
					'state'            => 'active',
					'expires_at'       => $date,
					'last_check'       => time() - 2 * DAY_IN_SECONDS,
					'last_ok'          => time() - 2 * DAY_IN_SECONDS,
					'activation_tried' => Client::hash( JZFX_KEY ),
				)
			);
			$registered->check();
			$client = jzfx_client( $slug );
			jzfx_check( 'expired' === $client->stored()['state'], 'expired_license read as expired, not "not recognised"', $client->stored()['state'] );
			jzfx_check( $date === $client->stored()['expires_at'], 'expiry date from the last good check kept', $client->stored()['expires_at'] );
			jzfx_check( 'expired' === $client->status(), 'status expired', $client->status() );
			jzfx_check( 'expired' === $client->manager_status(), 'JezPress Manager sees expired', $client->manager_status() );
			$notice = jzfx_notice();
			jzfx_check( false !== strpos( $notice, 'licence expired on' ), 'expired notice with the date on Plugins', wp_strip_all_tags( $notice ) );
			jzfx_check( false === strpos( strtolower( $notice ), 'disable' ), 'notice never says features are disabled' );
			break;

		case 'expired_no_history':
			// An expired key never seen before: expired, no date, and no activation attempt.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array( 'expires_at' => gmdate( 'Y-m-d', strtotime( '-3 days' ) ) ) ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			$client = jzfx_client( $slug );
			jzfx_check( 'expired' === $client->check(), 'status expired', $client->status() );
			jzfx_check( '' === $client->stored()['expires_at'], 'no date invented', $client->stored()['expires_at'] );
			jzfx_check( 0 === count( array_filter( jzfx_log(), static fn( $r ) => '/api/v1/license/activate' === $r['path'] ) ), 'no activation attempted for an expired key' );
			jzfx_check( false !== strpos( jzfx_notice(), 'licence expired' ), 'expired notice without a date' );
			break;

		case 'set_expired_then_renew':
			// A leaver's expired key is kept; renewing it restores updates on the next check.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array( 'expires_at' => gmdate( 'Y-m-d', strtotime( '-3 days' ) ) ) ) );
			$result = Library::set_site_key( JZFX_KEY );
			jzfx_check( true === $result['ok'] && JZFX_KEY === Library::site_key(), 'expired key accepted as a real key', $result['message'] );
			jzfx_check( 'expired' === Library::client( $slug )->status(), 'reads expired', Library::client( $slug )->status() );
			$state                                   = jzfx_state();
			$state['keys'][ JZFX_KEY ]['expires_at'] = gmdate( 'Y-m-d', strtotime( '+1 year' ) );
			update_option( 'jzfx_state', $state, false );
			jzfx_check( 'active' === Library::client( $slug )->check(), 'renewed key activated on the next check', Library::client( $slug )->status() );
			break;

		case 'outage_on_set':
			// An outage is reported as an outage, and the working key stays.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ), array( 'offline' => true ) );
			update_option( Library::SITE_KEY_OPTION, 'FX-OLD-WORKING-01' );
			$result = Library::set_site_key( JZFX_KEY );
			jzfx_check( false === $result['ok'] && false !== strpos( $result['message'], 'could not be reached' ), 'reported as unreachable', $result['message'] );
			jzfx_check( 'FX-OLD-WORKING-01' === Library::site_key(), 'previous key kept', Library::site_key() );
			break;

		case 'https_move':
			// http -> https (or www) re-activates once by itself; a clone on another host does not.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			add_filter( 'jezpress_licensing_site_url', static fn() => 'http://move.example', 20 );
			Library::set_site_key( JZFX_KEY );
			remove_all_filters( 'jezpress_licensing_site_url', 20 );
			add_filter( 'jezpress_licensing_site_url', static fn() => 'https://www.move.example', 20 );
			$client = jzfx_client( $slug );
			jzfx_check( 'active' === $client->check(), 'active again after moving to https://www', $client->status() );
			remove_all_filters( 'jezpress_licensing_site_url', 20 );
			add_filter( 'jezpress_licensing_site_url', static fn() => 'https://staging.move.example', 20 );
			update_option( 'jzfx_log', array(), false );
			$clone = jzfx_client( $slug );
			jzfx_check( 'mismatch' === $clone->check(), 'a clone on another host stays at mismatch', $clone->status() );
			jzfx_check( 0 === count( array_filter( jzfx_log(), static fn( $r ) => '/api/v1/license/activate' === $r['path'] ) ), 'the clone made no activation' );
			break;

		case 'subfolder_remove':
			// From example.com/staging a release would free the root site's activation: never sent.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			add_filter( 'jezpress_licensing_site_url', static fn() => 'https://shop.example', 20 );
			Library::set_site_key( JZFX_KEY );
			remove_all_filters( 'jezpress_licensing_site_url', 20 );
			add_filter( 'jezpress_licensing_site_url', static fn() => 'https://shop.example/staging', 20 );
			update_option( 'jzfx_log', array(), false );
			$result = Library::clear_site_key();
			$state  = jzfx_state();
			jzfx_check( true === $result['ok'] && false !== strpos( $result['message'], 'subfolder' ), 'key removed locally, and the message says why nothing was released', $result['message'] );
			jzfx_check( 0 === count( array_filter( jzfx_log(), static fn( $r ) => '/api/v1/license/deactivate' === $r['path'] ) ), 'no deactivate request sent' );
			jzfx_check( ! empty( $state['activations'][ JZFX_KEY ][ 'https://shop.example|' . $slug ] ), 'the root site\'s activation is untouched' );
			$adapter_result = null;
			foreach ( get_declared_classes() as $class ) {
				if ( str_ends_with( $class, '_License' ) && method_exists( $class, 'client' ) ) {
					update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
					$adapter_result = $class::get_instance()->deactivate();
				}
			}
			jzfx_check( is_array( $adapter_result ) && false === $adapter_result['success'] && false !== strpos( $adapter_result['message'], 'subfolder' ), 'adapter deactivate() refuses from a subfolder too', $adapter_result['message'] ?? null );
			break;

		case 'remove_unconfirmed':
			// "Remove key" keeps the key when the server does not confirm the release.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			Library::set_site_key( JZFX_KEY );
			$state                   = jzfx_state();
			$state['refuse_release'] = true;
			update_option( 'jzfx_state', $state, false );
			$result = Library::clear_site_key();
			jzfx_check( false === $result['ok'], 'reported as not removed', $result['message'] );
			jzfx_check( JZFX_KEY === Library::site_key(), 'key kept' );
			break;

		case 'refusal_cached':
			// An outage is remembered for an hour, so it cannot stall requests per plugin.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ), array( 'offline' => true ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			jzfx_check( null === jzfx_client( $slug )->update_info(), 'outage: no update info' );
			jzfx_check( null === jzfx_client( $slug )->update_info(), 'second ask: still none' );
			$gets = array_filter( jzfx_log(), static fn( $r ) => '/api/v1/update' === $r['path'] );
			jzfx_check( 1 === count( $gets ), 'only one request reached the server', count( $gets ) );
			break;

		case 'empty_download':
			// A reply without a package offers no update button.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ), array( 'empty_download' => true ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			jzfx_activate_on_server( JZFX_KEY, $slug );
			$client    = jzfx_client( $slug );
			set_current_screen( 'update-core' );
			$transient = $client->inject_update( (object) array( 'checked' => array( $client->basename() => '1.0.0' ), 'response' => array(), 'no_update' => array() ) );
			jzfx_check( ! isset( $transient->response[ $client->basename() ] ), 'no update offered without a download URL' );
			break;

		case 'unreadable_reply':
			// A 200 with no licence answer in it is an outage, not a refusal.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			jzfx_activate_on_server( JZFX_KEY, $slug );
			$client = jzfx_client( $slug );
			$client->check();
			$record = new ReflectionMethod( $client, 'record' );
			$record->setAccessible( true );
			$record->invoke( $client, array( 'key' => JZFX_KEY, 'source' => 'site' ), (object) array( 'hello' => 'world' ), false );
			jzfx_check( 'active' === $client->status(), 'state kept', $client->status() );
			jzfx_check( '' !== $client->stored()['transport_error'], 'recorded as a transport problem' );
			break;

		case 'flat_reply':
			// Parser fallback: fields at the top level still land.
			jzfx_reset();
			$date = gmdate( 'Y-m-d', strtotime( '+200 days' ) );
			jzfx_server( array( JZFX_KEY => array( 'expires_at' => $date ) ), array( 'flat' => true ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			$client = jzfx_client( $slug );
			$client->check();
			jzfx_check( $date === $client->stored()['expires_at'], 'top-level expiry read from a flat reply', $client->stored()['expires_at'] );
			jzfx_check( 'active' === $client->status(), 'status active', $client->status() );
			break;

		case 'revoked_fail_open':
			// #1 done-when 1: key revoked, every feature keeps working, lapsed notice shows.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			$registered = Library::client( $slug );
			$registered->check();
			jzfx_check( 'active' === $registered->status(), 'active before revocation', $registered->status() );
			$state                                  = jzfx_state();
			$state['keys'][ JZFX_KEY ]['status'] = 'revoked';
			update_option( 'jzfx_state', $state, false );
			$registered->check();
			$client = jzfx_client( $slug );
			jzfx_check( 'invalid' === $client->status(), 'status invalid after revocation', $client->status() );
			jzfx_check( false === $client->has_update_access(), 'updates reported paused' );
			foreach ( get_declared_classes() as $class ) {
				if ( str_ends_with( $class, '_License' ) && method_exists( $class, 'client' ) ) {
					jzfx_check( true === @$class::get_instance()->is_valid(), "$class::is_valid() still true: features keep working" );
				}
			}
			$notice = jzfx_notice();
			jzfx_check( false !== strpos( $notice, $client->name() ) && false !== strpos( $notice, 'keep working' ), 'lapsed notice names the plugin and says it keeps working', wp_strip_all_tags( $notice ) );
			break;

		case 'update_route':
			// #1 done-when 4: the next release arrives through GET /api/v1/update.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			jzfx_activate_on_server( JZFX_KEY, $slug );
			$client    = jzfx_client( $slug );
			$transient = (object) array( 'checked' => array( $client->basename() => '1.0.0' ), 'response' => array(), 'no_update' => array() );
			set_current_screen( 'update-core' ); // An admin page: fetching is allowed.
			$transient = $client->inject_update( $transient );
			$entry     = $transient->response[ $client->basename() ] ?? null;
			jzfx_check( null !== $entry && '9.9.9' === $entry->new_version, 'update offered: 9.9.9', $entry->new_version ?? null );
			$gets = array_values( array_filter( jzfx_log(), static fn( $r ) => 'GET' === $r['method'] && '/api/v1/update' === $r['path'] ) );
			jzfx_check( 1 === count( $gets ), 'exactly one GET /api/v1/update', count( $gets ) );
			jzfx_check( isset( $gets[0] ) && JZFX_KEY === ( $gets[0]['params']['license_key'] ?? '' ), 'licence key sent as the license_key query parameter' );
			jzfx_check( isset( $gets[0] ) && false === $gets[0]['has_auth'], 'no Authorization header on the update route' );
			jzfx_check( isset( $entry->package ) && false !== strpos( $entry->package, '/api/v1/download?' ), 'package is the server\'s /api/v1/download URL', $entry->package ?? null );
			// The site key changes after WordPress cached the URL: install must use the new one.
			jzfx_server( array( JZFX_KEY => array(), 'FX-NEW-SITE-KEY-9' => array() ) );
			jzfx_activate_on_server( 'FX-NEW-SITE-KEY-9', $slug );
			update_option( Library::SITE_KEY_OPTION, 'FX-NEW-SITE-KEY-9' );
			$options = $client->refresh_package(
				array(
					'package'    => $entry->package ?? '',
					'hook_extra' => array( 'plugin' => $client->basename() ),
				)
			);
			jzfx_check( false !== strpos( $options['package'], 'FX-NEW-SITE-KEY-9' ), 'install-time refresh picks up the current key', $options['package'] );
			$other = $client->refresh_package( array( 'package' => 'x', 'hook_extra' => array( 'plugin' => 'akismet/akismet.php' ) ) );
			jzfx_check( 'x' === $other['package'], 'other plugins\' packages untouched' );
			break;

		case 'two_domains':
			// #1 done-when 3: on a site answering on two domains, every check sends the stored home.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			jzfx_activate_on_server( JZFX_KEY, $slug, get_option( 'home' ) );
			update_option( 'jzfx_second_domain', 1 );
			jzfx_check( true, 'second-domain filter enabled for the next request' );
			break;

		case 'two_domains_run':
			jzfx_check( home_url() !== get_option( 'home' ), 'home_url() differs from the stored home in this request', home_url() );
			$client = jzfx_client( $slug );
			$client->check();
			$client->update_info( true );
			$sent = array_unique( array_map( static fn( $r ) => $r['params']['site_url'] ?? '', jzfx_log() ) );
			jzfx_check( array( get_option( 'home' ) ) === array_values( $sent ), 'every request sent the stored home value', $sent );
			jzfx_check( 'active' === $client->status(), 'licence active from the second domain', $client->status() );
			delete_option( 'jzfx_second_domain' );
			break;

		case 'legacy_fallback':
			// A plugin moved onto the library keeps updating on its existing staff key.
			jzfx_reset();
			jzfx_server( array( JZFX_STAFF => array() ) );
			jzfx_activate_on_server( JZFX_STAFF, $slug );
			jzfx_write_legacy( $slug, JZFX_STAFF );
			$client = jzfx_client( $slug );
			jzfx_check( JZFX_STAFF === $client->key() && 'legacy' === $client->key_source(), 'legacy 1.0.4 row read', $client->key_source() );
			$client->check();
			jzfx_check( 'active' === $client->status(), 'active on the staff key', $client->status() );
			$client->update_info( true );
			$last = array_values( array_filter( jzfx_log(), static fn( $r ) => 'GET' === $r['method'] ) );
			jzfx_check( isset( $last[0] ) && JZFX_STAFF === ( $last[0]['params']['license_key'] ?? '' ), 'update check sent the staff key' );
			jzfx_check( false !== get_option( $client->legacy_option() ), 'legacy row left untouched' );
			break;

		case 'legacy_host_salt':
			jzfx_reset();
			jzfx_write_legacy( $slug, JZFX_STAFF, (string) wp_parse_url( get_option( 'home' ), PHP_URL_HOST ) );
			$client = jzfx_client( $slug );
			jzfx_check( JZFX_STAFF === $client->legacy_key(), 'pre-1.0.4 host-salted row read', $client->legacy_key() );
			break;

		case 'site_refused_fallback':
			// A site key scoped to another plugin must not stop this one updating.
			jzfx_reset();
			jzfx_server(
				array(
					JZFX_OTHER => array( 'plugins' => array( 'some-other-plugin' ) ),
					JZFX_STAFF => array(),
				)
			);
			jzfx_activate_on_server( JZFX_STAFF, $slug );
			jzfx_write_legacy( $slug, JZFX_STAFF );
			update_option( Library::SITE_KEY_OPTION, JZFX_OTHER );
			$client = jzfx_client( $slug );
			$status = $client->check();
			jzfx_check( 'legacy' === $client->key_source() && JZFX_STAFF === $client->key(), 'fell back to the staff key', $client->key_source() );
			jzfx_check( 'active' === $status, 'active on the fallback', $status );
			break;

		case 'offline_grace':
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			jzfx_activate_on_server( JZFX_KEY, $slug );
			$client = jzfx_client( $slug );
			$client->check();
			$state            = jzfx_state();
			$state['offline'] = true;
			update_option( 'jzfx_state', $state, false );
			$client->check();
			jzfx_check( 'active' === $client->status(), 'outage keeps the last known state', $client->status() );
			jzfx_check( '' !== $client->stored()['transport_error'], 'transport error recorded' );
			$stored            = $client->stored();
			$stored['last_ok'] = time() - 31 * DAY_IN_SECONDS;
			update_option( $client->state_option(), $stored, false );
			jzfx_check( 'unknown' === $client->status(), 'after 30 days offline the status reads unknown', $client->status() );
			jzfx_check( true === $client->has_update_access(), 'unknown never reads as lapsed' );
			break;

		case 'typo_key':
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			$result = Library::set_site_key( 'NOPE-NOPE-NOPE-0000' );
			jzfx_check( false === $result['ok'], 'a key the server refuses everywhere is rejected' );
			jzfx_check( JZFX_KEY === Library::site_key(), 'the working key is kept', Library::site_key() );
			break;

		case 'typo_keeps_fallback':
			// A refused `set` must leave a plugin on its earlier key exactly as it was.
			jzfx_reset();
			jzfx_server(
				array(
					JZFX_OTHER => array( 'plugins' => array( 'some-other-plugin' ) ),
					JZFX_STAFF => array(),
				)
			);
			jzfx_activate_on_server( JZFX_STAFF, $slug );
			jzfx_write_legacy( $slug, JZFX_STAFF );
			update_option( Library::SITE_KEY_OPTION, JZFX_OTHER );
			$registered = Library::client( $slug );
			$registered->check();
			jzfx_check( 'legacy' === $registered->key_source() && 'active' === $registered->status(), 'on the staff key before the typo', $registered->key_source() );
			$before = get_option( $registered->state_option() );
			$result = Library::set_site_key( 'NOPE-NOPE-NOPE-0000' );
			jzfx_check( false === $result['ok'], 'typo rejected' );
			jzfx_check( $before === get_option( $registered->state_option() ), 'state record restored byte for byte' );
			$client = jzfx_client( $slug );
			jzfx_check( 'legacy' === $client->key_source() && 'active' === $client->status(), 'still on the staff key, still active', $client->key_source() . '/' . $client->status() );
			break;

		case 'replace_releases_old':
			// Replacing a working site key frees the old key's activations on the server.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array(), 'FX-NEW-SITE-KEY-9' => array() ) );
			Library::set_site_key( JZFX_KEY );
			$state = jzfx_state();
			jzfx_check( ! empty( $state['activations'][ JZFX_KEY ] ), 'old key activated first' );
			$result = Library::set_site_key( 'FX-NEW-SITE-KEY-9' );
			$state  = jzfx_state();
			jzfx_check( true === $result['ok'], 'new key accepted' );
			jzfx_check( empty( $state['activations'][ JZFX_KEY ] ), 'old key\'s activations released', $state['activations'][ JZFX_KEY ] ?? array() );
			break;

		case 'deactivate_one_plugin':
			// The adapter's deactivate() releases this plugin only; the site key stays.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			Library::set_site_key( JZFX_KEY );
			foreach ( get_declared_classes() as $class ) {
				if ( str_ends_with( $class, '_License' ) && method_exists( $class, 'client' ) ) {
					$class::get_instance()->deactivate();
				}
			}
			$state = jzfx_state();
			jzfx_check( JZFX_KEY === Library::site_key(), 'site key kept' );
			jzfx_check( empty( $state['activations'][ JZFX_KEY ][ jzfx_origin( Library::site_url() ) . '|' . $slug ] ), 'this plugin\'s activation released' );
			jzfx_check( ! empty( $state['activations'][ JZFX_KEY ][ jzfx_origin( Library::site_url() ) . '|' . JZFX_LIBTWO ] ), 'the other plugin\'s activation untouched' );
			break;

		case 'unknown_error_no_lock':
			// An unfamiliar error code must not lock the plugin onto its earlier key.
			jzfx_reset();
			jzfx_write_legacy( $slug, JZFX_STAFF );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			$client = jzfx_client( $slug );
			$reply  = (object) array( 'success' => false, 'valid' => false, 'error' => 'rate_limited' );
			$record = new ReflectionMethod( $client, 'record' );
			$record->setAccessible( true );
			$record->invoke( $client, array( 'key' => JZFX_KEY, 'source' => 'site' ), $reply, false );
			jzfx_check( 'site' === $client->key_source(), 'still on the site key after rate_limited', $client->key_source() );
			break;

		case 'refused_then_accepted':
			// Codex H-1: a key refused for a plugin, then widened, moves it onto the site key.
			jzfx_reset();
			jzfx_server(
				array(
					JZFX_OTHER => array( 'plugins' => array( 'some-other-plugin' ) ),
					JZFX_STAFF => array(),
				)
			);
			jzfx_activate_on_server( JZFX_STAFF, $slug );
			jzfx_write_legacy( $slug, JZFX_STAFF );
			update_option( Library::SITE_KEY_OPTION, JZFX_OTHER );
			Library::client( $slug )->check();
			jzfx_check( 'legacy' === Library::client( $slug )->key_source(), 'refused key: on the staff key first' );
			$state                                  = jzfx_state();
			$state['keys'][ JZFX_OTHER ]['plugins'] = array( '*' );
			update_option( 'jzfx_state', $state, false );
			$result = Library::set_site_key( JZFX_OTHER );
			jzfx_check( true === $result['ok'], 'widened key accepted', $result['message'] );
			$client = jzfx_client( $slug );
			jzfx_check( 'site' === $client->key_source() && JZFX_OTHER === $client->key(), 'now on the site key, not the staff key', $client->key_source() );
			jzfx_check( 'active' === $client->status(), 'active', $client->status() );
			break;

		case 'partial_remove_retry':
			// Codex H-2: one plugin's release fails; the retry finishes instead of sticking.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			Library::set_site_key( JZFX_KEY );
			$state                        = jzfx_state();
			$state['refuse_release_once'] = array( JZFX_LIBTWO );
			update_option( 'jzfx_state', $state, false );
			$first = Library::clear_site_key();
			jzfx_check( false === $first['ok'] && JZFX_KEY === Library::site_key(), 'first attempt: key kept, failure reported', $first['results'] );
			$second = Library::clear_site_key();
			$state  = jzfx_state();
			jzfx_check( true === $second['ok'] && '' === Library::site_key(), 'retry completes the removal', $second['results'] );
			jzfx_check( empty( array_filter( $state['activations'][ JZFX_KEY ] ?? array() ) ), 'no activation left on the server', $state['activations'][ JZFX_KEY ] ?? array() );
			break;

		case 'legacy_record_https_move':
			// Codex M-1: a record written before tried_url existed still recovers after an https move.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			jzfx_activate_on_server( JZFX_KEY, $slug, 'http://old-record.example' );
			$registered = Library::client( $slug );
			update_option(
				$registered->state_option(),
				array(
					'key_hash'         => Client::hash( JZFX_KEY ),
					'source'           => 'site',
					'state'            => 'active',
					'site_url'         => 'http://old-record.example',
					'last_check'       => time() - DAY_IN_SECONDS,
					'last_ok'          => time() - DAY_IN_SECONDS,
					'activation_tried' => Client::hash( JZFX_KEY ),
				)
			);
			add_filter( 'jezpress_licensing_site_url', static fn() => 'https://old-record.example', 20 );
			$client = jzfx_client( $slug );
			jzfx_check( 'active' === $client->check(), 'old-shape record re-activated after the https move', $client->status() );
			break;

		case 'refused_expired_then_renewed':
			// Codex round 2, H-1: a refused key saved while expired leaves the staff key behind on renewal.
			jzfx_reset();
			jzfx_server(
				array(
					JZFX_OTHER => array( 'plugins' => array( 'some-other-plugin' ) ),
					JZFX_STAFF => array(),
				)
			);
			jzfx_activate_on_server( JZFX_STAFF, $slug );
			jzfx_write_legacy( $slug, JZFX_STAFF );
			update_option( Library::SITE_KEY_OPTION, JZFX_OTHER );
			Library::client( $slug )->check();
			$state                                     = jzfx_state();
			$state['keys'][ JZFX_OTHER ]['plugins']    = array( '*' );
			$state['keys'][ JZFX_OTHER ]['expires_at'] = gmdate( 'Y-m-d', strtotime( '-2 days' ) );
			update_option( 'jzfx_state', $state, false );
			$result = Library::set_site_key( JZFX_OTHER );
			jzfx_check( true === $result['ok'] && 'site' === Library::client( $slug )->key_source(), 'expired-but-recognised key: on the site key', Library::client( $slug )->key_source() );
			$state                                     = jzfx_state();
			$state['keys'][ JZFX_OTHER ]['expires_at'] = gmdate( 'Y-m-d', strtotime( '+1 year' ) );
			update_option( 'jzfx_state', $state, false );
			$client = jzfx_client( $slug );
			jzfx_check( 'active' === $client->check() && 'site' === $client->key_source(), 'after renewal: active on the site key', $client->key_source() . '/' . $client->status() );
			break;

		case 'partial_remove_check_between':
			// Codex round 2, H-2: a check between removal attempts must not undo a confirmed release.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			Library::set_site_key( JZFX_KEY );
			$state                        = jzfx_state();
			$state['refuse_release_once'] = array( JZFX_LIBTWO );
			update_option( 'jzfx_state', $state, false );
			$first = Library::clear_site_key();
			jzfx_check( false === $first['ok'], 'first attempt: one plugin failed' );
			$state                                 = jzfx_state();
			$state['keys'][ JZFX_KEY ]['expires_at'] = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
			update_option( 'jzfx_state', $state, false );
			$checked = Library::client( $slug )->check();
			jzfx_check( 'expired' === $checked, 'a check in between rewrites the state (expired)', $checked );
			$second = Library::clear_site_key();
			jzfx_check( true === $second['ok'] && '' === Library::site_key(), 'retry still completes: the release marker survived the check', $second['results'] );
			break;

		case 'outage_first_https_move':
			// Codex round 2, M-1: an outage on the first check after the move must not lose the old address.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ), array( 'offline' => true ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			jzfx_activate_on_server( JZFX_KEY, $slug, 'http://outage-move.example' );
			$registered = Library::client( $slug );
			update_option(
				$registered->state_option(),
				array(
					'key_hash'         => Client::hash( JZFX_KEY ),
					'source'           => 'site',
					'state'            => 'active',
					'site_url'         => 'http://outage-move.example',
					'last_check'       => time() - DAY_IN_SECONDS,
					'last_ok'          => time() - DAY_IN_SECONDS,
					'activation_tried' => Client::hash( JZFX_KEY ),
				)
			);
			add_filter( 'jezpress_licensing_site_url', static fn() => 'https://outage-move.example', 20 );
			jzfx_client( $slug )->check();
			$state            = jzfx_state();
			$state['offline'] = false;
			update_option( 'jzfx_state', $state, false );
			$client = jzfx_client( $slug );
			jzfx_check( 'active' === $client->check(), 'recovered on the next check after the outage', $client->status() );
			break;

		case 'expired_resave_no_clone':
			// Codex round 3, H-1: re-saving an expired key must not let a clone auto-activate.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			add_filter( 'jezpress_licensing_site_url', static fn() => 'https://prod.example', 20 );
			Library::set_site_key( JZFX_KEY );
			$state                                 = jzfx_state();
			$state['keys'][ JZFX_KEY ]['expires_at'] = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
			update_option( 'jzfx_state', $state, false );
			Library::set_site_key( JZFX_KEY );
			$state                                 = jzfx_state();
			$state['keys'][ JZFX_KEY ]['expires_at'] = gmdate( 'Y-m-d', strtotime( '+1 year' ) );
			update_option( 'jzfx_state', $state, false );
			remove_all_filters( 'jezpress_licensing_site_url', 20 );
			add_filter( 'jezpress_licensing_site_url', static fn() => 'https://clone.example', 20 );
			update_option( 'jzfx_log', array(), false );
			$clone = jzfx_client( $slug );
			jzfx_check( 'mismatch' === $clone->check(), 'the clone stays at mismatch after renewal', $clone->status() );
			jzfx_check( 0 === count( array_filter( jzfx_log(), static fn( $r ) => '/api/v1/license/activate' === $r['path'] ) ), 'the clone made no activation' );
			remove_all_filters( 'jezpress_licensing_site_url', 20 );
			add_filter( 'jezpress_licensing_site_url', static fn() => 'https://prod.example', 20 );
			jzfx_check( 'active' === jzfx_client( $slug )->check(), 'production is active again after renewal', jzfx_client( $slug )->status() );
			break;

		case 'lost_activation_reply':
			// Codex round 3, H-2: an activation whose reply was lost must still be released by "Remove key".
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			Library::set_site_key( JZFX_KEY );
			$state                        = jzfx_state();
			$state['refuse_release_once'] = array( JZFX_LIBTWO );
			update_option( 'jzfx_state', $state, false );
			Library::clear_site_key();
			$client = Library::client( $slug );
			jzfx_check( 'none' === $client->activation_known( JZFX_KEY ), 'plugin released in the partial removal' );
			$state                             = jzfx_state();
			$state['lose_activate_reply_once'] = array( $slug );
			update_option( 'jzfx_state', $state, false );
			$client->activate_site_key();
			jzfx_check( '' !== $client->stored()['transport_error'], 'the activation reply was lost' );
			jzfx_check( 'pending' === $client->activation_known( JZFX_KEY ), 'lost reply: the activation is recorded as possibly held' );
			// Removal straight away, with no check in between (Codex round 4).
			$result = Library::clear_site_key();
			$state  = jzfx_state();
			jzfx_check( true === $result['ok'] && empty( array_filter( $state['activations'][ JZFX_KEY ] ?? array() ) ), 'removal releases it: nothing left on the server', $state['activations'][ JZFX_KEY ] ?? array() );
			break;

		case 'uncovered_plugin_no_block':
			// Codex round 5: a plugin the key never covered must not block removal.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array( 'plugins' => array( JZFX_LIBTWO ) ) ) );
			$set = Library::set_site_key( JZFX_KEY );
			jzfx_check( true === $set['ok'] && 'none' === Library::client( $slug )->activation_known( JZFX_KEY ), 'key kept for libtwo; this plugin known never activated', $set['results'] );
			$result = Library::clear_site_key();
			$state  = jzfx_state();
			jzfx_check( true === $result['ok'] && '' === Library::site_key(), 'removal completes', $result['results'] );
			jzfx_check( empty( array_filter( $state['activations'][ JZFX_KEY ] ?? array() ) ), 'nothing left on the server' );
			break;

		case 'expired_unactivated_no_block':
			// Codex round 5: a plugin with no activation, on an expired key, must not block removal.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			add_filter( 'jezpress_licensing_site_url', static fn() => 'https://exp.example', 20 );
			Library::set_site_key( JZFX_KEY );
			$state = jzfx_state();
			unset( $state['activations'][ JZFX_KEY ][ 'https://exp.example|' . $slug ] );
			$state['keys'][ JZFX_KEY ]['expires_at'] = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
			update_option( 'jzfx_state', $state, false );
			// This plugin "arrives" with no activation record for the key.
			delete_option( Library::client( $slug )->state_option() );
			$result = Library::clear_site_key();
			$state  = jzfx_state();
			jzfx_check( true === $result['ok'], 'removal completes', $result['results'] );
			jzfx_check( empty( array_filter( $state['activations'][ JZFX_KEY ] ?? array() ) ), 'libtwo released, nothing left on the server', $state['activations'][ JZFX_KEY ] ?? array() );
			break;

		case 'expired_refusal_keeps_held':
			// An expired refusal on re-activation must not hide an activation the server still holds.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			Library::set_site_key( JZFX_KEY );
			$state                                 = jzfx_state();
			$state['keys'][ JZFX_KEY ]['expires_at'] = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
			update_option( 'jzfx_state', $state, false );
			$client = Library::client( $slug );
			$client->activate_site_key();
			jzfx_check( 'held' === $client->activation_known( JZFX_KEY ), 'still known held after the expired refusal', $client->activation_known( JZFX_KEY ) );
			break;

		case 'failed_replace_keeps_old_knowledge':
			// Codex round 6, H-2: a failed attempt with key B must not erase what is known about key A.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array(), 'FX-NEW-SITE-KEY-9' => array() ) );
			Library::set_site_key( JZFX_KEY );
			$state                             = jzfx_state();
			$state['lose_activate_reply_once'] = array( $slug, JZFX_LIBTWO );
			update_option( 'jzfx_state', $state, false );
			$set = Library::set_site_key( 'FX-NEW-SITE-KEY-9' );
			jzfx_check( false === $set['ok'] && JZFX_KEY === Library::site_key(), 'replacement not kept; key A retained', $set['message'] );
			jzfx_check( 'held' === Library::client( $slug )->activation_known( JZFX_KEY ), 'A still known held', Library::client( $slug )->activation_known( JZFX_KEY ) );
			$result = Library::clear_site_key();
			$state  = jzfx_state();
			jzfx_check( true === $result['ok'] && empty( array_filter( $state['activations'][ JZFX_KEY ] ?? array() ) ), 'removing A releases it on the server', $state['activations'][ JZFX_KEY ] ?? array() );
			break;

		case 'old_record_shape_released':
			// Codex round 6, H-1: a record from before the knowledge field must still be released.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			Library::set_site_key( JZFX_KEY );
			foreach ( array( $slug, JZFX_LIBTWO ) as $s ) {
				$c      = Library::client( $s );
				$record = get_option( $c->state_option() );
				unset( $record['activation'] );
				update_option( $c->state_option(), $record, true );
			}
			$result = Library::clear_site_key();
			$state  = jzfx_state();
			jzfx_check( true === $result['ok'] && empty( array_filter( $state['activations'][ JZFX_KEY ] ?? array() ) ), 'old-shape records: removal releases everything', $result['results'] );
			break;

		case 'history_cap_keeps_held':
			// Codex round 7: the history cap must never evict the kept key's 'held' entry.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			Library::set_site_key( JZFX_KEY );
			$state                                 = jzfx_state();
			$state['keys'][ JZFX_KEY ]['expires_at'] = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
			update_option( 'jzfx_state', $state, false );
			Library::set_site_key( JZFX_KEY );
			$state                                 = jzfx_state();
			$state['keys'][ JZFX_KEY ]['expires_at'] = '';
			$state['offline']                        = true;
			update_option( 'jzfx_state', $state, false );
			for ( $i = 1; $i <= 10; $i++ ) {
				Library::set_site_key( sprintf( 'FX-TRY-KEY-%04d', $i ) );
			}
			jzfx_check( JZFX_KEY === Library::site_key() && 'held' === Library::client( $slug )->activation_known( JZFX_KEY ), 'after 10 failed replacements A is still known held', Library::client( $slug )->activation_known( JZFX_KEY ) );
			$state            = jzfx_state();
			$state['offline'] = false;
			update_option( 'jzfx_state', $state, false );
			$result = Library::clear_site_key();
			$state  = jzfx_state();
			jzfx_check( true === $result['ok'] && empty( array_filter( $state['activations'][ JZFX_KEY ] ?? array() ) ), 'removal releases A on the server', $state['activations'][ JZFX_KEY ] ?? array() );
			break;

		case 'fallback_still_released':
			// Codex round 8, H-1: a plugin that fell back to its staff key still has its site-key activation released.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array(), JZFX_STAFF => array() ) );
			jzfx_activate_on_server( JZFX_STAFF, $slug );
			jzfx_write_legacy( $slug, JZFX_STAFF );
			Library::set_site_key( JZFX_KEY );
			$state                               = jzfx_state();
			$state['keys'][ JZFX_KEY ]['status'] = 'revoked';
			update_option( 'jzfx_state', $state, false );
			$client = Library::client( $slug );
			$client->check();
			jzfx_check( 'legacy' === $client->key_source() && 'held' === $client->activation_known( JZFX_KEY ), 'fell back to the staff key; site-key activation still known held', $client->key_source() );
			$result = Library::clear_site_key();
			$state  = jzfx_state();
			jzfx_check( true === $result['ok'] && empty( array_filter( $state['activations'][ JZFX_KEY ] ?? array() ) ), 'removal released the site-key activation', $state['activations'][ JZFX_KEY ] ?? array() );
			jzfx_check( ! empty( $state['activations'][ JZFX_STAFF ][ jzfx_origin( Library::site_url() ) . '|' . $slug ] ), 'the staff key activation is untouched' );
			break;

		case 'lost_reply_clone':
			// Codex round 8, H-2: a lost activation reply still pins the attempt to production.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			$state                             = jzfx_state();
			$state['lose_activate_reply_once'] = array( JZFX_LIBTWO );
			update_option( 'jzfx_state', $state, false );
			add_filter( 'jezpress_licensing_site_url', static fn() => 'https://prod2.example', 20 );
			$set = Library::set_site_key( JZFX_KEY );
			jzfx_check( true === $set['ok'], 'key saved (the first plugin accepted it)' );
			remove_all_filters( 'jezpress_licensing_site_url', 20 );
			add_filter( 'jezpress_licensing_site_url', static fn() => 'https://clone2.example', 20 );
			update_option( 'jzfx_log', array(), false );
			$clone = jzfx_client( JZFX_LIBTWO );
			$clone->check();
			jzfx_check( 0 === count( array_filter( jzfx_log(), static fn( $r ) => '/api/v1/license/activate' === $r['path'] ) ), 'the clone made no activation' );
			break;

		case 'visitor_no_update_fetch':
			// Codex round 9, H-2: a visitor (or admin-ajax) request never fetches; the last entry is carried over.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			jzfx_activate_on_server( JZFX_KEY, $slug );
			$client   = jzfx_client( $slug );
			$basename = $client->basename();
			$previous = (object) array(
				'checked'  => array( $basename => '1.0.0' ),
				'response' => array( $basename => (object) array( 'new_version' => '9.9.9', 'package' => 'https://updates.jezpress.com/api/v1/download?plugin=x' ) ),
			);
			set_site_transient( 'update_plugins', $previous );
			update_option( 'jzfx_log', array(), false );
			jzfx_check( false === Library::may_call_remote(), 'this request is a visitor request' );
			$built = $client->inject_update( (object) array( 'checked' => array( $basename => '1.0.0' ), 'response' => array(), 'no_update' => array() ) );
			jzfx_check( 0 === count( jzfx_log() ), 'no request to the update server', count( jzfx_log() ) );
			jzfx_check( isset( $built->response[ $basename ] ) && '9.9.9' === $built->response[ $basename ]->new_version, 'the update banner entry is carried over' );
			delete_site_transient( 'update_plugins' );
			break;

		case 'stale_banner_not_carried':
			// Library 1.0.1: the entry carried on a visitor request is dropped when it offers the version already installed.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			jzfx_activate_on_server( JZFX_KEY, $slug );
			$client   = jzfx_client( $slug );
			$basename = $client->basename();
			$previous = (object) array(
				'checked'  => array( $basename => '0.9.0' ),
				'response' => array( $basename => (object) array( 'new_version' => '1.0.0', 'package' => 'https://updates.jezpress.com/api/v1/download?plugin=x' ) ),
			);
			set_site_transient( 'update_plugins', $previous );
			update_option( 'jzfx_log', array(), false );
			jzfx_check( false === Library::may_call_remote(), 'this request is a visitor request' );
			$built = $client->inject_update( (object) array( 'checked' => array( $basename => '1.0.0' ), 'response' => array(), 'no_update' => array() ) );
			jzfx_check( 0 === count( jzfx_log() ), 'no request to the update server', count( jzfx_log() ) );
			jzfx_check( ! isset( $built->response[ $basename ] ), 'an entry offering the installed version is not carried over' );
			delete_site_transient( 'update_plugins' );
			break;

		case 'up_to_date_clears_banner':
			// Library 1.0.1: a fetch that finds the site current removes any banner entry left in the transient.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ), array( 'latest' => '1.0.0' ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			jzfx_activate_on_server( JZFX_KEY, $slug );
			$client   = jzfx_client( $slug );
			$basename = $client->basename();
			set_current_screen( 'update-core' ); // An admin page: fetching is allowed.
			$built = $client->inject_update(
				(object) array(
					'checked'   => array( $basename => '1.0.0' ),
					'response'  => array( $basename => (object) array( 'new_version' => '1.0.0', 'package' => 'https://updates.jezpress.com/api/v1/download?plugin=x' ) ),
					'no_update' => array(),
				)
			);
			jzfx_check( ! isset( $built->response[ $basename ] ), 'no update offered when the server version equals the installed one' );
			jzfx_check( isset( $built->no_update[ $basename ] ) && '1.0.0' === $built->no_update[ $basename ]->new_version, 'the plugin is listed as up to date', $built->no_update[ $basename ]->new_version ?? null );
			break;

		case 'resave_rollback_clone':
			// Codex round 9, H-1: a rolled-back re-save with lost replies still pins the attempt to production.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			add_filter( 'jezpress_licensing_site_url', static fn() => 'https://prod3.example', 20 );
			Library::set_site_key( JZFX_KEY );
			Library::client( JZFX_LIBTWO )->forget_state(); // libtwo "newly installed"
			$state                             = jzfx_state();
			$state['lose_activate_reply_once'] = array( $slug, JZFX_LIBTWO );
			$state['activations']              = array();
			update_option( 'jzfx_state', $state, false );
			// Re-save while the first plugin's activation also looks absent, so nothing is accepted.
			$state            = jzfx_state();
			$state['offline'] = true;
			update_option( 'jzfx_state', $state, false );
			$set = Library::set_site_key( JZFX_KEY );
			jzfx_check( false === $set['ok'], 'all replies lost: not accepted, rolled back', $set['message'] );
			remove_all_filters( 'jezpress_licensing_site_url', 20 );
			add_filter( 'jezpress_licensing_site_url', static fn() => 'https://clone3.example', 20 );
			$state            = jzfx_state();
			$state['offline'] = false;
			update_option( 'jzfx_state', $state, false );
			update_option( 'jzfx_log', array(), false );
			jzfx_client( JZFX_LIBTWO )->check();
			jzfx_check( 0 === count( array_filter( jzfx_log(), static fn( $r ) => '/api/v1/license/activate' === $r['path'] ) ), 'the clone made no activation' );
			break;

		case 'replace_reports_unreleased':
			// Codex round 9, H-3: replacing a key says so when the old key could not be released.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array(), 'FX-NEW-SITE-KEY-9' => array() ) );
			Library::set_site_key( JZFX_KEY );
			$state                   = jzfx_state();
			$state['refuse_release'] = true;
			update_option( 'jzfx_state', $state, false );
			$result = Library::set_site_key( 'FX-NEW-SITE-KEY-9' );
			jzfx_check( true === $result['ok'] && false !== strpos( $result['message'], 'could not be released' ), 'new key saved, and the unreleased old activations are reported', $result['message'] );
			break;

		case 'lazy_activation':
			// A plugin installed after the site was keyed activates itself on first check.
			jzfx_reset();
			jzfx_server( array( JZFX_KEY => array() ) );
			update_option( Library::SITE_KEY_OPTION, JZFX_KEY );
			$client = jzfx_client( $slug );
			jzfx_check( 'active' === $client->check(), 'first check activated the site key', $client->status() );
			$activations = array_filter( jzfx_log(), static fn( $r ) => '/api/v1/license/activate' === $r['path'] );
			jzfx_check( 1 === count( $activations ), 'exactly one activation call', count( $activations ) );
			break;

		case 'mismatch':
			jzfx_reset();
			jzfx_server( array( JZFX_STAFF => array() ) );
			jzfx_activate_on_server( JZFX_STAFF, $slug, 'https://some-other-address.example' );
			jzfx_write_legacy( $slug, JZFX_STAFF );
			Library::client( $slug )->check();
			$client = jzfx_client( $slug );
			jzfx_check( 'mismatch' === $client->status(), 'status mismatch, not invalid', $client->status() );
			jzfx_check( false !== strpos( jzfx_notice(), 'not activated for' ), 'notice says the address is not activated' );
			jzfx_check( 0 === count( array_filter( jzfx_log(), static fn( $r ) => '/api/v1/license/activate' === $r['path'] ) ), 'a staff key is never auto-activated' );
			break;

		case 'audit':
			// Order rule: a licensed plugin not on the library blocks staff-key removal.
			jzfx_reset();
			update_option( 'jzwb_lic_' . substr( md5( 'jezpress-oldone' ), 0, 8 ), array( 'key' => 'x' ) );
			$missing = wp_list_pluck( Library::unmigrated_plugins(), 'slug' );
			jzfx_check( array( 'jezpress-oldone' ) === $missing, 'audit lists the plugin that is not on the library', $missing );
			delete_option( 'jzwb_lic_' . substr( md5( 'jezpress-oldone' ), 0, 8 ) );
			jzfx_check( array() === Library::unmigrated_plugins(), 'audit clean once it is gone' );
			break;

		default:
			throw new RuntimeException( 'Unknown case ' . $case );
	}
} catch ( Throwable $e ) {
	$error = get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
}

file_put_contents(
	'/jzfx-results/' . $case . '.json',
	wp_json_encode(
		array(
			'case'   => $case,
			'checks' => $jzfx_checks,
			'error'  => $error,
		),
		JSON_PRETTY_PRINT
	)
);
