<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Webhooks;

use Ops404DataTables\Agent\TableAccess;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\SyncLogRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Data\WriteLogRepository;
use Ops404DataTables\Sync\AutoRefresh;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Turns table changes into webhook deliveries (dt#29). Listens to the
 * plugin's own change signals for the length of ONE request, coalesces them
 * per table, and at `shutdown` schedules one signed delivery per change
 * kind and subscribed endpoint (`Deliverer`, on WP-Cron). Nothing is sent
 * from the request that changed the table.
 *
 * THE SIGNALS, and the event each becomes:
 *
 *  - `ops404_data_tables_row_written` (the public edit surface and the agent
 *    tools log every accepted row write) -> `rows.changed`, with the created,
 *    updated and deleted row ids;
 *  - `ops404_data_tables_batch_closed` (an import, refresh, sync, snapshot or
 *    join rebuild wrote a new batch) -> `table.data_replaced`, but only if
 *    that batch is the table's LIVE batch at the end of the request (a
 *    failed import keeps the previous rows, and announces nothing);
 *  - `ops404_data_tables_sync_recorded` / `_auto_refresh_recorded` with a
 *    failure -> `table.refresh_failed`, with the closed status and reason
 *    kinds (never the message);
 *  - `ops404_data_tables_revision_bumped` with none of the above for that
 *    table -> `table.changed` (the admin grid, a Columns/Display save, an AI
 *    accept, a visibility change: something changed, re-read the table);
 *  - `ops404_data_tables_table_deleted` -> `table.deleted` (alone).
 *
 * WHAT A PAYLOAD CARRIES. By default: the event, the table's id, name and
 * revision, and the change SUMMARY (row ids, counts, status kinds) -- no
 * cell value. Only an endpoint whose administrator ticked "include row
 * values" receives the created/updated rows of a `rows.changed`, and only
 * as a visitor would see them: visible columns only, never a hidden row,
 * values clipped, at most MAX_ROWS rows, and never for a table an agent or
 * the AI may not read either (`TableAccess::rows_refusal()` -- personal-data
 * sources, live tables, dark joins and site queries): those say
 * `rows_omitted` with the reason instead. A body over MAX_BODY bytes drops
 * its rows the same way (`too_large`).
 *
 * Registered only when an endpoint is active (`Endpoints::any_active()`, an
 * autoloaded read), so a site without webhooks pays nothing.
 */
final class ChangeFeed {

	public const MAX_ROWS = 50;
	public const MAX_CELL = 1000;
	public const MAX_BODY = 65536;
	public const MAX_IDS  = 500;

	private TableRepository $tables;
	private RowRepository $rows;

	/**
	 * Per table: what this request changed.
	 *
	 * @var array<int,array{created:array<int,true>,updated:array<int,true>,deleted:array<int,true>,batches:array<int,int>,failed:array{status:string,reason:string}|null,changed:bool,gone:bool,name:string}>
	 */
	private array $pending = array();

	public function __construct( TableRepository $tables, RowRepository $rows ) {
		$this->tables = $tables;
		$this->rows   = $rows;
	}

	public function register(): void {
		if ( ! Endpoints::any_active() ) {
			return;
		}
		$this->listen();
		add_action( 'shutdown', array( $this, 'shutdown' ) );
	}

	/** The `shutdown` callback: schedules this request's deliveries. */
	public function shutdown(): void {
		$this->flush();
	}

	/** The change listeners (separate from `register()` so tests can drive them). */
	public function listen(): void {
		add_action( 'ops404_data_tables_row_written', array( $this, 'row_written' ), 10, 3 );
		add_action( 'ops404_data_tables_batch_closed', array( $this, 'batch_closed' ), 10, 3 );
		add_action( 'ops404_data_tables_sync_recorded', array( $this, 'sync_recorded' ), 10, 3 );
		add_action( 'ops404_data_tables_auto_refresh_recorded', array( $this, 'refresh_recorded' ), 10, 3 );
		add_action( 'ops404_data_tables_revision_bumped', array( $this, 'revision_bumped' ), 10, 1 );
		add_action( 'ops404_data_tables_table_deleted', array( $this, 'table_deleted' ), 10, 1 );
	}

	/** Removes this feed's listeners (tests; a long-running process swapping feeds). */
	public function unlisten(): void {
		remove_action( 'ops404_data_tables_row_written', array( $this, 'row_written' ), 10 );
		remove_action( 'ops404_data_tables_batch_closed', array( $this, 'batch_closed' ), 10 );
		remove_action( 'ops404_data_tables_sync_recorded', array( $this, 'sync_recorded' ), 10 );
		remove_action( 'ops404_data_tables_auto_refresh_recorded', array( $this, 'refresh_recorded' ), 10 );
		remove_action( 'ops404_data_tables_revision_bumped', array( $this, 'revision_bumped' ), 10 );
		remove_action( 'ops404_data_tables_table_deleted', array( $this, 'table_deleted' ), 10 );
		remove_action( 'shutdown', array( $this, 'shutdown' ) );
	}

