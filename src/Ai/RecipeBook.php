<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Ai;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Table\CleaningRecipes;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Saved AI cleaning recipes (dt#9, the "scheduled cleaning" remainder),
 * WordPress tier: save, delete, run on demand, and the after-refresh mark.
 * The stored shape and its bounds are `Table\CleaningRecipes`.
 *
 * THE RULE (the 15 Oct 2026 product decision, `docs/ai-cleaning-recipes.md`):
 * NO UNATTENDED AI WRITES. "Scheduled cleaning" ships as recipes that are
 * RE-PROPOSED, never re-applied:
 *  - `run()` is the transform's own propose step
 *    (`ColumnTransformer::propose()`) for the recipe's column and
 *    instruction. It lands in the existing preview; only the existing apply
 *    button writes, through the existing CAS-pinned `accept()`. There is no
 *    second apply path.
 *  - `after_refresh()` runs inside a refresh (manual or scheduled). It makes
 *    NO provider call: it only marks the table's runnable recipes "to review",
 *    which the grid and the tables list then say. Zero cost, zero unattended
 *    network. Running a recipe clears its mark.
 *
 *  - `edit()` (dt#29) changes a recipe in place, CAS-pinned to its content
 *    revision; settings only, like save().
 *  - `after_sync()` (dt#29) is the URL-sync twin of after_refresh(): a mark
 *    only when the table's content identity moved across the sync.
 *
 * Personal-data sources the AI surfaces refuse (`TableAsker::refusal()`:
 * orders, customers, form entries, private-API mirrors) cannot hold recipes:
 * save and run refuse, and a refresh of such a table never marks anything.
 *
 * @since 3.27.0
 */
final class RecipeBook {

	private TableRepository $tables;

	public function __construct( TableRepository $tables ) {
		$this->tables = $tables;
	}

	public static function recipes( TableDef $table ): CleaningRecipes {
		return CleaningRecipes::from_array( $table->setting( CleaningRecipes::SETTING ) );
	}

	/**
	 * The recipe list as the panel shows it: each recipe with its broken
	 * reason (a sentence, '' when it can run) and whether a refresh marked it
	 * for review.
	 *
	 * Each entry also carries `rev`, the recipe's content revision
	 * (`CleaningRecipes::revision()`) -- the CAS token an edit names back.
	 *
	 * @return list<array{id:string,name:string,column:string,label:string,instruction:string,broken:string,pending:bool,rev:string}>
	 */
	public static function view( TableDef $table ): array {
		$recipes = self::recipes( $table );
		$pending = array_flip( $recipes->pending( $table->setting( CleaningRecipes::PENDING ) ) );
		$view    = array();

		foreach ( $recipes->to_array() as $recipe ) {
			$broken = CleaningRecipes::broken( $recipe, $table->columns() );

			$view[] = $recipe + array(
				'broken'  => null === $broken ? '' : self::broken_sentence( $broken, $recipe['label'] ),
				'pending' => null === $broken && isset( $pending[ $recipe['id'] ] ),
				'rev'     => CleaningRecipes::revision( $recipe ),
			);
		}

		return $view;
	}

	/**
	 * How many recipes a refresh left to review: marked, and still runnable.
	 * Zero for a table the AI surfaces refuse.
	 */
	public static function pending_count( TableDef $table ): int {
		if ( null !== TableAsker::refusal( $table ) ) {
			return 0;
		}

		return count( array_filter( self::view( $table ), static fn( array $recipe ): bool => $recipe['pending'] ) );
	}

	/**
	 * Saves the previewed column + instruction as a named recipe.
	 *
	 * @return list<array<string,mixed>> The updated recipe list (see view()).
	 * @throws ImportException On every refusal; nothing is stored.
	 */
	public function save( TableDef $table, string $name, string $column_key, string $instruction ): array {
		self::refuse_source( $table );

		$name        = sanitize_text_field( $name );
		$instruction = sanitize_text_field( $instruction );
		$columns     = $table->columns();
		$id          = strtolower( wp_generate_password( 12, false, false ) );
		$error       = null;

		$stored = $this->tables->mutate_cleaning_recipes(
			$table->id(),
			static function ( CleaningRecipes $recipes, array $pending ) use ( $id, $name, $column_key, $instruction, $columns, &$error ): ?array {
				$next = $recipes->with_recipe( $id, $name, $column_key, $instruction, $columns );

				if ( is_string( $next ) ) {
					$error = $next;

					return null;
				}

				return array(
					'recipes' => $next,
					'pending' => $pending,
				);
			}
		);

		if ( null !== $error ) {
			throw new ImportException( esc_html( self::error_sentence( $error ) ) );
		}

		if ( ! $stored ) {
			throw new ImportException( esc_html__( 'The recipe could not be saved. Reload the page and try again.', '404ops-data-tables' ) );
		}

		return $this->fresh_view( $table );
	}

	/**
	 * Edits one recipe IN PLACE (dt#29): its name, column and instruction,
	 * under the same bounds a new recipe meets, pinned to the revision the
	 * editor read (`$expect_revision`, from view()'s `rev`) so an edit made
	 * from a stale screen is refused, never silently merged. Writes table
	 * settings only: nothing is proposed, nothing is applied, no row is
	 * touched -- the edited recipe is run, previewed and applied exactly
	 * like any other. Its review mark (if a refresh left one) is kept: the
	 * data still changed since the recipe last ran.
	 *
	 * @return list<array<string,mixed>> The updated recipe list (see view()).
	 * @throws ImportException On every refusal; nothing is stored.
	 */
	public function edit( TableDef $table, string $id, string $expect_revision, string $name, string $column_key, string $instruction ): array {
		self::refuse_source( $table );

		$name        = sanitize_text_field( $name );
		$instruction = sanitize_text_field( $instruction );
		$columns     = $this->current( $table )->columns();
		$error       = null;

		$stored = $this->tables->mutate_cleaning_recipes(
			$table->id(),
			static function ( CleaningRecipes $recipes, array $pending ) use ( $id, $expect_revision, $name, $column_key, $instruction, $columns, &$error ): ?array {
				$next = $recipes->with_edit( $id, $expect_revision, $name, $column_key, $instruction, $columns );

				if ( is_string( $next ) ) {
					$error = $next;

					return null;
				}

				return array(
					'recipes' => $next,
					'pending' => $pending,
				);
			}
		);

		if ( null !== $error ) {
			throw new ImportException( esc_html( self::error_sentence( $error ) ) );
		}

		if ( ! $stored ) {
			throw new ImportException( esc_html__( 'The recipe could not be saved. Reload the page and try again.', '404ops-data-tables' ) );
		}

		return $this->fresh_view( $table );
	}

	/**
	 * Deletes one recipe (and its review mark). Deleting a recipe that is
	 * already gone is not an error: the admin's intent is already true.
	 *
	 * @return list<array<string,mixed>> The updated recipe list.
	 * @throws ImportException When the write fails.
	 */
	public function delete( TableDef $table, string $id ): array {
		$stored = $this->tables->mutate_cleaning_recipes(
			$table->id(),
			static function ( CleaningRecipes $recipes, array $pending ) use ( $id ): ?array {
				if ( null === $recipes->find( $id ) ) {
					return null;
				}

				return array(
					'recipes' => $recipes->without( $id ),
					'pending' => $pending,
				);
			}
		);

		if ( ! $stored && null !== self::recipes( $this->current( $table ) )->find( $id ) ) {
			throw new ImportException( esc_html__( 'The recipe could not be deleted. Reload the page and try again.', '404ops-data-tables' ) );
		}

		return $this->fresh_view( $table );
	}

	/**
	 * Re-proposes a recipe: the transform's own propose step for its column
	 * and instruction. NOTHING IS WRITTEN to any row -- the answer is the
	 * ordinary transform preview (with its one-shot token), and only the
	 * existing apply step writes. A successful proposal clears the recipe's
	 * review mark: the admin has now seen the effect on the current rows.
	 *
	 * @return array<string,mixed> The transform preview payload, plus
	 *               `recipe` (the id) and `recipes` (the updated list).
	 * @throws ImportException On every refusal, and on every refusal the
	 *                         transform itself makes; the mark is kept.
	 */
	public function run( TableDef $table, string $id, ColumnTransformer $transformer, int $offset = 0 ): array {
		self::refuse_source( $table );

		$recipe = self::recipes( $table )->find( $id );

		if ( null === $recipe ) {
			throw new ImportException( esc_html__( 'That recipe no longer exists. Reload the page to see the current list.', '404ops-data-tables' ) );
		}

		$broken = CleaningRecipes::broken( $recipe, $table->columns() );

		if ( null !== $broken ) {
			throw new ImportException( esc_html( self::broken_sentence( $broken, $recipe['label'] ) ) );
		}

		// $offset is the transform's own batch window (dt#29): 0 is the
		// first ColumnTransformer::MAX_ROWS rows; a later batch is asked
		// for explicitly, after the previous one was previewed and applied.
		$preview = $transformer->propose( $table, $recipe['column'], $recipe['instruction'], $offset );

		$this->tables->mutate_cleaning_recipes(
			$table->id(),
			static function ( CleaningRecipes $recipes, array $pending ) use ( $id ): ?array {
				if ( ! in_array( $id, $pending, true ) ) {
					return null; // Nothing to clear; write nothing.
				}

				return array(
					'recipes' => $recipes,
					'pending' => array_values( array_diff( $pending, array( $id ) ) ),
				);
			}
		);

		return $preview + array(
			'recipe'  => $id,
			'recipes' => $this->fresh_view( $table ),
		);
	}

	/**
	 * Called by `Sync\FileRefreshService::refresh()` after a refresh that
	 * added or changed rows (or could not tell). Marks every runnable recipe
	 * "to review". NO provider call, ever: this runs unattended (cron) and
	 * must cost nothing and send nothing. A table with no recipes is not
	 * written at all.
	 *
	 * @return bool Whether any mark was written.
	 */
	public static function after_refresh( TableRepository $tables, TableDef $fresh ): bool {
		if ( self::recipes( $fresh )->is_empty() || null !== TableAsker::refusal( $fresh ) ) {
			return false;
		}

		$columns = $fresh->columns();

		return $tables->mutate_cleaning_recipes(
			$fresh->id(),
			static function ( CleaningRecipes $recipes, array $pending ) use ( $columns ): ?array {
				$marked = array_values( array_unique( array_merge( $pending, $recipes->runnable_ids( $columns ) ) ) );

				if ( count( $marked ) === count( $pending ) ) {
					return null; // Already marked; write nothing.
				}

				return array(
					'recipes' => $recipes,
					'pending' => $marked,
				);
			}
		);
	}

	/**
	 * A cheap identity of a table's CONTENT (dt#29): its column set's
	 * fingerprint plus a running hash of every row's data in display order,
	 * streamed in pages (constant memory; row ids, batch ids and revisions
	 * are deliberately NOT in it -- a URL sync re-imports into a fresh batch
	 * with fresh ids, and identical cells must read as unchanged). Used by
	 * `Sync\SyncRunner` around a sync, so recipes are marked only when the
	 * sync actually changed something. '' when there is nothing to compare
	 * (the caller then marks nothing it could not have marked anyway).
	 */
	public static function content_identity( RowRepository $rows, TableDef $table ): string {
		$hash = hash_init( 'sha256' );
		hash_update( $hash, 'content1:' . $table->columns()->fingerprint() . "\n" );

		if ( 0 !== $table->active_batch_id() ) {
			foreach ( $rows->stream( $table->id(), $table->active_batch_id() ) as $row ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Internal deterministic encoding of already-validated string cells (FileRefreshService::row_hash()'s precedent).
				hash_update( $hash, (string) json_encode( $row['data'] ) . "\n" );
			}
		}

		return hash_final( $hash );
	}

	/**
	 * Whether a sync of this table must compute content identities at all:
	 * only a table holding runnable recipes the AI surfaces accept. Every
	 * other table pays nothing.
	 */
	public static function wants_sync_identity( TableDef $table ): bool {
		return ! self::recipes( $table )->is_empty() && null === TableAsker::refusal( $table ) && array() !== self::recipes( $table )->runnable_ids( $table->columns() );
	}

	/**
	 * Called by `Sync\SyncRunner` after a SUCCESSFUL URL / JSON URL /
	 * TablePress sync with the content identity taken before it. Marks the
	 * runnable recipes for review ONLY when the identity moved -- an
	 * unchanged sync marks nothing. Like after_refresh(): no provider call,
	 * no network, a settings write at most.
	 *
	 * @return bool Whether any mark was written.
	 */
	public static function after_sync( TableRepository $tables, RowRepository $rows, int $table_id, string $before ): bool {
		if ( '' === $before ) {
			return false;
		}

		$fresh = $tables->find( $table_id );
		if ( null === $fresh || hash_equals( $before, self::content_identity( $rows, $fresh ) ) ) {
			return false;
		}

		return self::after_refresh( $tables, $fresh );
	}

	/**
	 * @throws ImportException For a table whose data never goes to a provider.
	 */
	private static function refuse_source( TableDef $table ): void {
		$refusal = TableAsker::refusal( $table );

		if ( null !== $refusal ) {
			throw new ImportException( esc_html( $refusal ) );
		}
	}

	private function current( TableDef $table ): TableDef {
		return $this->tables->find( $table->id() ) ?? $table;
	}

	/** @return list<array<string,mixed>> */
	private function fresh_view( TableDef $table ): array {
		return self::view( $this->current( $table ) );
	}

	private static function error_sentence( string $code ): string {
		switch ( $code ) {
			case CleaningRecipes::ERROR_FULL:
				/* translators: %d: maximum saved recipes per table. */
				return sprintf( __( 'A table can hold at most %d recipes. Delete one first.', '404ops-data-tables' ), CleaningRecipes::MAX );
			case CleaningRecipes::ERROR_NAME_EMPTY:
				return __( 'Give the recipe a name first.', '404ops-data-tables' );
			case CleaningRecipes::ERROR_NAME_LONG:
				/* translators: %d: maximum recipe name length in characters. */
				return sprintf( __( 'Keep the recipe name under %d characters.', '404ops-data-tables' ), CleaningRecipes::MAX_NAME );
			case CleaningRecipes::ERROR_NAME_TAKEN:
				return __( 'This table already has a recipe with that name.', '404ops-data-tables' );
			case CleaningRecipes::ERROR_INSTRUCTION_EMPTY:
				return __( 'Describe the transform in plain language first.', '404ops-data-tables' );
			case CleaningRecipes::ERROR_INSTRUCTION_LONG:
				/* translators: %d: maximum instruction length in characters. */
				return sprintf( __( 'Keep the instruction under %d characters.', '404ops-data-tables' ), CleaningRecipes::MAX_INSTRUCTION );
			case CleaningRecipes::ERROR_COLUMN_MISSING:
				return __( 'That column does not exist on this table.', '404ops-data-tables' );
			case CleaningRecipes::ERROR_COLUMN_NOT_TEXT:
				return __( 'Only text columns can be transformed with AI.', '404ops-data-tables' );
			case CleaningRecipes::ERROR_MISSING:
				return __( 'That recipe no longer exists. Reload the page to see the current list.', '404ops-data-tables' );
			case CleaningRecipes::ERROR_CHANGED:
				return __( 'This recipe was changed somewhere else since you opened it. Nothing was saved; reload the page to edit the current version.', '404ops-data-tables' );
		}

		return __( 'The recipe could not be saved. Reload the page and try again.', '404ops-data-tables' );
	}

	private static function broken_sentence( string $code, string $label ): string {
		if ( CleaningRecipes::BROKEN_COLUMN_RETYPED === $code ) {
			/* translators: %s: column label. */
			return sprintf( __( 'Cannot run: "%s" is no longer a text column.', '404ops-data-tables' ), $label );
		}

		/* translators: %s: column label. */
		return sprintf( __( 'Cannot run: the column "%s" was removed from this table.', '404ops-data-tables' ), $label );
	}
}
