<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\NinjaTablesImporter;
use Ops404DataTables\Import\NinjaTablesMapper;
use Ops404DataTables\Import\NinjaTablesSource;
use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * "Import from Ninja Tables": detect -> readiness list -> per-table preview
 * -> explicit import -> post-import summary with rollback, plus "Import all"
 * as a batched PRG loop.
 *
 * The two screens before it, shape for shape: `WpDataTablesImportScreen`'s
 * PREVIEW-FIRST flow (nothing is written until a preview -- column mapping,
 * row count, settings, hidden rows, the named not-migrated list -- has been
 * shown and "Import this table" pressed on it; the import recomputes every
 * one of those decisions from the same methods, so what runs is what was
 * shown) and its rollback button; `TablePressImportScreen`'s "Import all",
 * which processes at most `NinjaTablesImporter::DEFAULT_BATCH_SIZE` tables
 * per POST through `step()` and keeps what is left in STATE_OPTION, so no
 * single request imports everything. One addition over TablePress's loop:
 * the finished run's per-table failures are NAMED (SUMMARY_OPTION, rendered
 * once), not just counted.
 *
 * Every mutating branch runs at `load-{$page_hook}`, is capability-gated at
 * `Menu::CAPABILITY` and nonce-checked, for the redirect-safety reason
 * `TablePressImportScreen` documents. The preview is a GET render of
 * read-only queries behind the same capability check.
 *
 * @since 3.17.0
 */
final class NinjaTablesImportScreen {

	public const NONCE = 'ops404_dt_ninja_import';

	/** The "Import all" run in progress: pending ids, totals, named errors. */
	public const STATE_OPTION = 'ops404_data_tables_ninja_migration_state';

	/**
	 * The finished run's summary, waiting for its PRG redirect; deleted as
	 * soon as it renders once. This plugin's own option, autoload off.
	 */
	public const SUMMARY_OPTION = 'ops404_data_tables_ninja_batch_summary';

	private NinjaTablesImporter $importer;
	private NinjaTablesSource $source;
	private TableRepository $tables;

