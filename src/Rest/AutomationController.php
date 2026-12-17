<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Rest;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Admin\TableEditorSaveHandler;
use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\QueryService;
use Ops404DataTables\Data\SyncLogRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\DbConnector\Connections;
use Ops404DataTables\DbConnector\ConnectorException;
use Ops404DataTables\DbConnector\DriverFactory;
use Ops404DataTables\DbConnector\SnapshotImporter;
use Ops404DataTables\Import\CsvReader;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Sync\AutoRefresh;
use Ops404DataTables\Sync\FileRefreshService;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Sync\SyncRunner;
use Ops404DataTables\Table\TableDef;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * dt#6 (P13): the authenticated automation surface — the operations the
 * admin screens perform, exposed over REST for an external client, through
 * the SAME services, permission class, validation paths, revision rules and
 * audit rules the UI uses.
 *
 * PERMISSION MODEL — one capability, `Admin\Menu::CAPABILITY`, on every
 * route, exactly like `Rest\TablesController` and `Rest\QueryController`
 * (whose class docblocks carry the full argument for why this plugin has no
 * "implicitly public" table and why a stateless REST client authenticates
 * with an Application Password or a session + core nonce, never an
 * admin-ajax nonce). Authentication alone is not row authorization here:
 * the capability gates every route, and every WRITE additionally requires
 * the client to name the table revision it is acting on (the CAS below), so
 * a client acting on stale knowledge is refused rather than clobbering.
 *
 * REVISION CAS — `TableDef::revision()` is the integer every UI write path
 * already bumps (`Ajax\GridController`, `Admin\TableEditorSaveHandler`,
 * `Edit\RowWriteService`). A mutating automation request must carry the
 * revision the client last saw; a mismatch answers `409
 * automation_revision_stale` with the current revision so the client can
 * re-read and retry. The refresh operations themselves keep their existing
 * internal guards unchanged (`Importer::resync()`'s ownership CAS, the
 * query lock); the REST CAS is the client-facing layer on top, not a
 * replacement.
 *
 * NO PARALLEL VALIDATION — table configuration saves through the editor's
 * own parsers (`Admin\TableEditorSaveHandler::columns_from_array()` /
 * `settings_from_array()`); table creation flows through the same
 * `Import\Importer::create_from_rows()` every import form uses; sync, file
 * refresh and re-snapshot run `Sync\SyncRunner::run()`,
 * `Sync\FileRefreshService::refresh()` and
 * `DbConnector\SnapshotImporter::import()` — the exact objects the
 * list-screen actions run.
 *
 * NO LEAKS — failures come back as outcome STATUS plus a closed reason KIND
 * (the same codes `SyncLogRepository` records, the `ConnectorException`
 * kinds, the `ImportException` refresh codes). Refresh/sync error TEXT,
 * source refs, connection credentials and row values never appear in a
 * response; `GET /diagnostics` is built field-by-field for the same reason.
 *
 * @since 3.4.0
 */
final class AutomationController {

	public const ROUTE_TABLES        = '/tables';
	public const ROUTE_CONFIGURATION = '/tables/(?P<id>\d+)/configuration';
	public const ROUTE_REFRESH       = '/tables/(?P<id>\d+)/refresh';
	public const ROUTE_DIAGNOSTICS   = '/tables/(?P<id>\d+)/diagnostics';

	/**
	 * The inline-CSV ceiling for `POST /tables`. A multipart file upload
	 * stays an admin-screen operation; an automation client that wants a
	 * larger import posts the rows through the URL-source flow instead.
	 * Bounded so one authenticated call cannot hand the CSV parser a
	 * hundred-megabyte string.
	 */
	public const MAX_CSV_BYTES = 2097152;

	/**
	 * Recent sync-log entries the diagnostics endpoint reports, with the
	 * `message` column deliberately unmapped — reason kinds only.
	 */
	private const DIAGNOSTICS_LOG_ENTRIES = 5;

