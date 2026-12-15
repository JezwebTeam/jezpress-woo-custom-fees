/**
 * JezPress Woo Custom Fees - product list quick edit.
 *
 * Fills the HS Code and Country of Origin quick-edit fields from the hidden
 * per-row data printed in the Name column (no AJAX round trip).
 *
 * @package JezPress\WooCustomFees
 * @since   1.0.0
 */

/* global jQuery, inlineEditPost */
( function ( $ ) {
	'use strict';

	if ( typeof inlineEditPost === 'undefined' || ! inlineEditPost.edit ) {
		return;
	}

	var originalEdit = inlineEditPost.edit;

	inlineEditPost.edit = function ( id ) {
		originalEdit.apply( this, arguments );

		var postId = typeof id === 'object' ? parseInt( this.getId( id ), 10 ) : parseInt( id, 10 );
		if ( ! postId ) {
			return;
		}

		var $data = $( '#jpwcf_inline_' + postId );
		var $row = $( '#edit-' + postId );
		if ( ! $data.length || ! $row.length ) {
			return;
		}

		$row.find( 'input[name="jpwcf_qe_hs_code"]' ).val( $data.attr( 'data-hs-code' ) || '' );

		var $origin = $row.find( 'select[name="jpwcf_qe_country_of_origin"]' );
		$origin.val( $data.attr( 'data-origin' ) || '' );
		if ( $origin.val() === null ) {
			$origin.val( '' );
		}
	};
}( jQuery ) );
