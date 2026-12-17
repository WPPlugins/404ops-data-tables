<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\DbConnector\ConnectionRecord;
use Ops404DataTables\DbConnector\Connections;
use Ops404DataTables\DbConnector\ConnectorException;
use Ops404DataTables\DbConnector\DriverFactory;
use Ops404DataTables\DbConnector\LiveTableCreator;
use Ops404DataTables\DbConnector\LiveTables;
use Ops404DataTables\DbConnector\SnapshotImporter;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Sync\Sources;

defined( 'ABSPATH' ) || exit;

/**
 * "Database connections" (dt#19 P03 foundation): add / edit / test / delete
 * EXTERNAL MySQL connections, browse each connection's tables, and import
 * any of them as a SNAPSHOT into the standard table model -- or, when the
 * licensed add-on answers `LiveTables::AVAILABLE_FILTER`, serve one LIVE:
 * the table's rows are then read from the source at view time and nothing
 * is copied here.
 *
 * WHAT THIS SCREEN DELIBERATELY IS NOT: no visual query builder, no saved
 * views, no writable connections (connectors are read-only BY DESIGN,
 * permanently: every statement the driver can send is a SELECT or SHOW
 * built internally from whitelist-checked identifiers -- see
 * `MysqlDriver`'s docblock). Live SERVING is also not this screen's: free
 * creates the live table shell, the add-on reads the source at render
 * time.
 *
 * CREDENTIALS ARE WRITE-ONLY HERE, STRUCTURALLY: the connection records the
 * list and the edit form receive are `ConnectionRecord`s -- a type with no
 * password field -- so there is no code path that could render the stored
 * password back. The edit form's password field always starts empty; an
 * empty submission keeps the stored password. The connection TEST result
 * and every failure message come from `ConnectorException` messages minted
 * credential-free at the driver.
 *
 * LEAST PRIVILEGE, IN THE HELP TEXT AND NOWHERE ELSE ENFORCED: the plugin
 * cannot verify what the source account may do beyond trying, so the form
 * tells the admin to connect as a user that can only SELECT the tables they
 * need -- and the driver's read-only-by-construction vocabulary is what
 * makes that advice the whole attack surface.
 *
 * Every mutating branch runs at `load-{$page_hook}` and is capability-gated
 * at `Menu::CAPABILITY` with its own nonce, exactly like
 * `WpDataTablesImportScreen` and for the same redirect-safety reason.
 *
 * @since 2.6.0
 */
final class DbConnectorScreen {

	public const NONCE = 'ops404_dt_dbc';

	private Connections $connections;
	private SnapshotImporter $importer;
	private DriverFactory $drivers;
	private TableRepository $tables;
	private ?LiveTableCreator $live = null;

