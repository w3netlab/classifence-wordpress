/**
 * Renders each Classifence Turnstile widget and, when Cloudflare's check
 * fails, says why in words under it, with Cloudflare's code for support.
 * The widget keeps retrying by itself; the message goes once it passes.
 *
 * Cloudflare accepts each token once. A form that is sent without loading a
 * new page (AJAX) would send the used token again when the visitor corrects
 * something, so the widget is renewed after every answer that used its token.
 */
( function () {
	'use strict';

	var text = window.classifenceTurnstile || {};
	var FIELD = 'cf-turnstile-response';
	var watchingAjax = false;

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
		var id = window.turnstile.render( box, {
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
		if ( id ) {
			box.setAttribute( 'data-widget', id );
		}
	}

	function boxes( root ) {
		return Array.prototype.slice.call( ( root && root.querySelectorAll ? root : document ).querySelectorAll( '.classifence-turnstile[data-widget]' ) );
	}

	function renew( box ) {
		if ( window.turnstile ) {
			window.turnstile.reset( box.getAttribute( 'data-widget' ) );
		}
	}

	// The widgets in a form (or anywhere), for forms that send with fetch().
	function renewAll( root ) {
		boxes( root ).forEach( renew );
	}

	function token( box ) {
		return ( window.turnstile && window.turnstile.getResponse( box.getAttribute( 'data-widget' ) ) ) || '';
	}

	// Whether a finished request carried this token, as form data or as text.
	function carried( data, value ) {
		if ( ! value || ! data ) {
			return false;
		}
		if ( window.FormData && data instanceof window.FormData ) {
			return data.getAll( FIELD ).indexOf( value ) !== -1;
		}
		return typeof data === 'string' && ( data.indexOf( value ) !== -1 || data.indexOf( encodeURIComponent( value ) ) !== -1 );
	}

	// WPForms, Elementor, Fluent Forms and Forminator send with jQuery.
	function watchAjax() {
		if ( watchingAjax || ! window.jQuery ) {
			return;
		}
		watchingAjax = true;
		window.jQuery( document ).on( 'ajaxComplete', function ( event, xhr, settings ) {
			boxes().forEach( function ( box ) {
				if ( settings && carried( settings.data, token( box ) ) ) {
					renew( box );
				}
			} );
		} );
	}

	function renderAll() {
		var all = document.querySelectorAll( '.classifence-turnstile' );
		for ( var i = 0; i < all.length; i++ ) {
			render( all[ i ] );
		}
	}

	function start() {
		watchAjax();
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
	// jQuery may load after this script.
	window.addEventListener( 'load', watchAjax );
	// Contact Form 7 sends with fetch() and says when the answer is in.
	document.addEventListener( 'wpcf7submit', function ( event ) {
		renewAll( event.target );
	} );
	// Forms that appear later (popups, AJAX) call this to render their widgets,
	// and forms with their own fetch() call the other after each answer.
	window.classifenceRenderTurnstile = renderAll;
	window.classifenceRenewTurnstile = renewAll;
}() );
