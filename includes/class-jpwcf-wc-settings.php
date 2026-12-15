<?php
/**
 * WooCommerce > Settings > Tax > Customs & Import Fees.
 *
 * Same location, section id and layout as Customs Fees for WooCommerce, so
 * bookmarks and muscle memory keep working: global settings, preset loader,
 * rule notices and the inline rule editor, saved with WooCommerce's own
 * "Save changes" button.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings section.
 *
 * @since 1.0.0
 */
final class JPWCF_WC_Settings {

	/**
	 * Section id under the Tax tab (unchanged from the original plugin).
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const SECTION = 'customs';

	/**
	 * Admin nonce action for the rule editor's AJAX.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const NONCE = 'jpwcf_admin';

	/**
	 * Preset AJAX action.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const PRESET_ACTION = 'jpwcf_apply_preset';

	/**
	 * Largest rules payload accepted from the browser (bytes).
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private const MAX_PAYLOAD = 2097152;

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_filter( 'woocommerce_get_sections_tax', array( $this, 'add_section' ) );
		add_action( 'woocommerce_settings_tax', array( $this, 'output' ) );
		add_action( 'woocommerce_settings_save_tax', array( $this, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		add_action( 'wp_ajax_' . self::PRESET_ACTION, array( $this, 'ajax_apply_preset' ) );
	}

	/**
	 * The section's URL.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=tax&section=' . self::SECTION );
	}

	/**
	 * Add the section to the Tax tab.
	 *
	 * Untyped: filter callback under strict_types.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $sections Sections.
	 * @return mixed
	 */
	public function add_section( $sections ) {
		if ( ! is_array( $sections ) ) {
			return $sections;
		}
		$sections[ self::SECTION ] = __( 'Customs & Import Fees', 'jezpress-woo-custom-fees' );
		return $sections;
	}

	/**
	 * Is this request our section?
	 *
	 * @return bool
	 */
	private function is_section(): bool {
		global $current_section;
		return self::SECTION === $current_section;
	}

