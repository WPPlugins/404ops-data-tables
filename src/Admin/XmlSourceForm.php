<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Sync\XmlSourceService;

defined( 'ABSPATH' ) || exit;

/**
 * The XML import form on the Add New screen (dt#18, P02).
 *
 * It rides the SAME screen and the SAME patterns as the CSV/JSON forms: the
 * POST runs at `load-{$page_hook}` and redirects (PRG), never in a render
 * callback; render hooks onto `ops404_data_tables_import_source_forms`, the
 * seam ImportScreen already fires for additional source forms.
 *
 * The one XML-specific control is the record element path: which repeating
 * element becomes the rows. Left blank, the reader auto-detects it when the
 * root's children all share one name and fails with the element names when
 * they do not -- a guess between <title>, <item> and <updated> is how an
 * import silently imports the wrong things.
 *
 * @since 2.6.0
 */
final class XmlSourceForm {

	public const NONCE = 'ops404_dt_xml_import';

	private XmlSourceService $service;

	/**
	 * dt#29: "Start from a template" (`StartFromTemplate`). Optional, so
	 * every existing one-argument construction keeps working; null offers
	 * no select and applies nothing.
	 */
	private ?StartFromTemplate $start;

	public function __construct( XmlSourceService $service, ?StartFromTemplate $start = null ) {
		$this->service = $service;
		$this->start   = $start;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'attach' ), 11 );
		add_action( 'ops404_data_tables_import_source_forms', array( $this, 'render_form' ) );
	}

	/**
	 * `Menu::hook_for( Menu::SLUG_NEW )`, NOT a reconstructed hook string --
	 * see ImportScreen::attach()'s docblock for the real WordPress hook
	 * resolution this has to match.
	 */
	public function attach(): void {
		add_action( 'load-' . Menu::hook_for( Menu::SLUG_NEW ), array( $this, 'handle' ) );
	}

	public function handle(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			return;
		}

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), 403 );
		}

		// Route FIRST, prove the nonce second. Every source form on this
		// screen binds the SAME load- hook, so a POST from any ONE of them
		// visits every handler in registration order: this handler acts only
		// when its own file field is the one present, and a foreign
		// submission -- the CSV form's, the content form's -- falls through
		// untouched. Proving `xml_nonce` BEFORE this routing died on exactly
		// those foreign POSTs with "The link you followed has expired" (the
		// content form's first e2e run died right here): a named nonce check
		// must never run for a request that is not this form's. The proof
		// below still runs before anything is read or handled.
		if ( ! isset( $_FILES['ops404_dt_xml_file'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; this form's nonce is proven by check_admin_referer() immediately below, before any field is read.
			return;
		}

		// A NAMED nonce field: every form on this screen emits the default
		// `_wpnonce`, PHP keeps only the LAST one, and a page-wide last-wins
		// value signed for a different action made this check die with
		// "The link you followed has expired". The JSON controller solved the
		// identical collision with `json_nonce`.
		check_admin_referer( self::NONCE, 'xml_nonce' );

		require_once ABSPATH . 'wp-admin/includes/file.php';

		// The extension, not finfo's MIME guess, is the gate here. Text-XML
		// magic detection varies by libmagic build (the same bytes answer
		// `text/xml`, `application/xml` or `text/plain` across hosts), and a
		// mismatch makes wp_handle_upload() refuse files that are perfectly
		// usable data -- the exact import this form exists for. The file is
		// never executed and never served: it is read as data by the bounded
		// parser below and deleted at BOTH exits, and only a genuine .xml
		// (checked here, then by the parser itself) reaches either.
		$upload = wp_handle_upload(
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wp_handle_upload() performs its own sanitization of the file name and path.
			$_FILES['ops404_dt_xml_file'],
			array(
				'test_form' => false,
				'test_type' => false,
			)
		);

		if ( isset( $upload['error'] ) || ( isset( $upload['ext'] ) && 'xml' !== $upload['ext'] ) ) {
			$this->redirect_error( __( 'The XML file could not be uploaded. It must be a plain .xml file of at most 512 KiB.', '404ops-data-tables' ) );

			return;
		}

		$path = (string) $upload['file'];
		$name = isset( $_FILES['ops404_dt_xml_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['ops404_dt_xml_file']['name'] ) ) : 'upload';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() ran above; the record path is validated by XmlReader::validate_path() before any use.
		$record = isset( $_POST['ops404_dt_xml_record'] ) ? sanitize_text_field( wp_unslash( $_POST['ops404_dt_xml_record'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above; an empty name falls back to the registration's label downstream.
		$table_name = isset( $_POST['ops404_dt_xml_name'] ) ? sanitize_text_field( wp_unslash( $_POST['ops404_dt_xml_name'] ) ) : '';

		try {
			$result = $this->service->create_from_upload(
				$path,
				$name,
				$record,
				trim( $table_name ) !== '' ? $table_name : pathinfo( $name, PATHINFO_FILENAME )
			);
		} catch ( ImportException $e ) {
			wp_delete_file( $path );
			$this->redirect_error( $e->getMessage() );

			return;
		}

		wp_delete_file( $path );

		// Conditional exit -- see ImportScreen::redirect_error()'s docblock:
		// identical header-timing hazard, same fix.
		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_EDIT, null === $this->start ? ImportScreen::redirect_args_for( $result ) : $this->start->args_after_import( $result ) ) ) ) {
			exit;
		}
	}

	public function render_form(): void {
		echo '<hr class="o4o-rule" />';
		echo '<h2>' . esc_html__( 'Or import XML', '404ops-data-tables' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Each chosen record element becomes a row. Its attributes (as “@name” columns) and its child elements become the columns, with types detected the same way as a CSV import. A private copy of the file is kept so the table can be refreshed from the tables list.', '404ops-data-tables' ) . '</p>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect message, not a state-changing request.
		$error = isset( $_GET['ops404_xml_error'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_xml_error'] ) ) : '';
		if ( '' !== $error ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $error ), 'csv-tables-xml-error' );
		}

		echo '<form method="post" enctype="multipart/form-data" data-testid="csv-tables-xml-form">';
		// TWO nonce fields, and both are load-bearing. ImportScreen::handle()
		// binds the SAME load- hook and runs FIRST, and its check_admin_referer
		// is unconditional -- it reads the DEFAULT `_wpnonce` before its own
		// file/url routing decides the POST is not its business, so a POST
		// carrying only this form's named nonce died there with "The link you
		// followed has expired". The first field satisfies that guard (same
		// action the CSV form signs); the second is this form's own ID-scoped
		// proof, named because `_wpnonce` is last-wins across forms.
		wp_nonce_field( ImportScreen::NONCE );
		wp_nonce_field( self::NONCE, 'xml_nonce' );

		echo '<p><label for="ops404-dt-xml-file">' . esc_html__( 'Choose an XML file', '404ops-data-tables' ) . '</label><br />';
		echo '<input type="file" id="ops404-dt-xml-file" name="ops404_dt_xml_file" accept=".xml" required data-testid="csv-tables-xml-file" /></p>';

		echo '<p><label for="ops404-dt-xml-record">' . esc_html__( 'Record element', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-xml-record" class="regular-text" name="ops404_dt_xml_record" placeholder="%s" data-testid="csv-tables-xml-record" />',
			esc_attr__( 'e.g. item or channel/item — leave blank to auto-detect', '404ops-data-tables' )
		);
		echo '<br /><span class="description">' . esc_html__( 'Element names separated by slashes, starting under the root. If the root has one kind of child, leaving this blank uses it.', '404ops-data-tables' ) . '</span></p>';

		echo '<p><label for="ops404-dt-xml-name">' . esc_html__( 'Table name (optional)', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-xml-name" class="regular-text" name="ops404_dt_xml_name" placeholder="%s" data-testid="csv-tables-xml-name" /></p>',
			esc_attr__( 'Taken from the file name if you leave this blank', '404ops-data-tables' )
		);

		if ( null !== $this->start ) {
			$this->start->render( 'ops404-dt-xml-template', 'csv-tables-xml-template' );
		}
		submit_button( esc_html__( 'Import XML', '404ops-data-tables' ), 'secondary', 'ops404_dt_xml_submit', false, array( 'data-testid' => 'csv-tables-xml-submit' ) );
		echo '</form>';
	}

	private function redirect_error( string $message ): void {
		$url = Menu::page_url(
			Menu::SLUG_NEW,
			array( 'ops404_xml_error' => rawurlencode( $message ) )
		);

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}
}
