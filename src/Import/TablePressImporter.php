<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Table\CellSpans;
use Ops404DataTables\Table\HiddenRows;

defined( 'ABSPATH' ) || exit;

/**
 * Detect -> preview -> batched import -> migration map, for TablePress.
 * Borrows the contract `Ops404Events\Import\TecImporter` established for this
 * estate (batched, resumable, re-runnable, read-only on the source), adapted
 * to a much simpler shape: TablePress has no foreign-key ordering problem --
 * one of THEIR tables becomes exactly one of OURS -- so there is a single
 * phase, not five.
 *
 * READ-ONLY ON TABLEPRESS, ALWAYS: every read here goes through
 * `TablePressSource`, which itself never calls an add_/update_/delete_*()
 * WordPress function (see its own docblock). This class writes only through
 * `Import\Importer` (this plugin's OWN table/row writer) and
 * `Data\TableRepository::update_settings()`/`update_columns()` -- every write
 * targets a freshly created or already-migrated OWN table, never a
 * TablePress post or its meta. Asserted by
 * `TablePressReadOnlyTest::test_import_leaves_tablepress_storage_untouched()`.
 *
 * RE-RUNNABLE, NOT JUST IDEMPOTENT: a table already migrated (a row in
 * `ops404_dt_tables` with `source_type = 'tablepress'` and
 * `source_ref = $tp_id` -- see `Data\TableRepository::find_by_source()`) is
 * found again on a second run and is RESYNCED via `Importer::resync()`
 * rather than recreated, so a second run of an unchanged TablePress table is
 * a no-op-shaped refresh, not a duplicate, and a second run of a table that
 * was EDITED in TablePress since the first import pulls the new content in.
 *
 * @since 0.1.0
 */
final class TablePressImporter {

	/** Table ids processed per step() call -- see that method's docblock. */
	public const DEFAULT_BATCH_SIZE = 5;

	private TablePressSource $source;
	private TableRepository $tables;
	private Importer $importer;
	private RowRepository $rows;

	public function __construct( TablePressSource $source, TableRepository $tables, Importer $importer, ?RowRepository $rows = null ) {
		$this->source   = $source;
		$this->tables   = $tables;
		$this->importer = $importer;
		$this->rows     = $rows ?? new RowRepository();
	}

