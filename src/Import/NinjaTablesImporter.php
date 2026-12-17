<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\CellSpans;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\HiddenRows;
use Ops404DataTables\Table\TypeCaster;

defined( 'ABSPATH' ) || exit;

/**
 * Detect -> readiness -> preview -> one-table import -> rollback, plus the
 * batched "import all" step, for Ninja Tables. The fourth migration source,
 * built shape-for-shape on the two before it: `TablePressImporter`'s
 * re-runnable import (resync via `find_by_source()`, hidden rows re-derived
 * on every run, a `step()` batch that never stops on one table's failure)
 * and `WpDataTableImporter`'s preview-first contract (a readiness verdict per
 * table, a preview that computes every mapping decision before anything is
 * written, a rollback through the normal delete path).
 *
 * READ-ONLY ON NINJA TABLES, ALWAYS: every read goes through
 * `NinjaTablesSource`, which runs only SELECTs and core meta reads (see its
 * docblock). This class writes only through `Import\Importer` and
 * `Data\TableRepository` -- every write targets a table of OURS. Asserted
 * byte-for-byte by `NinjaTablesReadOnlyTest`.
 *
 * TWO PASSES, VALIDATE THEN WRITE: `scan()` streams every stored row once
 * BEFORE anything is created -- a row whose JSON is malformed, or larger
 * than MAX_ROW_BYTES, refuses the whole table by name (item id and why),
 * with nothing written; a table with a half-imported tail is the silent
 * loss this estate does not ship. The same pass checks every value against
 * its column's candidate type (see `NinjaTablesMapper`'s honesty contract)
 * and gathers the per-table notes, so the preview shows exactly what the
 * import will report. The write pass streams the rows again; if the count
 * differs (Ninja's own admin edited the table between the passes) the
 * import fails closed on the hidden-row step rather than hiding the wrong
 * rows.
 *
 * BOTH ROW STORES (dt#29): a default-provider table on the FooTable engine
 * keeps its rows in Ninja's shared items table, one on the DataTables engine
 * in its own per-table table (`NinjaTablesSource`'s docblock has the
 * shapes). `rows()` reads whichever store the definition names and hands
 * every row to the mapper in ONE shape, so validation, the write pass,
 * hidden rows and merges are the same code for both.
 *
 * MERGED CELLS (dt#29): the validation pass also collects the `#colspan#`
 * merges Ninja draws (`NinjaTablesMapper::scan_values()`), by body
 * position, within `CellSpans::MAX` entries per table (merges past it are
 * flattened and counted, never pretended). After the write they are stored
 * by row identity next to the hidden rows -- re-derived on EVERY import,
 * like them, because a resync mints new row ids.
 *
 * RE-RUNNABLE: a table already migrated (`source_type = 'ninja_tables'`,
 * `source_ref` = the Ninja post id) is RESYNCED through the mapped
 * `Importer::resync()` path -- the wpDataTables precedent -- which refuses,
 * with existing data retained, when the mapped columns no longer match the
 * live ones (a column added, removed, renamed or retyped on either side).
 * Mapped display settings apply on the FIRST import only (the TablePress
 * precedent: by the second run the table may have been customised here);
 * hidden rows are re-derived on EVERY run, because a resync mints new row
 * ids.
 *
 * @since 3.17.0
 */
final class NinjaTablesImporter {

	public const SOURCE_TYPE = Sources::NINJA_TABLES;

	/** Table ids processed per step() call -- TablePressImporter's own batch size. */
	public const DEFAULT_BATCH_SIZE = 5;

	/**
	 * Rows one table may hold to be imported from this screen. A named
	 * bound, not a silent cap: a larger table is refused with the reason
	 * (export it from Ninja Tables as CSV and use the CSV import, which
	 * streams any size).
	 */
	public const MAX_ROWS = 50000;

	/**
	 * Bytes one stored row's JSON may hold. Ninja's `value` is a LONGTEXT,
	 * so a crafted or runaway row could otherwise carry megabytes into one
	 * INSERT of ours; a row past this is refused by item id, never
	 * truncated.
	 */
	public const MAX_ROW_BYTES = 1048576;

	private NinjaTablesSource $source;
	private TableRepository $tables;
	private Importer $importer;
	private RowRepository $rows;

