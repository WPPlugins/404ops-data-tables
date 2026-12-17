<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\TablePressImporter;
use Ops404DataTables\Import\TablePressMapper;
use Ops404DataTables\Import\TablePressSource;

defined( 'ABSPATH' ) || exit;

/**
 * "Import from TablePress": detect -> preview -> import, one table (or all of
 * them, batched) at a time.
 *
 * Every mutating branch runs at `load-{$page_hook}`, matching
 * `ImportScreen`/`TableActions`'s own established fix for the
 * `wp_safe_redirect()`-after-headers-sent hazard those classes' docblocks
 * describe -- never inside a render callback.
 *
 * "Import all" is a PRG loop, not one long request: `handle()` processes at
 * most `TablePressImporter::DEFAULT_BATCH_SIZE` tables per POST (via
 * `TablePressImporter::step()`) and stores what is left in
 * `self::STATE_OPTION`, so a site with many TablePress tables never needs one
 * request to import all of them -- the same reason
 * `Ops404Events\Import\TecImporter::step()` exists, adapted to a
 * single-phase job.
 *
 * @since 0.1.0
 */
final class TablePressImportScreen {

	public const NONCE        = 'ops404_dt_tp_import';
	public const STATE_OPTION = 'ops404_data_tables_tablepress_migration_state';

	private TablePressImporter $importer;
	private TablePressSource $source;

