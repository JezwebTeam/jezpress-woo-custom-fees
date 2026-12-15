<?php
/**
 * Settings and rule storage
 *
 * Owns the two options the plugin stores - `jpwcf_settings` (global settings)
 * and `jpwcf_rules` (the fee rules) - their defaults, their allowlists and the
 * sanitisers every write goes through. Both sanitisers are hooked on
 * `sanitize_option_<name>`, so a save from the rule editor, a preset, the legacy
 * import or WP-CLI all land in the same normalised shape.
 *
 * Both sanitisers are idempotent: WordPress runs sanitize_option twice on a save
 * from options.php, and the import writes already-sanitised data back through it.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings class
 *
 * @since 1.0.0
 */
final class JPWCF_Settings {

	/**
	 * Global settings option.
	 *
	 * @var string
	 */
	public const OPTION = 'jpwcf_settings';

	/**
	 * Rules option.
	 *
	 * @var string
	 */
	public const RULES_OPTION = 'jpwcf_rules';

	/**
	 * Default global settings. Read values are always merged over these, so a
	 * missing row or a row from an older version never switches anything off.
	 *
	 * @var array<string, string|float>
	 */
	public const DEFAULT_SETTINGS = array(
		'default_origin'        => 'store',
		'custom_default_origin' => '',
		'use_original_price'    => 'no',
		'valuation_method'      => 'fob',
		'insurance_method'      => 'disabled',
		'insurance_percentage'  => 2.0,
	);

	/**
	 * Allowed `default_origin` values.
	 *
	 * @var array<int, string>
	 */
	public const DEFAULT_ORIGINS = array( 'store', 'none', 'custom' );

	/**
	 * Allowed global valuation methods.
	 *
	 * @var array<int, string>
	 */
	public const VALUATION_METHODS = array( 'fob', 'cif', 'cif_insurance' );

	/**
	 * Allowed per-rule valuation methods.
	 *
	 * @var array<int, string>
	 */
	public const RULE_VALUATION_METHODS = array( 'inherit', 'fob', 'cif', 'cif_insurance' );

	/**
	 * Allowed insurance methods.
	 *
	 * @var array<int, string>
	 */
	public const INSURANCE_METHODS = array( 'disabled', 'percentage' );

	/**
	 * Allowed rule fee types.
	 *
	 * @var array<int, string>
	 */
	public const RULE_TYPES = array( 'percentage', 'flat' );

	/**
	 * Allowed product match types.
	 *
	 * @var array<int, string>
	 */
	public const MATCH_TYPES = array( 'all', 'category', 'hs_code', 'combined' );

	/**
	 * Allowed stacking modes.
	 *
	 * @var array<int, string>
	 */
	public const STACKING_MODES = array( 'add', 'override', 'exclusive' );

	/**
	 * The most rules one store may keep. Far above any real configuration (the
	 * largest preset has under 50); it only bounds a crafted request.
	 *
	 * @var int
	 */
	public const MAX_RULES = 1000;

	/**
	 * Request-level cache of the merged settings.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $settings_cache = null;

	/**
	 * Request-only settings and/or rules while an import is incomplete (a null
	 * part reads the stored value).
	 *
	 * @var array{settings: array<string, mixed>|null, rules: array<int, array<string, mixed>>|null}|null
	 */
	private static ?array $snapshot = null;

	/**
	 * Register the option sanitisers and cache resets.
	 *
	 * Called on plugin load (and from the activation path) - before any write.
	 *
	 * @since 1.0.0
	 */
	public static function register(): void {
		if ( has_filter( 'sanitize_option_' . self::OPTION, array( self::class, 'sanitize_settings' ) ) ) {
			return;
		}

		// One argument only: sanitize_option passes the option name second, and
		// these callbacks must never be given anything but the value.
		add_filter( 'sanitize_option_' . self::OPTION, array( self::class, 'sanitize_settings' ), 10, 1 );
		add_filter( 'sanitize_option_' . self::RULES_OPTION, array( self::class, 'sanitize_rules' ), 10, 1 );

		add_action( 'update_option_' . self::OPTION, array( self::class, 'flush_cache' ), 10, 0 );
		add_action( 'add_option_' . self::OPTION, array( self::class, 'flush_cache' ), 10, 0 );
	}

