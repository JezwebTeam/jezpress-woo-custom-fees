<?php
/**
 * Admin surface: the licence panel, its form handler, and one quiet notice.
 *
 * Wording rule: never tell an admin a feature is, or will be, switched off.
 * A lapsed licence pauses updates and support; the plugin keeps working.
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
 * Admin class
 *
 * @since 1.0.0
 */
final class Admin {

	/**
	 * admin-post.php action.
	 *
	 * @var string
	 */
	private const ACTION = 'jezpress_licensing';

	/**
	 * Operations the panel's forms may post.
	 *
	 * @var array<int, string>
	 */
	private const OPERATIONS = array( 'set', 'check', 'activate', 'remove' );

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	/**
	 * One combined notice, on the Plugins and Updates screens only.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( null === $screen || ! in_array( $screen->id, array( 'plugins', 'update-core', 'plugins-network', 'update-core-network' ), true ) ) {
			return;
		}

		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		$paused = array();

		foreach ( Library::clients() as $client ) {
			if ( ! $client->has_update_access() ) {
				$paused[] = $client;
			}
		}

		if ( array() === $paused ) {
			return;
		}

		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Updates are paused for these JezPress plugins.', 'jezpress-licensing' ) . '</strong> ';
		echo esc_html__( 'They keep working exactly as they are; a current licence brings new versions and support.', 'jezpress-licensing' ) . '</p><ul style="list-style:disc;padding-left:20px;">';

		foreach ( $paused as $client ) {
			echo '<li>' . esc_html( $client->name() ) . ' &ndash; ' . esc_html( self::short_reason( $client ) );

			if ( '' !== $client->settings_url() ) {
				echo ' <a href="' . esc_url( $client->settings_url() ) . '">' . esc_html__( 'Manage licence', 'jezpress-licensing' ) . '</a>';
			}

			echo '</li>';
		}

		echo '</ul></div>';
	}

	/**
	 * One line on why updates are paused.
	 *
	 * @since 1.0.0
	 *
	 * @param Client $client Plugin.
	 * @return string
	 */
	public static function short_reason( Client $client ): string {
		$stored = $client->stored();

		return match ( $client->status() ) {
			/* translators: %s: expiry date. */
			'expired'  => '' !== $stored['expires_at']
				? sprintf( __( 'Updates paused: licence expired on %s', 'jezpress-licensing' ), self::date( $stored['expires_at'] ) )
				: __( 'Updates paused: licence expired', 'jezpress-licensing' ),
			'invalid'  => __( 'Updates paused: licence key not recognised', 'jezpress-licensing' ),
			/* translators: %s: site address. */
			'mismatch' => sprintf( __( 'Updates paused: licence not activated for %s', 'jezpress-licensing' ), $stored['site_url'] ),
			'none'     => __( 'Updates paused: no licence key on this site', 'jezpress-licensing' ),
			default    => '',
		};
	}

