<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\StarterTemplates;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Data\TemplateApplier;
use Ops404DataTables\Data\TemplateRepository;
use Ops404DataTables\Support\Nonce;

defined( 'ABSPATH' ) || exit;

/**
 * The state-changing template actions as one `load-{$hook}` POST handler on
 * the templates screen: slice 1's save, apply and delete, and slice 2's
 * rename, create-an-empty-table, export, import and add-a-starter.
 *
 * A SIBLING OF THE EDITOR, NOT PART OF IT. `TableEditorSaveHandler::handle()`
 * runs on EVERY POST to the editor screen and opens with an unconditional
 * `check_admin_referer( TableEditorScreen::NONCE )`, so a template form
 * posting there would be refused before this class was ever asked. The forms
 * therefore post to `Menu::SLUG_TEMPLATES`, and this class binds only to THAT
 * screen's load hook -- the same "bind at load-, like TableActions" shape,
 * with no shared load hook to route around (the Add New screen's source forms
 * all share one and have to prove their marker before their nonce; nothing
 * else binds this one).
 *
 * CAPABILITY, THEN NONCE, ON EVERY ACTION, in that order, and `manage_options`
 * only (`Menu::CAPABILITY`): templates are never reachable from a visitor,
 * the REST surface or a shortcode.
 *
 * NONCES ARE SCOPED TO WHAT THEY AUTHORIZE (`Support\Nonce`):
 *
 *  - save   -- `template_save` for the SOURCE table id;
 *  - apply  -- `template_apply` for the (table id, template id) PAIR, so a
 *              link minted for one pairing does not verify for another;
 *  - delete -- `template_delete` for the template id, reached only through a
 *              read-only confirmation panel that itself proved a
 *              `template_confirm_delete` nonce for that id;
 *  - rename, create, export, edit -- `template_rename` / `template_create` /
 *              `template_export` / `template_edit` (dt#29's in-place edit)
 *              for the template id;
 *  - starter -- `template_starter` for the starter's SLUG
 *              (`Nonce::named_action()`), after the slug is proved to be in
 *              `StarterTemplates`' closed map;
 *  - import  -- one page-level `IMPORT_NONCE`: there is no id yet to scope
 *              it to, and what it authorizes (adding one bounded, validated
 *              template) is the same for every submission.
 *
 * EXPORT IS A DOWNLOAD, NOT A REDIRECT. It is a POST (a button, not a link --
 * a GET that answers a file would sit in logs and browser history carrying
 * its nonce) and it runs at `load-{$hook}`, before the admin page has printed
 * a byte, so the response can be the JSON document itself.
 *
 * AN UPLOAD IS READ ONLY AFTER CAPABILITY AND NONCE. `run_import()` receives
 * the raw `$_FILES` entry and hands it to `TemplateUpload::read()` only once
 * both checks have passed, so an anonymous or forged POST never causes the
 * temporary file to be opened.
 *
 * THE DECISION IS SEPARATE FROM THE REDIRECT. `run()` does everything except
 * redirect and answers what should happen next; `handle()` reads the request,
 * calls it and redirects. A handler ending in `wp_safe_redirect()` + `exit`
 * cannot be driven from PHPUnit (the exit kills the run), so the part worth
 * testing -- who may do what, and what was written -- is a method that
 * returns.
 *
 * Notices are the closed code map in `Admin\Notices`; nothing here puts text
 * in a URL.
 *
 * @since 3.14.0
 */
final class TemplateActions {

	/** The POST field that names which of the three actions a submission is. */
	public const FIELD = 'ops404_dt_template_action';

	public const ACTIONS = array( 'save', 'apply', 'delete', 'rename', 'create', 'export', 'import', 'starter', 'edit' );

	/** The POST subtree the `view=edit` form submits (dt#29). */
	public const EDIT_FIELD = 'tpl';

	/** The page-level nonce action for the import form (see the class docblock). */
	public const IMPORT_NONCE = 'ops404_dt_template_import';

	/** The POST field naming a starter template's slug. */
	public const STARTER_FIELD = 'starter';

	/** How long the per-user import receipt survives, in seconds. */
	public const RECEIPT_TTL = 900;

	private TableRepository $tables;
	private TemplateRepository $templates;
	private TemplateApplier $applier;
	private StarterTemplates $starters;