	public function __construct( Connections $connections, SnapshotImporter $importer, DriverFactory $drivers, TableRepository $tables ) {
		$this->connections = $connections;
		$this->importer    = $importer;
		$this->drivers     = $drivers;
		$this->tables      = $tables;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'attach' ), 11 );
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ), 10 );
	}

	public function attach(): void {
		add_action( 'load-' . Menu::hook_for( Menu::SLUG_DB_CONNECTORS ), array( $this, 'handle' ) );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_DB_CONNECTORS === $slug ) {
			$this->render();
		}
	}

	public function handle(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			return;
		}

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), 403 );
		}

		check_admin_referer( self::NONCE );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() above already verified this request's nonce.
		$action = isset( $_POST['ops404_dt_dbc_action'] ) ? sanitize_key( wp_unslash( $_POST['ops404_dt_dbc_action'] ) ) : '';

		switch ( $action ) {
			case 'save_connection':
				$this->handle_save();
				return;
			case 'test_connection':
				$this->handle_test();
				return;
			case 'delete_connection':
				$this->handle_delete();
				return;
			case 'import_table':
				$this->handle_import();
				return;
			case 'serve_live_table':
				$this->handle_serve_live();
				return;
			default:
				return;
		}
	}

	private function handle_save(): void {
		$fields = $this->posted_fields();
		$update = isset( $_POST['connection_id'] ) ? sanitize_text_field( wp_unslash( $_POST['connection_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$args   = array( 'conn' => $update );

		try {
			if ( '' !== $update ) {
				// A blank password field means "keep the stored one" -- see
				// Connections::update()'s null-means-keep contract.
				$record = $this->connections->update( $update, $fields['name'], $fields['host'], $fields['port'], $fields['database'], $fields['user'], '' === $fields['password'] ? null : $fields['password'], $fields['driver'] );
				$notice = sprintf(
					/* translators: %s: connection label. */
					__( 'Connection "%s" saved.', '404ops-data-tables' ),
					$record->name()
				);
			} else {
				$record = $this->connections->create( $fields['name'], $fields['host'], $fields['port'], $fields['database'], $fields['user'], $fields['password'], $fields['driver'] );
				$notice = sprintf(
					/* translators: %s: connection label. */
					__( 'Connection "%s" added. Run the connection test, then open its table list to import a snapshot.', '404ops-data-tables' ),
					$record->name()
				);
				$args = array( 'conn' => $record->id() );
			}
		} catch ( ConnectorException $error ) {
			$this->redirect_error( $error->getMessage() );
			return;
		}

		$this->redirect_notice( $notice, $args );
	}

	private function handle_test(): void {
		$id = isset( $_POST['connection_id'] ) ? sanitize_text_field( wp_unslash( $_POST['connection_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.

		try {
			$record = $this->require_connection( $id );
			$result = $this->drivers->for_connection( $record )->test();
		} catch ( ConnectorException $error ) {
			error_log( sprintf( '404ops Data Tables: connection test failed (%s): %s', $error->kind(), wp_strip_all_tags( $error->getMessage() ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the connector's one failure log; ConnectorException messages are credential-free by construction.
			$this->redirect_error( $error->getMessage(), array( 'conn' => $id ) );
			return;
		}

		$this->redirect_notice( $result['message'], array( 'conn' => $id ) );
	}

	private function handle_delete(): void {
		$id = isset( $_POST['connection_id'] ) ? sanitize_text_field( wp_unslash( $_POST['connection_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.

		try {
			$record = $this->require_connection( $id );
		} catch ( ConnectorException $error ) {
			$this->redirect_error( $error->getMessage() );
			return;
		}

		$this->connections->delete( $id );

		$this->redirect_notice(
			sprintf(
				/* translators: %s: connection name. */
				__( 'Connection "%s" deleted. Tables already imported from it are kept (they are snapshots); they can no longer be re-snapshotted.', '404ops-data-tables' ),
				$record->name()
			)
		);
	}

	private function handle_import(): void {
		$id    = isset( $_POST['connection_id'] ) ? sanitize_text_field( wp_unslash( $_POST['connection_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$table = isset( $_POST['source_table'] ) ? sanitize_text_field( wp_unslash( $_POST['source_table'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.

		try {
			$record = $this->require_connection( $id );
		} catch ( ConnectorException $error ) {
			$this->redirect_error( $error->getMessage() );
			return;
		}

		if ( '' === $table ) {
			$this->redirect_error( __( 'No source table was specified.', '404ops-data-tables' ), array( 'conn' => $id ) );
			return;
		}

		try {
			// The live listing is fetched HERE, once, and handed to the
			// importer as the whitelist -- the same list the screen shows.
			$result = $this->importer->import( $record, $table, $this->drivers->for_connection( $record )->tables() );
		} catch ( ConnectorException $error ) {
			error_log( sprintf( '404ops Data Tables: snapshot import failed (%s): %s', $error->kind(), wp_strip_all_tags( $error->getMessage() ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- credential-free by construction (see ConnectorException's docblock).
			$this->redirect_error( $error->getMessage(), array( 'conn' => $id ) );
			return;
		} catch ( ImportException $error ) {
			$this->redirect_error( $error->getMessage(), array( 'conn' => $id ) );
			return;
		}

		$lines   = array();
		$lines[] = $result['created']
			? sprintf(
				/* translators: 1: rows imported, 2: source table name. */
				__( 'Imported %1$d row(s) from "%2$s" as a snapshot.', '404ops-data-tables' ),
				$result['report']->rows(),
				$table
			)
			: sprintf(
				/* translators: 1: rows re-imported, 2: source table name. */
				__( 'Re-snapshotted %1$d row(s) from "%2$s": the existing table\'s content was replaced.', '404ops-data-tables' ),
				$result['report']->rows(),
				$table
			);

		foreach ( $result['notes'] as $note ) {
			$lines[] = $note;
		}

		$this->redirect_notice(
			implode( ' ', $lines ),
			array(
				'conn'     => $id,
				'imported' => (string) $result['table_id'],
			)
		);
	}

	/**
	 * "Serve live": create the live table shell for one source table. The
	 * rows are NOT copied -- the serving side reads them from the source at
	 * view time -- so this action costs one column listing and no data
	 * transfer. The availability filter is RE-CONSULTED here (the button's
	 * presence proves nothing about the licence at POST time), so a form
	 * replayed after a lapse lands in the same bounded refusal as a free
	 * site.
	 */
	private function handle_serve_live(): void {
		$id    = isset( $_POST['connection_id'] ) ? sanitize_text_field( wp_unslash( $_POST['connection_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$table = isset( $_POST['source_table'] ) ? sanitize_text_field( wp_unslash( $_POST['source_table'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.

		if ( ! self::live_available() ) {
			$this->redirect_error( __( 'Serving a table live is part of the 404ops Data Tables Pro add-on. The table was not created; import a snapshot instead.', '404ops-data-tables' ), array( 'conn' => $id ) );
			return;
		}

		try {
			$record = $this->require_connection( $id );
		} catch ( ConnectorException $error ) {
			$this->redirect_error( $error->getMessage() );
			return;
		}

		if ( '' === $table ) {
			$this->redirect_error( __( 'No source table was specified.', '404ops-data-tables' ), array( 'conn' => $id ) );
			return;
		}

		try {
			// Same whitelist discipline as the snapshot import: the live
			// listing is fetched HERE, once, and handed to the creator.
			$result = $this->live_creator()->create( $record, $table, $this->drivers->for_connection( $record )->tables() );
		} catch ( ConnectorException $error ) {
			error_log( sprintf( '404ops Data Tables: live table creation failed (%s): %s', $error->kind(), wp_strip_all_tags( $error->getMessage() ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the connector's one failure log; ConnectorException messages are credential-free by construction.
			$this->redirect_error( $error->getMessage(), array( 'conn' => $id ) );
			return;
		}

		$created_table = $this->tables->find( $result['table_id'] );
		$created_name  = null !== $created_table ? $created_table->name() : '';

		$notice = $result['created']
			? sprintf(
				/* translators: 1: source table name, 2: the created table's name. */
				__( '"%1$s" is now served live as "%2$s": its rows are read from the source database every time the table is viewed, and nothing is copied or stored here. The source is only ever read, never written.', '404ops-data-tables' ),
				$table,
				$created_name
			)
			: sprintf(
				/* translators: %s: the existing live table's name. */
				__( 'That source table is already served live as "%s". One live view per source table; snapshots and live views can coexist.', '404ops-data-tables' ),
				$created_name
			);

		$this->redirect_notice(
			$notice,
			array(
				'conn'     => $id,
				'imported' => (string) $result['table_id'],
			)
		);
	}

	/**
	 * Whether live serving may be offered at all: the licensed add-on
	 * answers `LiveTables::AVAILABLE_FILTER`; free's default is false, so
	 * the action renders nowhere on a free-only site (FREE keeps
	 * snapshots). Consulted at render time for the button and again inside
	 * the POST handler.
	 */
	private static function live_available(): bool {
		return (bool) apply_filters( LiveTables::AVAILABLE_FILTER, false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- LiveTables::AVAILABLE_FILTER is the literal, properly-prefixed constant 'ops404_data_tables_live_query_available' declared in DbConnector\LiveTables; phpcs cannot resolve a class-constant hook name statically.
	}

	private function live_creator(): LiveTableCreator {
		if ( null === $this->live ) {
			$this->live = new LiveTableCreator( $this->tables, $this->drivers );
		}

		return $this->live;
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<div class="wrap o4o-wrap" data-testid="csv-tables-db-connectors">';
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Database connections', '404ops-data-tables' ),
			__( 'Connect to an external MySQL, MariaDB or PostgreSQL database, list its tables, and import any of them as a snapshot into your own tables. The connection is read-only: this plugin only ever sends read-only SELECT statements to the source (SELECT and SHOW for MySQL; SELECT for PostgreSQL), never a write of any kind. PostgreSQL support is new -- treat it as experimental.', '404ops-data-tables' )
		);

		Menu::page_nav( Menu::SLUG_DB_CONNECTORS );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect message, not a state-changing request.
		$error = isset( $_GET['ops404_error'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_error'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect message, not a state-changing request.
		$notice = isset( $_GET['ops404_notice_text'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_notice_text'] ) ) : '';

		if ( '' !== $error ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $error ) );
		}

		if ( '' !== $notice ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'success', esc_html( $notice ) );
		}

		$this->maybe_render_imported_summary();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation state: which connection's tables to show.
		$conn_id = isset( $_GET['conn'] ) ? sanitize_text_field( wp_unslash( $_GET['conn'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation state: edit form for one connection.
		$edit = isset( $_GET['edit'] ) ? sanitize_text_field( wp_unslash( $_GET['edit'] ) ) : '';

		$record = '' !== $conn_id ? $this->connections->find( $conn_id ) : null;

		if ( '' !== $conn_id && null === $record ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html__( 'That connection no longer exists.', '404ops-data-tables' ) );
		} elseif ( null !== $record && '1' === $edit ) {
			$this->render_form( $record );
			echo '</div>';
			return;
		} elseif ( null !== $record ) {
			$this->render_tables( $record );
			echo '</div>';
			return;
		}

		$this->render_form( null );
		$this->render_connections();
		echo '</div>';
	}

	/**
	 * The post-import summary for the redirect target: which table got the
	 * snapshot, its row count, and the direct link to it.
	 */
	private function maybe_render_imported_summary(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of the import PRG redirect target.
		$imported = isset( $_GET['imported'] ) ? absint( wp_unslash( $_GET['imported'] ) ) : 0;

		if ( 0 === $imported ) {
			return;
		}

		$table = $this->tables->find( $imported );

		if ( null === $table || ! Sources::is_db( $table->source_type() ) ) {
			return;
		}

		if ( LiveTables::applies( $table ) ) {
			echo '<div data-testid="csv-tables-db-import-summary">';
			printf( '<h2>%s</h2>', esc_html__( 'Live table ready', '404ops-data-tables' ) );
			printf(
				/* translators: 1: table name. */
				'<p>' . esc_html__( '"%1$s" is served live: its rows are read from the source database at view time, and nothing is copied or stored here. There is no snapshot to refresh -- the data IS current.', '404ops-data-tables' ) . '</p>',
				esc_html( $table->name() )
			);
			printf(
				'<p><a class="button button-secondary" href="%s">%s</a></p>',
				esc_url( Menu::page_url( Menu::SLUG_EDIT, array( 'table_id' => $table->id() ) ) ),
				esc_html__( 'Open the live table', '404ops-data-tables' )
			);
			echo '</div>';
			return;
		}

		echo '<div data-testid="csv-tables-db-import-summary">';
		printf(
			'<h2>%s</h2>',
			esc_html__( 'Snapshot ready', '404ops-data-tables' )
		);
		printf(
			/* translators: 1: table name, 2: row count. */
			'<p>' . esc_html__( '"%1$s" now holds %2$d row(s) copied from the source database. It is a snapshot: rows imported, edited and exported here do not touch the source, and the source can change without this table noticing until you re-snapshot.', '404ops-data-tables' ) . '</p>',
			esc_html( $table->name() ),
			(int) $table->row_count()
		);
		printf(
			'<p><a class="button button-secondary" href="%s">%s</a></p>',
			esc_url( Menu::page_url( Menu::SLUG_EDIT, array( 'table_id' => $table->id() ) ) ),
			esc_html__( 'Open the imported table', '404ops-data-tables' )
		);
		echo '</div>';
	}

	/**
	 * The add/edit form. In edit mode every CONFIG field is prefilled; the
	 * password field is NEVER prefilled with anything, in any mode.
	 *
	 * @param ConnectionRecord|null $editing Null for "add new".
	 */
	private function render_form( ?ConnectionRecord $editing ): void {
		$is_edit = null !== $editing;

		echo '<div data-testid="csv-tables-db-connection-form">';
		printf( '<h2>%s</h2>', esc_html( $is_edit ? __( 'Edit connection', '404ops-data-tables' ) : __( 'Add a connection', '404ops-data-tables' ) ) );
		echo '<form method="post">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="ops404_dt_dbc_action" value="save_connection" />';
		if ( $is_edit ) {
			printf( '<input type="hidden" name="connection_id" value="%s" />', esc_attr( $editing->id() ) );
		}

		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="dbc-driver">' . esc_html__( 'Database type', '404ops-data-tables' ) . '</label></th><td>';
		echo '<select id="dbc-driver" name="dbc_driver">';
		foreach ( ConnectionRecord::drivers() as $driver_value => $driver_label ) {
			// The add form defaults to MySQL; an edit form reflects the
			// stored discriminator.
			$is_selected = ( $is_edit ? $editing->driver() : ConnectionRecord::DRIVER_MYSQL ) === $driver_value;
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $driver_value ),
				$is_selected ? ' selected="selected"' : '',
				esc_html( $driver_label )
			);
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Which kind of server this connection points at. MySQL / MariaDB is the long-proven default; PostgreSQL is newly added and labelled experimental.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="dbc-name">' . esc_html__( 'Name', '404ops-data-tables' ) . '</label></th><td>';
		printf(
			'<input type="text" id="dbc-name" name="dbc_name" class="regular-text" value="%s" required />',
			esc_attr( $is_edit ? $editing->name() : '' )
		);
		echo '<p class="description">' . esc_html__( 'Shown in lists, e.g. "Billing database".', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="dbc-host">' . esc_html__( 'Host', '404ops-data-tables' ) . '</label></th><td>';
		printf(
			'<input type="text" id="dbc-host" name="dbc_host" class="regular-text code" value="%s" placeholder="db.internal.example.com" required />',
			esc_attr( $is_edit ? $editing->host() : '' )
		);
		echo '<p class="description">' . esc_html__( 'Host name or IP address of the database server. This plugin connects to this host and port and to nothing else.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="dbc-port">' . esc_html__( 'Port', '404ops-data-tables' ) . '</label></th><td>';
		printf(
			'<input type="number" id="dbc-port" name="dbc_port" class="small-text" value="%d" min="1" max="65535" required />',
			$is_edit ? absint( $editing->port() ) : 3306
		);
		echo '<p class="description">' . esc_html__( '3306 for MySQL / MariaDB; 5432 for PostgreSQL.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="dbc-database">' . esc_html__( 'Database', '404ops-data-tables' ) . '</label></th><td>';
		printf(
			'<input type="text" id="dbc-database" name="dbc_database" class="regular-text code" value="%s" required />',
			esc_attr( $is_edit ? $editing->database() : '' )
		);
		echo '<p class="description">' . esc_html__( 'Only tables inside this one database are listed and importable.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="dbc-user">' . esc_html__( 'User name', '404ops-data-tables' ) . '</label></th><td>';
		printf(
			'<input type="text" id="dbc-user" name="dbc_user" class="regular-text code" value="%s" autocomplete="off" required />',
			esc_attr( $is_edit ? $editing->user() : '' )
		);
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="dbc-password">' . esc_html__( 'Password', '404ops-data-tables' ) . '</label></th><td>';
		echo '<input type="password" id="dbc-password" name="dbc_password" class="regular-text" value="" autocomplete="new-password" />';
		echo '<p class="description">' . esc_html(
			$is_edit
			? __( 'Stored encrypted; it is never shown again. Leave blank to keep the stored password.', '404ops-data-tables' )
			: __( 'Stored encrypted and never shown again -- not to admins either. Type it once; leave this blank on later edits to keep it.', '404ops-data-tables' )
		) . '</p>';
		echo '</td></tr>';

		echo '</table>';

		echo '<p class="description o4dt-dbc-least-privilege"><strong>' . esc_html__( 'Use a least-privilege account:', '404ops-data-tables' ) . '</strong> ' . esc_html__( 'connect as a user that can only SELECT the tables you need -- no INSERT, UPDATE, DELETE or DDL rights. This plugin only ever sends read-only SELECT statements, so a read-only account is all it needs and all it should have.', '404ops-data-tables' ) . '</p>';

		submit_button( $is_edit ? __( 'Save connection', '404ops-data-tables' ) : __( 'Add connection', '404ops-data-tables' ) );

		if ( $is_edit ) {
			printf(
				'<p><a href="%s">%s</a></p>',
				esc_url( Menu::page_url( Menu::SLUG_DB_CONNECTORS ) ),
				esc_html__( 'Cancel', '404ops-data-tables' )
			);
		}

		echo '</form>';
		echo '</div>';
	}

	private function render_connections(): void {
		$connections = $this->connections->all();
		$imported_by = $this->imported_refs();
		$live_by     = $this->live_refs();

		echo '<h2>' . esc_html__( 'Your connections', '404ops-data-tables' ) . '</h2>';

		if ( array() === $connections ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'info', esc_html__( 'No connections yet. Add one above: you will need the database host, port, database name, and a user name and password -- ideally a read-only one.', '404ops-data-tables' ) );
			return;
		}

		echo '<table class="widefat striped" data-testid="csv-tables-db-connection-list"><thead><tr>';
		echo '<th>' . esc_html__( 'Connection', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Server', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'User', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Snapshot tables', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Actions', '404ops-data-tables' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $connections as $connection ) {
			echo '<tr>';
			printf( '<td><strong>%s</strong></td>', esc_html( $connection->name() ) );
			printf(
				'<td>%s<br /><code>%s</code> / <code>%s</code></td>',
				esc_html( ConnectionRecord::drivers()[ $connection->driver() ] ?? $connection->driver() ),
				esc_html( $connection->host() . ':' . (string) $connection->port() ),
				esc_html( $connection->database() )
			);
			printf( '<td>%s</td>', esc_html( $connection->user() ) );

			$refs = array();
			foreach ( $live_by as $ref => $name ) {
				if ( str_starts_with( $ref, $connection->id() . ':' ) ) {
					$refs[] = $name . ' (' . __( 'live', '404ops-data-tables' ) . ')';
				}
			}
			foreach ( $imported_by as $ref => $name ) {
				if ( str_starts_with( $ref, $connection->id() . ':' ) ) {
					$refs[] = $name;
				}
			}
			echo '<td>';
			if ( array() === $refs ) {
				echo '&mdash;';
			} else {
				echo esc_html( implode( ', ', $refs ) );
			}
			echo '</td>';

			echo '<td>';
			printf(
				'<a class="button button-secondary" href="%s">%s</a> ',
				esc_url( Menu::page_url( Menu::SLUG_DB_CONNECTORS, array( 'conn' => $connection->id() ) ) ),
				esc_html__( 'Tables', '404ops-data-tables' )
			);
			printf(
				'<a class="button button-secondary" href="%s">%s</a> ',
				esc_url(
					Menu::page_url(
						Menu::SLUG_DB_CONNECTORS,
						array(
							'conn' => $connection->id(),
							'edit' => '1',
						)
					)
				),
				esc_html__( 'Edit', '404ops-data-tables' )
			);
			echo '<form method="post" class="o4dt-dbc-inline-action">';
			wp_nonce_field( self::NONCE );
			echo '<input type="hidden" name="ops404_dt_dbc_action" value="test_connection" />';
			printf( '<input type="hidden" name="connection_id" value="%s" />', esc_attr( $connection->id() ) );
			submit_button( __( 'Test', '404ops-data-tables' ), 'secondary', 'submit', false );
			echo '</form> ';
			echo '<form method="post" class="o4dt-dbc-inline-action">';
			wp_nonce_field( self::NONCE );
			echo '<input type="hidden" name="ops404_dt_dbc_action" value="delete_connection" />';
			printf( '<input type="hidden" name="connection_id" value="%s" />', esc_attr( $connection->id() ) );
			submit_button( __( 'Delete', '404ops-data-tables' ), 'delete', 'submit', false );
			echo '</form>';
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( "Deleting a connection removes the stored credentials. Tables already imported from it stay (they are snapshots); they just can't be re-snapshotted until you add the connection back.", '404ops-data-tables' ) . '</p>';
	}

	/**
	 * One connection's live table list, with a per-table snapshot import
	 * action. The listing shown IS the whitelist the import will validate
	 * against -- what you see is exactly what you can import.
	 *
	 * @param ConnectionRecord $connection
	 */
	private function render_tables( ConnectionRecord $connection ): void {
		printf(
			'<p><a href="%s">&larr; %s</a></p>',
			esc_url( Menu::page_url( Menu::SLUG_DB_CONNECTORS ) ),
			esc_html__( 'Back to connections', '404ops-data-tables' )
		);

		printf( '<h2>%s</h2>', esc_html( sprintf( /* translators: %s: connection name. */ __( 'Tables in "%s"', '404ops-data-tables' ), $connection->name() ) ) );

		$imported_by = $this->imported_refs();
		$live_by     = $this->live_refs();
		$live_ok     = self::live_available();

		try {
			$tables = $this->drivers->for_connection( $connection )->tables();
		} catch ( ConnectorException $error ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $error->getMessage() ) );
			return;
		}

		if ( array() === $tables ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'info', esc_html__( 'This database holds no tables visible to this user.', '404ops-data-tables' ) );
			return;
		}

		echo '<table class="widefat striped" data-testid="csv-tables-db-table-list"><thead><tr>';
		echo '<th>' . esc_html__( 'Source table', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Action', '404ops-data-tables' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $tables as $table ) {
			$ref = SnapshotImporter::source_ref( $connection->id(), $table );

			echo '<tr>';
			printf( '<td><code>%s</code></td>', esc_html( $table ) );
			echo '<td>';
			$status = array();
			if ( isset( $live_by[ $ref ] ) ) {
				$status[] = sprintf(
					/* translators: %s: name of the live table. */
					__( 'Served live as "%s"', '404ops-data-tables' ),
					$live_by[ $ref ]
				);
			}
			if ( isset( $imported_by[ $ref ] ) ) {
				$status[] = sprintf(
					/* translators: %s: name of the table the snapshot landed in. */
					__( 'Imported as "%s"', '404ops-data-tables' ),
					$imported_by[ $ref ]
				);
			}
			echo esc_html( implode( '; ', array() !== $status ? $status : array( __( 'Not imported', '404ops-data-tables' ) ) ) );
			echo '</td>';
			echo '<td>';
			echo '<form method="post" class="o4dt-dbc-inline-action">';
			wp_nonce_field( self::NONCE );
			echo '<input type="hidden" name="ops404_dt_dbc_action" value="import_table" />';
			printf( '<input type="hidden" name="connection_id" value="%s" />', esc_attr( $connection->id() ) );
			printf( '<input type="hidden" name="source_table" value="%s" />', esc_attr( $table ) );
			submit_button(
				isset( $imported_by[ $ref ] ) ? __( 'Re-snapshot', '404ops-data-tables' ) : __( 'Import snapshot', '404ops-data-tables' ),
				'secondary',
				'submit',
				false
			);
			echo '</form> ';
			if ( $live_ok && ! isset( $live_by[ $ref ] ) ) {
				echo '<form method="post" class="o4dt-dbc-inline-action">';
				wp_nonce_field( self::NONCE );
				echo '<input type="hidden" name="ops404_dt_dbc_action" value="serve_live_table" />';
				printf( '<input type="hidden" name="connection_id" value="%s" />', esc_attr( $connection->id() ) );
				printf( '<input type="hidden" name="source_table" value="%s" />', esc_attr( $table ) );
				submit_button( __( 'Serve live', '404ops-data-tables' ), 'secondary', 'submit', false );
				echo '</form>';
			}
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( "Importing copies the table's current rows into a snapshot here. Column types are mapped from the source's own types (numbers, dates, text); nothing is written back to the source at any point. Re-snapshotting replaces the earlier copy's rows and keeps the table's settings.", '404ops-data-tables' ) . '</p>';
		if ( $live_ok ) {
			echo '<p class="description">' . esc_html__( '"Serve live" creates a table whose rows are read from the source database every time it is viewed -- no rows are copied, so what it shows is always the source\'s current data. One live view per source table; it can coexist with a snapshot of the same source.', '404ops-data-tables' ) . '</p>';
		}
	}

	/**
	 * source_ref => table name, for every SNAPSHOT table this plugin holds
	 * (live tables are excluded -- they are listed separately by
	 * `live_refs()`, because "Imported as" and "Served live as" are
	 * different facts about the same source ref).
	 *
	 * @return array<string, string>
	 */
	private function imported_refs(): array {
		$out = array();

		foreach ( $this->tables->all( TableRepository::MAX_LIMIT ) as $table ) {
			if ( Sources::is_db( $table->source_type() ) && ! LiveTables::applies( $table ) ) {
				$out[ $table->source_ref() ] = $table->name();
			}
		}

		return $out;
	}

	/**
	 * source_ref => table name, for every LIVE table this plugin holds.
	 *
	 * @return array<string, string>
	 */
	private function live_refs(): array {
		$out = array();

		foreach ( $this->tables->all( TableRepository::MAX_LIMIT ) as $table ) {
			if ( Sources::is_db( $table->source_type() ) && LiveTables::applies( $table ) ) {
				$out[ $table->source_ref() ] = $table->name();
			}
		}

		return $out;
	}

	/**
	 * @throws ConnectorException KIND_NOT_FOUND when the id does not resolve.
	 */
	private function require_connection( string $id ): ConnectionRecord {
		$record = $this->connections->find( $id );

		if ( null === $record ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( __( 'That connection no longer exists. Reload the page and try again.', '404ops-data-tables' ), ConnectorException::KIND_NOT_FOUND );
		}

		return $record;
	}

	/**
	 * Collects and lightly normalizes the posted form fields. Validation
	 * lives in `Connections::validate()` -- this only shapes strings.
	 *
	 * @return array{name:string, driver:string, host:string, port:int, database:string, user:string, password:string}
	 */
	private function posted_fields(): array {
		return array(
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
			'name'     => isset( $_POST['dbc_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['dbc_name'] ) ) : '',
			// The driver discriminator: sanitize_key makes it a clean
			// lowercase token; an unknown token is refused by
			// Connections::validate() long before any driver is built.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
			'driver'   => isset( $_POST['dbc_driver'] ) ? sanitize_key( wp_unslash( (string) $_POST['dbc_driver'] ) ) : ConnectionRecord::DRIVER_MYSQL,
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
			'host'     => isset( $_POST['dbc_host'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['dbc_host'] ) ) : '',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
			'port'     => isset( $_POST['dbc_port'] ) ? absint( wp_unslash( (string) $_POST['dbc_port'] ) ) : 0,
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
			'database' => isset( $_POST['dbc_database'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['dbc_database'] ) ) : '',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
			'user'     => isset( $_POST['dbc_user'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['dbc_user'] ) ) : '',
			// The password is taken as RAW text (no sanitize_text_field:
			// passwords may legitimately contain <>&, and mangling one makes
			// an unstorable credential). It is sealed before storage and
			// never echoed anywhere.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in handle() before dispatch; raw by design, see the comment above (sanitizing would corrupt a legitimate password).
			'password' => isset( $_POST['dbc_password'] ) ? (string) wp_unslash( (string) $_POST['dbc_password'] ) : '',
		);
	}

	/**
	 * @param array<string, string> $args
	 */
	private function redirect_error( string $message, array $args = array() ): void {
		$url = Menu::page_url( Menu::SLUG_DB_CONNECTORS, array_merge( $args, array( 'ops404_error' => rawurlencode( $message ) ) ) );

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}

	/**
	 * @param array<string, string> $args
	 */
	private function redirect_notice( string $message, array $args = array() ): void {
		$url = Menu::page_url( Menu::SLUG_DB_CONNECTORS, array_merge( $args, array( 'ops404_notice_text' => rawurlencode( $message ) ) ) );

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}
}
