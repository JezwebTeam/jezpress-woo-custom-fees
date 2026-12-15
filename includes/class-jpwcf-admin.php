<?php
/**
 * The plugin's own admin page: Overview, Documentation, License.
 *
 * The fee settings themselves live where they always did, under WooCommerce >
 * Settings > Tax > Customs & Import Fees (JPWCF_WC_Settings). This page shows
 * the switch-over status, documents the plugin and holds the licence panel.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin page.
 *
 * @since 1.0.0
 */
class JPWCF_Admin {

	/**
	 * Page slug. Also the JezPress Manager slug, so the URL is the same with or
	 * without the Manager.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const PAGE = 'jezpress-woo-custom-fees';

	/**
	 * Capability for the page (the licence panel must work for an administrator
	 * whatever WooCommerce's state).
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Tabs.
	 *
	 * @since 1.0.0
	 * @var array<int, string>
	 */
	public const TABS = array( 'overview', 'docs', 'license' );

	/**
	 * URL of a tab.
	 *
	 * @since 1.0.0
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	public static function page_url( string $tab = 'overview' ): string {
		$tab = in_array( $tab, self::TABS, true ) ? $tab : 'overview';
		return admin_url( 'admin.php?page=' . self::PAGE . '&tab=' . $tab );
	}

	/**
	 * Register the menu when the JezPress Manager is not there to do it.
	 *
	 * @since 1.0.0
	 */
	public function register_menu(): void {
		if ( self::manager_active() ) {
			return;
		}

		add_submenu_page(
			'woocommerce',
			__( 'JezPress Woo Custom Fees', 'jezpress-woo-custom-fees' ),
			__( 'Custom Fees', 'jezpress-woo-custom-fees' ),
			self::CAPABILITY,
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Is the JezPress Manager handling the menu?
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function manager_active(): bool {
		return class_exists( 'JezPress_Manager' ) && method_exists( 'JezPress_Manager', 'register' );
	}

	/**
	 * Enqueue the page's stylesheet.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $hook_suffix Hook suffix.
	 */
	public function enqueue_admin_assets( $hook_suffix ): void {
		if ( ! is_string( $hook_suffix ) || false === strpos( $hook_suffix, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style( 'jpwcf-admin', JPWCF_PLUGIN_URL . 'assets/css/jpwcf-admin.css', array(), JPWCF_VERSION );
	}

	/**
	 * Render the page.
	 *
	 * @since 1.0.0
	 */
	public function render_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab switch.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		$tab = in_array( $tab, self::TABS, true ) ? $tab : 'overview';

		$labels = array(
			'overview' => __( 'Overview', 'jezpress-woo-custom-fees' ),
			'docs'     => __( 'Documentation', 'jezpress-woo-custom-fees' ),
			'license'  => __( 'License', 'jezpress-woo-custom-fees' ),
		);
		?>
		<div class="wrap jpwcf-admin-wrap">
			<h1><?php esc_html_e( 'JezPress Woo Custom Fees', 'jezpress-woo-custom-fees' ); ?></h1>

			<?php $this->import_result_notice(); ?>

			<nav class="nav-tab-wrapper">
				<?php foreach ( $labels as $slug => $label ) : ?>
					<a href="<?php echo esc_url( self::page_url( $slug ) ); ?>" class="nav-tab<?php echo $tab === $slug ? ' nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<div class="jpwcf-tab-content">
				<?php
				if ( 'license' === $tab ) {
					$license = JPWCF_License::get_instance();
					if ( $license ) {
						$license->render_tab_content();
					}
				} elseif ( 'docs' === $tab ) {
					$this->render_docs();
				} else {
					$this->render_overview();
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Result of a "Switch now" / "Re-import" request.
	 */
	private function import_result_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only; the action itself was nonce-checked.
		$status = isset( $_GET['jpwcf_import'] ) ? sanitize_key( wp_unslash( $_GET['jpwcf_import'] ) ) : '';

		$messages = array(
			'switched' => array( 'success', __( 'Switched over: the settings, rules and product data of Customs Fees for WooCommerce were imported, and that plugin was deactivated.', 'jezpress-woo-custom-fees' ) ),
			'imported' => array( 'success', __( 'The settings, rules and product data of Customs Fees for WooCommerce were imported again.', 'jezpress-woo-custom-fees' ) ),
			'nothing'  => array( 'info', __( 'No Customs Fees for WooCommerce data was found, so nothing was imported.', 'jezpress-woo-custom-fees' ) ),
			'network'  => array( 'warning', __( 'The data of Customs Fees for WooCommerce was imported, but that plugin is network-activated, so it keeps calculating the fees on this site. A network administrator has to deactivate it in Network Admin > Plugins.', 'jezpress-woo-custom-fees' ) ),
			'busy'     => array( 'warning', __( 'An import from Customs Fees for WooCommerce is already running. Try again in a few minutes.', 'jezpress-woo-custom-fees' ) ),
			'failed'   => array( 'error', __( 'The import could not be saved, so nothing was switched over. Try again; if it keeps failing, see WooCommerce > Status > Logs (source jezpress-woo-custom-fees).', 'jezpress-woo-custom-fees' ) ),
		);

		if ( ! isset( $messages[ $status ] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $messages[ $status ][0] ),
			esc_html( $messages[ $status ][1] )
		);
	}

	/**
	 * Overview tab.
	 */
	private function render_overview(): void {
		$receipt       = JPWCF_Migration::receipt();
		$legacy_active = '' !== JPWCF_Migration::legacy_basename();
		$has_legacy    = JPWCF_Migration::has_legacy_data();
		$rules         = JPWCF_Settings::get_rules();
		$stats         = JPWCF_Notices::product_stats();
		$can_import    = current_user_can( 'manage_woocommerce' ) && current_user_can( 'activate_plugins' );
		?>
		<div class="jpwcf-card">
			<h2><?php esc_html_e( 'Status', 'jezpress-woo-custom-fees' ); ?></h2>
			<table class="widefat striped jpwcf-status-table">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Fee calculation', 'jezpress-woo-custom-fees' ); ?></th>
						<td>
							<?php if ( $legacy_active ) : ?>
								<span class="jpwcf-badge jpwcf-badge-expired"><?php esc_html_e( 'Paused', 'jezpress-woo-custom-fees' ); ?></span>
								<?php esc_html_e( 'Customs Fees for WooCommerce is active and still calculates the fees.', 'jezpress-woo-custom-fees' ); ?>
							<?php else : ?>
								<span class="jpwcf-badge jpwcf-badge-active"><?php esc_html_e( 'Active', 'jezpress-woo-custom-fees' ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Rules', 'jezpress-woo-custom-fees' ); ?></th>
						<td>
							<?php echo esc_html( number_format_i18n( count( $rules ) ) ); ?>
							&middot; <a href="<?php echo esc_url( JPWCF_WC_Settings::url() ); ?>"><?php esc_html_e( 'Manage rules and settings', 'jezpress-woo-custom-fees' ); ?></a>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Products with a Country of Origin', 'jezpress-woo-custom-fees' ); ?></th>
						<td>
							<?php
							/* translators: 1: products with an origin, 2: published products. */
							echo esc_html( sprintf( __( '%1$s of %2$s', 'jezpress-woo-custom-fees' ), number_format_i18n( $stats['with_origin'] ), number_format_i18n( $stats['total'] ) ) );
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Imported from Customs Fees for WooCommerce', 'jezpress-woo-custom-fees' ); ?></th>
						<td>
							<?php if ( empty( $receipt ) ) : ?>
								<?php $has_legacy ? esc_html_e( 'Not yet.', 'jezpress-woo-custom-fees' ) : esc_html_e( 'Nothing to import: that plugin was never used on this site.', 'jezpress-woo-custom-fees' ); ?>
							<?php else : ?>
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: date and time, 2: version, 3: rules, 4: HS codes, 5: origins. */
										__( '%1$s from version %2$s: %3$d rules, %4$d HS codes, %5$d countries of origin.', 'jezpress-woo-custom-fees' ),
										wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( $receipt['imported_at'] ?? 0 ) ),
										'' !== (string) ( $receipt['source_version'] ?? '' ) ? (string) $receipt['source_version'] : '?',
										(int) ( $receipt['rules'] ?? 0 ),
										(int) ( $receipt['hs_codes'] ?? 0 ),
										(int) ( $receipt['origins'] ?? 0 )
									)
								);
								?>
							<?php endif; ?>
						</td>
					</tr>
				</tbody>
			</table>

			<?php if ( $can_import && $legacy_active ) : ?>
				<p><?php esc_html_e( 'Switching imports the latest rules, settings and product data from Customs Fees for WooCommerce and deactivates it, in one step. Nothing is deleted: its data stays in place, so you can switch back.', 'jezpress-woo-custom-fees' ); ?></p>
				<?php $this->import_form( __( 'Switch now', 'jezpress-woo-custom-fees' ), true, '' ); ?>
			<?php elseif ( $can_import && $has_legacy ) : ?>
				<p><?php esc_html_e( 'Import again only if you changed something in Customs Fees for WooCommerce after switching. It replaces the rules and settings here with that plugin\'s (unless it has no rules: an empty rule list never replaces the rules here), and every product HS code and origin that plugin has a value for. Products it has no value for keep theirs; a value removed there since the last import is removed here.', 'jezpress-woo-custom-fees' ); ?></p>
				<?php $this->import_form( __( 'Import again from Customs Fees for WooCommerce', 'jezpress-woo-custom-fees' ), false, __( 'This replaces the current rules, settings and product customs data with those of Customs Fees for WooCommerce. Continue?', 'jezpress-woo-custom-fees' ) ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The import / switch form.
	 *
	 * @param string $label   Button label.
	 * @param bool   $primary Primary button.
	 * @param string $confirm Confirmation question, or '' for none.
	 */
	private function import_form( string $label, bool $primary, string $confirm ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"<?php echo '' !== $confirm ? ' onsubmit="return window.confirm(' . esc_attr( (string) wp_json_encode( $confirm ) ) . ');"' : ''; ?>>
			<input type="hidden" name="action" value="<?php echo esc_attr( JPWCF_Migration::ACTION ); ?>" />
			<?php wp_nonce_field( JPWCF_Migration::ACTION ); ?>
			<p><button type="submit" class="button<?php echo $primary ? ' button-primary' : ''; ?>"><?php echo esc_html( $label ); ?></button></p>
		</form>
		<?php
	}

	/**
	 * Documentation tab.
	 */
	private function render_docs(): void {
		?>
		<div class="jpwcf-card jpwcf-docs">
			<h2><?php esc_html_e( 'How it works', 'jezpress-woo-custom-fees' ); ?></h2>
			<ol>
				<li><?php esc_html_e( 'Give each product a Country of Origin, and an HS code if your rules use them (Products > Edit > Inventory tab, Quick Edit, Bulk Edit or CSV import).', 'jezpress-woo-custom-fees' ); ?></li>
				<li>
					<?php
					printf(
						/* translators: %s: link to the settings section. */
						esc_html__( 'Add rules under %s, or start from a preset.', 'jezpress-woo-custom-fees' ),
						'<a href="' . esc_url( JPWCF_WC_Settings::url() ) . '">' . esc_html__( 'WooCommerce > Settings > Tax > Customs & Import Fees', 'jezpress-woo-custom-fees' ) . '</a>'
					);
					?>
				</li>
				<li><?php esc_html_e( 'At the cart and checkout, each shipped product is matched against the rules by its origin, the shipping destination, its category and its HS code. The matching fees are added as one "Customs & Import Fees" line with a per-rule breakdown.', 'jezpress-woo-custom-fees' ); ?></li>
				<li><?php esc_html_e( 'The breakdown is saved with the order and shown on the order screen, the thank-you page, the customer\'s account and in emails.', 'jezpress-woo-custom-fees' ); ?></li>
			</ol>

			<h2><?php esc_html_e( 'Rules', 'jezpress-woo-custom-fees' ); ?></h2>
			<ul>
				<li><strong><?php esc_html_e( 'Countries:', 'jezpress-woo-custom-fees' ); ?></strong> <?php esc_html_e( 'origin and destination; either may be "Any", and "EU Countries" matches every EU member state.', 'jezpress-woo-custom-fees' ); ?></li>
				<li><strong><?php esc_html_e( 'Products:', 'jezpress-woo-custom-fees' ); ?></strong> <?php esc_html_e( 'all products, a set of categories, an HS code pattern (6109* for a prefix, 61,62 for a list), or category and HS code together.', 'jezpress-woo-custom-fees' ); ?></li>
				<li><strong><?php esc_html_e( 'Rate:', 'jezpress-woo-custom-fees' ); ?></strong> <?php esc_html_e( 'a percentage of the customs value, or a flat amount per matching cart line.', 'jezpress-woo-custom-fees' ); ?></li>
				<li><strong><?php esc_html_e( 'Valuation:', 'jezpress-woo-custom-fees' ); ?></strong> <?php esc_html_e( 'FOB uses the product value; CIF adds a proportional share of shipping; CIF + Insurance also adds the insurance percentage. A rule may override the global method.', 'jezpress-woo-custom-fees' ); ?></li>
				<li><strong><?php esc_html_e( 'Depends on:', 'jezpress-woo-custom-fees' ); ?></strong> <?php esc_html_e( 'adds other rules\' fees to this rule\'s base, for taxes charged on duty (for example GST on duty).', 'jezpress-woo-custom-fees' ); ?></li>
				<li><strong><?php esc_html_e( 'Stacking:', 'jezpress-woo-custom-fees' ); ?></strong> <?php esc_html_e( 'Stack adds to other matching rules; Override replaces lower-priority rules; Exclusive applies this rule alone. Higher priority is checked first.', 'jezpress-woo-custom-fees' ); ?></li>
			</ul>

			<h2><?php esc_html_e( 'Switching from Customs Fees for WooCommerce', 'jezpress-woo-custom-fees' ); ?></h2>
			<ul>
				<li><?php esc_html_e( 'On activation this plugin copies that plugin\'s settings, rules, notice dismissals and product HS codes and countries of origin, then deactivates it. Its data is left in place.', 'jezpress-woo-custom-fees' ); ?></li>
				<li><?php esc_html_e( 'The fee line keeps the same name, "Customs & Import Fees", so accounting and shipping integrations that read it are unaffected.', 'jezpress-woo-custom-fees' ); ?></li>
				<li><?php esc_html_e( 'Orders placed before the switch keep showing their customs breakdown.', 'jezpress-woo-custom-fees' ); ?></li>
				<li><?php esc_html_e( 'While both plugins are active, this one stays paused so the fee is never charged twice.', 'jezpress-woo-custom-fees' ); ?></li>
			</ul>

			<h2><?php esc_html_e( 'For developers', 'jezpress-woo-custom-fees' ); ?></h2>
			<p><?php esc_html_e( 'Filters:', 'jezpress-woo-custom-fees' ); ?></p>
			<ul class="jpwcf-code-list">
				<li><code>jpwcf_calculated_fees</code>, <code>jpwcf_calculated_single_fee</code></li>
				<li><code>jpwcf_product_origin</code>, <code>jpwcf_customs_value</code>, <code>jpwcf_insurance_value</code></li>
				<li><code>jpwcf_fee_label</code>, <code>jpwcf_fee_taxable_default</code>, <code>jpwcf_fee_tax_class_default</code></li>
				<li><code>jpwcf_show_hs_code_in_email</code>, <code>jpwcf_show_origin_in_email</code></li>
				<li><code>jpwcf_presets</code>, <code>jpwcf_template_path</code>, <code>jpwcf_auto_deactivate_legacy</code></li>
			</ul>
			<p>
				<?php
				printf(
					/* translators: %s: theme folder path. */
					esc_html__( 'Templates can be overridden by copying them from the plugin\'s templates folder to %s in your theme.', 'jezpress-woo-custom-fees' ),
					'<code>jezpress-woo-custom-fees/</code>'
				);
				?>
			</p>
		</div>
		<?php
	}
}