	/**
	 * One row per TablePress table, for the admin preview screen. Never
	 * writes anything -- every mapping decision `TablePressMapper::map()`
	 * would make is computed here too, so the notes shown BEFORE an import
	 * are exactly the notes `import_one()` will report AFTER one.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function preview(): array {
		$out = array();

		foreach ( $this->source->list_tables() as $snapshot ) {
			$existing = $this->tables->find_by_source( 'tablepress', $snapshot['id'] );

			if ( $snapshot['is_corrupted'] ) {
				$out[] = array(
					'id'                => $snapshot['id'],
					'name'              => $snapshot['name'],
					'rows'              => 0,
					'columns'           => 0,
					'corrupted'         => true,
					'notes'             => array(
						__( 'This TablePress table\'s stored data could not be read (invalid JSON) and will be skipped.', '404ops-data-tables' ),
					),
					'already_imported'  => null !== $existing,
					'target_table_id'   => null !== $existing ? $existing->id() : 0,
					'target_table_name' => null !== $existing ? $existing->name() : '',
				);

				continue;
			}

			$mapped = TablePressMapper::map( $snapshot );

			$out[] = array(
				'id'                => $snapshot['id'],
				'name'              => $snapshot['name'],
				'rows'              => max( 0, count( $mapped['rows'] ) - ( $mapped['first_row_is_header'] ? 1 : 0 ) ),
				'columns'           => $snapshot['columns'],
				'corrupted'         => false,
				'notes'             => $mapped['notes'],
				'already_imported'  => null !== $existing,
				'target_table_id'   => null !== $existing ? $existing->id() : 0,
				'target_table_name' => null !== $existing ? $existing->name() : '',
			);
		}

		return $out;
	}

	/**
	 * Imports (or re-syncs) exactly one TablePress table.
	 *
	 * @return array{table_id:int, created:bool, report:Report, notes:string[]}
	 * @throws ImportException When the table cannot be found or is corrupted.
	 */
	public function import_one( string $tp_table_id ): array {
		$snapshot = $this->source->load( $tp_table_id );

		if ( null === $snapshot ) {
			throw new ImportException(
				esc_html__( 'That TablePress table could not be found.', '404ops-data-tables' )
			);
		}

		if ( $snapshot['is_corrupted'] ) {
			throw new ImportException(
				esc_html__( 'That TablePress table\'s stored data is corrupted (invalid JSON) and cannot be imported.', '404ops-data-tables' )
			);
		}

		$mapped   = TablePressMapper::map( $snapshot );
		$existing = $this->tables->find_by_source( 'tablepress', $tp_table_id );

		// FAIL CLOSED, BEFORE ANY WRITE: rows TablePress hid must never become
		// visible because a bound was passed. A table with more hidden rows
		// than the bounded set can hold is refused whole, naming why.
		if ( count( $mapped['hidden_rows'] ) > HiddenRows::MAX ) {
			throw new ImportException(
				esc_html(
					sprintf(
						/* translators: 1: hidden row count, 2: the bound. */
						__( 'This TablePress table hides %1$d rows, more than the %2$d this plugin can keep hidden, and importing it would make the rest visible. Nothing was imported.', '404ops-data-tables' ),
						count( $mapped['hidden_rows'] ),
						HiddenRows::MAX
					)
				)
			);
		}

		$resynced = false;
		if ( null !== $existing ) {
			// dt#29: the hidden set and the merges are re-derived from
			// TablePress against the NEW rows and published in the SAME write
			// as the batch (DeclaredRowState) -- no window in which the new
			// rows are live against the old, stale-id hidden set.
			$report   = $this->importer->resync( $existing, self::rows_generator( $mapped['rows'] ), $mapped['first_row_is_header'], null, null, null, self::declared( $mapped ) );
			$table_id = $existing->id();
			$created  = false;
			$resynced = true;
		} else {
			$name = '' !== trim( $snapshot['name'] ) ? $snapshot['name'] : $tp_table_id;

			$result   = $this->importer->create_from_rows(
				self::rows_generator( $mapped['rows'] ),
				$name,
				'tablepress',
				$tp_table_id,
				$mapped['first_row_is_header']
			);
			$table_id = $result['table_id'];
			$report   = $result['report'];
			$created  = true;

			// Mapped DISPLAY settings and column visibility/sortability are
			// applied on the FIRST import only, deliberately -- not on every
			// resync. `Importer::create_from_rows()` just auto-detected this
			// table's per-column date_order from a real sample of its rows
			// (see that method's own $settings['date_order'] line), which
			// `TablePressMapper::map()` cannot reproduce (it has no rows-based
			// detector of its own and would otherwise overwrite that
			// detection with a hardcoded 'mdy' default on every single
			// import). More importantly: a resync's whole point is to refresh
			// CONTENT from a source that keeps changing, and by the time a
			// second run happens the person who imported this table may well
			// have customised its look in this plugin's own editor (a
			// different preset, a column hidden or re-sorted on purpose).
			// Re-applying TablePress's mapped settings on every resync would
			// silently stomp on that local customisation every time the
			// source changes -- so this importer only sets them once, at
			// creation.
			$settings               = $mapped['settings'];
			$created_table          = $this->tables->find( $table_id );
			$settings['date_order'] = null !== $created_table ? $created_table->setting( 'date_order' ) : $settings['date_order'];

			// dt#29: TablePress's merged header cells, as column groups over
			// the freshly keyed columns (first import only, like the rest).
			if ( null !== $created_table && array() !== $mapped['header_groups'] ) {
				$keys = $created_table->columns()->keys();
				$raw  = array();
				foreach ( $mapped['header_groups'] as $group ) {
					$raw[] = array(
						'label'   => $group['label'],
						'columns' => array_fill_keys( array_slice( $keys, $group['column'], $group['span'] ), '1' ),
					);
				}
				$settings['column_groups'] = \Ops404DataTables\Table\Structure::sanitize_groups( $raw, $created_table->columns() );
			}

			$settings_stored = $this->tables->update_settings( $table_id, $settings );
			$columns_stored  = $this->apply_column_overrides( $table_id, $mapped['column_overrides'] );
			if ( ! $settings_stored || ! $columns_stored ) {
				throw new ImportException(
					esc_html__( 'The table rows were imported, but some display or column settings could not be saved. Open the imported table and check those settings before publishing it.', '404ops-data-tables' )
				);
			}
		}

		if ( ! $resynced ) {
			$this->apply_row_state( $table_id, $mapped['hidden_rows'], $mapped['colspans'], $mapped['rowspans'], $mapped['covers'], $mapped['blocks'] );
		}

		return array(
			'table_id' => $table_id,
			'created'  => $created,
			'report'   => $report,
			'notes'    => $mapped['notes'],
		);
	}

