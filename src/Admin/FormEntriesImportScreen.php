<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\FormEntries\FormEntriesImporter;
use Ops404DataTables\FormEntries\Registry;
use Ops404DataTables\Import\ImportException;

defined( 'ABSPATH' ) || exit;

/**
 * "Import from forms": every registered `FormEntriesAdapter` source, its
 * forms, and the import/re-sync walk into native tables (dt#22, P11).
 *
 * The same screen shape `TablePressImportScreen` established, generalized
 * over the registry: one section per source, one row per form, per-form
 * Import (or Re-sync, once imported) buttons, and every mutating branch at
 * `load-{$page_hook}` -- the screen's own established fix for the
 * redirect-after-headers hazard -- never inside a render callback.
 *
 * THE EMPTY STATE IS THE PRODUCT on a site with no form plugin: the built-in
 * source registers always, so an empty store renders this screen with its
 * "no form sources available yet" guidance -- what the capture hook is, the
 * one line that feeds it, and the filter that plugs other sources in --
 * rather than a broken section or a vanished nav entry. The section only
 * goes fully quiet when the registry itself is empty (a filter removed every
 * adapter), which is its own honest line, never a silent blank.
 *
 * @since 2.8.0
 */
final class FormEntriesImportScreen {

	public const NONCE = 'ops404_dt_forms_import';

	private FormEntriesImporter $importer;
	private Registry $registry;

