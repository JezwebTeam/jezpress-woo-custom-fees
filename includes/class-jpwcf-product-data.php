<?php
/**
 * Product customs data: HS code and country of origin
 *
 * Storage, read helper and every admin surface that edits the two values:
 * the product Inventory tab, variations, quick edit, bulk edit and the
 * WooCommerce product CSV importer/exporter.
 *
 * Reads fall back to the legacy Customs Fees for WooCommerce meta keys when our
 * key does not exist on the post at all. A key that exists - even empty - is
 * authoritative, so clearing a value here can never resurrect the legacy one.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Product data class
 *
 * @since 1.0.0
 */
final class JPWCF_Product_Data {

	/**
	 * Request-only: our key => post id => true for the values to read from the
	 * old plugin's key alone (see use_legacy_only()).
	 *
	 * @var array<string, array<int, bool>>
	 */
	private static array $legacy_only = array();

	/**
	 * HS code meta key.
	 *
	 * @var string
	 */
	public const META_HS = '_jpwcf_hs_code';

	/**
	 * Origin meta key.
	 *
	 * @var string
	 */
	public const META_ORIGIN = '_jpwcf_country_of_origin';

	/**
	 * Legacy HS code meta key (Customs Fees for WooCommerce).
	 *
	 * @var string
	 */
	public const LEGACY_META_HS = '_cfwc_hs_code';

	/**
	 * Legacy origin meta key (Customs Fees for WooCommerce).
	 *
	 * @var string
	 */
	public const LEGACY_META_ORIGIN = '_cfwc_country_of_origin';

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		// Product edit screen.
		add_action( 'woocommerce_product_options_inventory_product_data', array( $this, 'render_product_fields' ), 15 );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_fields' ), 10, 1 );

		// Variations.
		add_action( 'woocommerce_variation_options_pricing', array( $this, 'render_variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation_fields' ), 10, 2 );
		add_filter( 'woocommerce_available_variation', array( $this, 'add_variation_data' ), 10, 3 );

		// Quick edit + bulk edit.
		add_action( 'manage_product_posts_custom_column', array( $this, 'render_inline_data' ), 20, 2 );
		add_action( 'woocommerce_product_quick_edit_end', array( $this, 'render_quick_edit_fields' ) );
		add_action( 'woocommerce_product_quick_edit_save', array( $this, 'save_quick_edit' ), 10, 1 );
		add_action( 'woocommerce_product_bulk_edit_end', array( $this, 'render_bulk_edit_fields' ) );
		add_action( 'woocommerce_product_bulk_edit_save', array( $this, 'save_bulk_edit' ), 10, 1 );

