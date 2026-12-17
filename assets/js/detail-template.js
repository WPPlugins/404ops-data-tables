/* global window, document, fetch, FormData */
/*
 * The detail-template editor (Display tab): insert chips, the extra
 * placeholder inserts, the variant slots, the no-code builder and a live
 * preview.
 *
 * NOTHING HERE SUBSTITUTES A VALUE. The chips and inserts only type tokens
 * into a body field at the caret; the builder only COMPOSES template text
 * from the closed vocabulary (compose() below writes tokens and literal
 * structure -- it never reads a row, a value or a template back); the
 * preview posts the fields' current text and the chosen row to
 * Ajax\DetailPreviewController, which runs the same server-side renderer a
 * visitor's detail uses, and this file shows what comes back. The grammar's
 * RENDERING lives in one place (Frontend\DetailTemplate) on purpose: a
 * preview with its own copy of it could disagree with the page.
 *
 * The server's HTML is already cleaned (the template allowlist, then
 * wp_kses_post()). It is still parsed through an inert <template> and moved
 * in, never assigned to the live element's innerHTML; server MESSAGES are set
 * as textContent.
 */
( function () {
	'use strict';

	var DEBOUNCE_MS = 400;

	/*
	 * Literal text the builder writes (a caption such as "Total Amount:") is
	 * escaped for the template: markup characters become entities, and so do
	 * braces -- `&#123;` is not a placeholder to the server's parser, so a
	 * label that happens to contain `{c1}` stays text.
	 */
	function literal( text ) {
		return String( text )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /\{/g, '&#123;' )
			.replace( /\}/g, '&#125;' );
	}

	var KEY = /^[a-zA-Z0-9_-]+$/;
	var LAYOUTS = [ '', 'o4dt-tpl-cols-2', 'o4dt-tpl-cols-3' ];
	var STYLES = [ '', 'lead', 'muted' ];
	var SUMMARY = /^\{children\.(count|(sum|avg|min|max):[a-zA-Z0-9_-]+)\}$/;

	/**
	 * The builder's whole output: template TEXT from a plain description.
	 * Every key, class and token is checked against the closed vocabulary
	 * here too (a tampered option cannot smuggle markup into the text), and
	 * the server's save gate checks it again.
	 *
	 * spec = { layout, card, fields: [ { key, label, hide, plain, style } ],
	 *          children, childrenOnlyIfAny, summary, summaryCaption }
	 */
	function compose( spec ) {
		var lines = [];
		var opened = [];
		var fields = ( spec && Array.isArray( spec.fields ) ) ? spec.fields : [];

		if ( spec.card ) {
			lines.push( '<div class="o4dt-tpl-card">' );
			opened.push( '</div>' );
		}
		if ( spec.layout && -1 !== LAYOUTS.indexOf( spec.layout ) ) {
			lines.push( '<div class="' + spec.layout + '">' );
			opened.push( '</div>' );
		}

		fields.forEach( function ( field ) {
			if ( ! field || ! KEY.test( field.key || '' ) ) {
				return;
			}
			var style = -1 !== STYLES.indexOf( field.style || '' ) && field.style ? ' class="o4dt-tpl-' + field.style + '"' : '';
			var inner = ( field.label ? '<strong>{' + field.key + ':label}</strong> ' : '' ) + '{' + field.key + ( field.plain ? '|text' : '' ) + '}';
			var line = '<p' + style + '>' + inner + '</p>';
			lines.push( field.hide ? '{?' + field.key + '}' + line + '{/?' + field.key + '}' : line );
		} );

		while ( opened.length ) {
			lines.push( opened.pop() );
		}

		if ( spec.summary && SUMMARY.test( spec.summary ) ) {
			lines.push( '<p class="o4dt-tpl-muted">' + ( spec.summaryCaption ? literal( spec.summaryCaption ) + ' ' : '' ) + spec.summary + '</p>' );
		}
		if ( spec.children ) {
			lines.push( spec.childrenOnlyIfAny ? '{?children}{children}{/?children}' : '{children}' );
		}

		return lines.join( '\n' );
	}

	function init() {
		var root = document.querySelector( '.o4dt-tpl-editor' );
		if ( ! root ) {
			return;
		}

		var textarea = root.querySelector( '[data-testid="csv-tables-detail-body"]' );
		var picker = root.querySelector( '[data-testid="csv-tables-detail-preview-row"]' );
		var pane = root.querySelector( '[data-testid="csv-tables-detail-preview"]' );
		var invalid = root.querySelector( '[data-testid="csv-tables-detail-invalid"]' );
		if ( ! textarea || ! pane ) {
			return;
		}

		var timer = null;
		var sequence = 0;
		// Inserts land in the body field the author was last in (the default
		// body, or a variant's).
		var lastField = textarea;

		[].forEach.call( root.querySelectorAll( 'textarea' ), function ( field ) {
			field.addEventListener( 'focus', function () {
				lastField = field;
			} );
		} );

		[].forEach.call( root.querySelectorAll( '[data-testid="csv-tables-detail-chip"]' ), function ( chip ) {
			chip.addEventListener( 'click', function () {
				insertAtCaret( lastField, chip.getAttribute( 'data-token' ) || '' );
			} );
		} );

		[].forEach.call( root.querySelectorAll( '[data-testid="csv-tables-detail-token"]' ), function ( button ) {
			button.addEventListener( 'click', function () {
				token( button );
			} );
		} );

		textarea.addEventListener( 'input', schedule );
		if ( picker ) {
			picker.addEventListener( 'change', schedule );
		}
		[].forEach.call( root.querySelectorAll( '[data-testid="csv-tables-detail-variant"] select, [data-testid="csv-tables-detail-variant"] input, [data-testid="csv-tables-detail-variant"] textarea' ), function ( field ) {
			field.addEventListener( 'input', schedule );
			field.addEventListener( 'change', schedule );
		} );

		builder( root.querySelector( '[data-testid="csv-tables-detail-builder"]' ) );

		/** One extra-placeholder insert: a fixed token, a column form, an aggregate, or a section that wraps the selection. */
		function token( button ) {
			var from = button.getAttribute( 'data-from' );
			if ( 'column' === from ) {
				var columns = root.querySelector( '[data-testid="csv-tables-detail-token-column"]' );
				var key = columns ? columns.value : '';
				if ( ! KEY.test( key ) ) {
					return;
				}
				var kind = button.getAttribute( 'data-kind' );
				if ( 'label' === kind ) {
					insertAtCaret( lastField, '{' + key + ':label}' );
				} else if ( 'if' === kind ) {
					wrapSelection( lastField, '{?' + key + '}', '{/?' + key + '}' );
				} else if ( 'unless' === kind ) {
					wrapSelection( lastField, '{!' + key + '}', '{/!' + key + '}' );
				}
				return;
			}
			if ( 'aggregate' === from ) {
				var menu = root.querySelector( '[data-testid="csv-tables-detail-token-aggregate"]' );
				if ( menu && SUMMARY.test( menu.value ) ) {
					insertAtCaret( lastField, menu.value );
				}
				return;
			}
			if ( button.hasAttribute( 'data-open' ) ) {
				wrapSelection( lastField, button.getAttribute( 'data-open' ) || '', button.getAttribute( 'data-close' ) || '' );
				return;
			}
			insertAtCaret( lastField, button.getAttribute( 'data-token' ) || '' );
		}

		function schedule() {
			if ( timer ) {
				window.clearTimeout( timer );
			}
			timer = window.setTimeout( preview, DEBOUNCE_MS );
		}

		function preview() {
			var ticket = ++sequence;
			var body = new FormData();
			body.append( 'action', 'ops404_dt_detail_preview' );
			body.append( '_wpnonce', root.getAttribute( 'data-nonce' ) || '' );
			body.append( 'table', root.getAttribute( 'data-table' ) || '' );
			body.append( 'row', picker && picker.value ? picker.value : '0' );
			body.append( 'body', textarea.value );
			[].forEach.call( root.querySelectorAll( '[data-testid="csv-tables-detail-variant"]' ), function ( slot, index ) {
				var column = slot.querySelector( '[data-testid="csv-tables-detail-variant-column"]' );
				var value = slot.querySelector( '[data-testid="csv-tables-detail-variant-value"]' );
				var text = slot.querySelector( '[data-testid="csv-tables-detail-variant-body"]' );
				body.append( 'variants[' + index + '][column]', column ? column.value : '' );
				body.append( 'variants[' + index + '][value]', value ? value.value : '' );
				body.append( 'variants[' + index + '][body]', text ? text.value : '' );
			} );

			fetch( window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( response ) {
					return response.json();
				} )
				.catch( function () {
					return null;
				} )
				.then( function ( response ) {
					// A slower, older answer must never overwrite a newer one.
					if ( ticket !== sequence ) {
						return;
					}
					show( response );
				} );
		}

		function show( response ) {
			var data = response && response.success && response.data ? response.data : null;
			if ( ! data ) {
				var failure = response && response.data && response.data.message ? response.data.message : ( root.getAttribute( 'data-failed' ) || '' );
				flag( [] );
				message( failure );
				return;
			}

			flag( Array.isArray( data.problems ) ? data.problems : ( Array.isArray( data.invalid ) ? data.invalid : [] ) );

			if ( 'ok' === data.status && data.html ) {
				var holder = document.createElement( 'template' );
				holder.innerHTML = data.html;
				pane.textContent = '';
				if ( data.applied ) {
					pane.appendChild( line( data.applied ) );
				}
				pane.appendChild( holder.content );
				return;
			}

			message( data.message || '' );
		}

		function line( text ) {
			var node = document.createElement( 'p' );
			node.className = 'description o4dt-tpl-applied';
			node.textContent = text;
			return node;
		}

		function message( text ) {
			pane.textContent = '';
			if ( ! text ) {
				return;
			}
			pane.appendChild( line( text ) );
		}

		// The invalid-placeholder line is the field's aria-describedby target:
		// text, not colour, says what is wrong.
		function flag( keys ) {
			if ( ! invalid ) {
				return;
			}
			if ( keys.length ) {
				invalid.textContent = ( root.getAttribute( 'data-invalid-prefix' ) || '' ) + ' ' + keys.join( ', ' );
				invalid.hidden = false;
				textarea.setAttribute( 'aria-invalid', 'true' );
			} else {
				invalid.textContent = '';
				invalid.hidden = true;
				textarea.removeAttribute( 'aria-invalid' );
			}
		}

		message( root.getAttribute( 'data-loading' ) || '' );
		preview();
	}

	/**
	 * The no-code builder: a field list the author orders with buttons (all
	 * native controls, so every step is keyboard operable and announced),
	 * composed by compose() into the chosen body field on "Write the
	 * template". Writing fires `input`, so the server preview re-renders the
	 * result -- the builder never shows a render of its own.
	 */
	function builder( panel ) {
		if ( ! panel ) {
			return;
		}

		var strings = {};
		try {
			strings = JSON.parse( panel.getAttribute( 'data-strings' ) || '{}' ) || {};
		} catch ( e ) {
			strings = {};
		}
		function say( key, value ) {
			var text = strings[ key ] || '';
			return undefined === value ? text : text.replace( '%s', value );
		}

		var list = panel.querySelector( '[data-testid="csv-tables-detail-builder-fields"]' );
		var column = panel.querySelector( '[data-testid="csv-tables-detail-builder-column"]' );
		var add = panel.querySelector( '[data-testid="csv-tables-detail-builder-add"]' );
		var write = panel.querySelector( '[data-testid="csv-tables-detail-builder-write"]' );
		var status = panel.querySelector( '[data-testid="csv-tables-detail-builder-status"]' );
		if ( ! list || ! column || ! add || ! write ) {
			return;
		}

		function announce( text ) {
			if ( status ) {
				status.textContent = text;
			}
		}

		function check( labelText, testid, checked ) {
			var label = document.createElement( 'label' );
			var box = document.createElement( 'input' );
			box.type = 'checkbox';
			box.checked = !! checked;
			box.setAttribute( 'data-testid', testid );
			label.appendChild( box );
			label.appendChild( document.createTextNode( ' ' + labelText + ' ' ) );
			return label;
		}

		function button( text, aria, testid, handler ) {
			var node = document.createElement( 'button' );
			node.type = 'button';
			node.className = 'button button-small';
			node.textContent = text;
			node.setAttribute( 'aria-label', aria );
			node.setAttribute( 'data-testid', testid );
			node.addEventListener( 'click', handler );
			return node;
		}

		add.addEventListener( 'click', function () {
			var option = column.options[ column.selectedIndex ];
			if ( ! option || ! KEY.test( option.value ) ) {
				return;
			}
			var name = option.getAttribute( 'data-label' ) || option.value;
			var item = document.createElement( 'li' );
			item.setAttribute( 'data-key', option.value );
			item.setAttribute( 'data-testid', 'csv-tables-detail-builder-field' );

			var title = document.createElement( 'strong' );
			title.textContent = name + ' ';
			item.appendChild( title );
			item.appendChild( check( say( 'showLabel' ), 'csv-tables-detail-builder-field-label', true ) );
			item.appendChild( check( say( 'hideEmpty' ), 'csv-tables-detail-builder-field-hide', true ) );
			item.appendChild( check( say( 'plain' ), 'csv-tables-detail-builder-field-plain', false ) );

			var styleLabel = document.createElement( 'label' );
			styleLabel.appendChild( document.createTextNode( say( 'style' ) + ' ' ) );
			var style = document.createElement( 'select' );
			style.setAttribute( 'data-testid', 'csv-tables-detail-builder-field-style' );
			[ [ '', 'normal' ], [ 'lead', 'lead' ], [ 'muted', 'muted' ] ].forEach( function ( pair ) {
				var choice = document.createElement( 'option' );
				choice.value = pair[ 0 ];
				choice.textContent = say( pair[ 1 ] );
				style.appendChild( choice );
			} );
			styleLabel.appendChild( style );
			item.appendChild( styleLabel );
			item.appendChild( document.createTextNode( ' ' ) );

			item.appendChild( button( say( 'upText' ), say( 'up', name ), 'csv-tables-detail-builder-up', function ( event ) {
				var previous = item.previousElementSibling;
				if ( previous ) {
					list.insertBefore( item, previous );
					event.currentTarget.focus();
				}
			} ) );
			item.appendChild( button( say( 'downText' ), say( 'down', name ), 'csv-tables-detail-builder-down', function ( event ) {
				var next = item.nextElementSibling;
				if ( next ) {
					list.insertBefore( next, item );
					event.currentTarget.focus();
				}
			} ) );
			item.appendChild( button( say( 'remText' ), say( 'remove', name ), 'csv-tables-detail-builder-remove', function () {
				// Focus never falls to <body>: it moves to a neighbour's remove
				// button, or back to "Add field".
				var neighbour = item.nextElementSibling || item.previousElementSibling;
				list.removeChild( item );
				announce( say( 'removed', name ) );
				var target = neighbour ? neighbour.querySelector( '[data-testid="csv-tables-detail-builder-remove"]' ) : null;
				( target || add ).focus();
			} ) );

			list.appendChild( item );
			announce( say( 'added', name ) );
		} );

		var armed = '';
		panel.addEventListener( 'input', function ( event ) {
			if ( event.target !== write ) {
				armed = '';
			}
		} );
		panel.addEventListener( 'change', function () {
			armed = '';
		} );

		write.addEventListener( 'click', function () {
			var fields = [];
			[].forEach.call( list.querySelectorAll( '[data-testid="csv-tables-detail-builder-field"]' ), function ( item ) {
				fields.push( {
					key: item.getAttribute( 'data-key' ) || '',
					label: flagged( item, 'csv-tables-detail-builder-field-label' ),
					hide: flagged( item, 'csv-tables-detail-builder-field-hide' ),
					plain: flagged( item, 'csv-tables-detail-builder-field-plain' ),
					style: valueOf( item, 'csv-tables-detail-builder-field-style' ),
				} );
			} );

			var summary = panel.querySelector( '[data-testid="csv-tables-detail-builder-summary"]' );
			var summaryOption = summary ? summary.options[ summary.selectedIndex ] : null;
			var spec = {
				layout: valueOf( panel, 'csv-tables-detail-builder-layout' ),
				card: flagged( panel, 'csv-tables-detail-builder-card' ),
				fields: fields,
				children: flagged( panel, 'csv-tables-detail-builder-children' ),
				childrenOnlyIfAny: flagged( panel, 'csv-tables-detail-builder-children-hide' ),
				summary: summary ? summary.value : '',
				summaryCaption: summaryOption ? summaryOption.getAttribute( 'data-label' ) || '' : '',
			};
			if ( ! fields.length && ! spec.children && ! spec.summary ) {
				announce( say( 'nothing' ) );
				return;
			}

			var targetMenu = panel.querySelector( '[data-testid="csv-tables-detail-builder-target"]' );
			var target = targetMenu ? document.getElementById( targetMenu.value ) : null;
			if ( ! target ) {
				return;
			}
			// No native dialog: a body that already has text needs a second,
			// deliberate press. The arming is cleared by ANY change in the
			// panel, so the second press always confirms what is on screen.
			if ( '' !== target.value.trim() && armed !== target.id ) {
				armed = target.id;
				announce( say( 'confirm' ) );
				return;
			}
			armed = '';
			target.value = compose( spec );
			target.dispatchEvent( new window.Event( 'input', { bubbles: true } ) );
			var targetName = targetMenu.options[ targetMenu.selectedIndex ] ? targetMenu.options[ targetMenu.selectedIndex ].textContent : '';
			announce( say( 'written', targetName ) );
		} );
	}

	function flagged( scope, testid ) {
		var node = scope.querySelector( '[data-testid="' + testid + '"]' );
		return !! ( node && node.checked );
	}

	function valueOf( scope, testid ) {
		var node = scope.querySelector( '[data-testid="' + testid + '"]' );
		return node ? node.value : '';
	}

	/** Types `text` into the field at the caret (or over the selection) and keeps the caret after it. */
	function insertAtCaret( field, text ) {
		var start = 'number' === typeof field.selectionStart ? field.selectionStart : field.value.length;
		var end = 'number' === typeof field.selectionEnd ? field.selectionEnd : start;
		field.value = field.value.slice( 0, start ) + text + field.value.slice( end );
		var caret = start + text.length;
		field.focus();
		field.setSelectionRange( caret, caret );
		field.dispatchEvent( new window.Event( 'input', { bubbles: true } ) );
	}

	/** Wraps the selection (or the caret) in a section's opening and closing tokens, caret inside. */
	function wrapSelection( field, open, close ) {
		var start = 'number' === typeof field.selectionStart ? field.selectionStart : field.value.length;
		var end = 'number' === typeof field.selectionEnd ? field.selectionEnd : start;
		var inner = field.value.slice( start, end );
		field.value = field.value.slice( 0, start ) + open + inner + close + field.value.slice( end );
		var caret = start + open.length + inner.length;
		field.focus();
		field.setSelectionRange( caret, caret );
		field.dispatchEvent( new window.Event( 'input', { bubbles: true } ) );
	}

	// The builder's composer is pure (a description in, template text out);
	// tests/js/detail-template-builder.test.cjs pins it through this seam.
	window.ops404DetailTemplateBuilder = { compose: compose };

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
