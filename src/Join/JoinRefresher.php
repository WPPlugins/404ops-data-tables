<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): JoinException builds its own message from a fixed reason code and integer/enum context (never a cell value, a key or any request text) and is escaped at output by Join\JoinMessages consumers; the second constructor argument is a bounded context array, never output.

/**
 * Rebuilds an existing join table from its two inputs, by hand.
 *
 * It is `Importer::resync()` with a mapped ColumnSet -- the same
 * RefreshLock + QueryLock ownership, the same "write a NEW batch, promote it
 * in one single-column UPDATE, purge the old one" path every refreshable
 * source uses. What that buys, and what this class relies on:
 *
 *  - A FAILED rebuild keeps the previous accepted batch, live and unchanged:
 *    a cap, a non-unique right key, an input that changed mid-build, a
 *    refused input, a lost lock -- all abort before promotion.
 *  - A rebuild is the ONLY thing that recomputes the input fingerprints. It
 *    writes them AFTER promotion (never before: writing them first would let
 *    a superseded batch, built under an older privacy state, go live under a
 *    fingerprint that says it is current). So a rebuild whose inputs changed
 *    privacy stays dark through any failure and lights only when the new
 *    batch AND the new fingerprints are both stored.
 *  - Row ids are NEW on every rebuild. Anything keyed by row id does not
 *    carry over: hidden rows, per-cell styles and merged-cell spans on the
 *    join table are dropped with the old batch (docs/table-joins.md says so,
 *    and so does the UI). Column-keyed settings -- saved views, labels,
 *    formats, visibility -- do carry, because output keys are stable.
 *
 * The join spec is RE-VALIDATED against the live tables on every rebuild: a
 * definition whose input was deleted, whose column was hidden or removed, or
 * whose key was retyped is refused by name and the table is left exactly as
 * it was (a broken spec is flagged, never fatal).
 *
 * There is no scheduled or automatic rebuild in this slice.
 *
 * @since 3.14.0
 */
final class JoinRefresher {

	private TableRepository $tables;
	private RowRepository $rows;
	private Importer $importer;

	public function __construct( TableRepository $tables, RowRepository $rows, Importer $importer ) {
		$this->tables   = $tables;
		$this->rows     = $rows;
		$this->importer = $importer;
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @return JoinStats What the new batch holds.
	 * @throws JoinException Every refusal or failure; the previous batch is kept.
	 */
	public function rebuild( TableDef $table ): JoinStats {
		if ( Sources::JOIN !== $table->source_type() ) {
			throw new JoinException( JoinException::NOT_A_JOIN );
		}

		// A definition read now, not one a screen loaded a while ago.
		$current = $this->tables->find( $table->id() );
		if ( null === $current || Sources::JOIN !== $current->source_type() ) {
			throw new JoinException( JoinException::NOT_A_JOIN );
		}

		$spec = JoinSpec::from_array( $current->setting( JoinSpec::SETTING ) );
		if ( null === $spec ) {
			throw new JoinException( JoinException::BROKEN, array( 'detail' => 'definition' ) );
		}
		if ( $spec->is_virtual() ) {
			// A virtual join (since 3.28.0) stores no rows: it is computed
			// from its inputs on every read, so there is nothing to rebuild.
			throw new JoinException( JoinException::VIRTUAL_NO_REBUILD );
		}

		$find     = function ( int $id ): ?TableDef {
			return $this->tables->find( $id );
		};
		$resolved = JoinValidator::revalidate( $spec, $find );

		// The result's columns must still be exactly this spec's: an
		// administrator who added a column to the result would otherwise
		// have it silently blanked by a positional rewrite.
		$live = $current->columns();
		if ( $live->count() !== count( $spec->columns() ) ) {
			throw new JoinException( JoinException::COLUMNS_CHANGED );
		}

		$execution = JoinExecution::prepare( $spec, $resolved['left'], $resolved['right'], $this->rows );

		// Inside the table's ownership, immediately before the swap: both
		// inputs must be exactly as they were when the rows were read.
		$before_publish = static function () use ( $execution, $find ): void {
			$execution->verify_unchanged( $find );
		};

		try {
			$this->importer->resync( $current, $execution->rows( $live ), false, $live, $before_publish );
		} catch ( ImportException $error ) {
			throw new JoinException( JoinException::IMPORT_FAILED, array( 'message' => $error->getMessage() ) );
		}

		$final = $spec->with_inputs( $execution->inputs() )->with_stats( $execution->stats() );
		if ( ! $this->tables->update_join_spec( $current->id(), $final ) ) {
			// The new batch is live under the OLD fingerprints: if privacy
			// moved it stays dark (fail closed); if only data moved it shows
			// Stale. Either way it is reported, never hidden.
			throw new JoinException( JoinException::SAVE_FAILED );
		}

		return $execution->stats();
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
}
