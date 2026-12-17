/**
 * dt#9: AI authoring — the paste-anything import panel (Add New flow) and
 * the "Transform with AI..." panel (data grid, with its saved cleaning
 * recipes), against Ajax\AiAuthoringController.
 *
 * The rule this file exists to keep: the AI PROPOSES, the admin PREVIEWS,
 * and nothing is written until an explicit accept click. Every preview is
 * rendered with textContent (never innerHTML) — the values on screen are
 * model output and table data, and neither is markup.
 */
/* global window, document, fetch, FormData */
( function () {
	'use strict';

	var i18n = ( window.wp && window.wp.i18n ) ? window.wp.i18n : null;
	var __ = i18n ? i18n.__ : function ( s ) { return s; };
	var sprintf = i18n && i18n.sprintf ? i18n.sprintf : function ( fmt ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return fmt.replace( /%(\d+\$)?[sd]/g, function ( m, pos ) {
			var idx = pos ? parseInt( pos, 10 ) - 1 : args.indexOf( undefined );
			return args[ idx ] !== undefined ? args[ idx ] : '';
		} );
	};

	function el( tag, className ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		return node;
	}

	function textCell( tag, value ) {
		var node = el( tag );
		node.textContent = value;
		return node;
	}

	function post( root, payload ) {
		var body = new FormData();
		body.append( 'action', 'ops404_dt_ai_authoring' );
		body.append( '_wpnonce', root.getAttribute( 'data-nonce' ) );

		Object.keys( payload ).forEach( function ( key ) {
			body.append( key, payload[ key ] );
		} );

		return fetch( window.ajaxurl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} ).then( function ( r ) {
			return r.json();
		} ).catch( function () {
			return { success: false, data: null };
		} );
	}

	function status( root, message ) {
		var region = root.querySelector( '[data-ai-status]' );
		region.textContent = message;
		region.hidden = '' === message;
	}

	function fallback( root ) {
		var region = root.querySelector( '[data-ai-status]' );
		return region && region.getAttribute( 'data-fallback' ) ? region.getAttribute( 'data-fallback' ) : '';
	}

	function busy( button, on ) {
		if ( ! button ) {
			return;
		}
		button.disabled = on;
	}

	function actions( root, show ) {
		var strip = root.querySelector( '[data-ai-actions]' );
		if ( strip ) {
			strip.hidden = ! show;
		}
	}

	/**
	 * The proposal preview: the proposed columns as the header of ONE table
	 * whose body is the bounded row sample -- the admin reviews the exact
	 * rows accept() will write, then the counts and any rejected lines.
	 */
	function renderProposal( container, data ) {
		container.replaceChildren();

		var heading = el( 'p' );
		heading.append( textCell( 'strong', sprintf(
			/* translators: %s: table name proposed by the AI. */
			__( 'Proposed table: %s', '404ops-data-tables' ),
			data.name
		) ) );
		container.append( heading );

		var table = el( 'table', 'widefat striped' );
		var thead = el( 'thead' );
		var headRow = el( 'tr' );
		data.columns.forEach( function ( column ) {
			headRow.append( textCell( 'th', column.label + ' (' + column.type + ')' ) );
		} );
		thead.append( headRow );
		table.append( thead );

		var tbody = el( 'tbody' );
		data.preview_rows.forEach( function ( row ) {
			var tr = el( 'tr' );
			row.forEach( function ( value ) {
				tr.append( textCell( 'td', value ) );
			} );
			tbody.append( tr );
		} );
		table.append( tbody );
		container.append( table );

		var rowsNote = el( 'p' );
		rowsNote.append( textCell( 'span', sprintf(
			/* translators: 1: rows shown, 2: total rows proposed. */
			__( 'Previewing the first %1$s of %2$s proposed rows.', '404ops-data-tables' ),
			data.preview_rows.length,
			data.row_count
		) ) );
		container.append( rowsNote );

		if ( data.capped ) {
			container.append( textCell( 'p', sprintf(
				/* translators: %d: maximum rows an AI proposal may hold. */
				__( 'The proposal was capped at %d rows.', '404ops-data-tables' ),
				200
			) ) );
		}

		if ( data.rejected && data.rejected.length ) {
			var rejected = el( 'p' );
			rejected.append( textCell( 'span', sprintf(
				/* translators: %d: number of rejected rows. */
				__( '%d proposed rows were rejected as malformed:', '404ops-data-tables' ),
				data.rejected.length
			) ) );
			var list = el( 'ul' );
			data.rejected.forEach( function ( entry ) {
				var item = el( 'li' );
				item.textContent = sprintf( '#%s: %s', entry.line, entry.reason );
				list.append( item );
			} );
			rejected.append( list );
			container.append( rejected );
		}

		container.append( textCell( 'p', __( 'Nothing has been created yet. Review the proposal, then create the table — or discard it.', '404ops-data-tables' ) ) );

		container.hidden = false;
	}

	function initImport() {
		var root = document.querySelector( '[data-ai-import]' );
		if ( ! root ) {
			return;
		}

		var pasteField = root.querySelector( '[data-ai-paste]' );
		var nameField = root.querySelector( '[data-ai-name]' );
		var proposeButton = root.querySelector( '[data-ai-propose]' );
		var acceptButton = root.querySelector( '[data-ai-accept]' );
		var discardButton = root.querySelector( '[data-ai-discard]' );
		var preview = root.querySelector( '[data-ai-preview]' );

		var token = '';

		proposeButton.addEventListener( 'click', function () {
			busy( proposeButton, true );
			status( root, '' );

			post( root, {
				op: 'import_propose',
				paste: pasteField.value,
				name: nameField.value
			} ).then( function ( response ) {
				busy( proposeButton, false );

				if ( ! response.success ) {
					status( root, ( response.data && response.data.message ) ? response.data.message : fallback( root ) );
					return;
				}

				token = response.data.token;
				renderProposal( preview, response.data );
				actions( root, true );
			} );
		} );

		acceptButton.addEventListener( 'click', function () {
			busy( acceptButton, true );
			status( root, '' );

			post( root, {
				op: 'import_accept',
				token: token
			} ).then( function ( response ) {
				busy( acceptButton, false );

				if ( ! response.success ) {
					status( root, ( response.data && response.data.message ) ? response.data.message : fallback( root ) );
					return;
				}

				// The table exists; the redirect is the manual import's own
				// editor URL, notices included.
				window.location.href = response.data.redirect;
			} );
		} );

		discardButton.addEventListener( 'click', function () {
			token = '';
			preview.replaceChildren();
			preview.hidden = true;
			actions( root, false );
			status( root, '' );
		} );
	}

	/**
	 * Old -> new, one row per line — the review surface for a column
	 * transform. Only what the admin sees here can be applied.
	 */
	function renderTransform( container, data ) {
		container.replaceChildren();

		var note = el( 'p' );
		note.append( textCell( 'strong', sprintf(
			/* translators: 1: column label, 2: rows sampled out of the column total. */
			__( 'Proposed rewrite of "%1$s" — %2$s of %3$s rows.', '404ops-data-tables' ),
			data.column_label,
			data.sampled_rows,
			data.total_rows
		) ) );
		container.append( note );

		if ( data.preview_truncated ) {
			container.append( textCell( 'p', sprintf(
				/* translators: %d: rows shown in the preview. */
				__( 'Showing the first %d pairs.', '404ops-data-tables' ),
				data.preview_rows.length
			) ) );
		}

		// The batch (dt#29): a column longer than one sample is worked
		// through batch by batch, each previewed and applied on its own.
		if ( data.window_first > 1 || data.window_last < data.total_rows ) {
			container.append( textCell( 'p', sprintf(
				/* translators: 1: first row of the batch, 2: last row of the batch, 3: rows in the table. */
				__( 'This batch covers rows %1$s to %2$s of %3$s. Only these rows are in this transform; after you apply it you can preview the next batch.', '404ops-data-tables' ),
				data.window_first,
				data.window_last,
				data.total_rows
			) ) );
		} else if ( data.sampled_rows < data.total_rows ) {
			container.append( textCell( 'p', __( 'Blank cells are left as they are.', '404ops-data-tables' ) ) );
		}

		var table = el( 'table', 'widefat striped' );
		var thead = el( 'thead' );
		var headRow = el( 'tr' );
		headRow.append( textCell( 'th', __( 'Current value', '404ops-data-tables' ) ) );
		headRow.append( textCell( 'th', __( 'Proposed value', '404ops-data-tables' ) ) );
		thead.append( headRow );
		table.append( thead );

		var tbody = el( 'tbody' );
		data.preview_rows.forEach( function ( pair ) {
			var row = el( 'tr' );
			row.append( textCell( 'td', pair.old ) );
			row.append( textCell( 'td', pair.new ) );
			tbody.append( row );
		} );
		table.append( tbody );
		container.append( table );

		container.append( textCell( 'p', __( 'Nothing has been written yet.', '404ops-data-tables' ) ) );

		container.hidden = false;
	}

	/**
	 * The saved cleaning recipes list (dt#9). Built from the server's own
	 * view of the recipes (Ai\RecipeBook::view()) with textContent only -- a
	 * recipe's name and instruction are admin-typed text, never markup. A
	 * broken recipe says why and its Run button is disabled; the server
	 * refuses it as well.
	 */
	function renderRecipes( list, recipes ) {
		list.replaceChildren();

		if ( ! recipes || ! recipes.length ) {
			list.append( textCell( 'p', __( 'No saved recipes yet. Preview a transform, then save it as a recipe.', '404ops-data-tables' ) ) );
			return;
		}

		var items = el( 'ul', 'ops404-dt-ai-recipe-list' );

		recipes.forEach( function ( recipe ) {
			var item = el( 'li' );
			item.setAttribute( 'data-testid', 'csv-tables-ai-recipe' );

			item.append( textCell( 'strong', recipe.name ) );
			item.append( textCell( 'span', ' ' + sprintf(
				/* translators: 1: column label, 2: the recipe's plain-language instruction. */
				__( '(%1$s): %2$s', '404ops-data-tables' ),
				recipe.label,
				recipe.instruction
			) ) );

			if ( recipe.pending ) {
				var badge = textCell( 'span', __( 'To review: the data was refreshed since this recipe last ran.', '404ops-data-tables' ) );
				badge.className = 'o4o-chip o4o-chip-blue';
				badge.setAttribute( 'data-testid', 'csv-tables-ai-recipe-pending' );
				item.append( ' ', badge );
			}

			if ( recipe.broken ) {
				var why = textCell( 'span', recipe.broken );
				why.className = 'description';
				why.setAttribute( 'data-testid', 'csv-tables-ai-recipe-broken' );
				item.append( ' ', why );
			}

			var run = el( 'button', 'button' );
			run.type = 'button';
			run.textContent = __( 'Run', '404ops-data-tables' );
			run.disabled = !! recipe.broken;
			run.setAttribute( 'data-ai-recipe-run', recipe.id );
			run.setAttribute( 'data-testid', 'csv-tables-ai-recipe-run' );

			var edit = el( 'button', 'button-link' );
			edit.type = 'button';
			edit.textContent = __( 'Edit', '404ops-data-tables' );
			edit.setAttribute( 'data-ai-recipe-edit', recipe.id );
			edit.setAttribute( 'data-testid', 'csv-tables-ai-recipe-edit' );

			var remove = el( 'button', 'button-link button-link-delete' );
			remove.type = 'button';
			remove.textContent = __( 'Delete', '404ops-data-tables' );
			remove.setAttribute( 'data-ai-recipe-delete', recipe.id );
			remove.setAttribute( 'data-testid', 'csv-tables-ai-recipe-delete' );

			item.append( ' ', run, ' ', edit, ' ', remove );
			items.append( item );
		} );

		list.append( items );
	}

	/**
	 * The in-place edit form for one recipe (dt#29): name, column and
	 * instruction, pre-filled from the server's view. The column menu is the
	 * panel's own text-column list (data-columns), so a broken recipe can be
	 * re-aimed at a column that exists. Saving sends the recipe's `rev` back
	 * -- the server refuses an edit made from a stale copy -- and writes the
	 * recipe only: nothing is proposed or applied until Run and Apply.
	 * Built with textContent/value only; none of it is markup, and none of
	 * the fields carry a name= (the panel sits inside the editor's form).
	 */
	function recipeEditForm( recipe, columns ) {
		var form = el( 'div', 'ops404-dt-ai-recipe-edit' );
		form.setAttribute( 'data-ai-recipe-edit-form', recipe.id );
		form.setAttribute( 'data-testid', 'csv-tables-ai-recipe-edit-form' );

		function field( labelText, control ) {
			var label = el( 'label' );
			label.append( textCell( 'span', labelText ), ' ', control );
			var p = el( 'p' );
			p.append( label );
			form.append( p );
		}

		var name = el( 'input', 'regular-text' );
		name.type = 'text';
		name.maxLength = 80;
		name.value = recipe.name;
		name.setAttribute( 'data-ai-recipe-edit-name', '' );
		name.setAttribute( 'data-testid', 'csv-tables-ai-recipe-edit-name' );
		field( __( 'Recipe name', '404ops-data-tables' ), name );

		var column = el( 'select' );
		column.setAttribute( 'data-ai-recipe-edit-column', '' );
		column.setAttribute( 'data-testid', 'csv-tables-ai-recipe-edit-column' );
		columns.forEach( function ( entry ) {
			var option = el( 'option' );
			option.value = entry.key;
			option.textContent = entry.label;
			column.append( option );
		} );
		if ( columns.some( function ( entry ) {
			return entry.key === recipe.column;
		} ) ) {
			column.value = recipe.column;
		}
		field( __( 'Column', '404ops-data-tables' ), column );

		var instruction = el( 'input', 'regular-text' );
		instruction.type = 'text';
		instruction.maxLength = 300;
		instruction.value = recipe.instruction;
		instruction.setAttribute( 'data-ai-recipe-edit-instruction', '' );
		instruction.setAttribute( 'data-testid', 'csv-tables-ai-recipe-edit-instruction' );
		field( __( 'What should change?', '404ops-data-tables' ), instruction );

		var save = el( 'button', 'button' );
		save.type = 'button';
		save.textContent = __( 'Save recipe', '404ops-data-tables' );
		save.setAttribute( 'data-ai-recipe-edit-save', recipe.id );
		save.setAttribute( 'data-testid', 'csv-tables-ai-recipe-edit-save' );

		var cancel = el( 'button', 'button-link' );
		cancel.type = 'button';
		cancel.textContent = __( 'Cancel', '404ops-data-tables' );
		cancel.setAttribute( 'data-ai-recipe-edit-cancel', recipe.id );
		cancel.setAttribute( 'data-testid', 'csv-tables-ai-recipe-edit-cancel' );

		var actions = el( 'p' );
		actions.append( save, ' ', cancel );
		form.append( actions );
		form.append( textCell( 'p', __( 'Saving changes the recipe only. Nothing is run or written until you click Run and then Apply.', '404ops-data-tables' ) ) );

		return form;
	}

	function parseColumns( root ) {
		try {
			var parsed = JSON.parse( root.getAttribute( 'data-columns' ) || '[]' );
			return Array.isArray( parsed ) ? parsed.filter( function ( entry ) {
				return entry && 'string' === typeof entry.key && 'string' === typeof entry.label;
			} ) : [];
		} catch ( e ) {
			return [];
		}
	}

	function parseRecipes( root ) {
		try {
			var parsed = JSON.parse( root.getAttribute( 'data-recipes' ) || '[]' );
			return Array.isArray( parsed ) ? parsed : [];
		} catch ( e ) {
			return [];
		}
	}

	function initTransform() {
		var root = document.getElementById( 'ops404-dt-panel-ai-transform' );
		if ( ! root ) {
			return;
		}

		var columnField = root.querySelector( '[data-ai-column]' );
		var instructionField = root.querySelector( '[data-ai-instruction]' );
		var previewButton = root.querySelector( '[data-ai-transform-preview]' );
		var applyButton = root.querySelector( '[data-ai-transform-apply]' );
		var preview = root.querySelector( '[data-ai-preview]' );
		var saveStrip = root.querySelector( '[data-ai-recipe-save]' );
		var nameField = root.querySelector( '[data-ai-recipe-name]' );
		var saveButton = root.querySelector( '[data-ai-recipe-save-go]' );
		var recipeList = root.querySelector( '[data-ai-recipes]' );

		var token = '';
		// What the LAST successful preview was made from: a recipe saves
		// what the admin saw previewed, not whatever the fields hold now.
		var previewed = null;
		var recipes = parseRecipes( root );
		var textColumns = parseColumns( root );
		// The request that produced the current preview, and where its next
		// batch starts (dt#29): after an Apply, "Preview the next batch"
		// re-sends exactly that request with the next offset -- one explicit
		// click per batch, never an automatic advance.
		var lastRequest = null;
		var nextOffset = 0;
		var batchBar = el( 'p', 'ops404-dt-ai-batch' );
		batchBar.hidden = true;
		batchBar.setAttribute( 'data-testid', 'csv-tables-ai-transform-batch' );
		var nextButton = el( 'button', 'button' );
		nextButton.type = 'button';
		nextButton.textContent = __( 'Preview the next batch', '404ops-data-tables' );
		nextButton.setAttribute( 'data-ai-transform-next', '' );
		nextButton.setAttribute( 'data-testid', 'csv-tables-ai-transform-next' );
		var stopButton = el( 'button', 'button-link' );
		stopButton.type = 'button';
		stopButton.textContent = __( 'Stop here and reload the grid', '404ops-data-tables' );
		stopButton.setAttribute( 'data-ai-transform-stop', '' );
		stopButton.setAttribute( 'data-testid', 'csv-tables-ai-transform-stop' );
		batchBar.append( nextButton, ' ', stopButton );
		preview.parentNode.insertBefore( batchBar, preview.nextSibling );

		function propose( payload, button, onSuccess ) {
			busy( button, true );
			status( root, '' );
			batchBar.hidden = true;

			post( root, payload ).then( function ( response ) {
				busy( button, false );

				if ( ! response.success ) {
					status( root, ( response.data && response.data.message ) ? response.data.message : fallback( root ) );
					return;
				}

				lastRequest = payload;
				nextOffset = parseInt( response.data.next_offset, 10 ) || 0;
				onSuccess( response.data );
			} );
		}

		function showRecipes( list ) {
			recipes = list || [];
			if ( recipeList ) {
				renderRecipes( recipeList, recipes );
			}
		}

		function showSave( on ) {
			if ( saveStrip ) {
				saveStrip.hidden = ! on;
			}
		}

		function showPreview( data ) {
			token = data.token;
			renderTransform( preview, data );
			actions( root, true );
		}

		showRecipes( recipes );

		previewButton.addEventListener( 'click', function () {
			propose( {
				op: 'transform_propose',
				table: root.getAttribute( 'data-table' ),
				column: columnField.value,
				instruction: instructionField.value
			}, previewButton, function ( data ) {
				previewed = { column: data.column_key, instruction: data.instruction };
				showPreview( data );
				showSave( true );
			} );
		} );

		nextButton.addEventListener( 'click', function () {
			if ( ! lastRequest || nextOffset <= 0 ) {
				return;
			}
			var payload = {};
			Object.keys( lastRequest ).forEach( function ( key ) {
				payload[ key ] = lastRequest[ key ];
			} );
			payload.offset = nextOffset;
			propose( payload, nextButton, function ( data ) {
				showPreview( data );
				if ( data.recipes ) {
					showRecipes( data.recipes );
				}
			} );
		} );

		stopButton.addEventListener( 'click', function () {
			window.location.reload();
		} );

		if ( saveButton ) {
			nameField.addEventListener( 'keydown', function ( event ) {
				// Enter saves; it must never submit the editor's own form.
				if ( 'Enter' === event.key ) {
					event.preventDefault();
					saveButton.click();
				}
			} );

			saveButton.addEventListener( 'click', function () {
				if ( ! previewed ) {
					return;
				}

				busy( saveButton, true );
				status( root, '' );

				post( root, {
					op: 'recipe_save',
					table: root.getAttribute( 'data-table' ),
					name: nameField.value,
					column: previewed.column,
					instruction: previewed.instruction
				} ).then( function ( response ) {
					busy( saveButton, false );

					if ( ! response.success ) {
						status( root, ( response.data && response.data.message ) ? response.data.message : fallback( root ) );
						return;
					}

					nameField.value = '';
					showSave( false );
					showRecipes( response.data.recipes );
					status( root, __( 'Recipe saved. Run it any time to preview the same clean-up again.', '404ops-data-tables' ) );
				} );
			} );
		}

		if ( recipeList ) {
			recipeList.addEventListener( 'click', function ( event ) {
				var runButton = event.target.closest( '[data-ai-recipe-run]' );
				var deleteButton = event.target.closest( '[data-ai-recipe-delete]' );

				var editButton = event.target.closest( '[data-ai-recipe-edit]' );
				var editSave = event.target.closest( '[data-ai-recipe-edit-save]' );
				var editCancel = event.target.closest( '[data-ai-recipe-edit-cancel]' );

				if ( editButton ) {
					var target = recipes.filter( function ( r ) {
						return r.id === editButton.getAttribute( 'data-ai-recipe-edit' );
					} )[ 0 ];
					var item = editButton.closest( 'li' );
					if ( target && item && ! item.querySelector( '[data-ai-recipe-edit-form]' ) ) {
						item.append( recipeEditForm( target, textColumns ) );
					}
					return;
				}

				if ( editCancel ) {
					var open = editCancel.closest( '[data-ai-recipe-edit-form]' );
					if ( open ) {
						open.remove();
					}
					return;
				}

				if ( editSave ) {
					var form = editSave.closest( '[data-ai-recipe-edit-form]' );
					var editing = recipes.filter( function ( r ) {
						return r.id === editSave.getAttribute( 'data-ai-recipe-edit-save' );
					} )[ 0 ];
					if ( ! form || ! editing ) {
						return;
					}

					busy( editSave, true );
					status( root, '' );

					post( root, {
						op: 'recipe_edit',
						table: root.getAttribute( 'data-table' ),
						recipe: editing.id,
						rev: editing.rev || '',
						name: form.querySelector( '[data-ai-recipe-edit-name]' ).value,
						column: form.querySelector( '[data-ai-recipe-edit-column]' ).value,
						instruction: form.querySelector( '[data-ai-recipe-edit-instruction]' ).value
					} ).then( function ( response ) {
						busy( editSave, false );

						if ( ! response.success ) {
							// The form stays open with what was typed.
							status( root, ( response.data && response.data.message ) ? response.data.message : fallback( root ) );
							return;
						}

						showRecipes( response.data.recipes );
						status( root, __( 'Recipe updated. Nothing was run or written; click Run to preview it.', '404ops-data-tables' ) );
					} );
					return;
				}

				if ( runButton ) {
					var id = runButton.getAttribute( 'data-ai-recipe-run' );
					var recipe = recipes.filter( function ( r ) {
						return r.id === id;
					} )[ 0 ];

					// Pre-fill the form with what the recipe will propose, so
					// the screen says what is being previewed.
					if ( recipe ) {
						columnField.value = recipe.column;
						instructionField.value = recipe.instruction;
					}

					propose( {
						op: 'recipe_run',
						table: root.getAttribute( 'data-table' ),
						recipe: id
					}, runButton, function ( data ) {
						// The SAME preview and the same Apply button as a
						// hand-typed transform: running a recipe never writes.
						previewed = null;
						showSave( false );
						showPreview( data );
						showRecipes( data.recipes );
					} );
				} else if ( deleteButton ) {
					busy( deleteButton, true );
					status( root, '' );

					post( root, {
						op: 'recipe_delete',
						table: root.getAttribute( 'data-table' ),
						recipe: deleteButton.getAttribute( 'data-ai-recipe-delete' )
					} ).then( function ( response ) {
						busy( deleteButton, false );

						if ( ! response.success ) {
							status( root, ( response.data && response.data.message ) ? response.data.message : fallback( root ) );
							return;
						}

						showRecipes( response.data.recipes );
					} );
				}
			} );
		}

		applyButton.addEventListener( 'click', function () {
			busy( applyButton, true );
			status( root, '' );

			post( root, {
				op: 'transform_accept',
				token: token
			} ).then( function ( response ) {
				busy( applyButton, false );

				if ( ! response.success ) {
					status( root, ( response.data && response.data.message ) ? response.data.message : fallback( root ) );
					return;
				}

				// The counts ARE the outcome — a row changed since the
				// preview answers 'stale' and is skipped, never clobbered.
				status( root, sprintf(
					/* translators: 1: rows written, 2: rows skipped because they changed since the preview. */
					__( 'Applied: %1$s written, %2$s skipped (changed since the preview).', '404ops-data-tables' ),
					response.data.stored,
					response.data.stale + response.data.missing + response.data.error
				) );

				actions( root, false );
				showSave( false );
				preview.replaceChildren();
				preview.hidden = true;

				// A longer column (dt#29): the next batch is one explicit
				// click away -- never proposed by itself. The grid reloads
				// when the admin stops, or after the last batch.
				if ( nextOffset > 0 && lastRequest ) {
					batchBar.hidden = false;
					return;
				}

				window.setTimeout( function () {
					window.location.reload();
				}, 2000 );
			} );
		} );

		// The tables list's "recipes to review" link lands here with
		// ?ai_recipes=1: open the panel (through editor.js's own toggle, so
		// its one-open-panel rule holds) and bring the list into view.
		if ( recipeList && window.URLSearchParams && new window.URLSearchParams( window.location.search ).get( 'ai_recipes' ) ) {
			window.setTimeout( function () {
				var toggle = document.querySelector( '[data-panel="ai_transform"]' );
				if ( toggle && root.hidden ) {
					toggle.click();
				}
				recipeList.scrollIntoView( { block: 'center' } );
			}, 0 );
		}
	}

	/**
	 * The answer to a question (dt#9 surface 3). Everything below is built
	 * with textContent: the labels and values are table data and the plan
	 * words come from the server's validated plan -- none of it is markup. The
	 * "Understood as" list comes first because it is what was actually run.
	 */
	function renderAnswer( container, data ) {
		container.replaceChildren();
		container.hidden = false;

		var understood = el( 'div' );
		var heading = el( 'p' );
		heading.appendChild( textCell( 'strong', __( 'Understood as:', '404ops-data-tables' ) ) );
		understood.appendChild( heading );
		var list = el( 'ul' );
		( data.understood || [] ).forEach( function ( line ) {
			list.appendChild( textCell( 'li', line ) );
		} );
		understood.appendChild( list );
		container.appendChild( understood );

		if ( data.restated ) {
			var restated = textCell( 'p', sprintf(
				/* translators: %s: the AI's one-sentence restatement of the question. */
				__( 'The AI read your question as: %s', '404ops-data-tables' ),
				data.restated
			) );
			restated.className = 'description';
			container.appendChild( restated );
		}

		if ( 'count' === data.answer ) {
			var count = textCell( 'p', data.value );
			count.style.fontSize = '2em';
			count.setAttribute( 'data-testid', 'csv-tables-ai-ask-value' );
			container.appendChild( count );
		} else if ( 'aggregate' === data.answer ) {
			var figure = el( 'p' );
			figure.appendChild( textCell( 'span', data.label + ': ' ) );
			var number = textCell( 'strong', '' === data.value ? __( 'no values', '404ops-data-tables' ) : data.value );
			number.style.fontSize = '1.6em';
			number.setAttribute( 'data-testid', 'csv-tables-ai-ask-value' );
			figure.appendChild( number );
			container.appendChild( figure );
		} else if ( 'groups' === data.answer ) {
			var table = el( 'table', 'widefat striped' );
			var body = el( 'tbody' );
			( data.groups || [] ).forEach( function ( group ) {
				var line = el( 'tr' );
				line.appendChild( textCell( 'td', group.label ) );
				line.appendChild( textCell( 'td', group.value ) );
				body.appendChild( line );
			} );
			table.appendChild( body );
			container.appendChild( table );
		} else {
			var grid = el( 'table', 'widefat striped' );
			var head = el( 'thead' );
			var headRow = el( 'tr' );
			( data.columns || [] ).forEach( function ( label ) {
				headRow.appendChild( textCell( 'th', label ) );
			} );
			head.appendChild( headRow );
			grid.appendChild( head );
			var rows = el( 'tbody' );
			( data.rows || [] ).forEach( function ( row ) {
				var line = el( 'tr' );
				row.forEach( function ( value ) {
					line.appendChild( textCell( 'td', value ) );
				} );
				rows.appendChild( line );
			} );
			grid.appendChild( rows );
			container.appendChild( grid );

			if ( 0 === ( data.rows || [] ).length ) {
				container.appendChild( textCell( 'p', __( 'No rows match.', '404ops-data-tables' ) ) );
			}
			if ( data.truncated ) {
				container.appendChild( textCell( 'p', sprintf(
					/* translators: 1: rows shown, 2: rows that match. */
					__( 'Showing %1$s of %2$s matching rows.', '404ops-data-tables' ),
					data.rows.length,
					data.matched
				) ) );
			}
		}

		var note = textCell( 'p', sprintf(
			/* translators: 1: rows that matched the plan, 2: the read note (rows read, hidden rows left out). */
			__( '%1$s matching. %2$s', '404ops-data-tables' ),
			data.matched,
			data.note
		) );
		note.className = 'description';
		container.appendChild( note );

		renderChartProposal( container, data.chart );
	}

	/**
	 * dt#29: a chart an add-on proposed from a groups answer. Only a link to
	 * the table's Charts tab, where the definition arrives pre-filled for
	 * review and is saved by that tab's own Create chart -- nothing here
	 * writes. Or, when the answer cannot become a chart yet, the reason.
	 */
	function renderChartProposal( container, chart ) {
		if ( ! chart ) {
			return;
		}
		if ( ! chart.url ) {
			if ( chart.message ) {
				var why = textCell( 'p', chart.message );
				why.className = 'description';
				container.appendChild( why );
			}
			return;
		}
		var line = el( 'p' );
		var link = textCell( 'a', __( 'Review as a chart...', '404ops-data-tables' ) );
		link.className = 'button';
		link.href = chart.url;
		link.setAttribute( 'data-testid', 'csv-tables-ai-ask-chart' );
		line.appendChild( link );
		container.appendChild( line );
		( chart.notes || [] ).forEach( function ( text ) {
			var item = textCell( 'p', text );
			item.className = 'description';
			container.appendChild( item );
		} );
	}

	/**
	 * dt#29: the visitor opt-in beside the Ask panel. Saves the one table
	 * setting through op=visitor_ask_save; the answer is the stored,
	 * normalized value, shown back in the fields.
	 */
	function initVisitorSettings( root ) {
		var box = root.querySelector( '[data-visitor-ask]' );
		if ( ! box ) {
			return;
		}
		var enabled = box.querySelector( '[data-visitor-ask-enabled]' );
		var limit = box.querySelector( '[data-visitor-ask-limit]' );
		var save = box.querySelector( '[data-visitor-ask-save]' );
		var state = box.querySelector( '[data-visitor-ask-status]' );

		save.addEventListener( 'click', function () {
			busy( save, true );
			state.textContent = '';
			post( root, {
				op: 'visitor_ask_save',
				table: root.getAttribute( 'data-table' ),
				enabled: enabled.checked ? '1' : '0',
				daily_limit: limit.value
			} ).then( function ( response ) {
				busy( save, false );
				if ( ! response.success ) {
					state.textContent = ( response.data && response.data.message ) ? response.data.message : fallback( root );
					return;
				}
				enabled.checked = !! response.data.enabled;
				limit.value = String( response.data.daily_limit );
				state.textContent = response.data.enabled ? __( 'Saved. Visitors can ask about this table.', '404ops-data-tables' ) : __( 'Saved. Visitors cannot ask about this table.', '404ops-data-tables' );
			} );
		} );
	}

	function initAsk() {
		var root = document.getElementById( 'ops404-dt-panel-ai-ask' );
		if ( ! root ) {
			return;
		}

		var field = root.querySelector( '[data-ai-question]' );
		var button = root.querySelector( '[data-ai-ask-go]' );
		var result = root.querySelector( '[data-ai-preview]' );

		function ask() {
			busy( button, true );
			status( root, '' );

			post( root, {
				op: 'ask',
				table: root.getAttribute( 'data-table' ),
				question: field.value
			} ).then( function ( response ) {
				busy( button, false );

				if ( ! response.success ) {
					result.replaceChildren();
					result.hidden = true;
					status( root, ( response.data && response.data.message ) ? response.data.message : fallback( root ) );
					return;
				}

				renderAnswer( result, response.data );
			} );
		}

		button.addEventListener( 'click', ask );
		field.addEventListener( 'keydown', function ( event ) {
			// Enter asks; it must never submit some surrounding form.
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				ask();
			}
		} );

		initVisitorSettings( root );
	}

	var OPERATOR_WORDS = {
		equals: __( 'is', '404ops-data-tables' ),
		not_equals: __( 'is not', '404ops-data-tables' ),
		contains: __( 'contains', '404ops-data-tables' ),
		greater_than: __( 'is greater than', '404ops-data-tables' ),
		less_than: __( 'is less than', '404ops-data-tables' ),
		is_empty: __( 'is empty', '404ops-data-tables' ),
		is_not_empty: __( 'is not empty', '404ops-data-tables' )
	};

	function ruleTest( rule ) {
		return ( OPERATOR_WORDS[ rule.operator ] || rule.operator ) + ( '' === rule.value ? '' : ' "' + rule.value + '"' );
	}

	function rulePaint( rule ) {
		return rule.style + ( rule.bold ? ', ' + __( 'bold', '404ops-data-tables' ) : '' );
	}

	/** A final-list rule's status: kept, changed (and from what), or new. */
	function ruleStatus( rule ) {
		var status = rule.status || ( rule.existing ? 'existing' : 'new' );
		if ( 'changed' === status && rule.was ) {
			return sprintf(
				/* translators: %s: the rule before the change, e.g. 'is greater than "100" -> good'. */
				__( 'changed (was: %s)', '404ops-data-tables' ),
				ruleTest( rule.was ) + ' → ' + rulePaint( rule.was )
			);
		}
		return 'existing' === status ? __( 'already there', '404ops-data-tables' ) : __( 'new', '404ops-data-tables' );
	}

	/**
	 * The proposed highlight rules (dt#9 surface 4): one line per rule saying,
	 * in words, what it tests and how it paints -- with the number of cells it
	 * would paint -- then anything the server rejected. Existing rules are
	 * listed too, marked, because first-match-wins makes their order part of
	 * the meaning. Everything is textContent; nothing here is markup.
	 */
	function renderRules( container, data ) {
		container.replaceChildren();
		container.hidden = false;

		if ( data.restated ) {
			var restated = textCell( 'p', sprintf(
				/* translators: %s: the AI's one-sentence restatement of the request. */
				__( 'The AI read your request as: %s', '404ops-data-tables' ),
				data.restated
			) );
			restated.className = 'description';
			container.appendChild( restated );
		}

		var table = el( 'table', 'widefat striped' );
		var head = el( 'thead' );
		var headRow = el( 'tr' );
		[ __( 'Column', '404ops-data-tables' ), __( 'When the cell', '404ops-data-tables' ), __( 'Paint', '404ops-data-tables' ), __( 'Cells painted', '404ops-data-tables' ), '' ].forEach( function ( label ) {
			headRow.appendChild( textCell( 'th', label ) );
		} );
		head.appendChild( headRow );
		table.appendChild( head );

		var body = el( 'tbody' );
		( data.rules || [] ).forEach( function ( rule ) {
			var line = el( 'tr' );
			line.appendChild( textCell( 'td', rule.column ) );
			line.appendChild( textCell( 'td', ruleTest( rule ) ) );
			line.appendChild( textCell( 'td', rulePaint( rule ) ) );
			line.appendChild( textCell( 'td', String( rule.matches ) ) );
			line.appendChild( textCell( 'td', ruleStatus( rule ) ) );
			body.appendChild( line );
		} );
		table.appendChild( body );
		container.appendChild( table );

		// dt#29: rules the proposal removes, listed so a removal is never
		// silent -- they paint nothing once saved.
		if ( ( data.removed || [] ).length ) {
			var removedHeading = textCell( 'p', __( 'Removed:', '404ops-data-tables' ) );
			removedHeading.style.fontWeight = '600';
			container.appendChild( removedHeading );
			var removedList = el( 'ul' );
			removedList.setAttribute( 'data-testid', 'csv-tables-ai-rules-removed' );
			data.removed.forEach( function ( rule ) {
				removedList.appendChild( textCell( 'li', rule.column + ': ' + ruleTest( rule ) + ' → ' + rulePaint( rule ) ) );
			} );
			container.appendChild( removedList );
		}

		if ( ( data.rejected || [] ).length ) {
			var rejectedHeading = textCell( 'p', __( 'Left out:', '404ops-data-tables' ) );
			rejectedHeading.style.fontWeight = '600';
			container.appendChild( rejectedHeading );
			var list = el( 'ul' );
			data.rejected.forEach( function ( reason ) {
				list.appendChild( textCell( 'li', reason ) );
			} );
			container.appendChild( list );
		}

		var note = textCell( 'p', sprintf(
			/* translators: %s: rows the counts were taken over. */
			__( 'Counted over the %s rows a visitor can see. Rules on a column are checked in order and the first match paints.', '404ops-data-tables' ),
			data.total_rows
		) );
		note.className = 'description';
		container.appendChild( note );
	}

	function initRules() {
		var root = document.getElementById( 'ops404-dt-panel-ai-rules' );
		if ( ! root ) {
			return;
		}

		var field = root.querySelector( '[data-ai-instruction]' );
		var previewButton = root.querySelector( '[data-ai-rules-preview]' );
		var applyButton = root.querySelector( '[data-ai-rules-apply]' );
		var preview = root.querySelector( '[data-ai-preview]' );
		var token = '';

		function propose() {
			busy( previewButton, true );
			status( root, '' );

			post( root, {
				op: 'rules_propose',
				table: root.getAttribute( 'data-table' ),
				instruction: field.value
			} ).then( function ( response ) {
				busy( previewButton, false );

				if ( ! response.success ) {
					preview.replaceChildren();
					preview.hidden = true;
					actions( root, false );
					status( root, ( response.data && response.data.message ) ? response.data.message : fallback( root ) );
					return;
				}

				token = response.data.token;
				renderRules( preview, response.data );
				// An edit or removal is saved by the same one-shot accept;
				// the button says which kind of save it is.
				applyButton.textContent = response.data.edits ? __( 'Save these changes', '404ops-data-tables' ) : __( 'Add these rules', '404ops-data-tables' );
				actions( root, true );
			} );
		}

		previewButton.addEventListener( 'click', propose );
		field.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				propose();
			}
		} );

		applyButton.addEventListener( 'click', function () {
			busy( applyButton, true );
			status( root, '' );

			post( root, {
				op: 'rules_accept',
				token: token
			} ).then( function ( response ) {
				busy( applyButton, false );

				if ( ! response.success ) {
					status( root, ( response.data && response.data.message ) ? response.data.message : fallback( root ) );
					return;
				}

				status( root, sprintf(
					/* translators: 1: rules now stored on the touched columns, 2: columns touched. */
					__( 'Saved: %1$s rules across %2$s columns. Reloading...', '404ops-data-tables' ),
					response.data.rules,
					response.data.columns
				) );

				actions( root, false );
				preview.replaceChildren();
				preview.hidden = true;

				window.setTimeout( function () {
					window.location.reload();
				}, 1500 );
			} );
		} );
	}

	function init() {
		initImport();
		initTransform();
		initAsk();
		initRules();
	}

	if ( 'loading' !== document.readyState ) {
		init();
		return;
	}

	document.addEventListener( 'DOMContentLoaded', init );
}() );
