/**
 * Renders each Classifence Turnstile widget and, when Cloudflare's check
 * fails, says why in words under it, with Cloudflare's code for support.
 * The widget keeps retrying by itself; the message goes once it passes.
 *
 * Cloudflare accepts each token once. A form that is sent without loading a
 * new page (AJAX) would send the used token again when the visitor corrects
 * something, so the widget is renewed after every answer that used its token.
 *
 * Cloudflare's normal and full-width widgets are never narrower than 300 px, so
 * in a narrow form (WordPress's login form has 270) they would stick out of it.
 *
 * The check takes a few seconds after a page opens, and again after each AJAX
 * answer. A form sent sooner (a saved password, a quick visitor) has no token
 * and would be refused, so it is held and sends itself once the check is done.
 * turnstile-early.js, printed in the page, does so until this script has loaded.
 */
( function () {
	'use strict';

	var text = window.classifenceTurnstile || {};
	var FIELD = 'cf-turnstile-response';
	var watchingAjax = false;
	var LEAST = 300;
	// The longest a form is held, unless Cloudflare waits for the visitor: on a
	// slow connection the check needs its time, but one that failed seldom passes.
	var PATIENCE = 30000;
	var PATIENCE_FAILED = 15000;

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

	// The size that fits the form: the site's choice where there is room. A
	// little too narrow, the widget is centred over its container's own side
	// padding; narrower still, Cloudflare's compact widget (150 px) takes over.
	function fit( box ) {
		var wanted = box.getAttribute( 'data-size' ) || 'flexible';
		var room = box.clientWidth;
		if ( wanted === 'compact' || ! room || room >= LEAST ) {
			return wanted;
		}
		var side = Math.ceil( ( LEAST - room ) / 2 );
		var around = window.getComputedStyle( box.parentNode );
		var free = Math.min( parseFloat( around.paddingLeft ) || 0, parseFloat( around.paddingRight ) || 0 );
		if ( around.display === 'block' && free >= side + 4 ) {
			box.style.marginLeft = box.style.marginRight = -side + 'px';
			box.style.marginBottom = '12px';
			return wanted;
		}
		return 'compact';
	}

	// A line under the widget: a problem in red, or a plain word about waiting.
	function say( box, message, plain ) {
		var note = box.classifenceNote;
		if ( ! note ) {
			if ( ! message ) {
				return;
			}
			note = document.createElement( 'p' );
			note.className = 'classifence-turnstile-problem';
			note.style.margin = '4px 0 8px';
			note.setAttribute( 'role', 'alert' );
			box.parentNode.insertBefore( note, box.nextSibling );
			box.classifenceNote = note;
		}
		note.style.color = plain ? 'inherit' : '#b32d2e';
		note.textContent = message || '';
		note.hidden = ! message;
	}

	function render( box ) {
		if ( box.getAttribute( 'data-rendered' ) || ! window.turnstile ) {
			return;
		}
		box.setAttribute( 'data-rendered', '1' );
		var options = {
			sitekey: box.getAttribute( 'data-sitekey' ),
			theme: box.getAttribute( 'data-theme' ) || 'auto',
			action: box.getAttribute( 'data-action' ) || undefined,
			callback: function () {
				box.classifenceAsks = false;
				box.classifenceFailed = false;
				say( box, '' );
				sendHeld( box.classifenceHeld );
			},
			'expired-callback': function () {
				say( box, text.expired );
			},
			'error-callback': function ( code ) {
				box.classifenceFailed = true;
				say( box, words( code ) );
				waitFor( box.classifenceHeld );
			},
			// Cloudflare shows a box to tick: only the visitor can go on.
			'before-interactive-callback': function () {
				var held = box.classifenceHeld;
				box.classifenceAsks = true;
				if ( held ) {
					window.clearTimeout( held.timer );
					held.since = 0;
					say( box, text.tick, true );
				}
			},
			'after-interactive-callback': function () {
				box.classifenceAsks = false;
				waitFor( box.classifenceHeld );
			},
		};
		var draw = function ( size ) {
			options.size = size;
			var id = window.turnstile.render( box, options );
			if ( id ) {
				box.setAttribute( 'data-widget', id );
			}
		};
		var hidden = ! box.clientWidth;
		var drawn = fit( box );
		draw( drawn );
		if ( ! hidden || ! window.ResizeObserver ) {
			return;
		}
		// In a popup or a closed tab: its room is known once it has opened, and
		// has kept its size for a moment (popups often grow into place).
		var settled = null;
		var opened = new window.ResizeObserver( function () {
			window.clearTimeout( settled );
			settled = window.setTimeout( refit, 250 );
		} );
		function refit() {
			if ( ! box.clientWidth ) {
				return;
			}
			opened.disconnect();
			var size = fit( box );
			if ( size !== drawn ) {
				window.turnstile.remove( box.getAttribute( 'data-widget' ) );
				draw( size );
			}
		}
		opened.observe( box );
	}

	function boxes( root ) {
		return Array.prototype.slice.call( ( root && root.querySelectorAll ? root : document ).querySelectorAll( '.classifence-turnstile[data-widget]' ) );
	}

	// Only a check that is done: one still running would have to start again.
	function renew( box ) {
		if ( token( box ) ) {
			window.turnstile.reset( box.getAttribute( 'data-widget' ) );
		}
	}

	// The widgets in a form (or anywhere), for forms that send with fetch().
	function renewAll( root ) {
		boxes( root ).forEach( renew );
	}

	// Without its widget's ID, Cloudflare would answer for another one, or throw.
	function token( box ) {
		var id = box.getAttribute( 'data-widget' );
		return ( id && window.turnstile && window.turnstile.getResponse( id ) ) || '';
	}

	// Hold a form sent before its check is done. It is never held for good: a
	// site in monitor mode, or a person who skips the checks, needs no token.
	function hold( event ) {
		var form = event.target;
		var box = form && form.querySelector ? form.querySelector( '.classifence-turnstile' ) : null;
		if ( ! box || form.classifencePass || token( box ) ) {
			return;
		}
		if ( ! window.turnstile && document.readyState === 'complete' ) {
			// Cloudflare's script is blocked: the server's answer says so.
			return;
		}
		var held = box.classifenceHeld;
		if ( held && box.classifenceAsks && Date.now() - held.at > 2000 ) {
			// Asked to tick the box, they press the button again: let it go.
			forget( held );
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation();
		if ( held ) {
			return;
		}
		held = { box: box, form: form, button: event.submitter || null, at: Date.now(), since: 0, timer: null };
		box.classifenceHeld = held;
		if ( ! box.classifenceAsks ) {
			waitFor( held );
		}
		say( box, box.classifenceAsks ? text.tick : text.waiting, true );
	}

	// Start the time limit, or shorten it once the check has failed. The time
	// Cloudflare waited for the visitor does not count.
	function waitFor( held ) {
		if ( ! held ) {
			return;
		}
		held.since = held.since || Date.now();
		var limit = held.box.classifenceFailed ? PATIENCE_FAILED : PATIENCE;
		window.clearTimeout( held.timer );
		held.timer = window.setTimeout( function () {
			sendHeld( held );
		}, Math.max( 0, held.since + limit - Date.now() ) );
	}

	function forget( held ) {
		window.clearTimeout( held.timer );
		held.box.classifenceHeld = null;
	}

	// Send a held form as its own button would, with the button's name and value.
	function sendHeld( held ) {
		if ( ! held ) {
			return;
		}
		forget( held );
		var form = held.form;
		var button = held.button;
		say( held.box, '' );
		form.classifencePass = true;
		if ( window.HTMLFormElement.prototype.requestSubmit ) {
			// Called this way because a button named "submit" hides form.submit.
			window.HTMLFormElement.prototype.requestSubmit.call( form, button && button.form === form ? button : undefined );
		} else if ( button ) {
			button.click();
		}
		form.classifencePass = false;
	}

	// The forms held so far, on the whole page.
	function eachHeld( run ) {
		var all = document.querySelectorAll( '.classifence-turnstile' );
		for ( var i = 0; i < all.length; i++ ) {
			if ( all[ i ].classifenceHeld ) {
				run( all[ i ].classifenceHeld );
			}
		}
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
	// First in line, before any form plugin's own handler.
	window.addEventListener( 'submit', hold, true );
	// Those turnstile-early.js holds are ours from here on.
	eachHeld( waitFor );
	window.addEventListener( 'load', function () {
		// jQuery may load after this script.
		watchAjax();
		if ( ! window.turnstile ) {
			// Cloudflare's script is blocked: as in hold().
			eachHeld( sendHeld );
		}
	} );
	// Contact Form 7 sends with fetch() and says when the answer is in.
	document.addEventListener( 'wpcf7submit', function ( event ) {
		renewAll( event.target );
	} );
	// Forms that appear later (popups, AJAX) call this to render their widgets,
	// and forms with their own fetch() call the other after each answer.
	window.classifenceRenderTurnstile = renderAll;
	window.classifenceRenewTurnstile = renewAll;
}() );
