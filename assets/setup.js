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
	// A step was saved or skipped: the card behind the dialog is out of date.
	var changed = false;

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
		var items = dialog.querySelectorAll( '.cf-stepper-item' );
		for ( var d = 0; d < items.length; d++ ) {
			var current = items[ d ].getAttribute( 'data-step' ) === name;
			var link = items[ d ].querySelector( '.cf-stepper-link' );
			items[ d ].classList.toggle( 'is-current', current );
			if ( link ) {
				if ( current ) {
					link.setAttribute( 'aria-current', 'step' );
				} else {
					link.removeAttribute( 'aria-current' );
				}
			}
		}
		progress( name );
		if ( target ) {
			reset( target );
		}
		var main = target ? target.querySelector( '.cf-wizard-main' ) : null;
		if ( main ) {
			main.scrollTop = 0;
		}
		if ( target ) {
			var focus = target.querySelector( 'input:not([type=hidden]), button' );
			if ( focus ) {
				// Keep the step at its top: its title explains the field.
				focus.focus( { preventScroll: true } );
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

	// A step opened again starts clean: no earlier message, and Turnstile's
	// Skip asks again before it skips.
	function reset( form ) {
		say( form, '', false );
		var note = form.querySelector( '.cf-wizard-skipnote' );
		if ( note ) {
			note.hidden = true;
		}
		var confirm = form.querySelector( '[data-cf-confirm][data-confirmed]' );
		if ( confirm ) {
			confirm.removeAttribute( 'data-confirmed' );
			confirm.textContent = confirm.getAttribute( 'data-label' ) || confirm.textContent;
		}
	}

	function say( form, text, bad ) {
		var line = form.querySelector( '.cf-wizard-message' );
		if ( line ) {
			line.textContent = text || '';
			line.classList.toggle( 'is-error', !! bad );
			// The step scrolls under the buttons: bring the message into view.
			if ( text && line.scrollIntoView ) {
				line.scrollIntoView( { block: 'nearest' } );
			}
		}
	}

	function busy( form, on ) {
		var buttons = form.querySelectorAll( 'button' );
		for ( var i = 0; i < buttons.length; i++ ) {
			buttons[ i ].disabled = on;
		}
		form.classList.toggle( 'is-busy', on );
	}

	// The green line runs to the furthest step reached, or shown.
	function progress( name ) {
		var bar = dialog.querySelector( '.cf-stepper' );
		var items = dialog.querySelectorAll( '.cf-stepper-item' );
		if ( ! bar || items.length < 2 ) {
			return;
		}
		var far = name === 'finish' ? items.length - 1 : 0;
		for ( var i = 0; i < items.length; i++ ) {
			var reached = items[ i ].classList.contains( 'is-done' ) || items[ i ].classList.contains( 'is-skipped' );
			if ( reached || items[ i ].getAttribute( 'data-step' ) === name ) {
				far = Math.max( far, i );
			}
		}
		bar.style.setProperty( '--cf-progress', String( far / ( items.length - 1 ) ) );
	}

	// A step's dot and its line in the summary: done (green) or skipped (amber).
	function mark( name, status ) {
		var done = status === 'done';
		var nodes = dialog.querySelectorAll( '.cf-stepper-item[data-step="' + name + '"], .cf-summary-item[data-step="' + name + '"]' );
		for ( var i = 0; i < nodes.length; i++ ) {
			nodes[ i ].classList.toggle( 'is-done', done );
			nodes[ i ].classList.toggle( 'is-skipped', ! done );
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
		changed = true;
		mark( form.getAttribute( 'data-step' ), result.status || 'done' );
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
			button.setAttribute( 'data-label', button.textContent );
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
			// A dot, in the guide or on the card: that step, in the dialog.
			var go = event.target.closest( '[data-cf-setup-go]' );
			if ( go ) {
				event.preventDefault();
				if ( ! dialog.open ) {
					dialog.showModal();
				}
				show( go.getAttribute( 'data-cf-setup-go' ) );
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
			if ( finished || changed ) {
				// Without the link's open argument (Setup::OPEN_ARG), or the reload would
				// open the guide again and it could never be closed.
				var url = new URL( window.location.href );
				url.searchParams.delete( data.openArg || 'classifence_setup' );
				window.location.replace( url.toString() );
			}
		} );
		if ( data.open ) {
			open();
		}
	} );
}() );
