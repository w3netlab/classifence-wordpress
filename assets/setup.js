/**
 * The setup guide in a dialog. Each step is a plain form that also works
 * without this script (one step per page); here it is sent through
 * admin-ajax and the dialog moves to the next step. Turnstile's step loads
 * Cloudflare's script only once its keys are saved, to run one check.
 */
( function () {
	'use strict';

	var data = window.classifenceSetup || {};
	var dialog = null;
	var finished = false;

	function steps() {
		return dialog.querySelectorAll( '.cf-wizard-step' );
	}

	function show( name ) {
		var list = steps();
		var target = null;
		for ( var i = 0; i < list.length; i++ ) {
			var match = list[ i ].getAttribute( 'data-step' ) === name;
			list[ i ].hidden = ! match;
			if ( match ) {
				target = list[ i ];
			}
		}
		var dots = dialog.querySelectorAll( '.cf-wizard-dot' );
		for ( var d = 0; d < dots.length; d++ ) {
			dots[ d ].classList.toggle( 'is-current', dots[ d ].getAttribute( 'data-step' ) === name );
		}
		if ( target ) {
			var focus = target.querySelector( 'input:not([type=hidden]), button' );
			if ( focus ) {
				focus.focus();
			}
		}
		return target;
	}

	function open() {
		if ( ! dialog.open ) {
			dialog.showModal();
		}
		show( dialog.getAttribute( 'data-next' ) || 'key' );
	}

	function say( form, text, bad ) {
		var line = form.querySelector( '.cf-wizard-message' );
		if ( line ) {
			line.textContent = text || '';
			line.classList.toggle( 'is-error', !! bad );
		}
	}

	function busy( form, on ) {
		var buttons = form.querySelectorAll( 'button' );
		for ( var i = 0; i < buttons.length; i++ ) {
			buttons[ i ].disabled = on;
		}
		form.classList.toggle( 'is-busy', on );
	}

	function markDone( name ) {
		var dot = dialog.querySelector( '.cf-wizard-dot[data-step="' + name + '"]' );
		if ( dot ) {
			dot.classList.add( 'is-done' );
		}
	}

	function send( form, op, extra ) {
		var body = new FormData( form );
		body.set( 'op', op );
		if ( extra ) {
			for ( var key in extra ) {
				if ( Object.prototype.hasOwnProperty.call( extra, key ) ) {
					body.set( key, extra[ key ] );
				}
			}
		}
		busy( form, true );
		say( form, data.saving || '', false );
		return fetch( data.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( result ) {
				busy( form, false );
				return result;
			} )
			.catch( function () {
				busy( form, false );
				say( form, data.failed || '', true );
				return null;
			} );
	}

	function advance( form, result ) {
		markDone( form.getAttribute( 'data-step' ) );
		if ( result.done ) {
			finished = true;
			show( 'finish' );
			return;
		}
		var next = show( result.next );
		if ( next && result.message ) {
			say( next, result.message, false );
		}
	}

	function renderCheck( form, sitekey ) {
		var box = form.querySelector( '.cf-wizard-check' );
		var widget = form.querySelector( '.cf-wizard-widget' );
		if ( ! box || ! widget ) {
			return;
		}
		box.hidden = false;
		widget.innerHTML = '';
		var draw = function () {
			window.turnstile.render( widget, {
				sitekey: sitekey,
				action: 'setup-test',
				callback: function ( token ) {
					send( form, 'verify', { token: token } ).then( function ( result ) {
						if ( ! result ) {
							return;
						}
						if ( result.ok ) {
							advance( form, result );
						} else {
							say( form, result.message, true );
						}
					} );
				},
			} );
		};
		if ( window.turnstile && window.turnstile.render ) {
			draw();
			return;
		}
		var script = document.createElement( 'script' );
		script.src = data.turnstileScript;
		script.async = true;
		script.onload = draw;
		document.head.appendChild( script );
	}

	function submit( event ) {
		var form = event.target;
		if ( ! form.classList || ! form.classList.contains( 'cf-wizard-step' ) ) {
			return;
		}
		event.preventDefault();
		var button = event.submitter || null;
		var op = button && button.value ? button.value : 'save';
		if ( op === 'skip' && button.hasAttribute( 'data-cf-confirm' ) && ! button.getAttribute( 'data-confirmed' ) ) {
			var note = form.querySelector( '.cf-wizard-skipnote' );
			if ( note ) {
				note.hidden = false;
			}
			button.setAttribute( 'data-confirmed', '1' );
			button.textContent = data.skipConfirm || button.textContent;
			return;
		}
		send( form, op ).then( function ( result ) {
			if ( ! result ) {
				return;
			}
			if ( ! result.ok ) {
				say( form, result.message, true );
				return;
			}
			if ( result.sitekey ) {
				say( form, result.message, false );
				renderCheck( form, result.sitekey );
				return;
			}
			advance( form, result );
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		dialog = document.getElementById( 'cf-setup-dialog' );
		if ( ! dialog || typeof dialog.showModal !== 'function' ) {
			// No dialog support: the links lead to the one-step-per-page guide.
			return;
		}
		document.addEventListener( 'click', function ( event ) {
			var opener = event.target.closest( '[data-cf-setup-open]' );
			if ( opener ) {
				event.preventDefault();
				open();
				return;
			}
			if ( event.target.closest( '[data-cf-setup-close]' ) ) {
				dialog.close();
				return;
			}
			var back = event.target.closest( '[data-cf-setup-back]' );
			if ( back && dialog.contains( back ) ) {
				event.preventDefault();
				var form = back.closest( '.cf-wizard-step' );
				var previous = form ? form.previousElementSibling : null;
				if ( previous ) {
					show( previous.getAttribute( 'data-step' ) );
				}
			}
		} );
		dialog.addEventListener( 'submit', submit );
		dialog.addEventListener( 'close', function () {
			if ( finished ) {
				window.location.reload();
			}
		} );
		if ( data.open ) {
			open();
		}
	} );
}() );
