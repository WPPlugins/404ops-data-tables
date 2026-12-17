<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Saved views (issue dt#19's named boundary): admin-authored, table-global
 * NAMED query views -- a validated filter set, a sort, and a column
 * visibility subset -- stored per table in the settings JSON (the
 * conditional-formatting / filter-presets precedent) and applied by the
 * public embed's view selector.
 *
 * ONE VALIDATION PATH. Every condition set a view may carry is validated
 * through `FilterGrammar::conditions_node()` -- the exact validation the
 * server-mode page route enforces on the visitor's own request body. A view
 * that saves is by construction a view the route accepts, and because the
 * route re-validates EVERY request parameter at request time (whatever the
 * client claims sent it), a saved view can never smuggle an unvalidated
 * query: the selector only ever programs the same builder/sort state a
 * visitor could have built by hand, and the wire query it produces crosses
 * the same grammar as any other.
 *
 * THE THREE READS, each for one surface:
 *  - `sanitize_for()`   -- the editor's save path (Admin\TableEditorSaveHandler).
 *  - `selector_views()` -- the render path: only views that STILL resolve
 *    against the table's CURRENT columns reach the public selector. A view
 *    whose column was later removed or hidden is skipped there -- named
 *    honestly in the admin by `broken_views()`, never fatal anywhere.
 *  - `broken_views()`   -- the editor's flagging path (Admin\DisplayTab).
 *
 * THE STORED SHAPE is the wire shape ({column, op, value} lists, an all/any
 * combine, {column, direction} sorts, a visible-column subset), exactly what
 * the client's builder and the page route already speak -- no second
 * vocabulary is introduced that could drift from either.
 *
 * @since 3.3.0
 */
final class SavedViews {

	public const SETTING_KEY = 'saved_views';
	public const MAX_VIEWS   = 20;
	public const MAX_NAME    = 64;
	/** The page route's own sort bound (`Frontend\PageController::parameters()`). */
	public const MAX_SORTS = 3;

	/**
	 * The stored list, defensively typed: whatever the settings JSON carries,
	 * only well-shaped view arrays come back, bounded, in stored order. A
	 * corrupted store degrades to fewer views, never to a fatal.
	 *
	 * @param TableDef $table The table whose views are read.
	 * @return list<array{name:string,combine:string,conditions:list<array{column:string,op:string,value:string}>,sorts:list<array{column:string,direction:string}>,columns:list<string>}>
	 */
	public static function stored( TableDef $table ): array {
		$raw = $table->settings()[ self::SETTING_KEY ] ?? array();
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$views = array();
		foreach ( $raw as $entry ) {
			if ( count( $views ) >= self::MAX_VIEWS || ! is_array( $entry ) ) {
				continue;
			}
			$name  = isset( $entry['name'] ) && is_string( $entry['name'] ) ? $entry['name'] : '';
			$shape = isset( $entry['conditions'] ) && is_array( $entry['conditions'] ) ? array_values( $entry['conditions'] ) : array();
			$sorts = isset( $entry['sorts'] ) && is_array( $entry['sorts'] ) ? array_values( $entry['sorts'] ) : array();
			$cols  = isset( $entry['columns'] ) && is_array( $entry['columns'] ) ? array_values( $entry['columns'] ) : array();
			// A view with NO name, or nothing left of any part after the
			// defensive typing, is not a view: a corrupt store entry degrades
			// to absence (the next editor save cleans it), never to a fatal
			// and never to a selector option that does nothing.
			if ( '' === $name ) {
				continue;
			}
			$conditions  = self::wire_conditions( $shape );
			$typed_sorts = self::wire_sorts( $sorts );
			$typed_cols  = self::wire_columns( $cols );
			if ( array() === $conditions && array() === $typed_sorts && array() === $typed_cols ) {
				continue;
			}
			$views[] = array(
				'name'       => $name,
				'combine'    => ( isset( $entry['combine'] ) && FilterGrammar::COMBINE_ANY === $entry['combine'] ) ? FilterGrammar::COMBINE_ANY : FilterGrammar::COMBINE_ALL,
				'conditions' => $conditions,
				'sorts'      => $typed_sorts,
				'columns'    => $typed_cols,
			);
		}

		return $views;
	}

	/**
	 * The editor's save path: sanitises the Display tab's `saved_views` POST
	 * subtree into the stored list. Rules, in the tab's own atomic-silence
	 * idiom (what the reloaded form shows afterwards is exactly what kept):
	 *
	 *  - a `remove`-flagged entry is the delete control -- gone, wholesale;
	 *  - a name that is empty or over `MAX_NAME` drops the view;
	 *  - names are UNIQUE per table: the FIRST view carrying a name keeps it,
	 *    a later same-named one is dropped (compared case-insensitively, the
	 *    way a visitor scanning the selector reads them);
	 *  - condition rows survive the same leaf rules the presets' sanitizer
	 *    applies, and the WHOLE set must then pass
	 *    `FilterGrammar::conditions_node()` -- the route's own validation. A
	 *    view whose set the grammar refuses is dropped, so nothing that the
	 *    visitor-facing path would reject can ever be stored;
	 *  - sorts name only VISIBLE, SORTABLE columns (the route's own rule),
	 *    directions are asc/desc, a column sorts once, at most `MAX_SORTS`;
	 *  - the column subset keeps only VISIBLE column keys, in the table's own
	 *    column order; an empty or all-columns answer stores as [] (no
	 *    narrowing -- a view never stores a list that hides nothing);
	 *  - a view must DO something: at least one condition, one sort, or a
	 *    non-empty column subset; a view that filters nothing, sorts nothing
	 *    and narrows nothing is noise and drops;
	 *  - at most `MAX_VIEWS` survive, in submission order.
	 *
	 * @param TableDef $table The table whose views are saved.
	 * @param mixed    $raw   The untrusted `settings[saved_views]` POST subtree.
	 * @return list<array{name:string,combine:string,conditions:list<array{column:string,op:string,value:string}>,sorts:list<array{column:string,direction:string}>,columns:list<string>}>
	 */
	public static function sanitize_for( TableDef $table, $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$columns = FilterGrammar::visible_columns( $table );
		$views   = array();
		$seen    = array();
		foreach ( $raw as $entry ) {
			if ( count( $views ) >= self::MAX_VIEWS || ! is_array( $entry ) || ! empty( $entry['remove'] ) ) {
				continue;
			}

			// No separate trim(): sanitize_text_field() already collapses
			// whitespace and trims, so a name of nothing but spaces arrives
			// as '' -- the same rule save_name() applies to the table name.
			$name = isset( $entry['name'] ) ? sanitize_text_field( (string) $entry['name'] ) : '';
			if ( '' === $name || strlen( $name ) > self::MAX_NAME ) {
				continue;
			}
			$key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name ) : strtolower( $name );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}

			$combine = ( isset( $entry['combine'] ) && FilterGrammar::COMBINE_ANY === $entry['combine'] ) ? FilterGrammar::COMBINE_ANY : FilterGrammar::COMBINE_ALL;
			$kept    = array();
			$rows    = isset( $entry['conditions'] ) && is_array( $entry['conditions'] ) ? $entry['conditions'] : array();
			foreach ( $rows as $row ) {
				if ( count( $kept ) >= FilterGrammar::MAX_CONDITIONS || ! is_array( $row ) || ! empty( $row['remove'] ) ) {
					continue;
				}
				$column_key = isset( $row['column'] ) ? sanitize_key( (string) $row['column'] ) : '';
				// NOT sanitize_key(): the operator vocabulary is case-sensitive
				// ('startsWith'), and the is_client_operator() whitelist below
				// IS the sanitization -- the presets' rule, verbatim.
				$op    = isset( $row['op'] ) && is_string( $row['op'] ) ? $row['op'] : '';
				$value = isset( $row['value'] ) ? sanitize_text_field( (string) $row['value'] ) : '';
				if ( '' === $column_key || strlen( $column_key ) > FilterGrammar::MAX_COLUMN_CHARS || ! isset( $columns[ $column_key ] ) ) {
					continue;
				}
				if ( ! FilterGrammar::is_client_operator( $op, $columns[ $column_key ]->type() ) ) {
					continue;
				}
				if ( '' === $value || strlen( $value ) > FilterGrammar::MAX_VALUE_CHARS ) {
					continue;
				}
				$kept[] = array(
					'column' => $column_key,
					'op'     => $op,
					'value'  => $value,
				);
			}

			// THE SAME VALIDATION THE ROUTE RUNS. The row loop above kept only
			// well-formed rows; this call is the grammar's own verdict on the
			// set as a whole (count, combine, whitelist, menus, bounds). If
			// the two ever disagree, the grammar wins and the view is dropped:
			// a saved view must be, by construction, a query the route accepts.
			if ( array() !== $kept ) {
				try {
					FilterGrammar::conditions_node( $table, $kept, $combine );
				} catch ( QueryException $error ) {
					continue;
				}
			}

			$sorts     = array();
			$raw_sorts = isset( $entry['sorts'] ) && is_array( $entry['sorts'] ) ? array_values( $entry['sorts'] ) : array();
			foreach ( $raw_sorts as $sort ) {
				if ( count( $sorts ) >= self::MAX_SORTS || ! is_array( $sort ) ) {
					continue;
				}
				$column_key = isset( $sort['column'] ) ? sanitize_key( (string) $sort['column'] ) : '';
				$direction  = isset( $sort['direction'] ) && 'desc' === $sort['direction'] ? 'desc' : 'asc';
				$column     = '' === $column_key ? null : ( $columns[ $column_key ] ?? null );
				if ( null === $column || ! $column->is_sortable() ) {
					continue;
				}
				if ( in_array( $column_key, array_column( $sorts, 'column' ), true ) ) {
					continue;
				}
				$sorts[] = array(
					'column'    => $column_key,
					'direction' => $direction,
				);
			}

			$subset      = array();
			$raw_columns = isset( $entry['columns'] ) && is_array( $entry['columns'] ) ? $entry['columns'] : array();
			foreach ( array_keys( $raw_columns ) as $column_key ) {
				$column_key = sanitize_key( (string) $column_key );
				if ( '' !== $column_key && isset( $columns[ $column_key ] ) ) {
					$subset[ $column_key ] = true;
				}
			}
			// Store the subset in the TABLE's column order, and only when it
			// actually narrows: an empty answer and a "show everything"
			// answer are the same fact, so they store the same way -- [].
			$columns_list = array();
			foreach ( array_keys( $columns ) as $column_key ) {
				if ( isset( $subset[ $column_key ] ) ) {
					$columns_list[] = $column_key;
				}
			}
			if ( count( $columns_list ) === count( $columns ) ) {
				$columns_list = array();
			}

			if ( array() === $kept && array() === $sorts && array() === $columns_list ) {
				continue;
			}

			$seen[ $key ] = true;
			$views[]      = array(
				'name'       => $name,
				'combine'    => $combine,
				'conditions' => $kept,
				'sorts'      => $sorts,
				'columns'    => $columns_list,
			);
		}

		return $views;
	}

	/**
	 * ONE view in the WIRE shape ({name, combine, conditions[], sorts[],
	 * columns: list of keys}), through `sanitize_for()` -- the editor's own
	 * save grammar -- and ATOMIC (dt#29): `sanitize_for()` drops a single bad
	 * condition row or sort and keeps the rest, which is right for a form the
	 * admin is looking at, but a view arriving whole from somewhere else (a
	 * template being applied, a visitor's private view) is a named whole, so
	 * if anything it carried was dropped the answer is NULL rather than a
	 * different query under the same name. A column subset naming every
	 * visible column is the same fact as no narrowing ([]), not a drop.
	 *
	 * @since 3.28.0
	 * @param TableDef            $table The table the view must suit.
	 * @param array<string,mixed> $view  The candidate view, wire shape.
	 * @return array{name:string,combine:string,conditions:list<array{column:string,op:string,value:string}>,sorts:list<array{column:string,direction:string}>,columns:list<string>}|null
	 */
	public static function sanitize_one( TableDef $table, array $view ): ?array {
		$form            = $view;
		$asked_columns   = is_array( $view['columns'] ?? null ) ? array_values( $view['columns'] ) : array();
		$form['columns'] = array();
		foreach ( $asked_columns as $key ) {
			if ( is_string( $key ) ) {
				$form['columns'][ $key ] = '1';
			}
		}

		$kept = self::sanitize_for( $table, array( $form ) );
		if ( 1 !== count( $kept ) ) {
			return null;
		}
		$one = $kept[0];

		$visible = count( FilterGrammar::visible_columns( $table ) );
		$asked   = count( array_unique( array_filter( $asked_columns, 'is_string' ) ) );
		if ( count( $one['conditions'] ) !== count( is_array( $view['conditions'] ?? null ) ? $view['conditions'] : array() )
			|| count( $one['sorts'] ) !== count( is_array( $view['sorts'] ?? null ) ? $view['sorts'] : array() )
			|| count( $one['columns'] ) !== ( $asked === $visible ? 0 : $asked ) ) {
			return null;
		}

		return $one;
	}

	/**
	 * The render path: the views the PUBLIC selector may offer -- every stored
	 * view that STILL resolves against the table's CURRENT columns. A view
	 * referencing a column that was later removed or hidden (or whose operator
	 * a type change took off the menu) is skipped here: the selector never
	 * offers a query the route would refuse, and `broken_views()` is where the
	 * admin is told why.
	 *
	 * @param TableDef $table The table being rendered.
	 * @return list<array{name:string,combine:string,conditions:list<array{column:string,op:string,value:string}>,sorts:list<array{column:string,direction:string}>,columns:list<string>}>
	 */
	public static function selector_views( TableDef $table ): array {
		$out = array();
		foreach ( self::stored( $table ) as $view ) {
			if ( null === self::broken_reason( $table, $view ) ) {
				$out[] = $view;
			}
		}
		return $out;
	}

	/**
	 * The editor's flagging path: every stored view that no longer resolves,
	 * named by its stored name, with the honest reason -- the repair context,
	 * kept stored and shown, exactly like the child-link warning's stance.
	 *
	 * @param TableDef $table The table being edited.
	 * @return array<string,string> View name => admin-facing reason.
	 */
	public static function broken_views( TableDef $table ): array {
		$out = array();
		foreach ( self::stored( $table ) as $view ) {
			$reason = self::broken_reason( $table, $view );
			if ( null !== $reason ) {
				$out[ $view['name'] ] = $reason;
			}
		}
		return $out;
	}

	/**
	 * Why THIS view cannot serve against the table's CURRENT columns, for the
	 * admin to read -- or null when it still can. Named, never fatal: the
	 * caller decides whether the view is skipped (selector) or flagged
	 * (editor). The view is whatever the caller holds -- a `stored()` entry
	 * or any array that claims the same keys -- and every part is typed
	 * defensively here, because this method is exactly the one that answers
	 * "is this stored shape still trustworthy?".
	 *
	 * @param TableDef             $table The table the view would filter.
	 * @param array<string,mixed>  $view  A stored view (name/combine/conditions/sorts/columns).
	 */
	public static function broken_reason( TableDef $table, array $view ): ?string {
		$columns    = FilterGrammar::visible_columns( $table );
		$conditions = self::wire_conditions( is_array( $view['conditions'] ?? null ) ? array_values( $view['conditions'] ) : array() );

		// A condition naming a column that is gone or hidden is the common
		// breakage, so it is named FIRST and by the column's stored key.
		foreach ( $conditions as $condition ) {
			$column = $columns[ $condition['column'] ] ?? null;
			if ( null === $column ) {
				return sprintf(
					/* translators: 1: the stored column key the view filters by. */
					__( 'It filters by column “%1$s”, which no longer exists on this table (or is hidden).', '404ops-data-tables' ),
					$condition['column']
				);
			}
			if ( ! FilterGrammar::is_client_operator( $condition['op'], $column->type() ) ) {
				return sprintf(
					/* translators: 1: the stored column key, 2: the column's current type. */
					__( 'Its “%1$s” condition is no longer offered for that column (now %2$s).', '404ops-data-tables' ),
					$condition['column'],
					$column->type()
				);
			}
		}

		// The grammar's own verdict on the whole set -- catches count, value
		// and combine drift that the per-condition walk cannot name.
		if ( array() !== $conditions ) {
			try {
				FilterGrammar::conditions_node( $table, $conditions, is_string( $view['combine'] ?? null ) ? $view['combine'] : FilterGrammar::COMBINE_ALL );
			} catch ( QueryException $error ) {
				return __( 'Its saved conditions no longer pass the table’s filter rules.', '404ops-data-tables' );
			}
		}

		foreach ( self::wire_sorts( is_array( $view['sorts'] ?? null ) ? array_values( $view['sorts'] ) : array() ) as $sort ) {
			$column = $columns[ $sort['column'] ] ?? null;
			if ( null === $column ) {
				return sprintf(
					/* translators: 1: the stored column key the view sorts by. */
					__( 'It sorts by column “%1$s”, which no longer exists on this table (or is hidden).', '404ops-data-tables' ),
					$sort['column']
				);
			}
			if ( ! $column->is_sortable() ) {
				return sprintf(
					/* translators: 1: the stored column key the view sorts by. */
					__( 'It sorts by column “%1$s”, which is no longer sortable.', '404ops-data-tables' ),
					$sort['column']
				);
			}
		}

		foreach ( self::wire_columns( is_array( $view['columns'] ?? null ) ? array_values( $view['columns'] ) : array() ) as $column_key ) {
			if ( ! isset( $columns[ $column_key ] ) ) {
				return sprintf(
					/* translators: 1: the stored column key the view shows. */
					__( 'It shows column “%1$s”, which no longer exists on this table (or is hidden).', '404ops-data-tables' ),
					$column_key
				);
			}
		}

		return null;
	}

	/**
	 * The wire condition shape, defensively typed leaf by leaf. Whatever the
	 * settings JSON carries, only {column, op, value} string triples come
	 * back -- the shape FilterGrammar and the client's builder both speak.
	 *
	 * @param array<int,mixed> $rows Raw condition rows.
	 * @return list<array{column:string,op:string,value:string}>
	 */
	private static function wire_conditions( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$column = isset( $row['column'] ) && is_string( $row['column'] ) ? $row['column'] : '';
			$op     = isset( $row['op'] ) && is_string( $row['op'] ) ? $row['op'] : '';
			$value  = isset( $row['value'] ) && is_string( $row['value'] ) ? $row['value'] : '';
			if ( '' === $column || '' === $op || '' === $value ) {
				continue;
			}
			$out[] = array(
				'column' => $column,
				'op'     => $op,
				'value'  => $value,
			);
		}
		return $out;
	}

	/**
	 * The wire sort shape, defensively typed: {column, direction} pairs with
	 * a closed direction enum, a column sorting at most once, bounded.
	 *
	 * @param array<int,mixed> $rows Raw sort rows.
	 * @return list<array{column:string,direction:string}>
	 */
	private static function wire_sorts( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( count( $out ) >= self::MAX_SORTS || ! is_array( $row ) ) {
				continue;
			}
			$column = isset( $row['column'] ) && is_string( $row['column'] ) ? $row['column'] : '';
			if ( '' === $column || in_array( $column, array_column( $out, 'column' ), true ) ) {
				continue;
			}
			$out[] = array(
				'column'    => $column,
				'direction' => ( isset( $row['direction'] ) && 'desc' === $row['direction'] ) ? 'desc' : 'asc',
			);
		}
		return $out;
	}

	/**
	 * The shown-column subset, defensively typed and de-duplicated.
	 *
	 * @param array<int,mixed> $keys Raw column keys.
	 * @return list<string>
	 */
	private static function wire_columns( array $keys ): array {
		$out = array();
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || '' === $key || in_array( $key, $out, true ) ) {
				continue;
			}
			$out[] = $key;
		}
		return $out;
	}
}
