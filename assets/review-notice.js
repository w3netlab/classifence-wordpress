/**
 * The review notice: its X counts as "Maybe later", and "Leave a review"
 * opens in a new tab, so the notice behind it goes too.
 */
( function () {
	'use strict';

	var data = window.classifenceReviewNotice || {};

	document.addEventListener( 'click', function ( event ) {
		if ( event.target.closest( '#classifence-review-notice [data-cf-review]' ) ) {
			document.getElementById( 'classifence-review-notice' ).hidden = true;
			return;
		}
		if ( ! event.target.closest( '#classifence-review-notice .notice-dismiss' ) ) {
			return;
		}
		var body = new FormData();
		body.set( 'action', data.action );
		body.set( '_ajax_nonce', data.nonce );
		fetch( data.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } );
	} );
}() );