	/**
	 * @param mixed $table_id
	 * @param mixed $row_id
	 * @param mixed $op
	 */
	public function row_written( $table_id, $row_id, $op ): void {
		$bucket = WriteLogRepository::OP_CREATE === $op ? 'created' : ( WriteLogRepository::OP_DELETE === $op ? 'deleted' : 'updated' );
		$entry  = $this->entry( (int) $table_id );

		$entry[ $bucket ][ (int) $row_id ] = true;
		$this->pending[ (int) $table_id ]  = $entry;
	}

	/**
	 * @param mixed $table_id
	 * @param mixed $batch_id
	 * @param mixed $written
	 */
	public function batch_closed( $table_id, $batch_id, $written ): void {
		$entry = $this->entry( (int) $table_id );

		$entry['batches'][ (int) $batch_id ] = (int) $written;
		$this->pending[ (int) $table_id ]    = $entry;
	}

	/**
	 * @param mixed $table
	 * @param mixed $status
	 * @param mixed $reason
	 */
	public function sync_recorded( $table, $status, $reason ): void {
		if ( ! $table instanceof TableDef || ! in_array( $status, array( SyncLogRepository::STATUS_FAILED ), true ) ) {
			return;
		}
		$entry           = $this->entry( $table->id() );
		$entry['failed'] = array(
			'status' => (string) $status,
			'reason' => substr( sanitize_key( (string) $reason ), 0, 32 ),
		);
		$entry['name']   = $table->name();

		$this->pending[ $table->id() ] = $entry;
	}

	/**
	 * @param mixed $table
	 * @param mixed $status
	 * @param mixed $outcome
	 */
	public function refresh_recorded( $table, $status, $outcome ): void {
		if ( ! $table instanceof TableDef || AutoRefresh::OUTCOME_OK === $outcome ) {
			return;
		}
		$entry           = $this->entry( $table->id() );
		$entry['failed'] = array(
			'status' => substr( sanitize_key( (string) $status ), 0, 16 ),
			'reason' => substr( sanitize_key( (string) $outcome ), 0, 32 ),
		);
		$entry['name']   = $table->name();

		$this->pending[ $table->id() ] = $entry;
	}

	/**
	 * @param mixed $table_id
	 */
	public function revision_bumped( $table_id ): void {
		$entry            = $this->entry( (int) $table_id );
		$entry['changed'] = true;

		$this->pending[ (int) $table_id ] = $entry;
	}

	/**
	 * @param mixed $table_id
	 */
	public function table_deleted( $table_id ): void {
		$entry         = $this->entry( (int) $table_id );
		$entry['gone'] = true;

		$this->pending[ (int) $table_id ] = $entry;
	}

	/**
	 * Schedules this request's deliveries and forgets them. Returns how many
	 * were scheduled (tests).
	 */
	public function flush(): int {
		$pending       = $this->pending;
		$this->pending = array();
		$scheduled     = 0;

		foreach ( $pending as $table_id => $entry ) {
			$table = $entry['gone'] ? null : $this->tables->find( $table_id );
			foreach ( $this->events( $table, $entry ) as $event => $changes ) {
				foreach ( Endpoints::matching( $event, $table_id ) as $endpoint ) {
					$id   = bin2hex( random_bytes( 16 ) );
					$body = $this->body( $id, $event, $table_id, $table, $entry, $changes, $endpoint['include_rows'] );
					if ( Deliverer::schedule(
						array(
							'id'       => $id,
							'endpoint' => $endpoint['id'],
							'event'    => $event,
							'table_id' => $table_id,
							'attempt'  => 1,
							'body'     => $body,
						),
						time()
					) ) {
						++$scheduled;
					}
				}
			}
		}

		return $scheduled;
	}

