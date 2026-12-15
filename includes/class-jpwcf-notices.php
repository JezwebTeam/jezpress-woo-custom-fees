<?php
/**
 * Admin notices: setup, rule-dependency warnings, dismissals.
 *
 * Ports the notices of Customs Fees for WooCommerce (setup reminder, dependency
 * cycle, broken dependency) with one dismissal store and one AJAX endpoint.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notices.
 *
 * @since 1.0.0
 */
final class JPWCF_Notices {

	/**
	 * Dismissal store: key => true, or the dismissed signature for
	 * `broken_dependency`.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const OPTION = 'jpwcf_dismissed_notices';

	/**
	 * Product-origin statistics cache.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const STATS_TRANSIENT = 'jpwcf_products_with_origin';

	/**
	 * Fresh-install activation timestamp (shows the setup notice everywhere for
	 * ten minutes).
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const ACTIVATED_OPTION = 'jpwcf_activated_at';

	/**
	 * Keys the merchant may dismiss.
	 *
	 * @since 1.0.0
	 * @var array<int, string>
	 */
	public const KEYS = array( 'setup', 'setup_status', 'broken_dependency' );

	/**
	 * AJAX action and nonce action.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const AJAX_ACTION = 'jpwcf_dismiss_notice';

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'ajax_dismiss' ) );
	}

	/**
	 * The dismissal store.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public static function dismissed(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$clean = array();
		foreach ( self::KEYS as $key ) {
			if ( ! isset( $stored[ $key ] ) ) {
				continue;
			}
			if ( 'broken_dependency' === $key ) {
				$clean[ $key ] = is_string( $stored[ $key ] ) ? sanitize_key( $stored[ $key ] ) : '';
			} else {
				$clean[ $key ] = (bool) $stored[ $key ];
			}
		}
		return $clean;
	}

	/**
	 * Is a notice dismissed?
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Notice key.
	 * @return bool
	 */
	public static function is_dismissed( string $key ): bool {
		$dismissed = self::dismissed();
		return ! empty( $dismissed[ $key ] );
	}

