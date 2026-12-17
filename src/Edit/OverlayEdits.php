<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Edit;

use Ops404DataTables\Data\BatchWriter;
use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\QueryLock;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Table\SourceOverlay;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * THE write path for a cell edit on a table in OVERLAY MODE (dt#29): the
 * edit lands in the live row AND is recorded in the table's key-based
 * overlay (`Table\SourceOverlay`), so the next refresh re-applies it.
 *
 * Both writes happen under the table's lock -- the same lock every refresh
 * holds for its whole replace -- so a refresh can never slip between them.
 * The overlay is written FIRST: if the row write then fails, the overlay is
 * restored to what it was, so a reported failure never leaves an edit that a
 * later refresh would publish. A refused overlay record (the key column
 * itself, a blank key, a bound) refuses the whole request before anything is
 * written: an edit the overlay cannot keep is never written to a row a
 * refresh would replace.
 *
 * Rows are re-read INSIDE the lock and must belong to the table's CURRENT
 * batch: a request that raced a refresh names rows that no longer exist and
 * writes nothing for them.
 *
 * The caller owns capability, nonce and intent checks, and has already
 * asked `SourceGate::check_cells()`.
 *
 * @since 3.28.0
 */
final class OverlayEdits {

	private TableRepository $tables;
	private RowRepository $rows;

	public function __construct( TableRepository $tables, RowRepository $rows ) {
		$this->tables = $tables;
		$this->rows   = $rows;
	}

	/**
	 * Writes cell edits through the overlay.
	 *
	 * @param list<array{row:int,col:string,value:string}> $cells
	 * @return true|\WP_Error True when every edit landed (cells naming rows
	 *   outside the table's live batch are skipped, never written).
	 */
	public function write( TableDef $table, array $cells ) {
		try {
			return QueryLock::run(
				$table->id(),
				function () use ( $table, $cells ) {
					return $this->write_owned( $table->id(), $cells );
				}
			);
		} catch ( QueryException $error ) {
			return self::failed();
		}
	}

	/**
	 * @param list<array{row:int,col:string,value:string}> $cells
	 * @return true|\WP_Error
	 */
	private function write_owned( int $table_id, array $cells ) {
		$table = $this->tables->find( $table_id, true );
		if ( null === $table ) {
			return self::failed();
		}

		$before  = SourceOverlay::from_array( $table->setting( SourceOverlay::SETTING ) );
		$overlay = $before;
		if ( ! $overlay->is_active() ) {
			return new \WP_Error( 'overlay_off', __( 'Local edits over the source are not turned on for this table.', '404ops-data-tables' ), array( 'status' => 403 ) );
		}

		$key_col = $overlay->key_column();
		$writes  = array();
		$current = array();

		foreach ( $cells as $cell ) {
			if ( null === $table->columns()->get( $cell['col'] ) ) {
				continue;
			}

			$row = $current[ $cell['row'] ] ?? $this->rows->find( $cell['row'] );
			if ( null === $row || $row['table_id'] !== $table->id() || $row['batch_id'] !== $table->active_batch_id() ) {
				continue;
			}

			if ( $cell['col'] === $key_col ) {
				return new \WP_Error( 'overlay_key_column', __( 'The key column identifies each row in the source, so it cannot be edited here. Change it in the source, then refresh.', '404ops-data-tables' ), array( 'status' => 403 ) );
			}

			$row_key = (string) ( $row['data'][ $key_col ] ?? '' );
			$next    = $overlay->record( $row_key, $cell['col'], (string) ( $row['data'][ $cell['col'] ] ?? '' ), $cell['value'] );
			if ( null === $next ) {
				return self::refused( $row_key );
			}

			$overlay                                     = $next;
			$row['data'][ $cell['col'] ]                 = $cell['value'];
			$current[ $cell['row'] ]                     = $row;
			$writes[ $cell['row'] . '|' . $cell['col'] ] = $cell;
		}

		if ( array() === $writes ) {
			return true;
		}

		$stored = $this->tables->update_source_pipeline(
			$table->id(),
			static function () use ( $overlay ): array {
				return array( SourceOverlay::SETTING => $overlay->to_array() );
			}
		);
		if ( ! $stored ) {
			return self::failed();
		}

		$columns = $table->columns();
		$caster  = $table->caster();
		foreach ( $writes as $cell ) {
			$data = $current[ $cell['row'] ]['data'];
			if ( ! $this->rows->update_cell( $cell['row'], $cell['col'], $cell['value'], BatchWriter::search_blob( $data, $columns, $caster ) ) ) {
				// Put the overlay back: the caller is about to say "not saved",
				// and an edit a refresh would later publish must not survive
				// that sentence. (Cells that did land are reloaded by the
				// grid; their overlay entries are restored WITH the rest, so
				// the next refresh brings back the source value for them --
				// the honest outcome of a request reported as failed.)
				$this->tables->update_source_pipeline(
					$table->id(),
					static function () use ( $before ): array {
						return array( SourceOverlay::SETTING => $before->to_array() );
					}
				);
				return self::failed();
			}
		}

		return true;
	}

	/**
	 * "Keep my edit" for a conflicted entry: the entry is rebased onto the
	 * current source value and the local value is written into the live row
	 * the key names now. "Use the source" / "Discard" removes the entry (the
	 * row already shows the source value).
	 *
	 * @return true|\WP_Error
	 */
	public function resolve( TableDef $table, string $row_key, string $col, bool $keep ) {
		try {
			return QueryLock::run(
				$table->id(),
				function () use ( $table, $row_key, $col, $keep ) {
					$fresh = $this->tables->find( $table->id(), true );
					if ( null === $fresh ) {
						return self::failed();
					}
					$overlay = SourceOverlay::from_array( $fresh->setting( SourceOverlay::SETTING ) );
					$entry   = $overlay->entry_for( $row_key, $col );
					$next    = $keep ? $overlay->keep( $row_key, $col ) : $overlay->discard( $row_key, $col );
					if ( null === $next || null === $entry ) {
						return new \WP_Error( 'overlay_nothing', __( 'That local edit is no longer waiting for review. Reload the page to see the current list.', '404ops-data-tables' ), array( 'status' => 409 ) );
					}

					$row = $keep ? $this->row_by_key( $fresh, $overlay->key_column(), $row_key ) : null;
					if ( $keep && null === $row ) {
						return new \WP_Error( 'overlay_nothing', __( 'That local edit is no longer waiting for review. Reload the page to see the current list.', '404ops-data-tables' ), array( 'status' => 409 ) );
					}

					if ( ! $this->tables->update_source_pipeline(
						$fresh->id(),
						static function () use ( $next ): array {
							return array( SourceOverlay::SETTING => $next->to_array() );
						}
					) ) {
						return self::failed();
					}

					if ( null !== $row ) {
						$data         = $row['data'];
						$data[ $col ] = $entry['v'];
						if ( ! $this->rows->update_cell( $row['id'], $col, $entry['v'], BatchWriter::search_blob( $data, $fresh->columns(), $fresh->caster() ) ) ) {
							$this->tables->update_source_pipeline(
								$fresh->id(),
								static function () use ( $overlay ): array {
									return array( SourceOverlay::SETTING => $overlay->to_array() );
								}
							);
							return self::failed();
						}
					}

					return true;
				}
			);
		} catch ( QueryException $error ) {
			return self::failed();
		}
	}

	/**
	 * The live row whose key column holds $row_key. One bounded stream of
	 * the batch; an admin action, never a page view.
	 *
	 * @return array{id:int,data:array<string,string>}|null
	 */
	private function row_by_key( TableDef $table, string $key_col, string $row_key ): ?array {
		foreach ( $this->rows->stream( $table->id(), $table->active_batch_id() ) as $row ) {
			if ( (string) ( $row['data'][ $key_col ] ?? '' ) === $row_key ) {
				return array(
					'id'   => (int) $row['id'],
					'data' => $row['data'],
				);
			}
		}

		return null;
	}

	private static function refused( string $row_key ): \WP_Error {
		if ( '' === trim( $row_key ) ) {
			return new \WP_Error( 'overlay_blank_key', __( 'This row has no value in the key column, so a local edit could not be matched to it after a refresh. Fill the key in the source first.', '404ops-data-tables' ), array( 'status' => 403 ) );
		}

		return new \WP_Error(
			'overlay_refused',
			sprintf(
				/* translators: 1: most local edits a table keeps, 2: longest value kept, in characters. */
				__( 'That edit could not be kept over the source: a table keeps at most %1$d local edits, each up to %2$d characters. Resolve or discard some in Refresh rules, or change the source instead.', '404ops-data-tables' ),
				SourceOverlay::MAX_EDITS,
				SourceOverlay::MAX_VALUE
			),
			array( 'status' => 403 )
		);
	}

	private static function failed(): \WP_Error {
		return new \WP_Error( 'overlay_failed', __( 'That change could not be saved. The table is unchanged — reload the page and try again.', '404ops-data-tables' ), array( 'status' => 500 ) );
	}
}