	public function __construct( NinjaTablesSource $source, TableRepository $tables, Importer $importer, ?RowRepository $rows = null ) {
		$this->source   = $source;
		$this->tables   = $tables;
		$this->importer = $importer;
		$this->rows     = $rows ?? new RowRepository();
	}

	/**
	 * One row per Ninja table for the admin list: the cheap readiness verdict
	 * (definition and COUNT only -- no row is read), the row count, and
	 * whether it was already imported. The full, row-validated verdict is
	 * `preview_one()`.
	 *
	 * @return array{rows: array<int,array<string,mixed>>, truncated: bool}
	 */
	public function preview(): array {
		$listing = $this->source->table_ids();
		$out     = array();

		foreach ( $listing['ids'] as $post_id ) {
			$def = $this->source->load( $post_id );

			if ( null === $def ) {
				continue;
			}

			$existing = $this->tables->find_by_source( self::SOURCE_TYPE, (string) $post_id );

			$out[] = array(
				'id'                => (string) $post_id,
				'name'              => $def['name'],
				'rows'              => $def['row_count'],
				'columns'           => count( $def['columns'] ),
				'readiness'         => $this->readiness( $def ),
				'already_imported'  => null !== $existing,
				'target_table_id'   => null !== $existing ? $existing->id() : 0,
				'target_table_name' => null !== $existing ? $existing->name() : '',
			);
		}

		return array(
			'rows'      => $out,
			'truncated' => $listing['truncated'],
		);
	}

	/**
	 * The full pre-import report for ONE table: readiness INCLUDING the row
	 * validation pass, the column mapping, the row count, the settings that
	 * will be applied, the hidden-row count, and the named not-migrated
	 * list. Writes nothing.
	 *
	 * @return array{
	 *     def: array<string,mixed>,
	 *     readiness: array{ok:bool,reason:string,notes:string[]},
	 *     columns: array<int,array<string,mixed>>,
	 *     row_count: int,
	 *     hidden_count: int,
	 *     settings: array<string,mixed>,
	 *     not_migrated: array<string,string>,
	 *     notes: string[],
	 *     already_imported: bool,
	 *     target_table_id: int,
	 *     target_table_name: string
	 * }
	 * @throws ImportException When the table does not exist.
	 */
	public function preview_one( string $ninja_id ): array {
		$def       = $this->load_def( $ninja_id );
		$readiness = $this->readiness( $def );
		$mapped    = null;
		$row_count = $def['row_count'];

		if ( $readiness['ok'] ) {
			$scan = $this->scan( $def );
			if ( '' !== $scan['refusal'] ) {
				$readiness = array(
					'ok'     => false,
					'reason' => $scan['refusal'],
					'notes'  => array(),
				);
			} else {
				$mapped    = NinjaTablesMapper::map( $def, $scan['contradicted'], $scan['stats'] );
				$row_count = $scan['stats']['rows'];
			}
		}

		$existing = $this->tables->find_by_source( self::SOURCE_TYPE, (string) $def['id'] );

		return array(
			'def'               => $def,
			'readiness'         => $readiness,
			'columns'           => null !== $mapped ? $mapped['column_rows'] : array(),
			'row_count'         => $row_count,
			'hidden_count'      => null !== $mapped ? count( $mapped['hidden_positions'] ) : 0,
			'settings'          => null !== $mapped ? $mapped['settings'] : array(),
			'not_migrated'      => null !== $mapped ? $mapped['not_migrated'] : array(),
			'notes'             => null !== $mapped ? $mapped['notes'] : array(),
			'already_imported'  => null !== $existing,
			'target_table_id'   => null !== $existing ? $existing->id() : 0,
			'target_table_name' => null !== $existing ? $existing->name() : '',
		);
	}