	/**
	 * Turns the mapper's BODY POSITIONS -- hidden rows (dt#23 / P12) and
	 * merged-column spans (slice 2) -- into the id-keyed state the table
	 * stores, on EVERY import. The display settings above are
	 * first-import-only; this is not, because a resync mints new row ids: a
	 * set or map kept from the last run would point at rows that no longer
	 * exist and silently un-hide the real ones. Re-deriving from the source
	 * is the only honest answer, and the import notes say so. (The cost,
	 * named: a row hidden -- or a span authored -- locally on a
	 * TablePress-sourced table is replaced by TablePress's own state at the
	 * next re-import.)
	 *
	 * Both are resolved from ONE pass over the stored rows, in order.
	 *
	 * HIDDEN ROWS FAIL CLOSED: if the stored rows cannot be lined up with the
	 * mapped positions, or the write fails, the import reports it loudly
	 * rather than leaving rows visible that TablePress hid without a word.
	 * Merged columns degrade instead (a failed span write leaves the lead's
	 * value in its own column and the neighbours empty -- odd to look at, but
	 * nothing is disclosed or corrupt) and say so.
	 *
	 * @param list<int>                                            $positions Hidden body-row positions.
	 * @param list<array{position:int,column:int,span:int}>       $colspans  Preserved merged-column spans.
	 * @param list<array{position:int,column:int,rows:int}>       $rowspans  Preserved merged-row leads (dt#23 / P12 slice 3).
	 * @param list<array{position:int,column:int,of:int}>         $covers    The cells those leads cover, each naming its lead's body position.
	 * @param list<array{position:int,column:int,rows:int,columns:int}> $blocks Preserved merged blocks (dt#23 / P12 slice 4): the lead becomes `r`+`c`, each row below it in the lead's column `of`+`c`. A block whose rows cannot all be lined up is skipped whole (it degrades like any merge: filled lead-column values, empty cells beside them).
	 * @throws ImportException When either could not be stored.
	 */
	private function apply_row_state( int $table_id, array $positions, array $colspans, array $rowspans = array(), array $covers = array(), array $blocks = array() ): void {
		$table = $this->tables->find( $table_id );

		if ( null === $table ) {
			throw new ImportException( esc_html__( 'The table rows were imported, but the table could not be reloaded to hide the rows TablePress had hidden. Do not publish it: open the table and hide those rows yourself.', '404ops-data-tables' ) );
		}

		if ( array() === $positions && array() === $colspans && array() === $rowspans && array() === $covers && array() === $blocks && $table->hidden_rows()->is_empty() && $table->cell_spans()->is_empty() ) {
			return;
		}

		$ids = array();
		foreach ( $this->rows->stream( $table->id(), $table->active_batch_id() ) as $row ) {
			$ids[] = (int) $row['id'];
		}

		$state = self::row_state( $ids, $table->columns()->keys(), $positions, $colspans, $rowspans, $covers, $blocks );

		if ( ! $this->tables->update_hidden_rows( $table_id, HiddenRows::from_array( $state['hidden'] ) ) ) {
			throw new ImportException( esc_html__( 'The table rows were imported, but the rows TablePress had hidden could not be saved as hidden. Do not publish it: open the table and hide those rows yourself.', '404ops-data-tables' ) );
		}

		$spans = $state['spans'];
		if ( ! $this->tables->update_cell_spans( $table_id, CellSpans::from_array( $spans ) ) ) {
			throw new ImportException( esc_html__( 'The table rows were imported, but TablePress\'s merged columns could not be saved. The table is otherwise complete; merged cells will show their value in one column with the cells beside them empty.', '404ops-data-tables' ) );
		}
	}

