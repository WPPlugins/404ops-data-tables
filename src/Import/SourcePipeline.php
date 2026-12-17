<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Support\Clock;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\CellSpans;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\HiddenRows;
use Ops404DataTables\Table\OverlayPass;
use Ops404DataTables\Table\RowStateCarry;
use Ops404DataTables\Table\SourceOverlay;
use Ops404DataTables\Table\SourceTransforms;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * What a refresh does to each source row BEFORE it lands, and to the table's
 * row-identity state BEFORE the new batch is published (dt#29). One instance
 * per `Importer::resync()`, built from the table as it stands inside the
 * refresh's ownership window.
 *
 * Row by row (`shape()`), in this order:
 *  1. the table's SOURCE TRANSFORMATIONS (`Table\SourceTransforms`);
 *  2. its KEY-BASED OVERLAY (`Table\SourceOverlay` via `Table\OverlayPass`),
 *     which also proves the key column unique and non-blank -- a key problem
 *     throws, so the batch is never published and the table is untouched.
 *
 * Once the batch is written (`settle()`), the state keyed by row id is
 * recomputed against the new ids: source-DECLARED state is re-derived from
 * the source (`DeclaredRowState`); everything else is CARRIED by the key
 * column (`Table\RowStateCarry`). The answer -- the settings patch and the
 * re-keyed columns -- is published by `TableRepository::set_active_batch()`
 * in the SAME write that promotes the batch: no window shows new rows with
 * stale state.
 *
 * HIDDEN ROWS FAIL CLOSED: a table that hides rows, whose source declares no
 * hidden set and which has no key column to carry its own by, refuses the
 * refresh (named, table untouched) rather than publishing rows a visitor was
 * never meant to see. Merges and styles degrade instead, and the report says
 * how many merges could not be re-applied.
 *
 * A table this pipeline does not apply to -- a join (a materialized result),
 * a private API mirror (the add-on's own contract) -- is resynced exactly as
 * before; so is any table with nothing configured and no row-keyed state.
 *
 * @since 3.28.0
 */
final class SourcePipeline {

	/** The table-settings key of the last refresh's outcome (read by the admin's Refresh rules tab). */
	public const LAST = 'source_refresh_last';

	private TableDef $table;
	private SourceTransforms $transforms;
	private SourceOverlay $overlay;
	private ?OverlayPass $pass = null;
	private ?DeclaredRowState $declared;

	private function __construct( TableDef $table, SourceTransforms $transforms, SourceOverlay $overlay, ?DeclaredRowState $declared ) {
		$this->table      = $table;
		$this->transforms = $transforms;
		$this->overlay    = $overlay;
		$this->declared   = $declared;
		if ( $overlay->is_active() ) {
			$this->pass = new OverlayPass( $overlay );
		}
	}

	/**
	 * Whether a table of this source type takes source rules at all: every
	 * re-readable source except a join (rebuilt from other tables) and a
	 * private API mirror (the add-on's own contract).
	 */
	public static function supports( TableDef $table ): bool {
		return ! in_array( $table->source_type(), array( Sources::JOIN, Sources::PRIVATE_JSON, Sources::MANUAL, '' ), true );
	}

	public static function for_table( TableDef $table, ?DeclaredRowState $declared = null ): ?self {
		if ( ! self::supports( $table ) ) {
			return null;
		}

		return new self(
			$table,
			SourceTransforms::from_array( $table->setting( SourceTransforms::SETTING ) ),
			SourceOverlay::from_array( $table->setting( SourceOverlay::SETTING ) ),
			$declared
		);
	}

	/**
	 * One incoming row, shaped: transformed, then overlaid.
	 *
	 * @param array<string,string> $data
	 * @return array<string,string>
	 * @throws ImportException On a blank or duplicate key (overlay mode).
	 */
	public function shape( array $data ): array {
		if ( ! $this->transforms->is_empty() ) {
			$data = $this->transforms->apply( $data );
		}

		if ( null !== $this->pass ) {
			$data  = $this->pass->row( $data );
			$error = $this->pass->error();
			if ( null !== $error ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- key_error() returns an ImportException whose message is esc_html()-escaped at its mint.
				throw self::key_error( $this->table, $this->overlay, $error );
			}
		}

		return $data;
	}

	/**
	 * The named key refusal, shared with the admin's "turn overlay mode on"
	 * check so the two can never word the same problem differently.
	 *
	 * @param array{code:string,line:int,value:string} $error
	 */
	public static function key_error( TableDef $table, SourceOverlay $overlay, array $error ): ImportException {
		$column = $table->columns()->get( $overlay->key_column() );
		$label  = null !== $column ? $column->label() : $overlay->key_column();

		if ( OverlayPass::ERROR_BLANK_KEY === $error['code'] ) {
			return new ImportException(
				esc_html(
					sprintf(
						/* translators: 1: key column label, 2: 1-based row number in the source. */
						__( 'The key column "%1$s" is blank in source row %2$d. Local edits are kept by that column, so every row needs a value in it. The table is unchanged: fill the key in the source, pick a different key column, or turn local edits off in Refresh rules.', '404ops-data-tables' ),
						$label,
						$error['line']
					)
				)
			);
		}

		return new ImportException(
			esc_html(
				sprintf(
					/* translators: 1: key column label, 2: the repeated value, 3: 1-based row number in the source. */
					__( 'The key column "%1$s" repeats the value "%2$s" (source row %3$d). Local edits are kept by that column, so its values must be unique. The table is unchanged: fix the duplicate in the source, pick a different key column, or turn local edits off in Refresh rules.', '404ops-data-tables' ),
					$label,
					$error['value'],
					$error['line']
				)
			)
		);
	}

	/**
	 * Recomputes the row-keyed state against the written batch, before it is
	 * published.
	 *
	 * @return array{settings:array<string,mixed>,columns:ColumnSet|null}
	 *   An empty settings patch and null columns mean "publish exactly as
	 *   before" (nothing configured, nothing keyed by row id).
	 * @throws ImportException When hidden rows cannot be carried (fail closed)
	 *   or declared state cannot be lined up.
	 */
	public function settle( RowRepository $rows, int $batch_id, ColumnSet $columns, Report $report ): array {
		$hidden   = $this->table->hidden_rows();
		$spans    = $this->table->cell_spans();
		$key_col  = $this->overlay->is_active() ? $this->overlay->key_column() : '';
		$styled   = self::has_styles( $columns );
		$patch    = array();
		$settled  = null;
		$summary  = array();
		$has_rows = ! $hidden->is_empty() || ! $spans->is_empty() || null !== $this->declared || ( '' !== $key_col && $styled );

		if ( ! $has_rows && null === $this->pass && $this->transforms->is_empty() ) {
			return array(
				'settings' => array(),
				'columns'  => null,
			);
		}

		// The new batch, in source order: ids, and (in overlay mode) each
		// key's new id. Row DATA is kept only for rows a carried merge
		// touches, so the walk stays one id per row.
		$needed_keys = array();
		$old_keys    = array();
		if ( '' !== $key_col && ( ! $hidden->is_empty() || ! $spans->is_empty() || $styled ) ) {
			$old_ids = $hidden->ids();
			foreach ( $spans->to_array() as $row_id => $unused ) {
				$old_ids[] = (int) $row_id;
			}
			foreach ( $columns as $col ) {
				foreach ( array_keys( $col->styles()->to_array() ) as $row_id ) {
					$old_ids[] = (int) $row_id;
				}
			}
			$old_keys = $this->old_keys( $rows, array_values( array_unique( $old_ids ) ), $key_col );
			foreach ( $spans->to_array() as $row_id => $unused ) {
				if ( isset( $old_keys[ (int) $row_id ] ) ) {
					$needed_keys[ $old_keys[ (int) $row_id ] ] = true;
				}
			}
		}

		$ids      = array();
		$new_ids  = array();
		$new_data = array();
		if ( $has_rows ) {
			foreach ( $rows->stream( $this->table->id(), $batch_id ) as $row ) {
				$ids[] = (int) $row['id'];
				if ( '' !== $key_col ) {
					$key = (string) ( $row['data'][ $key_col ] ?? '' );
					if ( '' !== $key ) {
						$new_ids[ $key ] = (int) $row['id'];
						if ( isset( $needed_keys[ $key ] ) ) {
							$new_data[ (int) $row['id'] ] = $row['data'];
						}
					}
				}
			}
		}

		$declared = null !== $this->declared ? $this->declared->resolve( $ids, $columns->keys() ) : array(
			'hidden' => null,
			'spans'  => null,
			'notes'  => array(),
		);
		foreach ( $declared['notes'] as $note ) {
			$report->add_note( $note );
		}

		// Hidden rows: declared, carried by key, or the refresh fails closed.
		if ( null !== $declared['hidden'] ) {
			$patch[ HiddenRows::SETTING ] = HiddenRows::from_array( $declared['hidden'] )->ids();
		} elseif ( ! $hidden->is_empty() ) {
			if ( '' === $key_col ) {
				throw new ImportException(
					esc_html(
						sprintf(
							/* translators: %d: number of rows hidden from visitors. */
							_n(
								'This table hides %d row from visitors, and a refresh replaces every row: without a key column there is no way to know which new row is the hidden one. The table is unchanged. Set a key column in Refresh rules, or show the row to visitors, then refresh again.',
								'This table hides %d rows from visitors, and a refresh replaces every row: without a key column there is no way to know which new rows are the hidden ones. The table is unchanged. Set a key column in Refresh rules, or show the rows to visitors, then refresh again.',
								$hidden->count(),
								'404ops-data-tables'
							),
							$hidden->count()
						)
					)
				);
			}
			$carry                        = RowStateCarry::hidden( $hidden, $old_keys, $new_ids );
			$patch[ HiddenRows::SETTING ] = $carry['ids'];
		}

		// Merged cells: declared, carried by key, or dropped and counted.
		$merges_kept    = 0;
		$merges_dropped = 0;
		if ( null !== $declared['spans'] ) {
			$declared_spans              = CellSpans::from_array( $declared['spans'] );
			$patch[ CellSpans::SETTING ] = $declared_spans->to_array();
			$merges_kept                 = self::merge_count( $declared_spans );
		} elseif ( ! $spans->is_empty() ) {
			if ( '' === $key_col ) {
				$merges_dropped              = self::merge_count( $spans );
				$patch[ CellSpans::SETTING ] = array();
			} else {
				$carry                       = RowStateCarry::spans( $spans, $old_keys, $new_ids, $new_data, $columns->keys() );
				$patch[ CellSpans::SETTING ] = CellSpans::from_array( $carry['spans'] )->to_array();
				$merges_kept                 = $carry['kept'];
				$merges_dropped              = $carry['dropped'];
			}
		}
		if ( $merges_kept > 0 && null === $declared['spans'] ) {
			$report->add_note(
				sprintf(
					/* translators: %d: number of merged cells re-applied. */
					_n( '%d merged cell was re-applied to its row after the refresh.', '%d merged cells were re-applied to their rows after the refresh.', $merges_kept, '404ops-data-tables' ),
					$merges_kept
				)
			);
		}
		if ( $merges_dropped > 0 ) {
			$report->add_note(
				'' === $key_col
					? sprintf(
						/* translators: %d: number of merged cells. */
						_n( '%d merged cell could not be re-applied: a refresh replaces every row, and without a key column there is no way to know which new row it belongs to. Its cells show unmerged. Set a key column in Refresh rules to keep merges across refreshes.', '%d merged cells could not be re-applied: a refresh replaces every row, and without a key column there is no way to know which new rows they belong to. Their cells show unmerged. Set a key column in Refresh rules to keep merges across refreshes.', $merges_dropped, '404ops-data-tables' ),
						$merges_dropped
					)
					: sprintf(
						/* translators: %d: number of merged cells. */
						_n( '%d merged cell could not be re-applied: its row left the source, or the cells it covered now hold values a merge would hide. Its cells show unmerged.', '%d merged cells could not be re-applied: their rows left the source, or the cells they covered now hold values a merge would hide. Their cells show unmerged.', $merges_dropped, '404ops-data-tables' ),
						$merges_dropped
					)
			);
		}

		// Per-cell styles: carried by key; without one they stay as they
		// were (inert against ids that no longer exist -- the pre-existing
		// behaviour of every refresh).
		if ( '' !== $key_col && $styled ) {
			$settled = $columns;
			foreach ( $columns as $col ) {
				if ( ! $col->styles()->is_empty() ) {
					$settled = $settled->with( $col->with_styles( RowStateCarry::styles( $col->styles(), $old_keys, $new_ids ) ) );
				}
			}
		}

		// The overlay's next state, and what the report says about it.
		if ( null !== $this->pass ) {
			$outcome                         = $this->pass->finish();
			$patch[ SourceOverlay::SETTING ] = $outcome['overlay']->to_array();
			$summary                         = array(
				'applied'   => $outcome['applied'],
				'retired'   => $outcome['retired'],
				'conflicts' => $outcome['conflicts'],
				'orphans'   => $outcome['orphans'],
			);
			if ( $outcome['applied'] > 0 ) {
				$report->add_note(
					sprintf(
						/* translators: %d: number of local cell edits. */
						_n( '%d local edit was re-applied over the refreshed source.', '%d local edits were re-applied over the refreshed source.', $outcome['applied'], '404ops-data-tables' ),
						$outcome['applied']
					)
				);
			}
			if ( $outcome['retired'] > 0 ) {
				$report->add_note(
					sprintf(
						/* translators: %d: number of local cell edits. */
						_n( '%d local edit now matches the source and was retired.', '%d local edits now match the source and were retired.', $outcome['retired'], '404ops-data-tables' ),
						$outcome['retired']
					)
				);
			}
			if ( $outcome['conflicts'] + $outcome['orphans'] > 0 ) {
				$report->add_note(
					sprintf(
						/* translators: 1: number of conflicting edits, 2: number of edits whose row left the source. */
						__( 'Local edits need review in Refresh rules: %1$d conflict with a changed source value (the source value shows until you decide), %2$d belong to rows no longer in the source. None were discarded.', '404ops-data-tables' ),
						$outcome['conflicts'],
						$outcome['orphans']
					)
				);
			}
		}

		$patch[ self::LAST ] = array(
			'at'             => Clock::now_mysql(),
			'steps'          => $this->transforms->count(),
			'merges_kept'    => $merges_kept,
			'merges_dropped' => $merges_dropped,
		) + $summary;

		return array(
			'settings' => $patch,
			'columns'  => $settled,
		);
	}

	/**
	 * The key values of the given OLD row ids (still in the database: the
	 * old batch is purged only after the promotion).
	 *
	 * @param list<int> $old_ids
	 * @return array<int,string>
	 */
	private function old_keys( RowRepository $rows, array $old_ids, string $key_col ): array {
		$out = array();
		foreach ( array_chunk( $old_ids, 500 ) as $chunk ) {
			foreach ( $rows->by_ids( $chunk ) as $row ) {
				if ( (int) $row['table_id'] !== $this->table->id() ) {
					continue;
				}
				$key = (string) ( $row['data'][ $key_col ] ?? '' );
				if ( '' !== $key ) {
					$out[ (int) $row['id'] ] = $key;
				}
			}
		}

		return $out;
	}

	private static function has_styles( ColumnSet $columns ): bool {
		foreach ( $columns as $col ) {
			if ( ! $col->styles()->is_empty() ) {
				return true;
			}
		}

		return false;
	}

	/** Merges in a map: one per lead (a covered cell is part of its lead's merge). */
	private static function merge_count( CellSpans $spans ): int {
		$count = 0;
		foreach ( $spans->to_array() as $columns ) {
			foreach ( $columns as $entry ) {
				if ( ! is_array( $entry ) || ! isset( $entry['of'] ) ) {
					++$count;
				}
			}
		}

		return $count;
	}
}