	public function __construct( FormEntriesImporter $importer, Registry $registry ) {
		$this->importer = $importer;
		$this->registry = $registry;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'attach' ), 11 );
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ), 10 );
	}

	public function attach(): void {
		add_action( 'load-' . Menu::hook_for( Menu::SLUG_IMPORT_FORMS ), array( $this, 'handle' ) );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_IMPORT_FORMS === $slug ) {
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
		$action = isset( $_POST['ops404_dt_forms_action'] ) ? sanitize_key( wp_unslash( $_POST['ops404_dt_forms_action'] ) ) : '';

		if ( 'import_form' === $action ) {
			$this->handle_import();
			return;
		}

		if ( 'refresh_form' === $action ) {
			$this->handle_refresh();
		}
	}

	private function handle_import(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$adapter_id = isset( $_POST['form_source'] ) ? sanitize_key( wp_unslash( $_POST['form_source'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$form_id = isset( $_POST['form_id'] ) ? sanitize_text_field( wp_unslash( $_POST['form_id'] ) ) : '';

		if ( '' === $adapter_id || '' === $form_id ) {
			$this->redirect_error( __( 'No form source and form were specified.', '404ops-data-tables' ) );
			return;
		}

		try {
			$result = $this->importer->import_form( $adapter_id, $form_id );
		} catch ( ImportException $e ) {
			$this->redirect_error( $e->getMessage() );
			return;
		}

		$message = $result['created']
			? sprintf(
				/* translators: 1: rows imported. */
				__( 'Imported %1$d row(s) into a new table.', '404ops-data-tables' ),
				$result['rows']
			)
			: sprintf(
				/* translators: 1: rows re-synced. */
				__( 'Re-synced %1$d row(s) into the already-imported table.', '404ops-data-tables' ),
				$result['rows']
			);

		$this->redirect_notice( $message . self::children_sentence( $result['children'] ) );
	}

	/**
	 * What became of the form's repeating groups (dt#29): each is a child
	 * table sharing the parent's Entry ID; only the first is linked into the
	 * parent's detail drawer (a table has one child link), and the message
	 * says so rather than leaving the rest unexplained.
	 *
	 * @param list<array{table_id:int,label:string,rows:int,created:bool,linked:bool}> $children
	 */
	private static function children_sentence( array $children ): string {
		if ( array() === $children ) {
			return '';
		}

		$parts = array();
		foreach ( $children as $child ) {
			$parts[] = sprintf(
				/* translators: 1: repeating group label, 2: item count, 3: "linked" note. */
				__( '"%1$s" (%2$d item(s))%3$s', '404ops-data-tables' ),
				$child['label'],
				$child['rows'],
				$child['linked'] ? __( ', shown in each entry\'s detail', '404ops-data-tables' ) : __( ', its own table', '404ops-data-tables' )
			);
		}

		return ' ' . sprintf(
			/* translators: %s: comma-separated repeating groups. */
			__( 'Repeating groups became linked child tables sharing the Entry ID column: %s.', '404ops-data-tables' ),
			implode( '; ', $parts )
		);
	}

	private function handle_refresh(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$table_id = isset( $_POST['table_id'] ) ? absint( wp_unslash( $_POST['table_id'] ) ) : 0;

		if ( $table_id < 1 ) {
			$this->redirect_error( __( 'No table was specified.', '404ops-data-tables' ) );
			return;
		}

		try {
			$result = $this->importer->refresh( $table_id );
		} catch ( ImportException $e ) {
			$this->redirect_error( $e->getMessage() );
			return;
		}

		$this->redirect_notice(
			sprintf(
				/* translators: 1: rows refreshed. */
				__( 'Refreshed the table from its form source: %1$d row(s).', '404ops-data-tables' ),
				$result['rows']
			) . self::children_sentence( $result['children'] )
		);
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<div class="wrap o4o-wrap" data-testid="csv-tables-form-entries-import">';
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Import from forms', '404ops-data-tables' ),
			__( 'Bring form entries in as native, sortable tables. Every source here is read-only -- entries are copied into your own table and the form plugin is never modified.', '404ops-data-tables' )
		);

		Menu::page_nav( Menu::SLUG_IMPORT_FORMS );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect message, not a state-changing request.
		$error = isset( $_GET['ops404_error'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_error'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect message, not a state-changing request.
		$notice = isset( $_GET['ops404_notice_text'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_notice_text'] ) ) : '';

		if ( '' !== $error ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $error ), 'csv-tables-form-entries-notice' );
		}

		if ( '' !== $notice ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'success', esc_html( $notice ), 'csv-tables-form-entries-notice' );
		}

		$rows = $this->importer->preview();

		if ( array() === $rows ) {
			$this->render_empty_state();
			echo '</div>';
			return;
		}

		$this->render_forms( $rows );
		echo '</div>';
	}

	/**
	 * The "no form sources available" state: the registry has adapters but
	 * none offered a single form. Tells the admin exactly how the first form
	 * arrives -- the capture hook one-liner -- and how other sources plug
	 * in. (A registry with zero adapters -- a filter removed everything --
	 * renders the same honest line, naming the filter instead.)
	 */
	private function render_empty_state(): void {
		echo '<div data-testid="csv-tables-form-entries-empty">';

		if ( array() === $this->registry->all() ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
				'info',
				esc_html__( 'No form sources are registered. Plug an adapter into the ops404_dt_form_entry_sources filter to add one.', '404ops-data-tables' )
			);
			echo '</div>';
			return;
		}

		\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
			'info',
			esc_html__( 'No form sources are available yet. Connect a form with one line -- capture its submissions through the ops404_dt_form_entry action -- and its entries will appear here.', '404ops-data-tables' )
		);

		echo '<h2>' . esc_html__( 'Feed the built-in entries store from any form plugin', '404ops-data-tables' ) . '</h2>';
		echo '<p>';
		echo esc_html__( 'In your form plugin\'s submission hook (Gravity Forms\' gform_after_submission, Formidable\'s frm_after_create_entry, Forminator\'s forminator_form_after_save_entry, or your own handler):', '404ops-data-tables' );
		echo '</p>';
		echo '<p><code>do_action( \'ops404_dt_form_entry\', $form_id, $fields_array );</code></p>';
		echo '<p>';
		echo esc_html__( '$form_id is a short, stable name for the form and $fields_array maps each field\'s label to its submitted value. Other sources -- Gravity Forms installs, and anything else -- register through the ops404_dt_form_entry_sources filter.', '404ops-data-tables' );
		echo '</p>';

		echo '</div>';
	}

	/**
	 * @param array<int,array{adapter:string,adapter_label:string,id:string,title:string,entries:int,columns:int,truncated_forms:bool,already_imported:bool,target_table_id:int,target_table_name:string}> $rows
	 */
	private function render_forms( array $rows ): void {
		$per_adapter = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $per_adapter[ $row['adapter'] ] ) ) {
				$per_adapter[ $row['adapter'] ] = array(
					'label' => $row['adapter_label'],
					'forms' => array(),
				);
			}
			$per_adapter[ $row['adapter'] ]['forms'][] = $row;
		}

		foreach ( $per_adapter as $adapter_id => $section ) {
			$test_id = 'csv-tables-form-entries-list-' . $adapter_id;

			echo '<h2>' . esc_html( (string) $section['label'] ) . '</h2>';
			printf(
				'<table class="widefat striped" data-testid="%s"><thead><tr>',
				esc_attr( $test_id )
			);
			echo '<th>' . esc_html__( 'Form', '404ops-data-tables' ) . '</th>';
			echo '<th>' . esc_html__( 'Form ID', '404ops-data-tables' ) . '</th>';
			echo '<th>' . esc_html__( 'Entries', '404ops-data-tables' ) . '</th>';
			echo '<th>' . esc_html__( 'Columns', '404ops-data-tables' ) . '</th>';
			echo '<th>' . esc_html__( 'Status', '404ops-data-tables' ) . '</th>';
			echo '<th>' . esc_html__( 'Action', '404ops-data-tables' ) . '</th>';
			echo '</tr></thead><tbody>';

			foreach ( $section['forms'] as $row ) {
				echo '<tr>';
				echo '<td>' . esc_html( $row['title'] ) . '</td>';
				echo '<td>' . esc_html( $row['id'] ) . '</td>';
				echo '<td>' . esc_html( $row['entries'] >= 0 ? (string) $row['entries'] : '--' ) . '</td>';
				echo '<td>' . esc_html( (string) $row['columns'] ) . '</td>';
				echo '<td>' . esc_html( $this->status_label( $row ) ) . '</td>';
				echo '<td>';
				$label = $row['already_imported'] ? __( 'Re-sync', '404ops-data-tables' ) : __( 'Import', '404ops-data-tables' );
				echo '<form method="post" data-testid="csv-tables-form-entries-import-form">';
				wp_nonce_field( self::NONCE );
				echo '<input type="hidden" name="ops404_dt_forms_action" value="import_form" />';
				echo '<input type="hidden" name="form_source" value="' . esc_attr( $row['adapter'] ) . '" />';
				echo '<input type="hidden" name="form_id" value="' . esc_attr( $row['id'] ) . '" />';
				submit_button( esc_html( $label ), 'secondary', 'submit', false );
				echo '</form>';
				echo '</td>';
				echo '</tr>';
			}

			echo '</tbody></table>';
		}

		// The refresh walk, reachable from the same screen: one button per
		// already-imported form table. A form whose source vanished or whose
		// fields changed fails through handle_refresh()'s named-error PRG
		// redirect, table untouched.
		$imported = array_filter(
			$rows,
			static fn( array $row ): bool => $row['already_imported']
		);

		if ( array() === $imported ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Refresh imported form tables', '404ops-data-tables' ) . '</h2>';
		echo '<table class="widefat striped" data-testid="csv-tables-form-entries-refresh-list"><thead><tr>';
		echo '<th>' . esc_html__( 'Table', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Source', '404ops-data-tables' ) . '</th>';
		echo '<th>' . esc_html__( 'Action', '404ops-data-tables' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $imported as $row ) {
			echo '<tr>';
			echo '<td>' . esc_html( $row['target_table_name'] ) . '</td>';
			echo '<td>' . esc_html( $row['adapter_label'] . ' — ' . $row['title'] ) . '</td>';
			echo '<td>';
			echo '<form method="post" data-testid="csv-tables-form-entries-refresh-form">';
			wp_nonce_field( self::NONCE );
			echo '<input type="hidden" name="ops404_dt_forms_action" value="refresh_form" />';
			echo '<input type="hidden" name="table_id" value="' . esc_attr( (string) $row['target_table_id'] ) . '" />';
			submit_button( esc_html__( 'Refresh', '404ops-data-tables' ), 'secondary', 'submit', false );
			echo '</form>';
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * @param array{already_imported:bool,target_table_name:string} $row
	 */
	private function status_label( array $row ): string {
		if ( $row['already_imported'] ) {
			return sprintf(
				/* translators: %s: name of the already-imported table. */
				__( 'Imported as "%s"', '404ops-data-tables' ),
				$row['target_table_name']
			);
		}

		return __( 'Not yet imported', '404ops-data-tables' );
	}

	private function redirect_error( string $message ): void {
		$url = Menu::page_url( Menu::SLUG_IMPORT_FORMS, array( 'ops404_error' => rawurlencode( $message ) ) );

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}

	private function redirect_notice( string $message ): void {
		$url = Menu::page_url( Menu::SLUG_IMPORT_FORMS, array( 'ops404_notice_text' => rawurlencode( $message ) ) );

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}
}
