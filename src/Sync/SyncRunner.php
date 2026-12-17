<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Ai\RecipeBook;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\SyncLogRepository;
use Ops404DataTables\Data\QueryLock;
use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\PreparedJson;
use Ops404DataTables\Import\TablePressImporter;
use Ops404DataTables\Import\TablePressSource;
use Ops404DataTables\Import\TablePressMapper;
use Ops404DataTables\Support\Clock;
use Ops404DataTables\Table\TableDef;

/**
 * Syncs ONE table from its source, and records honestly what happened.
 *
 * Split from {@see Scheduler} because the two answer different questions.
 * Scheduler decides WHICH tables are due and survives a table that explodes;
 * this decides what a sync of one table means. The split is also what lets
 * "Sync now" and the cron run take exactly the same path -- a manual sync that
 * behaves differently from the scheduled one is how a feature passes every
 * hands-on test and fails every night.
 *
 * EVERY EXIT LOGS A STATUS. That is the whole contract. An unattended job
 * that fails quietly is worse than one that does not run: the table keeps
 * serving yesterday's data with a "Last synced" date that looks recent enough
 * not to question. `record_sync()` is called on the success path, on every
 * failure path, and from a `finally`-shaped catch for the ones nobody thought
 * of. A competing or displaced owner finishes only its own log; it must not
 * overwrite the active owner's table status or schedule.
 *
 * @since 1.2.0
 */
final class SyncRunner {

	private TableRepository $tables;
	private Importer $importer;
	private SyncLogRepository $log;
	private ?TablePressSource $tablepress;

	public function __construct( TableRepository $tables, Importer $importer, SyncLogRepository $log, ?TablePressSource $tablepress = null ) {
		$this->tables     = $tables;
		$this->importer   = $importer;
		$this->log        = $log;
		$this->tablepress = $tablepress;
	}

	/**
	 * Source types this runner can re-read.
	 *
	 * A CSV or Excel file uploaded through the import screen is NOT here, and
	 * that is not an oversight: `wp_handle_upload()`'s file is read once and
	 * dropped, so there is nothing to fetch again. Offering those tables a
	 * schedule would put a control on screen that could only ever fail.
	 *
	 * @return string[]
	 */
	public static function syncable_source_types(): array {
		return array( Sources::URL, Sources::TABLEPRESS, Sources::JSON_URL, Sources::PRIVATE_JSON );
	}

	public static function can_sync( TableDef $table ): bool {
		return in_array( $table->source_type(), self::syncable_source_types(), true );
	}