	/**
	 * Render the licence panel for one plugin.
	 *
	 * Viewing the panel is an explicit admin action, so a stale state is checked
	 * with the server here (the daily cron does it otherwise).
	 *
	 * @since 1.0.0
	 *
	 * @param Client $client Plugin.
	 * @return void
	 */
	public static function render_panel( Client $client ): void {
		if ( $client->is_stale() && Library::may_call_remote() ) {
			$client->check();
		}

		$status   = $client->status();
		$stored   = $client->stored();
		$key      = $client->key();
		$source   = $client->key_source();
		$can_edit = current_user_can( 'manage_options' );
		$badge    = self::badge( $status );

		self::flash();
		?>
		<div class="jezpress-licence-panel" style="max-width:800px;margin-top:20px;">
			<div style="background:#fff;padding:20px;border:1px solid #c3c4c7;box-shadow:0 1px 1px rgba(0,0,0,.04);">
				<h2 style="margin-top:0;">
					<?php esc_html_e( 'Licence', 'jezpress-licensing' ); ?>
					<span style="background:<?php echo esc_attr( $badge[1] ); ?>;color:#fff;padding:3px 8px;border-radius:3px;font-size:12px;margin-left:10px;"><?php echo esc_html( $badge[0] ); ?></span>
				</h2>

				<p><?php echo esc_html( self::explain( $client, $status ) ); ?></p>

				<table class="form-table" role="presentation">
					<?php if ( '' !== $key ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Key', 'jezpress-licensing' ); ?></th>
							<td>
								<code><?php echo esc_html( Library::mask( $key ) ); ?></code>
								<p class="description">
									<?php
									echo 'site' === $source
										? esc_html__( 'Site key, shared by every JezPress plugin on this site.', 'jezpress-licensing' )
										: esc_html__( "This plugin's own key, from before site-wide keys.", 'jezpress-licensing' );
									?>
								</p>
							</td>
						</tr>
					<?php endif; ?>
					<?php if ( '' !== $stored['state'] ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Expires', 'jezpress-licensing' ); ?></th>
							<td><?php echo '' !== $stored['expires_at'] ? esc_html( self::date( $stored['expires_at'] ) ) : esc_html__( 'No expiry recorded', 'jezpress-licensing' ); ?></td>
						</tr>
					<?php endif; ?>
					<?php if ( '' !== $stored['customer'] ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Licensed to', 'jezpress-licensing' ); ?></th>
							<td><?php echo esc_html( $stored['customer'] ); ?></td>
						</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Site address', 'jezpress-licensing' ); ?></th>
						<td><code><?php echo esc_html( Library::site_url() ); ?></code></td>
					</tr>
					<?php if ( $stored['last_check'] > 0 ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Last checked', 'jezpress-licensing' ); ?></th>
							<td>
								<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $stored['last_check'] ) ); ?>
								<?php if ( '' !== $stored['transport_error'] ) : ?>
									<p class="description">
										<?php
										/* translators: %s: error message. */
										printf( esc_html__( 'The server could not be reached (%s). Nothing changes on this site in the meantime.', 'jezpress-licensing' ), esc_html( $stored['transport_error'] ) );
										?>
									</p>
								<?php endif; ?>
							</td>
						</tr>
					<?php endif; ?>
				</table>

				<?php if ( $can_edit ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px;">
						<?php self::fields( 'set', $client ); ?>
						<label for="jezpress-licence-key" class="screen-reader-text"><?php esc_html_e( 'Licence key', 'jezpress-licensing' ); ?></label>
						<input type="text" id="jezpress-licence-key" name="jezpress_licence_key" class="regular-text" placeholder="XXXX-XXXX-XXXX-XXXX" autocomplete="off" value="">
						<button type="submit" class="button button-primary">
							<?php '' === Library::site_key() ? esc_html_e( 'Save key', 'jezpress-licensing' ) : esc_html_e( 'Replace key', 'jezpress-licensing' ); ?>
						</button>
						<p class="description"><?php esc_html_e( 'One key per site: saving it here applies it to every JezPress plugin on this site.', 'jezpress-licensing' ); ?></p>
					</form>

					<p style="margin-top:16px;">
						<?php if ( '' !== $key ) : ?>
							<?php self::button( 'mismatch' === $status && 'site' === $source ? 'activate' : 'check', $client ); ?>
						<?php endif; ?>
						<?php if ( '' !== Library::site_key() ) : ?>
							<?php self::button( 'remove', $client ); ?>
						<?php endif; ?>
					</p>
				<?php endif; ?>

				<p class="description">
					<?php esc_html_e( 'Questions about your licence:', 'jezpress-licensing' ); ?>
					<a href="mailto:jez@jezweb.net">jez@jezweb.net</a>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Handle a panel form post.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified below, keyed on the operation.
		$op = isset( $_POST['jezpress_op'] ) && is_string( $_POST['jezpress_op'] ) ? sanitize_key( wp_unslash( $_POST['jezpress_op'] ) ) : '';

		if ( ! in_array( $op, self::OPERATIONS, true ) ) {
			wp_die( esc_html__( 'Unknown request.', 'jezpress-licensing' ), 400 );
		}

		check_admin_referer( self::ACTION . '_' . $op, 'jezpress_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'jezpress-licensing' ), 403 );
		}

		$slug   = isset( $_POST['jezpress_slug'] ) && is_string( $_POST['jezpress_slug'] ) ? sanitize_title( wp_unslash( $_POST['jezpress_slug'] ) ) : '';
		$client = Library::client( $slug );

		if ( null === $client ) {
			wp_die( esc_html__( 'Unknown plugin.', 'jezpress-licensing' ), 400 );
		}

		switch ( $op ) {
			case 'set':
				$raw    = isset( $_POST['jezpress_licence_key'] ) && is_string( $_POST['jezpress_licence_key'] ) ? sanitize_text_field( wp_unslash( $_POST['jezpress_licence_key'] ) ) : '';
				$result = Library::set_site_key( $raw );
				self::remember( $result['ok'] ? 'success' : 'error', $result['message'] );
				break;

			case 'activate':
				$result = $client->activate_site_key();
				self::remember(
					'active' === $result['state'] ? 'success' : 'error',
					'active' === $result['state']
						? __( 'Licence activated for this site.', 'jezpress-licensing' )
						: ( $result['transport'] ? __( 'The licence server could not be reached. Nothing was changed; try again later.', 'jezpress-licensing' ) : self::explain( $client, $result['state'] ) )
				);
				break;

			case 'check':
				$status = $client->check();
				$client->clear_update_cache();
				delete_site_transient( 'update_plugins' );
				self::remember( 'active' === $status ? 'success' : 'warning', self::explain( $client, $status ) );
				break;

			case 'remove':
				$result = Library::clear_site_key();
				self::remember( $result['ok'] ? 'success' : 'error', $result['message'] );
				break;
		}

		$back = wp_get_referer();
		wp_safe_redirect( false !== $back ? $back : admin_url() );
		exit;
	}

	/**
	 * Explain a status in a sentence.
	 *
	 * @since 1.0.0
	 *
	 * @param Client $client Plugin.
	 * @param string $status Status.
	 * @return string
	 */
	private static function explain( Client $client, string $status ): string {
		$stored = $client->stored();

		return match ( $status ) {
			'active'    => __( 'Updates and support are active.', 'jezpress-licensing' ),
			/* translators: %s: expiry date. */
			'expired'   => sprintf( __( 'The licence expired on %s. The plugin keeps working; new versions are paused until it is renewed.', 'jezpress-licensing' ), '' !== $stored['expires_at'] ? self::date( $stored['expires_at'] ) : __( 'an earlier date', 'jezpress-licensing' ) ),
			'invalid'   => __( 'The licence server did not accept this key. The plugin keeps working; new versions are paused.', 'jezpress-licensing' ),
			/* translators: %s: site address. */
			'mismatch'  => sprintf( __( 'The key is fine, but it is not activated for %s. Activating registers this address.', 'jezpress-licensing' ), Library::site_url() ),
			/* translators: %s: date. */
			'unknown'   => sprintf( __( 'The licence server has not answered since %s. Nothing changes on this site; the check resumes when it answers.', 'jezpress-licensing' ), wp_date( get_option( 'date_format' ), $stored['last_ok'] ) ),
			'unchecked' => __( 'The key has not been checked yet.', 'jezpress-licensing' ),
			default     => $client->requires_license()
				? __( 'No licence key on this site. The plugin works fully; a key adds updates and support.', 'jezpress-licensing' )
				: __( 'This plugin receives updates without a licence key.', 'jezpress-licensing' ),
		};
	}

	/**
	 * Badge label and colour.
	 *
	 * @since 1.0.0
	 *
	 * @param string $status Status.
	 * @return array{0: string, 1: string}
	 */
	private static function badge( string $status ): array {
		return match ( $status ) {
			'active'   => array( __( 'Active', 'jezpress-licensing' ), '#00a32a' ),
			'expired'  => array( __( 'Expired', 'jezpress-licensing' ), '#996800' ),
			'invalid'  => array( __( 'Not recognised', 'jezpress-licensing' ), '#d63638' ),
			'mismatch' => array( __( 'Not activated here', 'jezpress-licensing' ), '#996800' ),
			'unknown'  => array( __( 'Unknown', 'jezpress-licensing' ), '#646970' ),
			'none'     => array( __( 'No key', 'jezpress-licensing' ), '#646970' ),
			default    => array( __( 'Not checked', 'jezpress-licensing' ), '#646970' ),
		};
	}

	/**
	 * A one-button form.
	 *
	 * @since 1.0.0
	 *
	 * @param string $op     Operation.
	 * @param Client $client Plugin.
	 * @return void
	 */
	private static function button( string $op, Client $client ): void {
		$labels = array(
			'check'    => __( 'Check now', 'jezpress-licensing' ),
			'activate' => __( 'Activate for this site', 'jezpress-licensing' ),
			'remove'   => __( 'Remove key from this site', 'jezpress-licensing' ),
		);
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px;">
			<?php self::fields( $op, $client ); ?>
			<button type="submit" class="button button-secondary"><?php echo esc_html( $labels[ $op ] ); ?></button>
		</form>
		<?php
	}

	/**
	 * Hidden fields every panel form carries.
	 *
	 * @since 1.0.0
	 *
	 * @param string $op     Operation.
	 * @param Client $client Plugin.
	 * @return void
	 */
	private static function fields( string $op, Client $client ): void {
		?>
		<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
		<input type="hidden" name="jezpress_op" value="<?php echo esc_attr( $op ); ?>">
		<input type="hidden" name="jezpress_slug" value="<?php echo esc_attr( $client->slug() ); ?>">
		<?php
		wp_nonce_field( self::ACTION . '_' . $op, 'jezpress_nonce' );
	}

	/**
	 * Keep a message for the next page load.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type    success|warning|error.
	 * @param string $message Message.
	 * @return void
	 */
	private static function remember( string $type, string $message ): void {
		set_transient(
			'jezpress_lic_msg_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);
	}

	/**
	 * Print and forget the remembered message.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private static function flash(): void {
		$name    = 'jezpress_lic_msg_' . get_current_user_id();
		$message = get_transient( $name );

		if ( ! is_array( $message ) || ! isset( $message['type'], $message['message'] ) ) {
			return;
		}

		delete_transient( $name );

		$type = in_array( $message['type'], array( 'success', 'warning', 'error' ), true ) ? $message['type'] : 'info';

		printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $type ), esc_html( (string) $message['message'] ) );
	}

	/**
	 * Format a server date for display.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value Date as the server sent it.
	 * @return string
	 */
	private static function date( string $value ): string {
		$time = strtotime( $value );

		return false === $time ? $value : (string) wp_date( (string) get_option( 'date_format' ), $time );
	}
}
