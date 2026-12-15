<?php
/**
 * Fixture update server for licensing_test.py - installed as a mu-plugin in a
 * throwaway WordPress Playground. Never ship this.
 *
 * Answers every request to updates.jezpress.com in-process, through
 * `pre_http_request`. The reply shapes are the REAL server's, not guesses:
 * refusals read from jezweb/jezpress-update-server (src/lib/license.ts 83-94,
 * src/routes/public.ts 539-578, via the PR #4 review) and probed live on
 * 22 Oct 2026 with a made-up key:
 *
 *   validate, bad key  {"success":false,"valid":false,"error":"invalid_license","message":"License key is invalid or revoked"}
 *   activate, bad key  {"success":false,"error":"invalid_license","message":"License key is invalid"}       (no `valid`)
 *   expired, any route {"success":false,"valid":false,"error":"expired_license","message":"License has expired"}  (no date)
 *   deactivate, none   {"success":false,"error":"deactivation_failed","message":"Failed to deactivate license"}
 *   update, no key     {"success":false,"error":"license_required","message":"This plugin requires a valid license key"}
 *   update, success    success, update_available, version, channel, download_url
 *                      (/api/v1/download?plugin=&version=&site_url=[&license_key=]),
 *                      changelog, requires_php, requires_wp, tested_wp - nothing else
 *   wrong method       HTTP 404 {"success":false,"error":"not_found"}
 *
 * NOT yet confirmed against the server source, so the client must not depend
 * on them: `plugin_not_covered` (a key scoped to another plugin),
 * `activation_limit_reached`, and the nested success shape below.
 *
 * Activations are matched on scheme + host only, as the server does
 * (auth.ts:214) - a subfolder install shares its host's activation.
 *
 * Successful licence replies NEST the licence (`license.status`,
 * `license.expires_at`), as wp-plugin-template#2 records from a live check.
 * With `flat` set they put the fields at the top level instead - a parser
 * robustness case, not a server shape.
 *
 * State lives in the `jzfx_state` option; every request is appended to
 * `jzfx_log`. Every other outbound request is refused, so a run is offline and
 * deterministic (define JZFX_ALLOW_OTHER_HOSTS to let them through on staging).
 *
 * @package JezPress\Licensing\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Default fixture state.
 *
 * @return array<string, mixed>
 */
function jzfx_default_state(): array {
	return array(
		'keys'           => array(),
		'activations'    => array(),
		'offline'        => false,
		'flat'           => false,
		'empty_download' => false,
		'refuse_release' => false,
		'refuse_release_once' => array(),
		'lose_activate_reply_once' => array(),
		'latest'         => '9.9.9',
	);
}

/**
 * Current state.
 *
 * @return array<string, mixed>
 */
function jzfx_state(): array {
	$state = get_option( 'jzfx_state' );
	return is_array( $state ) ? array_merge( jzfx_default_state(), $state ) : jzfx_default_state();
}

/**
 * The server's activation identity: scheme + host, nothing else.
 *
 * @param string $url Site URL.
 * @return string
 */
