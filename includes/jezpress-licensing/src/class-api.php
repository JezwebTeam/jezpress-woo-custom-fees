<?php
/**
 * Transport to updates.jezpress.com, and the parser for its licence replies.
 *
 * Talks to the CURRENT routes only, unchanged: `GET /api/v1/update` with the
 * key as the `license_key` query parameter, and `POST /api/v1/license/*` with
 * the key in the JSON body. They stay as they are until the fleet has updated,
 * because they deliver this library's own release. See
 * .claude/updater-contract.md before changing how either is called.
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
 * Api class
 *
 * @since 1.0.0
 */
final class Api {

	/**
	 * Default server.
	 *
	 * @var string
	 */
	public const DEFAULT_URL = 'https://updates.jezpress.com';

	/**
	 * Request timeout in seconds.
	 *
	 * @var int
	 */
	private const TIMEOUT = 10;

	/**
	 * Error codes meaning "expired". `expired_license` is what the server sends
	 * (on validate, activate and update alike); the others are tolerated.
	 *
	 * @var array<int, string>
	 */
	public const EXPIRED_CODES = array( 'expired_license', 'license_expired', 'expired' );

	/**
	 * POST to a licence route: activate, validate or deactivate.
	 *
	 * @since 1.0.0
	 *
	 * @param string $api_url        Server base URL.
	 * @param string $action         activate|validate|deactivate.
	 * @param string $key            Licence key.
	 * @param string $slug           Plugin slug on JezPress.
	 * @param string $plugin_version Installed plugin version.
	 * @return \stdClass|\WP_Error Decoded reply, or a transport/protocol error.
	 */
	public static function licence( string $api_url, string $action, string $key, string $slug, string $plugin_version ): \stdClass|\WP_Error {
		$site_url = Library::site_url();

		$response = wp_remote_post(
			sprintf( '%s/api/v1/license/%s', $api_url, sanitize_key( $action ) ),
			array(
				'timeout'   => self::TIMEOUT,
				'sslverify' => true,
				'headers'   => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
					'User-Agent'   => 'JezPress/' . $plugin_version . '; ' . $site_url,
				),
				'body'      => wp_json_encode(
					array(
						'license_key' => $key,
						'plugin'      => $slug,
						'site_url'    => $site_url,
						'site_name'   => get_bloginfo( 'name' ),
						'wp_version'  => get_bloginfo( 'version' ),
						'php_version' => PHP_VERSION,
						'plugin_ver'  => $plugin_version,
					)
				),
			)
		);

