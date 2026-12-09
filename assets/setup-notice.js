/**
 * The setup notice on other admin screens: when its X is pressed, remember
 * that this administrator dismissed it, so it does not come back.
 */
( function () {
	'use strict';

	var data = window.classifenceSetupNotice || {};

	document.addEventListener( 'click', function ( event ) {
		if ( ! event.target.closest( '#classifence-setup-notice .notice-dismiss' ) ) {
			return;
		}
		var body = new FormData();
		body.set( 'action', data.action );
		body.set( '_ajax_nonce', data.nonce );
		fetch( data.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } );
	} );
}() );
