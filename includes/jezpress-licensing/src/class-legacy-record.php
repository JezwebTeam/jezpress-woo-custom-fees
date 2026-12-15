<?php
/**
 * Read-only reader for the per-plugin licence rows written before this library.
 *
 * Every plugin built from wp-plugin-template up to 1.0.4 keeps its own key in
 * `jzwb_lic_<md5(slug)[0..8]>`, XOR'd with a salt and signed. Reading it lets a
 * plugin keep updating on the key it already has (today, a staff key) from the
 * moment it ships the library - which is how the library release itself, and
 * the one after it, reach the site before any site-wide key is set.
 *
 * This class NEVER writes or deletes the row. Removing it is an explicit step,
 * `wp jezpress-license forget-staff-keys`, and only once the site key is live.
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
 * Legacy_Record class
 *
 * @since 1.0.0
 */
final class Legacy_Record {

	/**
	 * The template's option name for a slug.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug Plugin slug on JezPress.
	 * @return string
	 */
	public static function option_name( string $slug ): string {
		return 'jzwb_lic_' . substr( md5( sanitize_title( $slug ) ), 0, 8 );
	}

	/**
	 * The licence key held in a legacy row, or '' when there is none we can read.
	 *
	 * The salt is both the XOR key and the signature salt, and it changed in 1.0.4
	 * (the host was dropped). Each candidate is tried for the decrypt and the
	 * signature together. If no signature matches - a row from a fork that signed
	 * differently - a decrypt that yields a well-formed key is still accepted:
	 * the server is the gate, so the signature here only picks the right salt.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug   Plugin slug on JezPress.
	 * @param string $option Option name holding the row.
	 * @return string
	 */
	public static function key( string $slug, string $option ): string {
		$stored = get_option( $option );

		if ( ! is_array( $stored ) || ! isset( $stored['key'] ) || ! is_string( $stored['key'] ) || '' === $stored['key'] ) {
			return '';
		}

		if ( empty( $stored['_enc'] ) ) {
			return self::well_formed( $stored['key'] );
		}

		$cipher = base64_decode( $stored['key'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $cipher ) {
			return '';
		}

		$salts    = self::salts( sanitize_title( $slug ) );
		$fallback = '';

		foreach ( $salts as $salt ) {
			$key = self::xor_string( $cipher, $salt );

			if ( isset( $stored['_sig'] ) && is_string( $stored['_sig'] ) ) {
				$signature = hash(
					'sha256',
					implode(
						'|',
						array(
							$key,
							isset( $stored['status'] ) && is_scalar( $stored['status'] ) ? (string) $stored['status'] : '',
							isset( $stored['domain'] ) && is_scalar( $stored['domain'] ) ? (string) $stored['domain'] : '',
							$salt,
						)
					)
				);

				if ( hash_equals( $signature, $stored['_sig'] ) ) {
					return self::well_formed( $key );
				}
			}

			if ( '' === $fallback ) {
				$fallback = self::well_formed( $key );
			}
		}

		return $fallback;
	}

	/**
	 * Candidate salts, current first.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug Sanitised slug.
	 * @return array<int, string>
	 */
	private static function salts( string $slug ): array {
		$auth  = defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : 'jzwb';
		$salts = array( hash( 'sha256', $auth . '|' . $slug ) );

		// Pre-1.0.4 rows were salted with whichever host `home_url()` returned at
		// activation: the canonical one, or a mapped one on a multi-domain site.
		$hosts = array(
			(string) wp_parse_url( Library::site_url(), PHP_URL_HOST ),
			(string) wp_parse_url( home_url(), PHP_URL_HOST ),
		);

		foreach ( array_unique( array_filter( $hosts ) ) as $host ) {
			$salts[] = hash( 'sha256', $auth . '|' . $slug . '|' . $host );
		}

		return $salts;
	}

	/**
	 * XOR a string against a repeating key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $data Data.
	 * @param string $key  Key.
	 * @return string
	 */
	private static function xor_string( string $data, string $key ): string {
		$length = strlen( $key );

		if ( 0 === $length ) {
			return $data;
		}

		$out = '';
		$max = strlen( $data );

		for ( $i = 0; $i < $max; $i++ ) {
			$out .= $data[ $i ] ^ $key[ $i % $length ];
		}

		return $out;
	}

	/**
	 * The key if it looks like a licence key, else ''.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Candidate.
	 * @return string
	 */
	private static function well_formed( string $key ): string {
		return 1 === preg_match( '/^[A-Z0-9][A-Z0-9-]{7,63}$/', $key ) ? $key : '';
	}
}
