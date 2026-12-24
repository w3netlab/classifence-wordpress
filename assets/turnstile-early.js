// Classifence: holds a form sent before turnstile.js has loaded, which then takes over.
( function () {
	'use strict';

	// A form is held as turnstile.js holds it (box.classifenceHeld), 30 seconds at most.
	function send( held ) {
		if ( window.classifenceRenewTurnstile || held.box.classifenceHeld !== held ) {
			return;
		}
		window.clearTimeout( held.timer );
		held.box.classifenceHeld = null;
		held.box.classifenceNote.hidden = true;
		held.form.classifencePass = true;
		if ( window.HTMLFormElement.prototype.requestSubmit ) {
			window.HTMLFormElement.prototype.requestSubmit.call( held.form, held.button || undefined );
		} else if ( held.button ) {
			held.button.click();
		}
		held.form.classifencePass = false;
	}

	window.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		var box = form && form.querySelector ? form.querySelector( '.classifence-turnstile' ) : null;
		if ( ! box || form.classifencePass || window.classifenceRenewTurnstile || document.readyState === 'complete' ) {
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation();
		if ( box.classifenceHeld ) {
			return;
		}
		var note = document.createElement( 'p' );
		note.className = 'classifence-turnstile-problem';
		note.style.margin = '4px 0 8px';
		note.setAttribute( 'role', 'alert' );
		box.parentNode.insertBefore( note, box.nextSibling );
		note.textContent = window.classifenceTurnstileWaiting;
		box.classifenceNote = note;
		var held = { box: box, form: form, button: event.submitter || null, at: Date.now(), since: Date.now(), timer: null };
		held.timer = window.setTimeout( function () {
			send( held );
		}, 30000 );
		box.classifenceHeld = held;
	}, true );

	// The page has loaded without turnstile.js: it is blocked, and the server's answer says so.
	window.addEventListener( 'load', function () {
		Array.prototype.forEach.call( document.querySelectorAll( '.classifence-turnstile' ), function ( box ) {
			if ( box.classifenceHeld ) {
				send( box.classifenceHeld );
			}
		} );
	} );
}() );
