<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Data\TemplateApplier;
use Ops404DataTables\Import\CsvReader;
use Ops404DataTables\Import\HeaderDetector;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\OdsReader;
use Ops404DataTables\Import\XlsReader;
use Ops404DataTables\Import\XlsxReader;
use Ops404DataTables\Sync\FileSourceService;
use Ops404DataTables\Sync\RemoteSource;
use Ops404DataTables\Sync\Sources;

defined( 'ABSPATH' ) || exit;

/**
 * The Add New / Import screen.
 *
 * The upload runs at `load-{$page_hook}` and redirects (PRG) to the new table's
 * editor. It never mutates in render().
 *
 * The "First row is headers" checkbox is PRE-CHECKED from
 * `Import\HeaderDetector` and the user's explicit choice wins -- that is the
 * consumer that keeps `HeaderDetector` from being a component nothing reaches
 * and the checkbox from being a dead control.
 *
 * @since 0.1.0
 */
final class ImportScreen {

	public const NONCE = 'ops404_dt_import';

	private const SNIFF_BYTES = 65536;

	private Importer $importer;
	private ?FileSourceService $files;
	private ?TemplateApplier $templates;

	/**
	 * $tables is part of the pinned constructor signature (task-6-brief.md)
	 * and Plugin::boot() constructs this class with it, but nothing in this
	 * class's current scope reads it: create_from_rows() takes its own
	 * TableRepository via Importer's constructor instead. Deviation from the
	 * brief's reference body (documented in task-6-report.md): storing it as
	 * an unread property is a PHPStan level 8 error ("never read, only
	 * written"), so it is accepted and intentionally discarded here rather
	 * than assigned -- matching this codebase's own precedent for a
	 * pinned-but-currently-unused parameter (Import\Importer::build_columns()'s
	 * $date_order). task-13-brief.md's own Step 0 (Plugin::boot() at that
	 * later stage) still constructs this class with the identical two-arg
	 * call, so the signature is a plan-wide contract, not a one-task
	 * artifact -- narrower to silence here than to fork the signature.
	 *
	 * dt#18 (P02) adds an OPTIONAL third parameter: the file source service
	 * that retains an upload's bytes in the private store so the new table
	 * can be refreshed from the tables list. Optional so every existing
	 * two-arg caller keeps working unchanged; null builds the service from
	 * this class's own importer on first import.
	 *
	 * dt#17 (P01) adds an OPTIONAL fourth parameter for the same reason: the
	 * template applier behind "Start from a template". Null means the select
	 * is simply not offered and no template is ever applied, so every
	 * existing caller and test keeps working unchanged.
	 */
	// @phpstan-ignore-next-line constructor.unusedParameter (see the docblock above)
	public function __construct( Importer $importer, TableRepository $tables, ?FileSourceService $files = null, ?TemplateApplier $templates = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $tables is part of the pinned constructor signature; see the docblock above.
		$this->importer  = $importer;
		$this->files     = $files;
		$this->templates = $templates;
	}

