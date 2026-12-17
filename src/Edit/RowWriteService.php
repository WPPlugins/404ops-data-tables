<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Edit;

use Ops404DataTables\Data\BatchWriter;
use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Data\WriteLogRepository;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The one write path for public-safe row editing (dt#5 foundation).
 *
 * Composition, in order, for every operation -- and nothing skips a step:
 *
 *  1. AUTHORIZE (EditPolicy): the actor is an editor or owns the row.
 *  2. VALIDATE the payload against the WRITABLE whitelist, sanitized the
 *     same way the admin grid sanitizes its cells.
 *  3. TYPE-CHECK every surviving value through `Table\TypeCaster` -- the
 *     SAME parsers the read path formats and sorts with. There is no
 *     second conversion path anywhere in this flow.
 *  4. WRITE through `Data\RowRepository`'s compare-and-swap methods, which
 *     run under `Data\QueryLock` (so the typed index is invalidated
 *     before the data changes, exactly as every other repository write).
 *  5. AUDIT: append-only who/when/table/row/op to `ops404_dt_write_log`
 *     -- never the values.
 *  6. BOOKKEEP: refresh the table's cached row_count and bump its
 *     revision, the same post-write steps `Ajax\GridController` performs,
 *     so fingerprint-bound tokens and caches see a public edit exactly as
 *     they see an admin one.
 *
 * Optimistic concurrency: every row carries `edit_revision`, which EVERY
 * accepted write to the row advances (the admin grid's writes included --
 * see `RowRepository::update_cell_owned()`). Updates and deletes must name
 * the revision the client saw; a mismatch answers the CURRENT row back
 * with a refusal, and never silently clobbers.
 *
 * @since 1.10.0
 */
final class RowWriteService {

	public const OUTCOME_STORED  = 'stored';
	public const OUTCOME_STALE   = 'stale';
	public const OUTCOME_MISSING = 'missing';
	public const OUTCOME_ERROR   = 'error';

	private RowRepository $rows;
	private TableRepository $tables;
	private WriteLogRepository $log;

	public function __construct( ?RowRepository $rows = null, ?TableRepository $tables = null, ?WriteLogRepository $log = null ) {
		$this->rows   = $rows ?? new RowRepository();
		$this->tables = $tables ?? new TableRepository();
		$this->log    = $log ?? new WriteLogRepository();
	}

	/**
	 * Creates a row from a public payload.
	 *
	 * The ownership column (when the table designates one) is stamped by
	 * the SERVER with the actor's own identity for own-row actors and left
	 * empty for editors -- in neither case does it come from the payload,
	 * which `sanitize_cells()` refuses for that key in the first place.
	 *
	 * @param TableDef                   $table    The table to write to.
	 * @param array{kind:string,value:string}|null $identity From EditPolicy::visitor_identity().
	 * @param mixed                      $raw      Untrusted `cells` subtree.
	 * @return array{outcome:string,row:array<string,mixed>} outcome: stored|error.
	 * @throws QueryException 400 on validation (never writes).
	 */
	public function create( TableDef $table, ?array $identity, $raw ): array {
		if ( ! EditPolicy::may_write( $table, null, $identity ) ) {
			throw self::forbidden();
		}
		$writable = EditPolicy::writable_columns( $table );
		if ( array() === $writable ) {
			// A table with no writable columns accepts no creates. This is
			// a configuration answer (403 territory); here it simply never
			// writes.
			throw self::no_columns();
		}

		$cells = EditPolicy::sanitize_cells( $table, $raw, $writable );
		$data  = array();
		foreach ( $table->columns()->keys() as $key ) {
			$data[ $key ] = $cells[ $key ] ?? '';
		}

		$own = EditPolicy::ownership_column_key( $table );
		if ( '' !== $own ) {
			$data[ $own ] = EditPolicy::ownership_stamp( $table, $identity );
		}

		$this->type_check( $table, $data );

		$row_id = $this->rows->insert_row(
			$table->id(),
			$table->active_batch_id(),
			$this->rows->next_row_index( $table->id(), $table->active_batch_id() ),
			$data,
			BatchWriter::search_blob( $data, $table->columns(), $table->caster() )
		);

		if ( 0 === $row_id ) {
			return array(
				'outcome' => self::OUTCOME_ERROR,
				'row'     => array(),
			);
		}

		$this->finish( $table, $row_id, WriteLogRepository::OP_CREATE, $identity );

		return array(
			'outcome' => self::OUTCOME_STORED,
			'row'     => $this->public_row( $table, $row_id, $identity ),
		);
	}

	/**
	 * Updates a row's cells against the revision the client saw.
	 *
	 * @param array{kind:string,value:string}|null $identity From EditPolicy::visitor_identity().
	 * @param int                        $revision The revision the client read.
	 * @param mixed                      $raw      Untrusted `cells` subtree.
	 * @return array{outcome:string,row:array<string,mixed>} outcome: stored|stale|missing|error;
	 *         stale carries the CURRENT row so the caller can refuse with it.
	 * @throws QueryException 400 on validation (never writes).
	 */
	public function update( TableDef $table, ?array $identity, int $row_id, int $revision, $raw ): array {
		$row = $this->live_row( $table, $row_id );
		if ( null === $row ) {
			return array(
				'outcome' => self::OUTCOME_MISSING,
				'row'     => array(),
			);
		}
		if ( ! EditPolicy::may_write( $table, $row, $identity ) ) {
			throw self::forbidden();
		}

		$writable = EditPolicy::writable_columns( $table );
		if ( array() === $writable ) {
			throw self::no_columns();
		}

		$cells = EditPolicy::sanitize_cells( $table, $raw, $writable );

		$data = $row['data'];
		foreach ( $cells as $key => $value ) {
			$data[ $key ] = $value;
		}

		$this->type_check( $table, $data );

		$outcome = $this->rows->update_row( $row_id, $data, BatchWriter::search_blob( $data, $table->columns(), $table->caster() ), $revision );

		if ( self::OUTCOME_STORED === $outcome ) {
			$this->finish( $table, $row_id, WriteLogRepository::OP_UPDATE, $identity );
		}

		return array(
			'outcome' => $outcome,
			'row'     => in_array( $outcome, array( self::OUTCOME_STORED, self::OUTCOME_STALE ), true ) ? $this->public_row( $table, $row_id, $identity ) : array(),
		);
	}

	/**
	 * Deletes a row against the revision the client saw.
	 *
	 * @param array{kind:string,value:string}|null $identity From EditPolicy::visitor_identity().
	 * @return array{outcome:string,row:array<string,mixed>} outcome: deleted-row
	 *         summary on success; stale carries the CURRENT row.
	 */
	public function delete( TableDef $table, ?array $identity, int $row_id, int $revision ): array {
		$row = $this->live_row( $table, $row_id );
		if ( null === $row ) {
			return array(
				'outcome' => self::OUTCOME_MISSING,
				'row'     => array(),
			);
		}
		if ( ! EditPolicy::may_write( $table, $row, $identity ) ) {
			throw self::forbidden();
		}

		$outcome = $this->rows->delete_row( $table->id(), $table->active_batch_id(), $row_id, $revision );

		if ( 'deleted' === $outcome ) {
			$this->finish( $table, $row_id, WriteLogRepository::OP_DELETE, $identity );

			// A merged-column entry (dt#23 / P12 slice 2) keyed on the deleted
			// row's id is pruned with it, best-effort like the write log: the
			// rows ARE gone, and an orphan renders nothing. (A hidden row can
			// never reach here -- live_row() treats it as missing -- so there
			// is no hidden-set entry to prune on this path.)
			$spans = $table->cell_spans();
			if ( ! $spans->is_empty() ) {
				$this->tables->update_cell_spans( $table->id(), $spans->without_rows( array( $row_id ) ) );
			}

			return array(
				'outcome' => self::OUTCOME_STORED,
				'row'     => array(
					'id'            => $row_id,
					'edit_revision' => $row['edit_revision'],
					'data'          => array(),
				),
			);
		}

		return array(
			'outcome' => $outcome,
			'row'     => self::OUTCOME_STALE === $outcome ? $this->public_row( $table, $row_id, $identity ) : array(),
		);
	}

	/**
	 * The row as this surface may speak about it: id, its CURRENT revision,
	 * and the visible stored values (the same raw-string contract
	 * `Rest\TablesController`'s rows read documents -- a client that wants
	 * typed values casts with the column types it already fetched).
	 *
	 * @param array{kind:string,value:string}|null $identity
	 * @return array<string,mixed>
	 */
	private function public_row( TableDef $table, int $row_id, ?array $identity ): array {
		$row = $this->live_row( $table, $row_id );
		if ( null === $row || ! EditPolicy::may_write( $table, $row, $identity ) ) {
			return array();
		}

		return array(
			'id'            => $row_id,
			'edit_revision' => $row['edit_revision'],
			'data'          => array_intersect_key( $row['data'], array_flip( $table->columns()->visible()->keys() ) ),
		);
	}

	/**
	 * The row only when it belongs to THIS table's LIVE batch. A row id
	 * from another table, or one stranded in a superseded batch after a
	 * sync, is not this table's row as any visitor can see it.
	 *
	 * @return array{id:int,table_id:int,batch_id:int,row_index:int,edit_revision:int,data:array<string,string>}|null
	 */
	private function live_row( TableDef $table, int $row_id ): ?array {
		$row = $this->rows->find( $row_id );

		// A row hidden from visitors (dt#23 / P12) is not this table's row as
		// any visitor can see it: the public write surface can neither edit
		// it nor learn it exists.
		if ( null === $row || $row['table_id'] !== $table->id() || $row['batch_id'] !== $table->active_batch_id() || $table->hidden_rows()->contains( (int) $row['id'] ) ) {
			return null;
		}

		return $row;
	}

	/**
	 * Typed validation through the read path's own caster. Values that
	 * fail are refused BEFORE any write is attempted; the message names
	 * the column by its LABEL (never a raw key echo, and never the value).
	 *
	 * @param array<string,string> $data Complete next row data.
	 * @throws QueryException 400 `edit_value`.
	 */
	private function type_check( TableDef $table, array $data ): void {
		$caster  = $table->caster();
		$columns = $table->columns();
		foreach ( $data as $key => $value ) {
			$column = $columns->get( (string) $key );
			if ( null === $column || '' === $value ) {
				continue;
			}
			if ( ! $caster->is_valid_value( $column, $value ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $column is not output: it is an object value_error() reads ->label() from to build a localized, sprintf-placeholdered exception message. The throw-argument sniff cannot see through the helper.
				throw self::value_error( $column );
			}
		}
	}

	/**
	 * Post-write steps shared by every accepted write: the audit line, the
	 * cached row_count refresh, and the table revision bump. Best-effort
	 * in the same sense `Ajax\GridController`'s are: a write that landed is
	 * not un-written because its bookkeeping squeaked, but nothing here is
	 * silently swallowed either -- count() is recomputed on every read and
	 * the bump logs on failure.
	 */
	/**
	 * @param array{kind:string,value:string}|null $identity
	 */
	private function finish( TableDef $table, int $row_id, string $op, ?array $identity ): void {
		$is_user = null !== $identity && 'user' === $identity['kind'];

		$this->log->record(
			$table->id(),
			$row_id,
			$op,
			$is_user && EditPolicy::is_editor( $table, $identity ) ? WriteLogRepository::KIND_EDITOR : WriteLogRepository::KIND_OWNER,
			$is_user ? (int) $identity['value'] : 0,
			$is_user ? '' : ( null === $identity ? '' : $identity['value'] )
		);

		$this->tables->set_active_batch(
			$table->id(),
			$table->active_batch_id(),
			$this->rows->count( $table->id(), $table->active_batch_id() )
		);

		if ( 0 === $this->tables->bump_revision( $table->id() ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- same reporting channel GridController uses for a failed bump; the write itself succeeded.
			error_log( sprintf( '404ops Data Tables: public edit on table %d saved but its revision could not be bumped; cached output may be stale.', $table->id() ) );
		}
	}

	private static function no_columns(): QueryException {
		return new QueryException( 'edit_no_columns', __( 'This table does not accept edits yet.', '404ops-data-tables' ), 403 );
	}

	/**
	 * The typed-refusal message names the column by its LABEL, never a raw
	 * key echo, and never the value that was refused.
	 */
	private static function value_error( \Ops404DataTables\Table\ColumnDef $column ): QueryException {
		return new QueryException(
			'edit_value',
			sprintf(
				/* translators: %s: column label. */
				__( 'That value does not fit the column “%s”.', '404ops-data-tables' ),
				$column->label()
			)
		);
	}

	private static function forbidden(): QueryException {
		// Flat 403, never rest_authorization_required_code(): this refusal
		// is reached only PAST the anonymous boundary, so the actor's
		// identity is already established -- the answer to "who are you"
		// was fine, the answer to "may you touch THIS row" is no.
		return new QueryException( 'edit_forbidden', __( 'You can only edit rows that belong to you.', '404ops-data-tables' ), 403 );
	}
}