	/**
	 * @return array{status:string,message:string,rows:int} What happened, for a caller
	 *         that wants to say so on screen. The status is also already recorded.
	 */
	public function run( TableDef $table ): array {
		if ( Sources::PRIVATE_JSON === $table->source_type() ) {
			/** @var mixed $result Trusted add-on adapter; never fall back to a public fetch. */
			$result = apply_filters( 'ops404_data_tables_private_sync', null, $table );
			return is_array( $result ) && is_string( $result['status'] ?? null ) && is_string( $result['message'] ?? null ) && is_int( $result['rows'] ?? null ) ? array(
				'status'  => $result['status'],
				'message' => $result['message'],
				'rows'    => $result['rows'],
			) : array(
				'status'  => 'failed',
				'message' => esc_html__( 'The private source connection requires its Pro add-on. Existing data was retained.', '404ops-data-tables' ),
				'rows'    => 0,
			);
		}
		$log_id = $this->log->start( $table->id() );

		if ( ! self::can_sync( $table ) ) {
			// Recorded as `skipped`, never `failed`. Nothing is wrong: this is
			// a table whose source cannot be re-read, and marking it failed
			// would put a red status against a table that is working fine.
			return $this->record(
				$table,
				$log_id,
				SyncLogRepository::STATUS_SKIPPED,
				'not_syncable',
				esc_html__( 'This table was imported from a file, so there is nothing to re-fetch. Set a source URL to sync it automatically.', '404ops-data-tables' ),
				0
			);
		}

		if ( Sources::JSON_URL === $table->source_type() ) {
			return $this->run_json( $table, $log_id );
		}
		// dt#29: saved AI cleaning recipes are marked for review only when a
		// sync CHANGED the table's content. The identity is taken only for a
		// table holding runnable recipes; every other table pays nothing.
		$before = $this->recipe_identity( $table );
		try {
			if ( Sources::TABLEPRESS === $table->source_type() ) {
				// dt#29: TablePress declares its own hidden rows and merges by
				// position; they are re-derived against the synced rows and
				// published WITH them, exactly as the TablePress importer's
				// own re-import does -- a sync used to leave the hidden set
				// pointing at row ids the sync had just replaced, so rows
				// TablePress hides became visible.
				$mapped = $this->tablepress_mapped( $table );
				$report = $this->importer->resync( $table, self::rows_of( $mapped['rows'] ), $mapped['first_row_is_header'], null, null, null, TablePressImporter::declared( $mapped ) );
			} else {
				$rows   = $this->rows_for( $table );
				$report = $this->importer->resync( $table, $rows, true );
			}
		} catch ( ImportException $e ) {
			if ( in_array( $e->getCode(), array( ImportException::REFRESH_BUSY, ImportException::REFRESH_LOST ), true ) ) {
				// A competing/replacement owner controls the table's status and
				// schedule. Finish only this attempt's log, never overwrite theirs.
				$status = ImportException::REFRESH_BUSY === $e->getCode() ? SyncLogRepository::STATUS_SKIPPED : SyncLogRepository::STATUS_FAILED;
				$reason = ImportException::REFRESH_BUSY === $e->getCode() ? 'already_syncing' : 'ownership_lost';
				$this->log->finish( $log_id, $status, $reason, $e->getMessage(), 0, 0 );
				$this->log->trim( $table->id() );
				return array(
					'status'  => $status,
					'message' => $e->getMessage(),
					'rows'    => 0,
				);
			}
			return $this->record(
				$table,
				$log_id,
				SyncLogRepository::STATUS_FAILED,
				'source_error',
				$e->getMessage(),
				0
			);
		} catch ( \Throwable $e ) {
			// The catch-all exists because this runs unattended. Letting an
			// unexpected throwable escape would abandon the run with the log
			// row open and `next_sync_at` unchanged -- so the scheduler would
			// pick the same table again on the next tick and fail the same way
			// forever, holding up every table behind it.
			//
			// The message is deliberately NOT $e->getMessage(): an arbitrary
			// throwable's message can carry a file path or a query, and this
			// string is rendered in wp-admin.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the admin gets a safe sentence; the detail has to go somewhere, and the log is the only channel that can hold it.
			error_log( sprintf( '404ops Data Tables: sync of table %d failed unexpectedly: %s', $table->id(), Sources::JSON_URL === $table->source_type() ? 'JSON source processing failed' : $e->getMessage() ) );

			return $this->record(
				$table,
				$log_id,
				SyncLogRepository::STATUS_FAILED,
				'unexpected',
				esc_html__( 'The sync stopped unexpectedly. The table still shows its previous data. Check your site’s error log for the details.', '404ops-data-tables' ),
				0
			);
		}

		// A report with errors is still a SUCCESSFUL sync: the rows landed and
		// were promoted, and some of them had problems worth reporting. The
		// two are genuinely different -- "the source is unreachable" and "row
		// 4,001 had too many columns" should not share a status -- so this is
		// `ok` with the count of what went wrong, not `failed`.
		$message = 0 === $report->error_count()
			? esc_html__( 'Synced.', '404ops-data-tables' )
			: sprintf(
				/* translators: %d: number of rows with problems. */
				esc_html( _n( 'Synced, with %d row that could not be read exactly as published.', 'Synced, with %d rows that could not be read exactly as published.', $report->error_count(), '404ops-data-tables' ) ),
				$report->error_count()
			);

		$this->mark_recipes( $table->id(), $before );

		return $this->record( $table, $log_id, SyncLogRepository::STATUS_OK, '', $message, $report->rows() );
	}

	/**
	 * The before-sync content identity for the recipe mark (dt#29), or ''
	 * when the table has nothing a mark could mean.
	 */
	private function recipe_identity( TableDef $table ): string {
		return RecipeBook::wants_sync_identity( $table ) ? RecipeBook::content_identity( new RowRepository(), $table ) : '';
	}

	/**
	 * After a SUCCESSFUL sync: marks the table's runnable recipes "to
	 * review" when -- and only when -- the content identity moved. A mark
	 * only: no provider call, no network (RecipeBook::after_sync()). Never
	 * allowed to fail the sync it follows: the rows already landed.
	 */
	private function mark_recipes( int $table_id, string $before ): void {
		if ( '' === $before ) {
			return;
		}

		try {
			RecipeBook::after_sync( $this->tables, new RowRepository(), $table_id, $before );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- an unattended path; the sync itself succeeded and is recorded as such.
			error_log( sprintf( '404ops Data Tables: recipe review mark after the sync of table %d failed.', $table_id ) );
		}
	}