		// CSV export / import.
		add_filter( 'woocommerce_product_export_column_names', array( $this, 'export_column_names' ) );
		add_filter( 'woocommerce_product_export_product_default_columns', array( $this, 'export_column_names' ) );
		add_filter( 'woocommerce_product_export_product_column_jpwcf_hs_code', array( $this, 'export_hs_code' ), 10, 2 );
		add_filter( 'woocommerce_product_export_product_column_jpwcf_country_of_origin', array( $this, 'export_origin' ), 10, 2 );
		add_filter( 'woocommerce_csv_product_import_mapping_options', array( $this, 'import_mapping_options' ) );
		add_filter( 'woocommerce_csv_product_import_mapping_default_columns', array( $this, 'import_default_columns' ) );
		add_filter( 'woocommerce_product_import_pre_insert_product_object', array( $this, 'import_product' ), 10, 2 );
	}

	/**
	 * HS code and origin for a product, variations falling back to the parent.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product|int $product Product or id.
	 * @return array{hs_code: string, origin: string}
	 */
	public static function get_customs_data( $product ): array {
		if ( ! $product instanceof WC_Product ) {
			$product = wc_get_product( $product );
		}

		if ( ! $product instanceof WC_Product ) {
			return array(
				'hs_code' => '',
				'origin'  => '',
			);
		}

		$id        = $product->get_id();
		$parent_id = $product->get_parent_id();

		$hs_code = self::read( $id, self::META_HS, self::LEGACY_META_HS );
		if ( '' === $hs_code && $parent_id ) {
			$hs_code = self::read( $parent_id, self::META_HS, self::LEGACY_META_HS );
		}

		$origin = self::read( $id, self::META_ORIGIN, self::LEGACY_META_ORIGIN );
		if ( '' === $origin && $parent_id ) {
			$origin = self::read( $parent_id, self::META_ORIGIN, self::LEGACY_META_ORIGIN );
		}

		return array(
			'hs_code' => $hs_code,
			'origin'  => strtoupper( $origin ),
		);
	}

	/**
	 * For this request only, read these posts' values from the old plugin's
	 * key alone (an import from it is not complete and ours is stale; see
	 * JPWCF_Migration::run_pending()).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, array<int, bool>> $only Our key => post id => true.
	 */
	public static function use_legacy_only( array $only ): void {
		self::$legacy_only = $only;
	}

	/**
	 * One post's own value (no parent fallback), with the legacy-key fallback.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $post_id Post id.
	 * @param string $key     Our meta key.
	 * @param string $legacy  Legacy meta key.
	 * @return string
	 */
	public static function read( int $post_id, string $key, string $legacy ): string {
		if ( $post_id <= 0 ) {
			return '';
		}

		$use = ( ! isset( self::$legacy_only[ $key ][ $post_id ] ) && metadata_exists( 'post', $post_id, $key ) ) ? $key : $legacy;
		$raw = get_post_meta( $post_id, $use, true );

		return is_scalar( $raw ) ? trim( (string) $raw ) : '';
	}

	/**
	 * Clean an HS code: plain text, at most 64 characters.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function clean_hs_code( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		return mb_substr( sanitize_text_field( (string) $value ), 0, 64 );
	}

	/**
	 * A valid WooCommerce country code, or ''.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function clean_country( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$code = strtoupper( trim( (string) $value ) );
		return isset( self::countries()[ $code ] ) ? $code : '';
	}

	/**
	 * Country choices and validation list: WooCommerce's full list plus any
	 * country a woocommerce_countries filter adds (JPWCF_Settings::country_names()).
	 * Never only the filtered list: a filter that hides a country must not
	 * erase that country of origin the next time a product is saved.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	public static function countries(): array {
		$names = JPWCF_Settings::country_names();
		return ! empty( $names ) ? $names : (array) WC()->countries->get_countries();
	}

	/**
	 * Inventory tab fields.
	 *
	 * @since 1.0.0
	 */
	public function render_product_fields(): void {
		global $post;

		$post_id = $post instanceof WP_Post ? (int) $post->ID : 0;
		$hs_code = self::read( $post_id, self::META_HS, self::LEGACY_META_HS );
		$origin  = self::read( $post_id, self::META_ORIGIN, self::LEGACY_META_ORIGIN );

		// Same as the original: an empty origin is pre-filled with the default,
		// so saving the product stores it.
		if ( '' === $origin ) {
			$origin = JPWCF_Settings::default_origin_country();
		}

		echo '<div class="options_group show_if_simple show_if_variable jpwcf-product-fields">';
		echo '<h4 class="jpwcf-product-fields-heading">' . esc_html__( 'Customs & Import Fees', 'jezpress-woo-custom-fees' ) . '</h4>';

		woocommerce_wp_text_input(
			array(
				'id'          => self::META_HS,
				'value'       => $hs_code,
				'label'       => __( 'HS/Tariff Code', 'jezpress-woo-custom-fees' ),
				'placeholder' => __( 'e.g., 6109.10 or 6109.10.0012', 'jezpress-woo-custom-fees' ),
				'desc_tip'    => true,
				'description' => __( 'Harmonized System code for customs classification. This helps calculate accurate import duties.', 'jezpress-woo-custom-fees' ),
			)
		);

		echo '<p class="jpwcf-hs-code-help">';
		printf(
			/* translators: %s: link to an HS code lookup */
			esc_html__( 'You can %s', 'jezpress-woo-custom-fees' ),
			'<a href="https://hts.usitc.gov/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'find HS codes here', 'jezpress-woo-custom-fees' ) . '</a>'
		);
		echo '</p>';

		woocommerce_wp_select(
			array(
				'id'                => self::META_ORIGIN,
				'value'             => $origin,
				'label'             => __( 'Country of Origin', 'jezpress-woo-custom-fees' ),
				'desc_tip'          => true,
				'description'       => __( 'Select the country where this product was manufactured. This determines which customs rules apply.', 'jezpress-woo-custom-fees' ),
				'options'           => array( '' => __( 'Select a country', 'jezpress-woo-custom-fees' ) ) + self::countries(),
				'class'             => 'wc-enhanced-select jpwcf-country-select',
				'custom_attributes' => array(
					'data-placeholder' => __( 'Select a country', 'jezpress-woo-custom-fees' ),
					'data-allow_clear' => 'true',
				),
			)
		);

		echo '</div>';
	}

	/**
	 * Save the Inventory tab fields. WooCommerce has verified its meta-box nonce
	 * before this action fires.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $post_id Product id.
	 */
	public function save_product_fields( $post_id ): void {
		$post_id = absint( $post_id );
		if ( ! $post_id || ! current_user_can( 'edit_product', $post_id ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by WooCommerce (woocommerce_meta_nonce) before woocommerce_process_product_meta.
		if ( ! isset( $_POST[ self::META_HS ] ) && ! isset( $_POST[ self::META_ORIGIN ] ) ) {
			return;
		}

		$hs_code = isset( $_POST[ self::META_HS ] ) ? self::clean_hs_code( wp_unslash( $_POST[ self::META_HS ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_hs_code() sanitises.
		$origin  = isset( $_POST[ self::META_ORIGIN ] ) ? self::clean_country( wp_unslash( $_POST[ self::META_ORIGIN ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_country() validates against the country list.
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		update_post_meta( $post_id, self::META_HS, $hs_code );
		update_post_meta( $post_id, self::META_ORIGIN, $origin );
	}

	/**
	 * Variation fields (blank = use the parent's value).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $loop           Variation index.
	 * @param mixed $variation_data Variation data (unused).
	 * @param mixed $variation      Variation post.
	 */
	public function render_variation_fields( $loop, $variation_data, $variation ): void {
		unset( $variation_data );

		if ( ! $variation instanceof WP_Post ) {
			return;
		}

		$loop         = absint( $loop );
		$variation_id = (int) $variation->ID;
		$parent_id    = (int) $variation->post_parent;
		$countries    = self::countries();

		$hs_code        = self::read( $variation_id, self::META_HS, self::LEGACY_META_HS );
		$origin         = self::read( $variation_id, self::META_ORIGIN, self::LEGACY_META_ORIGIN );
		$parent_hs_code = self::read( $parent_id, self::META_HS, self::LEGACY_META_HS );
		$parent_origin  = self::read( $parent_id, self::META_ORIGIN, self::LEGACY_META_ORIGIN );
		?>
		<div class="jpwcf-variation-customs-fields">
			<p class="form-row form-row-first">
				<label for="jpwcf_hs_code_<?php echo esc_attr( (string) $loop ); ?>">
					<?php esc_html_e( 'HS Code', 'jezpress-woo-custom-fees' ); ?>
					<?php
					echo wc_help_tip( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip() escapes its text.
						sprintf(
							/* translators: %s: parent product HS code */
							__( 'Leave empty to use parent product HS code: %s', 'jezpress-woo-custom-fees' ),
							'' !== $parent_hs_code ? $parent_hs_code : __( 'Not set', 'jezpress-woo-custom-fees' )
						)
					);
					?>
				</label>
				<input type="text" id="jpwcf_hs_code_<?php echo esc_attr( (string) $loop ); ?>" name="jpwcf_variation_hs_code[<?php echo esc_attr( (string) $loop ); ?>]" value="<?php echo esc_attr( $hs_code ); ?>" placeholder="<?php echo esc_attr( $parent_hs_code ); ?>" />
			</p>
			<p class="form-row form-row-last">
				<label for="jpwcf_country_of_origin_<?php echo esc_attr( (string) $loop ); ?>">
					<?php esc_html_e( 'Country of Origin', 'jezpress-woo-custom-fees' ); ?>
					<?php
					echo wc_help_tip( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip() escapes its text.
						sprintf(
							/* translators: %s: parent product country of origin */
							__( 'Leave empty to use parent product origin: %s', 'jezpress-woo-custom-fees' ),
							'' !== $parent_origin && isset( $countries[ $parent_origin ] ) ? $countries[ $parent_origin ] : __( 'Not set', 'jezpress-woo-custom-fees' )
						)
					);
					?>
				</label>
				<select id="jpwcf_country_of_origin_<?php echo esc_attr( (string) $loop ); ?>" name="jpwcf_variation_country_of_origin[<?php echo esc_attr( (string) $loop ); ?>]" class="wc-enhanced-select jpwcf-country-select" style="width:100%;">
					<option value=""><?php esc_html_e( 'Use parent product', 'jezpress-woo-custom-fees' ); ?></option>
					<?php foreach ( $countries as $code => $name ) : ?>
						<option value="<?php echo esc_attr( (string) $code ); ?>" <?php selected( $origin, (string) $code ); ?>><?php echo esc_html( $name ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
		</div>
		<?php
	}

	/**
	 * Save variation fields. WooCommerce has verified the save-variations nonce.
	 * An empty value deletes the key, which means "use the parent".
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $variation_id Variation id.
	 * @param mixed $loop         Variation index.
	 */
	public function save_variation_fields( $variation_id, $loop ): void {
		$variation_id = absint( $variation_id );
		$loop         = absint( $loop );

		if ( ! $variation_id || ! current_user_can( 'edit_post', $variation_id ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by WooCommerce (save-variations) before woocommerce_save_product_variation.
		if ( isset( $_POST['jpwcf_variation_hs_code'][ $loop ] ) ) {
			$hs_code = self::clean_hs_code( wp_unslash( $_POST['jpwcf_variation_hs_code'][ $loop ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_hs_code() sanitises.
			self::save_variation_value( $variation_id, self::META_HS, $hs_code );
		}

		if ( isset( $_POST['jpwcf_variation_country_of_origin'][ $loop ] ) ) {
			$origin = self::clean_country( wp_unslash( $_POST['jpwcf_variation_country_of_origin'][ $loop ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_country() validates.
			self::save_variation_value( $variation_id, self::META_ORIGIN, $origin );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Store a variation value. Empty is stored as '' (not deleted) so the
	 * legacy key on the same variation cannot shine through; the parent
	 * fallback still applies because '' means "not set".
	 *
	 * @param int    $variation_id Variation id.
	 * @param string $key          Meta key.
	 * @param string $value        Value.
	 */
	private static function save_variation_value( int $variation_id, string $key, string $value ): void {
		update_post_meta( $variation_id, $key, $value );
	}

	/**
	 * Expose the values to the variation form data.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $data      Variation data.
	 * @param mixed $product   Parent product (unused).
	 * @param mixed $variation Variation.
	 * @return mixed
	 */
	public function add_variation_data( $data, $product, $variation ) {
		unset( $product );

		if ( ! is_array( $data ) || ! $variation instanceof WC_Product ) {
			return $data;
		}

		$customs = self::get_customs_data( $variation );
		if ( '' !== $customs['hs_code'] ) {
			$data['jpwcf_hs_code'] = $customs['hs_code'];
		}
		if ( '' !== $customs['origin'] ) {
			$data['jpwcf_country_of_origin'] = $customs['origin'];
		}

		return $data;
	}

	/**
	 * Hidden per-row data the quick-edit script reads (no AJAX round trip).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $column  Column key.
	 * @param mixed $post_id Product id.
	 */
	public function render_inline_data( $column, $post_id ): void {
		if ( 'name' !== $column ) {
			return;
		}
		$post_id = absint( $post_id );
		printf(
			'<div class="hidden jpwcf-inline-data" id="jpwcf_inline_%1$d" data-hs-code="%2$s" data-origin="%3$s"></div>',
			(int) $post_id,
			esc_attr( self::read( $post_id, self::META_HS, self::LEGACY_META_HS ) ),
			esc_attr( self::read( $post_id, self::META_ORIGIN, self::LEGACY_META_ORIGIN ) )
		);
	}

	/**
	 * Quick edit fields.
	 *
	 * @since 1.0.0
	 */
	public function render_quick_edit_fields(): void {
		?>
		<br class="clear" />
		<div class="inline-edit-group jpwcf-quick-edit">
			<label class="alignleft">
				<span class="title"><?php esc_html_e( 'HS Code', 'jezpress-woo-custom-fees' ); ?></span>
				<span class="input-text-wrap"><input type="text" name="jpwcf_qe_hs_code" class="text jpwcf-qe-hs-code" value="" /></span>
			</label>
			<label class="alignleft">
				<span class="title"><?php esc_html_e( 'Origin', 'jezpress-woo-custom-fees' ); ?></span>
				<span class="input-text-wrap">
					<select name="jpwcf_qe_country_of_origin" class="jpwcf-qe-origin">
						<option value=""><?php esc_html_e( '— None —', 'jezpress-woo-custom-fees' ); ?></option>
						<?php foreach ( self::countries() as $code => $name ) : ?>
							<option value="<?php echo esc_attr( (string) $code ); ?>"><?php echo esc_html( $name ); ?></option>
						<?php endforeach; ?>
					</select>
				</span>
			</label>
			<input type="hidden" name="jpwcf_qe_present" value="1" />
		</div>
		<?php
	}

	/**
	 * Save quick edit. WooCommerce has verified woocommerce_quick_edit_nonce.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $product Product.
	 */
	public function save_quick_edit( $product ): void {
		// phpcs:disable WordPress.Security.NonceVerification -- Verified by WooCommerce (woocommerce_quick_edit_nonce) before woocommerce_product_quick_edit_save.
		if ( ! $product instanceof WC_Product || empty( $_REQUEST['jpwcf_qe_present'] ) || ! current_user_can( 'edit_product', $product->get_id() ) ) {
			return;
		}

		$hs_code = isset( $_REQUEST['jpwcf_qe_hs_code'] ) ? self::clean_hs_code( wp_unslash( $_REQUEST['jpwcf_qe_hs_code'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_hs_code() sanitises.
		$origin  = isset( $_REQUEST['jpwcf_qe_country_of_origin'] ) ? self::clean_country( wp_unslash( $_REQUEST['jpwcf_qe_country_of_origin'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_country() validates.
		// phpcs:enable WordPress.Security.NonceVerification

		$product->update_meta_data( self::META_HS, $hs_code );
		$product->update_meta_data( self::META_ORIGIN, $origin );
		$product->save_meta_data();
	}

	/**
	 * Bulk edit fields.
	 *
	 * @since 1.0.0
	 */
	public function render_bulk_edit_fields(): void {
		?>
		<div class="inline-edit-group jpwcf-bulk-edit">
			<label class="alignleft">
				<span class="title"><?php esc_html_e( 'HS Code', 'jezpress-woo-custom-fees' ); ?></span>
				<span class="input-text-wrap"><input type="text" name="jpwcf_bulk_hs_code" class="text" placeholder="<?php esc_attr_e( '— No change —', 'jezpress-woo-custom-fees' ); ?>" value="" /></span>
			</label>
		</div>
		<div class="inline-edit-group jpwcf-bulk-edit">
			<label class="alignleft">
				<span class="title"><?php esc_html_e( 'Country of Origin', 'jezpress-woo-custom-fees' ); ?></span>
				<span class="input-text-wrap">
					<select name="jpwcf_bulk_country_of_origin">
						<option value=""><?php esc_html_e( '— No change —', 'jezpress-woo-custom-fees' ); ?></option>
						<option value="_clear"><?php esc_html_e( '— Clear —', 'jezpress-woo-custom-fees' ); ?></option>
						<?php foreach ( self::countries() as $code => $name ) : ?>
							<option value="<?php echo esc_attr( (string) $code ); ?>"><?php echo esc_html( $name ); ?></option>
						<?php endforeach; ?>
					</select>
				</span>
			</label>
		</div>
		<?php
	}

	/**
	 * Save bulk edit. WooCommerce has verified the bulk-edit nonce. An empty HS
	 * code means "no change"; `_clear` clears it.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $product Product.
	 */
	public function save_bulk_edit( $product ): void {
		if ( ! $product instanceof WC_Product || ! current_user_can( 'edit_product', $product->get_id() ) ) {
			return;
		}

		$changed = false;

		// phpcs:disable WordPress.Security.NonceVerification -- Verified by WooCommerce (bulk-posts) before woocommerce_product_bulk_edit_save.
		$hs_raw = isset( $_REQUEST['jpwcf_bulk_hs_code'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['jpwcf_bulk_hs_code'] ) ) : '';
		if ( '_clear' === $hs_raw ) {
			$product->update_meta_data( self::META_HS, '' );
			$changed = true;
		} elseif ( '' !== $hs_raw ) {
			$product->update_meta_data( self::META_HS, self::clean_hs_code( $hs_raw ) );
			$changed = true;
		}

		$origin_raw = isset( $_REQUEST['jpwcf_bulk_country_of_origin'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['jpwcf_bulk_country_of_origin'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification
		if ( '_clear' === $origin_raw ) {
			$product->update_meta_data( self::META_ORIGIN, '' );
			$changed = true;
		} elseif ( '' !== $origin_raw ) {
			$origin = self::clean_country( $origin_raw );
			if ( '' !== $origin ) {
				$product->update_meta_data( self::META_ORIGIN, $origin );
				$changed = true;
			}
		}

		if ( $changed ) {
			$product->save_meta_data();
		}
	}

	/**
	 * CSV export / import column names.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $columns Columns.
	 * @return mixed
	 */
	public function export_column_names( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		$columns['jpwcf_hs_code']           = __( 'HS Code', 'jezpress-woo-custom-fees' );
		$columns['jpwcf_country_of_origin'] = __( 'Country of Origin', 'jezpress-woo-custom-fees' );
		return $columns;
	}

	/**
	 * Export the HS code column.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value   Value.
	 * @param mixed $product Product.
	 * @return mixed
	 */
	public function export_hs_code( $value, $product ) {
		return $product instanceof WC_Product ? self::read( $product->get_id(), self::META_HS, self::LEGACY_META_HS ) : $value;
	}

	/**
	 * Export the origin column (country code).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value   Value.
	 * @param mixed $product Product.
	 * @return mixed
	 */
	public function export_origin( $value, $product ) {
		return $product instanceof WC_Product ? self::read( $product->get_id(), self::META_ORIGIN, self::LEGACY_META_ORIGIN ) : $value;
	}

	/**
	 * Importer mapping options.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $options Options.
	 * @return mixed
	 */
	public function import_mapping_options( $options ) {
		return $this->export_column_names( $options );
	}

	/**
	 * Auto-map common header spellings (same list the original accepted).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $columns Header → field map.
	 * @return mixed
	 */
	public function import_default_columns( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}

		$hs = array( __( 'HS Code', 'jezpress-woo-custom-fees' ), 'HS Code', 'hs code', 'HS/Tariff Code', 'Tariff Code', 'HTS Code', 'Harmonized Code' );
		foreach ( $hs as $header ) {
			$columns[ $header ] = 'jpwcf_hs_code';
		}

		$origin = array( __( 'Country of Origin', 'jezpress-woo-custom-fees' ), 'Country of Origin', 'country of origin', 'Origin Country', 'Origin', 'Made in', 'Country of Manufacture', 'Manufacturing Country' );
		foreach ( $origin as $header ) {
			$columns[ $header ] = 'jpwcf_country_of_origin';
		}

		return $columns;
	}

	/**
	 * Apply imported values. Blank cells clear the value, as in the original.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $product Product being imported.
	 * @param mixed $data    Row data.
	 * @return mixed
	 */
	public function import_product( $product, $data ) {
		if ( ! $product instanceof WC_Product || ! is_array( $data ) ) {
			return $product;
		}

		if ( array_key_exists( 'jpwcf_hs_code', $data ) ) {
			$product->update_meta_data( self::META_HS, self::clean_hs_code( $data['jpwcf_hs_code'] ) );
		}

		if ( array_key_exists( 'jpwcf_country_of_origin', $data ) ) {
			$raw = is_scalar( $data['jpwcf_country_of_origin'] ) ? trim( (string) $data['jpwcf_country_of_origin'] ) : '';
			if ( '' === $raw ) {
				$product->update_meta_data( self::META_ORIGIN, '' );
			} else {
				$code = self::country_to_code( $raw );
				if ( '' !== $code ) {
					$product->update_meta_data( self::META_ORIGIN, $code );
				}
			}
		}

		return $product;
	}

	/**
	 * Country code from a code, a WooCommerce country name or a common alias.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value Raw value.
	 * @return string Code, or '' when unknown.
	 */
	public static function country_to_code( string $value ): string {
		$value     = trim( $value );
		$countries = self::countries();
		$upper     = strtoupper( $value );

		if ( 2 === strlen( $upper ) && isset( $countries[ $upper ] ) ) {
			return $upper;
		}

		foreach ( $countries as $code => $name ) {
			if ( 0 === strcasecmp( html_entity_decode( (string) $name ), $value ) ) {
				return (string) $code;
			}
		}

		$aliases = array(
			'USA'                        => 'US',
			'U.S.A.'                     => 'US',
			'U.S.'                       => 'US',
			'UNITED STATES OF AMERICA'   => 'US',
			'AMERICA'                    => 'US',
			'UK'                         => 'GB',
			'U.K.'                       => 'GB',
			'UNITED KINGDOM'             => 'GB',
			'GREAT BRITAIN'              => 'GB',
			'ENGLAND'                    => 'GB',
			'BRITAIN'                    => 'GB',
			'PRC'                        => 'CN',
			'P.R.C.'                     => 'CN',
			"PEOPLE'S REPUBLIC OF CHINA" => 'CN',
			'MAINLAND CHINA'             => 'CN',
			'NEDERLAND'                  => 'NL',
			'HOLLAND'                    => 'NL',
			'DEUTSCHLAND'                => 'DE',
			'NIPPON'                     => 'JP',
			'ROK'                        => 'KR',
			'REPUBLIC OF KOREA'          => 'KR',
			'SOUTH KOREA'                => 'KR',
			'CZECH REPUBLIC'             => 'CZ',
			'CZECHIA'                    => 'CZ',
			'UAE'                        => 'AE',
			'U.A.E.'                     => 'AE',
			'UNITED ARAB EMIRATES'       => 'AE',
		);

		if ( isset( $aliases[ $upper ] ) && isset( $countries[ $aliases[ $upper ] ] ) ) {
			return $aliases[ $upper ];
		}

		// Last resort, as in the original: a close (> 70%) partial name match.
		$needle = strtolower( $value );
		foreach ( $countries as $code => $name ) {
			$name = strtolower( html_entity_decode( (string) $name ) );
			if ( '' !== $needle && ( false !== strpos( $name, $needle ) || false !== strpos( $needle, $name ) ) ) {
				similar_text( $name, $needle, $percent );
				if ( $percent > 70 ) {
					return (string) $code;
				}
			}
		}

		return '';
	}
}
