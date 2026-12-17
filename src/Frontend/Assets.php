<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Rest\TablesController;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Front-end asset registration.
 *
 * Assets are REGISTERED on wp_enqueue_scripts and ENQUEUED on demand by
 * `Renderer::render_table()`, so a page with no table ships neither file.
 *
 * The accent colour is one inline custom property on the wrapper. No per-table
 * stylesheet is ever generated -- N tables on a page means N inline
 * declarations, not N <style> blocks or N HTTP requests. Everything is local:
 * no CDN, no remote font, no remote image.
 *
 * @since 0.1.0
 */
final class Assets {

	public const HANDLE_CSS = 'ops404-data-tables';
	public const HANDLE_JS  = 'ops404-data-tables';

	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ), 5 );
	}

	public function register_assets(): void {
		// plugins_url() rather than OPS404_DATA_TABLES_URL . 'assets/...':
		// Admin\Menu::assets() already documents why (its own comment, verified
		// by reading it before writing this) -- PHPStan can only auto-discover
		// a define()'d constant when its value is a literal or a magic
		// constant. OPS404_DATA_TABLES_URL's value is plugin_dir_url(__FILE__),
		// a function call, so PHPStan cannot resolve it and reports "Constant
		// ... not found" wherever it is referenced. plugins_url() is the same
		// core mechanism plugin_dir_url() is built on, keyed off
		// OPS404_DATA_TABLES_FILE (value: __FILE__, a magic constant PHPStan
		// already resolves fine) -- the same fix already proven by
		// composer stan passing clean on Menu.php.
		wp_register_style(
			self::HANDLE_CSS,
			plugins_url( 'assets/css/table.css', OPS404_DATA_TABLES_FILE ),
			array(),
			OPS404_DATA_TABLES_VERSION
		);

		wp_register_script(
			self::HANDLE_JS,
			plugins_url( 'assets/js/table.js', OPS404_DATA_TABLES_FILE ),
			array(),
			OPS404_DATA_TABLES_VERSION,
			true
		);

		wp_localize_script(
			self::HANDLE_JS,
			'ops404DataTables',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				// The REST root for the P01 editing UI: tables.js appends
				// 'tables/<id>/rows...' to reach Frontend\EditController's
				// write surface. rest_url() (not a hand-built /wp-json
				// string) so subdirectory installs and plain permalinks
				// resolve exactly like every other REST client. No nonce
				// rides here -- EditController's own docblock explains why
				// the write surface is deliberately nonce-free at render
				// time; table.js fetches core's rest-nonce lazily, only for
				// visitors an EditSurface already marked as writers.
				'restRoot' => esc_url_raw( rest_url( TablesController::NAMESPACE_V1 . '/' ) ),
				// Per-user private views (dt#29): whether THIS request is a
				// logged-in one, so table.js asks the my-views route only
				// when it can answer. A boolean, never an identity or a
				// credential; the route itself re-checks everything.
				'loggedIn' => is_user_logged_in(),
				'strings'  => self::frontend_strings(),
			)
		);
	}

	/**
	 * Every user-facing string assets/js/table.js puts into the DOM for the
	 * fuzzy-search fallback and the combined-conditions filter builder (issue
	 * dt#7). table.js builds its DOM with createElement/textContent only, so
	 * these arrive as inert translated TEXT; the script has no English copy
	 * of its own to fall out of step with. Keys are the script's stable
	 * lookup names -- renaming one here without the matching change in
	 * table.js leaves an empty control label, which tests/js and e2e both
	 * catch.
	 *
	 * `rowsCount` is a sprintf-style template consumed with plain %1$d/%2$d
	 * replacement client-side; WordPress has no client-side i18n on a
	 * cacheable front end, so the substitution is literal and both
	 * placeholders are numbered (reorderable by a translator without
	 * breaking the fill).
	 *
	 * @return array<string,string>
	 */
	public static function frontend_strings(): array {
		return array(
			'filters'            => __( 'Filters', '404ops-data-tables' ),
			'addCondition'       => __( 'Add condition', '404ops-data-tables' ),
			'removeCondition'    => __( 'Remove condition', '404ops-data-tables' ),
			'combineLabel'       => __( 'Conditions must match', '404ops-data-tables' ),
			'combineAll'         => __( 'All', '404ops-data-tables' ),
			'combineAny'         => __( 'Any', '404ops-data-tables' ),
			'columnLabel'        => __( 'Column', '404ops-data-tables' ),
			'operatorLabel'      => __( 'Operator', '404ops-data-tables' ),
			'valueLabel'         => __( 'Value', '404ops-data-tables' ),
			'opContains'         => __( 'contains', '404ops-data-tables' ),
			'opNotContains'      => __( 'does not contain', '404ops-data-tables' ),
			'opEquals'           => __( 'equals', '404ops-data-tables' ),
			'opStartsWith'       => __( 'starts with', '404ops-data-tables' ),
			'opEmpty'            => __( 'is empty', '404ops-data-tables' ),
			'opNotEmpty'         => __( 'is not empty', '404ops-data-tables' ),
			'opEq'               => __( '=', '404ops-data-tables' ),
			'opGt'               => __( '>', '404ops-data-tables' ),
			'opGte'              => __( '>=', '404ops-data-tables' ),
			'opLt'               => __( '<', '404ops-data-tables' ),
			'opLte'              => __( '<=', '404ops-data-tables' ),
			// translators: 1: number of rows currently visible, 2: total number of rows in the table.
			'rowsCount'          => __( '%1$d of %2$d rows', '404ops-data-tables' ),
			'noMatches'          => __( 'No matching rows.', '404ops-data-tables' ),
			// Saved filter sets (dt#7 completion): the chips table.js builds
			// from the wrapper's data-filter-presets JSON. The chip's visible
			// text is the admin-chosen preset NAME; these are its accessible
			// furniture.
			'presetsLabel'       => __( 'Saved filter sets', '404ops-data-tables' ),
			'clearPreset'        => __( 'Clear the active filter set', '404ops-data-tables' ),
			// Saved views (dt#19's boundary): the selector table.js builds
			// from the wrapper's data-saved-views JSON. `viewsNone` is the
			// blank answer -- the table as configured, which clears what a
			// view applied.
			'viewsLabel'         => __( 'View', '404ops-data-tables' ),
			'viewsNone'          => __( 'Table default', '404ops-data-tables' ),
			// Per-user private views (dt#29): the visitor's own views, an
			// optgroup in the same selector, and the save/delete furniture.
			'myViewsLabel'       => __( 'My views', '404ops-data-tables' ),
			'saveView'           => __( 'Save this view', '404ops-data-tables' ),
			'saveViewName'       => __( 'View name', '404ops-data-tables' ),
			'saveViewGo'         => __( 'Save', '404ops-data-tables' ),
			'saveViewCancel'     => __( 'Cancel', '404ops-data-tables' ),
			'deleteMyView'       => __( 'Delete my view', '404ops-data-tables' ),
			'myViewSaved'        => __( 'View saved. Only you can see it.', '404ops-data-tables' ),
			'myViewDeleted'      => __( 'View deleted.', '404ops-data-tables' ),
			'myViewFailed'       => __( 'That view could not be saved.', '404ops-data-tables' ),
			// Inline cell editing (P01): every label the editing UI puts
			// into the DOM. `editColumnLabel` is a sprintf template whose
			// %s the script replaces literally with the column label (the
			// same literal-placeholder convention rowsCount follows -- no
			// client-side i18n exists on a cacheable front end).
			'addRow'             => __( 'Add row', '404ops-data-tables' ),
			'rowActionsLabel'    => __( 'Row actions', '404ops-data-tables' ),
			'deleteRowLabel'     => __( 'Delete row', '404ops-data-tables' ),
			'deleteConfirmLabel' => __( 'Confirm delete', '404ops-data-tables' ),
			// translators: %s: column label.
			'editColumnLabel'    => __( 'Edit %s', '404ops-data-tables' ),
			'conflictTitle'      => __( 'This row changed while you were editing it. Your change was not saved.', '404ops-data-tables' ),
			'conflictYours'      => __( 'Your value', '404ops-data-tables' ),
			'conflictTheirs'     => __( 'Current value', '404ops-data-tables' ),
			'conflictRetry'      => __( 'Save your version', '404ops-data-tables' ),
			'conflictCancel'     => __( 'Cancel', '404ops-data-tables' ),
			'saveFailed'         => __( 'That change could not be saved. The table is unchanged — try again.', '404ops-data-tables' ),
			'rowMissing'         => __( 'This row is no longer in the table.', '404ops-data-tables' ),
			// Spreadsheet editing mode (dt#17): the grid's toggle, toolbar and
			// honest summaries. The toggle only ever renders for an actor the
			// EditSurface config names an any-row writer ('editor'); the
			// summary's three numbers are the batch save's real outcome
			// counts. Both summary strings are numbered-placeholder templates
			// filled literally client-side (the rowsCount convention above --
			// no client-side i18n exists on a cacheable front end).
			'spreadsheetView'    => __( 'Spreadsheet view', '404ops-data-tables' ),
			'gridSave'           => __( 'Save changes', '404ops-data-tables' ),
			'gridDiscard'        => __( 'Discard changes', '404ops-data-tables' ),
			'gridUndo'           => __( 'Undo', '404ops-data-tables' ),
			// translators: 1: rows with uncommitted edits, 2: rows in the grid.
			'gridRowsChanged'    => __( '%1$d of %2$d rows changed', '404ops-data-tables' ),
			'gridNothingDirty'   => __( 'No changes to save.', '404ops-data-tables' ),
			// translators: 1: rows saved, 2: rows in conflict, 3: rows failed.
			'gridSummary'        => __( 'Saved: %1$d. Conflicts: %2$d. Failed: %3$d.', '404ops-data-tables' ),
			// translators: 1: cells the paste filled, 2: cells skipped (clipped or invalid).
			'gridPasteSummary'   => __( 'Pasted into %1$d cells; %2$d skipped.', '404ops-data-tables' ),
			// The page-scoped grid on a server-paged table (dt#29): what it
			// covers, and why the view controls pause while it is open.
			'gridPageNote'       => __( 'Spreadsheet view covers the rows on this page only. Paging, search, sorting and adding or deleting rows pause until you leave it.', '404ops-data-tables' ),
			'gridPageLocked'     => __( 'Leave the spreadsheet view first: it edits the rows on this page, and changing the page, search or sort would replace them.', '404ops-data-tables' ),
			// The export scope select (dt#20 remainder): what the CSV and
			// Copy buttons cover. "All matching rows" is the whole filtered
			// result -- today's behaviour and the default; "This page" is
			// exactly the rows on the visitor's current page. The choice
			// persists in the select for the browsing session, never in a
			// URL. Client-mode tables only: a server-mode embed holds one
			// page by design, so there is no second scope to offer it (see
			// table.js renderControls()).
			'exportScopeLabel'   => __( 'Rows', '404ops-data-tables' ),
			'exportScopeAll'     => __( 'All matching rows', '404ops-data-tables' ),
			'exportScopePage'    => __( 'This page', '404ops-data-tables' ),
			// The visitor rows-per-page chooser (dt#3): the select's visible
			// label, and the name of the "every row" choice (0) a client-mode
			// table may offer. The numeric choices need no string.
			'pageLengthLabel'    => __( 'Rows per page', '404ops-data-tables' ),
			'pageLengthAll'      => __( 'All', '404ops-data-tables' ),
			// The print view's header lines (dt#20 remainder): one line
			// stating the applied filters, one stating the row window, so a
			// printout carries its own provenance. sprintf-style templates
			// consumed with literal %1$s/%1$d replacement, the same
			// convention rowsCount follows.
			// translators: %s: the applied criteria, e.g. "Search: mow; Sorted by Price ascending".
			'printFiltersLabel'  => __( 'Filters: %1$s', '404ops-data-tables' ),
			'printNoFilters'     => __( 'No filters applied.', '404ops-data-tables' ),
			// translators: %s: the active search term.
			'printSearchPart'    => __( 'Search: %1$s', '404ops-data-tables' ),
			// translators: 1: sort columns, e.g. "Price ascending".
			'printSortPart'      => __( 'Sorted by %1$s', '404ops-data-tables' ),
			'sortAscending'      => __( 'ascending', '404ops-data-tables' ),
			'sortDescending'     => __( 'descending', '404ops-data-tables' ),
			// translators: 1: first row of the page, 2: last row, 3: matching rows.
			'printRowsLine'      => __( 'Rows %1$d–%2$d of %3$d.', '404ops-data-tables' ),
			// The parent-child link (dt#8 / P08): the disclosure affordance
			// table.js puts on a row whose drawer carries a linked child
			// section (client mode) and the failure line a server-mode
			// expansion fetch can end in. Same conventions as above:
			// translated TEXT only, filled literally, no client-side i18n.
			'showLinkedRows'     => __( 'Show linked rows', '404ops-data-tables' ),
			'hideLinkedRows'     => __( 'Hide linked rows', '404ops-data-tables' ),
			'linkedRowsError'    => __( 'Linked rows could not be loaded.', '404ops-data-tables' ),
			// The same disclosure on a TEMPLATE-ONLY table (a detail body
			// template, no linked child table): its drawer holds the row's
			// details, not linked rows, so it is named for what it opens.
			'showDetails'        => __( 'Show details', '404ops-data-tables' ),
			'hideDetails'        => __( 'Hide details', '404ops-data-tables' ),
			'detailsError'       => __( 'The details could not be loaded.', '404ops-data-tables' ),
			// The detail modal (dt#8 remainder / P08): the dialog's only piece
			// of client-built furniture is its close control. Same conventions
			// as above -- translated TEXT only, no client-side i18n.
			'modalClose'         => __( 'Close', '404ops-data-tables' ),
			// Child-row editing in the parent detail (dt#8's named deferral):
			// the linked-rows section's create affordance, injected by
			// table.js only when the CHILD table's own EditSurface config
			// carries a create pair. Same conventions as above.
			'addChildRow'        => __( 'Add linked row', '404ops-data-tables' ),
		);
	}

	public static function enqueue_table(): void {
		wp_enqueue_style( self::HANDLE_CSS );
		wp_enqueue_script( self::HANDLE_JS );
	}

	public static function accent_style( TableDef $table ): string {
		$accent = (string) $table->setting( 'accent' );

		if ( '' === $accent ) {
			return '';
		}

		$safe = sanitize_hex_color( $accent );

		return null === $safe ? '' : '--o4dt-accent:' . $safe;
	}
}
