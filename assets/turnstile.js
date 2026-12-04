/**
 * Renders each Classifence Turnstile widget and, when Cloudflare's check
 * fails, says why in words under it, with Cloudflare's code for support.
 * The widget keeps retrying by itself; the message goes once it passes.
 */
( function () {
	'use strict';

	var text = window.classifenceTurnstile || {};

	function words( code ) {
		var value = String( code || '' );
		var family = value.slice( 0, 3 );
		var fill = function ( template ) {
			return String( template || '' ).replace( '%s', value );
		};
		if ( value === '200500' ) {
			return text.blocked;
		}
		if ( value === '110600' || value === '200100' ) {
			return text.clock;
		}
		if ( family === '110' || family === '400' ) {
			return fill( text.setup );
		}
		if ( family === '300' || family === '600' ) {
			return fill( text.browser );
		}
		return fill( text.failed );
	}

	function render( box ) {
		if ( box.getAttribute( 'data-rendered' ) || ! window.turnstile ) {
			return;
		}
		box.setAttribute( 'data-rendered', '1' );
		var note = document.createElement( 'p' );
		note.className = 'classifence-turnstile-problem';
		note.style.color = '#b32d2e';
		note.style.margin = '4px 0 8px';
		note.setAttribute( 'role', 'alert' );
		note.hidden = true;
		box.parentNode.insertBefore( note, box.nextSibling );
		var say = function ( message ) {
			note.textContent = message || '';
			note.hidden = ! message;
		};
		window.turnstile.render( box, {
			sitekey: box.getAttribute( 'data-sitekey' ),
			theme: box.getAttribute( 'data-theme' ) || 'auto',
			size: box.getAttribute( 'data-size' ) || 'flexible',
			action: box.getAttribute( 'data-action' ) || undefined,
			callback: function () {
				say( '' );
			},
			'expired-callback': function () {
				say( text.expired );
			},
			'error-callback': function ( code ) {
				say( words( code ) );
			},
		} );
	}

	function renderAll() {
		var boxes = document.querySelectorAll( '.classifence-turnstile' );
		for ( var i = 0; i < boxes.length; i++ ) {
			render( boxes[ i ] );
		}
	}

	function start() {
		if ( window.turnstile ) {
			renderAll();
			return;
		}
		// Cloudflare's script is loading: try again shortly.
		var tries = 0;
		var timer = window.setInterval( function () {
			tries++;
			if ( window.turnstile || tries > 100 ) {
				window.clearInterval( timer );
				renderAll();
			}
		}, 100 );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
	// Forms that appear later (popups, AJAX) call this to render their widgets.
	window.classifenceRenderTurnstile = renderAll;
}() );
