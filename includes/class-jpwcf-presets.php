<?php
/**
 * Rule presets
 *
 * Ready-made rule sets for common trade routes, loadable from the rule editor
 * ("Quick Start with Presets"). The preset data is carried over unchanged from
 * Customs Fees for WooCommerce 1.3.5 (GPL-2.0+), so the presets a merchant knows
 * produce the same rules. Rates are representative, not exact HTS duties.
 *
 * Applying a preset never writes the option: it returns the merged rule list
 * to the editor, and the merchant saves it with "Save changes".
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Presets class
 *
 * @since 1.0.0
 */
final class JPWCF_Presets {

	/**
	 * Request cache.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static ?array $presets = null;

	/**
	 * All presets: id => name, description, rules.
	 *
	 * Built on demand (the strings are translated, so never before `init`).
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		if ( null !== self::$presets ) {
			return self::$presets;
		}

		// phpcs:disable -- Preset data carried over verbatim from the original plugin.
		$presets = array(
			'us_general'               => array(
				'name'        => __( 'US General Import (10%)', 'jezpress-woo-custom-fees' ),
				'description' => __( '⚠️ BASIC RULE: Only for general US imports. For China→US, use the China preset instead. This rule may stack with country-specific rules unless set to "Exclusive".', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country'  => '',  // Any origin.
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 10,
						'amount'        => 0,
						'priority'      => 5,  // Low priority - general fallback.
						'stacking_mode' => 'add',  // Will stack with other rules!
						'label'         => __( 'US Tariff (General)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
						'tax_class'     => '',
					),
				),
			),

			'china_to_us'              => array(
				'name'        => __( 'China to US Import Tariffs (2026)', 'jezpress-woo-custom-fees' ),
				'description' => __( '⚠️ COMPLETE PRESET: Clear existing rules before applying! Applies representative China→US tariffs for the durable regime after the IEEPA tariffs were struck down in February 2026 (MFN base + Section 301, plus Section 232 where applicable). Rates are per-category representatives, not exact HTS duties. Excludes the temporary Section 122 import surcharge in effect through 24 July 2026. Confirm exact duties for your products.', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					// Apparel/Clothing - ~24% (MFN base ~16.5% + Section 301 List 4A 7.5%).
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '61*,62*',  // Apparel & Clothing.
						'type'            => 'percentage',
						'rate'            => 24,  // MFN base plus Section 301 List 4A.
						'priority'        => 30,
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Apparel (Section 301)', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// Electronics - 0% to 50% (some exemptions apply).
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '85*',  // Electronics & Electrical Equipment.
						'type'            => 'percentage',
						'rate'            => 25,  // Average electronics rate.
						'priority'        => 25,
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Electronics (Section 301)', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// Solar Cells/Equipment & Semiconductors - 50%.
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '8541*,8542*',  // Solar/Semiconductors.
						'type'            => 'percentage',
						'rate'            => 50,  // Higher rate effective Sept 2024.
						'priority'        => 35,  // Higher priority for specific codes.
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Solar/Semiconductors (50%)', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// Electric Vehicles - 102.5% (MFN 2.5% + Section 301 100%).
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '8703.80*',  // Electric vehicles.
						'type'            => 'percentage',
						'rate'            => 102.5,  // MFN 2.5% + Section 301 100%. Excludes Section 232 auto 25% (a complete vehicle would total 127.5%).
						'priority'        => 40,  // Highest priority.
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Electric Vehicles (Section 301)', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// Auto Parts - ~52.5% (MFN 2.5% + Section 301 25% + Section 232 auto-parts 25%).
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '8708*',  // Auto parts.
						'type'            => 'percentage',
						'rate'            => 52.5,  // Section 301 plus Section 232 auto-parts.
						'priority'        => 25,
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Auto Parts (Section 301 + 232)', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// Steel Products - ~78% high-end for PRIMARY steel (Annex I-A, Section 232 50%): MFN ~3% + Section 301 25% + Section 232 50%.
					// Most finished Chapter 73 articles are Annex I-B derivatives at Section 232 25% (~53% total). Kept high as a conservative representative.
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '72*,73*',  // Steel & Iron Products.
						'type'            => 'percentage',
						'rate'            => 78,  // Primary metal (Annex I-A) high-end; finished Annex I-B derivatives are ~53%.
						'priority'        => 25,
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Steel (Section 301 + 232)', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// Aluminum Products - ~78% high-end for PRIMARY aluminum (Annex I-A, Section 232 50%): MFN ~3% + Section 301 25% + Section 232 50%.
					// Most finished aluminum articles are Annex I-B derivatives at Section 232 25% (~53% total). Kept high as a conservative representative.
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '76*',  // Aluminum Products.
						'type'            => 'percentage',
						'rate'            => 78,  // Primary metal (Annex I-A) high-end; finished Annex I-B derivatives are ~53%.
						'priority'        => 25,
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Aluminum (Section 301 + 232)', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// Batteries (Non-lithium and Lithium) - ~28% (MFN ~3.4% + Section 301 25%).
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '8506*,8507*',  // Batteries.
						'type'            => 'percentage',
						'rate'            => 28,  // MFN plus Section 301 (lithium at 25% from Jan 2026).
						'priority'        => 25,
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Batteries (Section 301)', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// Medical Devices - Syringes/Needles 100% (Section 301).
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '9018.31*,9018.32*',  // Syringes and needles.
						'type'            => 'percentage',
						'rate'            => 100,  // Section 301 100% finalized Sept 27, 2024.
						'priority'        => 30,
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Medical Syringes/Needles (100%)', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// Consumer Appliances (steel derivatives) - ~51.5% (MFN ~1.5% + Section 301 25% + Section 232 25%).
					// 8418/8450/8451 are listed in Annex I-B (Section 232 25% on full customs value since 6 Apr 2026), NOT the 50% Annex I-A tier.
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '8418*,8450*,8451*',  // Refrigerators, washers, dryers (Section 232 Annex I-B derivatives).
						'type'            => 'percentage',
						'rate'            => 51.5,  // MFN ~1.5% + Section 301 25% + Section 232 25% (Annex I-B, full customs value since 6 Apr 2026).
						'priority'        => 30,
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Appliances (Section 301 + 232)', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// Industrial Machinery - ~28% (MFN ~1.5% + Section 301 25%) for the non-derivative subset.
					// Note: some 8419 codes (e.g. 8419.50 heat exchangers, 8419.90.10 water-heater parts) ARE in Annex I-B at Section 232 25%, so those run ~51%.
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '8419*',  // Machinery for temperature-change treatment of materials.
						'type'            => 'percentage',
						'rate'            => 28,  // MFN + Section 301 (representative; some 8419 subheadings carry Section 232 25%).
						'priority'        => 25,
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Industrial Machinery (Section 301)', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// Footwear - ~27% (MFN varies widely by material ~20% + Section 301 List 4A 7.5%).
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '64*',  // Footwear.
						'type'            => 'percentage',
						'rate'            => 27,  // MFN plus Section 301 List 4A (highly material-dependent).
						'priority'        => 20,
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Footwear (Section 301)', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// Leather goods and bags - ~35% (MFN ~10% + Section 301 List 3 25%; textile bags skew higher).
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '4202*',  // Trunks, bags, cases, wallets, etc.
						'type'            => 'percentage',
						'rate'            => 35,  // MFN plus Section 301 List 3.
						'priority'        => 25,
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Leather Goods & Bags', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// Toys and Games - 7.5% to 25%.
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '95*',  // Toys and games.
						'type'            => 'percentage',
						'rate'            => 7.5,  // Varies by specific product.
						'priority'        => 20,
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Toys & Games', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// Chemical Products - ~28% (MFN ~3% + Section 301 List 3 25%).
					array(
						'from_country'    => 'CN',
						'to_country'      => 'US',
						'match_type'      => 'hs_code',
						'hs_code_pattern' => '28*,29*,38*',  // Various chemicals.
						'type'            => 'percentage',
						'rate'            => 28,  // MFN plus Section 301 List 3.
						'priority'        => 25,
						'stacking_mode'   => 'exclusive',
						'label'           => __( 'China Chemical Products (Section 301)', 'jezpress-woo-custom-fees' ),
						'taxable'         => true,
						'tax_class'       => '',
					),
					// General baseline (MFN-only floor) - ~3% (fallback for unspecified products).
					// Most China-origin goods also carry Section 301 (+7.5% List 4A to +25% List 3), so actual duty is usually higher.
					array(
						'from_country'  => 'CN',
						'to_country'    => 'US',
						'match_type'    => 'all',  // Fallback for other products.
						'type'          => 'percentage',
						'rate'          => 3,  // Trade-weighted Column-1 MFN average (excludes Section 301).
						'priority'      => 5,  // Lowest priority (fallback).
						'stacking_mode' => 'exclusive',  // Prevents stacking confusion.
						'label'         => __( 'China General Import (MFN)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
						'tax_class'     => '',
					),
				),
			),

			// US Reciprocal Tariffs - Major Trading Partners.
			'us_india_tariff'          => array(
				'name'        => __( 'India to US (25%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from India - 25%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'IN',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 25,
						'amount'       => 0,
						'label'        => __( 'US Tariff (India)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),

			// EU-US Trade Agreement (August 2025) - All 27 EU Member States.
			'eu_all_to_us'             => array(
				'name'        => __( 'EU to US Import Tariffs (2025 Agreement)', 'jezpress-woo-custom-fees' ),
				'description' => __( '⚠️ COMPLETE EU PRESET: 15% tariff on all 27 EU member states per Aug 2025 trade agreement. Special handling for cars, semiconductors, pharmaceuticals. Aircraft parts and generic pharma exempt.', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					// Germany.
					array(
						'from_country'  => 'DE',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Germany)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// France.
					array(
						'from_country'  => 'FR',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (France)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Italy.
					array(
						'from_country'  => 'IT',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Italy)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Spain.
					array(
						'from_country'  => 'ES',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Spain)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Netherlands.
					array(
						'from_country'  => 'NL',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Netherlands)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Belgium.
					array(
						'from_country'  => 'BE',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Belgium)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Poland.
					array(
						'from_country'  => 'PL',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Poland)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Austria.
					array(
						'from_country'  => 'AT',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Austria)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Sweden.
					array(
						'from_country'  => 'SE',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Sweden)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Denmark.
					array(
						'from_country'  => 'DK',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Denmark)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Finland.
					array(
						'from_country'  => 'FI',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Finland)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Ireland.
					array(
						'from_country'  => 'IE',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Ireland)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Portugal.
					array(
						'from_country'  => 'PT',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Portugal)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Greece.
					array(
						'from_country'  => 'GR',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Greece)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Czech Republic.
					array(
						'from_country'  => 'CZ',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Czech Rep.)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Hungary.
					array(
						'from_country'  => 'HU',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Hungary)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Romania.
					array(
						'from_country'  => 'RO',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Romania)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Bulgaria.
					array(
						'from_country'  => 'BG',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Bulgaria)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Slovakia.
					array(
						'from_country'  => 'SK',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Slovakia)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Croatia.
					array(
						'from_country'  => 'HR',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Croatia)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Slovenia.
					array(
						'from_country'  => 'SI',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Slovenia)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Lithuania.
					array(
						'from_country'  => 'LT',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Lithuania)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Latvia.
					array(
						'from_country'  => 'LV',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Latvia)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Estonia.
					array(
						'from_country'  => 'EE',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Estonia)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Luxembourg.
					array(
						'from_country'  => 'LU',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Luxembourg)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Cyprus.
					array(
						'from_country'  => 'CY',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Cyprus)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
					// Malta.
					array(
						'from_country'  => 'MT',
						'to_country'    => 'US',
						'match_type'    => 'all',
						'type'          => 'percentage',
						'rate'          => 15,
						'priority'      => 10,
						'stacking_mode' => 'exclusive',
						'label'         => __( 'US-EU Tariff (Malta)', 'jezpress-woo-custom-fees' ),
						'taxable'       => true,
					),
				),
			),

			'us_uk_tariff'             => array(
				'name'        => __( 'UK to US (10%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from United Kingdom - 10%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'GB',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 10,
						'amount'       => 0,
						'label'        => __( 'US Tariff (UK)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),
			'us_japan_tariff'          => array(
				'name'        => __( 'Japan to US (15%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from Japan - 15%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'JP',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 15,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Japan)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),
			'us_brazil_tariff'         => array(
				'name'        => __( 'Brazil to US (10%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from Brazil - 10%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'BR',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 10,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Brazil)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),
			'us_switzerland_tariff'    => array(
				'name'        => __( 'Switzerland to US (39%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from Switzerland - 39%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'CH',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 39,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Switzerland)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),

			// Southeast Asian Countries.
			'us_vietnam_tariff'        => array(
				'name'        => __( 'Vietnam to US (20%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from Vietnam - 20%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'VN',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 20,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Vietnam)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),
			'us_thailand_tariff'       => array(
				'name'        => __( 'Thailand to US (19%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from Thailand - 19%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'TH',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 19,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Thailand)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),
			'us_indonesia_tariff'      => array(
				'name'        => __( 'Indonesia to US (19%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from Indonesia - 19%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'ID',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 19,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Indonesia)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),

			// South Asian Countries.
			'us_bangladesh_tariff'     => array(
				'name'        => __( 'Bangladesh to US (20%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from Bangladesh - 20%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'BD',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 20,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Bangladesh)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),
			'us_pakistan_tariff'       => array(
				'name'        => __( 'Pakistan to US (19%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from Pakistan - 19%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'PK',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 19,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Pakistan)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),

			// East Asian Countries.
			'us_south_korea_tariff'    => array(
				'name'        => __( 'South Korea to US (15%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from South Korea - 15%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'KR',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 15,
						'amount'       => 0,
						'label'        => __( 'US Tariff (South Korea)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),
			'us_taiwan_tariff'         => array(
				'name'        => __( 'Taiwan to US (20%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from Taiwan - 20%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'TW',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 20,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Taiwan)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),

			// Middle Eastern Countries.
			'us_turkey_tariff'         => array(
				'name'        => __( 'Turkey to US (15%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from Turkey - 15%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'TR',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 15,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Turkey)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),
			'us_israel_tariff'         => array(
				'name'        => __( 'Israel to US (15%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from Israel - 15%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'IL',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 15,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Israel)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),

			// African Countries.
			'us_south_africa_tariff'   => array(
				'name'        => __( 'South Africa to US (30%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from South Africa - 30%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'ZA',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 30,
						'amount'       => 0,
						'label'        => __( 'US Tariff (South Africa)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),
			'us_nigeria_tariff'        => array(
				'name'        => __( 'Nigeria to US (15%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from Nigeria - 15%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'NG',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 15,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Nigeria)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),

			// Pacific Countries.
			'us_new_zealand_tariff'    => array(
				'name'        => __( 'New Zealand to US (15%)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'US reciprocal tariff for goods from New Zealand - 15%', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'NZ',

						'to_country'   => 'US',
						'type'         => 'percentage',
						'rate'         => 15,
						'amount'       => 0,
						'label'        => __( 'US Tariff (New Zealand)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),

			'uk_vat'                   => array(
				'name'        => __( 'UK VAT & Duty', 'jezpress-woo-custom-fees' ),
				'description' => __( 'UK import VAT (20%) and duty for international shipments', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'rule_id'        => 'uk_vat_vat',
						'country'        => 'GB',
						'origin_country' => '',
						'type'           => 'percentage',
						'rate'           => 20,
						'amount'         => 0,
						'label'          => __( 'UK VAT (Import)', 'jezpress-woo-custom-fees' ),
						'taxable'        => false,
						'tax_class'      => '',
						'valuation_method' => 'cif',
						'base_includes'  => array( 'uk_vat_duty' ),
					),
					array(
						'rule_id'        => 'uk_vat_duty',
						'country'        => 'GB',
						'origin_country' => '',
						'type'           => 'percentage',
						'rate'           => 5,
						'amount'         => 0,
						'label'          => __( 'UK Duty (Import)', 'jezpress-woo-custom-fees' ),
						'taxable'        => false,
						'tax_class'      => '',
						'valuation_method' => 'cif',
						'base_includes'  => array(),
					),
				),
			),
			'canada_gst'               => array(
				'name'        => __( 'Canada GST & Duty', 'jezpress-woo-custom-fees' ),
				'description' => __( 'Canadian GST and import duties', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'rule_id'        => 'canada_gst_gst',
						'country'        => 'CA',
						'origin_country' => '',
						'type'           => 'percentage',
						'rate'           => 5,
						'amount'         => 0,
						'label'          => __( 'Canada GST (Import)', 'jezpress-woo-custom-fees' ),
						'taxable'        => false,
						'tax_class'      => '',
						'valuation_method' => 'cif',
						'base_includes'  => array( 'canada_gst_duty' ),
					),
					array(
						'rule_id'        => 'canada_gst_duty',
						'country'        => 'CA',
						'origin_country' => '',
						'type'           => 'percentage',
						'rate'           => 8,
						'amount'         => 0,
						'label'          => __( 'Canada Duty (Import)', 'jezpress-woo-custom-fees' ),
						'taxable'        => false,
						'tax_class'      => '',
						'valuation_method' => 'fob',
						'base_includes'  => array(),
					),
				),
			),

			// Multi-Country Groups.
			'us_high_tariff_countries' => array(
				'name'        => __( 'US High Tariff Countries (30%+)', 'jezpress-woo-custom-fees' ),
				'description' => __( 'Countries with 30% or higher US reciprocal tariffs', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'CH',

						'to_country'   => 'US',  // Switzerland - 39%.
						'type'         => 'percentage',
						'rate'         => 39,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Switzerland)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
					array(
						'from_country' => 'SY',

						'to_country'   => 'US',  // Syria - 41%.
						'type'         => 'percentage',
						'rate'         => 41,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Syria)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
					array(
						'from_country' => 'MM',

						'to_country'   => 'US',  // Myanmar - 40%.
						'type'         => 'percentage',
						'rate'         => 40,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Myanmar)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
					array(
						'from_country' => 'LA',

						'to_country'   => 'US',  // Laos - 40%.
						'type'         => 'percentage',
						'rate'         => 40,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Laos)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
					array(
						'from_country' => 'IQ',

						'to_country'   => 'US',  // Iraq - 35%.
						'type'         => 'percentage',
						'rate'         => 35,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Iraq)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
					array(
						'from_country' => 'RS',

						'to_country'   => 'US',  // Serbia - 35%.
						'type'         => 'percentage',
						'rate'         => 35,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Serbia)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
					array(
						'from_country' => 'DZ',

						'to_country'   => 'US',  // Algeria - 30%.
						'type'         => 'percentage',
						'rate'         => 30,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Algeria)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
					array(
						'from_country' => 'BA',

						'to_country'   => 'US',  // Bosnia and Herzegovina - 30%.
						'type'         => 'percentage',
						'rate'         => 30,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Bosnia)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
					array(
						'from_country' => 'LY',

						'to_country'   => 'US',  // Libya - 30%.
						'type'         => 'percentage',
						'rate'         => 30,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Libya)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),

			'us_southeast_asia_all'    => array(
				'name'        => __( 'US-Southeast Asia All Countries', 'jezpress-woo-custom-fees' ),
				'description' => __( 'All Southeast Asian countries with US reciprocal tariffs', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'from_country' => 'VN',

						'to_country'   => 'US',  // Vietnam - 20%.
						'type'         => 'percentage',
						'rate'         => 20,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Vietnam)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
					array(
						'from_country' => 'TH',

						'to_country'   => 'US',  // Thailand - 19%.
						'type'         => 'percentage',
						'rate'         => 19,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Thailand)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
					array(
						'from_country' => 'MY',

						'to_country'   => 'US',  // Malaysia - 19%.
						'type'         => 'percentage',
						'rate'         => 19,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Malaysia)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
					array(
						'from_country' => 'ID',

						'to_country'   => 'US',  // Indonesia - 19%.
						'type'         => 'percentage',
						'rate'         => 19,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Indonesia)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
					array(
						'from_country' => 'PH',

						'to_country'   => 'US',  // Philippines - 19%.
						'type'         => 'percentage',
						'rate'         => 19,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Philippines)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
					array(
						'from_country' => 'KH',

						'to_country'   => 'US',  // Cambodia - 19%.
						'type'         => 'percentage',
						'rate'         => 19,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Cambodia)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
					array(
						'from_country' => 'BN',

						'to_country'   => 'US',  // Brunei - 25%.
						'type'         => 'percentage',
						'rate'         => 25,
						'amount'       => 0,
						'label'        => __( 'US Tariff (Brunei)', 'jezpress-woo-custom-fees' ),
						'taxable'      => true,
						'tax_class'    => '',
					),
				),
			),

			'australia_gst'            => array(
				'name'        => __( 'Australia GST & Duty', 'jezpress-woo-custom-fees' ),
				'description' => __( 'Australian GST (10%) and duty on imported goods', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'rule_id'        => 'aus_gst',
						'country'        => 'AU',
						'origin_country' => '',
						'type'           => 'percentage',
						'rate'           => 10,
						'amount'         => 0,
						'label'          => __( 'Australia GST (Import)', 'jezpress-woo-custom-fees' ),
						'taxable'        => false,
						'tax_class'      => '',
						'valuation_method' => 'cif',
						'base_includes'  => array( 'aus_duty' ),
					),
					array(
						'rule_id'        => 'aus_duty',
						'country'        => 'AU',
						'origin_country' => '',
						'type'           => 'percentage',
						'rate'           => 5,
						'amount'         => 0,
						'label'          => __( 'Australia Duty (Import)', 'jezpress-woo-custom-fees' ),
						'taxable'        => false,
						'tax_class'      => '',
						'valuation_method' => 'fob',
						'base_includes'  => array(),
					),
				),
			),
			'new_zealand_gst'          => array(
				'name'        => __( 'New Zealand GST & Duty', 'jezpress-woo-custom-fees' ),
				'description' => __( 'New Zealand GST (15%) and duty on imported goods', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'rule_id'        => 'nz_gst',
						'country'        => 'NZ',
						'origin_country' => '',
						'type'           => 'percentage',
						'rate'           => 15,
						'amount'         => 0,
						'label'          => __( 'New Zealand GST (Import)', 'jezpress-woo-custom-fees' ),
						'taxable'        => false,
						'tax_class'      => '',
						'valuation_method' => 'cif',
						'base_includes'  => array( 'nz_duty' ),
					),
					array(
						'rule_id'        => 'nz_duty',
						'country'        => 'NZ',
						'origin_country' => '',
						'type'           => 'percentage',
						'rate'           => 5,
						'amount'         => 0,
						'label'          => __( 'New Zealand Duty (Import)', 'jezpress-woo-custom-fees' ),
						'taxable'        => false,
						'tax_class'      => '',
						'valuation_method' => 'fob',
						'base_includes'  => array(),
					),
				),
			),
			'eu_vat'                   => array(
				'name'        => __( 'EU VAT & Duty', 'jezpress-woo-custom-fees' ),
				'description' => __( 'EU import VAT (20%) and duty for international shipments', 'jezpress-woo-custom-fees' ),
				'rules'       => array(
					array(
						'rule_id'        => 'eu_vat_vat',
						'country'        => 'EU',
						'origin_country' => '',
						'type'           => 'percentage',
						'rate'           => 20,
						'amount'         => 0,
						'label'          => __( 'EU VAT (Import)', 'jezpress-woo-custom-fees' ),
						'taxable'        => false,
						'tax_class'      => '',
						'valuation_method' => 'cif',
						'base_includes'  => array( 'eu_vat_duty' ),
					),
					array(
						'rule_id'        => 'eu_vat_duty',
						'country'        => 'EU',
						'origin_country' => '',
						'type'           => 'percentage',
						'rate'           => 5,
						'amount'         => 0,
						'label'          => __( 'EU Duty (Import)', 'jezpress-woo-custom-fees' ),
						'taxable'        => false,
						'tax_class'      => '',
						'valuation_method' => 'cif',
						'base_includes'  => array(),
					),
				),
			),
		);
		// phpcs:enable

		/**
		 * Filter the available presets.
		 *
		 * @since 1.0.0
		 *
		 * @param array $presets Presets.
		 */
		$presets = jpwcf_apply_filters( 'presets', 'cfwc_preset_templates', $presets );