	private TableRepository $tables;
	private Importer $importer;
	private SyncRunner $sync_runner;
	private FileRefreshService $refresher;
	private Connections $connections;
	private DriverFactory $drivers;
	private SnapshotImporter $snapshots;
	private SyncLogRepository $sync_log;

	public function __construct(
		TableRepository $tables,
		Importer $importer,
		SyncRunner $sync_runner,
		FileRefreshService $refresher,
		Connections $connections,
		DriverFactory $drivers,
		SnapshotImporter $snapshots,
		?SyncLogRepository $sync_log = null
	) {
		$this->tables      = $tables;
		$this->importer    = $importer;
		$this->sync_runner = $sync_runner;
		$this->refresher   = $refresher;
		$this->connections = $connections;
		$this->drivers     = $drivers;
		$this->snapshots   = $snapshots;
		$this->sync_log    = $sync_log ?? new SyncLogRepository();
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			TablesController::NAMESPACE_V1,
			self::ROUTE_TABLES,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_table' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'name'                => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 191,
						),
						'csv'                 => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => self::MAX_CSV_BYTES,
						),
						'first_row_is_header' => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'date_order'          => array(
							'type'    => 'string',
							'enum'    => array( 'mdy', 'dmy', 'ymd' ),
							'default' => 'mdy',
						),
					),
				),
			)
		);

		register_rest_route(
			TablesController::NAMESPACE_V1,
			self::ROUTE_CONFIGURATION,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_configuration' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'revision' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 0,
						),
					),
				),
			)
		);

		register_rest_route(
			TablesController::NAMESPACE_V1,
			self::ROUTE_REFRESH,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'run_refresh' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'revision'  => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 0,
						),
						'operation' => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array( 'sync', 'refresh', 'resnapshot' ),
						),
					),
				),
			)
		);

		register_rest_route(
			TablesController::NAMESPACE_V1,
			self::ROUTE_DIAGNOSTICS,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'diagnostics' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);
	}

	/**
	 * One capability, on every route — the same class every admin surface in
	 * this plugin checks (`current_user_can( Admin\Menu::CAPABILITY )`).
	 *
	 * @return true|WP_Error
	 */
	public function check_permission() {
		if ( current_user_can( Menu::CAPABILITY ) ) {
			return true;
		}

		return new WP_Error(
			'ops404_data_tables_rest_forbidden',
			__( 'Sorry, you are not allowed to automate 404ops Data Tables.', '404ops-data-tables' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * `POST /tables` — create a table from inline CSV text, through the same
	 * `Importer::create_from_rows()` the Add New screen's import forms use:
	 * the same header handling, the same column type detection, the same
	 * batch publication. The file-upload forms stay admin-screen operations;
	 * this accepts the rows themselves.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_table( WP_REST_Request $request ) {
		$name = sanitize_text_field( (string) $request['name'] );

		// The editor's empty-name rule (`TableEditorSaveHandler::save_name()`):
		// a table with an empty name is an unclickable blank list row and an
		// empty front-end caption, so it is a REJECTION, never a store.
		if ( '' === $name ) {
			return new WP_Error(
				'automation_name_empty',
				__( 'A table needs a non-empty name.', '404ops-data-tables' ),
				array( 'status' => 400 )
			);
		}

		$csv = (string) $request['csv'];
		if ( '' === trim( $csv ) ) {
			return new WP_Error(
				'automation_source_empty',
				__( 'Send at least one row of CSV text.', '404ops-data-tables' ),
				array( 'status' => 400 )
			);
		}

		try {
			$result = $this->importer->create_from_rows(
				( new CsvReader() )->rows_from_string( $csv ),
				$name,
				Sources::MANUAL,
				'',
				(bool) $request['first_row_is_header'],
				(string) $request['date_order']
			);
		} catch ( ImportException $error ) {
			// The importer's messages are the same translated, bounded
			// sentences the import screens render; they never quote row data.
			return new WP_Error(
				'automation_source',
				$error->getMessage(),
				array( 'status' => 400 )
			);
		}

		$table = $this->tables->find( $result['table_id'] );

		if ( null === $table ) {
			return $this->write_failed();
		}

		$response = new WP_REST_Response(
			array(
				'table'     => TablesController::table_summary( $table ),
				'revision'  => $table->revision(),
				'rows_read' => $result['report']->rows(),
			)
		);
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * `POST /tables/{id}/configuration` — the editor's Columns and Display
	 * tabs over REST: rename, column definitions and display settings saved
	 * through the editor's OWN parsers, behind the revision CAS.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_configuration( WP_REST_Request $request ) {
		$table = $this->find_table( $request );

		if ( $table instanceof WP_Error ) {
			return $table;
		}

		$read = JsonBody::read( $request, array( 'revision', 'name', 'columns', 'settings' ) );

		if ( null !== $read['error'] ) {
			return $read['error'];
		}

		$stale = $this->check_revision( $table, $request->get_param( 'revision' ) );

		if ( null !== $stale ) {
			return $stale;
		}

		$has_name     = array_key_exists( 'name', $read['body'] );
		$has_columns  = array_key_exists( 'columns', $read['body'] );
		$has_settings = array_key_exists( 'settings', $read['body'] );

		if ( ! $has_name && ! $has_columns && ! $has_settings ) {
			return new WP_Error(
				'automation_nothing_to_save',
				__( 'Carry at least one of name, columns or settings.', '404ops-data-tables' ),
				array( 'status' => 400 )
			);
		}

		$handler = new TableEditorSaveHandler( $this->tables );

		if ( $has_name ) {
			$name = sanitize_text_field( (string) $read['body']['name'] );

			if ( '' === $name ) {
				return new WP_Error(
					'automation_name_empty',
					__( 'A table needs a non-empty name.', '404ops-data-tables' ),
					array( 'status' => 400 )
				);
			}

			if ( $name !== $table->name() && ! $this->tables->rename( $table->id(), $name ) ) {
				return $this->write_failed();
			}
		}

		if ( $has_columns && ! $this->tables->update_columns( $table->id(), $handler->columns_from_array( (array) $read['body']['columns'], $table ) ) ) {
			return $this->write_failed();
		}

		if ( $has_settings ) {
			$input    = (array) $read['body']['settings'];
			$settings = $handler->settings_from_array( $input, $table );
			if ( ! $this->tables->update_settings( $table->id(), $settings, array_key_exists( 'public_server_paging', $input ) ) ) {
				return $this->write_failed();
			}
		}

		// The same post-save bump every UI write path performs: the revision
		// is the render cache key, and the CAS above depends on it moving.
		$revision = $this->tables->bump_revision( $table->id() );

		if ( 0 === $revision ) {
			return $this->write_failed();
		}

		$fresh = $this->tables->find( $table->id() );

		return new WP_REST_Response(
			array(
				'revision' => $revision,
				'table'    => null === $fresh ? TablesController::table_summary( $table ) : TablesController::table_detail( $fresh ),
			)
		);
	}

	/**
	 * `POST /tables/{id}/refresh` — the list-screen's Sync now / Refresh
	 * source / re-snapshot actions over REST, each addressed EXPLICITLY:
	 * `operation` is a required enum, never inferred from the table, so a
	 * destructive re-snapshot cannot ride an ambiguous "refresh this" call.
	 *
	 * Outcomes are data (`status` plus a reason KIND), the same status kinds
	 * `SyncLogRepository` records — never raw error text.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function run_refresh( WP_REST_Request $request ) {
		$table = $this->find_table( $request );

		if ( $table instanceof WP_Error ) {
			return $table;
		}

		$read = JsonBody::read( $request, array( 'revision', 'operation', 'connection_id', 'source_table' ) );

		if ( null !== $read['error'] ) {
			return $read['error'];
		}

		$stale = $this->check_revision( $table, $request->get_param( 'revision' ) );

		if ( null !== $stale ) {
			return $stale;
		}

		$operation = (string) $request->get_param( 'operation' );

		if ( 'sync' === $operation ) {
			return $this->operation_sync( $table );
		}

		if ( 'refresh' === $operation ) {
			return $this->operation_refresh( $table );
		}

		return $this->operation_resnapshot( $table, $read['body'] );
	}

	/**
	 * `GET /tables/{id}/diagnostics` — refresh and index state for an
	 * operator (or a script retrying a failing refresh), built field by
	 * field so the answer can only ever carry STATE: schedules, timestamps,
	 * status kinds, reason kinds, counts, a generation string. Never row
	 * values, never the source ref, never credentials, never stored error
	 * TEXT (`TableDef::last_error()` and the sync log's `message` column are
	 * deliberately unmapped) — the failure kinds plus the admin screens'
	 * full messages are the division of labour.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function diagnostics( WP_REST_Request $request ) {
		$table = $this->find_table( $request );

		if ( $table instanceof WP_Error ) {
			return $table;
		}

		$history = array();
		foreach ( $this->sync_log->recent( $table->id(), self::DIAGNOSTICS_LOG_ENTRIES ) as $row ) {
			$history[] = array(
				'status'      => (string) ( $row['status'] ?? '' ),
				'reason'      => (string) ( $row['reason'] ?? '' ),
				'rows'        => (int) ( $row['rows_out'] ?? 0 ),
				'started_at'  => (string) ( $row['started_at'] ?? '' ),
				'finished_at' => (string) ( $row['finished_at'] ?? '' ),
			);
		}

		$settings = $table->settings();

		$diagnostics = array(
			'table_id'    => $table->id(),
			'name'        => $table->name(),
			'source_kind' => $table->source_type(),
			'revision'    => $table->revision(),
			'row_count'   => $table->row_count(),
			// What a client may trigger on this table: capability kinds.
			'can_sync'    => SyncRunner::can_sync( $table ),
			'can_refresh' => $this->refresher->can_refresh_via_own_store( $table ),
			'is_snapshot' => in_array( $table->source_type(), array( Sources::DB_MYSQL, Sources::DB_POSTGRES ), true ),
			// The LAST ACCEPTED state: what the table is serving right now.
			'serving'     => array(
				'last_sync_at' => $table->last_sync_at(),
				'last_status'  => $table->last_status(),
			),
			'schedule'    => array(
				'sync'          => $table->sync_schedule(),
				'next_sync_at'  => $table->next_sync_at(),
				'auto_refresh'  => (string) ( $settings[ AutoRefresh::KEY_SCHEDULE ] ?? '' ),
				'auto_next_at'  => $settings[ AutoRefresh::KEY_NEXT_AT ] ?? null,
				'auto_failures' => (int) ( $settings[ AutoRefresh::KEY_FAILURES ] ?? 0 ),
				'auto_max'      => (int) ( $settings[ AutoRefresh::KEY_MAX_ATTEMPTS ] ?? 0 ),
				'auto_outcome'  => (string) ( $settings[ AutoRefresh::KEY_OUTCOME ] ?? '' ),
			),
			// Reason kinds only — the log's `message` column never crosses.
			'sync_log'    => $history,
			'index'       => $this->index_state( $table->id() ),
		);

		$response = new WP_REST_Response( $diagnostics );
		$response->header( 'Cache-Control', 'private, no-store' );

		return $response;
	}

	/**
	 * The index half of diagnostics: state through the SAME
	 * `Data\QueryService::status()` the admin preview uses. A query service
	 * refusal is reported as its closed error-code KIND, never its message.
	 *
	 * @return array<string,mixed>
	 */
	private function index_state( int $table_id ): array {
		try {
			$status = ( new QueryService() )->status( $table_id );
		} catch ( QueryException $error ) {
			return array(
				'available' => false,
				'reason'    => $error->error_code(),
			);
		}

		return array(
			'available'  => true,
			'state'      => (string) ( $status['state'] ?? '' ),
			'generation' => (string) ( $status['generation'] ?? '' ),
			'build'      => array(
				'phase'        => (string) ( $status['build_phase'] ?? '' ),
				'rows_done'    => (int) ( $status['rows_done'] ?? 0 ),
				'total_rows'   => (int) ( $status['total_rows'] ?? 0 ),
				'facets_ready' => (bool) ( $status['facet_summaries_ready'] ?? false ),
			),
			'batch_id'   => (int) ( $status['batch_id'] ?? 0 ),
		);
	}

	/**
	 * `sync` — the exact `SyncRunner::run()` the list screen's "Sync now"
	 * and the Pro scheduler run. The runner records its own log row and
	 * table status; the outcome's status kind is the answer, and a failing
	 * fetch is diagnosed through the diagnostics endpoint's reason kinds.
	 *
	 * @return WP_REST_Response
	 */
	private function operation_sync( TableDef $table ) {
		$result = $this->sync_runner->run( $table );

		return new WP_REST_Response(
			array(
				'operation' => 'sync',
				'status'    => (string) $result['status'],
				'rows'      => (int) $result['rows'],
				'revision'  => $table->revision(),
			)
		);
	}

	/**
	 * `refresh` — the exact `FileRefreshService::refresh()` the list
	 * screen's "Refresh source" runs: re-reads the retained source file,
	 * replaces the table's content through the import path, keeps the
	 * previous batch live on failure.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	private function operation_refresh( TableDef $table ) {
		if ( ! $this->refresher->can_refresh_via_own_store( $table ) ) {
			return new WP_Error(
				'automation_not_refreshable',
				__( 'This table has no retained source file to refresh.', '404ops-data-tables' ),
				array( 'status' => 409 )
			);
		}

		try {
			$outcome = $this->refresher->refresh( $table );
		} catch ( ImportException $error ) {
			return new WP_REST_Response(
				array(
					'operation' => 'refresh',
					'status'    => 'failed',
					'reason'    => $this->import_failure_kind( $error->getCode() ),
					'revision'  => $table->revision(),
				)
			);
		}

		return new WP_REST_Response(
			array(
				'operation' => 'refresh',
				'status'    => 'ok',
				'rows'      => (int) $outcome['rows'],
				'added'     => (int) $outcome['added'],
				'removed'   => (int) $outcome['removed'],
				'changed'   => (int) $outcome['changed'],
				'diffed'    => (bool) $outcome['diffed'],
				'revision'  => $table->revision(),
			)
		);
	}

	/**
	 * `resnapshot` — the connector screen's re-snapshot action over REST,
	 * and the one DESTRUCTIVE operation in this family: it replaces the
	 * table's content from the external source. Explicit operation scope
	 * means more than the enum here: the request must name the connection
	 * AND the source table, and they must be the table's OWN recorded
	 * source — a snapshot cannot be re-taken from a source it never came
	 * from, and no new table is ever created by this route (the connector
	 * screen's create-a-snapshot flow stays exactly where it was).
	 *
	 * @param array<string,mixed> $body The closed request body.
	 * @return WP_REST_Response|WP_Error
	 */
	private function operation_resnapshot( TableDef $table, array $body ) {
		if ( ! in_array( $table->source_type(), array( Sources::DB_MYSQL, Sources::DB_POSTGRES ), true ) ) {
			return new WP_Error(
				'automation_not_snapshot',
				__( 'Re-snapshotting applies to a table imported from a database connection.', '404ops-data-tables' ),
				array( 'status' => 409 )
			);
		}

		$connection_id = sanitize_text_field( (string) ( $body['connection_id'] ?? '' ) );
		$source_table  = sanitize_text_field( (string) ( $body['source_table'] ?? '' ) );

		if ( '' === $connection_id || '' === $source_table ) {
			return new WP_Error(
				'automation_snapshot_scope',
				__( 'Name the connection and the source table to re-snapshot from.', '404ops-data-tables' ),
				array( 'status' => 400 )
			);
		}

		$record = $this->connections->find( $connection_id );

		if ( null === $record ) {
			return new WP_Error(
				'automation_connection_missing',
				__( 'No connection exists with that id.', '404ops-data-tables' ),
				array( 'status' => 404 )
			);
		}

		if ( $table->source_ref() !== SnapshotImporter::source_ref( $connection_id, $source_table ) ) {
			return new WP_Error(
				'automation_snapshot_mismatch',
				__( 'That connection and source table are not this table\'s recorded source.', '404ops-data-tables' ),
				array( 'status' => 403 )
			);
		}

		try {
			// The live listing is fetched HERE, once, as the whitelist — the
			// same shape the connector screen's handler passes.
			$result = $this->snapshots->import( $record, $source_table, $this->drivers->for_connection( $record )->tables() );
		} catch ( ConnectorException $error ) {
			return new WP_REST_Response(
				array(
					'operation' => 'resnapshot',
					'status'    => 'failed',
					'reason'    => $error->kind(),
					'revision'  => $table->revision(),
				)
			);
		} catch ( ImportException $error ) {
			return new WP_REST_Response(
				array(
					'operation' => 'resnapshot',
					'status'    => 'failed',
					'reason'    => $this->import_failure_kind( $error->getCode() ),
					'revision'  => $table->revision(),
				)
			);
		}

		return new WP_REST_Response(
			array(
				'operation' => 'resnapshot',
				'status'    => 'ok',
				'rows'      => $result['report']->rows(),
				'revision'  => $table->revision(),
			)
		);
	}

	/**
	 * The closed reason KINDS a failed import can report, mapped from the
	 * refresh codes `Importer` already throws. The exception's message text
	 * stays out of every response on purpose.
	 *
	 * @param int $code The ImportException code.
	 */
	private function import_failure_kind( int $code ): string {
		if ( ImportException::REFRESH_BUSY === $code ) {
			return 'already_syncing';
		}
		if ( ImportException::REFRESH_LOST === $code ) {
			return 'ownership_lost';
		}
		return 'source_error';
	}

	/**
	 * The one 500 this surface answers: a repository write did not land.
	 * The table is unchanged, and the wording says so — the same rule
	 * `Ajax\GridController` applies to its own dropped writes.
	 */
	private function write_failed(): WP_Error {
		return new WP_Error(
			'automation_write_failed',
			__( 'That change could not be saved. The table is unchanged.', '404ops-data-tables' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * @return TableDef|WP_Error — the same 404 code and message the read
	 *         routes answer, so one not-found contract covers the namespace.
	 */
	private function find_table( WP_REST_Request $request ) {
		$table = $this->tables->find( absint( $request->get_param( 'id' ) ) );

		if ( null === $table ) {
			return new WP_Error(
				'ops404_data_tables_rest_table_not_found',
				__( 'No table exists with that id.', '404ops-data-tables' ),
				array( 'status' => 404 )
			);
		}

		return $table;
	}

	/**
	 * The revision compare-and-swap every mutating route runs after the
	 * closed-body check. A mismatch is a CONFLICT, not a validation error:
	 * 409 with the current revision, so an external client can re-read the
	 * table and decide whether to retry.
	 *
	 * @param TableDef $table    The table as currently stored.
	 * @param mixed    $revision The revision the client named.
	 * @return WP_Error|null
	 */
	private function check_revision( TableDef $table, $revision ) {
		if ( ! is_int( $revision ) || $revision !== $table->revision() ) {
			return new WP_Error(
				'automation_revision_stale',
				__( 'The named revision is stale. Re-read the table and retry.', '404ops-data-tables' ),
				array(
					'status' => 409,
					'params' => array( 'current_revision' => $table->revision() ),
				)
			);
		}

		return null;
	}
}
