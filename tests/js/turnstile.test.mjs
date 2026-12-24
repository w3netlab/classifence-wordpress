// assets/turnstile.js and turnstile-early.js: each token is sent once. Run with: node --test "tests/js/*.test.mjs"
// The page, Cloudflare's script and jQuery are small stand-ins.

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync( new URL( '../../assets/turnstile.js', import.meta.url ), 'utf8' );
const earlySource = readFileSync( new URL( '../../assets/turnstile-early.js', import.meta.url ), 'utf8' );

// width: the room for the widget; padding and display: its container's.
function box( { width = 640, padding = 0, display = 'block', size = null } = {} ) {
	const attributes = size ? { 'data-size': size } : {};
	return {
		clientWidth: width,
		style: {},
		getAttribute: ( name ) => attributes[ name ] ?? null,
		setAttribute: ( name, value ) => { attributes[ name ] = value; },
		parentNode: { insertBefore() {}, look: { paddingLeft: padding + 'px', paddingRight: padding + 'px', display } },
		nextSibling: null,
		attributes,
	};
}

// A page with two forms, each with its own widget.
// slow: Cloudflare's check is not done until solve() is called.
// early: only the early script runs, until arrive() brings turnstile.js.
function page( { jQueryLate = false, slow = false, early = false, widgets = [ box(), box() ] } = {} ) {
	const forms = widgets.map( ( widget ) => ( { widget, querySelectorAll: ( selector ) => ( selector.includes( '[data-widget]' ) && ! widget.attributes[ 'data-widget' ] ? [] : [ widget ] ), querySelector: () => widget } ) );
	const listeners = {};
	const checks = {};
	const delivered = [];
	const send = ( form, submitter ) => {
		let stopped = false;
		listeners[ 'window:submit' ]( { target: form, submitter, preventDefault() { stopped = true; }, stopImmediatePropagation() { this.ended = true; } } );
		if ( ! stopped ) {
			delivered.push( { form, submitter, token: tokens[ 'cf-' + forms.indexOf( form ) ] || '' } );
		}
	};
	class HTMLFormElement {
		requestSubmit( submitter ) { send( this, submitter ); }
	}
	let now = 1000;
	const tokens = {};
	const sizes = {};
	const notes = [];
	const observers = [];
	const timers = new Map();
	let timerId = 0;
	const runTimers = ( until ) => [ ...timers ].filter( ( [ , timer ] ) => timer.due <= until ).forEach( ( [ id, timer ] ) => { timers.delete( id ); timer.run(); } );
	const wait = () => runTimers( Infinity );
	let issued = 0;
	let ajaxComplete = null;
	const document = {
		readyState: early ? 'interactive' : 'complete',
		querySelectorAll: ( selector ) => forms.flatMap( ( form ) => form.querySelectorAll( selector ) ),
		createElement: () => { const note = { style: {}, setAttribute() {} }; notes.push( note ); return note; },
		addEventListener: ( name, listener ) => { listeners[ name ] = listener; },
	};
	const window = {
		document,
		FormData,
		HTMLFormElement,
		classifenceTurnstileWaiting: 'waiting early',
		classifenceTurnstile: { waiting: 'waiting', tick: 'tick', failed: 'failed %s', browser: 'browser %s' },
		setInterval: ( run, ms ) => setInterval( run, ms ).unref(),
		clearInterval,
		setTimeout: ( run, ms ) => { timers.set( ++timerId, { run, due: now + ms } ); return timerId; },
		clearTimeout: ( id ) => { timers.delete( id ); },
		getComputedStyle: ( element ) => element.look,
		ResizeObserver: class {
			constructor( callback ) { this.callback = callback; observers.push( this ); }
			observe() { this.watching = true; }
			disconnect() { this.watching = false; }
		},
		addEventListener: ( name, listener ) => {
			const before = listeners[ 'window:' + name ];
			listeners[ 'window:' + name ] = ! before ? listener : ( event = {} ) => {
				before( event );
				if ( ! event.ended ) {
					listener( event );
				}
			};
		},
		turnstile: {
			render: ( element, options ) => {
				const { size } = options;
				const id = 'cf-' + forms.findIndex( ( form ) => form.widget === element );
				sizes[ id ] = size;
				checks[ id ] = options;
				if ( ! slow ) {
					tokens[ id ] = 'token.' + ( ++issued );
				}
				return id;
			},
			remove: ( id ) => { delete tokens[ id ]; },
			reset: ( id ) => { tokens[ id ] = 'token.' + ( ++issued ); },
			getResponse: ( id ) => tokens[ id ],
		},
	};
	const jQuery = () => ( { on: ( name, listener ) => { assert.equal( name, 'ajaxComplete' ); assert.equal( ajaxComplete, null, 'watched once' ); ajaxComplete = listener; } } );
	if ( ! jQueryLate ) {
		window.jQuery = jQuery;
	}
	const run = ( code ) => vm.runInNewContext( code, { window, document, FormData, encodeURIComponent, Date: { now: () => now } } );
	const loaded = () => { document.readyState = 'complete'; listeners[ 'window:load' ](); };
	const arrive = () => run( source );
	if ( early ) {
		run( earlySource );
	} else {
		arrive();
		if ( jQueryLate ) {
			window.jQuery = jQuery;
		}
		loaded();
	}
	const solve = ( index ) => { tokens[ 'cf-' + index ] = 'token.' + ( ++issued ); checks[ 'cf-' + index ].callback(); };
	const later = ( ms ) => { now += ms; runTimers( now ); };
	return { arrive, loaded, forms, checks, delivered, notes, send, solve, later, tokens, sizes, observers, wait, listeners, window, ajax: ( data ) => ajaxComplete( {}, {}, { data } ) };
}