	/**
	 * Network work never holds the query lock. Publishing and recording success
	 * share one lock; failed preparation may record only against its old snapshot.
	 * @return array{status:string,message:string,rows:int}
	 */
	public function run_prepared( TableDef $table, PreparedJson $prepared ): array {
		if ( ! in_array( $table->source_type(), array( Sources::JSON, Sources::JSON_URL ), true ) ) {
			$prepared->close();
			throw new ImportException( esc_html__( 'This table does not have a JSON source.', '404ops-data-tables' ) );
		}
		return $this->run_json( $table, $this->log->start( $table->id() ), $prepared );
	}

	/** @return array{status:string,message:string,rows:int} */
	private function run_json( TableDef $table, int $log_id, ?PreparedJson $prepared = null ): array {
		try {
			$service = new JsonSourceService( $this->importer, $this->tables );
			if ( null === $prepared ) {
				$prepared = $service->prepare_url( JsonSourceConfig::from_json( $table->source_ref() ), $table->columns(), (string) $table->setting( 'date_order' ) );
			}
			return QueryLock::run(
				$table->id(),
				function () use ( $table, $log_id, $service, $prepared ): array {
					$current = $this->tables->find( $table->id(), true );
					if ( ! self::same_json_state( $table, $current ) ) {
						return $this->json_log_only( $table->id(), $log_id, 'ownership_lost', esc_html__( 'The table changed while JSON was being prepared. Its newer state was retained.', '404ops-data-tables' ) );
					}
					$before = $this->recipe_identity( $table );
					$report = $service->apply_prepared( $table, $prepared );
					$this->mark_recipes( $table->id(), $before );
					return $this->record( $table, $log_id, SyncLogRepository::STATUS_OK, '', esc_html__( 'Synced.', '404ops-data-tables' ), $report->rows() );
				}
			);
		} catch ( ImportException $error ) {
			if ( in_array( $error->getCode(), array( ImportException::REFRESH_BUSY, ImportException::REFRESH_LOST ), true ) ) {
				return $this->json_log_only( $table->id(), $log_id, ImportException::REFRESH_BUSY === $error->getCode() ? 'already_syncing' : 'ownership_lost', $error->getMessage() );
			}
			$message = $error->getMessage();
			$reason  = 'source_error';
		} catch ( QueryException $error ) {
			return $this->json_log_only( $table->id(), $log_id, 'query_busy' === $error->error_code() ? 'already_syncing' : 'ownership_lost', esc_html__( 'The JSON sync could not confirm its database reservation. Reload to check the current table.', '404ops-data-tables' ) );
		} catch ( \Throwable $error ) {
			$message = esc_html__( 'The JSON sync stopped unexpectedly. Existing data was retained.', '404ops-data-tables' );
			$reason  = 'unexpected';
		} finally {
			if ( null !== $prepared ) {
				$prepared->close();
			}
		}
		try {
			return QueryLock::run(
				$table->id(),
				function () use ( $table, $log_id, $message, $reason ): array {
					if ( ! self::same_json_state( $table, $this->tables->find( $table->id(), true ) ) ) {
						return $this->json_log_only( $table->id(), $log_id, 'ownership_lost', esc_html__( 'This JSON attempt failed after the table changed. Its newer status and schedule were retained.', '404ops-data-tables' ) );
					}
					return $this->record( $table, $log_id, SyncLogRepository::STATUS_FAILED, $reason, $message, 0 );
				}
			);
		} catch ( QueryException $error ) {
			return $this->json_log_only( $table->id(), $log_id, 'ownership_lost', $message );
		}
	}

	private static function same_json_state( TableDef $expected, ?TableDef $current ): bool {
		return null !== $current && $current->source_type() === $expected->source_type() && $current->source_ref() === $expected->source_ref()
			&& $current->fingerprint() === $expected->fingerprint() && $current->active_batch_id() === $expected->active_batch_id()
			&& $current->settings() === $expected->settings() && $current->sync_schedule() === $expected->sync_schedule() && $current->sync_new_cols() === $expected->sync_new_cols()
			&& $current->next_sync_at() === $expected->next_sync_at() && $current->last_sync_at() === $expected->last_sync_at()
			&& $current->last_status() === $expected->last_status() && $current->last_error() === $expected->last_error();
	}

