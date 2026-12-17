<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Agent;

use Ops404AgentGate\Extensions\Context as GateContext;
use Ops404AiAgentConnector\Integration\Context as ConnectorContext;
use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Data\BatchWriter;
use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Data\WriteLogRepository;
use Ops404DataTables\Edit\EditPolicy;
use Ops404DataTables\Edit\SourceGate;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Sync\FileRefreshService;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Sync\SyncRunner;
use Ops404DataTables\Sync\WooCustomerSourceService;
use Ops404DataTables\Sync\WooOrderSourceService;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\TableDef;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The three WRITE tools (scope `404ops-data-tables:tables:write`), each a
 * `prepare` + `apply` pair Agent Gate queues for an administrator's approval:
 * add rows, update one cell, refresh a source-backed table.
 *
 * PREPARE decides and describes, and changes nothing. Agent Gate runs it with
 * the ACTING USER as WordPress's current user when the agent asks (a dry run
 * stops there), each time the Approval Queue shows the request, and again at
 * approval -- so every check below (the user's authority over the table, the
 * table accepting local edits, the columns being writable, every value
 * fitting its column's type, the row still being the one the agent read) is
 * re-made against the table as it stands when an administrator approves. The
 * preview is the exact change: each new row's values; the cell's old value
 * and its new one; the rows a refresh will replace.
 *
 * APPLY carries out the stored plan in the approving administrator's request
 * and makes no permission decision of its own (Agent Gate's contract) -- but
 * it re-validates the DATA it is about to write: every value against its
 * column's CURRENT type through `Table\TypeCaster::is_valid_value()` (the
 * parser the editor, the grid and the public edit surface all use), and a
 * cell update through the row's `edit_revision` compare-and-swap, so a row
 * that changed after the preview is never silently overwritten. A refusal
 * leaves the table untouched and returns the request to the queue with the
 * reason.
 *
 * SOURCE-BACKED TABLES REFUSE ROW EDITS exactly as the editor does: the one
 * gate both write surfaces ask (`Edit\SourceGate`) answers here too, with its
 * own sentence. Refreshing is how such a table changes.
 *
 * Every accepted row write is bookkept the way the public edit surface
 * bookkeeps its own (`Edit\RowWriteService`): one write-log line per row
 * (actor kind `agent`, the acting user -- never the values), the cached row
 * count, and the table revision.
 *
 * @since 3.23.0
 */
final class RowWriter {

	/** The most rows one request may add. */
	public const MAX_ADD_ROWS = 25;

	/** The most rows one request may delete (each is quoted in the preview). */
	public const MAX_DELETE_ROWS = 25;

	/** The most rows one request may hide or show. */
	public const MAX_VISIBILITY_ROWS = 50;

	/** A deleted or hidden row is described by at most this many visible columns. */
	private const PREVIEW_COLUMNS = 6;

	/** The most preview lines (Agent Gate shows at most 20). */
	private const PREVIEW_LINES = 20;

	/** Preview values are quoted up to this many characters. */
	private const PREVIEW_VALUE = 120;

	private TableRepository $tables;
	private RowRepository $rows;
	private SyncRunner $sync;
	private FileRefreshService $refresher;
	private WriteLogRepository $log;

	public function __construct( TableRepository $tables, RowRepository $rows, SyncRunner $sync, FileRefreshService $refresher, ?WriteLogRepository $log = null ) {
		$this->tables    = $tables;
		$this->rows      = $rows;
		$this->sync      = $sync;
		$this->refresher = $refresher;
		$this->log       = $log ?? new WriteLogRepository();
	}

	/**
	 * Whether an agent acting with $authority may change $table's rows at
	 * all: its rows are servable, its source does not re-read them, and at
	 * least one column is writable.
	 *
	 * @param string $authority TableAccess::FULL or ::EDITOR.
	 * @return array<string,ColumnDef>|WP_Error The writable columns.
	 */
	public function editable( TableDef $table, string $authority ) {
		$refused = TableAccess::rows_error( $table );
		if ( null !== $refused ) {
			return $refused;
		}

		$gate = SourceGate::check( $table );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		$writable = TableAccess::writable( $table, $authority );
		if ( array() === $writable ) {
			return new WP_Error( 'no_writable_columns', __( 'This table has no columns an agent may change.', '404ops-data-tables' ), array( 'status' => 403 ) );
		}

		return $writable;
	}

	// -- add rows --------------------------------------------------------------

	/**
	 * `prepare` for `404ops-data-tables/add_rows`.
	 *
	 * @param array<string,mixed> $args
	 * @return array{args:array<string,mixed>,preview:array<string,mixed>}|WP_Error
	 */
	public function prepare_add_rows( array $args, GateContext|ConnectorContext $context ) {
		$target = $this->target( $args, $context );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		list( $table, $writable ) = $target;

		$raw = $args['rows'] ?? null;
		if ( ! is_array( $raw ) || array() === $raw || array_values( $raw ) !== $raw || count( $raw ) > self::MAX_ADD_ROWS ) {
			return new WP_Error(
				'bad_rows',
				sprintf(
					/* translators: %d: the most rows one request may add. */
					__( 'Send "rows" as a list of 1 to %d objects, each mapping column keys to text values.', '404ops-data-tables' ),
					self::MAX_ADD_ROWS
				),
				array( 'status' => 400 )
			);
		}

		$rows  = array();
		$lines = array();
		foreach ( $raw as $index => $cells ) {
			$clean = $this->clean_cells( $table, $cells, $writable );
			if ( is_wp_error( $clean ) ) {
				return self::numbered( $clean, $index + 1 );
			}
			$rows[] = $clean;

			$parts = array();
			foreach ( $clean as $key => $value ) {
				$parts[] = sprintf( '%s = "%s"', $writable[ $key ]->label(), self::quote( $value ) );
			}
			$lines[] = sprintf(
				/* translators: 1: row number in the request, 2: "Column = value" pairs. */
				__( 'New row %1$d: %2$s', '404ops-data-tables' ),
				$index + 1,
				implode( ', ', $parts )
			);
		}

		if ( count( $lines ) > self::PREVIEW_LINES ) {
			$more    = count( $lines ) - ( self::PREVIEW_LINES - 1 );
			$lines   = array_slice( $lines, 0, self::PREVIEW_LINES - 1 );
			$lines[] = sprintf(
				/* translators: %d: rows not listed. */
				_n( '...and %d more row.', '...and %d more rows.', $more, '404ops-data-tables' ),
				$more
			);
		}

		return array(
			'args'    => array(
				'table_id' => $table->id(),
				'rows'     => $rows,
			),
			'preview' => array(
				'summary' => sprintf(
					/* translators: 1: number of rows, 2: table name. */
					_n( 'Adds %1$d row to the table "%2$s".', 'Adds %1$d rows to the table "%2$s".', count( $rows ), '404ops-data-tables' ),
					count( $rows ),
					$table->name()
				),
				'lines'   => $lines,
				'link'    => self::link( $table ),
			),
		);
	}

	/**
	 * `apply` for `404ops-data-tables/add_rows`: all rows land, or none do.
	 *
	 * @param array<string,mixed> $args The stored plan.
	 * @return true|WP_Error
	 */
	public function apply_add_rows( array $args, GateContext|ConnectorContext $context ) {
		$table = $this->apply_target( $args );
		if ( is_wp_error( $table ) ) {
			return $table;
		}

		$planned = isset( $args['rows'] ) && is_array( $args['rows'] ) ? $args['rows'] : array();
		$rows    = array();
		foreach ( $planned as $index => $cells ) {
			$data = $this->complete_row( $table, is_array( $cells ) ? $cells : array() );
			if ( is_wp_error( $data ) ) {
				return self::numbered( $data, (int) $index + 1 );
			}
			$rows[] = $data;
		}
		if ( array() === $rows ) {
			return new WP_Error( 'bad_rows', __( 'The request has no rows to add.', '404ops-data-tables' ), array( 'status' => 400 ) );
		}

		$inserted = array();
		$caster   = $table->caster();
		foreach ( $rows as $data ) {
			$row_id = $this->rows->insert_row(
				$table->id(),
				$table->active_batch_id(),
				$this->rows->next_row_index( $table->id(), $table->active_batch_id() ),
				$data,
				BatchWriter::search_blob( $data, $table->columns(), $caster )
			);
			if ( 0 === $row_id ) {
				// All or nothing: take back what landed, so a failed request
				// never leaves half its rows behind.
				if ( array() !== $inserted ) {
					$this->rows->delete_rows( $inserted );
				}

				return self::write_failed();
			}
			$inserted[] = $row_id;
		}

		$this->finish( $table, $inserted, WriteLogRepository::OP_CREATE, $context->user_id() );

		return true;
	}

	// -- update one cell -------------------------------------------------------

	/**
	 * `prepare` for `404ops-data-tables/update_cell`.
	 *
	 * @param array<string,mixed> $args
	 * @return array{args:array<string,mixed>,preview:array<string,mixed>}|WP_Error
	 */
	public function prepare_update_cell( array $args, GateContext|ConnectorContext $context ) {
		$target = $this->target( $args, $context );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		list( $table, $writable ) = $target;

		$row = $this->live_row( $table, (int) ( $args['row_id'] ?? 0 ) );
		if ( null === $row ) {
			return self::row_missing();
		}

		$key = (string) ( $args['column'] ?? '' );
		if ( ! isset( $writable[ $key ] ) ) {
			return new WP_Error( 'column_not_writable', __( 'No column an agent may change has that key.', '404ops-data-tables' ), array( 'status' => 400 ) );
		}

		$clean = $this->clean_cells( $table, array( $key => $args['value'] ?? null ), $writable );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$value = $clean[ $key ];
		$old   = (string) ( $row['data'][ $key ] ?? '' );

		if ( isset( $args['revision'] ) && (int) $args['revision'] !== $row['edit_revision'] ) {
			return new WP_Error(
				'row_changed',
				__( 'The row changed after you read it. Read it again, then ask again.', '404ops-data-tables' ),
				array(
					'status'           => 409,
					'current_revision' => $row['edit_revision'],
				)
			);
		}
		if ( $old === $value ) {
			return new WP_Error( 'no_change', __( 'That cell already holds this value.', '404ops-data-tables' ), array( 'status' => 400 ) );
		}

		$column = $writable[ $key ];

		return array(
			'args'    => array(
				'table_id' => $table->id(),
				'row_id'   => $row['id'],
				'column'   => $key,
				'value'    => $value,
				'revision' => $row['edit_revision'],
			),
			'preview' => array(
				'summary' => sprintf(
					/* translators: 1: column label, 2: table name. */
					__( 'Changes one %1$s cell in the table "%2$s".', '404ops-data-tables' ),
					$column->label(),
					$table->name()
				),
				'lines'   => array(
					sprintf(
						/* translators: 1: row id, 2: an identifying "Column = value" for the row. */
						__( 'Row %1$d (%2$s)', '404ops-data-tables' ),
						$row['id'],
						self::identify( $table, $row['data'], $key )
					),
					sprintf(
						/* translators: 1: column label, 2: old value, 3: new value. */
						__( '%1$s: "%2$s" becomes "%3$s"', '404ops-data-tables' ),
						$column->label(),
						self::quote( $old ),
						self::quote( $value )
					),
				),
				'link'    => self::link( $table ),
			),
		);
	}

	/**
	 * `apply` for `404ops-data-tables/update_cell`: lands only on the revision the
	 * preview described.
	 *
	 * @param array<string,mixed> $args The stored plan.
	 * @return true|WP_Error
	 */
	public function apply_update_cell( array $args, GateContext|ConnectorContext $context ) {
		$table = $this->apply_target( $args );
		if ( is_wp_error( $table ) ) {
			return $table;
		}

		$row = $this->live_row( $table, (int) ( $args['row_id'] ?? 0 ) );
		if ( null === $row ) {
			return self::row_missing();
		}

		$key  = (string) ( $args['column'] ?? '' );
		$data = $row['data'];

		$data[ $key ] = (string) ( $args['value'] ?? '' );

		$checked = $this->complete_row( $table, array( $key => $data[ $key ] ) );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		$outcome = $this->rows->update_row( $row['id'], $data, BatchWriter::search_blob( $data, $table->columns(), $table->caster() ), (int) ( $args['revision'] ?? -1 ) );

		if ( 'stale' === $outcome ) {
			return new WP_Error( 'row_changed', __( 'The row changed after this request was made, so nothing was written. Ask the agent to read it again.', '404ops-data-tables' ), array( 'status' => 409 ) );
		}
		if ( 'missing' === $outcome ) {
			return self::row_missing();
		}
		if ( 'stored' !== $outcome ) {
			return self::write_failed();
		}

		$this->finish( $table, array( $row['id'] ), WriteLogRepository::OP_UPDATE, $context->user_id() );

		return true;
	}

	// -- refresh ---------------------------------------------------------------

	/**
	 * Which re-read a table's source supports: `sync` (a remote source the
	 * "Sync now" action re-fetches) or `refresh` (a retained source file or
	 * descriptor "Refresh source" re-reads), or null for neither. The same
	 * two oracles the tables list and the REST automation surface ask.
	 */
	public function refresh_operation( TableDef $table ): ?string {
		if ( SyncRunner::can_sync( $table ) ) {
			return 'sync';
		}
		if ( $this->refresher->can_refresh_via_own_store( $table ) ) {
			return 'refresh';
		}

		return null;
	}

	/**
	 * `prepare` for `404ops-data-tables/refresh_table`.
	 *
	 * @param array<string,mixed> $args
	 * @return array{args:array<string,mixed>,preview:array<string,mixed>}|WP_Error
	 */
	public function prepare_refresh( array $args, GateContext|ConnectorContext $context ) {
		$table = TableAccess::find( $this->tables, (int) ( $args['table_id'] ?? 0 ), $context->user_id() );
		if ( is_wp_error( $table ) ) {
			return $table;
		}
		if ( ! user_can( $context->user_id(), Menu::CAPABILITY ) ) {
			return new WP_Error( 'forbidden', __( 'Only a user who manages tables may refresh one.', '404ops-data-tables' ), array( 'status' => 403 ) );
		}

		// Customer and order data: the shop's own capability, as the sources'
		// own import and refresh screens require it. Asked as the acting user
		// (Agent Gate runs prepare as them).
		if ( ( Sources::WOO_ORDER === $table->source_type() && ! WooOrderSourceService::may_read() )
			|| ( Sources::WOO_CUSTOMER === $table->source_type() && ! WooCustomerSourceService::may_read() ) ) {
			return new WP_Error( 'forbidden', __( 'Only a user who may manage the shop may refresh a table of orders or customers.', '404ops-data-tables' ), array( 'status' => 403 ) );
		}

		$operation = $this->refresh_operation( $table );
		if ( null === $operation ) {
			return new WP_Error(
				'not_refreshable',
				__( 'This table has no source this tool can re-read. Tables typed in by hand change by editing; a database snapshot is re-taken on the Database connections screen; a join is rebuilt on the Join tables screen.', '404ops-data-tables' ),
				array( 'status' => 409 )
			);
		}

		$source = Sources::labels()[ $table->source_type() ] ?? $table->source_type();
		$lines  = array(
			/* translators: %s: the source's human label. */
			sprintf( __( 'Source: %s', '404ops-data-tables' ), $source ),
			/* translators: %d: rows in the table now. */
			sprintf( __( 'Rows now: %d', '404ops-data-tables' ), $table->row_count() ),
		);
		if ( null !== $table->last_sync_at() && '' !== (string) $table->last_sync_at() ) {
			/* translators: %s: date and time of the last refresh. */
			$lines[] = sprintf( __( 'Last refreshed: %s', '404ops-data-tables' ), (string) $table->last_sync_at() );
		}

		return array(
			'args'    => array( 'table_id' => $table->id() ),
			'preview' => array(
				'summary' => sprintf(
					/* translators: 1: table name, 2: the source's human label. */
					__( 'Re-reads the table "%1$s" from its %2$s source and replaces its rows with what the source holds now.', '404ops-data-tables' ),
					$table->name(),
					$source
				),
				'warning' => true,
				'lines'   => $lines,
				'link'    => self::link( $table ),
			),
		);
	}

	/**
	 * `apply` for `404ops-data-tables/refresh_table`: the exact re-read the tables
	 * list runs. On failure the previous rows stay live (the importer's own
	 * guarantee) and the reason is a closed kind, never the source's text.
	 *
	 * @param array<string,mixed> $args The stored plan.
	 * @return true|WP_Error
	 */
	public function apply_refresh( array $args ) {
		$table = $this->tables->find( (int) ( $args['table_id'] ?? 0 ) );
		if ( null === $table ) {
			return self::table_gone();
		}

		$operation = $this->refresh_operation( $table );
		if ( 'sync' === $operation ) {
			$result = $this->sync->run( $table );
			if ( 'ok' === $result['status'] ) {
				return true;
			}

			return self::refresh_failed( (string) $result['status'] );
		}
		if ( 'refresh' === $operation ) {
			try {
				$this->refresher->refresh( $table );
			} catch ( ImportException $error ) {
				$kind = ImportException::REFRESH_BUSY === $error->getCode() ? 'already_syncing' : ( ImportException::REFRESH_LOST === $error->getCode() ? 'ownership_lost' : 'source_error' );

				return self::refresh_failed( $kind );
			}

			return true;
		}

		return new WP_Error( 'not_refreshable', __( 'This table no longer has a source to re-read.', '404ops-data-tables' ), array( 'status' => 409 ) );
	}

	// -- delete rows (dt#29) ---------------------------------------------------

	/**
	 * `prepare` for `404ops-data-tables/delete_rows`. The preview is the deletion
	 * spelled out: every row it removes, with its visible values, so the
	 * approving administrator sees exactly what goes -- and a warning,
	 * because a deleted row cannot be restored. Each row is pinned to the
	 * revision it has NOW (or the one the agent named, which must match), so
	 * a row edited between the request and the approval is kept, not
	 * deleted on stale knowledge.
	 *
	 * @param array<string,mixed> $args
	 * @return array{args:array<string,mixed>,preview:array<string,mixed>}|WP_Error
	 */
	public function prepare_delete_rows( array $args, GateContext|ConnectorContext $context ) {
		$target = $this->target( $args, $context );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		list( $table ) = $target;

		$refs = self::row_refs( $args['rows'] ?? null, self::MAX_DELETE_ROWS, true );
		if ( is_wp_error( $refs ) ) {
			return $refs;
		}

		$planned = array();
		$lines   = array();
		foreach ( $refs as $index => $ref ) {
			$row = $this->live_row( $table, $ref['row_id'] );
			if ( null === $row ) {
				return self::numbered( self::row_missing(), $index + 1 );
			}
			if ( null !== $ref['revision'] && $ref['revision'] !== $row['edit_revision'] ) {
				return new WP_Error(
					'row_changed',
					sprintf(
						/* translators: %d: row id. */
						__( 'Row %d changed after you read it. Read it again, then ask again.', '404ops-data-tables' ),
						$row['id']
					),
					array(
						'status'           => 409,
						'current_revision' => $row['edit_revision'],
					)
				);
			}
			$planned[] = array(
				'row_id'   => $row['id'],
				'revision' => $row['edit_revision'],
			);
			$lines[]   = sprintf(
				/* translators: 1: row id, 2: the row's visible "Column = value" pairs. */
				__( 'Row %1$d: %2$s', '404ops-data-tables' ),
				$row['id'],
				self::describe_row( $table, $row['data'] )
			);
		}

		return array(
			'args'    => array(
				'table_id' => $table->id(),
				'rows'     => $planned,
			),
			'preview' => array(
				'summary' => sprintf(
					/* translators: 1: number of rows, 2: table name. */
					_n( 'Permanently deletes %1$d row from the table "%2$s". A deleted row cannot be restored.', 'Permanently deletes %1$d rows from the table "%2$s". Deleted rows cannot be restored.', count( $planned ), '404ops-data-tables' ),
					count( $planned ),
					$table->name()
				),
				'warning' => true,
				'lines'   => self::bounded_lines( $lines ),
				'link'    => self::link( $table ),
			),
		);
	}

	/**
	 * `apply` for `404ops-data-tables/delete_rows`. Every row is checked against its
	 * pinned revision BEFORE the first delete, so the ordinary race (a row
	 * edited after the preview) deletes nothing at all. Each delete is then
	 * the public edit surface's own compare-and-swap
	 * (`RowRepository::delete_row()`, scoped to this table's live batch);
	 * should a row change in the instant between the check and its delete,
	 * the rows already deleted stay deleted, are bookkept, and the answer
	 * names exactly how many went and which row was kept -- a named partial
	 * outcome, never a silent one.
	 *
	 * @param array<string,mixed> $args The stored plan.
	 * @return true|WP_Error
	 */
	public function apply_delete_rows( array $args, GateContext|ConnectorContext $context ) {
		$table = $this->apply_target( $args );
		if ( is_wp_error( $table ) ) {
			return $table;
		}

		$planned = isset( $args['rows'] ) && is_array( $args['rows'] ) ? $args['rows'] : array();
		if ( array() === $planned ) {
			return new WP_Error( 'bad_rows', __( 'The request has no rows to delete.', '404ops-data-tables' ), array( 'status' => 400 ) );
		}

		foreach ( $planned as $ref ) {
			$row = is_array( $ref ) ? $this->live_row( $table, (int) ( $ref['row_id'] ?? 0 ) ) : null;
			if ( null === $row ) {
				return self::row_missing();
			}
			if ( (int) ( $ref['revision'] ?? -1 ) !== $row['edit_revision'] ) {
				return new WP_Error( 'row_changed', __( 'A row changed after this request was made, so nothing was deleted. Ask the agent to read the table again.', '404ops-data-tables' ), array( 'status' => 409 ) );
			}
		}

		$deleted = array();
		$kept    = 0;
		foreach ( $planned as $ref ) {
			$outcome = $this->rows->delete_row( $table->id(), $table->active_batch_id(), (int) $ref['row_id'], (int) $ref['revision'] );
			if ( 'deleted' !== $outcome ) {
				$kept = (int) $ref['row_id'];
				break;
			}
			$deleted[] = (int) $ref['row_id'];
		}

		if ( array() !== $deleted ) {
			// A merged-column entry keyed on a deleted row goes with it, as on
			// the public edit surface's delete (best-effort: the rows ARE
			// gone, and an orphaned entry renders nothing).
			$spans = $table->cell_spans();
			if ( ! $spans->is_empty() ) {
				$this->tables->update_cell_spans( $table->id(), $spans->without_rows( $deleted ) );
			}
			$this->finish( $table, $deleted, WriteLogRepository::OP_DELETE, $context->user_id() );
		}

		if ( 0 !== $kept ) {
			return new WP_Error(
				'row_changed',
				sprintf(
					/* translators: 1: rows deleted, 2: rows requested, 3: the row id that was kept. */
					__( 'Deleted %1$d of %2$d rows. Row %3$d changed while the request was applied and was kept, with any rows after it.', '404ops-data-tables' ),
					count( $deleted ),
					count( $planned ),
					$kept
				),
				array(
					'status'  => 409,
					'deleted' => $deleted,
				)
			);
		}

		return true;
	}

	// -- row visibility (dt#29) ------------------------------------------------

	/**
	 * `prepare` for `404ops-data-tables/hide_rows`: hides visible rows from visitors
	 * (and from agents, which see what a visitor sees). The rows stay in the
	 * table, the admin grid and the admin export -- hiding is the grid's
	 * publication decision (`Table\HiddenRows`), not deletion.
	 *
	 * @param array<string,mixed> $args
	 * @return array{args:array<string,mixed>,preview:array<string,mixed>}|WP_Error
	 */
	public function prepare_hide_rows( array $args, GateContext|ConnectorContext $context ) {
		$table = $this->visibility_target( $args, $context );
		if ( is_wp_error( $table ) ) {
			return $table;
		}

		$refs = self::row_refs( $args['row_ids'] ?? null, self::MAX_VISIBILITY_ROWS, false );
		if ( is_wp_error( $refs ) ) {
			return $refs;
		}

		$ids   = array();
		$lines = array();
		foreach ( $refs as $index => $ref ) {
			$row = $this->live_row( $table, $ref['row_id'] );
			if ( null === $row ) {
				return self::numbered( self::row_missing(), $index + 1 );
			}
			$ids[]   = $row['id'];
			$lines[] = sprintf(
				/* translators: 1: row id, 2: the row's visible "Column = value" pairs. */
				__( 'Row %1$d: %2$s', '404ops-data-tables' ),
				$row['id'],
				self::describe_row( $table, $row['data'] )
			);
		}

		if ( null === $table->hidden_rows()->with_hidden( $ids ) ) {
			return self::too_many_hidden();
		}

		return array(
			'args'    => array(
				'table_id' => $table->id(),
				'row_ids'  => $ids,
			),
			'preview' => array(
				'summary' => sprintf(
					/* translators: 1: number of rows, 2: table name. */
					_n( 'Hides %1$d row of the table "%2$s" from visitors. It stays in the table and can be shown again.', 'Hides %1$d rows of the table "%2$s" from visitors. They stay in the table and can be shown again.', count( $ids ), '404ops-data-tables' ),
					count( $ids ),
					$table->name()
				),
				'lines'   => self::bounded_lines( $lines ),
				'link'    => self::link( $table ),
			),
		);
	}

	/**
	 * `apply` for `404ops-data-tables/hide_rows`.
	 *
	 * @param array<string,mixed> $args The stored plan.
	 * @return true|WP_Error
	 */
	public function apply_hide_rows( array $args ) {
		$table = $this->apply_visibility_target( $args );
		if ( is_wp_error( $table ) ) {
			return $table;
		}

		$ids = array();
		foreach ( (array) ( $args['row_ids'] ?? array() ) as $row_id ) {
			$row = $this->rows->find( (int) $row_id );
			// Scoping, as the grid's own visibility op: a row that left this
			// table's live batch since the request is skipped, never stored.
			if ( null !== $row && $row['table_id'] === $table->id() && $row['batch_id'] === $table->active_batch_id() ) {
				$ids[] = $row['id'];
			}
		}
		if ( array() === $ids ) {
			return self::row_missing();
		}

		$next = $table->hidden_rows()->with_hidden( $ids );
		if ( null === $next ) {
			return self::too_many_hidden();
		}

		return $this->store_hidden( $table, $next );
	}

	/**
	 * `prepare` for `404ops-data-tables/show_rows`. An agent cannot see a hidden row
	 * -- it is never listed, counted or matched -- so this tool is built not
	 * to tell it anything about one either: the request names row ids (or
	 * every hidden row), and the preview answers the SAME way whether an id
	 * is a hidden row of this table, a visible row, another table's row or no
	 * row at all. Only the approving administrator, on the table's data grid
	 * (where hidden rows are marked), sees what would be published; apply
	 * then shows exactly those of the ids this table really hides.
	 *
	 * @param array<string,mixed> $args
	 * @return array{args:array<string,mixed>,preview:array<string,mixed>}|WP_Error
	 */
	public function prepare_show_rows( array $args, GateContext|ConnectorContext $context ) {
		$table = $this->visibility_target( $args, $context );
		if ( is_wp_error( $table ) ) {
			return $table;
		}

		$all = true === ( $args['all'] ?? false );
		$ids = array();
		if ( ! $all ) {
			$refs = self::row_refs( $args['row_ids'] ?? null, self::MAX_VISIBILITY_ROWS, false );
			if ( is_wp_error( $refs ) ) {
				return new WP_Error( 'bad_rows', __( 'Name the rows to show as "row_ids" (a list of row ids), or set "all" to show every hidden row.', '404ops-data-tables' ), array( 'status' => 400 ) );
			}
			$ids = array_column( $refs, 'row_id' );
		}

		return array(
			'args'    => array(
				'table_id' => $table->id(),
				'row_ids'  => $ids,
				'all'      => $all,
			),
			'preview' => array(
				'summary' => $all
					/* translators: %s: table name. */
					? sprintf( __( 'Shows every row the table "%s" hides to visitors again.', '404ops-data-tables' ), $table->name() )
					/* translators: 1: table name, 2: comma-separated row ids. */
					: sprintf( __( 'Shows the rows of the table "%1$s" with these ids to visitors again, if the table hides them: %2$s.', '404ops-data-tables' ), $table->name(), implode( ', ', $ids ) ),
				'warning' => true,
				'lines'   => array(
					__( 'Hidden rows are never shown to an agent, so their content is not quoted here. Review them on the table\'s data grid, where hidden rows are marked, before approving.', '404ops-data-tables' ),
				),
				'link'    => self::link( $table ),
			),
		);
	}

	/**
	 * `apply` for `404ops-data-tables/show_rows`.
	 *
	 * @param array<string,mixed> $args The stored plan.
	 * @return true|WP_Error
	 */
	public function apply_show_rows( array $args ) {
		$table = $this->apply_visibility_target( $args );
		if ( is_wp_error( $table ) ) {
			return $table;
		}

		$current = $table->hidden_rows();
		$next    = true === ( $args['all'] ?? false )
			? $current->with_visible( $current->ids() )
			: $current->with_visible( array_values( array_map( 'intval', (array) ( $args['row_ids'] ?? array() ) ) ) );

		if ( $next->ids() === $current->ids() ) {
			// Nothing this table hides was named: a no-op success, like the
			// grid's own re-applied visibility (and the same answer whatever
			// the ids were, for the reason prepare gives).
			return true;
		}

		return $this->store_hidden( $table, $next );
	}

	// -- shared ----------------------------------------------------------------

	/**
	 * The table for a visibility change, for a prepare: the acting user holds
	 * the editor capability (the grid's own gate for the hidden-row set --
	 * a per-table front-end editor cannot hide rows on any surface), the
	 * table's rows are servable, and its source does not re-read them (a
	 * re-read mints new row ids, so a hidden set on it would not survive --
	 * the grid refuses there too).
	 *
	 * @param array<string,mixed> $args
	 * @return TableDef|WP_Error
	 */
	private function visibility_target( array $args, GateContext|ConnectorContext $context ) {
		$table = TableAccess::find( $this->tables, (int) ( $args['table_id'] ?? 0 ), $context->user_id() );
		if ( is_wp_error( $table ) ) {
			return $table;
		}
		if ( ! user_can( $context->user_id(), Menu::CAPABILITY ) ) {
			return new WP_Error( 'forbidden', __( 'Only a user who manages tables may hide or show rows.', '404ops-data-tables' ), array( 'status' => 403 ) );
		}

		return $this->apply_visibility_target( array( 'table_id' => $table->id() ) );
	}

	/**
	 * @param array<string,mixed> $args
	 * @return TableDef|WP_Error
	 */
	private function apply_visibility_target( array $args ) {
		return $this->apply_target( $args );
	}

	/**
	 * Stores the next hidden-row set and bumps the revision (the grid's own
	 * visibility op does both; the revision is the render cache key).
	 *
	 * @return true|WP_Error
	 */
	private function store_hidden( TableDef $table, \Ops404DataTables\Table\HiddenRows $next ) {
		if ( ! $this->tables->update_hidden_rows( $table->id(), $next ) ) {
			return self::write_failed();
		}
		if ( 0 === $this->tables->bump_revision( $table->id() ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the reporting channel GridController uses for a failed bump; the write itself succeeded.
			error_log( sprintf( '404ops Data Tables: agent visibility change on table %d saved but its revision could not be bumped; cached output may be stale.', $table->id() ) );
		}

		return true;
	}

	/**
	 * A request's row references: a list of 1 to $max row ids (integers), or
	 * -- where $with_revision -- objects `{"row_id", "revision"?}`. Each row
	 * once.
	 *
	 * @param mixed $raw
	 * @return list<array{row_id:int,revision:int|null}>|WP_Error
	 */
	private static function row_refs( $raw, int $max, bool $with_revision ) {
		$bad = new WP_Error(
			'bad_rows',
			$with_revision
				/* translators: %d: the most rows one request may name. */
				? sprintf( __( 'Send "rows" as a list of 1 to %d row ids, or of {"row_id": id, "revision": n} objects, each row once.', '404ops-data-tables' ), $max )
				/* translators: %d: the most rows one request may name. */
				: sprintf( __( 'Send "row_ids" as a list of 1 to %d row ids, each row once.', '404ops-data-tables' ), $max ),
			array( 'status' => 400 )
		);

		if ( ! is_array( $raw ) || array() === $raw || array_values( $raw ) !== $raw || count( $raw ) > $max ) {
			return $bad;
		}

		$out  = array();
		$seen = array();
		foreach ( $raw as $item ) {
			$revision = null;
			if ( is_int( $item ) ) {
				$row_id = $item;
			} elseif ( $with_revision && is_array( $item ) && isset( $item['row_id'] ) && is_int( $item['row_id'] ) && array() === array_diff( array_keys( $item ), array( 'row_id', 'revision' ) ) ) {
				$row_id = $item['row_id'];
				if ( array_key_exists( 'revision', $item ) ) {
					if ( ! is_int( $item['revision'] ) || $item['revision'] < 0 ) {
						return $bad;
					}
					$revision = $item['revision'];
				}
			} else {
				return $bad;
			}
			if ( $row_id <= 0 || isset( $seen[ $row_id ] ) ) {
				return $bad;
			}
			$seen[ $row_id ] = true;
			$out[]           = array(
				'row_id'   => $row_id,
				'revision' => $revision,
			);
		}

		return $out;
	}

	/**
	 * A row as the approver should recognise it before it goes: its visible
	 * "Column = value" pairs (bounded).
	 *
	 * @param array<string,string> $data
	 */
	private static function describe_row( TableDef $table, array $data ): string {
		$parts = array();
		foreach ( TableAccess::columns( $table ) as $key => $column ) {
			if ( count( $parts ) >= self::PREVIEW_COLUMNS ) {
				$parts[] = '...';
				break;
			}
			$parts[] = sprintf( '%s = "%s"', $column->label(), self::quote( (string) ( $data[ $key ] ?? '' ) ) );
		}

		return implode( ', ', $parts );
	}

	/**
	 * Preview lines bounded to what Agent Gate shows, the cut named.
	 *
	 * @param list<string> $lines
	 * @return list<string>
	 */
	private static function bounded_lines( array $lines ): array {
		if ( count( $lines ) <= self::PREVIEW_LINES ) {
			return $lines;
		}
		$more    = count( $lines ) - ( self::PREVIEW_LINES - 1 );
		$lines   = array_slice( $lines, 0, self::PREVIEW_LINES - 1 );
		$lines[] = sprintf(
			/* translators: %d: rows not listed. */
			_n( '...and %d more row.', '...and %d more rows.', $more, '404ops-data-tables' ),
			$more
		);

		return $lines;
	}

	private static function too_many_hidden(): WP_Error {
		return new WP_Error(
			'too_many_hidden',
			sprintf(
				/* translators: %d: the most rows a table may hide. */
				__( 'A table hides at most %d rows; this would pass that bound, so nothing was hidden.', '404ops-data-tables' ),
				\Ops404DataTables\Table\HiddenRows::MAX
			),
			array( 'status' => 409 )
		);
	}

	/**
	 * The table and its writable columns, for a prepare: the acting user's
	 * authority, servable rows, a source that does not re-read them.
	 *
	 * @param array<string,mixed> $args
	 * @return array{0:TableDef,1:array<string,ColumnDef>}|WP_Error
	 */
	private function target( array $args, GateContext|ConnectorContext $context ) {
		$user_id = $context->user_id();
		$table   = TableAccess::find( $this->tables, (int) ( $args['table_id'] ?? 0 ), $user_id );
		if ( is_wp_error( $table ) ) {
			return $table;
		}

		$writable = $this->editable( $table, (string) TableAccess::authority( $table, $user_id ) );
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}

		return array( $table, $writable );
	}

	/**
	 * The table for an apply: it still exists, its rows are still servable
	 * and its source still does not re-read them. (Permission was decided by
	 * the prepare Agent Gate ran immediately before; these are data facts.)
	 *
	 * @param array<string,mixed> $args
	 * @return TableDef|WP_Error
	 */
	private function apply_target( array $args ) {
		$table = $this->tables->find( (int) ( $args['table_id'] ?? 0 ) );
		if ( null === $table ) {
			return self::table_gone();
		}

		$refused = TableAccess::rows_error( $table );
		if ( null !== $refused ) {
			return $refused;
		}
		$gate = SourceGate::check( $table );

		return is_wp_error( $gate ) ? $gate : $table;
	}

	/**
	 * One row's cells, sanitized the way every write surface sanitizes them
	 * (`EditPolicy::sanitize_cells()`: writable keys only, strings only,
	 * bounded) and type-checked.
	 *
	 * @param mixed                   $cells
	 * @param array<string,ColumnDef> $writable
	 * @return array<string,string>|WP_Error
	 */
	private function clean_cells( TableDef $table, $cells, array $writable ) {
		try {
			$clean = EditPolicy::sanitize_cells( $table, $cells, $writable );
		} catch ( QueryException $error ) {
			return new WP_Error(
				'bad_cells',
				sprintf(
					/* translators: %d: the longest value accepted, in characters. */
					__( 'Use only writable column keys (see list_tables), each with a text value of at most %d characters.', '404ops-data-tables' ),
					EditPolicy::MAX_CELL_CHARS
				),
				array( 'status' => 400 )
			);
		}

		$checked = $this->complete_row( $table, $clean );

		return is_wp_error( $checked ) ? $checked : $clean;
	}

	/**
	 * A whole new row from the given cells (every other column blank), each
	 * given value checked against its column's CURRENT type. A key that is no
	 * longer a column of the table is refused.
	 *
	 * @param array<mixed> $cells
	 * @return array<string,string>|WP_Error
	 */
	private function complete_row( TableDef $table, array $cells ) {
		$caster  = $table->caster();
		$columns = $table->columns();
		$data    = array();
		foreach ( $columns->keys() as $key ) {
			$data[ $key ] = '';
		}

		foreach ( $cells as $key => $value ) {
			$column = $columns->get( (string) $key );
			if ( null === $column || ! is_string( $value ) ) {
				return new WP_Error( 'column_gone', __( 'A column this request writes no longer exists in the table.', '404ops-data-tables' ), array( 'status' => 409 ) );
			}
			if ( '' !== $value && ! $caster->is_valid_value( $column, $value ) ) {
				return new WP_Error(
					'bad_value',
					sprintf(
						/* translators: 1: column label, 2: column type. */
						__( 'That value does not fit the column "%1$s" (type: %2$s).', '404ops-data-tables' ),
						$column->label(),
						$column->type()
					),
					array( 'status' => 400 )
				);
			}
			$data[ (string) $key ] = $value;
		}

		return $data;
	}

	/**
	 * The row only when it belongs to THIS table's live batch and is not
	 * hidden -- a hidden row is not a row an agent can see, change or learn
	 * exists.
	 *
	 * @return array{id:int,table_id:int,batch_id:int,row_index:int,edit_revision:int,data:array<string,string>}|null
	 */
	private function live_row( TableDef $table, int $row_id ): ?array {
		$row = $row_id > 0 ? $this->rows->find( $row_id ) : null;
		if ( null === $row || $row['table_id'] !== $table->id() || $row['batch_id'] !== $table->active_batch_id() || $table->hidden_rows()->contains( $row['id'] ) ) {
			return null;
		}

		return $row;
	}

	/**
	 * The bookkeeping every accepted row write gets (RowWriteService's own):
	 * a write-log line per row, the cached row count, the revision bump.
	 *
	 * @param list<int> $row_ids
	 */
	private function finish( TableDef $table, array $row_ids, string $op, int $user_id ): void {
		foreach ( $row_ids as $row_id ) {
			$this->log->record( $table->id(), $row_id, $op, WriteLogRepository::KIND_AGENT, $user_id, '' );
		}

		$this->tables->set_active_batch(
			$table->id(),
			$table->active_batch_id(),
			$this->rows->count( $table->id(), $table->active_batch_id() )
		);

		if ( 0 === $this->tables->bump_revision( $table->id() ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the reporting channel RowWriteService and GridController use for a failed bump; the write itself succeeded.
			error_log( sprintf( '404ops Data Tables: agent write on table %d saved but its revision could not be bumped; cached output may be stale.', $table->id() ) );
		}
	}

	/**
	 * "Column = value" from the row's first visible column other than
	 * $except, so the administrator can recognise the row.
	 *
	 * @param array<string,string> $data
	 */
	private static function identify( TableDef $table, array $data, string $except ): string {
		foreach ( TableAccess::columns( $table ) as $key => $column ) {
			if ( $key !== $except ) {
				return sprintf( '%s = "%s"', $column->label(), self::quote( (string) ( $data[ $key ] ?? '' ) ) );
			}
		}

		return '';
	}

	/**
	 * A value quoted for a preview line: control characters flattened,
	 * clipped. Shared with the column tools (`ColumnWriter`).
	 */
	public static function quote( string $value ): string {
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );

		return mb_strlen( $value ) > self::PREVIEW_VALUE ? mb_substr( $value, 0, self::PREVIEW_VALUE ) . '...' : $value;
	}

	/**
	 * The preview's link to the table's editor. Shared with `ColumnWriter`.
	 *
	 * @return array{url:string,label:string}
	 */
	public static function link( TableDef $table ): array {
		return array(
			'url'   => Menu::page_url( Menu::SLUG_EDIT, array( 'table' => $table->id() ) ),
			'label' => $table->name(),
		);
	}

	private static function numbered( WP_Error $error, int $row ): WP_Error {
		return new WP_Error(
			(string) $error->get_error_code(),
			sprintf(
				/* translators: 1: row number in the request, 2: the reason. */
				__( 'Row %1$d: %2$s', '404ops-data-tables' ),
				$row,
				$error->get_error_message()
			),
			$error->get_error_data()
		);
	}

	private static function row_missing(): WP_Error {
		return new WP_Error( 'row_not_found', __( 'This table has no row with that id.', '404ops-data-tables' ), array( 'status' => 404 ) );
	}

	private static function table_gone(): WP_Error {
		return new WP_Error( 'table_not_found', __( 'The table no longer exists.', '404ops-data-tables' ), array( 'status' => 404 ) );
	}

	private static function write_failed(): WP_Error {
		return new WP_Error( 'write_failed', __( 'That change could not be saved. The table is unchanged.', '404ops-data-tables' ), array( 'status' => 500 ) );
	}

	private static function refresh_failed( string $kind ): WP_Error {
		return new WP_Error(
			'refresh_failed',
			sprintf(
				/* translators: %s: a closed failure kind such as source_error or already_syncing. */
				__( 'The refresh did not complete (%s). The table keeps its previous rows; the tables list shows the full reason.', '404ops-data-tables' ),
				$kind
			),
			array( 'status' => 502 )
		);
	}
}