test( 'a widget is renewed when the request that carried its token is answered', () => {
	const { tokens, ajax } = page();
	assert.deepEqual( { ...tokens }, { 'cf-0': 'token.1', 'cf-1': 'token.2' } );
	const data = new FormData();
	data.append( 'cf-turnstile-response', 'token.1' );
	ajax( data );
	assert.deepEqual( { ...tokens }, { 'cf-0': 'token.3', 'cf-1': 'token.2' }, 'only the form that was sent' );
	ajax( 'action=fluentform_submit&data=email%3Da%2540example.com%26cf-turnstile-response%3Dtoken.2' );
	assert.equal( tokens[ 'cf-1' ], 'token.4', 'form data sent as text, too' );
} );

test( 'other requests leave the token alone', () => {
	const { tokens, ajax } = page();
	ajax( 'action=heartbeat' );
	ajax( new FormData() );
	ajax( undefined );
	assert.deepEqual( { ...tokens }, { 'cf-0': 'token.1', 'cf-1': 'token.2' } );
} );

test( 'Contact Form 7 renews its own form, and jQuery may load late', () => {
	const { forms, tokens, listeners, ajax } = page( { jQueryLate: true } );
	listeners.wpcf7submit( { target: forms[ 1 ] } );
	assert.deepEqual( { ...tokens }, { 'cf-0': 'token.1', 'cf-1': 'token.3' } );
	ajax( 'cf-turnstile-response=token.1' );
	assert.equal( tokens[ 'cf-0' ], 'token.4' );
} );

test( 'forms with their own fetch() can renew theirs', () => {
	const { forms, tokens, window } = page();
	window.classifenceRenewTurnstile( forms[ 0 ] );
	assert.deepEqual( { ...tokens }, { 'cf-0': 'token.3', 'cf-1': 'token.2' } );
} );

test( 'an early form\'s answer does not restart a check that is still running', () => {
	const { forms, tokens, listeners, solve } = page( { slow: true } );
	listeners.wpcf7submit( { target: forms[ 0 ] } );
	assert.deepEqual( { ...tokens }, {}, 'not reset' );
	solve( 0 );
	listeners.wpcf7submit( { target: forms[ 0 ] } );
	assert.equal( tokens[ 'cf-0' ], 'token.2', 'once it is done, renewed as usual' );
} );

test( 'the widget never sticks out of a narrow form', () => {
	const wide = box();
	const login = box( { width: 270, padding: 24 } );
	const narrow = box( { width: 270 } );
	const phone = box( { width: 240, padding: 24 } );
	const row = box( { width: 270, padding: 24, display: 'flex' } );
	const chosen = box( { width: 200, size: 'compact' } );
	const normal = box( { width: 270, size: 'normal' } );
	const { sizes } = page( { widgets: [ wide, login, narrow, phone, row, chosen, normal ] } );
	assert.deepEqual( Object.values( sizes ), [ 'flexible', 'flexible', 'compact', 'compact', 'compact', 'compact', 'compact' ] );
	assert.equal( login.style.marginLeft, '-15px', 'centred over the form\'s own padding' );
	assert.equal( login.style.marginRight, '-15px' );
	assert.deepEqual( [ wide, narrow, phone, row, chosen ].map( ( b ) => b.style.marginLeft ), Array( 5 ).fill( undefined ) );
} );