	/** @return array{status:string,message:string,rows:int} */
	private function json_log_only( int $table_id, int $log_id, string $reason, string $message ): array {
		$status = 'already_syncing' === $reason ? SyncLogRepository::STATUS_SKIPPED : SyncLogRepository::STATUS_FAILED;
		$this->log->finish( $log_id, $status, $reason, $message, 0, 0 );
		$this->log->trim( $table_id );
		return array(
			'status'  => $status,
			'message' => $message,
			'rows'    => 0,
		);
	}

	/**
	 * @return \Generator<int,string[]>
	 * @throws ImportException When the source cannot be read.
	 */
	private function rows_for( TableDef $table ): \Generator {
		// The URL source; TablePress takes tablepress_mapped() (dt#29), so its
		// declared hidden rows and merges ride the same publish.
		yield from RemoteSource::rows( $table->source_ref() );
	}

	/**
	 * TablePress's current state for a synced table, mapped -- the same
	 * named failures rows_for() raised, plus the importer's hidden-row bound
	 * (rows TablePress hides must never become visible because a bound was
	 * passed).
	 *
	 * @return array<string,mixed>
	 * @throws ImportException Named; before any write.
	 */
	private function tablepress_mapped( TableDef $table ): array {
		if ( null === $this->tablepress || ! $this->tablepress->is_available() ) {
			throw new ImportException(
				esc_html__( 'TablePress is not active, so this table cannot be re-synced from it.', '404ops-data-tables' )
			);
		}

		$snapshot = $this->tablepress->load( $table->source_ref() );
		if ( null === $snapshot ) {
			throw new ImportException(
				esc_html__( 'That TablePress table no longer exists, so there is nothing to sync from.', '404ops-data-tables' )
			);
		}

		$mapped = TablePressMapper::map( $snapshot );
		if ( count( $mapped['hidden_rows'] ) > \Ops404DataTables\Table\HiddenRows::MAX ) {
			throw new ImportException(
				esc_html(
					sprintf(
						/* translators: 1: hidden row count, 2: the bound. */
						__( 'This TablePress table hides %1$d rows, more than the %2$d this plugin can keep hidden, and syncing it would make the rest visible. The table is unchanged.', '404ops-data-tables' ),
						count( $mapped['hidden_rows'] ),
						\Ops404DataTables\Table\HiddenRows::MAX
					)
				)
			);
		}

		return $mapped;
	}

	/**
	 * @param array<int,array<int,string>> $rows
	 * @return \Generator<int,string[]>
	 */
	private static function rows_of( array $rows ): \Generator {
		foreach ( $rows as $row ) {
			yield array_values( $row );
		}
	}

	/**
	 * Writes the outcome to BOTH places, and computes the next run.
	 *
	 * @return array{status:string,message:string,rows:int}
	 */
	private function record( TableDef $table, int $log_id, string $status, string $reason, string $message, int $rows ): array {
		// Scheduled forward even after a failure. The alternative -- leaving
		// `next_sync_at` in the past until a run succeeds -- makes a table
		// whose source is down get retried on every single cron tick, which
		// hammers a struggling endpoint and starves every other table in the
		// due queue.
		$next = Schedules::next_run( $table->sync_schedule() );

		$this->tables->record_sync(
			$table->id(),
			$status,
			$reason,
			SyncLogRepository::STATUS_OK === $status ? '' : $message,
			$next
		);

		$this->log->finish( $log_id, $status, $reason, $message, $rows, $rows );
		$this->log->trim( $table->id() );

		/**
		 * Fires after a sync outcome is recorded, with exactly what was
		 * written. `Sync\SyncHealth` listens for the failure email (#12);
		 * the manual path fires it too, and the listener decides what a
		 * manual run is worth -- nothing about the email policy lives here,
		 * so the runner stays the one definition of "what happened".
		 *
		 * The TableDef travels WITH the outcome so a listener never has to
		 * re-read the row to describe what ran; the row it was read from is
		 * exactly what this run saw, not whatever changed underneath it
		 * since.
		 *
		 * @param TableDef    $table  The table that ran, as this run saw it.
		 * @param string      $status A SyncLogRepository status constant.
		 * @param string      $reason Machine reason code recorded with it.
		 * @param string|null $message Human sentence recorded with it.
		 * @param string|null $next   The next_sync_at this run scheduled, site-local MySQL.
		 */
		do_action( 'ops404_data_tables_sync_recorded', $table, $status, $reason, $message, $next );

		return array(
			'status'  => $status,
			'message' => $message,
			'rows'    => $rows,
		);
	}
}
