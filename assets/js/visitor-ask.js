/**
 * The visitor "Ask about this table" form (dt#29, Frontend\VisitorAskWidget).
 *
 * The page carries no token: the first question fetches a fresh one from
 * GET <endpoint> (no-store), then POSTs {question, nonce} as JSON. An
 * expired token is fetched again once. Every answer is built with
 * createElement/textContent -- labels, values and the "Understood as" lines
 * are table data or server-built plan words, never markup.
 */
( function () {
	'use strict';

	function el( tag, text, className ) {
		var node = document.createElement( tag );
		if ( undefined !== text && null !== text ) {
			node.textContent = String( text );
		}
		if ( className ) {
			node.className = className;
		}
		return node;
	}

	function fill( template, values ) {
		return String( template ).replace( /%(\d+)\$s/g, function ( match, index ) {
			var value = values[ Number( index ) - 1 ];
			return undefined === value ? match : String( value );
		} );
	}

	function table( head, rows ) {
		var grid = el( 'table', null, 'o4dt-ask__table' );
		if ( head ) {
			var thead = el( 'thead' );
			var line = el( 'tr' );
			head.forEach( function ( label ) {
				line.appendChild( el( 'th', label ) );
			} );
			thead.appendChild( line );
			grid.appendChild( thead );
		}
		var body = el( 'tbody' );
		rows.forEach( function ( row ) {
			var line = el( 'tr' );
			row.forEach( function ( value ) {
				line.appendChild( el( 'td', value ) );
			} );
			body.appendChild( line );
		} );
		grid.appendChild( body );
		return grid;
	}

	/**
	 * @param {HTMLElement} container
	 * @param {Object} data    The public payload (Ai\VisitorAsk::public_payload()).
	 * @param {Object} strings Server-translated labels.
	 */
	function render( container, data, strings ) {
		container.replaceChildren();

		var heading = el( 'p' );
		heading.appendChild( el( 'strong', strings.understood ) );
		container.appendChild( heading );
		var list = el( 'ul' );
		( data.understood || [] ).forEach( function ( line ) {
			list.appendChild( el( 'li', line ) );
		} );
		container.appendChild( list );

		if ( 'count' === data.answer ) {
			container.appendChild( el( 'p', data.value, 'o4dt-ask__value' ) );
		} else if ( 'aggregate' === data.answer ) {
			var figure = el( 'p', data.label + ': ' );
			figure.appendChild( el( 'strong', '' === data.value ? strings.noValues : data.value, 'o4dt-ask__value' ) );
			container.appendChild( figure );
		} else if ( 'groups' === data.answer ) {
			container.appendChild( table( null, ( data.groups || [] ).map( function ( group ) {
				return [ group.label, group.value ];
			} ) ) );
		} else {
			container.appendChild( table( data.columns || [], data.rows || [] ) );
			if ( 0 === ( data.rows || [] ).length ) {
				container.appendChild( el( 'p', strings.noRows ) );
			}
			if ( data.truncated ) {
				container.appendChild( el( 'p', fill( strings.showing, [ ( data.rows || [] ).length, data.matched ] ) ) );
			}
		}

		container.appendChild( el( 'p', data.note, 'o4dt-ask__note' ) );
	}

	function init( root ) {
		var endpoint = root.getAttribute( 'data-endpoint' );
		var strings = {};
		try {
			strings = JSON.parse( root.getAttribute( 'data-strings' ) || '{}' );
		} catch ( e ) {
			strings = {};
		}
		var form = root.querySelector( '[data-o4dt-ask-form]' );
		var field = root.querySelector( '[data-o4dt-ask-question]' );
		var result = root.querySelector( '[data-o4dt-ask-result]' );
		var button = form.querySelector( 'button' );
		var token = null;

		function message( text ) {
			result.replaceChildren( el( 'p', text, 'o4dt-ask__message' ) );
		}

		function fetchToken() {
			return fetch( endpoint, { credentials: 'same-origin', cache: 'no-store' } ).then( function ( response ) {
				return response.json().then( function ( body ) {
					if ( ! response.ok || ! body.nonce ) {
						throw new Error( body && body.message ? body.message : strings.failed );
					}
					token = body.nonce;
					return token;
				} );
			} );
		}

		function post( question, retry ) {
			return ( token ? Promise.resolve( token ) : fetchToken() ).then( function ( nonce ) {
				return fetch( endpoint, {
					method: 'POST',
					credentials: 'same-origin',
					cache: 'no-store',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( { question: question, nonce: nonce } )
				} );
			} ).then( function ( response ) {
				return response.json().then( function ( body ) {
					if ( 403 === response.status && 'ask_token' === body.code && retry ) {
						token = null;
						return post( question, false );
					}
					if ( ! response.ok ) {
						throw new Error( body && body.message ? body.message : strings.failed );
					}
					return body;
				} );
			} );
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			var question = field.value.trim();
			if ( '' === question ) {
				field.focus();
				return;
			}
			button.disabled = true;
			message( strings.busy );
			post( question, true ).then( function ( data ) {
				render( result, data, strings );
			} ).catch( function ( error ) {
				message( error && error.message ? error.message : strings.failed );
			} ).then( function () {
				button.disabled = false;
			} );
		} );
	}

	function boot() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-o4dt-ask]' ), init );
	}

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = { render: render, fill: fill };
		return;
	}

	if ( 'loading' !== document.readyState ) {
		boot();
	} else {
		document.addEventListener( 'DOMContentLoaded', boot );
	}
}() );