	/**
	 * Drop the request cache.
	 *
	 * @since 1.0.0
	 */
	public static function flush_cache(): void {
		self::$settings_cache = null;
	}

	/**
	 * For this request only, read these settings and/or rules instead of the
	 * stored ones (an import from the old plugin is not complete yet; see
	 * JPWCF_Migration::run_pending()). Null keeps the stored part. Nothing is
	 * written.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed>|null             $settings Unsanitised settings.
	 * @param array<int, array<string, mixed>>|null $rules    Normalised rules.
	 */
	public static function use_snapshot( ?array $settings, ?array $rules ): void {
		self::$snapshot = array(
			'settings' => null === $settings ? null : self::sanitize_settings( $settings ),
			'rules'    => null === $rules ? null : array_values( array_filter( $rules, 'is_array' ) ),
		);
	}

	/**
	 * Global settings, merged over the defaults.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		if ( null !== ( self::$snapshot['settings'] ?? null ) ) {
			return self::$snapshot['settings'];
		}

		if ( null === self::$settings_cache ) {
			$stored               = get_option( self::OPTION, array() );
			self::$settings_cache = self::sanitize_settings( is_array( $stored ) ? $stored : array() );
		}

		return self::$settings_cache;
	}

	/**
	 * One global setting.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function value( string $key ) {
		$settings = self::get();
		return $settings[ $key ] ?? ( self::DEFAULT_SETTINGS[ $key ] ?? null );
	}

	/**
	 * The stored rules.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_rules(): array {
		if ( null !== ( self::$snapshot['rules'] ?? null ) ) {
			return self::$snapshot['rules'];
		}

		$rules = get_option( self::RULES_OPTION, array() );
		return is_array( $rules ) ? array_values( array_filter( $rules, 'is_array' ) ) : array();
	}

	/**
	 * Save the rules (sanitised by the option filter) and refresh derived state.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, mixed> $rules Rules.
	 */
	public static function save_rules( array $rules ): void {
		update_option( self::RULES_OPTION, $rules );
		self::after_rules_changed();
	}