	/** @var callable(mixed):array{status:string,bytes:string} */
	private $read_upload;

	/**
	 * $starters and $read_upload are optional so slice 1's three-argument
	 * construction keeps working. $read_upload is `TemplateUpload::read()`
	 * unless a caller supplies another reader -- the integration suite does,
	 * because `is_uploaded_file()` can only ever answer false inside PHPUnit,
	 * and the path from bytes to catalog is the part worth proving there.
	 *
	 * @param (callable(mixed):array{status:string,bytes:string})|null $read_upload
	 */
	public function __construct( TableRepository $tables, TemplateRepository $templates, TemplateApplier $applier, ?StarterTemplates $starters = null, ?callable $read_upload = null ) {
		$this->tables      = $tables;
		$this->templates   = $templates;
		$this->applier     = $applier;
		$this->starters    = $starters ?? new StarterTemplates();
		$this->read_upload = $read_upload ?? array( TemplateUpload::class, 'read' );
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'attach' ), 11 );
	}

	/**
	 * Binds to the templates screen's load hook, at admin_menu:11 so
	 * `Menu::add_menus()` (priority 10) has already captured the hook suffix.
	 * `Menu::hook_for()` is WordPress's own answer for this page, never a
	 * reconstructed string -- see its docblock for the silent failure the
	 * reconstructed form produced.
	 */
	public function attach(): void {
		add_action( 'load-' . Menu::hook_for( Menu::SLUG_TEMPLATES ), array( $this, 'handle' ) );
	}

	public function handle(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- each run_*() verifies the nonce for exactly these values, after the capability check; this method only reads and sanitizes them.
		$action = isset( $_POST[ self::FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::FIELD ] ) ) : '';

		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			return;
		}

		$template = isset( $_POST['template'] ) ? absint( wp_unslash( $_POST['template'] ) ) : 0;
		$nonce    = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';

		if ( 'export' === $action ) {
			$this->send_export( $this->run_export( $template, $nonce ) );

			return;
		}

		if ( 'edit' === $action ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the raw subtree is handed to run_edit(), which proves capability and nonce first; Table\TemplateEdit + Template::from_array() then rebuild every leaf from an enum, a bound or a cleaned string (the same normalizer every stored template is read through).
			$raw = isset( $_POST[ self::EDIT_FIELD ] ) && is_array( $_POST[ self::EDIT_FIELD ] ) ? wp_unslash( $_POST[ self::EDIT_FIELD ] ) : array();
			$this->finish( $this->run_edit( $template, $raw, $nonce ) );

			return;
		}

		if ( 'import' === $action ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the raw $_FILES entry is handed to TemplateUpload::read() only after capability + nonce (run_import()); it validates the shape, proves is_uploaded_file() and never uses the client name as a path.
			$outcome = $this->run_import( $_FILES[ TemplateUpload::FIELD ] ?? null, $nonce );
		} elseif ( 'starter' === $action ) {
			$outcome = $this->run_starter( isset( $_POST[ self::STARTER_FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::STARTER_FIELD ] ) ) : '', $nonce );
		} else {
			$name_field = 'create' === $action ? 'table_name' : 'template_name';
			$outcome    = $this->run(
				$action,
				isset( $_POST['table'] ) ? absint( wp_unslash( $_POST['table'] ) ) : 0,
				$template,
				isset( $_POST[ $name_field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name_field ] ) ) : '',
				$nonce
			);
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$this->finish( $outcome );
	}

	/**
	 * @param array{result:string,slug:string,args:array<string,int|string>} $outcome
	 */
	private function finish( array $outcome ): void {
		if ( 'denied' === $outcome['result'] ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), 403 );
		}

		if ( 'bad_nonce' === $outcome['result'] ) {
			wp_die( esc_html__( 'The link you followed has expired.', '404ops-data-tables' ), 403 );
		}

		$this->redirect_to_screen( $outcome['slug'], $outcome['args'] );
	}

	/**
	 * Runs one action and reports what should happen next. Never redirects,
	 * never dies -- see the class docblock.
	 *
	 * @return array{result:string,slug:string,args:array<string,int|string>}
	 *         `result` is `ok`, `denied` (capability) or `bad_nonce`.
	 */
	public function run( string $action, int $table_id, int $template_id, string $name, string $nonce ): array {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return self::answer( 'denied', Menu::SLUG_TEMPLATES, array() );
		}

		if ( 'save' === $action ) {
			return $this->run_save( $table_id, $name, $nonce );
		}

		if ( 'apply' === $action ) {
			return $this->run_apply( $table_id, $template_id, $nonce );
		}

		if ( 'delete' === $action ) {
			return $this->run_delete( $template_id, $nonce );
		}

		if ( 'rename' === $action ) {
			return $this->run_rename( $template_id, $name, $nonce );
		}

		if ( 'create' === $action ) {
			return $this->run_create( $template_id, $name, $nonce );
		}

		return self::answer( 'bad_nonce', Menu::SLUG_TEMPLATES, array() );
	}

	/** @return array{result:string,slug:string,args:array<string,int|string>} */
	private function run_save( int $table_id, string $name, string $nonce ): array {
		if ( ! Nonce::verify_row_action( 'template_save', $table_id, $nonce ) ) {
			return self::answer( 'bad_nonce', Menu::SLUG_TEMPLATES, array() );
		}

		$table = $this->tables->find( $table_id );

		if ( null === $table ) {
			return self::answer( 'ok', Menu::SLUG, array( Notices::ARG => 'template_missing' ) );
		}

		$saved = $this->templates->save_from_table( $name, $table );
		$codes = array(
			'ok'           => 'template_saved',
			'name_empty'   => 'template_name_empty',
			'limit'        => 'template_limit',
			'too_large'    => 'template_too_large',
			'write_failed' => 'template_save_failed',
		);

		return self::answer(
			'ok',
			Menu::SLUG_EDIT,
			array(
				'table'      => $table_id,
				Notices::ARG => $codes[ $saved['status'] ] ?? 'template_save_failed',
			)
		);
	}

	/** @return array{result:string,slug:string,args:array<string,int|string>} */
	private function run_apply( int $table_id, int $template_id, string $nonce ): array {
		if ( ! Nonce::verify_pair_action( 'template_apply', $table_id, $template_id, $nonce ) ) {
			return self::answer( 'bad_nonce', Menu::SLUG_TEMPLATES, array() );
		}

		return self::answer( 'ok', Menu::SLUG_EDIT, self::apply_args( $table_id, $this->applier->apply( $table_id, $template_id ) ) );
	}

	/**
	 * The redirect args for an apply outcome -- ONE mapping, shared with
	 * `ImportScreen` (Add New's "Start from a template"), so the two entry
	 * points cannot report the same outcome two ways.
	 *
	 * @param array{status:string,report:?\Ops404DataTables\Table\TemplateReport} $outcome
	 * @return array<string,int|string>
	 */
	public static function apply_args( int $table_id, array $outcome ): array {
		$codes = array(
			'applied' => 'template_applied',
			'partial' => 'template_apply_partial',
			'failed'  => 'template_apply_failed',
		);
		$args  = array(
			'table'      => $table_id,
			Notices::ARG => $codes[ $outcome['status'] ] ?? 'template_missing',
		);

		if ( null !== $outcome['report'] && in_array( $outcome['status'], array( 'applied', 'partial' ), true ) ) {
			$args['tpl_applied'] = $outcome['report']->applied_count();
			$args['tpl_skipped'] = $outcome['report']->skipped_count();
		}

		return $args;
	}

	/** @return array{result:string,slug:string,args:array<string,int|string>} */
	private function run_delete( int $template_id, string $nonce ): array {
		if ( ! Nonce::verify_row_action( 'template_delete', $template_id, $nonce ) ) {
			return self::answer( 'bad_nonce', Menu::SLUG_TEMPLATES, array() );
		}

		$result = $this->templates->delete( $template_id );
		$codes  = array(
			'deleted'      => 'template_deleted',
			'missing'      => 'template_missing',
			'write_failed' => 'template_delete_failed',
		);

		return self::answer( 'ok', Menu::SLUG_TEMPLATES, array( Notices::ARG => $codes[ $result ] ?? 'template_delete_failed' ) );
	}

	/** @return array{result:string,slug:string,args:array<string,int|string>} */
	private function run_rename( int $template_id, string $name, string $nonce ): array {
		if ( ! Nonce::verify_row_action( 'template_rename', $template_id, $nonce ) ) {
			return self::answer( 'bad_nonce', Menu::SLUG_TEMPLATES, array() );
		}

		$result = $this->templates->rename( $template_id, $name );
		$codes  = array(
			'renamed'      => 'template_renamed',
			'unchanged'    => 'template_renamed',
			'missing'      => 'template_missing',
			'name_empty'   => 'template_name_empty',
			'name_taken'   => 'template_name_taken',
			'too_large'    => 'template_rename_failed',
			'write_failed' => 'template_rename_failed',
		);
		$code   = $codes[ $result ] ?? 'template_rename_failed';

		// A refusal the admin can fix by typing again goes back to the form.
		if ( in_array( $code, array( 'template_name_empty', 'template_name_taken' ), true ) ) {
			return self::answer(
				'ok',
				Menu::SLUG_TEMPLATES,
				array(
					'view'       => 'rename',
					'template'   => $template_id,
					Notices::ARG => $code,
				)
			);
		}

		return self::answer( 'ok', Menu::SLUG_TEMPLATES, array( Notices::ARG => $code ) );
	}

	/**
	 * The in-place edit (dt#29): `view=edit`'s form, through
	 * `TemplateRepository::update()`. Capability, then a nonce scoped to the
	 * template id (`template_edit`), then the write. Every outcome but a
	 * vanished template returns to the edit form, with its closed notice.
	 *
	 * @param array<mixed> $raw The unslashed `tpl` POST subtree.
	 * @return array{result:string,slug:string,args:array<string,int|string>}
	 */
	public function run_edit( int $template_id, array $raw, string $nonce ): array {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return self::answer( 'denied', Menu::SLUG_TEMPLATES, array() );
		}

		if ( ! Nonce::verify_row_action( 'template_edit', $template_id, $nonce ) ) {
			return self::answer( 'bad_nonce', Menu::SLUG_TEMPLATES, array() );
		}

		$result = $this->templates->update( $template_id, $raw );
		$codes  = array(
			'updated'      => 'template_updated',
			'unchanged'    => 'template_updated',
			'name_empty'   => 'template_name_empty',
			'name_taken'   => 'template_name_taken',
			'no_columns'   => 'template_no_columns',
			'too_large'    => 'template_too_large',
			'write_failed' => 'template_update_failed',
		);

		if ( 'missing' === $result ) {
			return self::answer( 'ok', Menu::SLUG_TEMPLATES, array( Notices::ARG => 'template_missing' ) );
		}

		return self::answer(
			'ok',
			Menu::SLUG_TEMPLATES,
			array(
				'view'       => 'edit',
				'template'   => $template_id,
				Notices::ARG => $codes[ $result ] ?? 'template_update_failed',
			)
		);
	}

	/**
	 * An empty table from a template, through `TemplateApplier::create_table()`
	 * (a create, then the editor's own apply). Lands on the new table's editor
	 * with the same integer-only counts an apply reports.
	 *
	 * @return array{result:string,slug:string,args:array<string,int|string>}
	 */
	private function run_create( int $template_id, string $name, string $nonce ): array {
		if ( ! Nonce::verify_row_action( 'template_create', $template_id, $nonce ) ) {
			return self::answer( 'bad_nonce', Menu::SLUG_TEMPLATES, array() );
		}

		$outcome = $this->applier->create_table( $template_id, $name );

		if ( 'missing' === $outcome['status'] && 0 === $outcome['table_id'] ) {
			return self::answer( 'ok', Menu::SLUG_TEMPLATES, array( Notices::ARG => 'template_missing' ) );
		}

		if ( 0 === $outcome['table_id'] ) {
			return self::answer( 'ok', Menu::SLUG_TEMPLATES, array( Notices::ARG => 'template_table_create_failed' ) );
		}

		$status = array(
			'created' => 'applied',
			'partial' => 'partial',
		);
		$args   = self::apply_args(
			$outcome['table_id'],
			array(
				'status' => $status[ $outcome['status'] ] ?? 'failed',
				'report' => $outcome['report'],
			)
		);

		if ( 'created' === $outcome['status'] ) {
			$args[ Notices::ARG ] = 'template_table_created';
		}

		return self::answer( 'ok', Menu::SLUG_EDIT, $args );
	}

	/**
	 * The export decision: `result` is `ok` (with the file name and bytes to
	 * send), `denied`, `bad_nonce`, or `missing`. Never sends anything -- see
	 * the class docblock on why the decision and the response are split.
	 *
	 * @return array{result:string,filename:string,body:string}
	 */
	public function run_export( int $template_id, string $nonce ): array {
		$none = static function ( string $result ): array {
			return array(
				'result'   => $result,
				'filename' => '',
				'body'     => '',
			);
		};

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return $none( 'denied' );
		}

		if ( ! Nonce::verify_row_action( 'template_export', $template_id, $nonce ) ) {
			return $none( 'bad_nonce' );
		}

		$template = $this->templates->find( $template_id );
		$body     = $this->templates->export_json( $template_id );

		if ( null === $template || null === $body ) {
			return $none( 'missing' );
		}

		return array(
			'result'   => 'ok',
			'filename' => self::export_filename( $template->name(), $template_id ),
			'body'     => $body,
		);
	}

	/**
	 * `csv-tables-template-<slug>.json`, from the name reduced to lower-case
	 * ASCII letters, digits and hyphens -- nothing a `Content-Disposition`
	 * header could be split or quoted by. A name with no such characters
	 * falls back to the id.
	 */
	public static function export_filename( string $name, int $id ): string {
		$slug = preg_replace( '/[^a-z0-9\-]+/', '', strtolower( sanitize_title( $name ) ) );
		$slug = is_string( $slug ) ? trim( substr( $slug, 0, 60 ), '-' ) : '';

		return 'csv-tables-template-' . ( '' === $slug ? (string) $id : $slug ) . '.json';
	}

	/**
	 * @param array{result:string,filename:string,body:string} $export
	 */
	private function send_export( array $export ): void {
		if ( 'ok' !== $export['result'] ) {
			$this->finish( self::answer( 'missing' === $export['result'] ? 'ok' : $export['result'], Menu::SLUG_TEMPLATES, array( Notices::ARG => 'template_missing' ) ) );

			return;
		}

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $export['filename'] . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a JSON file download (Content-Type application/json, attachment, nosniff), built by wp_json_encode() from a normalized template; HTML escaping would corrupt the document.
		echo $export['body'];
		exit;
	}

	/**
	 * Import one uploaded template file. The upload is read only after the
	 * capability and the nonce (see the class docblock).
	 *
	 * @param mixed $file The raw `$_FILES` entry.
	 * @return array{result:string,slug:string,args:array<string,int|string>}
	 */
	public function run_import( $file, string $nonce ): array {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return self::answer( 'denied', Menu::SLUG_TEMPLATES, array() );
		}

		if ( false === wp_verify_nonce( $nonce, self::IMPORT_NONCE ) ) {
			return self::answer( 'bad_nonce', Menu::SLUG_TEMPLATES, array() );
		}

		$upload = ( $this->read_upload )( $file );

		if ( 'ok' !== $upload['status'] ) {
			$code = 'too_large' === $upload['status'] ? 'template_import_too_large' : 'template_import_file';

			return self::answer( 'ok', Menu::SLUG_TEMPLATES, array( Notices::ARG => $code ) );
		}

		return $this->imported( $this->templates->import_document( $upload['bytes'] ), 'template_imported' );
	}

	/**
	 * Add one built-in starter to the catalog -- through the SAME
	 * `import_document()` an uploaded file takes.
	 *
	 * @return array{result:string,slug:string,args:array<string,int|string>}
	 */
	public function run_starter( string $slug, string $nonce ): array {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return self::answer( 'denied', Menu::SLUG_TEMPLATES, array() );
		}

		// The slug is proved to be in the closed map BEFORE it is used to
		// build a nonce action or to name a file.
		if ( ! StarterTemplates::is_known( $slug ) ) {
			return self::answer( 'bad_nonce', Menu::SLUG_TEMPLATES, array() );
		}

		if ( ! Nonce::verify_named_action( 'template_starter', $slug, $nonce ) ) {
			return self::answer( 'bad_nonce', Menu::SLUG_TEMPLATES, array() );
		}

		$bytes = $this->starters->bytes( $slug );

		if ( null === $bytes ) {
			return self::answer( 'ok', Menu::SLUG_TEMPLATES, array( Notices::ARG => 'template_missing' ) );
		}

		return $this->imported( $this->templates->import_document( $bytes, StarterTemplates::name( $slug ) ), 'template_starter_added' );
	}

	/**
	 * The redirect for an import result, and the receipt for a success.
	 *
	 * @param array{status:string,id:int,name:string,renamed:bool,dropped:list<string>,adjusted:list<string>,dropped_count:int,adjusted_count:int} $result
	 * @return array{result:string,slug:string,args:array<string,int|string>}
	 */
	private function imported( array $result, string $success_code ): array {
		$codes = array(
			'ok'           => $success_code,
			'too_large'    => 'template_import_too_large',
			'invalid'      => 'template_import_invalid',
			'version'      => 'template_import_version',
			'empty'        => 'template_import_empty',
			'limit'        => 'template_limit',
			'write_failed' => 'template_import_failed',
		);

		if ( 'ok' === $result['status'] ) {
			set_transient(
				self::import_receipt_key(),
				array(
					'name'           => $result['name'],
					'renamed'        => $result['renamed'],
					'dropped'        => $result['dropped'],
					'adjusted'       => $result['adjusted'],
					'dropped_count'  => $result['dropped_count'],
					'adjusted_count' => $result['adjusted_count'],
				),
				self::RECEIPT_TTL
			);
		}

		return self::answer( 'ok', Menu::SLUG_TEMPLATES, array( Notices::ARG => $codes[ $result['status'] ] ?? 'template_import_failed' ) );
	}

	/**
	 * Reads AND clears the current user's import receipt: the name the
	 * template was stored under, whether it was suffixed, and what the file
	 * carried that was dropped or corrected. The paths were already reduced
	 * to inert tokens by `TemplateDocument`; they are re-checked here because
	 * a transient is still storage.
	 *
	 * @return array{name:string,renamed:bool,dropped:list<string>,adjusted:list<string>,dropped_count:int,adjusted_count:int}|null
	 */
	public static function take_import_receipt(): ?array {
		$key   = self::import_receipt_key();
		$saved = get_transient( $key );
		delete_transient( $key );

		if ( ! is_array( $saved ) || ! is_string( $saved['name'] ?? null ) ) {
			return null;
		}

		$paths = static function ( $entries ): array {
			$out = array();
			foreach ( is_array( $entries ) ? $entries : array() as $path ) {
				if ( is_string( $path ) && 1 === preg_match( '/^[A-Za-z0-9_\-\?\.\[\]]{1,120}$/D', $path ) ) {
					$out[] = $path;
				}
			}

			return $out;
		};

		return array(
			'name'           => $saved['name'],
			'renamed'        => ! empty( $saved['renamed'] ),
			'dropped'        => $paths( $saved['dropped'] ?? array() ),
			'adjusted'       => $paths( $saved['adjusted'] ?? array() ),
			'dropped_count'  => isset( $saved['dropped_count'] ) && is_int( $saved['dropped_count'] ) ? $saved['dropped_count'] : 0,
			'adjusted_count' => isset( $saved['adjusted_count'] ) && is_int( $saved['adjusted_count'] ) ? $saved['adjusted_count'] : 0,
		);
	}

	private static function import_receipt_key(): string {
		return 'ops404_data_tables_tpli_' . get_current_user_id();
	}

	/**
	 * @param array<string,int|string> $args
	 * @return array{result:string,slug:string,args:array<string,int|string>}
	 */
	private static function answer( string $result, string $slug, array $args ): array {
		return array(
			'result' => $result,
			'slug'   => $slug,
			'args'   => $args,
		);
	}

	/**
	 * Same conditional-exit shape as `TableActions::redirect()`: a real
	 * request always exits; `wp_safe_redirect()` only returns false when a
	 * filter vetoes it, which is what lets a test observe the destination.
	 * Named `redirect_to_screen()` because a method literally called
	 * `redirect()` trips semgrep's Symfony rule on the NAME alone.
	 *
	 * @param array<string,int|string> $args
	 */
	private function redirect_to_screen( string $slug, array $args ): void {
		if ( wp_safe_redirect( Menu::page_url( $slug, $args ) ) ) {
			exit;
		}
	}
}