function jzfx_origin( string $url ): string {
	$parts = wp_parse_url( $url );
	return strtolower( ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' ) );
}

/**
 * HTTP-shaped response.
 *
 * @param array<string, mixed> $body Body.
 * @param int                  $code Status.
 * @return array<string, mixed>
 */
function jzfx_reply( array $body, int $code = 200 ): array {
	return array(
		'headers'  => array( 'content-type' => 'application/json' ),
		'body'     => wp_json_encode( $body ),
		'response' => array(
			'code'    => $code,
			'message' => 200 === $code ? 'OK' : 'Not Found',
		),
		'cookies'  => array(),
		'filename' => null,
	);
}

/**
 * Why a key cannot be used for a plugin, or '' when it can.
 *
 * @param array<string, mixed> $state  State.
 * @param string               $key    Key.
 * @param string               $plugin Plugin slug.
 * @return string
 */
function jzfx_refusal( array $state, string $key, string $plugin ): string {
	if ( '' === $key ) {
		return 'license_required';
	}
	if ( ! isset( $state['keys'][ $key ] ) || 'revoked' === $state['keys'][ $key ]['status'] ) {
		return 'invalid_license';
	}
	$licence = $state['keys'][ $key ];
	if ( '' !== $licence['expires_at'] && strtotime( $licence['expires_at'] ) < time() ) {
		return 'expired_license';
	}
	if ( ! in_array( '*', $licence['plugins'], true ) && ! in_array( $plugin, $licence['plugins'], true ) ) {
		return 'plugin_not_covered';
	}
	return '';
}

/**
 * A licence refusal, flat, as the server sends it.
 *
 * @param string $reason Refusal code.
 * @param string $route  validate|activate|update.
 * @return array<string, mixed>
 */
function jzfx_licence_no( string $reason, string $route ): array {
	$messages = array(
		'invalid_license'          => 'activate' === $route ? 'License key is invalid' : 'License key is invalid or revoked',
		'expired_license'          => 'License has expired',
		'plugin_not_covered'       => 'License does not cover this plugin',
		'domain_not_registered'    => 'This domain is not registered for this license',
		'license_required'         => 'This plugin requires a valid license key',
		'activation_limit_reached' => 'Activation limit reached',
	);
	$body = array( 'success' => false );
	if ( 'activate' !== $route || 'expired_license' === $reason ) {
		$body['valid'] = false;
	}
	$body['error']   = $reason;
	$body['message'] = $messages[ $reason ] ?? $reason;
	return $body;
}

/**
 * A successful licence reply.
 *
 * @param array<string, mixed> $state State.
 * @param string               $key   Key.
 * @return array<string, mixed>
 */
function jzfx_licence_ok( array $state, string $key ): array {
	$expires = '' === $state['keys'][ $key ]['expires_at'] ? null : $state['keys'][ $key ]['expires_at'];

	if ( $state['flat'] ) {
		return array(
			'success' => true,
			'valid'   => true,
			'status'  => 'active',
			'expires' => $expires,
		);
	}

	return array(
		'success' => true,
		'valid'   => true,
		'license' => array(
			'status'     => 'active',
			'expires_at' => $expires,
		),
	);
}

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || 'updates.jezpress.com' !== ( $parts['host'] ?? '' ) ) {
			// On staging, a retrofitted plugin's feature check (#3) needs its own APIs:
			// define JZFX_ALLOW_OTHER_HOSTS in wp-config.php to let them through.
			if ( defined( 'JZFX_ALLOW_OTHER_HOSTS' ) && JZFX_ALLOW_OTHER_HOSTS ) {
				return $pre;
			}
			return new WP_Error( 'jzfx_blocked', 'Outbound request blocked by the licensing fixture: ' . $url );
		}

		$state  = jzfx_state();
		$method = strtoupper( $args['method'] ?? 'GET' );
		$path   = $parts['path'] ?? '';
		$params = array();

		if ( 'GET' === $method ) {
			parse_str( $parts['query'] ?? '', $params );
		} else {
			$decoded = json_decode( (string) ( $args['body'] ?? '' ), true );
			$params  = is_array( $decoded ) ? $decoded : array();
		}

		$headers = array_change_key_case( (array) ( $args['headers'] ?? array() ) );
		$log     = get_option( 'jzfx_log', array() );
		$log[]   = array(
			'method'   => $method,
			'path'     => $path,
			'params'   => $params,
			'has_auth' => isset( $headers['authorization'] ),
		);
		update_option( 'jzfx_log', $log, false );

		if ( $state['offline'] ) {
			return new WP_Error( 'http_request_failed', 'Fixture: server unreachable.' );
		}

		$key        = (string) ( $params['license_key'] ?? '' );
		$plugin     = (string) ( $params['plugin'] ?? '' );
		$site       = (string) ( $params['site_url'] ?? '' );
		$activation = jzfx_origin( $site ) . '|' . $plugin;
		$refusal    = jzfx_refusal( $state, $key, $plugin );

		switch ( $method . ' ' . $path ) {
			case 'GET /api/v1/update':
				if ( '' === $refusal && empty( $state['activations'][ $key ][ $activation ] ) ) {
					$refusal = 'domain_not_registered';
				}
				if ( '' !== $refusal ) {
					return jzfx_reply( jzfx_licence_no( $refusal, 'update' ) );
				}
				$download = add_query_arg(
					array_map(
						'rawurlencode',
						array(
							'plugin'      => $plugin,
							'version'     => $state['latest'],
							'site_url'    => $site,
							'license_key' => $key,
						)
					),
					'https://updates.jezpress.com/api/v1/download'
				);
				return jzfx_reply(
					array(
						'success'          => true,
						'update_available' => version_compare( $state['latest'], (string) ( $params['version'] ?? '0' ), '>' ),
						'version'          => $state['latest'],
						'channel'          => 'stable',
						'download_url'     => $state['empty_download'] ? '' : $download,
						'changelog'        => '- Fixture changelog.',
						'requires_php'     => '8.1',
						'requires_wp'      => '6.0',
						'tested_wp'        => '6.8',
					)
				);

			case 'POST /api/v1/license/activate':
				if ( '' !== $refusal ) {
					return jzfx_reply( jzfx_licence_no( $refusal, 'activate' ) );
				}
				$limit = (int) ( $state['keys'][ $key ]['limit'] ?? 0 );
				$used  = isset( $state['activations'][ $key ] ) ? count( $state['activations'][ $key ] ) : 0;
				if ( $limit > 0 && $used >= $limit && empty( $state['activations'][ $key ][ $activation ] ) ) {
					return jzfx_reply( jzfx_licence_no( 'activation_limit_reached', 'activate' ) );
				}
				$state['activations'][ $key ][ $activation ] = true;
				// The server commits the activation, but the reply never arrives.
				if ( in_array( $plugin, (array) $state['lose_activate_reply_once'], true ) ) {
					$state['lose_activate_reply_once'] = array_values( array_diff( (array) $state['lose_activate_reply_once'], array( $plugin ) ) );
					update_option( 'jzfx_state', $state, false );
					return new WP_Error( 'http_request_failed', 'Fixture: reply lost after the activation was committed.' );
				}
				update_option( 'jzfx_state', $state, false );
				return jzfx_reply( jzfx_licence_ok( $state, $key ) );

			case 'POST /api/v1/license/validate':
				if ( '' !== $refusal ) {
					return jzfx_reply( jzfx_licence_no( $refusal, 'validate' ) );
				}
				if ( empty( $state['activations'][ $key ][ $activation ] ) ) {
					return jzfx_reply( jzfx_licence_no( 'domain_not_registered', 'validate' ) );
				}
				return jzfx_reply( jzfx_licence_ok( $state, $key ) );

			case 'POST /api/v1/license/deactivate':
				// A one-off failure for listed plugins (a timeout the server shrugged off).
				if ( in_array( $plugin, (array) $state['refuse_release_once'], true ) ) {
					$state['refuse_release_once'] = array_values( array_diff( (array) $state['refuse_release_once'], array( $plugin ) ) );
					update_option( 'jzfx_state', $state, false );
					return jzfx_reply(
						array(
							'success' => false,
							'error'   => 'deactivation_failed',
							'message' => 'Failed to deactivate license',
						)
					);
				}
				if ( $state['refuse_release'] || empty( $state['activations'][ $key ][ $activation ] ) ) {
					return jzfx_reply(
						array(
							'success' => false,
							'error'   => 'deactivation_failed',
							'message' => 'Failed to deactivate license',
						)
					);
				}
				unset( $state['activations'][ $key ][ $activation ] );
				update_option( 'jzfx_state', $state, false );
				return jzfx_reply( array( 'success' => true ) );
		}

		return jzfx_reply(
			array(
				'success' => false,
				'error'   => 'not_found',
				'message' => 'Endpoint not found',
			),
			404
		);
	},
	1,
	3
);

// A second domain, as a multi-domain plugin presents it: `home_url()` answers
// with whichever host served the request; the stored option does not change.
if ( get_option( 'jzfx_second_domain' ) ) {
	add_filter(
		'home_url',
		static fn( $url ) => is_string( $url ) ? (string) preg_replace( '#^https?://[^/]+#', 'https://second-domain.example', $url ) : $url,
		99
	);
}

// The site's reported address, overridden for a case (an https move, a subfolder clone).
$jzfx_site_url = get_option( 'jzfx_site_url' );
if ( is_string( $jzfx_site_url ) && '' !== $jzfx_site_url ) {
	add_filter( 'jezpress_licensing_site_url', static fn() => $jzfx_site_url );
}