	/**
	 * Re-derive everything that depends on the saved rules.
	 *
	 * @since 1.0.0
	 */
	public static function after_rules_changed(): void {
		JPWCF_Calculator::refresh_cycle_notice( self::get_rules() );

		// A cached cart total would keep the old fee until the next recalculation.
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'cart_totals', null );
		}
	}

	/**
	 * The store's base country code.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function store_country(): string {
		$base  = (string) get_option( 'woocommerce_default_country', '' );
		$parts = explode( ':', $base );
		return strtoupper( (string) $parts[0] );
	}

	/**
	 * The origin used for a product that has none of its own, or '' for none.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function default_origin_country(): string {
		$mode = (string) self::value( 'default_origin' );

		if ( 'store' === $mode ) {
			return self::store_country();
		}

		if ( 'custom' === $mode ) {
			return (string) self::value( 'custom_default_origin' );
		}

		return '';
	}

	/**
	 * Sanitise the global settings. Idempotent; merges over the defaults so an
	 * absent key keeps its default instead of switching off.
	 *
	 * Untyped parameter on purpose: this is a filter callback (strict_types).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $input Raw value.
	 * @return array<string, mixed>
	 */
	public static function sanitize_settings( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$out   = self::DEFAULT_SETTINGS;

		$origin = isset( $input['default_origin'] ) ? (string) $input['default_origin'] : '';
		if ( in_array( $origin, self::DEFAULT_ORIGINS, true ) ) {
			$out['default_origin'] = $origin;
		}

		$custom                       = isset( $input['custom_default_origin'] ) ? strtoupper( trim( (string) $input['custom_default_origin'] ) ) : '';
		$out['custom_default_origin'] = self::known_country( $custom ) ? $custom : '';

		// A custom origin with no country is the same as no default.
		if ( 'custom' === $out['default_origin'] && '' === $out['custom_default_origin'] ) {
			$out['default_origin'] = 'none';
		}

		$out['use_original_price'] = ( isset( $input['use_original_price'] ) && 'yes' === $input['use_original_price'] ) ? 'yes' : 'no';

		$method = isset( $input['valuation_method'] ) ? (string) $input['valuation_method'] : '';
		if ( in_array( $method, self::VALUATION_METHODS, true ) ) {
			$out['valuation_method'] = $method;
		}

		$insurance = isset( $input['insurance_method'] ) ? (string) $input['insurance_method'] : '';
		if ( in_array( $insurance, self::INSURANCE_METHODS, true ) ) {
			$out['insurance_method'] = $insurance;
		}

		if ( isset( $input['insurance_percentage'] ) && is_numeric( $input['insurance_percentage'] ) ) {
			$out['insurance_percentage'] = self::clamp_float( (float) $input['insurance_percentage'], 0.0, 100.0 );
		}

		return $out;
	}

	/**
	 * Sanitise a full rule list. Idempotent.
	 *
	 * Drops anything that is not a well-formed rule, gives every rule a unique
	 * `rule_id`, and prunes `base_includes` to ids that exist (never itself).
	 *
	 * Untyped parameter on purpose: this is a filter callback (strict_types).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $input Raw rules: an array, or a JSON string of one.
	 * @return array<int, array<string, mixed>>
	 */
	public static function sanitize_rules( $input ): array {
		if ( is_string( $input ) ) {
			$input = json_decode( $input, true );
		}
		if ( ! is_array( $input ) ) {
			return array();
		}

		$tax_classes = self::tax_class_slugs();
		$rules       = array();
		$seen_ids    = array();

		foreach ( $input as $raw ) {
			if ( count( $rules ) >= self::MAX_RULES ) {
				break;
			}
			if ( ! is_array( $raw ) || empty( $raw ) ) {
				continue;
			}

			$rule = self::normalize_rule( $raw, $tax_classes );
			if ( null === $rule ) {
				continue;
			}

			// Unique ids: a duplicate (two rules pasted from the same preset) gets
			// a fresh id rather than silently shadowing the first in the calculator.
			if ( isset( $seen_ids[ $rule['rule_id'] ] ) ) {
				$rule['rule_id'] = self::new_rule_id();
			}
			$seen_ids[ $rule['rule_id'] ] = true;

			$rules[] = $rule;
		}

		// A dependency on a rule that does not exist is dropped (it could never
		// match). A dependency on itself is kept: the calculator treats it as a
		// cycle and falls back to the rule's own base, as the original did, so an
		// imported self-reference charges what it charged there. The editor never
		// offers a rule as its own dependency, so it cannot add one.
		foreach ( $rules as $i => $rule ) {
			$deps = array();
			foreach ( $rule['base_includes'] as $dep ) {
				if ( isset( $seen_ids[ $dep ] ) ) {
					$deps[] = $dep;
				}
			}
			$rules[ $i ]['base_includes'] = array_values( array_unique( $deps ) );
		}

		return $rules;
	}

	/**
	 * Normalise one rule into the canonical shape, or null to drop it.
	 *
	 * Legacy rules (Customs Fees for WooCommerce) carry the destination in
	 * `country` and the origin in `origin_country`. They are folded with the
	 * original plugin's own precedence: a present `from_country` wins even when it
	 * is empty, exactly as its `$rule['from_country'] ?? $rule['origin_country']`.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $raw         Raw rule.
	 * @param array<int, string>   $tax_classes Valid tax class slugs.
	 * @return array<string, mixed>|null
	 */
	public static function normalize_rule( array $raw, array $tax_classes ): ?array {
		$from = self::country_code( $raw['from_country'] ?? $raw['origin_country'] ?? '' );
		$to   = self::country_code( $raw['to_country'] ?? $raw['country'] ?? '' );

		// A malformed country must not widen into "any country".
		if ( null === $from || null === $to ) {
			return null;
		}

		// A rule without a type charged nothing in the original: drop it rather
		// than guess "percentage".
		$type = isset( $raw['type'] ) && is_scalar( $raw['type'] ) ? (string) $raw['type'] : '';
		if ( ! in_array( $type, self::RULE_TYPES, true ) ) {
			return null;
		}

		// An unknown match type never matched in the original; dropping the rule
		// keeps it from widening into "all products".
		$match_type = isset( $raw['match_type'] ) && '' !== $raw['match_type'] ? (string) $raw['match_type'] : 'all';
		if ( ! in_array( $match_type, self::MATCH_TYPES, true ) ) {
			return null;
		}

		$stacking = isset( $raw['stacking_mode'] ) ? (string) $raw['stacking_mode'] : 'add';
		if ( ! in_array( $stacking, self::STACKING_MODES, true ) ) {
			$stacking = 'add';
		}

		$valuation = isset( $raw['valuation_method'] ) ? (string) $raw['valuation_method'] : 'inherit';
		if ( ! in_array( $valuation, self::RULE_VALUATION_METHODS, true ) ) {
			$valuation = 'inherit';
		}

		$tax_class = isset( $raw['tax_class'] ) ? sanitize_title( (string) $raw['tax_class'] ) : '';
		if ( '' !== $tax_class && ! in_array( $tax_class, $tax_classes, true ) ) {
			$tax_class = '';
		}

		$rule_id = isset( $raw['rule_id'] ) ? self::rule_id( $raw['rule_id'] ) : '';
		if ( '' === $rule_id ) {
			$rule_id = self::new_rule_id();
		}

		$rule = array(
			'rule_id'          => $rule_id,
			'label'            => self::label( $raw['label'] ?? '' ),
			'from_country'     => $from,
			'to_country'       => $to,
			'match_type'       => $match_type,
			'category_ids'     => self::category_ids( $raw['category_ids'] ?? array() ),
			'hs_code_pattern'  => self::hs_pattern( $raw['hs_code_pattern'] ?? '' ),
			'type'             => $type,
			'rate'             => self::clamp_float( self::to_float( $raw['rate'] ?? 0 ), 0.0, 1000.0 ),
			'amount'           => self::clamp_float( self::to_float( $raw['amount'] ?? 0 ), 0.0, 1000000000000.0 ),
			'taxable'          => isset( $raw['taxable'] ) ? wp_validate_boolean( $raw['taxable'] ) : null,
			'tax_class'        => $tax_class,
			'priority'         => min( 9999, absint( $raw['priority'] ?? 0 ) ),
			'stacking_mode'    => $stacking,
			'valuation_method' => $valuation,
			'base_includes'    => self::id_list( $raw['base_includes'] ?? array() ),
		);

		// A rule stored without `taxable` (written by code, never saved in the
		// original's editor) stays without it, so the fee_taxable_default filter
		// decides at calculation time as it did in the original. The editor's
		// save sets it (JPWCF_WC_Settings::save()), as the original's save did.
		if ( null === $rule['taxable'] ) {
			unset( $rule['taxable'] );
		}

		// The original's raw `country` / `origin_country` fields, kept only so the
		// cfwc_* filters still receive them (JPWCF_Calculator::filter_rule()).
		// Never read for matching: from_country / to_country above decide that.
		$legacy_fields = array();
		$sources       = array( isset( $raw['legacy_fields'] ) && is_array( $raw['legacy_fields'] ) ? $raw['legacy_fields'] : array(), $raw );
		foreach ( $sources as $source ) {
			foreach ( array( 'country', 'origin_country' ) as $key ) {
				if ( isset( $source[ $key ] ) && is_scalar( $source[ $key ] ) ) {
					$code                  = strtoupper( trim( (string) $source[ $key ] ) );
					$legacy_fields[ $key ] = 1 === preg_match( '/^[A-Z]{2}$/', $code ) ? $code : '';
				}
			}
		}
		if ( ! empty( $legacy_fields ) ) {
			$rule['legacy_fields'] = $legacy_fields;
		}

		// Tie-break score of a rule imported in a non-editor shape (see
		// JPWCF_Rule_Matcher::specificity()). Only the original's four values.
		if ( isset( $raw['legacy_spec'] ) && is_numeric( $raw['legacy_spec'] ) && in_array( (int) $raw['legacy_spec'], array( 0, 5, 10, 15 ), true ) ) {
			$rule['legacy_spec'] = (int) $raw['legacy_spec'];
		}

		// Same keep-condition as the original's save: an empty rule is noise.
		if ( '' === $rule['from_country'] && '' === $rule['to_country'] && $rule['rate'] <= 0 && $rule['amount'] <= 0 ) {
			return null;
		}

		return $rule;
	}

	/**
	 * A fresh rule id.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function new_rule_id(): string {
		return 'rule_' . wp_generate_uuid4();
	}

	/**
	 * Valid tax class slugs ('' is always valid and not listed).
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, string>
	 */
	public static function tax_class_slugs(): array {
		if ( ! class_exists( 'WC_Tax' ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'strval', WC_Tax::get_tax_class_slugs() ) ) );
	}

	/**
	 * '' (any), 'EU', or a two-letter code; null when malformed.
	 *
	 * @param mixed $value Raw value.
	 * @return string|null
	 */
	private static function country_code( $value ): ?string {
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$code = strtoupper( trim( (string) $value ) );
		if ( '' === $code || '*' === $code ) {
			return '';
		}
		if ( 'EU' === $code || self::known_country( $code ) ) {
			return $code;
		}
		return null;
	}

	/**
	 * Country names by code: WooCommerce's unfiltered list plus whatever
	 * `woocommerce_countries` adds (filtered names win). A filter that hides a
	 * country must neither delete a rule nor make the editor drop its country.
	 * Empty before WooCommerce is loaded.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	public static function country_names(): array {
		static $names = null;

		if ( null === $names ) {
			if ( ! function_exists( 'WC' ) || ! WC() || ! isset( WC()->countries ) ) {
				return array();
			}
			$file  = WC()->plugin_path() . '/i18n/countries.php';
			$base  = is_readable( $file ) ? include $file : array();
			$names = array_merge( is_array( $base ) ? $base : array(), (array) WC()->countries->get_countries() );
			asort( $names, SORT_LOCALE_STRING );
		}

		return $names;
	}

	/**
	 * Is this a WooCommerce country code (see country_names())? Syntax only
	 * before WooCommerce is loaded.
	 *
	 * @param string $code Upper-case code.
	 * @return bool
	 */
	private static function known_country( string $code ): bool {
		if ( ! preg_match( '/^[A-Z]{2}$/', $code ) ) {
			return false;
		}

		$names = self::country_names();
		return empty( $names ) || isset( $names[ $code ] );
	}

	/**
	 * A rule id: letters, digits, `_` and `-`, at most 64 characters.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function rule_id( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$id = (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $value );
		return substr( $id, 0, 64 );
	}

	/**
	 * A list of rule ids.
	 *
	 * @param mixed $value Raw value.
	 * @return array<int, string>
	 */
	private static function id_list( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$ids = array();
		foreach ( $value as $item ) {
			$id = self::rule_id( $item );
			if ( '' !== $id ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Product category ids. Accepts the JSON-string form older data used.
	 *
	 * @param mixed $value Raw value.
	 * @return array<int, int>
	 */
	private static function category_ids( $value ): array {
		if ( is_string( $value ) && '' !== $value ) {
			$decoded = json_decode( $value, true );
			$value   = is_array( $decoded ) ? $decoded : explode( ',', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$ids = array();
		foreach ( $value as $item ) {
			if ( is_numeric( $item ) && (int) $item > 0 ) {
				$ids[] = (int) $item;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * A fee label: plain text, at most 200 characters.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function label( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		return mb_substr( sanitize_text_field( (string) $value ), 0, 200 );
	}

	/**
	 * An HS code pattern, kept as the original kept it (sanitize_text_field,
	 * capped at 500 characters): the matcher quotes every comma-separated piece.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function hs_pattern( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		// Kept as the original kept it (sanitize_text_field), so a pattern such as
		// 6109-10 still matches: the matcher quotes every piece.
		return substr( trim( sanitize_text_field( (string) $value ) ), 0, 500 );
	}

	/**
	 * A finite float from a scalar.
	 *
	 * @param mixed $value Raw value.
	 * @return float
	 */
	private static function to_float( $value ): float {
		if ( ! is_numeric( $value ) ) {
			return 0.0;
		}
		$float = (float) $value;
		return is_finite( $float ) ? $float : 0.0;
	}

	/**
	 * Clamp a float.
	 *
	 * @param float $value Value.
	 * @param float $min   Minimum.
	 * @param float $max   Maximum.
	 * @return float
	 */
	private static function clamp_float( float $value, float $min, float $max ): float {
		return max( $min, min( $max, $value ) );
	}
}