	private function file_service(): FileSourceService {
		if ( null === $this->files ) {
			$this->files = new FileSourceService( $this->importer );
		}

		return $this->files;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'attach' ), 11 );
		// Deviation from task-6-brief.md's reference body (documented in
		// task-6-report.md): the pinned register() attached only the
		// load-{$hook} POST handler below, with nothing listening on
		// ops404_data_tables_render_screen for SLUG_NEW -- so Menu::render_new()
		// would fire the action and nothing would answer it, painting an empty
		// <div>. Same shape as the TablesListScreen gap this task also closes;
		// task-13-brief.md independently documents this exact one and supplies
		// the maybe_render() pattern used here, so it stays consistent with
		// what T13 already expects to find in place.
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ), 10 );
	}

	public function attach(): void {
		// Menu::hook_for( Menu::SLUG_NEW ), NOT a reconstructed
		// 'Menu::SLUG_page_Menu::SLUG_NEW' string -- see that method's
		// docblock. The reconstructed form was this exact hook, and it is
		// WRONG: WordPress keys a submenu's hook prefix off sanitize_title()
		// of the top-level menu's TITLE ("Data Tables" -> "data-tables"), not
		// Menu::SLUG ("404ops-data-tables"), so 'load-{that string}' never
		// fired on a real install -- the CSV import path, this plugin's
		// primary onboarding flow, silently did nothing (see task-7-report.md).
		add_action( 'load-' . Menu::hook_for( Menu::SLUG_NEW ), array( $this, 'handle' ) );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_NEW === $slug ) {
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

		// The URL route is checked FIRST and returns, so a submission with a
		// URL never falls through to the file branch. The two are separate
		// forms on this screen, but a hand-made POST can carry both, and
		// importing the file while quietly storing the URL as the source
		// would produce a table whose contents and whose source disagree from
		// the first minute.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- check_admin_referer() ran immediately above; this is only an emptiness check to route between the URL and file branches, and handle_url() re-reads and sanitizes the same field with esc_url_raw() before using it.
		if ( isset( $_POST['ops404_dt_url'] ) && '' !== trim( (string) wp_unslash( $_POST['ops404_dt_url'] ) ) ) {
			$this->handle_url();

			return;
		}

		if ( ! isset( $_FILES['ops404_dt_file'] ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';

		$upload = wp_handle_upload(
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wp_handle_upload() performs its own validation, including the mimes allowlist below.
			$_FILES['ops404_dt_file'],
			array(
				'test_form' => false,
				'mimes'     => array(
					'csv'  => 'text/csv',
					'txt'  => 'text/plain',
					'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
					// dt#23 (P12): the legacy siblings join the same allowlist.
					'xls'  => 'application/vnd.ms-excel',
					'ods'  => 'application/vnd.oasis.opendocument.spreadsheet',
				),
			)
		);

		if ( isset( $upload['error'] ) ) {
			$this->redirect_error( __( 'That file could not be uploaded.', '404ops-data-tables' ) );

			return;
		}

		$path = (string) $upload['file'];
		$name = isset( $_FILES['ops404_dt_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['ops404_dt_file']['name'] ) ) : 'upload';

		// Deleted explicitly at BOTH exits, never in a finally: `exit` does not
		// run a pending finally block (`php -r 'try { exit; } finally { echo
		// "x"; }'` prints nothing). An earlier version relied on one, so on a
		// real request -- where wp_safe_redirect() returns true and this method
		// always exits -- the cleanup was dead code, and wp_handle_upload()
		// leaves the raw spreadsheet in the PUBLIC wp-content/uploads/YYYY/MM/
		// tree, not a scratch path. Every import published its own source file.
		//
		// dt#18 (P02): the import itself now ALSO keeps a private, content-
		// addressed copy through FileSourceService (the wp_handle_upload file
		// is still deleted below -- retention is the store's own copy, never
		// this one), so the table records a refreshable source descriptor
		// instead of a filename nothing can re-open.
		try {
			$result = $this->file_service()->create_for_upload(
				$path,
				$name,
				$this->resolve_header_choice( $path, $name ),
				pathinfo( $name, PATHINFO_FILENAME )
			);
		} catch ( ImportException $e ) {
			wp_delete_file( $path );
			$this->redirect_error( $e->getMessage() );

			return;
		}

		wp_delete_file( $path );

		// Conditional exit -- see redirect_error()'s docblock below and
		// TableActions::redirect()'s (task-6-report.md): identical
		// header-timing hazard, same fix.
		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_EDIT, $this->args_after_import( $result ) ) ) ) {
			exit;
		}
	}

	/**
	 * The redirect args for a finished import, INCLUDING the optional "Start
	 * from a template" (dt#17 / P01).
	 *
	 * The template is applied by the SAME `Data\TemplateApplier::apply()` the
	 * editor's "Apply template" POST runs, after `create_from_rows()` has
	 * returned the new table's id -- there is no separate create-from-template
	 * path, so the two entry points cannot disagree about what a template
	 * does. The import itself has already succeeded and is never undone by a
	 * template that will not apply: the table exists, and the redirect says
	 * what the template did (or could not do).
	 *
	 * NAMED LIMIT: `imported_with_issues` outranks the template's notice. Both
	 * travel in the one `ops404_notice` arg, and a table whose ROWS were not
	 * all stored is the graver fact; the template's own outcome is still
	 * stored on the table and visible in it. (An import with issues AND a
	 * template that failed to apply shows only the first.)
	 *
	 * Public so the decision is provable without a real upload -- `handle()`
	 * cannot be driven with one (see `redirect_args_for()`).
	 *
	 * @param array{table_id:int,report:\Ops404DataTables\Import\Report} $result
	 * @return array<string,int|string>
	 */
	public function args_after_import( array $result ): array {
		// dt#29: the decision now lives in StartFromTemplate, shared with
		// every other source form on this screen; handle() has already run
		// check_admin_referer() (and tests call this directly).
		return $this->start_from()->args_after_import( $result );
	}

	/** The shared "Start from a template" step (dt#29); a null applier offers and applies nothing. */
	public function start_from(): StartFromTemplate {
		return new StartFromTemplate( $this->templates );
	}

	/**
	 * Deviation from task-6-brief.md's reference body: `handle()` computed
	 * `$result['report']` and then discarded it -- only `table_id` survived
	 * the redirect. A row that fell outside the header's own column count
	 * (`Importer::write_row()`'s two branches), or one whose `$wpdb->insert()`
	 * itself failed (`Importer::report_write_failures()`), landed the user on
	 * the editor with no indication anything was ever wrong: the table
	 * simply looked clean because nothing said otherwise. This is the same
	 * `Notices::ARG` outcome-code channel `TableActions` and
	 * `TableEditorSaveHandler` already redirect through -- see `Notices`'s
	 * own docblock -- rather than a parallel one.
	 *
	 * A pure function of `create_from_rows()`'s own return shape, extracted
	 * for the same reason `resolve_header_choice()` is its own method rather
	 * than inline in `handle()`: `handle()` itself cannot be driven from
	 * PHPUnit with a real uploaded file (see this class's own note on that,
	 * further down), so the outcome-code DECISION has to live somewhere a
	 * test can reach it directly.
	 *
	 * @param array{table_id:int,report:\Ops404DataTables\Import\Report} $result
	 * @return array<string,int|string>
	 */
	public static function redirect_args_for( array $result ): array {
		if ( $result['report']->error_count() > 0 ) {
			return array(
				'table'      => $result['table_id'],
				Notices::ARG => 'imported_with_issues',
			);
		}

		return array( 'table' => $result['table_id'] );
	}

	/**
	 * The checkbox's DEFAULT state for a CSV/TXT sample already in memory.
	 */
	/**
	 * Imports from an https CSV link, and remembers the link.
	 *
	 * The difference that matters is not the fetch, it is the last two
	 * arguments to `create_from_rows()`: the table is stored with
	 * `source_type = 'url'` and the URL as its `source_ref`, which is what
	 * makes it re-readable later. A file import stores a filename that can
	 * never be opened again, so it is a one-off by construction; this is the
	 * only route that produces a table a schedule can actually run.
	 *
	 * No `first_row_is_header` sniff. `create_from_rows()` is given `true`
	 * because a published CSV export -- which is what this route is for --
	 * effectively always carries a header row, and the alternative is
	 * fetching the whole file twice: once to sample and once to import.
	 * Getting it wrong is visible immediately and one click to fix on the
	 * Columns tab; doubling every import's bandwidth is neither.
	 */
	private function handle_url(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- handle() has already run check_admin_referer() and its own isset( $_POST['ops404_dt_url'] ) check before calling this method; the value is sanitized right here via esc_url_raw(), phpcs just cannot see the intervening trim()/cast in that chain.
		$url = esc_url_raw( trim( (string) wp_unslash( $_POST['ops404_dt_url'] ) ) );

		if ( ! RemoteSource::is_allowed( $url ) ) {
			$this->redirect_error(
				__( 'That URL cannot be fetched. It must be a public http:// or https:// address — WordPress blocks addresses on your own private network to stop a scheduled fetch being used to reach things it should not.', '404ops-data-tables' )
			);

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		$name = isset( $_POST['ops404_dt_url_name'] ) ? sanitize_text_field( wp_unslash( $_POST['ops404_dt_url_name'] ) ) : '';
		$name = '' === $name ? self::name_from_url( $url ) : $name;

		try {
			$result = $this->importer->create_from_rows(
				RemoteSource::rows( $url ),
				$name,
				Sources::URL,
				$url,
				true
			);
		} catch ( ImportException $e ) {
			$this->redirect_error( $e->getMessage() );

			return;
		}

		// Conditional exit -- see redirect_error()'s docblock below.
		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_EDIT, $this->args_after_import( $result ) ) ) ) {
			exit;
		}
	}

	/**
	 * A table name from a URL's own filename, for the common case where the
	 * admin pastes a link and does not name it.
	 *
	 * Falls back to a generic name rather than to the host: a table called
	 * "docs.google.com" tells its owner nothing, and several sheets from the
	 * same host would all end up called the same thing.
	 */
	public static function name_from_url( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$base = pathinfo( $path, PATHINFO_FILENAME );

		// Separators to spaces first: "export_2026-01" is a usable name,
		// "/" or "" is not.
		$base = trim( str_replace( array( '-', '_', '+' ), ' ', (string) $base ) );

		return '' === $base ? __( 'Imported table', '404ops-data-tables' ) : $base;
	}

	public function detect_header( string $sample ): bool {
		$reader = CsvReader::autodetect( $sample );
		$rows   = array();

		foreach ( $reader->rows_from_string( $sample ) as $row ) {
			$rows[] = $row;
			if ( count( $rows ) >= 2 ) {
				break;
			}
		}

		if ( array() === $rows ) {
			return false;
		}

		return HeaderDetector::looks_like_header( $rows[0], $rows[1] ?? array() );
	}

	/**
	 * Detection supplies the default for a CSV/TXT sample; an explicit
	 * submission overrides it.
	 */
	public function header_choice( string $sample ): bool {
		if ( isset( $_POST['first_row_is_header'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller (handle()) has already run check_admin_referer().
			return '1' === sanitize_text_field( wp_unslash( $_POST['first_row_is_header'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller (handle()) has already run check_admin_referer().
		}

		return $this->detect_header( $sample );
	}

	/**
	 * The header default for an UPLOADED FILE, honouring an explicit user
	 * override first.
	 *
	 * Deviation from task-6-brief.md's reference body (documented in
	 * task-6-report.md, per BRIEF-AUDIT.md's own "Correctness" finding): the
	 * pinned handle() sampled the first SNIFF_BYTES of the raw upload and ran
	 * detect_header() over it UNCONDITIONALLY, including for .xlsx uploads --
	 * CSV-sniffing a ZIP container's binary, which is meaningless noise, not
	 * a header. detect_header()/header_choice() themselves stay exactly as
	 * pinned (their own tests sample CSV text directly and must keep doing
	 * that); this method is the dispatch point that decides which detector a
	 * given upload actually needs, by extension, exactly like reader_for()
	 * already does for the import itself.
	 */
	public function resolve_header_choice( string $path, string $name ): bool {
		$ext = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );

		if ( 'csv' === $ext || 'txt' === $ext ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- $path is a local uploaded-file path (from wp_handle_upload()), not a remote URL; wp_remote_get() does not apply.
			return $this->header_choice( (string) file_get_contents( $path, false, null, 0, self::SNIFF_BYTES ) );
		}

		if ( isset( $_POST['first_row_is_header'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller (handle()) has already run check_admin_referer().
			return '1' === sanitize_text_field( wp_unslash( $_POST['first_row_is_header'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller (handle()) has already run check_admin_referer().
		}

		$rows = array();

		try {
			foreach ( self::reader_for( $path, $name ) as $row ) {
				$rows[] = $row;
				if ( count( $rows ) >= 2 ) {
					break;
				}
			}
		} catch ( ImportException ) {
			return false;
		}

		return array() !== $rows && HeaderDetector::looks_like_header( $rows[0], $rows[1] ?? array() );
	}

	/**
	 * @return \Generator<int,string[]>
	 * @throws ImportException On an unsupported extension.
	 */
	public static function reader_for( string $path, string $original_name ): \Generator {
		$ext = strtolower( (string) pathinfo( $original_name, PATHINFO_EXTENSION ) );

		if ( 'xlsx' === $ext ) {
			if ( ! XlsxReader::is_supported() ) {
				throw new ImportException(
					esc_html__( 'Excel import needs the PHP zip and xml extensions, which are not enabled on this server. CSV import still works.', '404ops-data-tables' )
				);
			}

			yield from ( new XlsxReader() )->rows( $path );

			return;
		}

		if ( 'ods' === $ext ) {
			if ( ! OdsReader::is_supported() ) {
				throw new ImportException(
					esc_html__( 'OpenDocument import needs the PHP zip and xml extensions, which are not enabled on this server. CSV import still works.', '404ops-data-tables' )
				);
			}

			yield from ( new OdsReader() )->rows( $path );

			return;
		}

		if ( 'xls' === $ext ) {
			// No optional extensions are involved for legacy .xls (BIFF 8).
			yield from ( new XlsReader() )->rows( $path );

			return;
		}

		if ( 'csv' !== $ext && 'txt' !== $ext ) {
			throw new ImportException(
				esc_html__( 'Only .csv, .txt, .xlsx, .xls and .ods files can be imported.', '404ops-data-tables' )
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- $path is a local uploaded-file path (from wp_handle_upload()), not a remote URL; wp_remote_get() does not apply.
		$sample = (string) file_get_contents( $path, false, null, 0, self::SNIFF_BYTES );

		yield from CsvReader::autodetect( $sample )->rows( $path );
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<div class="wrap o4o-wrap">';
		// Deviation from task-6-brief.md's reference body (documented in
		// task-6-report.md, per BRIEF-AUDIT.md's own "Correctness" finding):
		// the pinned body passed esc_html__()-escaped strings here, but
		// Ops404\DataTables\Vendor\Ops404\Ui\Render::header() escapes internally (esc_html() on both
		// params -- vendor/404ops/ui-kit/src/Render.php), so pre-escaping
		// double-encodes. Harmless for this screen's static ASCII copy, but
		// wrong, and the same pattern is a real, visible bug for T7's
		// user-typed table name.
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Add a table', '404ops-data-tables' ),
			__( 'Import a CSV or Excel file, or link a CSV source.', '404ops-data-tables' )
		);

		// This screen has no sidebar entry of its own any more -- see
		// Menu::page_nav()'s docblock -- so without this nav the only way
		// back to the tables list is the browser's back button.
		Menu::page_nav( Menu::SLUG_NEW );

		// dt#17 slice 2: the no-import route. An empty table from a saved or
		// starter template is created on the templates screen (its own POST
		// and nonce), so this is only a way there -- always shown, because
		// the built-in starters exist even before any template is saved.
		echo '<p class="description">' . esc_html__( 'No file to import?', '404ops-data-tables' ) . ' <a href="' . esc_url( Menu::page_url( Menu::SLUG_TEMPLATES ) ) . '" data-testid="csv-tables-import-from-template">' . esc_html__( 'Start an empty table from a template', '404ops-data-tables' ) . '</a></p>';

		// Deviation from task-6-brief.md's reference body (documented in
		// task-6-report.md): redirect_error() sends a failed import back here
		// with the reason in ?ops404_error=, but the pinned render() never
		// read or displayed it -- a failed upload silently returned the user
		// to a blank form with no indication anything went wrong.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect message, not a state-changing request.
		$error = isset( $_GET['ops404_error'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_error'] ) ) : '';

		if ( '' !== $error ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $error ) );
		}

		echo '<form method="post" enctype="multipart/form-data" data-testid="csv-tables-import-form">';
		wp_nonce_field( self::NONCE );
		echo '<p><label for="ops404-dt-file">' . esc_html__( 'Choose a CSV, Excel, or OpenDocument file', '404ops-data-tables' ) . '</label><br />';
		echo '<input type="file" id="ops404-dt-file" name="ops404_dt_file" accept=".csv,.txt'
			. ( XlsxReader::is_supported() ? ',.xlsx' : '' )
			// Legacy .xls (BIFF 8) needs no optional PHP extension, so it is
			// always on the accept list; .ods needs zip+xml like .xlsx.
			. ',.xls'
			. ( OdsReader::is_supported() ? ',.ods' : '' )
			. '" required /></p>';

		if ( ! XlsxReader::is_supported() ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'warning', esc_html__( 'Excel (.xlsx) import is unavailable because the PHP zip or xml extension is not enabled on this server.', '404ops-data-tables' ) );
		}

		if ( ! OdsReader::is_supported() ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'warning', esc_html__( 'OpenDocument (.ods) import is unavailable because the PHP zip or xml extension is not enabled on this server.', '404ops-data-tables' ) );
		}

		// Deviation from task-6-brief.md's reference body (documented in
		// task-6-report.md): an unchecked <input type="checkbox"> is simply
		// OMITTED from a form submission, so the pinned markup's checkbox
		// alone gives header_choice()/resolve_header_choice() no way to see
		// "the user explicitly unchecked this" -- it would fall straight
		// through to detection, silently ignoring the uncheck. The hidden
		// field is the standard fix: it supplies '0' when the box is
		// unchecked, and the checkbox's own '1' -- submitted after it -- wins
		// when checked, since PHP keeps the LAST value for a repeated form
		// field name.
		echo '<p><label for="ops404-dt-first-row-is-header"><input type="hidden" name="first_row_is_header" value="0" /><input type="checkbox" id="ops404-dt-first-row-is-header" name="first_row_is_header" value="1" checked data-testid="csv-tables-header-toggle" /> ';
		echo esc_html__( 'First row is headers', '404ops-data-tables' ) . '</label></p>';

		$this->template_select( 'ops404-dt-file-template', 'csv-tables-import-template' );

		submit_button( esc_html__( 'Import', '404ops-data-tables' ), 'primary', 'ops404_dt_import_submit', false, array( 'data-testid' => 'csv-tables-import-submit' ) );
		echo '</form>';

		$this->url_form();
		JsonSourceForm::render( null, $this->start_from() );
		do_action( 'ops404_data_tables_import_source_forms' );

		echo '</div>';
	}

	/**
	 * Deviation from task-6-brief.md's reference body (documented in
	 * task-6-report.md): same fix as TableActions::redirect() -- the pinned
	 * body called wp_safe_redirect(...); exit; unconditionally, which cannot
	 * be exercised in-process (a real header() call plus an unconditional
	 * exit either kills the whole test run or relies on an incidental
	 * warning to abort first). wp_safe_redirect()'s own docblock documents
	 * this conditional form for exactly this reason.
	 */
	private function redirect_error( string $message ): void {
		$url = Menu::page_url(
			Menu::SLUG_NEW,
			array( 'ops404_error' => rawurlencode( $message ) )
		);

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}

	/**
	 * The optional "Start from a template" select on the file and link forms.
	 * Renders nothing without an applier or while no template exists.
	 */
	private function template_select( string $field_id, string $testid ): void {
		$this->start_from()->render( $field_id, $testid );
	}

	/**
	 * The second route in: a link instead of a file.
	 *
	 * A SEPARATE `<form>`, not another field on the upload one. The upload
	 * form's file input is `required`, so a URL typed into a combined form
	 * could not be submitted without also attaching a file -- and dropping
	 * `required` to allow it would let an empty submit through and produce
	 * the "nothing happened" no-op it exists to prevent.
	 *
	 * The difference from an upload is stated plainly, because it is the
	 * whole reason to choose this: an uploaded file is a snapshot, a link is
	 * a table that can keep itself up to date.
	 */
	private function url_form(): void {
		echo '<hr class="o4o-rule" />';
		echo '<h2>' . esc_html__( 'Or link to a CSV', '404ops-data-tables' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'An uploaded file is a snapshot — once it is imported there is nothing to go back to. Manual refresh of a linked CSV with Sync now is free; hourly or daily automatic refresh requires the separate 404ops Data Tables Pro add-on.', '404ops-data-tables' ) . '</p>';

		echo '<form method="post" data-testid="csv-tables-import-url-form">';
		wp_nonce_field( self::NONCE );

		echo '<p><label for="ops404-dt-url">' . esc_html__( 'CSV link', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="url" id="ops404-dt-url" class="large-text code" name="ops404_dt_url" placeholder="%s" required data-testid="csv-tables-import-url" /></p>',
			esc_attr__( 'https://example.com/prices.csv', '404ops-data-tables' )
		);

		echo '<p class="description">' . esc_html__( 'For a Google Sheet, use File → Share → Publish to web and choose the CSV format. The ordinary sharing link returns a web page rather than data, and a sheet that is not published cannot be read at all.', '404ops-data-tables' ) . '</p>';

		echo '<p><label for="ops404-dt-url-name">' . esc_html__( 'Table name (optional)', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-url-name" class="regular-text" name="ops404_dt_url_name" placeholder="%s" data-testid="csv-tables-import-url-name" /></p>',
			esc_attr__( 'Taken from the link if you leave this blank', '404ops-data-tables' )
		);

		$this->template_select( 'ops404-dt-url-template', 'csv-tables-import-url-template' );

		submit_button( esc_html__( 'Import from link', '404ops-data-tables' ), 'secondary', 'ops404_dt_import_url_submit', false, array( 'data-testid' => 'csv-tables-import-url-submit' ) );
		echo '</form>';
	}
}
