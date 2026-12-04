/**
 * Classifence settings page: the country filter on the Countries tab.
 */
( function () {
	'use strict';

	function setUpFilter( input ) {
		var box = document.querySelector( '.classifence-countries' );
		if ( ! box ) {
			return;
		}
		var labels = box.querySelectorAll( 'label' );
		input.addEventListener( 'input', function () {
			var query = input.value.trim().toLowerCase();
			for ( var i = 0; i < labels.length; i++ ) {
				var text = labels[ i ].textContent.toLowerCase();
				labels[ i ].hidden = query !== '' && text.indexOf( query ) === -1;
			}
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var filters = document.querySelectorAll( '.classifence-country-filter' );
		for ( var i = 0; i < filters.length; i++ ) {
			setUpFilter( filters[ i ] );
		}
	} );
}() );
