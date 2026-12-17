/* global window, document, fetch, FormData */
( function () {
	'use strict';

	// wp.i18n, guarded. The enqueue declares 'wp-i18n', so this is present in
	// practice; the fallback means an enqueue that ever loses that dependency
	// degrades to untranslated text instead of throwing and disabling the whole
	// grid.
	var i18n = ( window.wp && window.wp.i18n ) ? window.wp.i18n : null;
	var _n = i18n ? i18n._n : function ( single, plural, n ) { return 1 === n ? single : plural; };
	var sprintf = i18n && i18n.sprintf ? i18n.sprintf : function ( fmt, v ) { return fmt.replace( '%d', v ); };

	function post( grid, payload ) {
		var body = new FormData();
		body.append( 'action', 'ops404_dt_grid_save' );
		body.append( '_wpnonce', grid.getAttribute( 'data-nonce' ) );
		body.append( 'table', grid.getAttribute( 'data-table' ) );

		Object.keys( payload ).forEach( function ( key ) {
			var value = payload[ key ];
			if ( Array.isArray( value ) ) {
				value.forEach( function ( entry, i ) {
					if ( entry && 'object' === typeof entry ) {
						Object.keys( entry ).forEach( function ( k ) {
							body.append( key + '[' + i + '][' + k + ']', entry[ k ] );
						} );
						return;
					}
					// A scalar array entry -- delete_rows' plain row-id list --
					// goes in as a repeated plain field, matching how
					// GridController::delete_rows() reads $_POST['rows']: a flat
					// array, not an array of {row,col,value} objects like cells.
					body.append( key + '[]', entry );
				} );
				return;
			}
			body.append( key, value );
		} );

		clearError();

		return fetch( window.ajaxurl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} ).then( function ( r ) {
			// A refused write answers 500 with a JSON body, which is a
			// perfectly good response to parse -- so this does NOT check
			// r.ok. What it catches is a body that is not JSON at all.
			return r.json();
		} ).catch( function () {
			// Resolve rather than reject, with the shape the callers already
			// read. A rejected promise here would reach neither reload() nor
			// the cell handler, and the failure would be silent again.
			return { success: false };
		} );
	}

	function selectedRowIds( grid ) {
		var checked = grid.querySelectorAll( '.ops404-dt-row-select:checked' );

		return Array.prototype.map.call( checked, function ( box ) {
			var row = box.closest( 'tr' );

			return row ? row.getAttribute( 'data-row' ) : null;
		} ).filter( function ( id ) {
			return null !== id;
		} );
	}

	/*
	 * Panels, in place of the three window.prompt() calls and the
	 * window.confirm() this file used to make. The markup itself lives in
	 * Admin\DataGridTab::panels() -- see that method's docblock for why it is
	 * rendered in PHP rather than built here, and why none of its fields carry
	 * a name= attribute.
	 *
	 * Only ONE panel is ever open. Two open at once would put two competing
	 * primary actions on screen at the same time, which is the failure a modal
	 * at least prevents by force.
	 *
	 * ai_transform (dt#9) rides the same machinery: its markup is rendered by
	 * Admin\AiTransformPanel through the grid-toolbar action, and only what
	 * happens INSIDE the panel belongs to assets/js/ai-authoring.js.
	 */
	var PANELS = {
		add_column: 'ops404-dt-panel-add-column',
		find_replace: 'ops404-dt-panel-find-replace',
		delete_rows: 'ops404-dt-panel-delete-rows',
		ai_transform: 'ops404-dt-panel-ai-transform',
		ai_ask: 'ops404-dt-panel-ai-ask',
		ai_rules: 'ops404-dt-panel-ai-rules',
		merge_cells: 'ops404-dt-panel-merge-cells'
	};

	/*
	 * Merge cells (dt#29). The request a merge or unmerge click sends, or
	 * null when there is nothing to send (no row ticked). Pure, and exposed
	 * on window.ops404DtGridMerge so tests/js can pin it without a page.
	 */
	function mergeRequest( mode, rows, from, to, discard ) {
		if ( ! rows || 0 === rows.length ) {
			return null;
		}

		if ( 'unmerge' === mode ) {
			return { op: 'set_cell_spans', mode: 'unmerge', rows: rows };
		}

		var payload = { op: 'set_cell_spans', mode: 'merge', rows: rows, from: from, to: to };
		if ( discard ) {
			payload.discard = '1';
		}

		return payload;
	}

	/*
	 * What a merge response means for the page: 'reload' on success,
	 * 'confirm' when the server asks before replacing values under the
	 * merge (it answers the count in data.confirm), 'error' otherwise.
	 */
	function mergeOutcome( response ) {
		if ( response && response.success ) {
			return 'reload';
		}

		if ( response && response.data && response.data.confirm > 0 ) {
			return 'confirm';
		}

		return 'error';
	}

	window.ops404DtGridMerge = { request: mergeRequest, outcome: mergeOutcome };

	function postMerge( grid, mode, discard ) {
		var payload = mergeRequest( mode, selectedRowIds( grid ), valueOf( 'ops404-dt-merge-from' ), valueOf( 'ops404-dt-merge-to' ), discard );
		var confirmBox = document.getElementById( 'ops404-dt-merge-confirm' );

		if ( null === payload ) {
			var panel = document.getElementById( PANELS.merge_cells );
			showError( { data: { message: panel ? panel.getAttribute( 'data-empty' ) : '' } } );
			return;
		}

		if ( confirmBox ) {
			confirmBox.hidden = true;
		}

		post( grid, payload ).then( function ( response ) {
			var outcome = mergeOutcome( response );
			if ( 'reload' === outcome ) {
				window.location.reload();
				return;
			}

			if ( 'confirm' === outcome && confirmBox ) {
				// textContent, never innerHTML -- the same rule showError()
				// keeps for every server sentence.
				document.getElementById( 'ops404-dt-merge-confirm-text' ).textContent = response.data.message;
				confirmBox.hidden = false;
				return;
			}

			showError( response );
		} );
	}

	function closePanels( toolbar ) {
		Object.keys( PANELS ).forEach( function ( key ) {
			var panel = document.getElementById( PANELS[ key ] );
			if ( panel ) {
				panel.hidden = true;
			}
		} );

		if ( toolbar ) {
			Array.prototype.forEach.call(
				toolbar.querySelectorAll( '[data-panel]' ),
				function ( button ) {
					button.setAttribute( 'aria-expanded', 'false' );
				}
			);
		}
	}

	/*
	 * Fills the delete panel with the count of ticked rows, and reveals its
	 * confirm button only when there is something to delete.
	 *
	 * The count sentence is a REAL plural through wp.i18n._n(), not the
	 * 'row(s)' hack: languages with more than two plural forms cannot be
	 * served by a parenthesised s, and the number has to sit in a placeholder
	 * so a translator can move it. This is the one string in these panels that
	 * cannot be rendered in PHP, because it depends on a selection the server
	 * never sees.
	 *
	 * textContent, never innerHTML: the sentence is built from a translation
	 * a site's own language pack supplies, and assigning that to innerHTML
	 * would make every translator's .po file an injection point into an
	 * administrator's screen.
	 */
	function describeSelection( grid, panel ) {
		var ids = selectedRowIds( grid );
		var count = document.getElementById( 'ops404-dt-delete-count' );
		var confirmButton = panel.querySelector( '[data-op="delete_rows"]' );

		if ( 0 === ids.length ) {
			confirmButton.hidden = true;

			return ids;
		}

		if ( count ) {
			count.textContent = sprintf(
				/* translators: %d: number of rows about to be deleted. */
				_n(
					'Delete %d row? This cannot be undone.',
					'Delete %d rows? This cannot be undone.',
					ids.length,
					'404ops-data-tables'
				),
				ids.length
			);
		}

		confirmButton.hidden = false;

		return ids;
	}

	function openPanel( grid, toolbar, key ) {
		var panel = document.getElementById( PANELS[ key ] );
		if ( ! panel ) {
			return;
		}

		var alreadyOpen = ! panel.hidden;
		closePanels( toolbar );

		if ( alreadyOpen ) {
			return; // A second click on the same toolbar button closes it.
		}

		if ( 'delete_rows' === key ) {
			describeSelection( grid, panel );
		}

		panel.hidden = false;

		var trigger = toolbar.querySelector( '[data-panel="' + key + '"]' );
		if ( trigger ) {
			trigger.setAttribute( 'aria-expanded', 'true' );
		}

		// Focus the first field, or the panel itself when it has none (the
		// delete panel is a confirmation, not an input). Without this a
		// keyboard user's focus stays on the toolbar button and the panel that
		// just appeared below it is somewhere they have to go and find.
		var field = panel.querySelector( 'input[type="text"]' );
		if ( field ) {
			field.focus();
			field.select();
		}
	}

	function valueOf( id ) {
		var field = document.getElementById( id );

		return field ? field.value : '';
	}

	/*
	 * Saved views (dt#19's boundary), on the Display tab.
	 *
	 * The view condition rows are plain server-rendered selects, so an admin
	 * who changes a row's COLUMN would otherwise be left holding the PREVIOUS
	 * column's operator menu -- and the save (Frontend\SavedViews::
	 * sanitize_for, correctly) drops an operator the chosen column's family
	 * does not offer. This repopulates the row's operator menu from the
	 * selected option's data-column-type (emitted by Admin\DisplayTab),
	 * keeping the operator already chosen when the new family still offers
	 * it. THE MENUS ARE THE GRAMMAR'S: text-family columns offer contains /
	 * equals / startsWith, numeric-family (number, currency, date, time)
	 * offer = > >= < <= -- exactly Frontend\FilterGrammar's two operator
	 * menus, which is what keeps every menu choice saveable. Scoped to the
	 * saved-views section: the filter-presets rows are dt#7's shipped surface
	 * and their behavior is deliberately untouched here.
	 *
	 * Initialised BEFORE the grid guard, like initColumnReorder(): the
	 * Display tab has no `.ops404-dt-grid`.
	 */
	var VIEW_OP_MENUS = {
		text:     [ 'contains', 'equals', 'startsWith' ],
		url:      [ 'contains', 'equals', 'startsWith' ],
		image:    [ 'contains', 'equals', 'startsWith' ],
		email:    [ 'contains', 'equals', 'startsWith' ],
		number:   [ 'eq', 'gt', 'gte', 'lt', 'lte' ],
		currency: [ 'eq', 'gt', 'gte', 'lt', 'lte' ],
		date:     [ 'eq', 'gt', 'gte', 'lt', 'lte' ],
		time:     [ 'eq', 'gt', 'gte', 'lt', 'lte' ]
	};

	var __ = i18n ? i18n.__ : function ( single ) { return single; };

	var VIEW_OP_LABELS = {
		contains:   __( 'contains', '404ops-data-tables' ),
		equals:     __( 'equals', '404ops-data-tables' ),
		startsWith: __( 'starts with', '404ops-data-tables' ),
		eq:         __( '=', '404ops-data-tables' ),
		gt:         __( '>', '404ops-data-tables' ),
		gte:        __( '>=', '404ops-data-tables' ),
		lt:         __( '<', '404ops-data-tables' ),
		lte:        __( '<=', '404ops-data-tables' )
	};

	function initViewOperatorMenus() {
		var section = document.querySelector( '[data-testid="csv-tables-saved-views"]' );
		if ( ! section ) {
			return;
		}

		section.addEventListener( 'change', function ( event ) {
			var column = event.target.closest( 'select[name*="[conditions]"][name*="[column]"]' );
			if ( ! column ) {
				return;
			}

			var chosen = column.options[ column.selectedIndex ];
			var menu   = VIEW_OP_MENUS[ chosen ? chosen.getAttribute( 'data-column-type' ) : '' ];
			var row    = column.closest( '.o4dt-view-condition' );
			var select = row ? row.querySelector( 'select[name*="[op]"]' ) : null;
			if ( ! menu || ! select ) {
				return;
			}

			var current = select.value;
			while ( select.firstChild ) {
				select.removeChild( select.firstChild );
			}
			menu.forEach( function ( op ) {
				var option = document.createElement( 'option' );
				option.value       = op;
				option.textContent = VIEW_OP_LABELS[ op ] || op;
				if ( op === current ) {
					option.selected = true;
				}
				select.appendChild( option );
			} );
		} );
	}

	/*
	 * Column reordering, on the Columns tab.
	 *
	 * Initialised BEFORE the grid guard below and independently of it: the
	 * Columns tab has no `.ops404-dt-grid`, so anything behind that early
	 * return is dead on this screen. Same file because the editor enqueues one
	 * script for all its tabs.
	 *
	 * Moving the `<tr>` is the entire operation. A form submits its fields in
	 * DOM order and `TableEditorSaveHandler::columns_from_post()` iterates
	 * them with `foreach`, so the row order IS the stored column order. The
	 * `name="columns[N]"` indices are deliberately NOT rewritten -- they are
	 * not what carries the order, and renumbering them would create a second
	 * source of truth for the same fact.
	 */
	function initColumnReorder() {
		var body = document.querySelector( '[data-testid="csv-tables-column-rows"]' );
		if ( ! body ) {
			return;
		}

		var status = document.querySelector( '[data-testid="csv-tables-column-order-status"]' );

		function announce( row ) {
			if ( ! status ) {
				return;
			}
			var rows = Array.prototype.slice.call( body.querySelectorAll( '[data-column-row]' ) );
			var name = row.querySelector( 'input[type="text"]' );
			// Read out of the live DOM rather than tracked in a variable: the
			// position after a move is the only number worth announcing, and
			// anything cached could disagree with what is on screen.
			status.textContent = ( name ? name.value : '' ) + ': ' + ( rows.indexOf( row ) + 1 ) + ' of ' + rows.length;
		}

		body.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '.ops404-dt-move' );
			if ( ! button ) {
				return;
			}

			var row = button.closest( '[data-column-row]' );
			if ( ! row ) {
				return;
			}

			if ( 'up' === button.getAttribute( 'data-move' ) ) {
				if ( row.previousElementSibling ) {
					body.insertBefore( row, row.previousElementSibling );
				}
			} else if ( row.nextElementSibling ) {
				body.insertBefore( row.nextElementSibling, row );
			}

			// Focus follows the row, not the position. Without this the button
			// the user just pressed has moved out from under the cursor and
			// focus falls back to the body, so a second press does nothing and
			// the control feels broken after exactly one use.
			button.focus();
			announce( row );
		} );

		var dragging = null;

		body.addEventListener( 'dragstart', function ( event ) {
			dragging = event.target.closest( '[data-column-row]' );
			if ( dragging && event.dataTransfer ) {
				event.dataTransfer.effectAllowed = 'move';
				// Firefox refuses to start a drag unless something is set.
				event.dataTransfer.setData( 'text/plain', '' );
			}
		} );

		body.addEventListener( 'dragover', function ( event ) {
			if ( ! dragging ) {
				return;
			}

			var over = event.target.closest( '[data-column-row]' );
			if ( ! over || over === dragging ) {
				return;
			}

			// preventDefault is what makes this a valid drop target at all --
			// without it the browser refuses the drop and the row snaps back.
			event.preventDefault();

			var rows  = Array.prototype.slice.call( body.querySelectorAll( '[data-column-row]' ) );
			var moved = rows.indexOf( dragging );
			var onto  = rows.indexOf( over );

			body.insertBefore( dragging, moved < onto ? over.nextElementSibling : over );
		} );

		body.addEventListener( 'drop', function ( event ) {
			event.preventDefault();
		} );

		body.addEventListener( 'dragend', function () {
			if ( dragging ) {
				announce( dragging );
			}
			dragging = null;
		} );
	}

	/*
	 * The per-cell style menu (P01 per-cell slice): right-click (or the
	 * keyboard menu key on a focused cell) opens the closed palette over the
	 * cell; a choice posts the set_cell_styles op for that one (row, column)
	 * and reloads, exactly like every other grid op. The current state is
	 * read from the CLOSED class map the server emitted -- preset names come
	 * from a fixed list here that mirrors Table\CellRule's palette, never
	 * from any attribute a page could have edited into free-form values.
	 */
	var CELL_PRESETS = [ 'good', 'warn', 'bad', 'highlight' ];
	var styleMenu = null;
	var styleTarget = null;

	function closeStyleMenu() {
		if ( styleMenu && ! styleMenu.hidden ) {
			styleMenu.hidden = true;
		}
		styleTarget = null;
	}

	function currentCellStyle( cell ) {
		var state = { style: '', bold: cell.classList.contains( 'o4dt-cf-bold' ) };

		CELL_PRESETS.forEach( function ( preset ) {
			if ( cell.classList.contains( 'o4dt-cf-' + preset ) ) {
				state.style = preset;
			}
		} );

		return state;
	}

	function openStyleMenu( grid, toolbar, cell, x, y ) {
		closePanels( toolbar );
		styleTarget = cell;
		styleMenu.hidden = false;

		// Clamp to the viewport: a menu past the edge is a menu that cannot
		// be reached with the mouse, and the bottom-right cells are where
		// right-clicks happen most.
		var box     = styleMenu.getBoundingClientRect();
		var maxLeft = window.innerWidth - box.width - 8;
		var maxTop  = window.innerHeight - box.height - 8;

		styleMenu.style.left = Math.max( 8, Math.min( x, maxLeft ) ) + 'px';
		styleMenu.style.top  = Math.max( 8, Math.min( y, maxTop ) ) + 'px';
	}

	function initCellStyleMenu( grid, toolbar ) {
		styleMenu = document.getElementById( 'ops404-dt-cell-style-menu' );
		if ( ! styleMenu ) {
			return;
		}

		grid.addEventListener( 'contextmenu', function ( event ) {
			var cell = event.target.closest( 'td[data-col]' );
			if ( ! cell ) {
				return;
			}

			event.preventDefault();
			openStyleMenu( grid, toolbar, cell, event.clientX, event.clientY );
		} );

		styleMenu.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-style], [data-style-bold], [data-style-clear]' );
			if ( ! button || ! styleTarget ) {
				return;
			}

			var row   = styleTarget.closest( 'tr' );
			var state = currentCellStyle( styleTarget );
			var next;

			if ( button.hasAttribute( 'data-style-clear' ) ) {
				next = { style: '', bold: false };
			} else if ( button.hasAttribute( 'data-style-bold' ) ) {
				next = { style: state.style, bold: ! state.bold };
			} else {
				var preset = button.getAttribute( 'data-style' );
				next = { style: CELL_PRESETS.indexOf( preset ) > -1 ? preset : '', bold: state.bold };
			}

			post( grid, {
				op: 'set_cell_styles',
				cells: [ {
					row: row.getAttribute( 'data-row' ),
					col: styleTarget.getAttribute( 'data-col' ),
					style: next.style,
					bold: next.bold ? '1' : ''
				} ]
			} ).then( reload );
		} );

		// Any click outside the menu dismisses it without acting -- the same
		// light dismissal the panels' Escape handler provides. The menu's
		// own clicks never reach this (they are inside the closest() guard).
		document.addEventListener( 'click', function ( event ) {
			if ( ! styleMenu.hidden && ! event.target.closest( '#ops404-dt-cell-style-menu' ) ) {
				closeStyleMenu();
			}
		} );
	}

	function init() {
		initColumnReorder();
		initViewOperatorMenus();

		var grid = document.querySelector( '.ops404-dt-grid' );
		if ( ! grid ) {
			return;
		}

		var toolbar = document.querySelector( '.ops404-dt-grid-toolbar' );
		initCellStyleMenu( grid, toolbar );
		if ( toolbar ) {
			toolbar.addEventListener( 'click', function ( event ) {
				var panelButton = event.target.closest( '[data-panel]' );
				if ( panelButton ) {
					openPanel( grid, toolbar, panelButton.getAttribute( 'data-panel' ) );
					return;
				}

				// Row visibility (dt#23 / P12): the selection the delete panel
				// reads, applied straight from the toolbar -- nothing is
				// destroyed, so nothing asks first.
				var visibilityButton = event.target.closest( '[data-visibility]' );
				if ( visibilityButton ) {
					var selected = selectedRowIds( grid );
					if ( 0 === selected.length ) {
						return;
					}
					post( grid, { op: 'set_row_visibility', rows: selected, hidden: visibilityButton.getAttribute( 'data-visibility' ) } ).then( reload );
					return;
				}

				var button = event.target.closest( '[data-op]' );
				if ( ! button ) {
					return;
				}

				// add_row is the only op still fired straight from the
				// toolbar: it needs no input and destroys nothing.
				post( grid, { op: button.getAttribute( 'data-op' ) } ).then( reload );
			} );
		}

		document.addEventListener( 'click', function ( event ) {
			if ( event.target.closest( '[data-panel-close]' ) ) {
				closePanels( toolbar );
				return;
			}

			// Merge panel buttons (dt#29) carry data-merge, not data-op: they
			// are panel actions of the one set_cell_spans op, not ops.
			var mergeButton = event.target.closest( '.ops404-dt-panel [data-merge]' );
			if ( mergeButton ) {
				var action = mergeButton.getAttribute( 'data-merge' );
				postMerge( grid, 'unmerge' === action ? 'unmerge' : 'merge', 'discard' === action );
				return;
			}

			var button = event.target.closest( '.ops404-dt-panel [data-op]' );
			if ( ! button ) {
				return;
			}

			var op = button.getAttribute( 'data-op' );

			if ( 'add_column' === op ) {
				var label = valueOf( 'ops404-dt-new-column' );
				if ( '' === label.trim() ) {
					// Focus rather than a dialog. The field is already on
					// screen with its label beside it, so putting the cursor
					// in it says everything an alert would have.
					document.getElementById( 'ops404-dt-new-column' ).focus();
					return;
				}
				post( grid, { op: 'add_column', label: label } ).then( reload );
				return;
			}

			if ( 'find_replace' === op ) {
				var find = valueOf( 'ops404-dt-find' );
				if ( '' === find ) {
					document.getElementById( 'ops404-dt-find' ).focus();
					return;
				}
				post( grid, { op: 'find_replace', find: find, replace: valueOf( 'ops404-dt-replace' ) } ).then( reload );
				return;
			}

			if ( 'delete_rows' === op ) {
				var ids = selectedRowIds( grid );
				if ( 0 === ids.length ) {
					return;
				}
				post( grid, { op: 'delete_rows', rows: ids } ).then( reload );
			}
		} );

		// Keep the open delete panel honest: ticking or unticking a row while
		// it is open must move the count it is showing, or the user confirms
		// against a number that is no longer true.
		grid.addEventListener( 'change', function ( event ) {
			if ( ! event.target.closest( '.ops404-dt-row-select' ) ) {
				return;
			}

			var panel = document.getElementById( PANELS.delete_rows );
			if ( panel && ! panel.hidden ) {
				describeSelection( grid, panel );
			}
		} );

		// Escape closes whichever panel is open, the one dialog affordance
		// worth keeping from the boxes these replaced -- and the per-cell
		// style menu with them.
		document.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key ) {
				closePanels( toolbar );
				closeStyleMenu();
			}
		} );

		// Commit a cell on blur, and only when it actually changed.
		grid.addEventListener( 'focusin', function ( event ) {
			var cell = event.target.closest( 'td[contenteditable]' );
			if ( cell ) {
				cell.dataset.original = cell.textContent;
			}
		} );

		grid.addEventListener( 'focusout', function ( event ) {
			var cell = event.target.closest( 'td[contenteditable]' );
			if ( ! cell || cell.textContent === cell.dataset.original ) {
				return;
			}

			var row = cell.closest( 'tr' );
			var original = cell.dataset.original;

			post( grid, {
				op: 'set_cells',
				cells: [ {
					row: row.getAttribute( 'data-row' ),
					col: cell.getAttribute( 'data-col' ),
					value: cell.textContent
				} ]
			} ).then( function ( response ) {
				if ( response && response.success ) {
					return;
				}

				// PUT THE OLD VALUE BACK. This is the only handler that does,
				// and it has to: the other ops reload the page, which redraws
				// from the database, but a cell commit leaves the typed text
				// sitting in the contenteditable cell. Leaving it there shows
				// the user a value the database does not have, for as long as
				// they stay on the page -- and it is the value they would
				// check against if they came back to verify the edit stuck.
				cell.textContent = original;
				showError( response );
			} );
		} );
	}

	/*
	 * Reload on success, SAY SO on failure.
	 *
	 * This used to be the success branch alone, so a write the server refused
	 * produced no reload and no message -- indistinguishable, from where the
	 * user sits, from a click that did not register. They click again, and
	 * again, on an operation that is not going to work.
	 */
	function reload( response ) {
		if ( response && response.success ) {
			window.location.reload();
			return;
		}

		showError( response );
	}

	/*
	 * The message comes from the server -- GridController sends one for every
	 * failure it reports -- with a fallback for the case the response never
	 * arrived as JSON at all (a PHP fatal, a proxy error page, an offline
	 * browser). Set as textContent, never innerHTML: it is a server string
	 * today, and the day someone echoes a table or column name into it, this
	 * line is what stops that being an injection.
	 */
	function showError( response ) {
		var region = document.getElementById( 'ops404-dt-grid-error' );
		if ( ! region ) {
			return;
		}

		var message = response && response.data && response.data.message
			? response.data.message
			: region.getAttribute( 'data-fallback' );

		region.textContent = message;
		region.hidden = false;
	}

	function clearError() {
		var region = document.getElementById( 'ops404-dt-grid-error' );
		if ( region ) {
			region.hidden = true;
			region.textContent = '';
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
