// assets/turnstile.js: each token is sent once. Run with: node --test "tests/js/*.test.mjs"
// The page, Cloudflare's script and jQuery are small stand-ins.

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync( new URL( '../../assets/turnstile.js', import.meta.url ), 'utf8' );

function box() {
	const attributes = {};
	return {
		getAttribute: ( name ) => attributes[ name ] ?? null,
		setAttribute: ( name, value ) => { attributes[ name ] = value; },
		parentNode: { insertBefore() {} },
		nextSibling: null,
		attributes,
	};
}

// A page with two forms, each with its own widget.
function page( { jQueryLate = false } = {} ) {
	const forms = [ box(), box() ].map( ( widget ) => ( { widget, querySelectorAll: ( selector ) => ( selector.includes( '[data-widget]' ) && ! widget.attributes[ 'data-widget' ] ? [] : [ widget ] ) } ) );
	const listeners = {};
	const tokens = {};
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
		addEventListener: ( name, listener ) => { listeners[ 'window:' + name ] = listener; },
		turnstile: {
			render: ( element ) => {
				const id = 'cf-' + forms.findIndex( ( form ) => form.widget === element );
				tokens[ id ] = 'token.' + ( ++issued );
				return id;
			},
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
	return { forms, tokens, listeners, window, ajax: ( data ) => ajaxComplete( {}, {}, { data } ) };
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
