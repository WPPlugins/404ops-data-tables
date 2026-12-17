<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Compat\VisualizerShim;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\VisualizerImporter;
use Ops404DataTables\Import\VisualizerMapper;
use Ops404DataTables\Import\VisualizerSource;
use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * "Import from Visualizer" (dt#28): detect -> list (type, library, rows x
 * columns, source) -> per-chart preview -> explicit import -> post-import
 * summary with rollback, plus the `[visualizer]` compatibility shim's
 * on/off switch.
 *
 * The Ninja Tables screen's PREVIEW-FIRST flow, shape for shape: nothing is
 * written until a preview -- column mapping, row count, settings, notes,
 * the named not-migrated list and, for a chart, the Pro add-on's chart
 * mapping -- has been shown and "Import" pressed on it; the import
 * recomputes every decision through the same methods. "Import all" is a
 * named deferral (docs/visualizer-migration.md): charts are imported one at
 * a time from their previews.
 *
 * Every mutating branch runs at `load-{$page_hook}`, capability-gated at
 * `Menu::CAPABILITY` and nonce-checked (`NONCE`), dispatched on an
 * allowlisted action. The preview is a GET render of read-only queries
 * behind the same capability check.
 *
 * @since 3.22.0
 */
final class VisualizerImportScreen {

	public const NONCE = 'ops404_dt_visualizer_import';

	private VisualizerImporter $importer;
	private VisualizerSource $source;
	private TableRepository $tables;