test( 'a widget in a closed popup is fitted when it opens', () => {
	const popup = box( { width: 0 } );
	const { sizes, tokens, observers, wait } = page( { widgets: [ popup, box( { width: 0 } ) ] } );
	assert.equal( sizes[ 'cf-0' ], 'flexible' );
	observers[ 0 ].callback();
	wait();
	assert.equal( observers[ 0 ].watching, true, 'still closed' );
	popup.clientWidth = 200;
	observers[ 0 ].callback();
	assert.equal( sizes[ 'cf-0' ], 'flexible', 'it may still be growing' );
	wait();
	assert.equal( sizes[ 'cf-0' ], 'compact' );
	assert.equal( tokens[ 'cf-0' ], 'token.3', 'drawn again' );
	assert.equal( observers[ 0 ].watching, false, 'once' );
} );

test( 'a popup that grows into place keeps the full widget', () => {
	const popup = box( { width: 0 } );
	const { sizes, tokens, observers, wait } = page( { widgets: [ popup, box() ] } );
	popup.clientWidth = 40;
	observers[ 0 ].callback();
	popup.clientWidth = 500;
	observers[ 0 ].callback();
	wait();
	assert.equal( sizes[ 'cf-0' ], 'flexible' );
	assert.equal( tokens[ 'cf-0' ], 'token.1', 'not drawn again' );
	assert.equal( observers[ 0 ].watching, false );
} );

const button = ( form ) => ( { name: 'login', form } );

test( 'a form sent before the check is done waits, then sends itself once', () => {
	const { forms, delivered, notes, send, solve, wait } = page( { slow: true } );
	const login = button( forms[ 0 ] );
	send( forms[ 0 ], login );
	send( forms[ 0 ], login );
	assert.equal( delivered.length, 0, 'held, however often the button is pressed' );
	assert.equal( notes.length, 1, 'one line says why' );
	assert.deepEqual( [ notes[ 0 ].textContent, notes[ 0 ].hidden ], [ 'waiting', false ] );
	solve( 1 );
	assert.equal( delivered.length, 0, 'the other form\'s check changes nothing' );
	solve( 0 );
	assert.deepEqual( delivered.map( ( d ) => [ d.submitter, d.token ] ), [ [ login, 'token.2' ] ], 'as its own button would, with the token' );
	assert.equal( notes[ 0 ].hidden, true );
	wait();
	assert.equal( delivered.length, 1, 'the time limit does not send it again' );
} );

test( 'a form whose check is done is sent at once', () => {
	const { forms, delivered, send } = page();
	send( forms[ 0 ], button( forms[ 0 ] ) );
	assert.equal( delivered.length, 1 );
} );

test( 'a form is never held for good', () => {
	const { forms, delivered, checks, send, wait } = page( { slow: true } );
	send( forms[ 0 ] );
	checks[ 'cf-0' ][ 'error-callback' ]( '300010' );
	assert.equal( delivered.length, 0, 'the widget tries again by itself' );
	wait();
	assert.deepEqual( delivered.map( ( d ) => d.token ), [ '' ], 'the site decides' );
} );

test( 'a slow check gets 30 seconds, a failed one 15', () => {
	const slow = page( { slow: true } );
	slow.send( slow.forms[ 0 ] );
	slow.later( 29000 );
	assert.equal( slow.delivered.length, 0 );
	slow.later( 1000 );
	assert.equal( slow.delivered.length, 1 );

	const failed = page( { slow: true } );
	failed.send( failed.forms[ 0 ] );
	failed.later( 5000 );
	failed.checks[ 'cf-0' ][ 'error-callback' ]( '300010' );
	failed.later( 5000 );
	failed.checks[ 'cf-0' ][ 'error-callback' ]( '300010' );
	failed.later( 4000 );
	assert.equal( failed.delivered.length, 0 );
	failed.later( 1000 );
	assert.equal( failed.delivered.length, 1, '15 seconds in all, however often it fails' );

	failed.checks[ 'cf-1' ][ 'error-callback' ]( '300010' );
	failed.send( failed.forms[ 1 ] );
	failed.later( 15000 );
	assert.equal( failed.delivered.length, 2, 'failed before the button was pressed' );
} );

test( 'the time to tick the box does not count, and the limit starts after it', () => {
	const { forms, delivered, checks, send, later } = page( { slow: true } );
	send( forms[ 0 ] );
	later( 5000 );
	checks[ 'cf-0' ][ 'before-interactive-callback' ]();
	later( 60000 );
	assert.equal( delivered.length, 0 );
	checks[ 'cf-0' ][ 'after-interactive-callback' ]();
	later( 29000 );
	assert.equal( delivered.length, 0 );
	later( 1000 );
	assert.equal( delivered.length, 1, 'never held for good' );
} );