	/**
	 * Published products, and how many have a Country of Origin.
	 *
	 * A product counts when its own value is non-empty, or when it has no value
	 * of its own and a non-empty value from Customs Fees for WooCommerce - the
	 * same rule the calculator reads by.
	 *
	 * @since 1.0.0
	 *
	 * @return array{total: int, with_origin: int, missing: int}
	 */
	public static function product_stats(): array {
		$counts = wp_count_posts( 'product' );
		$total  = isset( $counts->publish ) ? (int) $counts->publish : 0;

		$with_origin = get_transient( self::STATS_TRANSIENT );
		if ( false === $with_origin ) {
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate count, cached in a transient.
			$with_origin = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT p.ID)
					FROM {$wpdb->posts} p
					LEFT JOIN {$wpdb->postmeta} o ON o.post_id = p.ID AND o.meta_key = %s
					LEFT JOIN {$wpdb->postmeta} l ON l.post_id = p.ID AND l.meta_key = %s
					WHERE p.post_type = 'product'
					AND p.post_status = 'publish'
					AND ( ( o.meta_id IS NOT NULL AND o.meta_value <> '' ) OR ( o.meta_id IS NULL AND l.meta_value <> '' ) )",
					JPWCF_Product_Data::META_ORIGIN,
					JPWCF_Product_Data::LEGACY_META_ORIGIN
				)
			);
			set_transient( self::STATS_TRANSIENT, $with_origin, 5 * MINUTE_IN_SECONDS );
		}

		$with_origin = min( (int) $with_origin, $total );

		return array(
			'total'       => $total,
			'with_origin' => $with_origin,
			'missing'     => max( 0, $total - $with_origin ),
		);
	}

	/**
	 * Is the current screen the Customs & Import Fees settings section?
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function on_settings_section(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
		$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return 'wc-settings' === $page && 'tax' === $tab && JPWCF_WC_Settings::SECTION === $section;
	}

	/**
	 * Render the global notices.
	 *
	 * @since 1.0.0
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$this->cycle_notice();

		if ( self::on_settings_section() ) {
			$this->broken_dependency_notice();
			return;
		}

		$this->setup_notice();
	}

	/**
	 * Dependency-cycle warning (kept in step with the saved rules).
	 */
	private function cycle_notice(): void {
		$labels = get_transient( JPWCF_Calculator::CYCLE_TRANSIENT );
		if ( empty( $labels ) || ! is_array( $labels ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning is-dismissible"><p><strong>%1$s:</strong> %2$s %3$s</p></div>',
			esc_html__( 'Customs Fees Warning', 'jezpress-woo-custom-fees' ),
			esc_html__( 'These rules depend on each other in a loop, so each is calculated on its own base instead:', 'jezpress-woo-custom-fees' ),
			esc_html( implode( ', ', array_map( 'strval', $labels ) ) )
		);
	}

	/**
	 * Broken-dependency warning, on the settings section only. Dismissal is tied
	 * to the exact set of affected rules.
	 */
	private function broken_dependency_notice(): void {
		$broken = JPWCF_Rule_Matcher::detect_broken_dependencies( JPWCF_Settings::get_rules() );
		$stored = self::dismissed();

		if ( empty( $broken ) ) {
			// Resolved: forget the dismissal so a future conflict is shown again.
			if ( isset( $stored['broken_dependency'] ) ) {
				unset( $stored['broken_dependency'] );
				update_option( self::OPTION, $stored, false );
			}
			return;
		}

		$signature = JPWCF_Rule_Matcher::signature( $broken );
		if ( isset( $stored['broken_dependency'] ) && $stored['broken_dependency'] === $signature ) {
			return;
		}

		printf(
			'<div class="notice notice-warning is-dismissible jpwcf-dismissible" data-jpwcf-dismiss="broken_dependency" data-nonce="%1$s"><p><strong>%2$s:</strong> %3$s</p></div>',
			esc_attr( wp_create_nonce( self::AJAX_ACTION ) ),
			esc_html__( 'Customs Fees Warning', 'jezpress-woo-custom-fees' ),
			esc_html(
				sprintf(
					/* translators: %s: comma-separated list of rule names. */
					__( 'These rules depend on another rule that your stacking settings remove, so their fee is calculated on an incomplete base: %s. Review the priority and stacking mode of any override or exclusive rules for the same destination.', 'jezpress-woo-custom-fees' ),
					implode( ', ', array_map( 'strval', $broken ) )
				)
			)
		);
		$this->print_dismiss_script();
	}

	/**
	 * Setup reminder: everywhere for ten minutes after a fresh install, then on
	 * WooCommerce screens while products are missing an origin.
	 */
	private function setup_notice(): void {
		if ( self::is_dismissed( 'setup' ) ) {
			return;
		}

		$activated       = (int) get_option( self::ACTIVATED_OPTION, 0 );
		$show_everywhere = $activated > 0 && ( time() - $activated ) < 10 * MINUTE_IN_SECONDS;
		$screen          = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $show_everywhere ) {
			if ( ! $screen || ( false === strpos( (string) $screen->id, 'woocommerce' ) && 'product' !== $screen->post_type && 'shop_order' !== $screen->post_type ) ) {
				return;
			}
		}

		$stats = self::product_stats();
		if ( ! $show_everywhere && 0 === $stats['missing'] ) {
			return;
		}

		$on_products = $screen && 'product' === $screen->post_type && 'edit' === $screen->base;
		$primary     = $on_products || 0 === $stats['missing'];
		?>
		<div class="notice notice-warning is-dismissible jpwcf-dismissible jpwcf-setup-notice" data-jpwcf-dismiss="setup" data-nonce="<?php echo esc_attr( wp_create_nonce( self::AJAX_ACTION ) ); ?>">
			<p>
				<strong><?php esc_html_e( 'Customs & Import Fees:', 'jezpress-woo-custom-fees' ); ?></strong>
				<?php
				if ( $stats['missing'] > 0 ) {
					echo esc_html(
						sprintf(
							/* translators: %d: number of products. */
							_n(
								'%d product needs Country of Origin data to calculate customs fees correctly.',
								'%d products need Country of Origin data to calculate customs fees correctly.',
								$stats['missing'],
								'jezpress-woo-custom-fees'
							),
							$stats['missing']
						)
					);
				} else {
					esc_html_e( 'All products have Country of Origin data. Configure your customs rules to start calculating fees.', 'jezpress-woo-custom-fees' );
				}
				?>
			</p>
			<p>
				<?php if ( ! $on_products && $stats['missing'] > 0 ) : ?>
					<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=product' ) ); ?>" class="button button-primary"><?php esc_html_e( 'Go to Products', 'jezpress-woo-custom-fees' ); ?></a>
				<?php endif; ?>
				<a href="<?php echo esc_url( JPWCF_WC_Settings::url() ); ?>" class="button<?php echo $primary ? ' button-primary' : ''; ?>"><?php esc_html_e( 'Configure Rules', 'jezpress-woo-custom-fees' ); ?></a>
				<a href="#" class="jpwcf-dismiss-link"><?php esc_html_e( 'Close and don\'t show', 'jezpress-woo-custom-fees' ); ?></a>
			</p>
		</div>
		<?php
		$this->print_dismiss_script();
	}

	/**
	 * Inline dismissal script (printed once per request).
	 */
	public function print_dismiss_script(): void {
		static $printed = false;
		if ( $printed ) {
			return;
		}
		$printed = true;
		?>
		<script>
		( function () {
			function send( el ) {
				var key = el.getAttribute( 'data-jpwcf-dismiss' );
				var nonce = el.getAttribute( 'data-nonce' );
				if ( ! key || ! nonce || ! window.ajaxurl ) {
					return;
				}
				var body = new window.FormData();
				body.append( 'action', <?php echo wp_json_encode( self::AJAX_ACTION ); ?> );
				body.append( 'key', key );
				body.append( 'nonce', nonce );
				window.fetch( window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } );
			}
			document.addEventListener( 'click', function ( event ) {
				var target = event.target;
				if ( ! target || ! target.closest ) {
					return;
				}
				var box = target.closest( '.jpwcf-dismissible' );
				if ( ! box ) {
					return;
				}
				if ( target.closest( '.notice-dismiss' ) ) {
					send( box );
				} else if ( target.closest( '.jpwcf-dismiss-link' ) ) {
					event.preventDefault();
					send( box );
					box.parentNode.removeChild( box );
				}
			} );
		}() );
		</script>
		<?php
	}

	/**
	 * AJAX: persist a dismissal.
	 *
	 * @since 1.0.0
	 */
	public function ajax_dismiss(): void {
		check_ajax_referer( self::AJAX_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( null, 403 );
		}

		$key = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		if ( ! in_array( $key, self::KEYS, true ) ) {
			wp_send_json_error( null, 400 );
		}

		$stored = self::dismissed();

		if ( 'broken_dependency' === $key ) {
			// Recomputed here, so a dismissal only covers what the merchant saw.
			$broken = JPWCF_Rule_Matcher::detect_broken_dependencies( JPWCF_Settings::get_rules() );
			if ( empty( $broken ) ) {
				wp_send_json_success();
			}
			$stored[ $key ] = JPWCF_Rule_Matcher::signature( $broken );
		} else {
			$stored[ $key ] = true;
		}

		update_option( self::OPTION, $stored, false );
		wp_send_json_success();
	}
}
