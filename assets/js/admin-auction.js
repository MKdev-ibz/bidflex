/**
 * Auction editor: shows only the amount fields of the selected type.
 *
 * @package Bidflex
 */
( function () {
	'use strict';

	var typeInput = document.getElementById( 'bidfx-type' );
	if ( ! typeInput ) {
		return;
	}

	function toggle() {
		var type = typeInput.value;
		document.querySelectorAll( '.bidfx-type-field' ).forEach( function ( row ) {
			var visible = row.getAttribute( 'data-bidfx-type' ) === type;
			row.hidden = ! visible;
			row.querySelectorAll( 'input' ).forEach( function ( input ) {
				input.required = visible && '1' === input.getAttribute( 'data-required' ) && ! input.disabled;
			} );
		} );
	}

	typeInput.addEventListener( 'change', toggle );
	toggle();
}() );
