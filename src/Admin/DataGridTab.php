<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The spreadsheet-style data grid. `assets/js/editor.js` drives it against
 * `Ajax\GridController`.
 *
 * The toolbar fires `ops404_data_tables_grid_toolbar` so the Pro "Ask AI" panel
 * (Task 18) can attach without this class knowing the AI exists.
 *
 * @since 0.1.0
 */
final class DataGridTab {

	public const PAGE_SIZE = 50;

	private RowRepository $rows;

	public function __construct( RowRepository $rows ) {
		$this->rows = $rows;
	}

	/**
	 * Resolves a requested page number against how many rows there actually
	 * are.
	 *
	 * Pure, and separate from `render()`, because the arithmetic is the part
	 * that can be wrong in a way nobody notices: an off-by-one in `$pages`
	 * hides the last row of a table, and an unclamped `$paged` renders an
	 * empty grid that looks exactly like a table with no rows in it.
	 *
	 * CLAMPING IS NOT DEFENSIVE PADDING, it fixes a reachable bug.
	 * `assets/js/editor.js` finishes every grid operation with
	 * `window.location.reload()`, which keeps the current query string --
	 * `?paged=` included. Delete the last four rows on the final page of a
	 * 104-row table and the reload asks for page 3 of a table that now has
	 * two, and the user is looking at an empty grid with no way to tell that
	 * their rows are still there. Same shape for a page number typed or
	 * bookmarked by hand.
	 *
	 * `$pages` is never 0. An empty table is one empty page, not zero pages:
	 * `max( 1, ... )` is what stops "Page 1 of 0" and a `$paged` of 0.
	 *
	 * @return array{page:int,pages:int,offset:int}
	 */
	public static function paging( int $total, int $requested, int $page_size ): array {
		$page_size = max( 1, $page_size );
		$pages     = max( 1, (int) ceil( max( 0, $total ) / $page_size ) );
		$page      = min( max( 1, $requested ), $pages );

		return array(
			'page'   => $page,
			'pages'  => $pages,
			'offset' => ( $page - 1 ) * $page_size,
		);
	}