	public function __construct( TablePressImporter $importer, TablePressSource $source ) {
		$this->importer = $importer;
		$this->source   = $source;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'attach' ), 11 );
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ), 10 );
	}

	public function attach(): void {
		add_action( 'load-' . Menu::hook_for( Menu::SLUG_IMPORT_TABLEPRESS ), array( $this, 'handle' ) );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_IMPORT_TABLEPRESS === $slug ) {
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
		$action = isset( $_POST['ops404_dt_tp_action'] ) ? sanitize_key( wp_unslash( $_POST['ops404_dt_tp_action'] ) ) : '';

		switch ( $action ) {
			case 'import_one':
				$this->handle_import_one();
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

	private function handle_import_one(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$tp_id = isset( $_POST['tablepress_id'] ) ? sanitize_text_field( wp_unslash( $_POST['tablepress_id'] ) ) : '';

		if ( '' === $tp_id ) {
			$this->redirect_error( __( 'No TablePress table was specified.', '404ops-data-tables' ) );
			return;
		}

		try {
			$result = $this->importer->import_one( $tp_id );
		} catch ( ImportException $e ) {
			$this->redirect_error( $e->getMessage() );
			return;
		}

		$message = $result['created']
			? sprintf(
				/* translators: 1: rows imported. */
				__( 'Imported %1$d row(s) into a new table.', '404ops-data-tables' ),
				$result['report']->rows()
			)
			: sprintf(
				/* translators: 1: rows imported. */
				__( 'Re-synced %1$d row(s) into the already-imported table.', '404ops-data-tables' ),
				$result['report']->rows()
			);

		$this->redirect_notice( $message );
	}

	private function handle_import_all_start(): void {
		$ids = $this->source->table_ids()['ids'];

		if ( array() === $ids ) {
			$this->redirect_notice( __( 'There are no TablePress tables to import.', '404ops-data-tables' ) );
			return;
		}

		update_option(
			self::STATE_OPTION,
			array(
				'pending' => $ids,
				'total'   => count( $ids ),
				'errors'  => array(),
			),
			false
		);

		$this->run_step();
	}

	private function handle_import_all_continue(): void {
		if ( ! is_array( self::state() ) ) {
			$this->redirect_notice( __( 'There is no import in progress.', '404ops-data-tables' ) );
			return;
		}

		$this->run_step();
	}

	private function run_step(): void {
		$state = self::state();

		if ( null === $state ) {
			$this->redirect_notice( __( 'There is no import in progress.', '404ops-data-tables' ) );
			return;
		}

		$outcome = $this->importer->step( $state['pending'], TablePressImporter::DEFAULT_BATCH_SIZE );

		$state['pending'] = $outcome['remaining'];
		$state['errors']  = array_merge( $state['errors'], $outcome['errors'] );

		if ( array() === $state['pending'] ) {
			delete_option( self::STATE_OPTION );

			$this->redirect_notice(
				sprintf(
					/* translators: 1: number of tables processed, 2: number of errors. */
					__( 'Import complete: processed %1$d table(s), %2$d error(s).', '404ops-data-tables' ),
					(int) $state['total'],
					count( $state['errors'] )
				)
			);
			return;
		}

		update_option( self::STATE_OPTION, $state, false );

		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_IMPORT_TABLEPRESS ) ) ) {
			exit;
		}
	}

	/**
	 * @return array{pending:string[],total:int,errors:array<string,string>}|null
	 */
	public static function state(): ?array {
		$state = get_option( self::STATE_OPTION );

		if ( ! is_array( $state ) || ! isset( $state['pending'], $state['total'], $state['errors'] ) ) {
			return null;
		}

		return array(
			'pending' => array_map( 'strval', (array) $state['pending'] ),
			'total'   => (int) $state['total'],
			'errors'  => (array) $state['errors'],
		);
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<div class="wrap o4o-wrap" data-testid="csv-tables-tablepress-import">';
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Import from TablePress', '404ops-data-tables' ),
			__( 'Bring your existing TablePress tables in as native, editable tables here. TablePress itself is never modified -- run both plugins side by side, verify the result, and deactivate TablePress only when you are ready.', '404ops-data-tables' )
		);

		Menu::page_nav( Menu::SLUG_IMPORT_TABLEPRESS );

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

		if ( ! $this->source->is_available() ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'info', esc_html__( 'No TablePress tables were found on this site (TablePress may never have been installed, or has no tables).', '404ops-data-tables' ) );
			echo '</div>';
			return;
		}

		$this->render_limitations();

		$state = self::state();

		if ( null !== $state ) {
			$this->render_progress( $state );
			echo '</div>';
			return;
		}

		$this->render_preview();
		echo '</div>';
	}

	private function render_limitations(): void {
		echo '<details class="o4dt-tp-limitations"><summary>' . esc_html__( 'What does not carry over from TablePress', '404ops-data-tables' ) . '</summary><ul>';
		foreach ( TablePressMapper::always_unmapped() as $option => $reason ) {
			echo '<li><strong>' . esc_html( $option ) . ':</strong> ' . esc_html( $reason ) . '</li>';
		}
		echo '</ul></details>';
	}

	/**
	 * @param array{pending:string[],total:int,errors:array<string,string>} $state
	 */
	private function render_progress( array $state ): void {
		$remaining = count( $state['pending'] );
		$done      = max( 0, $state['total'] - $remaining );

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

		echo '<form method="post" data-testid="csv-tables-tablepress-import-continue">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="ops404_dt_tp_action" value="import_all_continue" />';
		submit_button( esc_html__( 'Continue import', '404ops-data-tables' ), 'primary', 'submit', false );
		echo '</form>';
	}

	private function render_preview(): void {
		$rows = $this->importer->preview();

		if ( array() === $rows ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'info', esc_html__( 'No TablePress tables were found.', '404ops-data-tables' ) );
			return;
		}

		echo '<form method="post" data-testid="csv-tables-tablepress-import-all">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="ops404_dt_tp_action" value="import_all_start" />';
		submit_button( esc_html__( 'Import all', '404ops-data-tables' ), 'primary', 'submit', false );
		echo '</form>';

		echo '<table class="widefat striped" data-testid="csv-tables-tablepress-import-list"><thead><tr>';
		echo '<th>' . esc_html__( 'TablePress ID', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Name', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Rows', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Columns', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Notes', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Action', '404ops-data-tables' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			echo '<tr>';
			echo '<td>' . esc_html( (string) $row['id'] ) . '</td>';
			echo '<td>' . esc_html( '' !== $row['name'] ? $row['name'] : (string) $row['id'] ) . '</td>';
			echo '<td>' . esc_html( (string) $row['rows'] ) . '</td>';
			echo '<td>' . esc_html( (string) $row['columns'] ) . '</td>';
			echo '<td>' . esc_html( $this->status_label( $row ) ) . '</td>';
			echo '<td>';
			if ( array() !== $row['notes'] ) {
				echo '<ul>';
				foreach ( $row['notes'] as $note ) {
					echo '<li>' . esc_html( $note ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</td>';
			echo '<td>';
			if ( ! $row['corrupted'] ) {
				$label = $row['already_imported'] ? __( 'Re-sync', '404ops-data-tables' ) : __( 'Import', '404ops-data-tables' );
				echo '<form method="post">';
				wp_nonce_field( self::NONCE );
				echo '<input type="hidden" name="ops404_dt_tp_action" value="import_one" />';
				echo '<input type="hidden" name="tablepress_id" value="' . esc_attr( (string) $row['id'] ) . '" />';
				submit_button( esc_html( $label ), 'secondary', 'submit', false );
				echo '</form>';
			}
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function status_label( array $row ): string {
		if ( $row['corrupted'] ) {
			return __( 'Corrupted -- cannot import', '404ops-data-tables' );
		}

		if ( $row['already_imported'] ) {
			return sprintf(
				/* translators: %s: name of the already-imported table. */
				__( 'Imported as "%s"', '404ops-data-tables' ),
				(string) $row['target_table_name']
			);
		}

		return __( 'Not yet imported', '404ops-data-tables' );
	}

	private function redirect_error( string $message ): void {
		$url = Menu::page_url( Menu::SLUG_IMPORT_TABLEPRESS, array( 'ops404_error' => rawurlencode( $message ) ) );

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}

	private function redirect_notice( string $message ): void {
		$url = Menu::page_url( Menu::SLUG_IMPORT_TABLEPRESS, array( 'ops404_notice_text' => rawurlencode( $message ) ) );

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}
}