		self::$presets = is_array( $presets ) ? $presets : array();

		return self::$presets;
	}

	/**
	 * Id → name/description list for the editor's dropdown.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array{name: string, description: string}>
	 */
	public static function choices(): array {
		$choices = array();
		foreach ( self::all() as $id => $preset ) {
			if ( ! is_array( $preset ) ) {
				continue;
			}
			$choices[ (string) $id ] = array(
				'name'        => (string) ( $preset['name'] ?? $id ),
				'description' => (string) ( $preset['description'] ?? '' ),
			);
		}
		return $choices;
	}

	/**
	 * Merge a preset into a rule list.
	 *
	 * Replace mode returns the preset's rules. Append mode skips a preset rule
	 * that duplicates an existing one (same from, to and label), suffixes a
	 * colliding `rule_id`, and rewires `base_includes` to whichever id survives
	 * - the original's two-pass algorithm, so compound presets such as
	 * "Canada GST & Duty" still compound after a merge.
	 *
	 * @since 1.0.0
	 *
	 * @param string                           $preset_id Preset id.
	 * @param array<int, array<string, mixed>> $existing  Current (sanitised) rules.
	 * @param bool                             $append    Append instead of replace.
	 * @return array{rules: array<int, array<string, mixed>>, added: int, duplicates: int}|null Null for an unknown preset.
	 */
	public static function apply( string $preset_id, array $existing, bool $append ): ?array {
		$presets = self::all();
		if ( ! isset( $presets[ $preset_id ]['rules'] ) || ! is_array( $presets[ $preset_id ]['rules'] ) ) {
			return null;
		}

		$incoming = JPWCF_Settings::sanitize_rules( $presets[ $preset_id ]['rules'] );

		if ( ! $append ) {
			return array(
				'rules'      => $incoming,
				'added'      => count( $incoming ),
				'duplicates' => 0,
			);
		}

		$existing_ids = array();
		foreach ( $existing as $rule ) {
			$existing_ids[ (string) $rule['rule_id'] ] = true;
		}

		$remap        = array();
		$is_duplicate = array();

		// Pass 1: classify each incoming rule as a duplicate of an existing rule
		// (rewire dependants to the existing id) or an id collision (suffix it).
		foreach ( $incoming as $index => $rule ) {
			$id = (string) $rule['rule_id'];

			foreach ( $existing as $current ) {
				if ( $current['from_country'] === $rule['from_country'] && $current['to_country'] === $rule['to_country'] && $current['label'] === $rule['label'] ) {
					$is_duplicate[ $index ] = true;
					$remap[ $id ]           = (string) $current['rule_id'];
					break;
				}
			}

			if ( ! isset( $is_duplicate[ $index ] ) && isset( $existing_ids[ $id ] ) ) {
				$suffix    = 2;
				$candidate = $id . '_' . $suffix;
				while ( isset( $existing_ids[ $candidate ] ) || in_array( $candidate, $remap, true ) ) {
					++$suffix;
					$candidate = $id . '_' . $suffix;
				}
				$remap[ $id ] = $candidate;
			}
		}

		// Pass 2: apply the remap and append the survivors.
		$rules      = $existing;
		$added      = 0;
		$duplicates = 0;

		foreach ( $incoming as $index => $rule ) {
			if ( isset( $is_duplicate[ $index ] ) ) {
				++$duplicates;
				continue;
			}

			$id = (string) $rule['rule_id'];
			if ( isset( $remap[ $id ] ) ) {
				$rule['rule_id'] = $remap[ $id ];
			}
			$rule['base_includes'] = array_map(
				static function ( $dep ) use ( $remap ): string {
					return $remap[ (string) $dep ] ?? (string) $dep;
				},
				$rule['base_includes']
			);

			$rules[]                                   = $rule;
			$existing_ids[ (string) $rule['rule_id'] ] = true;
			++$added;
		}

		return array(
			'rules'      => JPWCF_Settings::sanitize_rules( $rules ),
			'added'      => $added,
			'duplicates' => $duplicates,
		);
	}
}