	public function render( TableDef $table ): void {
		if ( \Ops404DataTables\Sync\Sources::PRIVATE_JSON === $table->source_type() ) {
			echo '<p>' . esc_html__( 'This table mirrors a private API. Edit records in the source system, then refresh in Private API. The preview below is read-only.', '404ops-data-tables' ) . '</p>';
			$rows = $this->rows->page( $table->id(), $table->active_batch_id(), self::PAGE_SIZE, 0 );
			echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
			foreach ( $table->columns() as $column ) {
				echo '<th scope="col">' . esc_html( $column->label() ) . '</th>'; }
			echo '</tr></thead><tbody>';
			foreach ( $rows as $row ) {
				echo '<tr>';
				foreach ( $table->columns() as $column ) {
					echo '<td>' . esc_html( $row['data'][ $column->key() ] ?? '' ) . '</td>'; }
				echo '</tr>';
			}
			echo '</tbody></table></div><p>' . esc_html__( 'Showing at most 50 rows. Use the administrator Query tab to explore the full dataset.', '404ops-data-tables' ) . '</p>';
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only paging.
		$requested = isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1;

		$total  = $this->rows->count( $table->id(), $table->active_batch_id() );
		$paging = self::paging( $total, $requested, self::PAGE_SIZE );
		$rows   = $this->rows->page( $table->id(), $table->active_batch_id(), self::PAGE_SIZE, $paging['offset'] );

		echo '<div class="ops404-dt-grid-toolbar" data-testid="csv-tables-grid-toolbar">';
		echo '<button type="button" class="button" data-op="add_row" data-testid="csv-tables-grid-add-row">' . esc_html__( 'Add row', '404ops-data-tables' ) . '</button> ';

		// `data-panel`, NOT `data-op`. These three used to send their op
		// straight from the toolbar, collecting whatever input they needed
		// through window.prompt()/window.confirm() -- see this class's own
		// note on the panels below. They now open a panel, and it is the
		// panel's confirm button that carries the `data-op`.
		echo '<button type="button" class="button" data-panel="add_column" aria-expanded="false" aria-controls="ops404-dt-panel-add-column" data-testid="csv-tables-grid-add-column">' . esc_html__( 'Add column', '404ops-data-tables' ) . '</button> ';
		echo '<button type="button" class="button" data-panel="find_replace" aria-expanded="false" aria-controls="ops404-dt-panel-find-replace" data-testid="csv-tables-grid-find-replace">' . esc_html__( 'Find and replace', '404ops-data-tables' ) . '</button> ';
		// Deviation from task-7-brief.md's reference body (documented in
		// task-7-report.md): the pinned markup renders a
		// `.ops404-dt-row-select` checkbox in every row (below) but no button
		// and no editor.js handler ever read it -- a dead control by this
		// task's own Step 1 standard (see the Data-tab rows added to the
		// control-consumer map in the report), and the only UI path to
		// `GridController::delete_rows()`, which would otherwise be reachable
		// from nowhere. This button plus editor.js's `delete_rows` branch is
		// what makes the checkbox live.
		echo '<button type="button" class="button" data-panel="delete_rows" aria-expanded="false" aria-controls="ops404-dt-panel-delete-rows" data-testid="csv-tables-grid-delete">' . esc_html__( 'Delete selected', '404ops-data-tables' ) . '</button> ';

		// Row visibility (dt#23 / P12): hide the selected rows from visitors,
		// or show them again. Both act straight from the toolbar on the same
		// checkbox selection the delete panel reads -- they destroy nothing
		// (a hidden row stays here, in this grid and in the admin export), so
		// no confirmation panel is warranted.
		echo '<button type="button" class="button" data-visibility="1" data-testid="csv-tables-grid-hide-rows">' . esc_html__( 'Hide selected from visitors', '404ops-data-tables' ) . '</button> ';
		echo '<button type="button" class="button" data-visibility="0" data-testid="csv-tables-grid-show-rows">' . esc_html__( 'Show selected to visitors', '404ops-data-tables' ) . '</button> ';
		echo '<button type="button" class="button" data-panel="merge_cells" aria-expanded="false" aria-controls="ops404-dt-panel-merge-cells" data-testid="csv-tables-grid-merge">' . esc_html__( 'Merge cells', '404ops-data-tables' ) . '</button>';
		$hidden_rows = $table->hidden_rows();
		if ( ! $hidden_rows->is_empty() ) {
			echo ' <span class="description" data-testid="csv-tables-grid-hidden-count">' . esc_html(
				sprintf(
					/* translators: %d: number of rows hidden from visitors. */
					_n( '%d row is hidden from visitors.', '%d rows are hidden from visitors.', $hidden_rows->count(), '404ops-data-tables' ),
					$hidden_rows->count()
				)
			) . '</span>';
		}

		self::overlay_status( $table );

		/**
		 * Fires in the data grid's toolbar. Pro's "Ask AI" box attaches here.
		 *
		 * @param TableDef $table The table being edited.
		 */
		do_action( 'ops404_data_tables_grid_toolbar', $table );

		echo '</div>';

		// Both, in this order: the inline panels replaced the editor's
		// window.prompt()/confirm() calls and open in place under the toolbar
		// that triggered them, so they belong above the pager; the pager then
		// sits directly over the grid rows it pages.
		self::panels();
		self::merge_panel( $table );
		self::style_menu();

		// The grid's one error channel, and it has to be here in the markup
		// rather than built by the script: a save can fail on the very first
		// interaction, and a region the assistive technology has not seen
		// since page load is not reliably announced when it appears with text
		// already in it. Empty and present beats injected and unheard.
		//
		// role="alert" (not status) because this only ever carries one thing
		// -- a change the user believes they made that did not happen -- and
		// that must interrupt rather than wait for a pause.
		printf(
			// The kit's own error notice, not a new style: this says the same
			// kind of thing the redirect notices on the surrounding screens
			// say, so it must look identical to them. `hidden` needs no CSS
			// of its own -- `.o4o-notice` sets no `display`, so the UA rule
			// applies.
			'<div class="o4o-notice o4o-notice--error ops404-dt-grid-error" id="ops404-dt-grid-error" role="alert" hidden data-fallback="%s" data-testid="csv-tables-grid-error"></div>',
			// Used only when the response was not JSON at all -- a PHP fatal,
			// a proxy error page, a dropped connection. In that case the
			// server said nothing usable, so this must not claim to know
			// whether the change landed.
			esc_attr__( 'That change may not have been saved. Reload the page to see the table as it actually stands.', '404ops-data-tables' )
		);

		self::pagination( $table, $total, $paging, 'top' );

		printf(
			'<div class="ops404-dt-grid" data-testid="csv-tables-grid" data-table="%s" data-nonce="%s">',
			esc_attr( (string) $table->id() ),
			esc_attr( wp_create_nonce( \Ops404DataTables\Ajax\GridController::NONCE ) )
		);

		echo '<table class="widefat striped"><thead><tr><th scope="col"></th>';
		foreach ( $table->columns() as $col ) {
			echo '<th scope="col">' . esc_html( $col->label() ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		$merged = self::merged_cells( $table, $rows );

		foreach ( $rows as $row ) {
			$row_is_hidden = $table->hidden_rows()->contains( (int) $row['id'] );
			echo '<tr data-row="' . esc_attr( (string) $row['id'] ) . '"' . ( $row_is_hidden ? ' class="ops404-dt-row-hidden" data-hidden="1"' : '' ) . '>';
			// The column header above this checkbox (th scope="col") is
			// empty -- it only exists to keep the grid's columns aligned --
			// so it gives the checkbox no accessible name via table-header
			// association the way every other column in this grid gets one
			// from its own labelled <th>. aria-label supplies one directly.
			echo '<td><input type="checkbox" class="ops404-dt-row-select" aria-label="' . esc_attr__( 'Select row', '404ops-data-tables' ) . '" />' . ( $row_is_hidden ? '<br /><em class="description" data-testid="csv-tables-grid-row-hidden">' . esc_html__( 'Hidden', '404ops-data-tables' ) . '</em>' : '' ) . '</td>';
			foreach ( $table->columns() as $col ) {
				// The cell's per-cell style override (P01 per-cell slice),
				// straight from the column's stored map keyed by THIS row's
				// id. The fragment comes from CellStyle's closed class map
				// (the same names the front end paints) and is emitted only
				// when an override exists, so a table the admin never
				// hand-painted renders exactly the markup it always did.
				// The grid shows the OVERRIDES only -- conditional rules
				// evaluate on the front end's typed values at the render
				// seam; this grid is where overrides are authored, and it
				// shows exactly what was painted by hand.
				$override_class = null === $col->styles()->get( (int) $row['id'] ) ? '' : (string) $col->styles()->get( (int) $row['id'] )->css_class();
				$merge_role     = $merged[ (int) $row['id'] ][ $col->key() ] ?? '';
				if ( '' !== $merge_role ) {
					$override_class = trim( $override_class . ' ops404-dt-merged ops404-dt-merged--' . $merge_role );
				}
				printf(
					'<td contenteditable="true" data-col="%s"%s%s>%s</td>',
					esc_attr( $col->key() ),
					'' !== $override_class ? ' class="' . esc_attr( $override_class ) . '"' : '',
					'' !== $merge_role ? ' data-merge="' . esc_attr( $merge_role ) . '" title="' . esc_attr( 'lead' === $merge_role ? __( 'Merged cell: this value spans the cells beside or below it.', '404ops-data-tables' ) : __( 'Covered by a merged cell.', '404ops-data-tables' ) ) . '"' : '',
					esc_html( $row['data'][ $col->key() ] ?? '' )
				);
			}
			echo '</tr>';
		}

		echo '</tbody></table></div>';

		self::pagination( $table, $total, $paging, 'bottom' );
	}

	/**
	 * The editor's own pagination bar.
	 *
	 * `render()` has read `?paged` and offset by `PAGE_SIZE` since it was
	 * written, but nothing ever RENDERED a way to change it. On a table of
	 * any real size -- and this plugin's whole pitch is "no row caps" -- rows
	 * 51 and beyond could not be reached, edited or deleted from the editor
	 * at all. The only route to them was typing `&paged=2` into the address
	 * bar, which requires knowing the parameter exists.
	 *
	 * Rendered TWICE, above and below the grid, matching what WordPress does
	 * with `tablenav-top`/`tablenav-bottom` and for the same reason: a full
	 * page of 50 rows is taller than the viewport, so a single bar is always
	 * in the wrong place for half the reasons you want it. The two carry
	 * different `data-testid`s so an audit or an e2e assertion can tell them
	 * apart.
	 *
	 * Every link keeps `tab=data`. Dropping it would send the user back to
	 * `TableEditorScreen`'s default tab, so paging through a grid would
	 * silently leave the grid.
	 *
	 * The counts are monospace (`.o4o-num`) because they are machine values,
	 * which is the design language's one hard rule; the sentence around them
	 * is display face.
	 *
	 * @param array{page:int,pages:int,offset:int} $paging
	 */
	private static function pagination( TableDef $table, int $total, array $paging, string $position ): void {
		$testid = 'csv-tables-grid-pagination-' . $position;

		echo '<div class="ops404-dt-pagination" data-testid="' . esc_attr( $testid ) . '">';

		echo '<span class="ops404-dt-pagination__count">';
		printf(
			/* translators: 1: number of rows on this page, 2: total number of rows. Both are wrapped in markup by the caller. */
			esc_html__( 'Showing %1$s of %2$s rows', '404ops-data-tables' ),
			'<span class="o4o-num">' . esc_html( self::range_label( $total, $paging ) ) . '</span>',
			'<span class="o4o-num">' . esc_html( number_format_i18n( $total ) ) . '</span>'
		);
		echo '</span>';

		if ( $paging['pages'] > 1 ) {
			echo '<span class="ops404-dt-pagination__nav">';

			self::page_link( $table, $paging['page'] - 1, $paging['page'] > 1, __( 'Previous page', '404ops-data-tables' ), '&lsaquo;', $testid . '-prev' );

			echo '<span class="ops404-dt-pagination__where">';
			printf(
				/* translators: 1: current page number, 2: total number of pages. Both are wrapped in markup by the caller. */
				esc_html__( 'Page %1$s of %2$s', '404ops-data-tables' ),
				'<span class="o4o-num">' . esc_html( number_format_i18n( $paging['page'] ) ) . '</span>',
				'<span class="o4o-num">' . esc_html( number_format_i18n( $paging['pages'] ) ) . '</span>'
			);
			echo '</span>';

			self::page_link( $table, $paging['page'] + 1, $paging['page'] < $paging['pages'], __( 'Next page', '404ops-data-tables' ), '&rsaquo;', $testid . '-next' );

			echo '</span>';
		}

		echo '</div>';
	}

	/**
	 * "1-50", or "51-52" on a short last page. Empty tables read "0".
	 *
	 * @param array{page:int,pages:int,offset:int} $paging
	 */
	private static function range_label( int $total, array $paging ): string {
		if ( 0 === $total ) {
			return number_format_i18n( 0 );
		}

		$first = $paging['offset'] + 1;
		$last  = min( $total, $paging['offset'] + self::PAGE_SIZE );

		return $first === $last
			? number_format_i18n( $first )
			: number_format_i18n( $first ) . '-' . number_format_i18n( $last );
	}

	/**
	 * One step of the pager.
	 *
	 * A step with nowhere to go renders as a `<span>` with `aria-disabled`,
	 * NOT as a `<a>` styled to look dead: a disabled-looking link is still in
	 * the tab order and still navigates when a keyboard user presses it.
	 * The arrow itself is `aria-hidden` with the real label beside it in
	 * `.screen-reader-text`, because "&rsaquo;" is announced as punctuation
	 * or as nothing at all.
	 */
	private static function page_link( TableDef $table, int $page, bool $enabled, string $label, string $glyph, string $testid ): void {
		$inner = '<span aria-hidden="true">' . $glyph . '</span><span class="screen-reader-text">' . esc_html( $label ) . '</span>';

		if ( ! $enabled ) {
			echo '<span class="button ops404-dt-pagination__step" aria-disabled="true" data-testid="' . esc_attr( $testid ) . '">' . $inner . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $inner is assembled from two literals and an esc_html()'d label immediately above.
			return;
		}

		$url = Menu::page_url(
			Menu::SLUG_EDIT,
			array(
				'table' => $table->id(),
				'tab'   => 'data',
				'paged' => $page,
			)
		);

		echo '<a class="button ops404-dt-pagination__step" href="' . esc_url( $url ) . '" data-testid="' . esc_attr( $testid ) . '">' . $inner . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- as above.
	}

	/**
	 * The three inline panels that replaced this grid's browser dialogs.
	 *
	 * What they replaced: "Add column" called `window.prompt( 'Column name' )`,
	 * "Find and replace" called `window.prompt()` TWICE in a row, and "Delete
	 * selected" called `window.confirm()`. Four native dialogs on one screen.
	 * They are wrong here for four separate reasons, only the first of which is
	 * cosmetic:
	 *
	 *  1. A `prompt()` box is the operating system's, not the product's. It
	 *     carries the browser's chrome and the page's origin, in the middle of
	 *     an otherwise designed admin screen.
	 *  2. Its label CANNOT BE TRANSLATED as it was written. `'Column name'`,
	 *     `'Find'` and `'Replace with'` were bare JavaScript string literals
	 *     with no `__()` around them and no text domain, so they never entered
	 *     the `.pot` and were English on every site in the world. The delete
	 *     `confirm()` next to them was correctly translated, which is what
	 *     makes this an oversight rather than a decision.
	 *  3. It cannot be styled, cannot show a hint, cannot be corrected once
	 *     dismissed, and gives no way to review two related values together --
	 *     find-and-replace asked for its two halves in two SEPARATE dialogs,
	 *     so the user could never see what they were replacing and what they
	 *     were replacing it with at the same time.
	 *  4. Browsers increasingly suppress dialogs from a page the user has not
	 *     interacted with, or offer a "prevent this page from creating more
	 *     dialogs" checkbox that permanently disables the control for that
	 *     tab, with no way for the page to detect it happened.
	 *
	 * Rendered in PHP rather than built in JavaScript, deliberately: every
	 * string here goes through `esc_html__()` and lands in the `.pot`, which
	 * is exactly what the prompts could not do.
	 *
	 * NO `name=` ON ANY FIELD, and every button is `type="button"`. These
	 * panels sit INSIDE `TableEditorScreen`'s own `<form method="post">` --
	 * an editor tab cannot open a second form, because HTML does not nest
	 * them -- so a named field here would ride along with the next "Save
	 * changes" submission, and a default-type button would submit the form
	 * instead of running its op. Both are read by `assets/js/editor.js` by id,
	 * never by the server.
	 *
	 * `.o4o-danger` is NOT used for the delete panel, though this is a
	 * destructive confirmation. The design language spends inversion once, on
	 * irreversible confirmation, and this plugin's one irreversible action is
	 * deleting a whole table (`Admin\TablesListScreen`, which does use it).
	 * The ladder is rail, then rail plus inversion; a second inverted surface
	 * stops the first one meaning anything. Deleting selected rows gets the
	 * alarm rail on white.
	 */
	private static function panels(): void {
		echo '<div class="ops404-dt-panel" id="ops404-dt-panel-add-column" hidden data-testid="csv-tables-panel-add-column">';
		echo '<p><label for="ops404-dt-new-column">' . esc_html__( 'Column name', '404ops-data-tables' ) . '</label><br />';
		echo '<input type="text" id="ops404-dt-new-column" class="regular-text" autocomplete="off" /></p>';
		echo '<p><button type="button" class="button button-primary" data-op="add_column" data-testid="csv-tables-panel-add-column-go">' . esc_html__( 'Add column', '404ops-data-tables' ) . '</button> ';
		echo '<button type="button" class="button" data-panel-close="1" data-testid="csv-tables-panel-add-column-cancel">' . esc_html__( 'Cancel', '404ops-data-tables' ) . '</button></p>';
		echo '</div>';

		echo '<div class="ops404-dt-panel" id="ops404-dt-panel-find-replace" hidden data-testid="csv-tables-panel-find-replace">';
		echo '<p><label for="ops404-dt-find">' . esc_html__( 'Find', '404ops-data-tables' ) . '</label><br />';
		echo '<input type="text" id="ops404-dt-find" class="regular-text" autocomplete="off" /></p>';
		echo '<p><label for="ops404-dt-replace">' . esc_html__( 'Replace with', '404ops-data-tables' ) . '</label><br />';
		echo '<input type="text" id="ops404-dt-replace" class="regular-text" autocomplete="off" /></p>';
		echo '<p class="description">' . esc_html__( 'Every matching cell in this table is changed. Leave "Replace with" empty to clear the matches.', '404ops-data-tables' ) . '</p>';
		echo '<p><button type="button" class="button button-primary" data-op="find_replace" data-testid="csv-tables-panel-find-replace-go">' . esc_html__( 'Replace all', '404ops-data-tables' ) . '</button> ';
		echo '<button type="button" class="button" data-panel-close="1" data-testid="csv-tables-panel-find-replace-cancel">' . esc_html__( 'Cancel', '404ops-data-tables' ) . '</button></p>';
		echo '</div>';

		echo '<div class="ops404-dt-panel ops404-dt-panel--alarm" id="ops404-dt-panel-delete-rows" hidden data-testid="csv-tables-panel-delete-rows">';
		echo '<span class="o4o-rail o4o-rail--red" aria-hidden="true"></span>';
		echo '<div class="ops404-dt-panel__body">';
		// The default text covers the "nothing selected" case, which used to
		// be a click that did absolutely nothing -- editor.js returned early
		// on an empty selection with no dialog and no message, so the button
		// read as broken. editor.js replaces this sentence with a counted
		// one, through wp.i18n._n(), whenever at least one row is ticked.
		echo '<p id="ops404-dt-delete-count" data-testid="csv-tables-panel-delete-count">' . esc_html__( 'No rows are selected. Tick a row first.', '404ops-data-tables' ) . '</p>';
		echo '<p><button type="button" class="button" data-op="delete_rows" hidden data-testid="csv-tables-panel-delete-go">' . esc_html__( 'Delete selected rows', '404ops-data-tables' ) . '</button> ';
		echo '<button type="button" class="button" data-panel-close="1" data-testid="csv-tables-panel-delete-cancel">' . esc_html__( 'Cancel', '404ops-data-tables' ) . '</button></p>';
		echo '</div></div>';
	}

	/**
	 * Which cells on this page sit in a merge (dt#29): `row id => column key
	 * => 'lead'|'covered'`, so the grid -- which always shows the flat table
	 * -- marks the merges an admin can unmerge. Read from the same map the
	 * renderer draws.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,string>>
	 */
	private static function merged_cells( TableDef $table, array $rows ): array {
		$spans = $table->cell_spans();
		if ( $spans->is_empty() ) {
			return array();
		}

		$order = $table->columns()->keys();
		$at    = array_flip( $order );
		$out   = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			foreach ( $spans->for_row( $id ) as $col => $entry ) {
				if ( ! isset( $at[ $col ] ) ) {
					continue;
				}
				$lead               = ! ( is_array( $entry ) && isset( $entry['of'] ) );
				$out[ $id ][ $col ] = $lead ? 'lead' : 'covered';
				$width              = \Ops404DataTables\Table\CellSpans::columns_of( $entry );
				for ( $i = 1; $i < $width && isset( $order[ $at[ $col ] + $i ] ); $i++ ) {
					$out[ $id ][ $order[ $at[ $col ] + $i ] ] = 'covered';
				}
			}
		}

		return $out;
	}

	/**
	 * The merge panel (dt#29): merge the ticked rows across a column range,
	 * or unmerge every merge the ticked rows take part in. Same inline-panel
	 * rules as panels() above: no `name=`, `type="button"` only, read by
	 * `assets/js/editor.js` by id. The confirmation that a merge would clear
	 * values is rendered here too (hidden), never a native dialog.
	 */
	private static function merge_panel( TableDef $table ): void {
		printf( '<div class="ops404-dt-panel" id="ops404-dt-panel-merge-cells" hidden data-empty="%s" data-testid="csv-tables-panel-merge-cells">', esc_attr__( 'No rows are selected. Tick the rows to merge or unmerge first.', '404ops-data-tables' ) );
		echo '<p class="description">' . esc_html__( 'Tick the rows to merge (they must sit next to each other), then pick the columns. One row merges across columns; one column merges down rows; both make a block. The top-left value is kept: it fills the first column of every merged row, and the other merged cells are emptied.', '404ops-data-tables' ) . '</p><p>';
		foreach ( array(
			'from' => __( 'From column', '404ops-data-tables' ),
			'to'   => __( 'To column', '404ops-data-tables' ),
		) as $end => $label ) {
			printf( '<label for="ops404-dt-merge-%1$s">%2$s</label> <select id="ops404-dt-merge-%1$s" data-testid="csv-tables-panel-merge-%1$s">', esc_attr( $end ), esc_html( $label ) );
			foreach ( $table->columns() as $col ) {
				printf( '<option value="%1$s">%2$s</option>', esc_attr( $col->key() ), esc_html( $col->label() ) );
			}
			echo '</select> ';
		}
		echo '</p><p><button type="button" class="button button-primary" data-merge="merge" data-testid="csv-tables-panel-merge-go">' . esc_html__( 'Merge selected', '404ops-data-tables' ) . '</button> ';
		echo '<button type="button" class="button" data-merge="unmerge" data-testid="csv-tables-panel-unmerge-go">' . esc_html__( 'Unmerge selected', '404ops-data-tables' ) . '</button> ';
		echo '<button type="button" class="button" data-panel-close="1" data-testid="csv-tables-panel-merge-cancel">' . esc_html__( 'Cancel', '404ops-data-tables' ) . '</button></p>';
		echo '<div id="ops404-dt-merge-confirm" hidden data-testid="csv-tables-panel-merge-confirm"><p id="ops404-dt-merge-confirm-text"></p>';
		echo '<p><button type="button" class="button" data-merge="discard" data-testid="csv-tables-panel-merge-discard">' . esc_html__( 'Merge and replace those values', '404ops-data-tables' ) . '</button></p></div>';
		echo '</div>';
	}

	/**
	 * Overlay mode's one line in the toolbar (dt#29): edits here are kept
	 * over the source, and how many wait for review in Refresh rules.
	 */
	private static function overlay_status( TableDef $table ): void {
		if ( ! \Ops404DataTables\Edit\SourceGate::overlay_mode( $table ) ) {
			return;
		}

		$overlay = \Ops404DataTables\Table\SourceOverlay::from_array( $table->setting( \Ops404DataTables\Table\SourceOverlay::SETTING ) );
		$pending = count( $overlay->pending() );
		$column  = $table->columns()->get( $overlay->key_column() );

		echo ' <span class="description" data-testid="csv-tables-grid-overlay-status">' . esc_html(
			sprintf(
				/* translators: 1: key column label, 2: number of local edits kept. */
				_n( 'Edits here are kept over the source by "%1$s" (%2$d local edit).', 'Edits here are kept over the source by "%1$s" (%2$d local edits).', $overlay->count(), '404ops-data-tables' ),
				null !== $column ? $column->label() : $overlay->key_column(),
				$overlay->count()
			)
		) . '</span>';

		if ( $pending > 0 ) {
			printf(
				' <a href="%1$s" data-testid="csv-tables-grid-overlay-review">%2$s</a>',
				esc_url(
					Menu::page_url(
						Menu::SLUG_EDIT,
						array(
							'table' => $table->id(),
							'tab'   => SourceRulesTab::SLUG,
						)
					)
				),
				esc_html(
					sprintf(
						/* translators: %d: number of local edits waiting for review. */
						_n( '%d edit needs review', '%d edits need review', $pending, '404ops-data-tables' ),
						$pending
					)
				)
			);
		}
	}

	/**
	 * The per-cell style menu (P01 per-cell slice): the ADMIN's authoring
	 * surface for hand-painted cells. `assets/js/editor.js` opens it on a
	 * cell's contextmenu (right-click, or the keyboard's menu key on a
	 * focused cell), positioned at the pointer; a button posts the
	 * `set_cell_styles` op for that one (row, column) cell and reloads.
	 *
	 * The menu offers the CLOSED palette and nothing else -- the four
	 * presets conditional formatting uses, bold, and clear. There is no
	 * colour picker by design: every button here maps onto a class name
	 * `Table\CellRule`'s own map declares, so nothing a menu click carries
	 * can become markup. The keys are position-fixed (`data-style`), the
	 * labels are the translatable strings, and the two never mix. Each
	 * button also carries its own `data-testid`
	 * (`csv-tables-cell-style-{preset,bold,clear}`).
	 *
	 * Rendered in PHP like the panels above, for the same reasons: every
	 * string lands in the .pot, and the server owns the markup the script
	 * only positions and reveals.
	 */
	private static function style_menu(): void {
		echo '<div class="ops404-dt-cellmenu" id="ops404-dt-cell-style-menu" role="menu" aria-label="' . esc_attr__( 'Cell style', '404ops-data-tables' ) . '" hidden data-testid="csv-tables-cell-style-menu">';

		$presets = array(
			'good'      => __( 'Good', '404ops-data-tables' ),
			'warn'      => __( 'Warn', '404ops-data-tables' ),
			'bad'       => __( 'Bad', '404ops-data-tables' ),
			'highlight' => __( 'Highlight', '404ops-data-tables' ),
		);

		foreach ( $presets as $style => $label ) {
			printf(
				'<button type="button" class="button ops404-dt-cellmenu__item" role="menuitem" data-style="%1$s" data-testid="csv-tables-cell-style-%1$s"><span class="ops404-dt-cellmenu__swatch o4dt-cf-%1$s" aria-hidden="true"></span>%2$s</button>',
				esc_attr( $style ),
				esc_html( $label )
			);
		}

		echo '<button type="button" class="button ops404-dt-cellmenu__item" role="menuitem" data-style-bold data-testid="csv-tables-cell-style-bold">' . esc_html__( 'Bold', '404ops-data-tables' ) . '</button>';
		echo '<button type="button" class="button ops404-dt-cellmenu__item" role="menuitem" data-style-clear data-testid="csv-tables-cell-style-clear">' . esc_html__( 'Clear style', '404ops-data-tables' ) . '</button>';

		echo '</div>';
	}
}