	public function __construct( VisualizerImporter $importer, VisualizerSource $source, ?TableRepository $tables = null ) {
		$this->importer = $importer;
		$this->source   = $source;
		$this->tables   = $tables ?? new TableRepository();
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'attach' ), 11 );
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ), 10 );
	}

	public function attach(): void {
		add_action( 'load-' . Menu::hook_for( Menu::SLUG_IMPORT_VISUALIZER ), array( $this, 'handle' ) );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_IMPORT_VISUALIZER === $slug ) {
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
		$action = isset( $_POST['ops404_dt_visualizer_action'] ) ? sanitize_key( wp_unslash( $_POST['ops404_dt_visualizer_action'] ) ) : '';

		switch ( $action ) {
			case 'import':
				$this->handle_import();
				return;
			case 'rollback':
				$this->handle_rollback();
				return;
			case 'shim':
				$this->handle_shim();
				return;
			default:
				return;
		}
	}

	private function handle_import(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$visualizer_id = isset( $_POST['visualizer_id'] ) ? (string) absint( wp_unslash( $_POST['visualizer_id'] ) ) : '0';

		if ( '0' === $visualizer_id ) {
			$this->redirect_error( __( 'No Visualizer chart was specified.', '404ops-data-tables' ) );
			return;
		}

		try {
			$result = $this->importer->import_one( $visualizer_id );
		} catch ( ImportException $e ) {
			$this->redirect_error( $e->getMessage() );
			return;
		}

		$table = $this->tables->find( $result['table_id'] );
		$name  = null !== $table ? $table->name() : '';

		$message = $result['created']
			? sprintf(
				/* translators: 1: rows imported, 2: table name. */
				__( 'Imported %1$d row(s) from Visualizer into the new table "%2$s". If anything looks wrong, roll the import back -- Visualizer was not touched.', '404ops-data-tables' ),
				$result['report']->rows(),
				$name
			)
			: sprintf(
				/* translators: 1: rows imported, 2: table name. */
				__( 'Re-imported %1$d row(s) into the already-imported table "%2$s". Its content was replaced; settings you changed here were kept.', '404ops-data-tables' ),
				$result['report']->rows(),
				$name
			);

		$message .= ' ' . self::chart_outcome( $result['chart'] );

		$this->redirect_notice( trim( $message ), (int) $result['table_id'] );
	}

	/**
	 * One sentence on what happened to the CHART, for the import notice.
	 *
	 * @param array<string,mixed>|null $chart The Pro add-on's answer, or null.
	 */
	public static function chart_outcome( ?array $chart ): string {
		if ( null === $chart ) {
			return '';
		}

		switch ( (string) ( $chart['status'] ?? '' ) ) {
			case 'created':
				return __( 'The chart was recreated in this plugin\'s chart system, unpublished: review and publish it from the table\'s Charts tab.', '404ops-data-tables' );
			case 'replaced':
				return __( 'The chart migrated before was updated in place.', '404ops-data-tables' );
			default:
				return sprintf(
					/* translators: %s: why the chart was not recreated. */
					__( 'The chart was not recreated: %s', '404ops-data-tables' ),
					(string) ( $chart['reason'] ?? '' )
				);
		}
	}

	private function handle_rollback(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$table_id = isset( $_POST['table_id'] ) ? absint( wp_unslash( $_POST['table_id'] ) ) : 0;

		if ( 0 === $table_id || ! $this->importer->rollback( $table_id ) ) {
			$this->redirect_error( __( 'That table could not be rolled back (it may already be gone, or it was not created by a Visualizer import).', '404ops-data-tables' ) );
			return;
		}

		$this->redirect_notice( __( 'Rolled back: the imported table (and any chart recreated on it) was deleted. Visualizer was never modified, so you can import again at any time.', '404ops-data-tables' ) );
	}

	private function handle_shim(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$on = isset( $_POST['visualizer_shim'] ) && '1' === sanitize_key( wp_unslash( $_POST['visualizer_shim'] ) );

		update_option( VisualizerShim::OPTION, $on ? '1' : '0', false );

		$this->redirect_notice(
			$on
				? __( 'The [visualizer] compatibility shortcode is ON. It takes effect only while Visualizer is deactivated, and renders only charts migrated here.', '404ops-data-tables' )
				: __( 'The [visualizer] compatibility shortcode is OFF.', '404ops-data-tables' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<div class="wrap o4o-wrap" data-testid="csv-tables-visualizer-import">';
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Import from Visualizer', '404ops-data-tables' ),
			__( 'Bring your Visualizer charts and tables in: each chart\'s data becomes a native, editable table here, and with the Pro add-on the chart itself is recreated where this plugin\'s chart system has the same chart type. Preview first: nothing is written until you have seen exactly what will be created. Visualizer itself is never modified.', '404ops-data-tables' )
		);

		Menu::page_nav( Menu::SLUG_IMPORT_VISUALIZER );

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
		$this->render_shim_toggle();

		if ( ! $this->source->is_available() ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'info', esc_html__( 'No Visualizer charts were found on this site (Visualizer may never have been installed, or has no charts outside its trash). There is nothing to import.', '404ops-data-tables' ) );
			echo '</div>';
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview render of one chart's mapping; changes no state.
		$preview_id = isset( $_GET['visualizer_id'] ) ? (string) absint( wp_unslash( $_GET['visualizer_id'] ) ) : '0';

		if ( '0' !== $preview_id ) {
			$this->render_preview( $preview_id );
			echo '</div>';
			return;
		}

		$this->render_limitations();
		$this->render_list();
		echo '</div>';
	}

	/**
	 * The shim's switch and its CURRENT effect, stated plainly: on/off, and
	 * whether Visualizer being active keeps it from registering.
	 */
	private function render_shim_toggle(): void {
		$enabled = VisualizerShim::is_enabled();

		echo '<div class="o4dt-visualizer-shim" data-testid="csv-tables-visualizer-shim">';
		printf( '<h2>%s</h2>', esc_html__( 'Keep [visualizer] shortcodes working', '404ops-data-tables' ) );
		echo '<p class="description">' . esc_html__( 'When this is on and Visualizer is deactivated, existing [visualizer id="…"] shortcodes keep rendering -- the migrated chart if it was recreated and published here, otherwise the migrated table. Charts that were not migrated render nothing for visitors. Off by default.', '404ops-data-tables' ) . '</p>';

		if ( $enabled && VisualizerShim::visualizer_is_active() ) {
			echo '<p data-testid="csv-tables-visualizer-shim-status">' . esc_html__( 'Status: on, but inactive -- Visualizer is still active and keeps handling its own shortcode. Deactivate Visualizer to switch over.', '404ops-data-tables' ) . '</p>';
		} elseif ( $enabled ) {
			echo '<p data-testid="csv-tables-visualizer-shim-status">' . esc_html__( 'Status: on -- [visualizer] shortcodes render migrated charts and tables.', '404ops-data-tables' ) . '</p>';
		} else {
			echo '<p data-testid="csv-tables-visualizer-shim-status">' . esc_html__( 'Status: off.', '404ops-data-tables' ) . '</p>';
		}

		echo '<form method="post" data-testid="csv-tables-visualizer-shim-form">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="ops404_dt_visualizer_action" value="shim" />';
		printf( '<input type="hidden" name="visualizer_shim" value="%s" />', $enabled ? '0' : '1' );
		submit_button( $enabled ? esc_html__( 'Turn the shortcode shim off', '404ops-data-tables' ) : esc_html__( 'Turn the shortcode shim on', '404ops-data-tables' ), 'secondary', 'submit', false );
		echo '</form>';
		echo '</div>';
	}

	private function render_limitations(): void {
		echo '<details class="o4dt-visualizer-limitations"><summary>' . esc_html__( 'What does not carry over from Visualizer', '404ops-data-tables' ) . '</summary><ul>';
		foreach ( VisualizerMapper::always_unmapped() as $feature => $reason ) {
			echo '<li><strong>' . esc_html( $feature ) . ':</strong> ' . esc_html( $reason ) . '</li>';
		}
		echo '</ul></details>';
	}

	/**
	 * The "last import" panel with its rollback form: only after an import
	 * redirected here, only for a table that still exists and still carries
	 * this importer's source tag.
	 */
	private function render_post_import_summary(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of the import PRG redirect target; the rollback form inside carries its own nonce.
		$imported = isset( $_GET['visualizer_imported'] ) ? absint( wp_unslash( $_GET['visualizer_imported'] ) ) : 0;

		if ( 0 === $imported ) {
			return;
		}

		$table = $this->tables->find( $imported );

		if ( null === $table || VisualizerImporter::SOURCE_TYPE !== $table->source_type() ) {
			return;
		}

		echo '<div class="o4dt-visualizer-post-import" data-testid="csv-tables-visualizer-post-import">';
		printf( '<h3>%s</h3>', esc_html__( 'Import complete', '404ops-data-tables' ) );
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: table name, 2: row count, 3: Visualizer chart id. */
					__( '"%1$s" now holds %2$d row(s) migrated from Visualizer chart #%3$s.', '404ops-data-tables' ),
					$table->name(),
					(int) $table->row_count(),
					$table->source_ref()
				)
			)
		);
		printf(
			'<p><a class="button button-secondary" data-testid="csv-tables-visualizer-open-imported" href="%s">%s</a></p>',
			esc_url( Menu::page_url( Menu::SLUG_EDIT, array( 'table_id' => $table->id() ) ) ),
			esc_html__( 'Open the imported table', '404ops-data-tables' )
		);

		echo '<form method="post" data-testid="csv-tables-visualizer-rollback">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="ops404_dt_visualizer_action" value="rollback" />';
		printf( '<input type="hidden" name="table_id" value="%d" />', (int) $table->id() );
		submit_button( esc_html__( 'Roll back (delete the imported table)', '404ops-data-tables' ), 'delete', 'submit', false );
		echo '</form>';
		echo '<p class="description">' . esc_html__( 'Rolling back deletes ONLY the table this import created, with any chart recreated on it. Visualizer is untouched and the chart can be imported again.', '404ops-data-tables' ) . '</p>';
		echo '</div>';
	}

	private function render_list(): void {
		$preview = $this->importer->preview();

		if ( $preview['truncated'] ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
				'warning',
				esc_html(
					sprintf(
						/* translators: %d: the listing bound. */
						__( 'This site has more than %d Visualizer charts; only the first ones are listed.', '404ops-data-tables' ),
						VisualizerSource::MAX_CHARTS
					)
				)
			);
		}

		echo '<table class="widefat striped" data-testid="csv-tables-visualizer-import-list"><thead><tr>';
		echo '<th>' . esc_html__( 'Visualizer ID', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Title', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Type', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Library', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Rows × columns', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Data source', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Readiness', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Action', '404ops-data-tables' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $preview['rows'] as $row ) {
			echo '<tr>';
			echo '<td>' . esc_html( (string) $row['id'] ) . '</td>';
			echo '<td>' . esc_html( (string) $row['title'] ) . '</td>';
			echo '<td>' . esc_html( (string) $row['type_label'] ) . '</td>';
			echo '<td>' . esc_html( (string) $row['library_label'] ) . '</td>';
			echo '<td>' . esc_html( sprintf( '%s × %s', number_format_i18n( (int) $row['rows'] ), number_format_i18n( (int) $row['columns'] ) ) ) . '</td>';
			echo '<td>' . esc_html(
				'' === $row['remote']
					? __( 'Stored in Visualizer', '404ops-data-tables' )
					: sprintf(
						/* translators: %s: the kind of remote source. */
						__( 'Snapshot of %s', '404ops-data-tables' ),
						(string) $row['remote']
					)
			) . '</td>';
			echo '<td>' . esc_html( $this->readiness_label( $row ) );
			if ( ! $row['readiness']['ok'] ) {
				echo '<br /><span class="description">' . esc_html( (string) $row['readiness']['reason'] ) . '</span>';
			}
			echo '</td>';
			echo '<td>';
			if ( $row['readiness']['ok'] ) {
				printf(
					'<a class="button button-secondary" data-testid="csv-tables-visualizer-preview-link" href="%s">%s</a>',
					esc_url( Menu::page_url( Menu::SLUG_IMPORT_VISUALIZER, array( 'visualizer_id' => (string) $row['id'] ) ) ),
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

		return 'table' === $row['kind']
			? __( 'Ready -- imports as a table', '404ops-data-tables' )
			: __( 'Ready -- preview to see the chart mapping', '404ops-data-tables' );
	}

	private function render_preview( string $visualizer_id ): void {
		try {
			$preview = $this->importer->preview_one( $visualizer_id );
		} catch ( ImportException $e ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $e->getMessage() ) );
			$this->render_list();
			return;
		}

		$def = $preview['def'];

		echo '<div data-testid="csv-tables-visualizer-preview">';
		printf(
			'<h2>%s</h2>',
			esc_html(
				sprintf(
					/* translators: %s: chart title. */
					__( 'Preview: "%s"', '404ops-data-tables' ),
					(string) $preview['title']
				)
			)
		);
		printf( '<p><a data-testid="csv-tables-visualizer-back" href="%s">%s</a></p>', esc_url( Menu::page_url( Menu::SLUG_IMPORT_VISUALIZER ) ), esc_html__( 'Back to the chart list', '404ops-data-tables' ) );

		if ( ! $preview['readiness']['ok'] ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( (string) $preview['readiness']['reason'] ) );
			echo '</div>';
			return;
		}

		if ( $preview['already_imported'] ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
				'info',
				esc_html(
					sprintf(
						/* translators: %s: name of the already-imported table. */
						__( 'This chart was already imported as "%s". Importing again will REPLACE that table\'s content (its columns must still match) and update the recreated chart in place; settings you changed on the table are kept.', '404ops-data-tables' ),
						(string) $preview['target_table_name']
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
					/* translators: 1: table name, 2: rows, 3: columns. */
					__( 'A table named "%1$s" with %2$d row(s) and %3$d column(s), in the order Visualizer stores them.', '404ops-data-tables' ),
					(string) $preview['title'],
					(int) $preview['row_count'],
					count( $preview['columns'] )
				)
			)
		);
		printf(
			'<li>%s</li>',
			esc_html(
				sprintf(
					/* translators: 1: chart type, 2: library. */
					__( 'Source: a Visualizer %1$s chart drawn with %2$s.', '404ops-data-tables' ),
					VisualizerMapper::type_label( (string) $def['type'] ),
					VisualizerMapper::library_label( (string) $def['library'] )
				)
			)
		);
		if ( isset( $preview['settings']['page_size'] ) ) {
			printf(
				'<li>%s</li>',
				esc_html(
					sprintf(
						/* translators: %d: page size. */
						__( 'Page size: %d rows per page (as in Visualizer).', '404ops-data-tables' ),
						(int) $preview['settings']['page_size']
					)
				)
			);
		}
		echo '</ul>';

		printf( '<h3>%s</h3>', esc_html__( 'Column mapping', '404ops-data-tables' ) );
		echo '<table class="widefat striped" data-testid="csv-tables-visualizer-column-map"><thead><tr>';
		echo '<th>' . esc_html__( 'Visualizer column', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Visualizer type', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Becomes', '404ops-data-tables' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $preview['columns'] as $column ) {
			echo '<tr>';
			echo '<td>' . esc_html( (string) $column['source'] ) . '</td>';
			echo '<td><code>' . esc_html( (string) $column['source_type'] ) . '</code></td>';
			echo '<td>' . esc_html( ColumnType::label( (string) $column['target_type'] ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		$this->render_chart_plan( $preview );

		if ( array() !== $preview['notes'] ) {
			printf( '<h3>%s</h3>', esc_html__( 'Notes', '404ops-data-tables' ) );
			echo '<ul>';
			foreach ( $preview['notes'] as $note ) {
				echo '<li>' . esc_html( $note ) . '</li>';
			}
			echo '</ul>';
		}

		$not_migrated = $preview['not_migrated'];
		if ( is_array( $preview['chart'] ) && is_array( $preview['chart']['not_migrated'] ?? null ) ) {
			$not_migrated = array_merge( $not_migrated, $preview['chart']['not_migrated'] );
		}
		if ( array() !== $not_migrated ) {
			printf( '<h3>%s</h3>', esc_html__( 'What will NOT migrate', '404ops-data-tables' ) );
			echo '<ul data-testid="csv-tables-visualizer-not-migrated">';
			foreach ( $not_migrated as $feature => $reason ) {
				echo '<li><strong>' . esc_html( (string) $feature ) . ':</strong> ' . esc_html( (string) $reason ) . '</li>';
			}
			echo '</ul>';
		}

		echo '<form method="post" data-testid="csv-tables-visualizer-import-form">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="ops404_dt_visualizer_action" value="import" />';
		printf( '<input type="hidden" name="visualizer_id" value="%d" />', (int) $def['id'] );
		submit_button( esc_html( $preview['already_imported'] ? __( 'Re-import', '404ops-data-tables' ) : __( 'Import', '404ops-data-tables' ) ), 'primary', 'submit', false );
		echo '</form>';

		echo '<p class="description">' . esc_html__( 'Nothing has been written yet. Visualizer is only ever read.', '404ops-data-tables' ) . '</p>';
		echo '</div>';
	}

	/**
	 * The chart half of the preview: a table stays a table; a chart is
	 * either mapped by the Pro add-on (family, notes), refused by it (the
	 * reason), or -- with no add-on answering -- named as needing it.
	 *
	 * @param array<string,mixed> $preview
	 */
	private function render_chart_plan( array $preview ): void {
		printf( '<h3>%s</h3>', esc_html__( 'Chart', '404ops-data-tables' ) );
		echo '<div data-testid="csv-tables-visualizer-chart-plan">';

		if ( 'table' === $preview['def']['kind'] ) {
			echo '<p>' . esc_html__( 'This is a table in Visualizer; it imports as a plain table, with no chart.', '404ops-data-tables' ) . '</p>';
		} elseif ( null === $preview['chart'] ) {
			echo '<p>' . esc_html__( 'Recreating the chart needs the Pro add-on\'s chart system. The chart\'s data imports as a table either way, and the chart can be added once the add-on is active (re-import the chart).', '404ops-data-tables' ) . '</p>';
		} elseif ( empty( $preview['chart']['ok'] ) ) {
			echo '<p>' . esc_html( (string) ( $preview['chart']['reason'] ?? '' ) ) . '</p>';
		} else {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: this plugin's chart family. */
					__( 'The chart will be recreated as a "%s" chart on the imported table, unpublished until you publish it.', '404ops-data-tables' ),
					(string) $preview['chart']['family']
				)
			) . '</p>';
			if ( ! empty( $preview['chart']['notes'] ) && is_array( $preview['chart']['notes'] ) ) {
				echo '<ul>';
				foreach ( $preview['chart']['notes'] as $note ) {
					echo '<li>' . esc_html( (string) $note ) . '</li>';
				}
				echo '</ul>';
			}
		}

		echo '</div>';
	}

	private function redirect_error( string $message ): void {
		$url = Menu::page_url( Menu::SLUG_IMPORT_VISUALIZER, array( 'ops404_error' => rawurlencode( $message ) ) );

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}

	private function redirect_notice( string $message, int $imported_table_id = 0 ): void {
		$args = array( 'ops404_notice_text' => rawurlencode( $message ) );

		if ( $imported_table_id > 0 ) {
			$args['visualizer_imported'] = $imported_table_id;
		}

		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_IMPORT_VISUALIZER, $args ) ) ) {
			exit;
		}
	}
}