	/**
	 * The mapper's BODY POSITIONS turned into id-keyed state against the
	 * stored rows' ids in order -- one definition for the first import
	 * (apply_row_state(), after the write) and every resync (declared(),
	 * before the publish). HIDDEN ROWS FAIL CLOSED: a hidden position with no
	 * row throws.
	 *
	 * @param list<int>                                                 $ids       Stored row ids, body order.
	 * @param array<int,string>                                         $keys      The table's column keys, in order.
	 * @param list<int>                                                 $positions Hidden body-row positions.
	 * @param list<array{position:int,column:int,span:int}>             $colspans
	 * @param list<array{position:int,column:int,rows:int}>             $rowspans
	 * @param list<array{position:int,column:int,of:int}>               $covers
	 * @param list<array{position:int,column:int,rows:int,columns:int}> $blocks
	 * @return array{hidden:list<int>,spans:array<int,array<string,int|array<string,int>>>}
	 * @throws ImportException When a hidden position cannot be matched.
	 */
	public static function row_state( array $ids, array $keys, array $positions, array $colspans, array $rowspans = array(), array $covers = array(), array $blocks = array() ): array {
		$hidden = array();
		foreach ( $positions as $position ) {
			if ( ! isset( $ids[ $position ] ) ) {
				throw new ImportException( esc_html__( 'The table rows were imported, but the rows TablePress had hidden could not be matched to them. Do not publish it: open the table and hide those rows yourself.', '404ops-data-tables' ) );
			}
			$hidden[] = $ids[ $position ];
		}

		$spans = array();
		foreach ( $colspans as $entry ) {
			if ( isset( $ids[ $entry['position'] ], $keys[ $entry['column'] ] ) ) {
				$spans[ $ids[ $entry['position'] ] ][ $keys[ $entry['column'] ] ] = $entry['span'];
			}
		}

		foreach ( $rowspans as $entry ) {
			if ( isset( $ids[ $entry['position'] ], $keys[ $entry['column'] ] ) ) {
				$spans[ $ids[ $entry['position'] ] ][ $keys[ $entry['column'] ] ] = array( 'r' => $entry['rows'] );
			}
		}

		foreach ( $covers as $entry ) {
			if ( isset( $ids[ $entry['position'] ], $ids[ $entry['of'] ], $keys[ $entry['column'] ] ) ) {
				$spans[ $ids[ $entry['position'] ] ][ $keys[ $entry['column'] ] ] = array( 'of' => $ids[ $entry['of'] ] );
			}
		}

		foreach ( $blocks as $entry ) {
			$lead = $ids[ $entry['position'] ] ?? null;
			$key  = $keys[ $entry['column'] ] ?? null;
			$rows = array_slice( $ids, $entry['position'] + 1, $entry['rows'] - 1, true );
			if ( null === $lead || null === $key || count( $rows ) !== $entry['rows'] - 1 ) {
				continue;
			}

			$spans[ $lead ][ $key ] = array(
				'r' => $entry['rows'],
				'c' => $entry['columns'],
			);
			foreach ( $rows as $row_id ) {
				$spans[ $row_id ][ $key ] = array(
					'of' => $lead,
					'c'  => $entry['columns'],
				);
			}
		}

		return array(
			'hidden' => $hidden,
			'spans'  => $spans,
		);
	}

