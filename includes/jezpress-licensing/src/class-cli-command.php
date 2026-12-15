<?php
/**
 * `wp jezpress-license` - set and inspect the site's one licence key.
 *
 * How wp-support keys a site. A key can not be pushed as an option write into
 * the pre-library per-plugin rows (they are XOR'd and signed, and most older
 * licence classes delete a row they did not sign); this command is the one
 * supported way in.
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
 * Manage the JezPress licence key for this site.
 *
 * ## EXAMPLES
 *
 *     # Key the site, activating every JezPress plugin that runs the library.
 *     $ wp jezpress-license set ABCD-EFGH-IJKL-MNOP
 *
 *     # Before taking staff keys off: is every licensed plugin on the library?
 *     $ wp jezpress-license audit
 *
 * @since 1.0.0
 */
final class CLI_Command {

	/**
	 * Store the site key and activate it for every JezPress plugin on the library.
	 *
	 * Kept only if the server accepts it for at least one plugin.
	 *
	 * ## OPTIONS
	 *
	 * <key>
	 * : The licence key.
	 *
	 * @param array<int, string>    $args       Positional.
	 * @param array<string, string> $assoc_args Associative.
	 * @return void
	 */
	public function set( array $args, array $assoc_args ): void {
		$result = Library::set_site_key( (string) ( $args[0] ?? '' ) );
		$rows   = array();

		foreach ( $result['results'] as $slug => $row ) {
			$rows[] = array(
				'plugin'  => $slug,
				'status'  => $row['transport'] ? 'unreachable' : $row['state'],
				'message' => $row['message'],
			);
		}

		if ( array() !== $rows ) {
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'plugin', 'status', 'message' ) );
		}

		if ( ! $result['ok'] ) {
			\WP_CLI::error( $result['message'] );
		}

		if ( array() === $rows ) {
			\WP_CLI::warning( 'No plugin on this site runs the JezPress licensing library yet. The key is stored and will be used as they update.' );
		}

		\WP_CLI::success( $result['message'] );
	}

	/**
	 * Show each library plugin's key source and licence status. No network.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional.
	 * @param array<string, string> $assoc_args Associative.
	 * @return void
	 */
	public function status( array $args, array $assoc_args ): void {
		$rows = array();

		foreach ( Library::clients() as $client ) {
			$stored = $client->stored();
			$rows[] = array(
				'plugin'     => $client->slug(),
				'version'    => $client->version(),
				'source'     => $client->key_source(),
				'key'        => Library::mask( $client->key() ),
				'status'     => $client->status(),
				'expires_at' => $stored['expires_at'],
				'last_check' => $stored['last_check'] > 0 ? gmdate( 'Y-m-d H:i', $stored['last_check'] ) . 'Z' : '',
				'message'    => '' !== $stored['transport_error'] ? $stored['transport_error'] : $stored['message'],
			);
		}

		\WP_CLI::log( sprintf( 'Library %s. Site address: %s. Site key: %s.', Library::version(), Library::site_url(), '' === Library::site_key() ? 'none' : Library::mask( Library::site_key() ) ) );
		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'plugin', 'version', 'source', 'key', 'status', 'expires_at', 'last_check', 'message' ) );
	}

	/**
	 * Check every library plugin with the server now, then show the status.
	 *
	 * @param array<int, string>    $args       Positional.
	 * @param array<string, string> $assoc_args Associative.
	 * @return void
	 */
	public function check( array $args, array $assoc_args ): void {
		foreach ( Library::clients() as $client ) {
			$client->check();
			$client->clear_update_cache();
		}

		delete_site_transient( 'update_plugins' );

		$this->status( $args, $assoc_args );
	}

	/**
	 * Remove the site key. Plugins fall back to any earlier per-plugin key.
	 *
	 * ## OPTIONS
	 *
	 * [--keep-activations]
	 * : Do not free this site's activations on the server first.
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 *
	 * @param array<int, string>    $args       Positional.
	 * @param array<string, string> $assoc_args Associative.
	 * @return void
	 */
	public function clear( array $args, array $assoc_args ): void {
		if ( '' === Library::site_key() ) {
			\WP_CLI::success( 'No site key is set.' );
			return;
		}

		\WP_CLI::confirm( 'Remove the site licence key from this site?', $assoc_args );

		$result = Library::clear_site_key( ! isset( $assoc_args['keep-activations'] ) );

		foreach ( $result['results'] as $slug => $outcome ) {
			\WP_CLI::log( sprintf( '%s: activation %s', $slug, $outcome ) );
		}

		if ( ! $result['ok'] ) {
			\WP_CLI::error( $result['message'] );
		}

		\WP_CLI::success( $result['message'] );
	}

	/**
	 * List licensed plugins on this site that do not run the library yet.
	 *
	 * Exits 1 while any remain: no staff key comes off a site until every
	 * licensed plugin on it runs the library, because that plugin's next update
	 * is authorised by the old key.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional.
	 * @param array<string, string> $assoc_args Associative.
	 * @return void
	 */
	public function audit( array $args, array $assoc_args ): void {
		$rows = array();

		foreach ( Library::clients() as $client ) {
			$rows[] = array(
				'plugin'     => $client->slug(),
				'library'    => 'yes',
				'staff_key'  => '' !== $client->legacy_key() ? 'present' : '',
				'source'     => $client->key_source(),
				'status'     => $client->status(),
			);
		}

		$missing = Library::unmigrated_plugins();

		foreach ( $missing as $plugin ) {
			$rows[] = array(
				'plugin'    => $plugin['slug'],
				'library'   => 'NO',
				'staff_key' => 'present',
				'source'    => 'legacy',
				'status'    => $plugin['active'] ? 'active plugin' : 'inactive plugin',
			);
		}

		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'plugin', 'library', 'staff_key', 'source', 'status' ) );

		if ( array() !== $missing ) {
			\WP_CLI::warning( sprintf( '%d licensed plugin(s) do not run the library yet. Leave the staff keys on this site.', count( $missing ) ) );
			\WP_CLI::halt( 1 );
		}

		\WP_CLI::success( 'Every licensed plugin on this site runs the library.' );
	}

	/**
	 * Take the staff (pre-library) keys off this site, plugin by plugin.
	 *
	 * Refuses unless `audit` is clean, a site key is set, and every library
	 * plugin holding a staff key is active on the site key. For each, frees the
	 * staff key's activation on the server and deletes the old local row.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 *
	 * @subcommand forget-staff-keys
	 *
	 * @param array<int, string>    $args       Positional.
	 * @param array<string, string> $assoc_args Associative.
	 * @return void
	 */
	public function forget_staff_keys( array $args, array $assoc_args ): void {
		$missing = Library::unmigrated_plugins();

		if ( array() !== $missing ) {
			\WP_CLI::error( sprintf( 'Refused: %s still depend on a staff key for their library update. Run `wp jezpress-license audit`.', implode( ', ', wp_list_pluck( $missing, 'slug' ) ) ) );
		}

		if ( '' === Library::site_key() ) {
			\WP_CLI::error( 'Refused: no site key is set. Run `wp jezpress-license set <key>` first.' );
		}

		if ( ! Library::release_is_safe() ) {
			\WP_CLI::error( 'Refused: this site lives in a subfolder, and the server records activations by scheme and host only - a release from here would free the activation of the site at the root of this host. Free the staff keys from the JezPress dashboard instead.' );
		}

		$targets = array();

		foreach ( Library::clients() as $client ) {
			if ( '' === $client->legacy_key() ) {
				continue;
			}

			$client->check();

			if ( 'site' !== $client->key_source() || 'active' !== $client->status() ) {
				\WP_CLI::error( sprintf( 'Refused: %s is not active on the site key (status %s, source %s).', $client->slug(), $client->status(), $client->key_source() ) );
			}

			$targets[] = $client;
		}

		if ( array() === $targets ) {
			\WP_CLI::success( 'No staff keys on this site.' );
			return;
		}

		\WP_CLI::confirm( sprintf( 'Release and delete the staff key for %d plugin(s)?', count( $targets ) ), $assoc_args );

		$failed = array();

		foreach ( $targets as $client ) {
			// A staff key that is also the site key is live: releasing it would
			// leave the plugin with no activation. Delete the local row only.
			if ( $client->legacy_key() === Library::site_key() ) {
				delete_option( $client->legacy_option() );
				\WP_CLI::log( sprintf( '%s: the staff key is the site key - kept on the server, local row deleted.', $client->slug() ) );
				continue;
			}

			// The local row is deleted only once the server confirms the release;
			// otherwise the staff activation would linger with nothing pointing at it.
			if ( ! $client->release( $client->legacy_key() ) ) {
				$failed[] = $client->slug();
				\WP_CLI::warning( sprintf( '%s: the server did not confirm the release - staff key kept.', $client->slug() ) );
				continue;
			}

			delete_option( $client->legacy_option() );
			\WP_CLI::log( sprintf( '%s: staff key released on the server, local row deleted.', $client->slug() ) );
		}

		if ( array() !== $failed ) {
			\WP_CLI::error( sprintf( 'Not finished: %s still hold their staff key. Run the command again.', implode( ', ', $failed ) ) );
		}

		\WP_CLI::success( 'Staff keys removed from this site.' );
	}
}