	/**
	 * The events one table's changes amount to, each with its summary.
	 *
	 * @param array{created:array<int,true>,updated:array<int,true>,deleted:array<int,true>,batches:array<int,int>,failed:array{status:string,reason:string}|null,changed:bool,gone:bool,name:string} $entry
	 * @return array<string,array<string,mixed>>
	 */
	private function events( ?TableDef $table, array $entry ): array {
		if ( $entry['gone'] ) {
			return array( 'table.deleted' => array() );
		}
		if ( null === $table ) {
			return array();
		}

		$events = array();
		if ( array() !== $entry['created'] || array() !== $entry['updated'] || array() !== $entry['deleted'] ) {
			$events['rows.changed'] = array(
				'created' => self::ids( $entry['created'] ),
				'updated' => self::ids( $entry['updated'] ),
				'deleted' => self::ids( $entry['deleted'] ),
			);
		}
		if ( isset( $entry['batches'][ $table->active_batch_id() ] ) ) {
			$events['table.data_replaced'] = array( 'rows' => $entry['batches'][ $table->active_batch_id() ] );
		}
		if ( null !== $entry['failed'] ) {
			$events['table.refresh_failed'] = $entry['failed'];
		}
		if ( array() === $events && $entry['changed'] ) {
			$events['table.changed'] = array();
		}

		return $events;
	}

	/**
	 * One delivery's JSON body.
	 *
	 * @param array{created:array<int,true>,updated:array<int,true>,deleted:array<int,true>,batches:array<int,int>,failed:array{status:string,reason:string}|null,changed:bool,gone:bool,name:string} $entry
	 * @param array<string,mixed>                                                                                                                                                                         $changes
	 */
	private function body( string $id, string $event, int $table_id, ?TableDef $table, array $entry, array $changes, bool $include_rows ): string {
		$payload = array(
			'id'         => $id,
			'event'      => $event,
			'created_at' => gmdate( 'c' ),
			'site'       => home_url( '/' ),
			'table'      => array(
				'id'       => $table_id,
				'name'     => null === $table ? $entry['name'] : $table->name(),
				'revision' => null === $table ? null : $table->revision(),
			),
			'changes'    => (object) $changes,
		);

		if ( $include_rows && 'rows.changed' === $event && null !== $table ) {
			$payload += $this->rows_for( $table, array_values( array_filter( array_merge( (array) $changes['created'], (array) $changes['updated'] ), 'is_int' ) ) );
		}

		$json = (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( strlen( $json ) > self::MAX_BODY && isset( $payload['rows'] ) ) {
			unset( $payload['rows'] );
			$payload['rows_omitted'] = 'too_large';
			$json                    = (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}

		return $json;
	}

	/**
	 * The created/updated rows as a visitor would see them, or the reason
	 * they are left out.
	 *
	 * @param list<int> $ids
	 * @return array<string,mixed>
	 */
	private function rows_for( TableDef $table, array $ids ): array {
		$refusal = TableAccess::rows_refusal( $table );
		if ( null !== $refusal ) {
			return array( 'rows_omitted' => $refusal['code'] );
		}

		$columns = TableAccess::columns( $table );
		$hidden  = $table->hidden_rows();
		$rows    = array();
		foreach ( array() === $ids ? array() : $this->rows->by_ids( array_slice( $ids, 0, self::MAX_ROWS ) ) as $row ) {
			if ( $row['table_id'] !== $table->id() || $row['batch_id'] !== $table->active_batch_id() || $hidden->contains( $row['id'] ) ) {
				continue;
			}
			$cells = array();
			foreach ( $columns as $key => $_column ) {
				$value         = (string) ( $row['data'][ $key ] ?? '' );
				$cells[ $key ] = mb_strlen( $value ) > self::MAX_CELL ? mb_substr( $value, 0, self::MAX_CELL ) : $value;
			}
			$rows[] = array(
				'id'    => $row['id'],
				'cells' => $cells,
			);
		}

		$out = array(
			'columns' => array_values(
				array_map(
					static fn ( $column ): array => array(
						'key'   => $column->key(),
						'label' => $column->label(),
						'type'  => $column->type(),
					),
					$columns
				)
			),
			'rows'    => $rows,
		);
		if ( count( $ids ) > self::MAX_ROWS ) {
			$out['rows_truncated'] = true;
		}

		return $out;
	}

	/**
	 * @param array<int,true> $set
	 * @return list<int>
	 */
	private static function ids( array $set ): array {
		$ids = array_keys( $set );
		sort( $ids );

		return array_slice( $ids, 0, self::MAX_IDS );
	}

	/**
	 * @return array{created:array<int,true>,updated:array<int,true>,deleted:array<int,true>,batches:array<int,int>,failed:array{status:string,reason:string}|null,changed:bool,gone:bool,name:string}
	 */
	private function entry( int $table_id ): array {
		return $this->pending[ $table_id ] ?? array(
			'created' => array(),
			'updated' => array(),
			'deleted' => array(),
			'batches' => array(),
			'failed'  => null,
			'changed' => false,
			'gone'    => false,
			'name'    => '',
		);
	}
}