	public function __construct( NinjaTablesImporter $importer, NinjaTablesSource $source, ?TableRepository $tables = null ) {
		$this->importer = $importer;
		$this->source   = $source;
		$this->tables   = $tables ?? new TableRepository();
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'attach' ), 11 );
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ), 10 );
	}

	public function attach(): void {
		add_action( 'load-' . Menu::hook_for( Menu::SLUG_IMPORT_NINJA_TABLES ), array( $this, 'handle' ) );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_IMPORT_NINJA_TABLES === $slug ) {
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
		$action = isset( $_POST['ops404_dt_ninja_action'] ) ? sanitize_key( wp_unslash( $_POST['ops404_dt_ninja_action'] ) ) : '';

		switch ( $action ) {
			case 'import':
				$this->handle_import();
				return;
			case 'rollback':
				$this->handle_rollback();
				return;
			case 'import_all_start':
				$this->handle_import_all_start();
				return;
			case 'import_all_continue':
				$this->handle_import_all_continue();
				return;
			default:
				return;
		}
	}

	private function handle_import(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$ninja_id = isset( $_POST['ninja_id'] ) ? (string) absint( wp_unslash( $_POST['ninja_id'] ) ) : '0';

		if ( '0' === $ninja_id ) {
			$this->redirect_error( __( 'No Ninja Tables table was specified.', '404ops-data-tables' ) );
			return;
		}

		try {
			$result = $this->importer->import_one( $ninja_id );
		} catch ( ImportException $e ) {
			$this->redirect_error( $e->getMessage() );
			return;
		}

		$table = $this->tables->find( $result['table_id'] );
		$name  = null !== $table ? $table->name() : '';

		$message = $result['created']
			? sprintf(
				/* translators: 1: rows imported, 2: table name. */
				__( 'Imported %1$d row(s) from Ninja Tables into the new table "%2$s". Review it below; if anything looks wrong, roll the import back -- the Ninja Tables source was not touched.', '404ops-data-tables' ),
				$result['report']->rows(),
				$name
			)
			: sprintf(
				/* translators: 1: rows imported, 2: table name. */
				__( 'Re-imported %1$d row(s) into the already-imported table "%2$s". Its content was replaced; settings you changed here were kept.', '404ops-data-tables' ),
				$result['report']->rows(),
				$name
			);

		$this->redirect_notice( $message, $result['created'] ? (int) $result['table_id'] : 0 );
	}

	private function handle_rollback(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$table_id = isset( $_POST['table_id'] ) ? absint( wp_unslash( $_POST['table_id'] ) ) : 0;

		if ( 0 === $table_id ) {
			$this->redirect_error( __( 'No imported table was specified to roll back.', '404ops-data-tables' ) );
			return;
		}

		if ( ! $this->importer->rollback( $table_id ) ) {
			$this->redirect_error( __( 'That table could not be rolled back (it may already be gone, or it was not created by a Ninja Tables import).', '404ops-data-tables' ) );
			return;
		}

		$this->redirect_notice( __( 'Rolled back: the imported table was deleted. The Ninja Tables source was never modified, so you can import it again at any time.', '404ops-data-tables' ) );
	}

	private function handle_import_all_start(): void {
		$names = array();
		foreach ( $this->importer->preview()['rows'] as $row ) {
			$names[ (string) $row['id'] ] = '' !== trim( (string) $row['name'] ) ? (string) $row['name'] : sprintf( 'Ninja Tables #%s', $row['id'] );
		}

		if ( array() === $names ) {
			$this->redirect_notice( __( 'There are no Ninja Tables tables to import.', '404ops-data-tables' ) );
			return;
		}

		delete_option( self::SUMMARY_OPTION );
		update_option(
			self::STATE_OPTION,
			array(
				'pending'  => array_map( 'strval', array_keys( $names ) ),
				'total'    => count( $names ),
				'names'    => $names,
				'imported' => 0,
				'resynced' => 0,
				'errors'   => array(),
			),
			false
		);

		$this->run_step();
	}

	private function handle_import_all_continue(): void {
		if ( null === self::state() ) {
			$this->redirect_notice( __( 'There is no import in progress.', '404ops-data-tables' ) );
			return;
		}

		$this->run_step();
	}

	/**
	 * One batch of the "Import all" loop: `step()` never stops on one table's
	 * failure, so every error lands in the state with its reason and the
	 * next POST picks up exactly where this one stopped.
	 */
	private function run_step(): void {
		$state = self::state();

		if ( null === $state ) {
			$this->redirect_notice( __( 'There is no import in progress.', '404ops-data-tables' ) );
			return;
		}

		$outcome = $this->importer->step( $state['pending'], NinjaTablesImporter::DEFAULT_BATCH_SIZE );

		$state['pending'] = $outcome['remaining'];
		foreach ( $outcome['results'] as $result ) {
			if ( $result['created'] ) {
				++$state['imported'];
			} else {
				++$state['resynced'];
			}
		}
		foreach ( $outcome['errors'] as $id => $reason ) {
			$state['errors'][ (string) $id ] = (string) $reason;
		}

		if ( array() === $state['pending'] ) {
			delete_option( self::STATE_OPTION );
			update_option( self::SUMMARY_OPTION, $state, false );

			if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_IMPORT_NINJA_TABLES, array( 'ninja_batch' => '1' ) ) ) ) {
				exit;
			}
			return;
		}

		update_option( self::STATE_OPTION, $state, false );

		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_IMPORT_NINJA_TABLES ) ) ) {
			exit;
		}
	}

	/**
	 * The stored run, re-validated on every read: display state read back
	 * across requests is never trusted raw.
	 *
	 * @return array{pending:string[],total:int,names:array<string,string>,imported:int,resynced:int,errors:array<string,string>}|null
	 */
	public static function state(): ?array {
		return self::read_run( get_option( self::STATE_OPTION ) );
	}

	/**
	 * @param mixed $value
	 * @return array{pending:string[],total:int,names:array<string,string>,imported:int,resynced:int,errors:array<string,string>}|null
	 */
	private static function read_run( $value ): ?array {
		if ( ! is_array( $value ) || ! isset( $value['pending'], $value['total'], $value['errors'] ) || ! is_array( $value['pending'] ) || ! is_array( $value['errors'] ) ) {
			return null;
		}

		$names = array();
		foreach ( (array) ( $value['names'] ?? array() ) as $id => $name ) {
			$names[ (string) $id ] = (string) $name;
		}
		$errors = array();
		foreach ( $value['errors'] as $id => $reason ) {
			$errors[ (string) $id ] = (string) $reason;
		}

		return array(
			'pending'  => array_map( 'strval', $value['pending'] ),
			'total'    => (int) $value['total'],
			'names'    => $names,
			'imported' => (int) ( $value['imported'] ?? 0 ),
			'resynced' => (int) ( $value['resynced'] ?? 0 ),
			'errors'   => $errors,
		);
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<div class="wrap o4o-wrap" data-testid="csv-tables-ninja-import">';
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Import from Ninja Tables', '404ops-data-tables' ),
			__( 'Bring your Ninja Tables tables in as native, editable tables here. The migration is preview-first: nothing is written until you have seen exactly what will be created and pressed Import. Ninja Tables itself is never modified -- run both plugins side by side, verify the result, and deactivate Ninja Tables only when you are ready.', '404ops-data-tables' )
		);

		Menu::page_nav( Menu::SLUG_IMPORT_NINJA_TABLES );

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

		$this->render_post_import_summary();
		$this->maybe_render_batch_summary();

		if ( ! $this->source->is_available() ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'info', esc_html__( 'No Ninja Tables tables were found on this site (Ninja Tables may never have been installed, or has no tables outside its trash). There is nothing to import.', '404ops-data-tables' ) );
			echo '</div>';
			return;
		}

		$state = self::state();

		if ( null !== $state ) {
			$this->render_progress( $state );
			echo '</div>';
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview render of one table's mapping; changes no state.
		$preview_id = isset( $_GET['ninja_id'] ) ? (string) absint( wp_unslash( $_GET['ninja_id'] ) ) : '0';

		if ( '0' !== $preview_id ) {
			$this->render_preview( $preview_id );
			echo '</div>';
			return;
		}

		$this->render_limitations();
		$this->render_list();
		echo '</div>';
	}

	private function render_limitations(): void {
		echo '<details class="o4dt-ninja-limitations"><summary>' . esc_html__( 'What does not carry over from Ninja Tables', '404ops-data-tables' ) . '</summary><ul>';
		foreach ( NinjaTablesMapper::always_unmapped() as $feature => $reason ) {
			echo '<li><strong>' . esc_html( $feature ) . ':</strong> ' . esc_html( $reason ) . '</li>';
		}
		echo '</ul></details>';
	}

	/**
	 * @param array{pending:string[],total:int,names:array<string,string>,imported:int,resynced:int,errors:array<string,string>} $state
	 */
	private function render_progress( array $state ): void {
		$done = max( 0, $state['total'] - count( $state['pending'] ) );

		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: number done, 2: number total. */
					__( 'Import in progress: %1$d of %2$d table(s) processed.', '404ops-data-tables' ),
					$done,
					$state['total']
				)
			)
		);

		echo '<form method="post" data-testid="csv-tables-ninja-import-continue">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="ops404_dt_ninja_action" value="import_all_continue" />';
		submit_button( esc_html__( 'Continue import', '404ops-data-tables' ), 'primary', 'submit', false );
		echo '</form>';
	}

	/**
	 * The finished "Import all" run, on its PRG target only, rendered ONCE:
	 * totals, then every failed table by name with its reason.
	 */
	private function maybe_render_batch_summary(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect target.
		if ( ! isset( $_GET['ninja_batch'] ) ) {
			return;
		}

		$summary = self::read_run( get_option( self::SUMMARY_OPTION ) );
		delete_option( self::SUMMARY_OPTION );

		if ( null === $summary ) {
			return;
		}

		echo '<div class="o4dt-ninja-batch" data-testid="csv-tables-ninja-batch-summary">';
		printf(
			'<p><strong>%s</strong></p>',
			esc_html(
				sprintf(
					/* translators: 1: tables processed, 2: newly imported, 3: re-synced, 4: failed. */
					__( 'Import complete: processed %1$d table(s) -- %2$d imported, %3$d re-synced, %4$d not imported.', '404ops-data-tables' ),
					$summary['total'],
					$summary['imported'],
					$summary['resynced'],
					count( $summary['errors'] )
				)
			)
		);

		if ( array() !== $summary['errors'] ) {
			echo '<table class="widefat striped"><thead><tr>';
			echo '<th>' . esc_html__( 'Ninja Tables table', '404ops-data-tables' ) . '</th>';
			echo '<th>' . esc_html__( 'Why it was not imported', '404ops-data-tables' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $summary['errors'] as $id => $reason ) {
				printf(
					'<tr><td>%s <span class="description">(#%s)</span></td><td>%s</td></tr>',
					esc_html( $summary['names'][ $id ] ?? '' ),
					esc_html( (string) $id ),
					esc_html( $reason )
				);
			}
			echo '</tbody></table>';
		}

		echo '<p class="description">' . esc_html__( 'The Ninja Tables source was only ever read. Every imported table can be rolled back on its own by deleting it from the tables list.', '404ops-data-tables' ) . '</p>';
		echo '</div>';
	}

	/**
	 * The "last import" panel with its rollback form: only after an import
	 * redirected here, only for a table that still exists and still carries
	 * this importer's source tag.
	 */
	private function render_post_import_summary(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of the import PRG redirect target; the rollback form inside carries its own nonce.
		$imported = isset( $_GET['ninja_imported'] ) ? absint( wp_unslash( $_GET['ninja_imported'] ) ) : 0;

		if ( 0 === $imported ) {
			return;
		}

		$table = $this->tables->find( $imported );

		if ( null === $table || NinjaTablesImporter::SOURCE_TYPE !== $table->source_type() ) {
			return;
		}

		echo '<div class="o4dt-ninja-post-import" data-testid="csv-tables-ninja-post-import">';
		printf( '<h3>%s</h3>', esc_html__( 'Import complete', '404ops-data-tables' ) );
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: table name, 2: row count, 3: Ninja Tables table id. */
					__( '"%1$s" now holds %2$d row(s) migrated from Ninja Tables table #%3$s.', '404ops-data-tables' ),
					$table->name(),
					(int) $table->row_count(),
					$table->source_ref()
				)
			)
		);
		printf(
			'<p><a class="button button-secondary" data-testid="csv-tables-ninja-open-imported" href="%s">%s</a></p>',
			esc_url( Menu::page_url( Menu::SLUG_EDIT, array( 'table_id' => $table->id() ) ) ),
			esc_html__( 'Open the imported table', '404ops-data-tables' )
		);

		echo '<form method="post" data-testid="csv-tables-ninja-rollback">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="ops404_dt_ninja_action" value="rollback" />';
		printf( '<input type="hidden" name="table_id" value="%d" />', (int) $table->id() );
		submit_button( esc_html__( 'Roll back (delete the imported table)', '404ops-data-tables' ), 'delete', 'submit', false );
		echo '</form>';
		echo '<p class="description">' . esc_html__( 'Rolling back deletes ONLY the table this import created. The Ninja Tables source is untouched and can be imported again.', '404ops-data-tables' ) . '</p>';
		echo '</div>';
	}

	private function render_list(): void {
		$preview = $this->importer->preview();
		$rows    = $preview['rows'];

		if ( $preview['truncated'] ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
				'warning',
				esc_html(
					sprintf(
						/* translators: %d: the listing bound. */
						__( 'This site has more than %d Ninja Tables tables; only the first ones are listed. Import these, then use the CSV import for the rest.', '404ops-data-tables' ),
						NinjaTablesSource::MAX_TABLES
					)
				)
			);
		}

		echo '<form method="post" data-testid="csv-tables-ninja-import-all">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="ops404_dt_ninja_action" value="import_all_start" />';
		submit_button( esc_html__( 'Import all', '404ops-data-tables' ), 'primary', 'submit', false );
		echo '</form>';
		echo '<p class="description">' . esc_html__( 'Imports every table below a few at a time; tables imported before are re-synced. A table that cannot be imported is skipped and named, with its reason, when the run finishes -- one table failing never stops the rest.', '404ops-data-tables' ) . '</p>';

		echo '<table class="widefat striped" data-testid="csv-tables-ninja-import-list"><thead><tr>';
		echo '<th>' . esc_html__( 'Ninja Tables ID', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Name', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Rows', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Columns', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Readiness', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'What will not migrate', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Action', '404ops-data-tables' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$readiness = $row['readiness'];
			echo '<tr>';
			echo '<td>' . esc_html( (string) $row['id'] ) . '</td>';
			echo '<td>' . esc_html( '' !== $row['name'] ? $row['name'] : (string) $row['id'] ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( (int) $row['rows'] ) ) . '</td>';
			echo '<td>' . esc_html( (string) $row['columns'] ) . '</td>';
			echo '<td>' . esc_html( $this->readiness_label( $row ) ) . '</td>';
			echo '<td>';
			if ( ! $readiness['ok'] ) {
				echo esc_html( $readiness['reason'] );
			} elseif ( array() !== $readiness['notes'] ) {
				echo '<ul>';
				foreach ( $readiness['notes'] as $note ) {
					echo '<li>' . esc_html( $note ) . '</li>';
				}
				echo '</ul>';
			} else {
				echo esc_html__( 'The preview checks every row and lists anything else.', '404ops-data-tables' );
			}
			echo '</td>';
			echo '<td>';
			if ( $readiness['ok'] ) {
				printf(
					'<a class="button button-secondary" data-testid="csv-tables-ninja-preview-link" href="%s">%s</a>',
					esc_url( Menu::page_url( Menu::SLUG_IMPORT_NINJA_TABLES, array( 'ninja_id' => (string) $row['id'] ) ) ),
					esc_html( $row['already_imported'] ? __( 'Preview re-import', '404ops-data-tables' ) : __( 'Preview', '404ops-data-tables' ) )
				);
			} else {
				echo '&mdash;';
			}
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function readiness_label( array $row ): string {
		if ( ! $row['readiness']['ok'] ) {
			return __( 'Cannot import', '404ops-data-tables' );
		}

		if ( $row['already_imported'] ) {
			return sprintf(
				/* translators: %s: name of the already-imported table. */
				__( 'Imported as "%s"', '404ops-data-tables' ),
				(string) $row['target_table_name']
			);
		}

		return array() === $row['readiness']['notes']
			? __( 'Ready -- preview to check every row', '404ops-data-tables' )
			: __( 'Ready -- with named losses', '404ops-data-tables' );
	}

	private function render_preview( string $ninja_id ): void {
		try {
			$preview = $this->importer->preview_one( $ninja_id );
		} catch ( ImportException $e ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $e->getMessage() ) );
			$this->render_list();
			return;
		}

		$def  = $preview['def'];
		$name = '' !== trim( $def['name'] ) ? $def['name'] : sprintf( 'Ninja Tables #%d', $def['id'] );

		echo '<div data-testid="csv-tables-ninja-preview">';
		printf(
			'<h2>%s</h2>',
			esc_html(
				sprintf(
					/* translators: %s: table name. */
					__( 'Preview: "%s"', '404ops-data-tables' ),
					$name
				)
			)
		);
		printf( '<p><a data-testid="csv-tables-ninja-back" href="%s">%s</a></p>', esc_url( Menu::page_url( Menu::SLUG_IMPORT_NINJA_TABLES ) ), esc_html__( 'Back to the table list', '404ops-data-tables' ) );

		if ( ! $preview['readiness']['ok'] ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $preview['readiness']['reason'] ) );
			echo '</div>';
			return;
		}

		if ( $preview['already_imported'] ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
				'info',
				esc_html(
					sprintf(
						/* translators: %s: name of the already-imported table. */
						__( 'This table was already imported as "%s". Importing again will REPLACE that table\'s content (its columns must still match); settings you changed here are kept.', '404ops-data-tables' ),
						$preview['target_table_name']
					)
				)
			);
		}

		printf( '<h3>%s</h3>', esc_html__( 'What will be created', '404ops-data-tables' ) );
		echo '<ul>';
		printf(
			'<li>%s</li>',
			esc_html(
				sprintf(
					/* translators: %s: the table name that will be created. */
					__( 'A table named "%s".', '404ops-data-tables' ),
					$name
				)
			)
		);
		printf(
			'<li>%s</li>',
			esc_html(
				sprintf(
					/* translators: %d: number of columns. */
					__( '%d column(s), as mapped below.', '404ops-data-tables' ),
					count( $preview['columns'] )
				)
			)
		);
		printf(
			'<li>%s</li>',
			esc_html(
				sprintf(
					/* translators: %d: number of data rows. */
					__( '%d row(s) of data, in the order Ninja Tables shows them.', '404ops-data-tables' ),
					$preview['row_count']
				)
			)
		);
		if ( $preview['hidden_count'] > 0 ) {
			printf(
				'<li>%s</li>',
				esc_html(
					sprintf(
						/* translators: %d: number of hidden rows. */
						__( '%d of them hidden from visitors, as they are in Ninja Tables.', '404ops-data-tables' ),
						$preview['hidden_count']
					)
				)
			);
		}
		echo '</ul>';

		printf( '<h3>%s</h3>', esc_html__( 'Column mapping', '404ops-data-tables' ) );
		echo '<table class="widefat striped" data-testid="csv-tables-ninja-column-map"><thead><tr>';
		echo '<th>' . esc_html__( 'Ninja Tables column', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Ninja Tables type', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Becomes', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Visible', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Sortable', '404ops-data-tables' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $preview['columns'] as $column ) {
			echo '<tr>';
			printf( '<td>%s <code>%s</code></td>', esc_html( (string) $column['source'] ), esc_html( (string) $column['source_key'] ) );
			echo '<td><code>' . esc_html( (string) $column['source_type'] ) . '</code></td>';
			echo '<td>' . esc_html( ColumnType::label( (string) $column['target_type'] ) ) . '</td>';
			echo '<td>' . ( $column['visible'] ? esc_html__( 'Yes', '404ops-data-tables' ) : esc_html__( 'No (hidden there too)', '404ops-data-tables' ) ) . '</td>';
			echo '<td>' . ( $column['sortable'] ? esc_html__( 'Yes', '404ops-data-tables' ) : esc_html__( 'No (not sortable there)', '404ops-data-tables' ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		printf( '<h3>%s</h3>', esc_html__( 'Settings that will be applied', '404ops-data-tables' ) );
		echo '<ul>';
		echo '<li>' . esc_html(
			0 === (int) $preview['settings']['page_size']
				? __( 'Pagination: off, every row on one page (as in Ninja Tables).', '404ops-data-tables' )
				: sprintf(
					/* translators: %d: page size. */
					__( 'Page size: %d rows per page.', '404ops-data-tables' ),
					(int) $preview['settings']['page_size']
				)
		) . '</li>';
		echo '<li>' . esc_html(
			$preview['settings']['global_search']
				? __( 'Search box: shown (it was shown there).', '404ops-data-tables' )
				: __( 'Search box: hidden (it was hidden there).', '404ops-data-tables' )
		) . '</li>';
		echo '</ul>';

		if ( array() !== $preview['notes'] ) {
			printf( '<h3>%s</h3>', esc_html__( 'Notes on this table', '404ops-data-tables' ) );
			echo '<ul>';
			foreach ( $preview['notes'] as $note ) {
				echo '<li>' . esc_html( $note ) . '</li>';
			}
			echo '</ul>';
		}

		if ( array() !== $preview['not_migrated'] ) {
			printf( '<h3>%s</h3>', esc_html__( 'What will NOT migrate from this table', '404ops-data-tables' ) );
			echo '<ul data-testid="csv-tables-ninja-not-migrated">';
			foreach ( $preview['not_migrated'] as $feature => $reason ) {
				echo '<li><strong>' . esc_html( $feature ) . ':</strong> ' . esc_html( $reason ) . '</li>';
			}
			echo '</ul>';
		}

		echo '<form method="post" data-testid="csv-tables-ninja-import-form">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="ops404_dt_ninja_action" value="import" />';
		printf( '<input type="hidden" name="ninja_id" value="%d" />', (int) $def['id'] );
		submit_button( esc_html( $preview['already_imported'] ? __( 'Re-import this table', '404ops-data-tables' ) : __( 'Import this table', '404ops-data-tables' ) ), 'primary', 'submit', false );
		echo '</form>';

		echo '<p class="description">' . esc_html__( 'Nothing has been written yet. Pressing Import creates the table above through the normal import path; the Ninja Tables source is only ever read.', '404ops-data-tables' ) . '</p>';
		echo '</div>';
	}

	private function redirect_error( string $message ): void {
		$url = Menu::page_url( Menu::SLUG_IMPORT_NINJA_TABLES, array( 'ops404_error' => rawurlencode( $message ) ) );

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}

	private function redirect_notice( string $message, int $imported_table_id = 0 ): void {
		$args = array( 'ops404_notice_text' => rawurlencode( $message ) );

		if ( $imported_table_id > 0 ) {
			$args['ninja_imported'] = $imported_table_id;
		}

		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_IMPORT_NINJA_TABLES, $args ) ) ) {
			exit;
		}
	}
}
