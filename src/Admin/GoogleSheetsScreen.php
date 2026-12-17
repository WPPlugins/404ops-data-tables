<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Sheets\CredentialsStore;
use Ops404DataTables\Sheets\SheetsException;
use Ops404DataTables\Sheets\SheetsSourceService;
use Ops404DataTables\Sheets\TokenClient;

defined( 'ABSPATH' ) || exit;

/**
 * "Google Sheets" (dt#20 P02): store the site's service-account
 * credentials, prove them with a connection test, and import a private
 * spreadsheet as a snapshot table you can refresh from the tables list.
 *
 * THE AUTH MODEL, AND WHAT IT DELIBERATELY IS NOT. A private sheet is
 * read with a GOOGLE SERVICE ACCOUNT the admin creates in Google Cloud
 * Console and shares the spreadsheet with: the server-side architecture
 * for unattended reads. There is no OAuth user-consent flow here on
 * purpose -- a browser round-trip per admin cannot serve a refresh nobody
 * is watching, and this plugin's refreshes run while nobody is watching.
 * Writing back to the sheet is not a deferred feature but a refused one:
 * the credential's scope is `spreadsheets.readonly`, so no future code
 * path can write through it.
 *
 * CREDENTIALS ARE WRITE-ONLY HERE, STRUCTURALLY, exactly as the Database
 * connections screen does for MySQL passwords: the screen renders
 * `describe()` -- email, project, stored-at -- a type with no key field,
 * so there is no code path that could render the key back. The paste box
 * always starts empty; a saved account is replaced only by pasting a new
 * one, and the Test button proves the stored account against Google's
 * live token endpoint.
 *
 * Every mutating branch runs at `load-{$page_hook}` and is
 * capability-gated at `Menu::CAPABILITY` with its own nonce, exactly like
 * `DbConnectorScreen`, for the same redirect-safety reason.
 *
 * @since 2.9.0
 */
final class GoogleSheetsScreen {

	public const NONCE = 'ops404_dt_sheets';

	private CredentialsStore $credentials;
	private SheetsSourceService $service;

	/**
	 * $tokens exists for tests (a client with a stubbed transport); the
	 * screen's own default builds the real one.
	 */
	private ?TokenClient $tokens;

	/** dt#29: "Start from a template" (`StartFromTemplate`); null offers no select. */
	private ?StartFromTemplate $start;

