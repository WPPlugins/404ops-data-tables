<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Edit;

use Ops404DataTables\DbConnector\LiveTables;
use Ops404DataTables\FormEntries\FormEntriesImporter;
use Ops404DataTables\Import\SourcePipeline;
use Ops404DataTables\Sync\FileRefreshService;
use Ops404DataTables\Sync\SourceFileStore;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\SourceOverlay;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * THE edited-imported-row contract (P02): may this table's rows be edited
 * locally, given what a refresh will do to them?
 *
 * The model in one sentence: a table whose source this plugin RE-READS
 * refuses local row edits, naming the replacement, because every edit would
 * be silently discarded by the next refresh -- and since dt#18's scheduled
 * auto-refresh that discard can happen on an hourly cron, invisibly. A
 * table whose rows have no fresher source anywhere accepts edits, because
 * the edit IS the data. There is no third answer and no per-route variation:
 * the admin grid and the public write surface ask this one gate, so the two
 * surfaces can never disagree about which tables accept local edits.
 *
 * The answers, per source shape:
 *
 * - TABLE JOIN: refused -- the rows are a materialized result of two other
 *   tables; a rebuild replaces them (dt#19 P03 join slice).
 * - PRIVATE JSON: refused -- the established treatment, byte-compat (the
 *   message private-json-api.md documents). The table mirrors an API; edit
 *   the source system, then refresh.
 * - LIVE DATABASE (the licensed query-through descriptor): ALLOWED -- the
 *   table IS the source at request time; nothing re-reads and replaces it.
 * - DATABASE SNAPSHOTS: refused -- the next snapshot replaces the rows.
 * - FORM ENTRIES: refused -- refresh re-reads the form's entries; the
 *   capture hook is the write path, not this table.
 * - PUBLIC JSON URL: refused -- every refresh re-fetches.
 * - THE RETAINED-SOURCE FAMILY (CSV/XLSX/XLS/ODS/XML/JSON file/PHP array/
 *   WordPress content/WooCommerce products/Google Sheets) THROUGH THE SAME
 *   ORACLE the tables list's Refresh link uses
 *   (`FileRefreshService::can_refresh()`): refused only where a refresh can
 *   actually run. A pre-retention CSV, a JSON file whose upload was not
 *   kept, or a PHP array source whose registration is gone has nothing
 *   that can replace the rows -- those stay fully editable, which is also
 *   the byte-compat behavior every table created before source retention
 *   keeps.
 *
 * What this class deliberately does NOT do: it does not referee CELL
 * STYLING or presentation. Styles are this plugin's own metadata and ride
 * the table (per-cell overrides keyed by row identity are the P01 slice's
 * contract) -- only DATA writes (create/update/delete/find-replace) ask
 * the gate.
 *
 * OVERLAY MODE (dt#29). An admin may name a KEY COLUMN for a re-readable
 * table (`Table\SourceOverlay`): local CELL edits are then kept as an
 * overlay keyed by that column's value and re-applied after every refresh
 * (`Import\SourcePipeline`), with conflicts and vanished rows held for
 * review, never dropped. `check_cells()` is the cell-edit answer -- true in
 * overlay mode -- while `check()` keeps refusing ROW writes (create, delete,
 * columns): rows come from the source, and a refresh would replace a row
 * added here or bring back one deleted here.
 *
 * @since 3.5.0
 */
final class SourceGate {

	/**
	 * The one answer both write surfaces ask.
	 *
	 * @return true|\WP_Error True when local row edits are safe; a named
	 *   WP_Error (always 403-shaped via the message) when a refresh would
	 *   replace them.
	 */
	public static function check( TableDef $table, ?SourceFileStore $store = null ) {
		$type = $table->source_type();

		// A JOIN table is a materialized result: any row edit would be
		// discarded by the next rebuild, and (worse) would make the copied
		// values differ from the inputs the privacy fingerprint vouches for.
		if ( Sources::JOIN === $type ) {
			return self::refused(
				__( 'This table is a join of two other tables and is read-only. Change the source tables, then rebuild the join; local edits would be replaced by the next rebuild.', '404ops-data-tables' )
			);
		}

		if ( Sources::PRIVATE_JSON === $type ) {
			return self::refused(
				__( 'This private table mirrors an API. Edit the source system, then refresh; local edits would be replaced by the next refresh.', '404ops-data-tables' )
			);
		}

		// Fail-closed in the same direction LiveTables itself reads: only a
		// well-formed, enabled live descriptor counts, and anything else
		// falls through to the snapshot answer below.
		if ( LiveTables::applies( $table ) ) {
			return true;
		}

		if ( Sources::is_db( $type ) && self::overlay_mode( $table ) ) {
			return self::rows_from_source();
		}

		if ( Sources::is_db( $type ) ) {
			return self::refused(
				__( 'This table mirrors a database snapshot. Change the source database, then re-snapshot; local edits would be replaced by the next snapshot.', '404ops-data-tables' )
			);
		}

		if ( ( FormEntriesImporter::SOURCE_TYPE === $type || Sources::JSON_URL === $type ) && self::overlay_mode( $table ) ) {
			return self::rows_from_source();
		}

		if ( FormEntriesImporter::SOURCE_TYPE === $type ) {
			return self::refused(
				__( 'This table re-reads the form\'s entries. Local edits would be replaced by the next refresh.', '404ops-data-tables' )
			);
		}

		if ( Sources::JSON_URL === $type ) {
			return self::refused(
				sprintf(
					/* translators: %s: the source's human label. */
					__( 'This table re-reads its %s source. Edit the source, then refresh; local edits would be replaced by the next refresh.', '404ops-data-tables' ),
					Sources::labels()[ Sources::JSON_URL ]
				)
			);
		}

		// The store is injectable for the same reason FileRefreshService's
		// own oracle takes one: tests run an isolated root, and a caller
		// must never be told "refreshable" by one store and failed by
		// another.
		if ( FileRefreshService::can_refresh( $table, $store ) ) {
			if ( self::overlay_mode( $table ) ) {
				return self::rows_from_source();
			}

			return self::refused(
				sprintf(
					/* translators: %s: the source's human label. */
					__( 'This table re-reads its %s source. Edit the source, then refresh; local edits would be replaced by the next refresh.', '404ops-data-tables' ),
					Sources::labels()[ $type ] ?? $type
				)
			);
		}

		return true;
	}

	/**
	 * The answer for a CELL edit (dt#29): everything check() allows, plus a
	 * re-readable table in overlay mode, whose cell edits are kept by key and
	 * re-applied after every refresh. Callers that take this answer must
	 * record each edit in the overlay (`Edit\OverlayEdits`) -- a cell write
	 * that skipped the overlay would be discarded by the next refresh.
	 *
	 * @return true|\WP_Error
	 */
	public static function check_cells( TableDef $table, ?SourceFileStore $store = null ) {
		$gate = self::check( $table, $store );
		if ( true === $gate ) {
			return true;
		}

		return 'edit_source_overlay_rows' === $gate->get_error_code() ? true : $gate;
	}

	/**
	 * Whether this table keeps local cell edits over its source: a key
	 * column is named and its source type takes source rules at all.
	 */
	public static function overlay_mode( TableDef $table ): bool {
		return SourcePipeline::supports( $table ) && SourceOverlay::from_array( $table->setting( SourceOverlay::SETTING ) )->is_active();
	}

	/**
	 * The row-write refusal in overlay mode: cells may change, rows may not.
	 */
	private static function rows_from_source(): \WP_Error {
		return new \WP_Error(
			'edit_source_overlay_rows',
			__( 'This table keeps local cell edits over its source, but its rows come from the source: a refresh would replace a row added here or bring back one deleted here. Edit cells here; add or remove rows in the source, then refresh.', '404ops-data-tables' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * @return \WP_Error
	 */
	private static function refused( string $message ): \WP_Error {
		return new \WP_Error( 'edit_source_refreshes', $message, array( 'status' => 403 ) );
	}
}