		return self::decode( $response );
	}

	/**
	 * GET update info for one plugin.
	 *
	 * The key travels as the `license_key` QUERY PARAMETER. The server does not
	 * read an Authorization header on this route; moving the key into one makes
	 * every check anonymous and the plugin silently never updates.
	 *
	 * @since 1.0.0
	 *
	 * @param string $api_url        Server base URL.
	 * @param string $slug           Plugin slug on JezPress.
	 * @param string $plugin_version Installed plugin version.
	 * @param string $key            Licence key, or '' to ask anonymously.
	 * @return \stdClass|\WP_Error
	 */
	public static function update_info( string $api_url, string $slug, string $plugin_version, string $key ): \stdClass|\WP_Error {
		$params = array(
			'plugin'   => $slug,
			'version'  => $plugin_version,
			'site_url' => Library::site_url(),
		);

		if ( '' !== $key ) {
			$params['license_key'] = $key;
		}

		$response = wp_remote_get(
			add_query_arg( array_map( 'rawurlencode', $params ), $api_url . '/api/v1/update' ),
			array(
				'timeout'   => self::TIMEOUT,
				'sslverify' => true,
				'headers'   => array( 'Accept' => 'application/json' ),
			)
		);

		return self::decode( $response );
	}

	/**
	 * Turn a wp_remote_* result into a decoded object or a WP_Error.
	 *
	 * Every refusal on the current routes is HTTP 200 with `success: false`, so a
	 * non-2xx status here is a transport fault (outage, proxy, wrong method), not
	 * an answer about the licence.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed>|\WP_Error $response Raw response.
	 * @return \stdClass|\WP_Error
	 */
	private static function decode( array|\WP_Error $response ): \stdClass|\WP_Error {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( $code < 200 || $code >= 300 ) {
			return new \WP_Error( 'http_' . $code, sprintf( 'Licence server returned HTTP %d.', $code ) );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ) );

		// A 200 carrying `null`, `[]` or a bare string decodes cleanly but is not an
		// object, and every caller reads properties off the result.
		if ( ! $data instanceof \stdClass ) {
			return new \WP_Error( 'bad_json', 'Licence server returned an unreadable reply.' );
		}

		return $data;
	}

	/**
	 * Read a licence reply (activate or validate) into a flat state record.
	 *
	 * The server nests the licence: `{"valid": true, "license": {"status":
	 * "active", "expires_at": "..."}}`. The template up to 1.0.4 read
	 * `$reply->expires` at the top level, found nothing, and recorded every key as
	 * "lifetime" - so an expired key never showed as expired (wp-plugin-template#2).
	 * The nested object is read first; top-level fields are the fallback, because
	 * refusals come back flat, and with no licence object (server src/lib/license.ts):
	 *   validate  `{"success": false, "valid": false, "error": "invalid_license"}`
	 *   activate  `{"success": false, "error": "invalid_license"}`   (no `valid`)
	 *   expired   `{"success": false, "valid": false, "error": "expired_license",
	 *              "message": "License has expired"}`   (no date - the caller keeps
	 *              the expiry it already knew)
	 *
	 * A missing expiry means "no expiry recorded", stored as ''. Nothing here
	 * invents "lifetime". A 200 carrying none of `valid`, `success`, `error` or a
	 * licence status is not an answer at all: it comes back as state 'unreadable'
	 * and the caller treats it like an outage, not a refusal.
	 *
	 * Pure: no WordPress state is read or written, so it is testable on its own.
	 *
	 * @since 1.0.0
	 *
	 * @param \stdClass $reply Decoded reply.
	 * @return array{state: string, expires_at: string, customer: string, email: string, error: string, message: string}
	 */
	public static function parse_licence_reply( \stdClass $reply ): array {
		$licence = ( isset( $reply->license ) && $reply->license instanceof \stdClass ) ? $reply->license : null;

		$read = static function ( string ...$names ) use ( $reply, $licence ): string {
			foreach ( array( $licence, $reply ) as $source ) {
				if ( null === $source ) {
					continue;
				}
				foreach ( $names as $name ) {
					if ( isset( $source->{$name} ) && is_scalar( $source->{$name} ) && '' !== (string) $source->{$name} ) {
						return sanitize_text_field( (string) $source->{$name} );
					}
				}
			}
			return '';
		};

		$error   = isset( $reply->error ) && is_string( $reply->error ) ? sanitize_key( $reply->error ) : '';
		$status  = strtolower( $read( 'status' ) );
		$expires = $read( 'expires_at', 'expires', 'expiry' );

		if ( in_array( strtolower( $expires ), array( 'lifetime', 'never', 'null' ), true ) ) {
			$expires = '';
		}

		if ( ! isset( $reply->valid ) && ! isset( $reply->success ) && '' === $error && '' === $status ) {
			return array(
				'state'      => 'unreadable',
				'expires_at' => '',
				'customer'   => '',
				'email'      => '',
				'error'      => '',
				'message'    => '',
			);
		}

		if ( isset( $reply->valid ) ) {
			$valid = (bool) $reply->valid;
		} elseif ( isset( $reply->success ) ) {
			$valid = (bool) $reply->success;
		} else {
			$valid = 'active' === $status;
		}

		if ( 'domain_not_registered' === $error ) {
			$state = 'mismatch';
		} elseif ( in_array( $error, self::EXPIRED_CODES, true ) || 'expired' === $status ) {
			$state = 'expired';
		} elseif ( '' !== $error || ! $valid || in_array( $status, array( 'revoked', 'disabled', 'inactive', 'invalid' ), true ) ) {
			$state = 'invalid';
		} else {
			$state = 'active';
		}

		if ( 'active' === $state && self::is_past( $expires ) ) {
			$state = 'expired';
		}

		return array(
			'state'      => $state,
			'expires_at' => $expires,
			'customer'   => $read( 'customer_name', 'customer' ),
			'email'      => sanitize_email( $read( 'customer_email', 'email' ) ),
			'error'      => $error,
			'message'    => $read( 'message' ),
		);
	}

	/**
	 * Is a stored expiry in the past?
	 *
	 * @since 1.0.0
	 *
	 * @param string $expires Date string as the server sent it, or ''.
	 * @return bool False for '' or an unparseable value.
	 */
	public static function is_past( string $expires ): bool {
		if ( '' === $expires ) {
			return false;
		}

		$time = strtotime( $expires );

		return false !== $time && $time < time();
	}

	/**
	 * Read an update reply into the fields the WordPress update screens need.
	 *
	 * @since 1.0.0
	 *
	 * @param \stdClass $body Decoded `/api/v1/update` reply.
	 * @return \stdClass|null Null when the reply carries no version (a refusal).
	 */
	public static function parse_update_reply( \stdClass $body ): ?\stdClass {
		if ( empty( $body->version ) || ! is_scalar( $body->version ) ) {
			return null;
		}

		$text = static fn( string $field ): string => isset( $body->{$field} ) && is_scalar( $body->{$field} ) ? sanitize_text_field( (string) $body->{$field} ) : '';
		$html = static fn( string $field ): string => isset( $body->{$field} ) && is_string( $body->{$field} ) ? wp_kses_post( $body->{$field} ) : '';

		$info               = new \stdClass();
		$info->version      = $text( 'version' );
		$info->download_url = isset( $body->download_url ) && is_string( $body->download_url ) ? esc_url_raw( $body->download_url ) : '';
		$info->changelog    = $html( 'changelog' );
		$info->description  = $html( 'description' );
		$info->requires_wp  = $text( 'requires_wp' );
		$info->requires_php = $text( 'requires_php' );
		$info->tested_wp    = $text( 'tested_wp' );
		$info->name         = $text( 'name' );
		$info->author       = $text( 'author' );
		$info->last_updated = $text( 'last_updated' );

		return $info;
	}
}