	public function __construct( SheetsSourceService $service, ?CredentialsStore $credentials = null, ?TokenClient $tokens = null, ?StartFromTemplate $start = null ) {
		$this->service     = $service;
		$this->credentials = $credentials ?? new CredentialsStore();
		$this->tokens      = $tokens;
		$this->start       = $start;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'attach' ), 11 );
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ), 10 );
	}

	public function attach(): void {
		add_action( 'load-' . Menu::hook_for( Menu::SLUG_GOOGLE_SHEETS ), array( $this, 'handle' ) );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_GOOGLE_SHEETS === $slug ) {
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
		$action = isset( $_POST['ops404_dt_sheets_action'] ) ? sanitize_key( wp_unslash( $_POST['ops404_dt_sheets_action'] ) ) : '';

		switch ( $action ) {
			case 'save_credentials':
				$this->handle_save_credentials();
				return;
			case 'test_connection':
				$this->handle_test_connection();
				return;
			case 'delete_credentials':
				$this->handle_delete_credentials();
				return;
			case 'import_sheet':
				$this->handle_import();
				return;
			default:
				return;
		}
	}

	private function handle_save_credentials(): void {
		// The key file is taken as RAW text (no sanitize_text_field: JSON
		// legitimately contains quotes, backslashes and newlines, and
		// mangling one makes a good key unstorable -- the exact reasoning
		// DbConnectorScreen applies to passwords). It is sealed before
		// storage and never echoed anywhere.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in handle() before dispatch; raw by design, see the comment above (sanitizing would corrupt a valid key file).
		$json = isset( $_POST['ops404_dt_sheets_json'] ) && is_string( $_POST['ops404_dt_sheets_json'] ) ? wp_unslash( $_POST['ops404_dt_sheets_json'] ) : '';

		try {
			$account = $this->credentials->save( $json );
		} catch ( SheetsException $error ) {
			$this->log_failure( 'save', $error );
			$this->redirect_error( $error->getMessage() );
			return;
		}

		$this->redirect_notice(
			sprintf(
				/* translators: %s: the service account's email address. */
				__( 'Service account %s stored. Share each spreadsheet with that address, then run Test connection.', '404ops-data-tables' ),
				$account->client_email()
			)
		);
	}

	private function handle_test_connection(): void {
		try {
			$account = $this->credentials->reveal();
			$this->tokens_for_test()->fresh_token( $account );
		} catch ( SheetsException $error ) {
			$this->log_failure( 'test', $error );
			$this->redirect_error( $error->getMessage() );
			return;
		}

		$this->redirect_notice(
			sprintf(
				/* translators: %s: the service account's email address. */
				__( 'Connection OK: Google accepted the service account %s and issued a token. That account can now read any spreadsheet shared with its address.', '404ops-data-tables' ),
				$account->client_email()
			)
		);
	}

	private function handle_delete_credentials(): void {
		$this->credentials->delete();

		$this->redirect_notice(
			__( 'Service account credentials deleted. Tables imported from Google Sheets keep their rows; they cannot be refreshed until credentials are stored again.', '404ops-data-tables' )
		);
	}

	private function handle_import(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$id = isset( $_POST['ops404_dt_sheet_id'] ) && is_string( $_POST['ops404_dt_sheet_id'] ) ? sanitize_text_field( wp_unslash( $_POST['ops404_dt_sheet_id'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$range = isset( $_POST['ops404_dt_sheet_range'] ) && is_string( $_POST['ops404_dt_sheet_range'] ) ? sanitize_text_field( wp_unslash( $_POST['ops404_dt_sheet_range'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$header = isset( $_POST['ops404_dt_sheet_header'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST['ops404_dt_sheet_header'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before dispatch.
		$name = isset( $_POST['ops404_dt_sheet_name'] ) && is_string( $_POST['ops404_dt_sheet_name'] ) ? sanitize_text_field( wp_unslash( $_POST['ops404_dt_sheet_name'] ) ) : '';

		try {
			$result = $this->service->create( $id, $range, $header, $name );
		} catch ( SheetsException $error ) {
			$this->log_failure( 'import', $error );
			$this->redirect_error( $error->getMessage() );
			return;
		} catch ( ImportException $error ) {
			$this->redirect_error( $error->getMessage() );
			return;
		}

		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_EDIT, null === $this->start ? ImportScreen::redirect_args_for( $result ) : $this->start->args_after_import( $result ) ) ) ) {
			exit;
		}
	}

	private function tokens_for_test(): TokenClient {
		return $this->tokens ?? new TokenClient();
	}

	/**
	 * The connector's failure log: kind + message, never credential
	 * material (SheetsException messages are credential-free by
	 * construction).
	 */
	private function log_failure( string $stage, SheetsException $error ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the sheets source's one failure log; the detail has to go somewhere, and the log is the only channel that can hold it.
		error_log( sprintf( '404ops Data Tables: Google Sheets %s failed (%s): %s', $stage, $error->kind(), wp_strip_all_tags( $error->getMessage() ) ) );
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<div class="wrap o4o-wrap" data-testid="csv-tables-sheets-screen">';
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Google Sheets', '404ops-data-tables' ),
			__( 'Import a private Google Spreadsheet with a service account: store the account\'s key once, share the spreadsheet with its address, and import any tab as a table you can refresh from the tables list. Sheets are only ever read.', '404ops-data-tables' )
		);

		Menu::page_nav( Menu::SLUG_GOOGLE_SHEETS );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect message, not a state-changing request.
		$error = isset( $_GET['ops404_sheets_error'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_sheets_error'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect message, not a state-changing request.
		$notice = isset( $_GET['ops404_sheets_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_sheets_notice'] ) ) : '';

		if ( '' !== $error ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $error ) );
		}

		if ( '' !== $notice ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'success', esc_html( $notice ) );
		}

		$this->render_credentials();
		$this->render_import_form();

		echo '</div>';
	}

	private function render_credentials(): void {
		$stored = $this->credentials->describe();

		echo '<h2>' . esc_html__( 'Service account', '404ops-data-tables' ) . '</h2>';
		echo '<div data-testid="csv-tables-sheets-credentials">';

		if ( null !== $stored ) {
			echo '<table class="widefat striped" style="max-width:640px"><tbody>';
			echo '<tr><th scope="row">' . esc_html__( 'Account', '404ops-data-tables' ) . '</th><td><code>' . esc_html( $stored['email'] ) . '</code></td></tr>';
			if ( '' !== $stored['project_id'] ) {
				echo '<tr><th scope="row">' . esc_html__( 'Project', '404ops-data-tables' ) . '</th><td>' . esc_html( $stored['project_id'] ) . '</td></tr>';
			}
			echo '<tr><th scope="row">' . esc_html__( 'Stored', '404ops-data-tables' ) . '</th><td>' . esc_html( $stored['saved_at'] ) . ' (UTC)</td></tr>';
			echo '</tbody></table>';

			echo '<p class="description">' . esc_html__( 'The key itself is stored encrypted and never shown again -- not to admins either. To replace it, paste a new key file below; the stored one is overwritten.', '404ops-data-tables' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'No service account is stored yet. In Google Cloud Console: create a service account, open its KEYS tab, add a key of type JSON, and paste the downloaded file below.', '404ops-data-tables' ) . '</p>';
		}

		echo '<form method="post">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="ops404_dt_sheets_action" value="save_credentials" />';
		echo '<p><label for="ops404-dt-sheets-json">' . esc_html__( 'Service account JSON key file', '404ops-data-tables' ) . '</label><br />';
		echo '<textarea id="ops404-dt-sheets-json" name="ops404_dt_sheets_json" rows="6" class="large-text code" data-testid="csv-tables-sheets-json" autocomplete="off" spellcheck="false"></textarea></p>';
		echo '<p class="description">' . esc_html__( 'Paste the whole file, from the opening { to the closing }. It is stored encrypted and never rendered back.', '404ops-data-tables' ) . '</p>';
		submit_button( __( 'Store service account', '404ops-data-tables' ), 'secondary', 'submit', false, array( 'data-testid' => 'csv-tables-sheets-save' ) );
		echo '</form>';

		if ( null !== $stored ) {
			echo '<div class="o4dt-sheets-inline-actions">';
			echo '<form method="post" class="o4dt-dbc-inline-action">';
			wp_nonce_field( self::NONCE );
			echo '<input type="hidden" name="ops404_dt_sheets_action" value="test_connection" />';
			submit_button( __( 'Test connection', '404ops-data-tables' ), 'secondary', 'submit', false, array( 'data-testid' => 'csv-tables-sheets-test' ) );
			echo '</form> ';
			echo '<form method="post" class="o4dt-dbc-inline-action">';
			wp_nonce_field( self::NONCE );
			echo '<input type="hidden" name="ops404_dt_sheets_action" value="delete_credentials" />';
			submit_button( __( 'Delete credentials', '404ops-data-tables' ), 'delete', 'submit', false, array( 'data-testid' => 'csv-tables-sheets-delete' ) );
			echo '</form>';
			echo '</div>';
		}

		echo '</div>';
	}

	private function render_import_form(): void {
		$stored = $this->credentials->describe();

		echo '<hr class="o4o-rule" />';
		echo '<h2>' . esc_html__( 'Import a spreadsheet', '404ops-data-tables' ) . '</h2>';

		if ( null === $stored ) {
			echo '<p class="description">' . esc_html__( 'Store a service account above first: a spreadsheet cannot be read without one.', '404ops-data-tables' ) . '</p>';
			return;
		}

		echo '<p class="description">' . sprintf(
			/* translators: %s: the service account's email address. */
			esc_html__( 'Share the spreadsheet (Viewer access is enough) with %s, then import it here. The sheet\'s values are copied in as they are displayed; the sheet is never modified.', '404ops-data-tables' ),
			'<code>' . esc_html( $stored['email'] ) . '</code>'
		) . '</p>';

		echo '<form method="post" data-testid="csv-tables-sheets-import-form">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="ops404_dt_sheets_action" value="import_sheet" />';

		echo '<p><label for="ops404-dt-sheet-id">' . esc_html__( 'Spreadsheet ID', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-sheet-id" class="large-text code" name="ops404_dt_sheet_id" placeholder="%s" required data-testid="csv-tables-sheets-id" /></p>',
			esc_attr__( 'The long string in the sheet URL between /d/ and /edit', '404ops-data-tables' )
		);

		echo '<p><label for="ops404-dt-sheet-range">' . esc_html__( 'Tab or range (optional)', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-sheet-range" class="regular-text code" name="ops404_dt_sheet_range" placeholder="%s" data-testid="csv-tables-sheets-range" /></p>',
			esc_attr__( 'e.g. Sheet1, or Sheet1!A1:Z99 — blank means the first tab', '404ops-data-tables' )
		);
		echo '<p class="description">' . esc_html__( 'A tab name reads the whole tab; an A1 range reads exactly that span. Leave blank to read the spreadsheet\'s first tab.', '404ops-data-tables' ) . '</p>';

		echo '<p><label for="ops404-dt-sheet-header"><input type="hidden" name="ops404_dt_sheet_header" value="0" /><input type="checkbox" id="ops404-dt-sheet-header" name="ops404_dt_sheet_header" value="1" checked data-testid="csv-tables-sheets-header" /> ';
		echo esc_html__( 'First row is headers', '404ops-data-tables' ) . '</label> ';
		echo '<span class="description">' . esc_html__( 'Untick it if the data starts on row 1 with no label row.', '404ops-data-tables' ) . '</span></p>';

		echo '<p><label for="ops404-dt-sheet-name">' . esc_html__( 'Table name (optional)', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-sheet-name" class="regular-text" name="ops404_dt_sheet_name" placeholder="%s" data-testid="csv-tables-sheets-name" /></p>',
			esc_attr__( 'Google Sheet', '404ops-data-tables' )
		);

		if ( null !== $this->start ) {
			$this->start->render( 'ops404-dt-sheet-template', 'csv-tables-sheets-template' );
		}

		submit_button( esc_html__( 'Import sheet', '404ops-data-tables' ), 'primary', 'submit', false, array( 'data-testid' => 'csv-tables-sheets-import' ) );
		echo '</form>';

		echo '<p class="description">' . esc_html__( 'Limits: the fetched values are capped at 10 MB, 50,000 rows and 100 columns per import — the same bounds as the JSON source. Formulas arrive as their computed, displayed values.', '404ops-data-tables' ) . '</p>';
	}

	/**
	 * @param array<string, string> $args
	 */
	private function redirect_error( string $message, array $args = array() ): void {
		$url = Menu::page_url( Menu::SLUG_GOOGLE_SHEETS, array_merge( $args, array( 'ops404_sheets_error' => rawurlencode( $message ) ) ) );

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}

	/**
	 * @param array<string, string> $args
	 */
	private function redirect_notice( string $message, array $args = array() ): void {
		$url = Menu::page_url( Menu::SLUG_GOOGLE_SHEETS, array_merge( $args, array( 'ops404_sheets_notice' => rawurlencode( $message ) ) ) );

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}
}
