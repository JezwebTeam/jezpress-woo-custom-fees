/**
 * JezPress Woo Custom Fees - rule editor.
 *
 * WooCommerce > Settings > Tax > Customs & Import Fees. Keeps the rule list in
 * memory, mirrors it into the hidden #jpwcf_rules field, and lets WooCommerce's
 * "Save changes" button post it. Every value is written with .text() / .val()
 * / attributes, never concatenated into HTML.
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

/* global jQuery, jpwcfRules */
( function ( $, cfg ) {
	'use strict';

	if ( ! cfg ) {
		return;
	}

	var t = cfg.i18n || {};
	var $field = $( '#jpwcf_rules' );
	var $tbody = $( '#jpwcf-rules-tbody' );
	var rules = [];
	var editing = null; // { index: number|null } while a rule row is open.
	var countryNames = {};
	var categoryNames = {};

	$.each( cfg.countries || [], function ( i, c ) {
		countryNames[ c.code ] = c.name;
	} );
	$.each( cfg.categories || [], function ( i, c ) {
		categoryNames[ c.id ] = c.name;
	} );

	try {
		rules = JSON.parse( $field.val() || '[]' );
		if ( ! Array.isArray( rules ) ) {
			rules = [];
		}
	} catch ( e ) {
		rules = [];
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                              */
	/* ------------------------------------------------------------------ */

	function el( tag, attrs, text ) {
		var $e = $( document.createElement( tag ) );
		if ( attrs ) {
			$e.attr( attrs );
		}
		if ( text !== undefined && text !== null ) {
			$e.text( String( text ) );
		}
		return $e;
	}

	function fmt( template, n ) {
		return String( template || '' ).replace( '%d', String( n ) );
	}

	function newRuleId() {
		var rand = '';
		if ( window.crypto && window.crypto.getRandomValues ) {
			var buf = new Uint32Array( 2 );
			window.crypto.getRandomValues( buf );
			rand = buf[ 0 ].toString( 36 ) + buf[ 1 ].toString( 36 );
		} else {
			rand = Math.random().toString( 36 ).slice( 2 );
		}
		return 'rule_' + Date.now().toString( 36 ) + rand;
	}

	function countryName( code ) {
		if ( code === 'EU' ) {
			return t.euCountries;
		}
		return countryNames[ code ] || code;
	}

	function sync() {
		$field.val( JSON.stringify( rules ) );
	}

	function markDirty() {
		sync();
		// WooCommerce disables "Save changes" until a field changes.
		$( '.woocommerce-save-button' ).prop( 'disabled', false ).removeAttr( 'disabled' );
		$field.trigger( 'change' );
	}

	var noticeTimer = null;
	function notice( message, type ) {
		var $box = $( '.jpwcf-inline-notice' );
		window.clearTimeout( noticeTimer );
		$box.empty()
			.removeClass( 'notice-success notice-error notice-warning notice-info' )
			.addClass( 'notice inline notice-' + ( type || 'success' ) )
			.append( el( 'p', null, message ) )
			.prop( 'hidden', false );
		noticeTimer = window.setTimeout( function () {
			$box.prop( 'hidden', true );
		}, type === 'error' ? 8000 : 5000 );
	}

	function enhance( $select, options ) {
		if ( $.fn.selectWoo ) {
			$select.selectWoo( options );
		} else if ( $.fn.select2 ) {
			$select.select2( options );
		}
	}

	function updatePresetButton() {
		$( '.jpwcf-add-preset' ).text( rules.length ? t.addToExisting : t.importPreset );
	}

	/* ------------------------------------------------------------------ */
	/* Read-only table                                                      */
	/* ------------------------------------------------------------------ */

	function badge( modifier, label, title ) {
		return el( 'span', { 'class': 'jpwcf-rule-badge jpwcf-rule-badge--' + modifier, title: title || '' }, label );
	}

	function countriesCell( rule ) {
		var from = rule.from_country || '';
		var to = rule.to_country || '';
		if ( ! from && ! to ) {
			return el( 'em', null, t.allToAll );
		}
		return document.createTextNode( ( from ? countryName( from ) : t.any ) + ' → ' + ( to ? countryName( to ) : t.any ) );
	}

	function productsCell( rule ) {
		var $td = el( 'td' );
		if ( ( rule.match_type || 'all' ) === 'all' ) {
			return $td.append( el( 'em', null, t.allProducts ) );
		}

		var parts = 0;
		var ids = Array.isArray( rule.category_ids ) ? rule.category_ids : [];
		if ( ids.length ) {
			var names = [];
			$.each( ids.slice( 0, 2 ), function ( i, id ) {
				if ( categoryNames[ id ] ) {
					names.push( categoryNames[ id ] );
				}
			} );
			if ( ids.length > 2 ) {
				names.push( fmt( t.more, ids.length - 2 ) );
			}
			if ( names.length ) {
				$td.append( el( 'span', { 'class': 'dashicons dashicons-category jpwcf-criteria-icon' } ), document.createTextNode( ' ' + names.join( ', ' ) ) );
				parts++;
			}
		}
		if ( rule.hs_code_pattern ) {
			if ( parts ) {
				$td.append( el( 'br' ) );
			}
			$td.append( el( 'span', { 'class': 'dashicons dashicons-tag jpwcf-criteria-icon' } ), document.createTextNode( ' HS: ' + rule.hs_code_pattern ) );
			parts++;
		}
		if ( ! parts ) {
			$td.append( el( 'em', null, t.allProducts ) );
		}
		return $td;
	}

	function labelFor( id ) {
		for ( var i = 0; i < rules.length; i++ ) {
			if ( rules[ i ].rule_id === id ) {
				return rules[ i ].label || id;
			}
		}
		return id;
	}

	function readRow( rule, index ) {
		var $tr = el( 'tr', { 'class': 'jpwcf-rule-row' } );

		var $label = el( 'td', null, rule.label || '' );
		var priority = parseInt( rule.priority, 10 ) || 0;
		if ( priority > 0 ) {
			$label.append(
				' ',
				el( 'span', { 'class': 'jpwcf-priority-meta' } ).append(
					'(' + priority + ' ',
					el( 'span', { 'class': 'dashicons dashicons-info', title: t.priorityTitle } ),
					')'
				)
			);
		}
		$tr.append( $label );

		$tr.append( el( 'td' ).append( countriesCell( rule ) ) );
		$tr.append( productsCell( rule ) );

		var flat = rule.type === 'flat';
		$tr.append( el( 'td', null, flat ? t.flat : t.percentage ) );
		$tr.append( el( 'td', null, flat ? cfg.currency + ( parseFloat( rule.amount ) || 0 ) : ( parseFloat( rule.rate ) || 0 ) + '%' ) );

		var valuation = rule.valuation_method || 'inherit';
		var valuationLabels = { fob: t.fob, cif: t.cif, cif_insurance: t.cifInsShort };
		$tr.append(
			el( 'td' ).append(
				valuation !== 'inherit' ?
					badge( 'valuation', valuationLabels[ valuation ] || valuation, t.overridesGlobal ) :
					el( 'em', { 'class': 'jpwcf-empty-cell' }, t.global )
			)
		);

		var deps = Array.isArray( rule.base_includes ) ? rule.base_includes : [];
		$tr.append(
			el( 'td' ).append(
				deps.length ?
					badge( 'dependency', fmt( deps.length === 1 ? t.depSingular : t.depPlural, deps.length ), deps.map( labelFor ).join( ', ' ) ) :
					el( 'em', { 'class': 'jpwcf-empty-cell' }, '-' )
			)
		);

		var modes = {
			add: [ t.stack, t.stackDesc ],
			override: [ t.override, t.overrideDesc ],
			exclusive: [ t.exclusive, t.exclusiveDesc ]
		};
		var mode = modes[ rule.stacking_mode ] ? rule.stacking_mode : 'add';
		$tr.append( el( 'td' ).append( badge( 'stacking-' + mode, modes[ mode ][ 0 ], modes[ mode ][ 1 ] ) ) );

		$tr.append(
			el( 'td' ).append(
				el( 'button', { type: 'button', 'class': 'button jpwcf-edit-rule', 'data-index': index }, t.edit ),
				' ',
				el( 'button', { type: 'button', 'class': 'button jpwcf-delete-rule', 'data-index': index }, t['delete'] )
			)
		);

		return $tr;
	}

	function render() {
		editing = null;
		$tbody.empty();
		if ( ! rules.length ) {
			$tbody.append( el( 'tr', { 'class': 'no-rules' } ).append( el( 'td', { colspan: 9 }, t.noRules ) ) );
		} else {
			$.each( rules, function ( i, rule ) {
				$tbody.append( readRow( rule, i ) );
			} );
		}
		updatePresetButton();
	}

	/* ------------------------------------------------------------------ */
	/* Edit row                                                             */
	/* ------------------------------------------------------------------ */

	function countrySelect( field, value, anyLabel ) {
		var $s = el( 'select', { 'class': 'jpwcf-rule-field jpwcf-rule-field--country jpwcf-country-select', 'data-field': field } );
		$s.append( el( 'option', { value: '' }, anyLabel ) );
		$s.append( el( 'option', { value: 'EU' }, t.euCountries ) );
		$.each( cfg.countries || [], function ( i, c ) {
			$s.append( el( 'option', { value: c.code }, c.name ) );
		} );
		// A saved country missing from the list keeps its own option: falling
		// back to "Any" would widen the rule on the next save.
		if ( value && ! $s.find( 'option' ).filter( function () { return this.value === value; } ).length ) {
			$s.append( el( 'option', { value: value }, value ) );
		}
		$s.val( value || '' );
		return $s;
	}

	function optionList( $select, pairs, value ) {
		$.each( pairs, function ( i, p ) {
			$select.append( el( 'option', { value: p[ 0 ] }, p[ 1 ] ) );
		} );
		$select.val( value );
		return $select;
	}

	function applyMatchType( $row ) {
		var type = $row.find( '.jpwcf-match-type' ).val();
		var $cats = $row.find( '.jpwcf-category-select' );
		var $catBox = $cats.closest( '.jpwcf-category-wrap' );
		var $hs = $row.find( '.jpwcf-hs-code' );
		var text = t.notRequired;

		$catBox.toggle( type !== 'all' );
		$hs.toggle( type === 'hs_code' || type === 'combined' );

		if ( type === 'category' ) {
			text = t.required;
		} else if ( type === 'hs_code' ) {
			text = t.hsRequired;
		} else if ( type === 'combined' ) {
			text = t.bothRequired;
		}
		$row.find( '.jpwcf-field-required--match' ).text( text );
	}

	function applyType( $row ) {
		var flat = $row.find( '.jpwcf-type-select' ).val() === 'flat';
		var rule = $row.data( 'rule' );
		$row.find( '.jpwcf-rule-field--rate' )
			.attr( 'placeholder', flat ? cfg.currency : '%' )
			.val( flat ? ( rule.amount || 0 ) : ( rule.rate || 0 ) );
	}

	function editRow( rule, index ) {
		var $tr = el( 'tr', { 'class': 'jpwcf-rule-row jpwcf-rule-editing' } ).data( 'rule', rule ).data( 'index', index );

		// Label + priority.
		$tr.append(
			el( 'td' ).append(
				el( 'input', { type: 'text', 'class': 'jpwcf-rule-field jpwcf-rule-field--label', 'data-field': 'label', placeholder: t.feeLabel, maxlength: 200 } ).val( rule.label || '' ),
				el( 'input', { type: 'number', 'class': 'jpwcf-rule-field', 'data-field': 'priority', placeholder: t.priority, title: t.priorityTitle, min: 0, max: 100, step: 1 } ).val( parseInt( rule.priority, 10 ) || 0 ),
				el( 'span', { 'class': 'jpwcf-field-help jpwcf-field-help--inline' }, t.priorityHelp )
			)
		);

		// Countries.
		$tr.append(
			el( 'td' ).append(
				countrySelect( 'from_country', rule.from_country, t.anyOrigin ),
				countrySelect( 'to_country', rule.to_country, t.anyDestination )
			)
		);

		// Products.
		var matchType = rule.match_type || 'all';
		var $cats = el( 'select', { 'class': 'jpwcf-rule-field jpwcf-rule-field--category jpwcf-category-select', 'data-field': 'category_ids', multiple: 'multiple' } );
		var selectedCats = ( rule.category_ids || [] ).map( String );
		$.each( cfg.categories || [], function ( i, c ) {
			var $o = el( 'option', { value: String( c.id ) }, c.name );
			if ( selectedCats.indexOf( String( c.id ) ) !== -1 ) {
				$o.prop( 'selected', true );
			}
			$cats.append( $o );
		} );
		$tr.append(
			el( 'td' ).append(
				optionList(
					el( 'select', { 'class': 'jpwcf-rule-field jpwcf-rule-field--match-type jpwcf-match-type', 'data-field': 'match_type' } ),
					[ [ 'all', t.allProducts ], [ 'category', t.byCategory ], [ 'hs_code', t.byHsCode ], [ 'combined', t.combined ] ],
					matchType
				),
				el( 'div', { 'class': 'jpwcf-category-wrap' } ).append( $cats ),
				el( 'input', { type: 'text', 'class': 'jpwcf-rule-field jpwcf-hs-code', 'data-field': 'hs_code_pattern', placeholder: t.hsPlaceholder, maxlength: 500 } ).val( rule.hs_code_pattern || '' ),
				el( 'span', { 'class': 'jpwcf-field-required jpwcf-field-required--match' } )
			)
		);

		// Type.
		$tr.append(
			el( 'td' ).append(
				optionList(
					el( 'select', { 'class': 'jpwcf-rule-field jpwcf-type-select', 'data-field': 'type' } ),
					[ [ 'percentage', t.percentage ], [ 'flat', t.flat ] ],
					rule.type === 'flat' ? 'flat' : 'percentage'
				)
			)
		);

		// Rate / amount.
		$tr.append(
			el( 'td' ).append(
				el( 'input', { type: 'number', 'class': 'jpwcf-rule-field jpwcf-rule-field--rate', min: 0, step: '0.01', required: 'required' } ),
				el( 'span', { 'class': 'jpwcf-field-required' }, t.required )
			)
		);

		// Valuation.
		$tr.append(
			el( 'td' ).append(
				optionList(
					el( 'select', { 'class': 'jpwcf-rule-field', 'data-field': 'valuation_method' } ),
					[ [ 'inherit', t.inheritGlobal ], [ 'fob', t.fob ], [ 'cif', t.cif ], [ 'cif_insurance', t.cifInsurance ] ],
					rule.valuation_method || 'inherit'
				),
				el( 'span', { 'class': 'jpwcf-field-help' }, t.overridesForRule )
			)
		);

		// Depends on.
		var $deps = el( 'select', { 'class': 'jpwcf-rule-field jpwcf-base-includes-select', 'data-field': 'base_includes', multiple: 'multiple' } );
		var selectedDeps = rule.base_includes || [];
		$.each( rules, function ( i, r ) {
			if ( ! r.rule_id || r.rule_id === rule.rule_id ) {
				return;
			}
			var $o = el( 'option', { value: r.rule_id }, r.label || fmt( t.rule, i + 1 ) );
			if ( selectedDeps.indexOf( r.rule_id ) !== -1 ) {
				$o.prop( 'selected', true );
			}
			$deps.append( $o );
		} );
		$tr.append( el( 'td', { 'class': 'jpwcf-base-includes-cell' } ).append( $deps, el( 'span', { 'class': 'jpwcf-field-help' }, t.selectFees ) ) );

		// Stacking.
		var mode = rule.stacking_mode || 'add';
		var $help = el( 'span', { 'class': 'description jpwcf-stacking-help' } ).append(
			el( 'span', { 'class': 'stacking-help-add' }, t.stackDesc ),
			el( 'span', { 'class': 'stacking-help-override' }, t.overrideDesc ),
			el( 'span', { 'class': 'stacking-help-exclusive' }, t.exclusiveDesc )
		);
		$help.find( '.stacking-help-' + mode ).addClass( 'is-visible' );
		$tr.append(
			el( 'td' ).append(
				optionList(
					el( 'select', { 'class': 'jpwcf-rule-field jpwcf-stacking-select', 'data-field': 'stacking_mode' } ),
					[ [ 'add', t.stackOption ], [ 'override', t.overrideOption ], [ 'exclusive', t.exclusiveOption ] ],
					mode
				),
				$help
			)
		);

		// Actions.
		$tr.append(
			el( 'td' ).append(
				el( 'button', { type: 'button', 'class': 'button button-primary jpwcf-save-rule' }, t.save ),
				' ',
				el( 'button', { type: 'button', 'class': 'button jpwcf-cancel-edit' }, t.cancel )
			)
		);

		return $tr;
	}

	function openEditor( index ) {
		render(); // Closes any open editor.

		var isNew = index === null;
		var rule = isNew ? {
			rule_id: newRuleId(),
			label: '',
			from_country: '',
			to_country: '',
			match_type: 'all',
			category_ids: [],
			hs_code_pattern: '',
			type: 'percentage',
			rate: 0,
			amount: 0,
			taxable: true,
			tax_class: '',
			priority: 0,
			stacking_mode: 'add',
			valuation_method: 'inherit',
			base_includes: []
		} : $.extend( true, {}, rules[ index ] );

		var $row = editRow( rule, index );

		if ( isNew ) {
			$tbody.find( '.no-rules' ).remove();
			$tbody.append( $row );
		} else {
			$tbody.children( 'tr' ).eq( index ).replaceWith( $row );
		}

		editing = { index: index };

		applyMatchType( $row );
		applyType( $row );

		enhance( $row.find( '.jpwcf-country-select' ), { width: '100%' } );
		enhance( $row.find( '.jpwcf-category-select' ), { width: '100%', placeholder: t.selectCategories } );
		enhance( $row.find( '.jpwcf-base-includes-select' ), { width: '100%', placeholder: t.selectFees } );

		$( 'html, body' ).animate( { scrollTop: Math.max( 0, $row.offset().top - 100 ) }, 300 );
		$row.find( '.jpwcf-rule-field--label' ).trigger( 'focus' );
	}

	function collect( $row ) {
		var base = $row.data( 'rule' );
		var rule = $.extend( true, {}, base );
		var value = parseFloat( $row.find( '.jpwcf-rule-field--rate' ).val() );

		rule.label = String( $row.find( '[data-field="label"]' ).val() || '' ).trim();
		rule.priority = Math.max( 0, parseInt( $row.find( '[data-field="priority"]' ).val(), 10 ) || 0 );
		rule.from_country = $row.find( '[data-field="from_country"]' ).val() || '';
		rule.to_country = $row.find( '[data-field="to_country"]' ).val() || '';
		rule.match_type = $row.find( '[data-field="match_type"]' ).val() || 'all';
		rule.category_ids = ( $row.find( '[data-field="category_ids"]' ).val() || [] ).map( function ( v ) {
			return parseInt( v, 10 );
		} ).filter( function ( v ) {
			return v > 0;
		} );
		rule.hs_code_pattern = String( $row.find( '[data-field="hs_code_pattern"]' ).val() || '' ).trim();
		rule.type = $row.find( '[data-field="type"]' ).val() === 'flat' ? 'flat' : 'percentage';
		value = isNaN( value ) || value < 0 ? 0 : value;
		if ( rule.type === 'flat' ) {
			rule.amount = value;
		} else {
			rule.rate = value;
		}
		rule.valuation_method = $row.find( '[data-field="valuation_method"]' ).val() || 'inherit';
		rule.base_includes = $row.find( '[data-field="base_includes"]' ).val() || [];
		rule.stacking_mode = $row.find( '[data-field="stacking_mode"]' ).val() || 'add';

		// Unused product criteria are not kept (the calculator ignores them too).
		if ( rule.match_type === 'all' ) {
			rule.category_ids = [];
			rule.hs_code_pattern = '';
		} else if ( rule.match_type === 'category' ) {
			rule.hs_code_pattern = '';
		}

		return rule;
	}

	/* ------------------------------------------------------------------ */
	/* Events                                                               */
	/* ------------------------------------------------------------------ */

	$( document ).on( 'click', '.jpwcf-add-rule', function ( e ) {
		e.preventDefault();
		openEditor( null );
	} );

	$tbody.on( 'click', '.jpwcf-edit-rule', function ( e ) {
		e.preventDefault();
		openEditor( parseInt( $( this ).attr( 'data-index' ), 10 ) );
	} );

	$tbody.on( 'click', '.jpwcf-cancel-edit', function ( e ) {
		e.preventDefault();
		render();
	} );

	$tbody.on( 'change', '.jpwcf-match-type', function () {
		applyMatchType( $( this ).closest( 'tr' ) );
	} );

	$tbody.on( 'change', '.jpwcf-type-select', function () {
		var $row = $( this ).closest( 'tr' );
		$row.data( 'rule', collectKeepingValue( $row ) );
		applyType( $row );
	} );

	// Switching type keeps what was typed under the old type.
	function collectKeepingValue( $row ) {
		var rule = $row.data( 'rule' );
		var value = parseFloat( $row.find( '.jpwcf-rule-field--rate' ).val() ) || 0;
		if ( $row.find( '.jpwcf-type-select' ).val() === 'flat' ) {
			rule.rate = value;
		} else {
			rule.amount = value;
		}
		return rule;
	}

	$tbody.on( 'change', '.jpwcf-stacking-select', function () {
		var $help = $( this ).siblings( '.jpwcf-stacking-help' );
		$help.find( 'span' ).removeClass( 'is-visible' );
		$help.find( '.stacking-help-' + $( this ).val() ).addClass( 'is-visible' );
	} );

	$tbody.on( 'click', '.jpwcf-save-rule', function ( e ) {
		e.preventDefault();
		var $row = $( this ).closest( 'tr' );
		var rule = collect( $row );

		if ( ( rule.match_type === 'category' || rule.match_type === 'combined' ) && ! rule.category_ids.length ) {
			notice( t.needCategory, 'error' );
			return;
		}
		if ( ( rule.match_type === 'hs_code' || rule.match_type === 'combined' ) && ! rule.hs_code_pattern ) {
			notice( t.needHs, 'error' );
			return;
		}

		var index = $row.data( 'index' );
		if ( index === null || index === undefined ) {
			rules.push( rule );
		} else {
			rules[ index ] = rule;
		}

		render();
		markDirty();
		notice( t.ruleSaved, 'success' );
	} );

	$tbody.on( 'click', '.jpwcf-delete-rule', function ( e ) {
		e.preventDefault();
		var index = parseInt( $( this ).attr( 'data-index' ), 10 );
		if ( isNaN( index ) || ! rules[ index ] ) {
			return;
		}
		var removed = rules[ index ].rule_id;
		rules.splice( index, 1 );
		// No rule may keep depending on a rule that no longer exists.
		$.each( rules, function ( i, r ) {
			if ( Array.isArray( r.base_includes ) ) {
				r.base_includes = r.base_includes.filter( function ( id ) {
					return id !== removed;
				} );
			}
		} );
		render();
		markDirty();
		notice( t.ruleDeleted, 'success' );
	} );

	var deleteTimer = null;
	$( document ).on( 'click', '.jpwcf-delete-all', function ( e ) {
		e.preventDefault();
		var $btn = $( this );

		if ( ! rules.length ) {
			notice( t.noRulesDelete, 'warning' );
			return;
		}

		if ( $btn.hasClass( 'confirm-delete' ) ) {
			window.clearTimeout( deleteTimer );
			$btn.removeClass( 'confirm-delete' ).text( t.deleteAll ).next( '.jpwcf-delete-warning' ).remove();
			rules = [];
			render();
			markDirty();
			notice( t.allDeleted, 'success' );
			return;
		}

		$btn.addClass( 'confirm-delete' ).text( t.confirmDelete );
		if ( ! $btn.next( '.jpwcf-delete-warning' ).length ) {
			$btn.after( el( 'span', { 'class': 'jpwcf-delete-warning' }, t.deleteWarning ) );
		}
		deleteTimer = window.setTimeout( function () {
			$btn.removeClass( 'confirm-delete' ).text( t.deleteAll ).next( '.jpwcf-delete-warning' ).remove();
		}, 5000 );
	} );

	/* Presets ------------------------------------------------------------ */

	$( '#jpwcf-preset-select' ).on( 'change', function () {
		var id = $( this ).val();
		var $desc = $( '#jpwcf-preset-description' );
		if ( id && cfg.presets && cfg.presets[ id ] ) {
			$desc.find( 'em' ).text( cfg.presets[ id ] );
			$desc.prop( 'hidden', false );
		} else {
			$desc.prop( 'hidden', true );
		}
	} );

	function applyPreset( append ) {
		var id = $( '#jpwcf-preset-select' ).val();
		if ( ! id ) {
			notice( t.selectPresetFirst, 'error' );
			return;
		}
		notice( append ? t.addingPreset : t.replacingRules, 'info' );
		$( '.jpwcf-add-preset, .jpwcf-replace-preset' ).prop( 'disabled', true );

		$.post( cfg.ajaxUrl, {
			action: cfg.action,
			nonce: cfg.nonce,
			preset: id,
			append: append ? 'true' : 'false',
			rules: JSON.stringify( rules )
		} ).done( function ( response ) {
			if ( response && response.success && response.data && Array.isArray( response.data.rules ) ) {
				rules = response.data.rules;
				render();
				markDirty();
				$( '#jpwcf-preset-select' ).val( '' ).trigger( 'change' );
				notice( ( response.data.message || '' ) + ' ' + t.saveReminder, 'success' );
			} else {
				notice( ( response && response.data && response.data.message ) || t.presetFailed, 'error' );
			}
		} ).fail( function () {
			notice( t.presetError, 'error' );
		} ).always( function () {
			$( '.jpwcf-add-preset, .jpwcf-replace-preset' ).prop( 'disabled', false );
		} );
	}

	$( document ).on( 'click', '.jpwcf-add-preset', function ( e ) {
		e.preventDefault();
		applyPreset( true );
	} );

	var replaceTimer = null;
	$( document ).on( 'click', '.jpwcf-replace-preset', function ( e ) {
		e.preventDefault();
		var $btn = $( this );
		if ( ! $( '#jpwcf-preset-select' ).val() ) {
			notice( t.selectPresetFirst, 'error' );
			return;
		}
		if ( ! $btn.hasClass( 'confirm-replace' ) ) {
			$btn.addClass( 'confirm-replace' ).text( t.confirmReplace );
			replaceTimer = window.setTimeout( function () {
				$btn.removeClass( 'confirm-replace' ).text( t.replaceAll );
			}, 5000 );
			return;
		}
		window.clearTimeout( replaceTimer );
		$btn.removeClass( 'confirm-replace' ).text( t.replaceAll );
		applyPreset( false );
	} );

	/* Help modal ----------------------------------------------------------- */

	var $modal = $( '#jpwcf-help-modal' );
	function closeModal() {
		$modal.prop( 'hidden', true );
		$( 'body' ).css( 'overflow', '' );
	}
	$( document ).on( 'click', '#jpwcf-help-link', function ( e ) {
		e.preventDefault();
		$modal.prop( 'hidden', false );
		$( 'body' ).css( 'overflow', 'hidden' );
		$modal.find( '.jpwcf-modal-close' ).first().trigger( 'focus' );
	} );
	$modal.on( 'click', '.jpwcf-modal-close, .jpwcf-modal-backdrop', closeModal );
	$( document ).on( 'keydown', function ( e ) {
		if ( e.key === 'Escape' && ! $modal.prop( 'hidden' ) ) {
			closeModal();
		}
	} );

	/* Unsaved rule guards ------------------------------------------------ */

	$( '#mainform' ).on( 'submit', function ( e ) {
		if ( editing !== null && ! window.confirm( t.unsavedRule ) ) {
			e.preventDefault();
			e.stopImmediatePropagation();
			return false;
		}
		editing = null; // Confirmed: do not ask again on unload.
		sync();
		return true;
	} );

	$( window ).on( 'beforeunload', function () {
		if ( editing !== null ) {
			return t.unsavedRule;
		}
		return undefined;
	} );

	render();
}( jQuery, window.jpwcfRules ) );
