<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\WpDataTableBatchImporter;
use Ops404DataTables\Import\WpDataTableImporter;
use Ops404DataTables\Import\WpDataTableSource;
use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * "Import from wpDataTables": detect -> readiness list -> dry run ->
 * explicit import -> post-import summary with rollback -- plus the batch
 * half (dt#23's deferred item): one "Migrate all eligible" action that
 * imports every readiness-ok table sequentially, continues past a failing
 * table, and reports each table's honest outcome (imported / failed with
 * the reason / skipped with the reason) in a per-table summary. See
 * `WpDataTableBatchImporter` for the batch's own contracts: per-table
 * re-evaluation of readiness at attempt time, already-imported tables
 * skipped rather than re-synced, and a per-run cap on attempted tables.
 *
 * PREVIEW-FIRST, DELIBERATELY (dt#23): nothing is written until a dry run
 * has been shown and an explicit "Import" button pressed on it. The dry run
 * renders the exact column mapping table, the row count the import will
 * write, the settings that will be applied, and the named not-migrated
 * list; the import recomputes every one of those decisions from the same
 * methods, so what runs is what was shown.
 *
 * ROLLBACK: the post-import summary carries a "Roll back" button that
 * deletes exactly the created table through the normal delete path
 * (`WpDataTableImporter::rollback()` -> `TableRepository::delete()`). The
 * wpDataTables SOURCE is never modified at any point, so rollback is always
 * available and always safe.
 *
 * Every mutating branch runs at `load-{$page_hook}` and is capability-gated
 * at `Menu::CAPABILITY`, exactly like `TablePressImportScreen` and for the
 * same redirect-safety reason those classes document. The dry run is a GET
 * render of read-only queries, gated by the same capability check as the
 * rest of the screen and changing no state.
 *
 * @since 2.3.0
 */
final class WpDataTablesImportScreen {

	public const NONCE = 'ops404_dt_wdt_import';

	/**
	 * Where the last batch run's per-table summary waits for its PRG
	 * redirect. This plugin's own option (autoload off), never a new table;
	 * deleted as soon as the summary has been rendered once.
	 */
	public const BATCH_OPTION = 'ops404_data_tables_wpdatatables_batch_summary';

	/**
	 * The seam the Pro add-on's chart migration renders through (dt#23's
	 * named deferral, now its own preview-first flow): fired once at the end
	 * of this screen's render, after the table list. Free owns the screen
	 * and the source reads (`WpDataTableSource::charts()`); the chart
	 * definitions themselves are the Pro chart system's to create, so the
	 * section -- and only the section -- is Pro-owned. With the add-on
	 * absent the action has zero listeners and the screen ends after the
	 * table list, exactly as the free-only contract requires.
	 */
	public const CHARTS_SECTION_HOOK = 'ops404_data_tables_wpdatatables_import_charts';

	private WpDataTableImporter $importer;
	private WpDataTableSource $source;
	private WpDataTableBatchImporter $batch;

	public function __construct( WpDataTableImporter $importer, WpDataTableSource $source, ?WpDataTableBatchImporter $batch = null ) {
		$this->importer = $importer;
		$this->source   = $source;
		$this->batch    = $batch ?? new WpDataTableBatchImporter( $importer, new \Ops404DataTables\Data\TableRepository() );
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'attach' ), 11 );
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ), 10 );
	}

	public function attach(): void {
		add_action( 'load-' . Menu::hook_for( Menu::SLUG_IMPORT_WPDATA_TABLES ), array( $this, 'handle' ) );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_IMPORT_WPDATA_TABLES === $slug ) {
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
		$action = isset( $_POST['ops404_dt_wdt_action'] ) ? sanitize_key( wp_unslash( $_POST['ops404_dt_wdt_action'] ) ) : '';

		switch ( $action ) {
			case 'import':
				$this->handle_import();
				return;
			case 'import_all':
				$this->handle_import_all();
				return;
			case 'rollback':
				$this->handle_rollback();
				return;
			default:
				return;
		}
	}

	private function handle_import(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$wdt_id = isset( $_POST['wpdatatables_id'] ) ? sanitize_text_field( wp_unslash( $_POST['wpdatatables_id'] ) ) : '';

		if ( '' === $wdt_id ) {
			$this->redirect_error( __( 'No wpDataTables table was specified.', '404ops-data-tables' ) );
			return;
		}

		try {
			$result = $this->importer->import_one( $wdt_id );
		} catch ( ImportException $e ) {
			$this->redirect_error( $e->getMessage() );
			return;
		}

		$table = $this->tables_repo()->find( $result['table_id'] );
		$name  = null !== $table ? $table->name() : '';

		$message = $result['created']
			? sprintf(
				/* translators: 1: rows imported, 2: table name. */
				__( 'Imported %1$d row(s) from wpDataTables into the new table "%2$s". Review it below; if anything looks wrong, roll the import back -- the wpDataTables source was not touched.', '404ops-data-tables' ),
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
			$this->redirect_error( __( 'That table could not be rolled back (it may already be gone, or it was not created by a wpDataTables import).', '404ops-data-tables' ) );
			return;
		}

		$this->redirect_notice( __( 'Rolled back: the imported table was deleted. The wpDataTables source was never modified, so you can import it again at any time.', '404ops-data-tables' ), 0 );
	}

	/**
	 * The batch action: run every readiness-ok table through the batch
	 * importer (which re-evaluates each table immediately before its own
	 * import, and never lets one failure stop the rest), then hand the
	 * per-table summary to the PRG redirect. The same capability gate and
	 * nonce as every other mutating branch here, checked in handle().
	 */
	private function handle_import_all(): void {
		$summary = $this->batch->run();

		if ( 0 === $summary['eligible_total'] && array() === $summary['skipped'] ) {
			$this->redirect_notice( __( 'There are no wpDataTables tables to migrate.', '404ops-data-tables' ) );
			return;
		}

		update_option( self::BATCH_OPTION, $summary, false );

		$url = Menu::page_url( Menu::SLUG_IMPORT_WPDATA_TABLES, array( 'wdt_batch' => '1' ) );

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<div class="wrap o4o-wrap" data-testid="csv-tables-wpdatatables-import">';
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Import from wpDataTables', '404ops-data-tables' ),
			__( 'Bring your wpDataTables tables in as native, editable tables here. The migration is preview-first: nothing is written until you have seen exactly what will be created and pressed Import. wpDataTables itself is never modified -- run both plugins side by side, verify the result, and deactivate wpDataTables only when you are ready.', '404ops-data-tables' )
		);

		Menu::page_nav( Menu::SLUG_IMPORT_WPDATA_TABLES );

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

		if ( ! $this->source->exists() ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'info', esc_html__( 'No wpDataTables data was found on this site (the plugin\'s wp_wpdatatables definitions table does not exist). If wpDataTables is installed but was never used, there is nothing to import.', '404ops-data-tables' ) );
			echo '</div>';
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only dry-run render of one table's mapping; changes no state.
		$dry_id = isset( $_GET['wdt_id'] ) ? sanitize_text_field( wp_unslash( $_GET['wdt_id'] ) ) : '';

		$this->render_post_import_summary();
		$this->maybe_render_batch_summary();

		if ( '' !== $dry_id ) {
			$this->render_dry_run( $dry_id );
			echo '</div>';
			return;
		}

		$this->render_limitations();
		$this->render_list();

		/**
		 * Fires after the table list, inside the screen's wrapper. The Pro
		 * add-on hooks this to render its chart migration section (detection,
		 * preview-first import, per-chart rollback) when its licence is
		 * active; see `CHARTS_SECTION_HOOK` for why the section is Pro-owned.
		 */
		do_action( self::CHARTS_SECTION_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::CHARTS_SECTION_HOOK is the literal, properly-prefixed constant 'ops404_data_tables_wpdatatables_import_charts' declared above; phpcs cannot resolve a class-constant hook name statically.

		echo '</div>';
	}

	/**
	 * The "last import" panel: only after an import redirected here, only
	 * for a table that still exists and still carries this importer's
	 * source tag, and it carries the rollback form.
	 */
	private function render_post_import_summary(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of the import PRG redirect target; the rollback form inside carries its own nonce.
		$imported = isset( $_GET['wdt_imported'] ) ? absint( wp_unslash( $_GET['wdt_imported'] ) ) : 0;

		if ( 0 === $imported ) {
			return;
		}

		$table = $this->tables_repo()->find( $imported );

		if ( null === $table || WpDataTableImporter::SOURCE_TYPE !== $table->source_type() ) {
			return;
		}

		echo '<div class="o4dt-wdt-post-import" data-testid="csv-tables-wpdatatables-post-import">';
		printf(
			'<h3>%s</h3>',
			esc_html__( 'Import complete', '404ops-data-tables' )
		);
		printf(
			/* translators: 1: table name, 2: row count, 3: wpDataTables table id. */
			'<p>' . esc_html__( '"%1$s" now holds %2$d row(s) migrated from wpDataTables table #%3$s.', '404ops-data-tables' ) . '</p>',
			esc_html( $table->name() ),
			(int) $table->row_count(),
			esc_html( $table->source_ref() )
		);
		printf(
			'<p><a class="button button-secondary" href="%s">%s</a></p>',
			esc_url( Menu::page_url( Menu::SLUG_EDIT, array( 'table_id' => $table->id() ) ) ),
			esc_html__( 'Open the imported table', '404ops-data-tables' )
		);

		echo '<form method="post" data-testid="csv-tables-wpdatatables-rollback">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="ops404_dt_wdt_action" value="rollback" />';
		printf( '<input type="hidden" name="table_id" value="%d" />', (int) $table->id() );
		submit_button( esc_html__( 'Roll back (delete the imported table)', '404ops-data-tables' ), 'delete', 'submit', false );
		echo '</form>';
		echo '<p class="description">' . esc_html__( 'Rolling back deletes ONLY the table this import created. The wpDataTables source is untouched and can be imported again.', '404ops-data-tables' ) . '</p>';
		echo '</div>';
	}

	/**
	 * The batch run's per-table summary, on the PRG redirect target only
	 * (`?wdt_batch=1`). Rendered ONCE: the summary option is deleted as the
	 * summary is printed, so reloading the URL shows the plain list instead
	 * of a stale run, and no superseded summary can outlive its own facts.
	 * Each imported row's rollback form re-checks the table still exists
	 * before offering the button, so a row rolled back from a previous
	 * render of this very page is shown as gone, not as rollback-able again.
	 */
	private function maybe_render_batch_summary(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect target; the rollback forms inside carry their own nonce.
		if ( ! isset( $_GET['wdt_batch'] ) ) {
			return;
		}

		$summary = WpDataTableBatchImporter::summary_from_option( get_option( self::BATCH_OPTION ) );

		if ( null === $summary ) {
			return;
		}

		$attempted = $summary['attempted'];
		$skipped   = $summary['skipped'];

		$imported = array_values(
			array_filter(
				$attempted,
				static function ( $entry ) {
					return 'imported' === $entry['status'];
				}
			)
		);
		$failed   = array_values(
			array_filter(
				$attempted,
				static function ( $entry ) {
					return 'failed' === $entry['status'];
				}
			)
		);

		echo '<div class="o4dt-wdt-batch" data-testid="csv-tables-wpdatatables-batch-summary">';
		printf(
			'<h2>%s</h2>',
			esc_html__( 'Batch migration finished', '404ops-data-tables' )
		);
		printf(
			'<p><strong>%s</strong></p>',
			esc_html(
				sprintf(
					/* translators: 1: number of tables imported, 2: number failed, 3: number skipped. */
					__( 'Batch result: %1$d table(s) imported, %2$d failed, %3$d skipped.', '404ops-data-tables' ),
					count( $imported ),
					count( $failed ),
					count( $skipped )
				)
			)
		);

		if ( ! empty( $summary['truncated'] ) ) {
			$remaining = max( 0, (int) $summary['eligible_total'] - count( $attempted ) );
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
				'warning',
				esc_html(
					sprintf(
						/* translators: 1: the per-run cap, 2: number of eligible tables left for the next run. */
						__( 'This run stopped at its safety cap of %1$d table(s). %2$d eligible table(s) were not attempted; run "Migrate all eligible" again to continue with the rest.', '404ops-data-tables' ),
						WpDataTableBatchImporter::MAX_BATCH,
						$remaining
					)
				)
			);
		}

		$this->render_batch_imported( $imported );
		$this->render_batch_named( $failed, 'csv-tables-wpdatatables-batch-failed', __( 'Failed', '404ops-data-tables' ), __( 'Why it failed', '404ops-data-tables' ) );
		$this->render_batch_named( $skipped, 'csv-tables-wpdatatables-batch-skipped', __( 'Skipped', '404ops-data-tables' ), __( 'Why it was skipped', '404ops-data-tables' ) );

		echo '<p class="description">' . esc_html__( 'The wpDataTables source was only ever read. Every imported table above can be rolled back on its own, exactly like a single-table import.', '404ops-data-tables' ) . '</p>';
		echo '</div>';

		delete_option( self::BATCH_OPTION );
	}

	/**
	 * The imported rows: per-table honesty (which source became which
	 * table, how many rows, how long it took) plus that row's own rollback
	 * form -- the same rollback action the single-table summary carries.
	 *
	 * @param array<int,array<string,mixed>> $imported
	 */
	private function render_batch_imported( array $imported ): void {
		if ( array() === $imported ) {
			return;
		}

		printf( '<h3>%s</h3>', esc_html__( 'Imported', '404ops-data-tables' ) );
		echo '<table class="widefat striped" data-testid="csv-tables-wpdatatables-batch-imported"><thead><tr>';
		echo '<th>' . esc_html__( 'wpDataTables source', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Migrated to', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Rows', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Time', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Action', '404ops-data-tables' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $imported as $entry ) {
			echo '<tr>';
			printf(
				'<td>%s <span class="description">(#%s)</span></td>',
				esc_html( (string) $entry['name'] ),
				esc_html( (string) $entry['wdt_id'] )
			);

			$table_id = (int) $entry['table_id'];

			if ( null === $this->tables_repo()->find( $table_id ) ) {
				printf(
					'<td colspan="4">%s</td>',
					esc_html__( 'This table was rolled back or deleted after the run.', '404ops-data-tables' )
				);
				echo '</tr>';
				continue;
			}

			printf(
				'<td>%s</td>',
				esc_html(
					sprintf(
						/* translators: 1: table name, 2: table id. */
						__( '"%1$s" (#%2$d)', '404ops-data-tables' ),
						(string) $entry['table_name'],
						$table_id
					)
				)
			);
			echo '<td>' . esc_html( number_format_i18n( (int) $entry['rows'] ) );
			if ( (int) $entry['row_errors'] > 0 ) {
				printf(
					'<br /><span class="description">%s</span>',
					esc_html(
						sprintf(
							/* translators: %d: number of source rows that could not be imported. */
							__( '%d row(s) could not be imported; the rest are live.', '404ops-data-tables' ),
							(int) $entry['row_errors']
						)
					)
				);
			}
			echo '</td>';
			echo '<td>' . esc_html( self::format_elapsed( (int) $entry['elapsed_ms'] ) ) . '</td>';
			echo '<td>';
			echo '<form method="post" data-testid="csv-tables-wpdatatables-batch-rollback">';
			wp_nonce_field( self::NONCE );
			echo '<input type="hidden" name="ops404_dt_wdt_action" value="rollback" />';
			printf( '<input type="hidden" name="table_id" value="%d" />', (int) $table_id );
			submit_button( esc_html__( 'Roll back', '404ops-data-tables' ), 'delete', 'submit', false );
			echo '</form>';
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * The failed / skipped rows: one per table, always naming its reason --
	 * the same refusal string the single-table flow shows, or the
	 * already-migrated note for tables this batch deliberately leaves alone.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 */
	private function render_batch_named( array $rows, string $testid, string $heading, string $reason_header ): void {
		if ( array() === $rows ) {
			return;
		}

		printf( '<h3>%s</h3>', esc_html( $heading ) );
		printf( '<table class="widefat striped" data-testid="%s"><thead><tr>', esc_attr( $testid ) );
		echo '<th>' . esc_html__( 'wpDataTables source', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html( $reason_header ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $entry ) {
			echo '<tr>';
			printf(
				'<td>%s <span class="description">(#%s)</span></td>',
				esc_html( (string) $entry['name'] ),
				esc_html( (string) $entry['wdt_id'] )
			);
			echo '<td>' . esc_html( (string) $entry['reason'] ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Human elapsed time for a batch row: milliseconds below a second,
	 * seconds with one decimal from there.
	 */
	private static function format_elapsed( int $ms ): string {
		if ( $ms < 1000 ) {
			return sprintf(
				/* translators: %d: duration in milliseconds. */
				__( '%d ms', '404ops-data-tables' ),
				$ms
			);
		}

		return sprintf(
			/* translators: %s: duration in seconds. */
			__( '%s s', '404ops-data-tables' ),
			number_format_i18n( $ms / 1000, 1 )
		);
	}

	private function render_limitations(): void {
		echo '<details class="o4dt-wdt-limitations"><summary>' . esc_html__( 'What does not carry over from wpDataTables', '404ops-data-tables' ) . '</summary><ul>';
		foreach ( \Ops404DataTables\Import\WpDataTableMapper::always_unmapped() as $feature => $reason ) {
			echo '<li><strong>' . esc_html( $feature ) . ':</strong> ' . esc_html( $reason ) . '</li>';
		}
		echo '</ul></details>';
	}

	private function render_list(): void {
		$rows = $this->importer->preview();

		if ( array() === $rows ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'info', esc_html__( 'The wpDataTables definitions table exists but holds no tables, so there is nothing to import.', '404ops-data-tables' ) );
			return;
		}

		if ( $this->has_attemptable_rows( $rows ) ) {
			echo '<form method="post" data-testid="csv-tables-wpdatatables-batch-all">';
			wp_nonce_field( self::NONCE );
			echo '<input type="hidden" name="ops404_dt_wdt_action" value="import_all" />';
			submit_button( esc_html__( 'Migrate all eligible tables', '404ops-data-tables' ), 'primary', 'submit', false );
			echo '</form>';
			echo '<p class="description">' . esc_html__( 'Imports every table listed as ready below, one after another. Tables that cannot import are skipped and named, with their reasons, in the summary; one table failing never stops the rest. Tables imported here before are left alone. Each created table can be rolled back individually.', '404ops-data-tables' ) . '</p>';
		}

		echo '<table class="widefat striped" data-testid="csv-tables-wpdatatables-import-list"><thead><tr>';
		echo '<th>' . esc_html__( 'wpDataTables ID', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Title', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Source type', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Readiness', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'What will not migrate', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Action', '404ops-data-tables' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$readiness = $row['readiness'];
			echo '<tr>';
			echo '<td>' . esc_html( (string) $row['id'] ) . '</td>';
			echo '<td>' . esc_html( '' !== $row['name'] ? $row['name'] : (string) $row['id'] ) . '</td>';
			echo '<td>' . esc_html( (string) $row['type'] ) . '</td>';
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
			}
			echo '</td>';
			echo '<td>';
			if ( $readiness['ok'] ) {
				printf(
					'<a class="button button-secondary" href="%s">%s</a>',
					esc_url( Menu::page_url( Menu::SLUG_IMPORT_WPDATA_TABLES, array( 'wdt_id' => (string) $row['id'] ) ) ),
					esc_html( $row['already_imported'] ? __( 'Preview re-import', '404ops-data-tables' ) : __( 'Dry run', '404ops-data-tables' ) )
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
	 * Whether the list holds at least one table the batch would attempt:
	 * readiness-ok AND not already imported here. A source of refusals and
	 * already-imported tables offers no batch button -- there is nothing it
	 * would honestly do.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 */
	private function has_attemptable_rows( array $rows ): bool {
		foreach ( $rows as $row ) {
			if ( ! empty( $row['readiness']['ok'] ) && empty( $row['already_imported'] ) ) {
				return true;
			}
		}

		return false;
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
			? __( 'Ready -- maps fully', '404ops-data-tables' )
			: __( 'Ready -- with named losses', '404ops-data-tables' );
	}

	private function render_dry_run( string $wdt_id ): void {
		try {
			$dry = $this->importer->dry_run( $wdt_id );
		} catch ( ImportException $e ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $e->getMessage() ) );
			$this->render_list();
			return;
		}

		$def = $dry['def'];

		echo '<div data-testid="csv-tables-wpdatatables-dry-run">';
		printf(
			'<h2>%s</h2>',
			esc_html(
				sprintf(
					/* translators: %s: table title. */
					__( 'Dry run: "%s"', '404ops-data-tables' ),
					'' !== $def['title'] ? $def['title'] : ( '#' . $def['id'] )
				)
			)
		);

		printf( '<p><a href="%s">%s</a></p>', esc_url( Menu::page_url( Menu::SLUG_IMPORT_WPDATA_TABLES ) ), esc_html__( 'Back to the table list', '404ops-data-tables' ) );

		if ( ! $dry['readiness']['ok'] ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $dry['readiness']['reason'] ) );
			echo '</div>';
			return;
		}

		if ( $dry['already_imported'] ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
				'info',
				esc_html(
					sprintf(
						/* translators: %s: name of the already-imported table. */
						__( 'This table was already imported as "%s". Running the import again will REPLACE that table\'s content (its columns must still match).', '404ops-data-tables' ),
						(string) $this->table_name( $dry['target_table_id'] )
					)
				)
			);
		}

		printf(
			'<h3>%s</h3>',
			esc_html__( 'What will be created', '404ops-data-tables' )
		);
		echo '<ul>';
		printf(
			'<li>%s</li>',
			esc_html(
				sprintf(
					/* translators: %s: the table name that will be created. */
					__( 'A new table named "%s".', '404ops-data-tables' ),
					'' !== trim( $def['title'] ) ? $def['title'] : sprintf( 'wpDataTables #%d', $def['id'] )
				)
			)
		);
		printf(
			'<li>%s</li>',
			esc_html(
				sprintf(
					/* translators: %d: number of columns. */
					__( '%d column(s), as mapped below.', '404ops-data-tables' ),
					count( $dry['columns'] ) - count( $dry['skipped'] )
				)
			)
		);
		printf(
			'<li>%s</li>',
			esc_html(
				sprintf(
					/* translators: %s: number of data rows, or "an unknown number of". */
					__( '%s row(s) of data.', '404ops-data-tables' ),
					null === $dry['row_count'] ? __( 'an unknown number of', '404ops-data-tables' ) : (string) (int) $dry['row_count']
				)
			)
		);
		echo '</ul>';

		printf(
			'<h3>%s</h3>',
			esc_html__( 'Column mapping', '404ops-data-tables' )
		);
		echo '<table class="widefat striped" data-testid="csv-tables-wpdatatables-column-map"><thead><tr>';
		echo '<th>' . esc_html__( 'Source column', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Source type', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Becomes', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Label here', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Visible', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Filter', '404ops-data-tables' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $dry['columns'] as $column ) {
			echo '<tr>';
			echo '<td>' . esc_html( (string) $column['source'] ) . '</td>';
			echo '<td><code>' . esc_html( (string) $column['source_type'] ) . '</code></td>';
			if ( $column['migrated'] ) {
				echo '<td>' . esc_html( ColumnType::label( (string) $column['target_type'] ) ) . '</td>';
				echo '<td>' . esc_html( (string) $column['label'] ) . '</td>';
				echo '<td>' . ( $column['visible'] ? esc_html__( 'Yes', '404ops-data-tables' ) : esc_html__( 'No (hidden there too)', '404ops-data-tables' ) ) . '</td>';
				echo '<td>' . ( $column['filter'] ? esc_html( (string) $column['filter_style'] ) : esc_html__( 'None (no filter there)', '404ops-data-tables' ) ) . '</td>';
			} else {
				echo '<td colspan="4"><strong>' . esc_html__( 'Skipped:', '404ops-data-tables' ) . '</strong> ' . esc_html( (string) $column['reason'] ) . '</td>';
			}
			echo '</tr>';
		}

		echo '</tbody></table>';

		printf(
			'<h3>%s</h3>',
			esc_html__( 'Settings that will be applied', '404ops-data-tables' )
		);
		echo '<ul>';
		echo '<li>' . esc_html(
			sprintf(
				/* translators: %d: page size. */
				__( 'Page size: %d rows per page.', '404ops-data-tables' ),
				(int) $dry['settings']['page_size']
			)
		) . '</li>';
		// The visitor length menu (dt#29), when their "Show N entries" was on.
		if ( ! empty( $dry['settings'][ \Ops404DataTables\Table\PageLength::SETTING ] ) ) {
			echo '<li>' . esc_html__( 'Rows-per-page menu for visitors: on, offering 1, 5, 10, 25, 50, 100 and All (as in wpDataTables).', '404ops-data-tables' ) . '</li>';
		}
		echo '<li>' . esc_html(
			$dry['settings']['global_search']
				? __( 'Search box: shown (it was shown there).', '404ops-data-tables' )
				: __( 'Search box: hidden (it was hidden there).', '404ops-data-tables' )
		) . '</li>';
		echo '<li>' . esc_html(
			$dry['sortable_all_false']
				? __( 'Sorting: off for every column (sorting was disabled there).', '404ops-data-tables' )
				: __( 'Sorting: on (unchanged).', '404ops-data-tables' )
		) . '</li>';
		echo '</ul>';

		if ( array() !== $dry['notes'] ) {
			printf(
				'<h3>%s</h3>',
				esc_html__( 'Notes on this table', '404ops-data-tables' )
			);
			echo '<ul>';
			foreach ( $dry['notes'] as $note ) {
				echo '<li>' . esc_html( $note ) . '</li>';
			}
			echo '</ul>';
		}

		if ( array() !== $dry['not_migrated'] ) {
			printf(
				'<h3>%s</h3>',
				esc_html__( 'What will NOT migrate from this table', '404ops-data-tables' )
			);
			echo '<ul>';
			foreach ( $dry['not_migrated'] as $feature => $reason ) {
				echo '<li><strong>' . esc_html( $feature ) . ':</strong> ' . esc_html( $reason ) . '</li>';
			}
			echo '</ul>';
		}

		echo '<form method="post" data-testid="csv-tables-wpdatatables-import-form">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="ops404_dt_wdt_action" value="import" />';
		printf( '<input type="hidden" name="wpdatatables_id" value="%d" />', (int) $def['id'] );
		submit_button( esc_html__( 'Import this table', '404ops-data-tables' ), 'primary', 'submit', false );
		echo '</form>';

		echo '<p class="description">' . esc_html__( 'Nothing has been written yet. Pressing Import creates the table above through the normal import path; the wpDataTables source is only ever read.', '404ops-data-tables' ) . '</p>';
		echo '</div>';
	}

	private function table_name( int $table_id ): string {
		$table = $this->tables_repo()->find( $table_id );

		return null !== $table ? $table->name() : '';
	}

	private function tables_repo(): \Ops404DataTables\Data\TableRepository {
		return new \Ops404DataTables\Data\TableRepository();
	}

	private function redirect_error( string $message ): void {
		$url = Menu::page_url( Menu::SLUG_IMPORT_WPDATA_TABLES, array( 'ops404_error' => rawurlencode( $message ) ) );

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}

	private function redirect_notice( string $message, int $imported_table_id = 0 ): void {
		$args = array( 'ops404_notice_text' => rawurlencode( $message ) );

		if ( $imported_table_id > 0 ) {
			$args['wdt_imported'] = $imported_table_id;
		}

		$url = Menu::page_url( Menu::SLUG_IMPORT_WPDATA_TABLES, $args );

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}
}