	/**
	 * Imports (or re-syncs) exactly one Ninja table through the existing
	 * `Importer` pipeline with a mapped `ColumnSet` -- the
	 * `create_from_rows( ..., $mapped_columns )` path the JSON and
	 * wpDataTables imports established, not a parallel pipeline.
	 *
	 * @return array{table_id:int, created:bool, report:Report, notes:string[], not_migrated:array<string,string>}
	 * @throws ImportException When the table is missing, not importable, or a write fails.
	 */
	public function import_one( string $ninja_id ): array {
		$def       = $this->load_def( $ninja_id );
		$readiness = $this->readiness( $def );

		if ( ! $readiness['ok'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- every reason readiness() builds is esc_html()-escaped at construction.
			throw new ImportException( $readiness['reason'] );
		}

		$scan = $this->scan( $def );

		if ( '' !== $scan['refusal'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- every refusal scan() builds is esc_html()-escaped at construction.
			throw new ImportException( $scan['refusal'] );
		}

		$mapped   = NinjaTablesMapper::map( $def, $scan['contradicted'], $scan['stats'] );
		$existing = $this->tables->find_by_source( self::SOURCE_TYPE, (string) $def['id'] );

		$resynced = false;
		if ( null !== $existing ) {
			// dt#29: the visitor window's hidden rows are re-derived against
			// the new row ids and published WITH the new batch (they used to
			// be written after the promotion, leaving a moment in which the
			// new rows were live against the old, replaced ids).
			$positions = $mapped['hidden_positions'];
			$spans     = $scan['spans'];
			$validated = $scan['stats']['rows'];
			$declared  = new DeclaredRowState(
				static function ( array $ids, array $keys ) use ( $positions, $spans, $validated ): array {
					if ( array() !== $positions && count( $ids ) !== $validated ) {
						throw new ImportException( esc_html__( 'The Ninja Tables table changed while it was being imported, so the rows it did not show visitors could not be matched. Do not publish the imported table: import it again.', '404ops-data-tables' ) );
					}
					$hidden = array();
					foreach ( $positions as $position ) {
						if ( ! isset( $ids[ $position ] ) ) {
							throw new ImportException( esc_html__( 'The table rows were imported, but the rows Ninja Tables did not show visitors could not be matched to them. Do not publish it: open the table and hide those rows yourself.', '404ops-data-tables' ) );
						}
						$hidden[] = $ids[ $position ];
					}

					// Merges DEGRADE (the TablePress rule): when they cannot
					// be lined up, none is kept and the report says so --
					// each lead shows its value with the cells beside it empty.
					$map     = array();
					$matched = count( $ids ) === $validated;
					foreach ( $spans as $entry ) {
						if ( ! isset( $ids[ $entry['position'] ], $keys[ $entry['column'] ] ) ) {
							$matched = false;
							break;
						}
						$map[ $ids[ $entry['position'] ] ][ $keys[ $entry['column'] ] ] = $entry['span'];
					}

					return array(
						'hidden' => $hidden,
						'spans'  => $matched ? $map : array(),
						'notes'  => $matched || array() === $spans ? array() : array( esc_html__( 'Ninja Tables\' merged cells could not be kept on this refresh. The table is otherwise complete; merged cells show their value in one column with the cells beside them empty. Import the table again to retry.', '404ops-data-tables' ) ),
					);
				}
			);
			try {
				$report   = $this->importer->resync( $existing, $this->cells( $def, $mapped['keys'] ), false, $mapped['columns'], null, null, $declared );
				$resynced = true;
			} catch ( ImportException $e ) {
				if ( ImportException::REFRESH_LOST === $e->getCode() ) {
					throw new ImportException(
						esc_html__( 'The Ninja Tables table\'s columns no longer match the imported table (a column was added, removed, renamed or retyped on one side, or a column\'s values no longer all fit its type), so it cannot be refreshed in place. Existing data was retained. Roll back the imported table and import again to pick up the new columns.', '404ops-data-tables' )
					);
				}
				throw $e;
			}
			$table_id = $existing->id();
			$created  = false;
		} else {
			$name   = '' !== trim( $def['name'] ) ? $def['name'] : sprintf( 'Ninja Tables #%d', $def['id'] );
			$result = $this->importer->create_from_rows(
				$this->cells( $def, $mapped['keys'] ),
				$name,
				self::SOURCE_TYPE,
				(string) $def['id'],
				false,
				$mapped['settings']['date_order'],
				$mapped['columns']
			);

			$table_id = $result['table_id'];
			$report   = $result['report'];
			$created  = true;

			// FIRST IMPORT ONLY, see the class docblock. create_from_rows()
			// stored the same date_order this mapping derived.
			if ( ! $this->tables->update_settings( $table_id, $mapped['settings'] ) ) {
				// Fail closed on a window: without the settings write the
				// hidden-row step below still runs, but say so loudly.
				$this->apply_row_state( $table_id, $mapped['hidden_positions'], $scan['spans'], $report->rows(), $scan['stats']['rows'] );
				throw new ImportException(
					esc_html__( 'The table rows were imported, but the mapped display settings could not be saved. Open the imported table and check its settings before publishing it.', '404ops-data-tables' )
				);
			}
		}

		if ( ! $resynced ) {
			$this->apply_row_state( $table_id, $mapped['hidden_positions'], $scan['spans'], $report->rows(), $scan['stats']['rows'] );
		}

		return array(
			'table_id'     => $table_id,
			'created'      => $created,
			'report'       => $report,
			'notes'        => $mapped['notes'],
			'not_migrated' => $mapped['not_migrated'],
		);
	}

	/**
	 * Removes a table this importer created, through the normal delete path
	 * (`TableRepository::delete()` -- the tables list's own call, with its
	 * dependent-row cleanup). Refuses anything not tagged 'ninja_tables', so
	 * a rollback can never be pointed at an unrelated table. The source is
	 * never touched, so "roll back and import again" is always safe.
	 */
	public function rollback( int $table_id ): bool {
		$table = $this->tables->find( $table_id );

		if ( null === $table || self::SOURCE_TYPE !== $table->source_type() ) {
			return false;
		}

		return $this->tables->delete( $table_id );
	}

	/**
	 * Processes up to `$limit` Ninja table ids and returns what is left, so
	 * the admin screen can drive a "Continue" PRG loop -- exactly
	 * `TablePressImporter::step()`. Never aborts the batch on one table's
	 * failure: each refusal or error is recorded with its reason and the
	 * next table still gets its attempt.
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

		foreach ( $batch as $ninja_id ) {
			$ninja_id = (string) $ninja_id;
			try {
				$result               = $this->import_one( $ninja_id );
				$results[ $ninja_id ] = array(
					'table_id' => $result['table_id'],
					'created'  => $result['created'],
				);
			} catch ( ImportException $e ) {
				$errors[ $ninja_id ] = $e->getMessage();
			}
			$done[] = $ninja_id;
		}

		return array(
			'done'      => $done,
			'remaining' => $rest,
			'results'   => $results,
			'errors'    => $errors,
		);
	}

	/**
	 * The cheap per-table verdict: from the definition and its COUNT only.
	 * ok=false names exactly why; ok=true carries the definition-level
	 * notes (demoted types) so the list already names losses it can see.
	 *
	 * @param array<string,mixed> $def
	 * @return array{ok:bool,reason:string,notes:string[]}
	 */
	public function readiness( array $def ): array {
		$refuse = static function ( string $reason ): array {
			return array(
				'ok'     => false,
				'reason' => $reason,
				'notes'  => array(),
			);
		};

		if ( 'default' !== $def['provider'] ) {
			return $refuse( self::provider_reason( (string) $def['provider'] ) );
		}

		if ( ! $def['columns_valid'] ) {
			return $refuse( esc_html__( 'This table\'s column definitions could not be read (missing or damaged), so its rows cannot be matched to columns. Nothing can be imported; open and re-save the table in Ninja Tables first.', '404ops-data-tables' ) );
		}

		if ( NinjaTablesSource::ENGINE_DATATABLES === NinjaTablesSource::engine( $def ) ) {
			$refusal = $this->dt_refusal( $def );
			if ( '' !== $refusal ) {
				return $refuse( $refusal );
			}
		} elseif ( ! $this->source->items_table_exists() ) {
			return $refuse( esc_html__( 'Ninja Tables\' rows table (ninja_table_items) is missing from the database, so this table\'s rows cannot be read.', '404ops-data-tables' ) );
		}

		if ( $def['row_count'] > self::MAX_ROWS ) {
			return $refuse(
				esc_html(
					sprintf(
						/* translators: 1: row count, 2: the bound. */
						__( 'This table has %1$d rows, more than the %2$d this screen imports in one request. Export it from Ninja Tables as CSV and use the CSV import, which has no such limit.', '404ops-data-tables' ),
						$def['row_count'],
						self::MAX_ROWS
					)
				)
			);
		}

		$plan = NinjaTablesMapper::plan( $def );

		if ( $plan['sort_by_column'] && ( $plan['window']['skip'] > 0 || $plan['window']['limit'] > 0 ) ) {
			return $refuse( esc_html__( 'This table shows visitors only part of its rows ("skip rows" / "limit rows"), chosen after sorting by a column. Which rows that is depends on Ninja Tables\' own database sort, which cannot be reproduced exactly here, and importing would risk making hidden rows visible. Nothing was imported; remove the row limit or switch the default sort to "by created time" in Ninja Tables first.', '404ops-data-tables' ) );
		}

		$hidden = NinjaTablesMapper::hidden_count( $plan['window'], $def['row_count'] );

		if ( $hidden > HiddenRows::MAX ) {
			return $refuse(
				esc_html(
					sprintf(
						/* translators: 1: hidden row count, 2: the bound. */
						__( 'Ninja Tables shows visitors only part of this table, which would leave %1$d rows hidden -- more than the %2$d this plugin can keep hidden. Importing it would make the rest visible, so nothing was imported.', '404ops-data-tables' ),
						$hidden,
						HiddenRows::MAX
					)
				)
			);
		}

		$notes = array();
		foreach ( $plan['columns'] as $column ) {
			if ( '' !== $column['demoted'] ) {
				$notes[] = $column['demoted'];
			}
		}

		return array(
			'ok'     => true,
			'reason' => '',
			'notes'  => $notes,
		);
	}

	/**
	 * The DataTables engine's own refusals, each named (escaped at
	 * construction), '' when its rows can be read:
	 *
	 * - its per-table rows table is missing;
	 * - two columns share ONE storage column (their sanitizer folds both
	 *   keys to the same name), so their values cannot be told apart;
	 * - a "skip rows" / "limit rows" window is set: that engine's server
	 *   code (`AjaxHandler`, `DataTablesRenderer::legacyRows()`) never
	 *   applies it -- it only hands it to the browser script -- so which rows
	 *   visitors saw cannot be established here, and guessing either way
	 *   risks showing rows they never saw.
	 *
	 * @param array<string,mixed> $def
	 */
	private function dt_refusal( array $def ): string {
		if ( ! $this->source->dt_table_exists( (int) $def['id'] ) ) {
			return esc_html(
				sprintf(
					/* translators: %s: the database table name. */
					__( 'This table uses Ninja Tables\' DataTables engine, whose rows table (%s) is missing from the database, so its rows cannot be read.', '404ops-data-tables' ),
					NinjaTablesSource::DT_TABLE_PREFIX . (int) $def['id']
				)
			);
		}

		$keys = array();
		foreach ( $def['columns'] as $column ) {
			$keys[] = (string) $column['key'];
		}

		$collisions = NinjaTablesMapper::dt_collisions( $keys );
		if ( array() !== $collisions ) {
			return esc_html(
				sprintf(
					/* translators: 1: a column key, 2: another column key. */
					__( 'The columns "%1$s" and "%2$s" share one storage column in Ninja Tables\' DataTables engine (it stores both under the same database column name), so their values cannot be told apart. Nothing was imported; rename one of the column keys in Ninja Tables first.', '404ops-data-tables' ),
					$collisions[0][0],
					$collisions[0][1]
				)
			);
		}

		$window = NinjaTablesMapper::plan( $def )['window'];
		if ( $window['skip'] > 0 || $window['limit'] > 0 ) {
			return esc_html__( 'This DataTables-engine table has "skip rows" / "limit rows" set. That engine leaves the row window to its browser script, so which rows its visitors actually saw cannot be established here, and importing could make hidden rows visible. Nothing was imported; remove the row limit in Ninja Tables first, or switch the table to the FooTable engine.', '404ops-data-tables' );
		}

		return '';
	}

	/**
	 * The validation pass: every stored row, once, before anything is
	 * written. Returns a refusal (escaped, naming the item) or the facts
	 * `NinjaTablesMapper::map()` needs.
	 *
	 * @param array<string,mixed> $def
	 * @return array{refusal:string, contradicted:array<string,bool>, stats:array<string,mixed>, spans:list<array{position:int,column:int,span:int}>}
	 */
	private function scan( array $def ): array {
		$plan   = NinjaTablesMapper::plan( $def );
		$keys   = array();
		$probes = array();
		$labels = array();
		foreach ( $plan['columns'] as $column ) {
			$keys[]                   = $column['key'];
			$labels[ $column['key'] ] = $column['label'];
			$probes[ $column['key'] ] = new ColumnDef( 'probe', '', $column['candidate'] );
		}
		$caster = new TypeCaster( $plan['date_order'] );

		$contradicted = array();
		$spans        = array();
		$stats        = array(
			'rows'             => 0,
			'html'             => 0,
			'shortcodes'       => 0,
			'merges'           => 0,
			'colspans'         => 0,
			'literal_colspans' => 0,
			'orphans'          => 0,
			'styled_rows'      => 0,
			'structured'       => array(),
		);

		foreach ( $this->source_rows( $def, $keys ) as $item ) {
			if ( $item['bytes'] > self::MAX_ROW_BYTES ) {
				return self::refusal(
					sprintf(
						/* translators: 1: Ninja Tables row id, 2: size in bytes, 3: the bound in bytes. */
						__( 'Row %1$d of this Ninja table stores %2$d bytes, more than the %3$d bytes one imported row may hold. Nothing was imported; shorten that row in Ninja Tables first.', '404ops-data-tables' ),
						$item['id'],
						$item['bytes'],
						self::MAX_ROW_BYTES
					)
				);
			}

			$row = $item['row'];

			if ( ! $row['ok'] ) {
				return self::refusal(
					sprintf(
						/* translators: %d: Ninja Tables row id. */
						__( 'Row %d of this Ninja table does not hold readable data (its stored value is not a valid JSON object). Nothing was imported: skipping it would silently lose a row. Fix or delete that row in Ninja Tables, then import again.', '404ops-data-tables' ),
						$item['id']
					)
				);
			}

			$position = $stats['rows'];
			++$stats['rows'];
			$stats['html']             += $row['html'];
			$stats['shortcodes']       += $row['shortcodes'];
			$stats['colspans']         += $row['colspans'];
			$stats['literal_colspans'] += $row['literal_colspans'];
			$stats['orphans']          += $row['orphans'];

			// Merges within the map's bound; one past it is flattened and
			// counted (its marker cells are already empty), never pretended.
			foreach ( $row['spans'] as $column => $width ) {
				if ( count( $spans ) >= CellSpans::MAX ) {
					$stats['colspans'] += $width - 1;
					continue;
				}
				$spans[] = array(
					'position' => $position,
					'column'   => (int) $column,
					'span'     => $width,
				);
				++$stats['merges'];
			}

			if ( self::has_row_styles( $item['settings'] ) ) {
				++$stats['styled_rows'];
			}

			foreach ( $row['structured'] as $key ) {
				$label                         = $labels[ $key ] ?? $key;
				$stats['structured'][ $label ] = ( $stats['structured'][ $label ] ?? 0 ) + 1;
			}

			foreach ( $keys as $index => $key ) {
				if ( ! isset( $contradicted[ $key ] ) && ! $caster->is_valid_value( $probes[ $key ], $row['cells'][ $index ] ) ) {
					$contradicted[ $key ] = true;
				}
			}
		}

		return array(
			'refusal'      => '',
			'contradicted' => $contradicted,
			'stats'        => $stats,
			'spans'        => $spans,
		);
	}

	/**
	 * Every stored row of one table, from whichever store its engine uses,
	 * in Ninja's own order, as ONE shape: the row's id there, its stored
	 * size, its undecoded style settings, and the mapper's verdict on its
	 * values (`scan_row()` for an items-table JSON object, `dt_row()` for a
	 * DataTables-engine row). An oversized row is NOT decoded -- its verdict
	 * is "not ok" and the caller refuses on the size first.
	 *
	 * @param array<string,mixed> $def
	 * @param string[]            $keys
	 * @return \Generator<int,array{id:int,bytes:int,settings:string,row:array<string,mixed>}>
	 */
	private function source_rows( array $def, array $keys ): \Generator {
		$order = NinjaTablesMapper::plan( $def )['order'];

		if ( NinjaTablesSource::ENGINE_DATATABLES === NinjaTablesSource::engine( $def ) ) {
			foreach ( $this->source->dt_rows( (int) $def['id'], $order ) as $item ) {
				$bytes = 0;
				foreach ( $item['columns'] as $value ) {
					$bytes += null === $value ? 0 : strlen( $value );
				}
				yield array(
					'id'       => $item['id'],
					'bytes'    => $bytes,
					'settings' => $item['settings'],
					'row'      => $bytes > self::MAX_ROW_BYTES ? array( 'ok' => false ) : NinjaTablesMapper::dt_row( $item['columns'], $keys ),
				);
			}
			return;
		}

		foreach ( $this->source->rows( (int) $def['id'], $order ) as $item ) {
			$bytes = strlen( $item['value'] );
			yield array(
				'id'       => $item['id'],
				'bytes'    => $bytes,
				'settings' => $item['settings'],
				'row'      => $bytes > self::MAX_ROW_BYTES ? array( 'ok' => false ) : NinjaTablesMapper::scan_row( $item['value'], $keys ),
			);
		}
	}

	/**
	 * @return array{refusal:string, contradicted:array<string,bool>, stats:array<string,mixed>, spans:list<array{position:int,column:int,span:int}>}
	 */
	private static function refusal( string $message ): array {
		return array(
			'refusal'      => esc_html( $message ),
			'contradicted' => array(),
			'stats'        => array( 'rows' => 0 ),
			'spans'        => array(),
		);
	}

	/**
	 * Whether a row's `settings` column carries any styling -- read without
	 * unserializing (this importer never materializes foreign serialized
	 * data it does not need): empty, "N;" and an empty array are "none".
	 */
	private static function has_row_styles( string $settings ): bool {
		$settings = trim( $settings );

		return '' !== $settings && 'N;' !== $settings && 'a:0:{}' !== $settings && '[]' !== $settings && '{}' !== $settings;
	}

	/**
	 * The write pass: every row again, as string[] cells in mapped column
	 * order. A row that stopped decoding since the validation pass throws
	 * -- `create_from_rows()`/`resync()` then leave no published half-table
	 * (see `Importer`'s own docblock).
	 *
	 * @param array<string,mixed> $def
	 * @param string[]            $keys
	 * @return \Generator<int,string[]>
	 */
	private function cells( array $def, array $keys ): \Generator {
		foreach ( $this->source_rows( $def, $keys ) as $item ) {
			if ( empty( $item['row']['ok'] ) ) {
				throw new ImportException( esc_html__( 'A Ninja Tables row changed while it was being imported and is no longer readable. Import the table again.', '404ops-data-tables' ) );
			}

			yield $item['row']['cells'];
		}
	}

	/**
	 * Turns the window's BODY POSITIONS into the id-keyed hidden set, and
	 * the preserved merges' positions into the id-keyed `CellSpans` map, on
	 * EVERY import (a resync mints new row ids -- TablePressImporter's
	 * `apply_row_state()` explains why both are re-derived, never kept; a
	 * re-import of a table that no longer merges or windows anything clears
	 * what the last one stored).
	 *
	 * HIDDEN ROWS FAIL CLOSED: if the rows written are not the rows
	 * validated, or the write fails, the import says so loudly rather than
	 * leaving rows visible that Ninja Tables never showed. MERGES DEGRADE
	 * (the TablePress rule): when they cannot be lined up or stored, none is
	 * kept -- each lead shows its value in its own column with the empty
	 * cells beside it, nothing disclosed or corrupt -- and the import says so.
	 *
	 * @param list<int>                                      $positions Hidden body positions.
	 * @param list<array{position:int,column:int,span:int}> $spans     Preserved merges.
	 * @throws ImportException When either cannot be matched or stored.
	 */
	private function apply_row_state( int $table_id, array $positions, array $spans, int $written, int $validated ): void {
		$table = $this->tables->find( $table_id );

		if ( null === $table ) {
			throw new ImportException( esc_html__( 'The table rows were imported, but the table could not be reloaded to hide the rows Ninja Tables did not show visitors. Do not publish it: open the table and check its hidden rows.', '404ops-data-tables' ) );
		}

		$had_hidden = ! $table->hidden_rows()->is_empty();
		$had_spans  = ! $table->cell_spans()->is_empty();

		if ( array() === $positions && array() === $spans && ! $had_hidden && ! $had_spans ) {
			return;
		}

		if ( array() !== $positions && $written !== $validated ) {
			throw new ImportException( esc_html__( 'The Ninja Tables table changed while it was being imported, so the rows it did not show visitors could not be matched. Do not publish the imported table: import it again.', '404ops-data-tables' ) );
		}

		$ids   = array();
		$index = 0;
		foreach ( $this->rows->stream( $table->id(), $table->active_batch_id() ) as $row ) {
			$ids[ $index++ ] = (int) $row['id'];
		}

		if ( array() !== $positions || $had_hidden ) {
			$hidden = array();
			foreach ( $positions as $position ) {
				if ( ! isset( $ids[ $position ] ) ) {
					throw new ImportException( esc_html__( 'The table rows were imported, but the rows Ninja Tables did not show visitors could not be matched to them. Do not publish it: open the table and hide those rows yourself.', '404ops-data-tables' ) );
				}
				$hidden[] = $ids[ $position ];
			}

			if ( ! $this->tables->update_hidden_rows( $table_id, HiddenRows::from_array( $hidden ) ) ) {
				throw new ImportException( esc_html__( 'The table rows were imported, but the rows Ninja Tables did not show visitors could not be saved as hidden. Do not publish it: open the table and hide those rows yourself.', '404ops-data-tables' ) );
			}
		}

		if ( array() === $spans && ! $had_spans ) {
			return;
		}

		$keys    = $table->columns()->keys();
		$map     = array();
		$matched = $written === $validated;
		foreach ( $spans as $entry ) {
			if ( ! isset( $ids[ $entry['position'] ], $keys[ $entry['column'] ] ) ) {
				$matched = false;
				break;
			}
			$map[ $ids[ $entry['position'] ] ][ $keys[ $entry['column'] ] ] = $entry['span'];
		}

		$stored = $this->tables->update_cell_spans( $table_id, CellSpans::from_array( $matched ? $map : array() ) );

		if ( ! $matched || ! $stored ) {
			throw new ImportException( esc_html__( 'The table rows were imported, but Ninja Tables\' merged cells could not be kept. The table is otherwise complete; merged cells show their value in one column with the cells beside them empty. Import the table again to retry.', '404ops-data-tables' ) );
		}
	}

	/**
	 * The named refusal for a table whose rows live outside Ninja Tables'
	 * own rows table -- one reason per provider their source defines, each
	 * pointing at this plugin's own equivalent.
	 */
	private static function provider_reason( string $provider ): string {
		switch ( $provider ) {
			case 'csv':
			case 'google-csv':
				return esc_html__( 'This Ninja table displays a linked CSV file or Google Sheet; its rows are fetched from that link, not stored in Ninja Tables. Import the same source here directly instead: a CSV file or a sheet published to the web as CSV through the URL import (publish to web), or a private sheet through the Google Sheets screen\'s service account.', '404ops-data-tables' );
			case 'fluent-form':
				return esc_html__( 'This Ninja table displays Fluent Forms entries; its rows live in Fluent Forms, not in Ninja Tables. Use this plugin\'s "Import from forms" screen instead.', '404ops-data-tables' );
			case 'drag_and_drop':
				return esc_html__( 'This is a Ninja Tables drag-and-drop builder table -- a hand-built layout stored as HTML, not rows and columns of data -- so there is nothing this importer can map.', '404ops-data-tables' );
			case 'wp-posts':
			case 'wp_woo':
			case 'wp_fct':
				return esc_html__( 'This Ninja table is a live query over WordPress posts or store products; its rows are not stored in Ninja Tables. Use this plugin\'s WordPress content or WooCommerce import instead.', '404ops-data-tables' );
			default:
				return esc_html(
					sprintf(
						/* translators: %s: the Ninja Tables data-source name. */
						__( 'This Ninja table reads its rows from the "%s" data source, not from Ninja Tables\' own rows table, so there is nothing stored here to import.', '404ops-data-tables' ),
						$provider
					)
				);
		}
	}

	/**
	 * @return array<string,mixed>
	 * @throws ImportException When the id is not a live Ninja table.
	 */
	private function load_def( string $ninja_id ): array {
		$def = 1 === preg_match( '/^[1-9][0-9]{0,18}$/D', $ninja_id ) ? $this->source->load( (int) $ninja_id ) : null;

		if ( null === $def ) {
			throw new ImportException( esc_html__( 'That Ninja Tables table could not be found.', '404ops-data-tables' ) );
		}

		return $def;
	}
}