test( 'a box to tick waits for the visitor, and a second press lets the form go', () => {
	const { forms, delivered, checks, send, solve, wait, later } = page( { slow: true } );
	send( forms[ 0 ] );
	checks[ 'cf-0' ][ 'before-interactive-callback' ]();
	wait();
	assert.equal( delivered.length, 0, 'no time limit while Cloudflare asks' );
	later( 300 );
	send( forms[ 0 ] );
	assert.equal( delivered.length, 0, 'a double click is one press' );
	later( 5000 );
	send( forms[ 0 ] );
	assert.equal( delivered.length, 1 );

	checks[ 'cf-1' ][ 'before-interactive-callback' ]();
	send( forms[ 1 ] );
	wait();
	assert.equal( delivered.length, 1 );
	checks[ 'cf-1' ][ 'after-interactive-callback' ]();
	solve( 1 );
	assert.equal( delivered[ 1 ].form, forms[ 1 ], 'ticked: sent' );
} );

test( 'nothing is held when Cloudflare\'s script is blocked, or in a form without the widget', () => {
	const { forms, delivered, send, window } = page( { slow: true } );
	forms[ 1 ].querySelector = () => null;
	send( forms[ 1 ] );
	assert.equal( delivered.length, 1 );
	delete window.turnstile;
	send( forms[ 0 ] );
	assert.equal( delivered.length, 2 );
} );

test( 'a form sent before turnstile.js has loaded is held, then handed over', () => {
	const { arrive, loaded, forms, delivered, notes, send, solve, later } = page( { early: true, slow: true } );
	const login = button( forms[ 0 ] );
	send( forms[ 0 ], login );
	send( forms[ 0 ], login );
	assert.equal( delivered.length, 0 );
	assert.equal( notes.length, 1 );
	assert.equal( notes[ 0 ].textContent, 'waiting early' );
	later( 10000 );
	arrive();
	loaded();
	send( forms[ 0 ], login );
	assert.equal( delivered.length, 0, 'still held, by turnstile.js' );
	later( 5000 );
	solve( 0 );
	assert.deepEqual( delivered.map( ( d ) => [ d.submitter, d.token ] ), [ [ login, 'token.1' ] ], 'once, with its button and the token' );
	assert.deepEqual( [ notes.length, notes[ 0 ].hidden ], [ 1, true ], 'the same line, gone' );
	later( 60000 );
	assert.equal( delivered.length, 1 );
} );

test( 'the 30 seconds count from the button, whichever script holds the form', () => {
	const { arrive, loaded, forms, delivered, send, later } = page( { early: true, slow: true } );
	send( forms[ 0 ] );
	later( 20000 );
	arrive();
	loaded();
	later( 9000 );
	assert.equal( delivered.length, 0 );
	later( 1000 );
	assert.equal( delivered.length, 1 );
} );

test( 'without turnstile.js, or without Cloudflare\'s script, a held form goes when the page has loaded', () => {
	const alone = page( { early: true, slow: true } );
	alone.send( alone.forms[ 0 ], button( alone.forms[ 0 ] ) );
	alone.send( alone.forms[ 1 ] );
	assert.equal( alone.delivered.length, 0 );
	alone.loaded();
	assert.equal( alone.delivered.length, 2 );
	alone.send( alone.forms[ 0 ] );
	assert.equal( alone.delivered.length, 3, 'and is not held again' );

	const hanging = page( { early: true, slow: true } );
	hanging.send( hanging.forms[ 0 ] );
	hanging.later( 30000 );
	assert.equal( hanging.delivered.length, 1, 'never for good, even when the page never finishes loading' );

	const blocked = page( { early: true, slow: true } );
	delete blocked.window.turnstile;
	blocked.send( blocked.forms[ 0 ] );
	blocked.arrive();
	assert.equal( blocked.delivered.length, 0 );
	blocked.loaded();
	assert.equal( blocked.delivered.length, 1 );
} );

test( 'a widget that is not drawn yet has no token, whatever the others have', () => {
	const { arrive, loaded, forms, delivered, send, tokens, window } = page( { early: true, slow: true } );
	const answer = window.turnstile.getResponse;
	window.turnstile.getResponse = ( id ) => {
		assert.ok( id, 'Cloudflare throws, or answers for another widget' );
		return answer( id );
	};
	const render = window.turnstile.render;
	window.turnstile.render = () => undefined;
	arrive();
	send( forms[ 0 ] );
	assert.equal( delivered.length, 0, 'held' );
	window.turnstile.render = render;
	loaded();
	assert.deepEqual( { ...tokens }, {} );
} );
