<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Ajax;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Ai\Authoring;
use Ops404DataTables\Ai\ColumnTransformer;
use Ops404DataTables\Ai\ImportProposer;
use Ops404DataTables\Ai\RecipeBook;
use Ops404DataTables\Ai\RuleAuthor;
use Ops404DataTables\Ai\TableAsker;
use Ops404DataTables\Ai\VisitorAsk;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The AI authoring surfaces' AJAX endpoint: propose/accept for the
 * paste-anything import (dt#9 surface 1), propose/accept for the column
 * transform (dt#9 surface 2) and its saved cleaning recipes (save, run --
 * which is the transform's propose step -- edit in place, and delete).
 *
 * Registered on `wp_ajax_` ONLY -- the same convention `GridController`
 * pins for every mutating admin surface in this plugin: no nopriv variant,
 * nonce first, capability second, on every branch.
 *
 * The accept steps are the only writes, and neither writes anything the
 * admin did not preview: the import accept runs the manual import pipeline
 * over the stored, validated proposal; the transform accept runs the row
 * CAS path over the stored pairs. A proposal never outlives its accept --
 * propose stores nothing when it refuses, and accept deletes the stored
 * proposal before it acts, so nothing can be applied twice.
 *
 * @since 3.4.0
 */
final class AiAuthoringController {

	public const ACTION = 'ops404_dt_ai_authoring';
	public const NONCE  = 'ops404_dt_ai_authoring';

	public const OP_IMPORT_PROPOSE    = 'import_propose';
	public const OP_IMPORT_ACCEPT     = 'import_accept';
	public const OP_TRANSFORM_PROPOSE = 'transform_propose';
	public const OP_TRANSFORM_ACCEPT  = 'transform_accept';
	public const OP_ASK               = 'ask';
	public const OP_RULES_PROPOSE     = 'rules_propose';
	public const OP_RULES_ACCEPT      = 'rules_accept';
	public const OP_RECIPE_SAVE       = 'recipe_save';
	public const OP_RECIPE_RUN        = 'recipe_run';
	public const OP_RECIPE_DELETE     = 'recipe_delete';
	public const OP_RECIPE_EDIT       = 'recipe_edit';
	public const OP_VISITOR_ASK       = 'visitor_ask_save';

	private TableRepository $tables;
	private RowRepository $rows;

	/** @var callable(string,string,int):(string|\WP_Error)|null Optional AI completion for tests. */
	private $completion;

	/**
	 * @param callable(string,string,int):(string|\WP_Error)|null $completion Test seam handed through to the services.
	 */
	public function __construct( TableRepository $tables, RowRepository $rows, ?callable $completion = null ) {
		$this->tables     = $tables;
		$this->rows       = $rows;
		$this->completion = $completion;
	}

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ), 10 );
	}

	public function handle(): void {
		check_ajax_referer( self::NONCE );

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ) ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer() ran above. Each field is sanitized by its handler.
		foreach ( $_POST as $value ) {
			if ( ! is_scalar( $value ) ) {
				wp_send_json_error( array( 'message' => esc_html__( 'Invalid AI request.', '404ops-data-tables' ) ), 400 );
			}
		}

		// Every op re-checks availability server-side. The UI hides the
		// surfaces without a connection (honest absence); a crafted request
		// meets the same gate here, with the same honest answer.
		if ( ! Authoring::available() ) {
			wp_send_json_error(
				array( 'message' => esc_html__( 'AI authoring needs permission and a connector. Enable AI on the Add New Table screen and configure a provider in Settings → Connectors.', '404ops-data-tables' ) ),
				400
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer() ran above.
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';

		try {
			$payload = match ( $op ) {
				self::OP_IMPORT_PROPOSE    => $this->import_propose(),
				self::OP_IMPORT_ACCEPT     => $this->import_accept(),
				self::OP_TRANSFORM_PROPOSE => $this->transform_propose(),
				self::OP_TRANSFORM_ACCEPT  => $this->transform_accept(),
				self::OP_ASK               => $this->ask(),
				self::OP_RULES_PROPOSE     => $this->rules_propose(),
				self::OP_RULES_ACCEPT      => $this->rules_accept(),
				self::OP_RECIPE_SAVE       => $this->recipe_save(),
				self::OP_RECIPE_RUN        => $this->recipe_run(),
				self::OP_RECIPE_DELETE     => $this->recipe_delete(),
				self::OP_RECIPE_EDIT       => $this->recipe_edit(),
				self::OP_VISITOR_ASK       => $this->visitor_ask_save(),
				default                    => null,
			};
		} catch ( ImportException $e ) {
			// ImportException messages arrive here already translated and
			// text-shaped (the import surfaces render them as text); the
			// grid inserts server messages with textContent, so no further
			// escaping -- which would only double-encode entities.
			wp_send_json_error( array( 'message' => $e->getMessage() ), 400 );
		}

		if ( null === $payload ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unknown operation.', '404ops-data-tables' ) ), 400 );
		}

		wp_send_json_success( $payload );
	}

	/**
	 * @return array<string,mixed>
	 * @throws ImportException
	 */
	private function import_propose(): array {
		$paste = isset( $_POST['paste'] ) && is_string( $_POST['paste'] ) ? wp_unslash( $_POST['paste'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- handle() verified; ImportProposer bounds the raw byte count, then sanitizes individual tabular fields before sending.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$name = isset( $_POST['name'] ) && is_string( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';

		return $this->proposer()->propose( $paste, $name, $this->completion );
	}

	/**
	 * @return array<string,mixed>
	 * @throws ImportException
	 */
	private function import_accept(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['token'] ) ) : '';

		return $this->proposer()->accept( $token, new Importer( $this->tables, $this->rows ) );
	}

	/**
	 * @return array<string,mixed>
	 * @throws ImportException
	 */
	private function transform_propose(): array {
		$table = $this->require_table();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$column      = isset( $_POST['column'] ) ? sanitize_key( wp_unslash( (string) $_POST['column'] ) ) : '';
		$instruction = isset( $_POST['instruction'] ) ? wp_unslash( (string) $_POST['instruction'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- handle() verified; sanitize_text_field() runs inside ColumnTransformer::propose(), and sanitizing here first would make its length guard measure a copy.

		// The batch window (dt#29): which MAX_ROWS-row batch to propose.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$offset = isset( $_POST['offset'] ) ? absint( wp_unslash( $_POST['offset'] ) ) : 0;

		return $this->transformer()->propose( $table, $column, $instruction, $offset );
	}

	/**
	 * @return array{stored:int,stale:int,missing:int,error:int}
	 * @throws ImportException
	 */
	private function transform_accept(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['token'] ) ) : '';

		return $this->transformer()->accept( $token );
	}

	/**
	 * dt#9 surface 3: a read-only question about one table. Nothing is written
	 * on any path, so there is no accept step -- and the answer comes from
	 * `TableAsker`'s deterministic evaluation, never from model text.
	 *
	 * @return array<string,mixed>
	 */
	private function ask(): array {
		$table = $this->require_table();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$question = isset( $_POST['question'] ) ? wp_unslash( (string) $_POST['question'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- handle() verified; sanitize_text_field() runs inside TableAsker::ask(), and sanitizing here first would make its length guard measure a copy.

		$answer = ( new TableAsker( $this->rows, $this->completion ) )->ask( $table, $question );

		/** This filter is documented in src/Ai/TableAsker.php (TableAsker::ANSWER_FILTER). */
		$filtered = apply_filters( TableAsker::ANSWER_FILTER, $answer, $table ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- TableAsker::ANSWER_FILTER is the constant 'ops404_data_tables_ask_answer' (prefixed); the sniff cannot resolve class constants.

		return is_array( $filtered ) ? $filtered : $answer;
	}

	/**
	 * dt#29: the visitor "Ask about this table" opt-in for one table -- on or
	 * off, and how many visitor questions it answers per day. Writes the one
	 * table setting (`Ai\VisitorAsk::save()`), never a row.
	 *
	 * @return array{enabled:bool,daily_limit:int}
	 * @throws ImportException When the setting could not be saved.
	 */
	private function visitor_ask_save(): array {
		$table = $this->require_table();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$enabled = isset( $_POST['enabled'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST['enabled'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$limit    = isset( $_POST['daily_limit'] ) ? absint( wp_unslash( $_POST['daily_limit'] ) ) : VisitorAsk::DEFAULT_DAILY;
		$settings = VisitorAsk::sanitize( $enabled, $limit );

		if ( ! VisitorAsk::save( $this->tables, $table, $settings ) ) {
			throw new ImportException( esc_html__( 'The setting could not be saved. The table is unchanged.', '404ops-data-tables' ) );
		}

		return $settings;
	}

	/**
	 * dt#9 surface 4: propose highlight rules for a plain-language request.
	 * Nothing is stored beyond the 15-minute per-user proposal.
	 *
	 * @return array<string,mixed>
	 */
	private function rules_propose(): array {
		$table = $this->require_table();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$instruction = isset( $_POST['instruction'] ) ? wp_unslash( (string) $_POST['instruction'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- handle() verified; sanitize_text_field() runs inside RuleAuthor::propose(), and sanitizing here first would make its length guard measure a copy.

		return ( new RuleAuthor( $this->tables, $this->rows, $this->completion ) )->propose( $table, $instruction );
	}

	/**
	 * Stores a previewed proposal as its columns' rules (one-shot; refused if
	 * the table changed since the preview).
	 *
	 * @return array{columns:int,rules:int}
	 */
	private function rules_accept(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['token'] ) ) : '';

		return ( new RuleAuthor( $this->tables, $this->rows, $this->completion ) )->accept( $token );
	}

	/**
	 * dt#9 saved cleaning recipes: stores the previewed column + instruction
	 * under a name. Writes table settings only -- never a row.
	 *
	 * @return array{recipes:list<array<string,mixed>>}
	 * @throws ImportException
	 */
	private function recipe_save(): array {
		$table = $this->require_table();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$column      = isset( $_POST['column'] ) ? sanitize_key( wp_unslash( (string) $_POST['column'] ) ) : '';
		$name        = isset( $_POST['name'] ) ? wp_unslash( (string) $_POST['name'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- handle() verified; sanitize_text_field() runs inside RecipeBook::save(), whose length guard must measure the sanitized value.
		$instruction = isset( $_POST['instruction'] ) ? wp_unslash( (string) $_POST['instruction'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- handle() verified; sanitize_text_field() runs inside RecipeBook::save(), as it does inside ColumnTransformer::propose().

		return array( 'recipes' => ( new RecipeBook( $this->tables ) )->save( $table, $name, $column, $instruction ) );
	}

	/**
	 * Re-proposes a saved recipe through the transform's own propose step.
	 * The answer is the ordinary transform preview; only `transform_accept`
	 * writes, exactly as after a hand-typed preview.
	 *
	 * @return array<string,mixed>
	 * @throws ImportException
	 */
	private function recipe_run(): array {
		$table = $this->require_table();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$id = isset( $_POST['recipe'] ) ? sanitize_key( wp_unslash( (string) $_POST['recipe'] ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$offset = isset( $_POST['offset'] ) ? absint( wp_unslash( $_POST['offset'] ) ) : 0;

		return ( new RecipeBook( $this->tables ) )->run( $table, $id, $this->transformer(), $offset );
	}

	/**
	 * dt#29: edits a saved recipe in place (name, column, instruction),
	 * pinned to the revision the panel read (`rev`). Writes table settings
	 * only -- never a row, never a provider call.
	 *
	 * @return array{recipes:list<array<string,mixed>>}
	 * @throws ImportException
	 */
	private function recipe_edit(): array {
		$table = $this->require_table();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$id = isset( $_POST['recipe'] ) ? sanitize_key( wp_unslash( (string) $_POST['recipe'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$rev = isset( $_POST['rev'] ) ? sanitize_key( wp_unslash( (string) $_POST['rev'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$column      = isset( $_POST['column'] ) ? sanitize_key( wp_unslash( (string) $_POST['column'] ) ) : '';
		$name        = isset( $_POST['name'] ) ? wp_unslash( (string) $_POST['name'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- handle() verified; sanitize_text_field() runs inside RecipeBook::edit(), whose length guard must measure the sanitized value.
		$instruction = isset( $_POST['instruction'] ) ? wp_unslash( (string) $_POST['instruction'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- handle() verified; sanitize_text_field() runs inside RecipeBook::edit().

		return array( 'recipes' => ( new RecipeBook( $this->tables ) )->edit( $table, $id, $rev, $name, $column, $instruction ) );
	}

	/**
	 * @return array{recipes:list<array<string,mixed>>}
	 * @throws ImportException
	 */
	private function recipe_delete(): array {
		$table = $this->require_table();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$id = isset( $_POST['recipe'] ) ? sanitize_key( wp_unslash( (string) $_POST['recipe'] ) ) : '';

		return array( 'recipes' => ( new RecipeBook( $this->tables ) )->delete( $table, $id ) );
	}

	private function proposer(): ImportProposer {
		return new ImportProposer();
	}

	private function transformer(): ColumnTransformer {
		return new ColumnTransformer( $this->tables, $this->rows, $this->completion );
	}

	/**
	 * @return TableDef
	 */
	private function require_table(): TableDef {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$table_id = isset( $_POST['table'] ) ? absint( wp_unslash( $_POST['table'] ) ) : 0;
		$table    = $this->tables->find( $table_id );

		if ( null === $table ) {
			wp_send_json_error( array( 'message' => esc_html__( 'That table no longer exists.', '404ops-data-tables' ) ), 404 );
		}

		return $table;
	}
}
