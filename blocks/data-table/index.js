/* global wp */
( function ( blocks, element, blockEditor, components, i18n ) {
	'use strict';

	var el = element.createElement;
	var __ = i18n.__;

	// Populated by PHP: Frontend\Block::localize_editor_data() (wp_localize_script(),
	// fired on enqueue_block_editor_assets) writes the real id/name of every
	// table here. Without it this array is always empty and the picker below
	// can only ever show its own placeholder option -- see that method's own
	// docblock for why this exists at all.
	var TABLES = ( window.ops404DataTablesBlock && window.ops404DataTablesBlock.tables ) || [];

	// Namespace is 'ops404', NOT the plugin's 404ops branding: WordPress's
	// client-side block-name validation (@wordpress/blocks) requires a name
	// to start with a LETTER and silently refuses to register one that
	// doesn't -- see Frontend\Block's own docblock for the live-browser
	// reproduction. The server-side PHP registry has no such rule, which is
	// why this is invisible to every PHPUnit test.
	blocks.registerBlockType( 'ops404/data-table', {
		edit: function ( props ) {
			var options = [ { label: __( 'Select a table…', '404ops-data-tables' ), value: 0 } ].concat(
				TABLES.map( function ( t ) {
					return { label: t.name, value: t.id };
				} )
			);

			return el(
				'div',
				blockEditor.useBlockProps(),
				el( components.SelectControl, {
					label: __( 'Table', '404ops-data-tables' ),
					value: props.attributes.tableId,
					options: options,
					onChange: function ( value ) {
						props.setAttributes( { tableId: parseInt( value, 10 ) || 0 } );
					}
				} ),
				// SelectControl's own `label`/`options` props and this text
				// node both go through React's normal element tree -- never
				// innerHTML -- so nothing here can inject markup regardless
				// of what a table's name contains.
				el( 'div', { className: 'o4dt-block-preview' },
					props.attributes.tableId
						? __( 'Table #', '404ops-data-tables' ) + props.attributes.tableId
						: __( 'Choose a table to embed.', '404ops-data-tables' )
				)
			);
		},
		save: function () {
			return null;
		}
	} );
}( wp.blocks, wp.element, wp.blockEditor, wp.components, wp.i18n ) );
