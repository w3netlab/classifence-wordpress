// assets/turnstile.js: each token is sent once. Run with: node --test "tests/js/*.test.mjs"
// The page, Cloudflare's script and jQuery are small stand-ins.

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync( new URL( '../../assets/turnstile.js', import.meta.url ), 'utf8' );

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
function page( { jQueryLate = false, widgets = [ box(), box() ] } = {} ) {
	const forms = widgets.map( ( widget ) => ( { widget, querySelectorAll: ( selector ) => ( selector.includes( '[data-widget]' ) && ! widget.attributes[ 'data-widget' ] ? [] : [ widget ] ) } ) );
	const listeners = {};
	const tokens = {};
	const sizes = {};
	const observers = [];
	const timers = [];
	const wait = () => timers.splice( 0 ).forEach( ( run ) => run() );
	let issued = 0;
	let ajaxComplete = null;
	const document = {
		readyState: 'complete',
		querySelectorAll: ( selector ) => forms.flatMap( ( form ) => form.querySelectorAll( selector ) ),
		createElement: () => ( { style: {}, setAttribute() {} } ),
		addEventListener: ( name, listener ) => { listeners[ name ] = listener; },
	};
	const window = {
		document,
		FormData,
		setInterval,
		clearInterval,
		setTimeout: ( run ) => { timers.push( run ); return timers.length; },
		clearTimeout: ( id ) => { timers[ id - 1 ] = () => {}; },
		getComputedStyle: ( element ) => element.look,
		ResizeObserver: class {
			constructor( callback ) { this.callback = callback; observers.push( this ); }
			observe() { this.watching = true; }
			disconnect() { this.watching = false; }
		},
		addEventListener: ( name, listener ) => { listeners[ 'window:' + name ] = listener; },
		turnstile: {
			render: ( element, { size } ) => {
				const id = 'cf-' + forms.findIndex( ( form ) => form.widget === element );
				sizes[ id ] = size;
				tokens[ id ] = 'token.' + ( ++issued );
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
	vm.runInNewContext( source, { window, document, FormData, encodeURIComponent } );
	if ( jQueryLate ) {
		window.jQuery = jQuery;
	}
	listeners[ 'window:load' ]();
	return { forms, tokens, sizes, observers, wait, listeners, window, ajax: ( data ) => ajaxComplete( {}, {}, { data } ) };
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