	/**
	 * Body class used to scope the select2 overrides to our screens.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $classes Space-separated classes.
	 * @return mixed
	 */
	public function body_class( $classes ) {
		if ( ! is_string( $classes ) ) {
			return $classes;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$ours   = JPWCF_Notices::on_settings_section() || ( $screen && 'product' === $screen->post_type );

		return $ours ? $classes . ' jpwcf-admin-page' : $classes;
	}

	/**
	 * Render the section.
	 *
	 * @since 1.0.0
	 */
	public function output(): void {
		if ( ! $this->is_section() ) {
			return;
		}

		$settings       = JPWCF_Settings::get();
		$rules          = JPWCF_Settings::get_rules();
		$countries      = JPWCF_Settings::country_names();
		$store_country  = JPWCF_Settings::store_country();
		$store_name     = $countries[ $store_country ] ?? $store_country;
		$default_origin = (string) $settings['default_origin'];
		$selected       = 'custom' === $default_origin ? (string) $settings['custom_default_origin'] : $default_origin;
		$valuation      = (string) $settings['valuation_method'];
		?>
		<div class="jpwcf-settings-wrapper">
			<h2><?php esc_html_e( 'Customs & Import Fees Settings', 'jezpress-woo-custom-fees' ); ?></h2>

			<div class="jpwcf-rules-section">
				<table class="form-table">
					<tbody>
						<tr valign="top">
							<th scope="row" class="titledesc">
								<label for="jpwcf_default_origin_select">
									<?php esc_html_e( 'Default Product Origin', 'jezpress-woo-custom-fees' ); ?>
									<?php echo wc_help_tip( __( 'Sets the default country of origin for new products. This determines which customs rules apply when products are shipped internationally. Existing products keep their saved origin.', 'jezpress-woo-custom-fees' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip() escapes. ?>
								</label>
							</th>
							<td class="forminp">
								<select id="jpwcf_default_origin_select" name="jpwcf_default_origin_select" class="wc-enhanced-select jpwcf-select2-field">
									<option value="store" <?php selected( $selected, 'store' ); ?>>
										<?php
										/* translators: %s: store country name. */
										echo esc_html( sprintf( __( 'Same as store location (%s)', 'jezpress-woo-custom-fees' ), $store_name ) );
										?>
									</option>
									<option value="none" <?php selected( $selected, 'none' ); ?>><?php esc_html_e( 'No default (set per product)', 'jezpress-woo-custom-fees' ); ?></option>
									<optgroup label="<?php esc_attr_e( 'Different Country', 'jezpress-woo-custom-fees' ); ?>">
										<?php foreach ( $countries as $code => $name ) : ?>
											<?php
											if ( (string) $code === $store_country ) {
												continue;
											}
											?>
											<option value="<?php echo esc_attr( (string) $code ); ?>" <?php selected( $selected, (string) $code ); ?>><?php echo esc_html( $name ); ?></option>
										<?php endforeach; ?>
									</optgroup>
								</select>
							</td>
						</tr>
						<tr valign="top">
							<th scope="row" class="titledesc">
								<label for="jpwcf_use_original_price">
									<?php esc_html_e( 'Calculate on Original Price', 'jezpress-woo-custom-fees' ); ?>
									<?php echo wc_help_tip( __( 'When enabled, customs fees will be calculated based on the product\'s regular price, ignoring any discounts or coupons applied. Useful for promotions where you want customers to still pay applicable tariffs based on product value.', 'jezpress-woo-custom-fees' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip() escapes. ?>
								</label>
							</th>
							<td class="forminp">
								<fieldset>
									<label for="jpwcf_use_original_price">
										<input type="checkbox" name="jpwcf_use_original_price" id="jpwcf_use_original_price" value="yes" <?php checked( $settings['use_original_price'], 'yes' ); ?> />
										<?php esc_html_e( 'Calculate customs fees on original price (before discounts)', 'jezpress-woo-custom-fees' ); ?>
									</label>
									<p class="description"><?php esc_html_e( 'Enable this if you run promotions with discounts but still want to charge customs fees based on the full product value.', 'jezpress-woo-custom-fees' ); ?></p>
								</fieldset>
							</td>
						</tr>
						<tr valign="top">
							<th scope="row" class="titledesc">
								<label>
									<?php esc_html_e( 'Customs Valuation Method', 'jezpress-woo-custom-fees' ); ?>
									<?php echo wc_help_tip( __( 'Choose how the customs value is calculated. FOB (Free On Board) uses product value only. CIF (Cost, Insurance, Freight) includes shipping costs in the customs value. Most countries outside the US use CIF-based valuation.', 'jezpress-woo-custom-fees' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip() escapes. ?>
								</label>
							</th>
							<td class="forminp">
								<fieldset>
									<label>
										<input type="radio" name="jpwcf_valuation_method" value="fob" <?php checked( $valuation, 'fob' ); ?> />
										<strong><?php esc_html_e( 'FOB - Product Value Only', 'jezpress-woo-custom-fees' ); ?></strong>
										<span class="description jpwcf-default-origin-help"><?php esc_html_e( 'Calculate customs fees based on product prices only. Used by USA, Canada.', 'jezpress-woo-custom-fees' ); ?></span>
									</label>
									<label>
										<input type="radio" name="jpwcf_valuation_method" value="cif" <?php checked( $valuation, 'cif' ); ?> />
										<strong><?php esc_html_e( 'CIF - Include Shipping in Customs Value', 'jezpress-woo-custom-fees' ); ?></strong>
										<span class="description jpwcf-default-origin-help"><?php esc_html_e( 'Include shipping costs in the customs value calculation. Used by EU, UK, Australia, Japan, and most other countries.', 'jezpress-woo-custom-fees' ); ?></span>
									</label>
									<label>
										<input type="radio" name="jpwcf_valuation_method" value="cif_insurance" <?php checked( $valuation, 'cif_insurance' ); ?> />
										<strong><?php esc_html_e( 'CIF + Insurance', 'jezpress-woo-custom-fees' ); ?></strong>
										<span class="description jpwcf-default-origin-help"><?php esc_html_e( 'As CIF, plus the insurance amount set below.', 'jezpress-woo-custom-fees' ); ?></span>
									</label>
									<p class="description jpwcf-help-link-under">
										<span class="dashicons dashicons-info"></span>
										<?php esc_html_e( 'When CIF is selected, shipping costs are distributed proportionally across products based on their value.', 'jezpress-woo-custom-fees' ); ?>
									</p>
								</fieldset>
							</td>
						</tr>
						<tr valign="top">
							<th scope="row" class="titledesc">
								<label for="jpwcf_insurance_percentage">
									<?php esc_html_e( 'Insurance (CIF + Insurance)', 'jezpress-woo-custom-fees' ); ?>
									<?php echo wc_help_tip( __( 'Used only by CIF + Insurance valuation, globally or on a rule. The insurance amount is this percentage of the product value and is added to the customs value.', 'jezpress-woo-custom-fees' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip() escapes. ?>
								</label>
							</th>
							<td class="forminp">
								<fieldset>
									<label for="jpwcf_insurance_enabled">
										<input type="checkbox" name="jpwcf_insurance_enabled" id="jpwcf_insurance_enabled" value="1" <?php checked( $settings['insurance_method'], 'percentage' ); ?> />
										<?php esc_html_e( 'Add insurance of', 'jezpress-woo-custom-fees' ); ?>
									</label>
									<input type="number" name="jpwcf_insurance_percentage" id="jpwcf_insurance_percentage" class="small-text" min="0" max="100" step="0.01" value="<?php echo esc_attr( (string) $settings['insurance_percentage'] ); ?>" /> %
									<p class="description"><?php esc_html_e( 'Off by default: CIF + Insurance then values goods the same as CIF.', 'jezpress-woo-custom-fees' ); ?></p>
								</fieldset>
							</td>
						</tr>
					</tbody>
				</table>

				<?php $this->render_help_modal(); ?>

				<div class="jpwcf-preset-loader">
					<h3><?php esc_html_e( 'Quick Start with Presets', 'jezpress-woo-custom-fees' ); ?></h3>
					<p><?php esc_html_e( 'Load presets to quickly configure common import scenarios:', 'jezpress-woo-custom-fees' ); ?></p>

					<select id="jpwcf-preset-select" class="wc-enhanced-select jpwcf-select2-field">
						<option value=""><?php esc_html_e( '-- Select a preset --', 'jezpress-woo-custom-fees' ); ?></option>
						<?php foreach ( JPWCF_Presets::choices() as $preset_id => $preset ) : ?>
							<option value="<?php echo esc_attr( $preset_id ); ?>"><?php echo esc_html( $preset['name'] ); ?></option>
						<?php endforeach; ?>
					</select>

					<button type="button" class="button button-primary jpwcf-add-preset">
						<?php empty( $rules ) ? esc_html_e( 'Import Preset Rules', 'jezpress-woo-custom-fees' ) : esc_html_e( 'Add to Existing Rules', 'jezpress-woo-custom-fees' ); ?>
					</button>
					<button type="button" class="button jpwcf-replace-preset"><?php esc_html_e( 'Replace All Rules', 'jezpress-woo-custom-fees' ); ?></button>

					<div id="jpwcf-preset-description" hidden><em></em></div>
				</div>

				<div class="jpwcf-rules-divider"></div>

				<?php $this->render_section_notices( $rules ); ?>

				<div class="jpwcf-inline-notice" role="status" aria-live="polite" hidden></div>

				<div class="jpwcf-rules-header">
					<div class="jpwcf-rules-header-info">
						<div class="jpwcf-rules-header-title">
							<h3><?php esc_html_e( 'All Rules', 'jezpress-woo-custom-fees' ); ?></h3>
							<button type="button" class="button jpwcf-add-rule"><?php esc_html_e( 'Add New Rule', 'jezpress-woo-custom-fees' ); ?></button>
							<button type="button" class="button jpwcf-delete-all"><?php esc_html_e( 'Delete All Rules', 'jezpress-woo-custom-fees' ); ?></button>
						</div>
						<p><?php esc_html_e( 'Configure customs fee rules based on destination countries, product origins, categories, and HS codes.', 'jezpress-woo-custom-fees' ); ?></p>
					</div>
					<div class="jpwcf-rules-header-actions">
						<a href="#" id="jpwcf-help-link" class="jpwcf-help-link-under"><span class="jpwcf-help-text"><?php esc_html_e( 'Need help getting started?', 'jezpress-woo-custom-fees' ); ?></span></a>
					</div>
				</div>

				<div class="jpwcf-rules-table-wrapper">
					<table class="widefat fixed striped jpwcf-rules-table">
						<thead>
							<tr>
								<th class="jpwcf-col-label"><?php esc_html_e( 'Label', 'jezpress-woo-custom-fees' ); ?></th>
								<th class="jpwcf-col-countries"><?php esc_html_e( 'Countries', 'jezpress-woo-custom-fees' ); ?></th>
								<th class="jpwcf-col-products"><?php esc_html_e( 'Products', 'jezpress-woo-custom-fees' ); ?></th>
								<th class="jpwcf-col-type"><?php esc_html_e( 'Type', 'jezpress-woo-custom-fees' ); ?></th>
								<th class="jpwcf-col-rate"><?php esc_html_e( 'Rate', 'jezpress-woo-custom-fees' ); ?></th>
								<th class="jpwcf-col-valuation"><?php esc_html_e( 'Valuation', 'jezpress-woo-custom-fees' ); ?></th>
								<th class="jpwcf-col-depends"><?php esc_html_e( 'Depends on', 'jezpress-woo-custom-fees' ); ?></th>
								<th class="jpwcf-col-stacking"><?php esc_html_e( 'Stacking', 'jezpress-woo-custom-fees' ); ?></th>
								<th class="jpwcf-col-actions"><?php esc_html_e( 'Actions', 'jezpress-woo-custom-fees' ); ?></th>
							</tr>
						</thead>
						<tbody id="jpwcf-rules-tbody">
							<tr class="no-rules"><td colspan="9"><?php esc_html_e( 'Loading rules…', 'jezpress-woo-custom-fees' ); ?></td></tr>
						</tbody>
					</table>
				</div>

				<input type="hidden" name="jpwcf_rules" id="jpwcf_rules" value="<?php echo esc_attr( (string) wp_json_encode( $rules ) ); ?>" />
			</div>
		</div>
		<?php
	}

	/**
	 * Tax-disabled, setup-status and stacking notices above the rules table.
	 *
	 * @param array<int, array<string, mixed>> $rules Rules.
	 */
	private function render_section_notices( array $rules ): void {
		$notices = array();

		if ( ! wc_tax_enabled() ) {
			$notices[] = array(
				'html' => '<strong>' . esc_html__( '⚠️ Tax is disabled in WooCommerce!', 'jezpress-woo-custom-fees' ) . '</strong> ' . sprintf(
					/* translators: %s: link to the WooCommerce general settings. */
					esc_html__( 'Customs fees are added as taxable fees. Please %s to use this plugin.', 'jezpress-woo-custom-fees' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=general' ) ) . '">' . esc_html__( 'enable taxes in WooCommerce settings', 'jezpress-woo-custom-fees' ) . '</a>'
				),
				'key'  => '',
			);
		}

		if ( ! JPWCF_Notices::is_dismissed( 'setup_status' ) ) {
			$stats = JPWCF_Notices::product_stats();
			if ( $stats['missing'] > 0 ) {
				$notices[] = array(
					'html' => '<strong>' . esc_html__( 'Setup Status:', 'jezpress-woo-custom-fees' ) . '</strong> ' . esc_html(
						sprintf(
							/* translators: 1: products missing an origin, 2: total products. */
							__( '%1$d of %2$d products need Country of Origin data.', 'jezpress-woo-custom-fees' ),
							$stats['missing'],
							$stats['total']
						)
					) . ' <a href="' . esc_url( admin_url( 'edit.php?post_type=product' ) ) . '">' . esc_html__( 'View Products', 'jezpress-woo-custom-fees' ) . '</a>',
					'key'  => 'setup_status',
				);
			}
		}

		$stacking = $this->stacking_notice( $rules );
		if ( '' !== $stacking ) {
			$notices[] = array(
				'html' => $stacking,
				'key'  => '',
			);
		}

		if ( empty( $notices ) ) {
			return;
		}

		$nonce = wp_create_nonce( JPWCF_Notices::AJAX_ACTION );

		echo '<div class="jpwcf-notices-container">';
		foreach ( $notices as $notice ) {
			if ( '' !== $notice['key'] ) {
				printf(
					'<div class="notice notice-warning is-dismissible jpwcf-dismissible" data-jpwcf-dismiss="%1$s" data-nonce="%2$s"><p>%3$s</p></div>',
					esc_attr( $notice['key'] ),
					esc_attr( $nonce ),
					wp_kses_post( $notice['html'] )
				);
			} else {
				printf( '<div class="notice notice-warning"><p>%s</p></div>', wp_kses_post( $notice['html'] ) );
			}
		}
		echo '</div>';

		( new JPWCF_Notices() )->print_dismiss_script();
	}

	/**
	 * The original's "Rule Stacking Detected" warning, or ''.
	 *
	 * @param array<int, array<string, mixed>> $rules Rules.
	 * @return string Escaped HTML.
	 */
	private function stacking_notice( array $rules ): string {
		$add_count     = array();
		$modes         = array();
		$risk          = array();
		$general_add   = false;
		$specific_add  = false;
		$country_names = WC()->countries->get_countries();

		foreach ( $rules as $rule ) {
			$to   = (string) ( $rule['to_country'] ?? '' );
			$from = (string) ( $rule['from_country'] ?? '' );
			$mode = (string) ( $rule['stacking_mode'] ?? 'add' );

			if ( '' !== $to ) {
				$modes[ $to ][] = $mode;
				if ( 'add' === $mode ) {
					$add_count[ $to ] = ( $add_count[ $to ] ?? 0 ) + 1;
					if ( $add_count[ $to ] > 1 ) {
						$risk[ $to ] = true;
					}
				}
			}

			if ( 'add' === $mode && '' !== $to ) {
				if ( '' === $from ) {
					$general_add = true;
				} else {
					$specific_add = true;
				}
			}
		}

		foreach ( $modes as $country => $list ) {
			if ( count( $list ) > 1 && in_array( 'add', $list, true ) ) {
				$risk[ $country ] = true;
			}
		}

		if ( empty( $risk ) && ! ( $general_add && $specific_add ) ) {
			return '';
		}

		$html = '<strong>' . esc_html__( '⚠️ Rule Stacking Detected', 'jezpress-woo-custom-fees' ) . '</strong><br>';

		if ( $general_add && $specific_add ) {
			$html .= esc_html__( 'You have both general (Any → Country) and specific (Country → Country) rules with "Add" stacking mode. These will combine unless you set them to "Exclusive" or "Override" mode.', 'jezpress-woo-custom-fees' ) . ' ';
			$html .= esc_html__( 'Example: A general "Any → US 10%" rule will add to "China → US 25%" if both are in "Add" mode.', 'jezpress-woo-custom-fees' );
			return $html;
		}

		$names = array();
		foreach ( array_keys( $risk ) as $code ) {
			$names[] = $country_names[ $code ] ?? ( 'EU' === $code ? __( 'EU Countries', 'jezpress-woo-custom-fees' ) : $code );
		}

		return $html . esc_html(
			sprintf(
				/* translators: %s: list of countries. */
				__( 'You have multiple rules with "Add" stacking mode for %s. These fees will be combined. Consider using "Exclusive" or "Override" mode if you want only the highest priority rule to apply.', 'jezpress-woo-custom-fees' ),
				implode( ', ', $names )
			)
		);
	}

	/**
	 * The getting-started modal.
	 */
	private function render_help_modal(): void {
		?>
		<div id="jpwcf-help-modal" class="jpwcf-modal" hidden>
			<div class="jpwcf-modal-backdrop"></div>
			<div class="jpwcf-modal-content" role="dialog" aria-modal="true" aria-labelledby="jpwcf-help-title">
				<div class="jpwcf-modal-header">
					<h2 id="jpwcf-help-title"><?php esc_html_e( 'Customs & import fees - Getting started guide', 'jezpress-woo-custom-fees' ); ?></h2>
					<button type="button" class="jpwcf-modal-close" aria-label="<?php esc_attr_e( 'Close', 'jezpress-woo-custom-fees' ); ?>"><span class="dashicons dashicons-no"></span></button>
				</div>
				<div class="jpwcf-modal-body">
					<div class="jpwcf-help-section">
						<h3><span class="dashicons dashicons-info"></span> <?php esc_html_e( 'How it works', 'jezpress-woo-custom-fees' ); ?></h3>
						<ol>
							<li><?php esc_html_e( 'Add Country of Origin to products (Products → Edit → Inventory tab).', 'jezpress-woo-custom-fees' ); ?></li>
							<li><?php esc_html_e( 'Configure rules below or use Quick Start presets.', 'jezpress-woo-custom-fees' ); ?></li>
							<li><?php esc_html_e( 'Rules apply automatically at checkout based on shipping destination.', 'jezpress-woo-custom-fees' ); ?></li>
							<li><?php esc_html_e( 'Customers see fee breakdown on cart and checkout pages.', 'jezpress-woo-custom-fees' ); ?></li>
						</ol>
					</div>
					<div class="jpwcf-help-section">
						<h3><span class="dashicons dashicons-admin-generic"></span> <?php esc_html_e( 'How rules apply', 'jezpress-woo-custom-fees' ); ?></h3>
						<ul>
							<li><strong><?php esc_html_e( '"Any → [Country]"', 'jezpress-woo-custom-fees' ); ?></strong> - <?php esc_html_e( 'ALL imports to that country get the fee.', 'jezpress-woo-custom-fees' ); ?></li>
							<li><strong><?php esc_html_e( '"[Country A] → [Country B]"', 'jezpress-woo-custom-fees' ); ?></strong> - <?php esc_html_e( 'Only products from A to B.', 'jezpress-woo-custom-fees' ); ?></li>
							<li><?php esc_html_e( 'Multiple rules for same destination will stack unless set to Override/Exclusive.', 'jezpress-woo-custom-fees' ); ?></li>
						</ul>
					</div>
					<div class="jpwcf-help-section">
						<h3><span class="dashicons dashicons-lightbulb"></span> <?php esc_html_e( 'Pro tips', 'jezpress-woo-custom-fees' ); ?></h3>
						<ul>
							<li><?php esc_html_e( 'Use priority (0-100) to control rule order - higher numbers apply first.', 'jezpress-woo-custom-fees' ); ?></li>
							<li><?php esc_html_e( 'Category-specific rules override general ones.', 'jezpress-woo-custom-fees' ); ?></li>
							<li><?php esc_html_e( 'Use CSV import/export for bulk updates.', 'jezpress-woo-custom-fees' ); ?></li>
							<li><?php esc_html_e( 'Test rules with different shipping destinations before going live.', 'jezpress-woo-custom-fees' ); ?></li>
						</ul>
					</div>
					<div class="jpwcf-help-section">
						<h3><span class="dashicons dashicons-admin-settings"></span> <?php esc_html_e( 'Rule stacking modes', 'jezpress-woo-custom-fees' ); ?></h3>
						<div class="jpwcf-stacking-modes">
							<div class="jpwcf-stacking-mode"><span class="jpwcf-badge jpwcf-badge-stack"><?php esc_html_e( 'Stack', 'jezpress-woo-custom-fees' ); ?></span> <span><?php esc_html_e( 'Adds with other matching rules.', 'jezpress-woo-custom-fees' ); ?></span></div>
							<div class="jpwcf-stacking-mode"><span class="jpwcf-badge jpwcf-badge-override"><?php esc_html_e( 'Override', 'jezpress-woo-custom-fees' ); ?></span> <span><?php esc_html_e( 'Replaces lower priority rules.', 'jezpress-woo-custom-fees' ); ?></span></div>
							<div class="jpwcf-stacking-mode"><span class="jpwcf-badge jpwcf-badge-exclusive"><?php esc_html_e( 'Exclusive', 'jezpress-woo-custom-fees' ); ?></span> <span><?php esc_html_e( 'Only this rule applies, ignores all others.', 'jezpress-woo-custom-fees' ); ?></span></div>
						</div>
					</div>
				</div>
				<div class="jpwcf-modal-footer">
					<button type="button" class="button button-primary jpwcf-modal-close"><?php esc_html_e( 'Got it', 'jezpress-woo-custom-fees' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Save the section. WooCommerce has verified its settings nonce and the
	 * manage_woocommerce capability before firing woocommerce_settings_save_tax.
	 *
	 * @since 1.0.0
	 */
	public function save(): void {
		if ( ! $this->is_section() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by WC_Admin_Settings::save() (woocommerce-settings nonce).
		$current = JPWCF_Settings::get();

		// A submission without the origin select keeps both stored origin fields.
		$origin_choice = isset( $_POST['jpwcf_default_origin_select'] ) ? sanitize_text_field( wp_unslash( $_POST['jpwcf_default_origin_select'] ) ) : null;
		if ( null === $origin_choice ) {
			$default_origin = (string) $current['default_origin'];
			$custom_origin  = (string) $current['custom_default_origin'];
		} elseif ( in_array( $origin_choice, array( 'store', 'none' ), true ) ) {
			$default_origin = $origin_choice;
			$custom_origin  = '';
		} else {
			$default_origin = 'custom';
			$custom_origin  = strtoupper( $origin_choice );
		}

		$valuation = isset( $_POST['jpwcf_valuation_method'] ) ? sanitize_key( wp_unslash( $_POST['jpwcf_valuation_method'] ) ) : (string) $current['valuation_method'];

		$settings = array(
			'default_origin'        => $default_origin,
			'custom_default_origin' => $custom_origin,
			'use_original_price'    => isset( $_POST['jpwcf_use_original_price'] ) ? 'yes' : 'no',
			'valuation_method'      => $valuation,
			'insurance_method'      => isset( $_POST['jpwcf_insurance_enabled'] ) ? 'percentage' : 'disabled',
			'insurance_percentage'  => isset( $_POST['jpwcf_insurance_percentage'] ) ? sanitize_text_field( wp_unslash( $_POST['jpwcf_insurance_percentage'] ) ) : $current['insurance_percentage'],
		);
		update_option( JPWCF_Settings::OPTION, $settings );

		if ( isset( $_POST['jpwcf_rules'] ) && is_string( $_POST['jpwcf_rules'] ) ) {
			$raw = wp_unslash( $_POST['jpwcf_rules'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; every field is sanitised by JPWCF_Settings::sanitize_rules().
			// phpcs:enable WordPress.Security.NonceVerification.Missing

			$decoded = strlen( $raw ) <= self::MAX_PAYLOAD ? json_decode( $raw, true ) : null;

			// A payload that does not decode is never taken to mean "delete every
			// rule": the stored rules stay as they are.
			if ( is_array( $decoded ) ) {
				// The original's editor re-saved every rule in its canonical shape,
				// so an imported tie-break score ends with the first save here too,
				// and a rule without `taxable` becomes taxable (its save's default).
				foreach ( $decoded as $i => $rule ) {
					if ( is_array( $rule ) ) {
						unset( $decoded[ $i ]['legacy_spec'] );
						// The original's save kept `country` equal to the destination;
						// its filters still read it (JPWCF_Calculator::filter_rule()).
						// A rule posted without `to_country` keeps its `country`, which
						// is then its destination (as the original's save did).
						if ( isset( $rule['to_country'] ) && is_scalar( $rule['to_country'] ) ) {
							$decoded[ $i ]['country'] = (string) $rule['to_country'];
						}
						if ( ! isset( $rule['taxable'] ) ) {
							$decoded[ $i ]['taxable'] = true;
						}
					}
				}
				JPWCF_Settings::save_rules( $decoded );
			} else {
				WC_Admin_Settings::add_error( __( 'The rules could not be read, so they were not changed. Reload the page and try again.', 'jezpress-woo-custom-fees' ) );
			}
		}
	}

	/**
	 * AJAX: merge a preset into the rules being edited. Nothing is stored: the
	 * merchant saves with "Save changes", as with every other edit here.
	 *
	 * @since 1.0.0
	 */
	public function ajax_apply_preset(): void {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'jezpress-woo-custom-fees' ) ), 403 );
		}

		$preset_id = isset( $_POST['preset'] ) ? sanitize_key( wp_unslash( $_POST['preset'] ) ) : '';
		$append    = isset( $_POST['append'] ) && 'true' === sanitize_key( wp_unslash( $_POST['append'] ) );
		$raw       = isset( $_POST['rules'] ) && is_string( $_POST['rules'] ) ? wp_unslash( $_POST['rules'] ) : '[]'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; sanitised by sanitize_rules().
		$existing  = strlen( $raw ) <= self::MAX_PAYLOAD ? JPWCF_Settings::sanitize_rules( $raw ) : array();

		$result = JPWCF_Presets::apply( $preset_id, $existing, $append );
		if ( null === $result ) {
			wp_send_json_error( array( 'message' => __( 'Failed to apply preset.', 'jezpress-woo-custom-fees' ) ) );
		}

		if ( ! $append ) {
			$message = __( 'All rules replaced with preset.', 'jezpress-woo-custom-fees' );
		} elseif ( $result['duplicates'] > 0 && $result['added'] > 0 ) {
			/* translators: 1: rules added, 2: duplicates skipped. */
			$message = sprintf( __( 'Added %1$d new rules. Skipped %2$d duplicates.', 'jezpress-woo-custom-fees' ), $result['added'], $result['duplicates'] );
		} elseif ( $result['duplicates'] > 0 ) {
			$message = __( 'All preset rules already exist. No rules added.', 'jezpress-woo-custom-fees' );
		} else {
			/* translators: %d: rules added. */
			$message = sprintf( __( '%d preset rules added successfully.', 'jezpress-woo-custom-fees' ), $result['added'] );
		}

		wp_send_json_success(
			array(
				'rules'   => $result['rules'],
				'message' => $message,
			)
		);
	}

	/**
	 * Enqueue the editor on our section, and the quick-edit helper on the
	 * product list.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $hook Admin page hook.
	 */
	public function enqueue( $hook ): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( 'edit.php' === $hook && $screen && 'product' === $screen->post_type ) {
			wp_enqueue_script( 'jpwcf-admin', JPWCF_PLUGIN_URL . 'assets/js/jpwcf-admin.js', array( 'jquery', 'inline-edit-post' ), JPWCF_VERSION, true );
			return;
		}

		if ( in_array( $hook, array( 'post.php', 'post-new.php' ), true ) && $screen && 'product' === $screen->post_type ) {
			wp_enqueue_style( 'jpwcf-admin', JPWCF_PLUGIN_URL . 'assets/css/jpwcf-admin.css', array( 'woocommerce_admin_styles' ), JPWCF_VERSION );
			return;
		}

		if ( 'woocommerce_page_wc-settings' !== $hook || ! JPWCF_Notices::on_settings_section() ) {
			return;
		}

		wp_enqueue_style( 'jpwcf-admin', JPWCF_PLUGIN_URL . 'assets/css/jpwcf-admin.css', array( 'woocommerce_admin_styles' ), JPWCF_VERSION );
		wp_enqueue_script( 'jpwcf-rules', JPWCF_PLUGIN_URL . 'assets/js/jpwcf-rules.js', array( 'jquery', 'wc-enhanced-select', 'selectWoo' ), JPWCF_VERSION, true );

		$categories = array();
		$terms      = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$categories[] = array(
					'id'   => (int) $term->term_id,
					'name' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
				);
			}
		}

		$countries = array();
		foreach ( JPWCF_Settings::country_names() as $code => $name ) {
			$countries[] = array(
				'code' => (string) $code,
				'name' => html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ),
			);
		}

		$presets = array();
		foreach ( JPWCF_Presets::choices() as $id => $preset ) {
			$presets[ $id ] = $preset['description'];
		}

		wp_localize_script(
			'jpwcf-rules',
			'jpwcfRules',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( self::NONCE ),
				'action'     => self::PRESET_ACTION,
				'countries'  => $countries,
				'categories' => $categories,
				'presets'    => $presets,
				'currency'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
				'i18n'       => $this->strings(),
			)
		);
	}

	/**
	 * Editor strings.
	 *
	 * @return array<string, string>
	 */
	private function strings(): array {
		return array(
			'selectPresetFirst' => __( 'Please select a preset first.', 'jezpress-woo-custom-fees' ),
			'importPreset'      => __( 'Import Preset Rules', 'jezpress-woo-custom-fees' ),
			'addToExisting'     => __( 'Add to Existing Rules', 'jezpress-woo-custom-fees' ),
			'addingPreset'      => __( 'Adding preset rules...', 'jezpress-woo-custom-fees' ),
			'replacingRules'    => __( 'Replacing all rules with preset...', 'jezpress-woo-custom-fees' ),
			'confirmReplace'    => __( 'Click again to confirm', 'jezpress-woo-custom-fees' ),
			'replaceAll'        => __( 'Replace All Rules', 'jezpress-woo-custom-fees' ),
			'noRulesDelete'     => __( 'No rules to delete.', 'jezpress-woo-custom-fees' ),
			'allDeleted'        => __( 'All rules deleted. Remember to click "Save changes" to persist.', 'jezpress-woo-custom-fees' ),
			'deleteAll'         => __( 'Delete All Rules', 'jezpress-woo-custom-fees' ),
			'confirmDelete'     => __( 'Click to Confirm Delete', 'jezpress-woo-custom-fees' ),
			'deleteWarning'     => __( '⚠️ This will delete ALL rules. Click again to confirm.', 'jezpress-woo-custom-fees' ),
			'saveReminder'      => __( 'Remember to click "Save changes" to persist.', 'jezpress-woo-custom-fees' ),
			'presetFailed'      => __( 'Failed to apply preset.', 'jezpress-woo-custom-fees' ),
			'presetError'       => __( 'An error occurred while applying the preset.', 'jezpress-woo-custom-fees' ),
			'ruleSaved'         => __( 'Rule saved. Remember to click "Save changes" to persist.', 'jezpress-woo-custom-fees' ),
			'ruleDeleted'       => __( 'Rule deleted. Remember to click "Save changes" to persist.', 'jezpress-woo-custom-fees' ),
			'noRules'           => __( 'No rules configured. Use the preset loader above or add rules manually.', 'jezpress-woo-custom-fees' ),
			'unsavedRule'       => __( 'You have an unsaved rule. If you proceed, your changes to this rule will be lost. Continue?', 'jezpress-woo-custom-fees' ),
			'feeLabel'          => __( 'Fee label', 'jezpress-woo-custom-fees' ),
			'priority'          => __( 'Priority (0-100)', 'jezpress-woo-custom-fees' ),
			'priorityHelp'      => __( 'Higher numbers = higher priority', 'jezpress-woo-custom-fees' ),
			'priorityTitle'     => __( 'Higher priority rules are checked first (0-100)', 'jezpress-woo-custom-fees' ),
			'anyOrigin'         => __( 'Any Origin', 'jezpress-woo-custom-fees' ),
			'anyDestination'    => __( 'Any Destination', 'jezpress-woo-custom-fees' ),
			'euCountries'       => __( 'EU Countries', 'jezpress-woo-custom-fees' ),
			'allToAll'          => __( 'All → All', 'jezpress-woo-custom-fees' ),
			'any'               => __( 'Any', 'jezpress-woo-custom-fees' ),
			'allProducts'       => __( 'All Products', 'jezpress-woo-custom-fees' ),
			'byCategory'        => __( 'By Category', 'jezpress-woo-custom-fees' ),
			'byHsCode'          => __( 'By HS Code', 'jezpress-woo-custom-fees' ),
			'combined'          => __( 'Category + HS Code', 'jezpress-woo-custom-fees' ),
			'selectCategories'  => __( 'Select categories...', 'jezpress-woo-custom-fees' ),
			'categoriesOpt'     => __( 'Select categories (optional)', 'jezpress-woo-custom-fees' ),
			'hsPlaceholder'     => __( 'HS Code (e.g., 6109* or 61,62)', 'jezpress-woo-custom-fees' ),
			'notRequired'       => __( 'Not required', 'jezpress-woo-custom-fees' ),
			'required'          => __( 'Required *', 'jezpress-woo-custom-fees' ),
			'hsRequired'        => __( 'Category: Not required / HS Code: Required *', 'jezpress-woo-custom-fees' ),
			'bothRequired'      => __( 'Both required *', 'jezpress-woo-custom-fees' ),
			'needCategory'      => __( 'Select at least one category for this rule.', 'jezpress-woo-custom-fees' ),
			'needHs'            => __( 'Enter an HS code pattern for this rule.', 'jezpress-woo-custom-fees' ),
			/* translators: %d: number of further categories. */
			'more'              => __( '+%d more', 'jezpress-woo-custom-fees' ),
			'percentage'        => __( 'Percentage', 'jezpress-woo-custom-fees' ),
			'flat'              => __( 'Flat', 'jezpress-woo-custom-fees' ),
			'inheritGlobal'     => __( 'Inherit global', 'jezpress-woo-custom-fees' ),
			'fob'               => __( 'FOB', 'jezpress-woo-custom-fees' ),
			'cif'               => __( 'CIF', 'jezpress-woo-custom-fees' ),
			'cifInsurance'      => __( 'CIF + Insurance', 'jezpress-woo-custom-fees' ),
			'cifInsShort'       => __( 'CIF + Ins', 'jezpress-woo-custom-fees' ),
			'global'            => __( 'Global', 'jezpress-woo-custom-fees' ),
			'overridesGlobal'   => __( 'Overrides global valuation', 'jezpress-woo-custom-fees' ),
			'overridesForRule'  => __( 'Overrides global for this rule', 'jezpress-woo-custom-fees' ),
			'selectFees'        => __( 'Select fees to include in base', 'jezpress-woo-custom-fees' ),
			/* translators: %d: number of fees in the base. */
			'depSingular'       => __( '+%d fee', 'jezpress-woo-custom-fees' ),
			/* translators: %d: number of fees in the base. */
			'depPlural'         => __( '+%d fees', 'jezpress-woo-custom-fees' ),
			'stack'             => __( 'Stack', 'jezpress-woo-custom-fees' ),
			'override'          => __( 'Override', 'jezpress-woo-custom-fees' ),
			'exclusive'         => __( 'Exclusive', 'jezpress-woo-custom-fees' ),
			'stackOption'       => __( 'Stack (Add to other fees)', 'jezpress-woo-custom-fees' ),
			'overrideOption'    => __( 'Override (Replace lower priority)', 'jezpress-woo-custom-fees' ),
			'exclusiveOption'   => __( 'Exclusive (Only this fee)', 'jezpress-woo-custom-fees' ),
			'stackDesc'         => __( 'Adds with other matching rules', 'jezpress-woo-custom-fees' ),
			'overrideDesc'      => __( 'Replaces lower priority rules', 'jezpress-woo-custom-fees' ),
			'exclusiveDesc'     => __( 'Only this rule applies', 'jezpress-woo-custom-fees' ),
			'save'              => __( 'Save', 'jezpress-woo-custom-fees' ),
			'cancel'            => __( 'Cancel', 'jezpress-woo-custom-fees' ),
			'edit'              => __( 'Edit', 'jezpress-woo-custom-fees' ),
			'delete'            => __( 'Delete', 'jezpress-woo-custom-fees' ),
			/* translators: %d: rule position in the list. */
			'rule'              => __( 'Rule %d', 'jezpress-woo-custom-fees' ),
		);
	}
}
