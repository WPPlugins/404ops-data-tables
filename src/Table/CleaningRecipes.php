<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * A table's SAVED AI CLEANING RECIPES (dt#9, the "scheduled cleaning"
 * remainder): a name, the plain-language instruction and the text column
 * an AI column transform (`Ai\ColumnTransformer`) was previewed with, kept
 * so the admin can PROPOSE the same clean-up again on demand.
 *
 * A RECIPE IS NEVER APPLIED BY ITSELF. It stores what to ask, not what to
 * write: running one re-enters the transform's own propose -> preview ->
 * explicit-apply flow, and the apply is the transform's CAS-pinned row
 * write. Nothing here can change a cell. After a refresh replaces rows, the
 * table is only MARKED "recipes to review" (the `PENDING` id list) -- no
 * provider call happens at refresh time. `docs/ai-cleaning-recipes.md` has
 * the product decision.
 *
 * STORED IN TABLE SETTINGS (`ai_recipes`, `ai_recipes_pending`), written
 * only through `TableRepository::mutate_cleaning_recipes()`. Like the
 * hidden-row set, an ordinary editor save can neither erase nor resurrect
 * them. A table template never carries them (not in
 * `Template::SETTING_KEYS`; `TemplateTest`'s OUT list pins it): a recipe
 * names a column KEY, which is per-table identity. They live in the table
 * row, so deleting the table or uninstalling removes them.
 *
 * BOUNDED: at most MAX recipes per table, names up to MAX_NAME characters,
 * instructions up to MAX_INSTRUCTION (the transform's own bound, which an
 * integration test pins equal). A write past a bound is REFUSED with a
 * named reason, never truncated. Reads re-normalize: a malformed stored
 * entry is dropped, never repaired into something nobody saved.
 *
 * EDITED IN PLACE (dt#29): `with_edit()` replaces a recipe's name, column
 * and instruction under the same content bounds, keeping its id (and so its
 * review mark), pinned to `revision()` -- a short hash of what the recipe
 * stores, which the editor names back -- so an edit from a stale screen is
 * refused (ERROR_CHANGED), never merged. Like a save, an edit asks nothing of
 * the AI and writes no row.
 *
 * BROKEN, NEVER AUTO-CLEANED. A recipe whose column was removed, or is no
 * longer a text column, is reported broken with the reason (`broken()`) and
 * cannot run. It stays listed until the admin deletes it: silently dropping
 * it would lose the instruction they wrote without telling them.
 *
 * Pure PHP, no WordPress dependency -- unit tested as a bare TestCase like
 * the rest of this namespace. Reasons are codes; the WordPress tier
 * (`Ai\RecipeBook`) turns them into sentences.
 *
 * @since 3.27.0
 */
final class CleaningRecipes {

	/** Recipes per table. */
	public const MAX = 10;

	/** Longest recipe name, in characters. */
	public const MAX_NAME = 80;

	/** Longest instruction, in characters -- `Ai\ColumnTransformer::MAX_INSTRUCTION`. */
	public const MAX_INSTRUCTION = 300;

	/** Longest remembered column label, in characters (display only). */
	public const MAX_LABEL = 200;

	/** The table-settings key the recipes are stored under. */
	public const SETTING = 'ai_recipes';

	/** The table-settings key of the "to review after refresh" recipe ids. */
	public const PENDING = 'ai_recipes_pending';

	public const ERROR_FULL              = 'full';
	public const ERROR_NAME_EMPTY        = 'name_empty';
	public const ERROR_NAME_LONG         = 'name_long';
	public const ERROR_NAME_TAKEN        = 'name_taken';
	public const ERROR_INSTRUCTION_EMPTY = 'instruction_empty';
	public const ERROR_INSTRUCTION_LONG  = 'instruction_long';
	public const ERROR_COLUMN_MISSING    = 'column_missing';
	public const ERROR_COLUMN_NOT_TEXT   = 'column_not_text';
	public const ERROR_BAD_ID            = 'bad_id';
	public const ERROR_MISSING           = 'missing';
	public const ERROR_CHANGED           = 'changed';

	public const BROKEN_COLUMN_REMOVED = 'column_removed';
	public const BROKEN_COLUMN_RETYPED = 'column_retyped';

	/** @var list<array{id:string,name:string,column:string,label:string,instruction:string}> */
	private array $recipes;

	/**
	 * @param list<array{id:string,name:string,column:string,label:string,instruction:string}> $recipes Already normalized.
	 */
	private function __construct( array $recipes ) {
		$this->recipes = $recipes;
	}

	/**
	 * Reads stored JSON (or any untrusted value) back into a recipe list.
	 * Entries that are not well-formed recipes are dropped; a repeated id or
	 * name keeps its first entry; entries past MAX are dropped.
	 *
	 * @param mixed $raw The stored value.
	 */
	public static function from_array( $raw ): self {
		if ( ! is_array( $raw ) ) {
			return new self( array() );
		}

		$recipes = array();
		$ids     = array();
		$names   = array();

		foreach ( $raw as $entry ) {
			if ( count( $recipes ) >= self::MAX ) {
				break;
			}

			$recipe = self::normalize( $entry );

			if ( null === $recipe || isset( $ids[ $recipe['id'] ] ) || isset( $names[ self::name_key( $recipe['name'] ) ] ) ) {
				continue;
			}

			$ids[ $recipe['id'] ]                       = true;
			$names[ self::name_key( $recipe['name'] ) ] = true;
			$recipes[]                                  = $recipe;
		}

		return new self( $recipes );
	}

	/**
	 * @param mixed $entry
	 * @return array{id:string,name:string,column:string,label:string,instruction:string}|null
	 */
	private static function normalize( $entry ): ?array {
		if ( ! is_array( $entry ) ) {
			return null;
		}

		$id          = is_string( $entry['id'] ?? null ) ? $entry['id'] : '';
		$name        = is_string( $entry['name'] ?? null ) ? self::clean( $entry['name'] ) : '';
		$column      = is_string( $entry['column'] ?? null ) ? $entry['column'] : '';
		$label       = is_string( $entry['label'] ?? null ) ? self::clean( $entry['label'] ) : '';
		$instruction = is_string( $entry['instruction'] ?? null ) ? self::clean( $entry['instruction'] ) : '';

		if ( ! self::valid_id( $id ) || ! self::valid_column_key( $column ) ) {
			return null;
		}

		if ( '' === $name || mb_strlen( $name ) > self::MAX_NAME || '' === $instruction || mb_strlen( $instruction ) > self::MAX_INSTRUCTION ) {
			return null;
		}

		return array(
			'id'          => $id,
			'name'        => $name,
			'column'      => $column,
			'label'       => mb_substr( '' === $label ? $column : $label, 0, self::MAX_LABEL ),
			'instruction' => $instruction,
		);
	}

	/** A recipe id: 6-16 lowercase letters and digits. */
	public static function valid_id( string $id ): bool {
		return 1 === preg_match( '/^[a-z0-9]{6,16}$/', $id );
	}

	/** A column key as `ColumnSet` mints them (`c1`, `c12`...), bounded. */
	private static function valid_column_key( string $key ): bool {
		return 1 === preg_match( '/^[a-z0-9_]{1,64}$/', $key );
	}

	/** Trims and collapses whitespace runs (control characters included). */
	private static function clean( string $text ): string {
		return trim( (string) preg_replace( '/[\s\x00-\x1F\x7F]+/u', ' ', $text ) );
	}

	/** Names are unique per table, case-insensitively. */
	private static function name_key( string $name ): string {
		return mb_strtolower( $name );
	}

	/**
	 * Why a NEW recipe may not be added, or null when it may. Checked in
	 * this order: the per-table bound, the name, the instruction, then the
	 * column against the table's CURRENT columns (it must exist and be a
	 * text column -- the only kind the transform rewrites).
	 *
	 * @param string    $name        Already sanitized by the caller.
	 * @param string    $column_key  The column the transform was previewed on.
	 * @param string    $instruction Already sanitized by the caller.
	 * @param ColumnSet $columns     The table's current columns.
	 */
	public function refusal( string $name, string $column_key, string $instruction, ColumnSet $columns ): ?string {
		if ( count( $this->recipes ) >= self::MAX ) {
			return self::ERROR_FULL;
		}

		return $this->content_refusal( $name, $column_key, $instruction, $columns, '' );
	}

	/**
	 * The bounds every recipe's CONTENT must meet, for a new recipe and for
	 * an edit alike -- the name (unique among the OTHER recipes: an edit
	 * that keeps its own name is not a clash), the instruction, then the
	 * column against the table's current columns.
	 *
	 * @param string $except_id The recipe being edited ('' for a new one).
	 */
	private function content_refusal( string $name, string $column_key, string $instruction, ColumnSet $columns, string $except_id ): ?string {
		$name        = self::clean( $name );
		$instruction = self::clean( $instruction );

		if ( '' === $name ) {
			return self::ERROR_NAME_EMPTY;
		}

		if ( mb_strlen( $name ) > self::MAX_NAME ) {
			return self::ERROR_NAME_LONG;
		}

		foreach ( $this->recipes as $recipe ) {
			if ( $recipe['id'] !== $except_id && self::name_key( $recipe['name'] ) === self::name_key( $name ) ) {
				return self::ERROR_NAME_TAKEN;
			}
		}

		if ( '' === $instruction ) {
			return self::ERROR_INSTRUCTION_EMPTY;
		}

		if ( mb_strlen( $instruction ) > self::MAX_INSTRUCTION ) {
			return self::ERROR_INSTRUCTION_LONG;
		}

		$column = self::valid_column_key( $column_key ) ? $columns->get( $column_key ) : null;

		if ( null === $column ) {
			return self::ERROR_COLUMN_MISSING;
		}

		if ( ColumnType::TEXT !== $column->type() ) {
			return self::ERROR_COLUMN_NOT_TEXT;
		}

		return null;
	}

	/**
	 * The list with one new recipe appended, or the refusal code. The id is
	 * minted by the caller (the WordPress tier has the random source) and
	 * must be well-formed and unused.
	 *
	 * @return self|string
	 */
	public function with_recipe( string $id, string $name, string $column_key, string $instruction, ColumnSet $columns ) {
		$refusal = $this->refusal( $name, $column_key, $instruction, $columns );

		if ( null !== $refusal ) {
			return $refusal;
		}

		if ( ! self::valid_id( $id ) || null !== $this->find( $id ) ) {
			return self::ERROR_BAD_ID;
		}

		$column = $columns->get( $column_key );

		$recipes   = $this->recipes;
		$recipes[] = array(
			'id'          => $id,
			'name'        => self::clean( $name ),
			'column'      => $column_key,
			'label'       => mb_substr( null === $column ? $column_key : self::clean( $column->label() ), 0, self::MAX_LABEL ),
			'instruction' => self::clean( $instruction ),
		);

		return new self( $recipes );
	}

	/**
	 * The recipe's content revision: a short hash of exactly what it stores.
	 * The editor names it back on an edit -- the compare-and-swap that keeps
	 * an edit made from a stale screen (another tab, another admin) from
	 * silently overwriting a newer version of the same recipe.
	 *
	 * @param array{id:string,name:string,column:string,label:string,instruction:string} $recipe
	 */
	public static function revision( array $recipe ): string {
		return substr( hash( 'sha256', 'recipe1:' . $recipe['id'] . "\0" . $recipe['name'] . "\0" . $recipe['column'] . "\0" . $recipe['instruction'] ), 0, 16 );
	}

	/**
	 * The list with recipe $id edited IN PLACE -- its name, column and
	 * instruction replaced, its id (and so its review mark) kept -- or the
	 * refusal code. Refused when the recipe is gone (ERROR_MISSING), when
	 * it changed since the editor read it ($expect_revision no longer
	 * matches: ERROR_CHANGED), and on every content bound a new recipe
	 * meets. An edit writes the recipe only: like a save, it asks nothing
	 * of the AI and writes no row.
	 *
	 * @return self|string
	 */
	public function with_edit( string $id, string $expect_revision, string $name, string $column_key, string $instruction, ColumnSet $columns ) {
		$current = $this->find( $id );

		if ( null === $current ) {
			return self::ERROR_MISSING;
		}

		if ( ! hash_equals( self::revision( $current ), $expect_revision ) ) {
			return self::ERROR_CHANGED;
		}

		$refusal = $this->content_refusal( $name, $column_key, $instruction, $columns, $id );

		if ( null !== $refusal ) {
			return $refusal;
		}

		$column  = $columns->get( $column_key );
		$recipes = array();
		foreach ( $this->recipes as $recipe ) {
			if ( $recipe['id'] === $id ) {
				$recipe = array(
					'id'          => $id,
					'name'        => self::clean( $name ),
					'column'      => $column_key,
					'label'       => mb_substr( null === $column ? $column_key : self::clean( $column->label() ), 0, self::MAX_LABEL ),
					'instruction' => self::clean( $instruction ),
				);
			}
			$recipes[] = $recipe;
		}

		return new self( $recipes );
	}

	/** The list without the recipe $id (the same instance when it is absent). */
	public function without( string $id ): self {
		$kept = array_values(
			array_filter(
				$this->recipes,
				static fn( array $recipe ): bool => $recipe['id'] !== $id
			)
		);

		return count( $kept ) === count( $this->recipes ) ? $this : new self( $kept );
	}

	/**
	 * @return array{id:string,name:string,column:string,label:string,instruction:string}|null
	 */
	public function find( string $id ): ?array {
		foreach ( $this->recipes as $recipe ) {
			if ( $recipe['id'] === $id ) {
				return $recipe;
			}
		}

		return null;
	}

	/**
	 * Why the recipe cannot run against these columns, or null when it can:
	 * its column was removed, or it is no longer a text column.
	 *
	 * @param array{column:string} $recipe
	 */
	public static function broken( array $recipe, ColumnSet $columns ): ?string {
		$column = $columns->get( $recipe['column'] );

		if ( null === $column ) {
			return self::BROKEN_COLUMN_REMOVED;
		}

		if ( ColumnType::TEXT !== $column->type() ) {
			return self::BROKEN_COLUMN_RETYPED;
		}

		return null;
	}

	/**
	 * The ids of the recipes that can run against these columns: the ones a
	 * refresh marks for review. A broken recipe is never marked -- it could
	 * not be run to clear the mark.
	 *
	 * @return list<string>
	 */
	public function runnable_ids( ColumnSet $columns ): array {
		$ids = array();

		foreach ( $this->recipes as $recipe ) {
			if ( null === self::broken( $recipe, $columns ) ) {
				$ids[] = $recipe['id'];
			}
		}

		return $ids;
	}

	/**
	 * Reads the stored pending-review list back against this recipe list:
	 * only ids of recipes that still exist survive, each once, in recipe
	 * order -- so deleting a recipe drops its mark with it.
	 *
	 * @param mixed $raw The stored value.
	 * @return list<string>
	 */
	public function pending( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$wanted = array();
		foreach ( $raw as $id ) {
			if ( is_string( $id ) ) {
				$wanted[ $id ] = true;
			}
		}

		$ids = array();
		foreach ( $this->recipes as $recipe ) {
			if ( isset( $wanted[ $recipe['id'] ] ) ) {
				$ids[] = $recipe['id'];
			}
		}

		return $ids;
	}

	public function is_empty(): bool {
		return array() === $this->recipes;
	}

	public function count(): int {
		return count( $this->recipes );
	}

	/**
	 * @return list<array{id:string,name:string,column:string,label:string,instruction:string}>
	 */
	public function to_array(): array {
		return $this->recipes;
	}
}