	/**
	 * The resync's declared row state (dt#29): TablePress's hidden rows and
	 * merges, re-derived against the new batch before it is published.
	 *
	 * @param array<string,mixed> $mapped TablePressMapper::map()'s answer.
	 */
	public static function declared( array $mapped ): DeclaredRowState {
		return new DeclaredRowState(
			static function ( array $ids, array $keys ) use ( $mapped ): array {
				try {
					return self::row_state(
						$ids,
						$keys,
						$mapped['hidden_rows'] ?? array(),
						$mapped['colspans'] ?? array(),
						$mapped['rowspans'] ?? array(),
						$mapped['covers'] ?? array(),
						$mapped['blocks'] ?? array()
					);
				} catch ( ImportException $error ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped; the other arguments are an int code and the previous exception.
					throw new ImportException( esc_html__( 'The rows TablePress hides could not be matched to the refreshed rows, so the refresh was not published. The table is unchanged.', '404ops-data-tables' ), 0, $error );
				}
			}
		);
	}

	/**
	 * Processes up to `$limit` table ids and returns what is left, so a
	 * caller (the admin screen) can drive a "Continue" PRG loop across many
	 * tables without any one HTTP request needing to import all of them.
	 * Never aborts the batch on one table's failure -- same policy
	 * `TecImporter::step()` uses, for the same reason: one bad table must not
	 * stall every table after it.
	 *
	 * @param string[] $pending_ids
	 * @return array{done:string[], remaining:string[], results:array<string,array{table_id:int,created:bool}>, errors:array<string,string>}
	 */
	public function step( array $pending_ids, int $limit = self::DEFAULT_BATCH_SIZE ): array {
		$limit   = max( 1, $limit );
		$batch   = array_slice( $pending_ids, 0, $limit );
		$rest    = array_slice( $pending_ids, $limit );
		$done    = array();
		$results = array();
		$errors  = array();

		foreach ( $batch as $tp_id ) {
			try {
				$result            = $this->import_one( $tp_id );
				$done[]            = $tp_id;
				$results[ $tp_id ] = array(
					'table_id' => $result['table_id'],
					'created'  => $result['created'],
				);
			} catch ( ImportException $e ) {
				$done[]           = $tp_id;
				$errors[ $tp_id ] = $e->getMessage();
			}
		}

		return array(
			'done'      => $done,
			'remaining' => $rest,
			'results'   => $results,
			'errors'    => $errors,
		);
	}

	/**
	 * @param array<int,array<int,string>> $rows
	 * @return \Generator<int,string[]>
	 */
	private static function rows_generator( array $rows ): \Generator {
		foreach ( $rows as $row ) {
			yield array_values( $row );
		}
	}

	/**
	 * Applies the two column-level decisions `TablePressMapper::map()` can't
	 * make itself, because they need the REAL `ColumnSet` `Importer` just
	 * built (fresh `c1..cN` keys) rather than TablePress's own 0-based column
	 * positions. Positional: column index `i` in TablePress's `visibility`
	 * array is column `i` of the freshly created `ColumnSet`, in the same
	 * order, because `Importer::build_columns()` builds columns in exactly
	 * the header's own order.
	 *
	 * @param array{visible: array<int,bool>, sortable_all_false: bool} $overrides
	 */
	private function apply_column_overrides( int $table_id, array $overrides ): bool {
		if ( array() === $overrides['visible'] && ! $overrides['sortable_all_false'] ) {
			return true;
		}

		$table = $this->tables->find( $table_id );

		if ( null === $table ) {
			return false;
		}

		$columns = $table->columns();
		$keys    = $columns->keys();
		$changed = false;

		foreach ( $keys as $index => $key ) {
			$col = $columns->get( $key );

			if ( null === $col ) {
				continue;
			}

			$next = $col;

			if ( array_key_exists( $index, $overrides['visible'] ) && false === $overrides['visible'][ $index ] ) {
				$next    = $next->with_visible( false );
				$changed = true;
			}

			if ( $overrides['sortable_all_false'] ) {
				$next    = $next->with_sortable( false );
				$changed = true;
			}

			if ( $next !== $col ) {
				$columns = $columns->with( $next );
			}
		}

		if ( $changed ) {
			return $this->tables->update_columns( $table_id, $columns );
		}
		return true;
	}
}
