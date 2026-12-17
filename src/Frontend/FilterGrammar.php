<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\SearchProjection;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The one grammar spoken by every side of the dt#7 filter builder.
 *
 * Three independent consumers share this class so they CANNOT drift:
 *  - `Frontend\PageController` (the server-mode page route) validates the
 *    visitor's conditions and turns them into the typed query the index
 *    answers;
 *  - `Admin\TableEditorSaveHandler` sanitises saved filter sets through the
 *    SAME validation, so a preset that saves is a preset the route accepts;
 *  - `assets/js/table.js` mirrors the operator menus and sends its
 *    conditions in this class's wire shape (pinned by tests/js and by
 *    `PageControllerTest`'s fixture-agreement cases).
 *
 * THE OPERATOR SET is deliberately the INTERSECTION of what the client
 * builder can express and what `Data\QuerySpec`/`QueryPlan`'s closed
 * comparison set can answer exactly: text columns get contains / equals /
 * startsWith (the typed index's `contains` / `eq` / `prefix`), numeric-family
 * columns (number, currency, date, time) get eq / gt / gte / lt / lte. The
 * client-only emptiness and does-not-contain operators have NO typed
 * comparison on the server -- the index grammar is monotone (and/or over
 * positives, see QueryPlan's token stack) -- so they stay client-mode
 * features and are REJECTED here rather than approximated. An operator that
 * cannot be answered identically must not be answered at all: the two code
 * paths "must not disagree about semantics" (dt#7 completion slice).
 *
 * VALUES CROSS THE WIRE RAW. A numeric-family operand travels as the
 * visitor's typed text ("20", "2024-03-01", "09:30") and
 * `Data\QueryValue::normalize()` converts it to the index's units (minor
 * units for currency, YYYYMMDD for dates, seconds since midnight for times)
 * -- the same conversions `table.js`'s rangeInputValue() applies for local
 * evaluation, which is exactly how the server and the client stay in
 * agreement on a fixture table without either side converting twice.
 *
 * @since 1.9.0
 */
final class FilterGrammar {

	public const MAX_CONDITIONS    = 8;
	public const MAX_PRESETS       = 4;
	public const MAX_COLUMN_CHARS  = 64;
	public const MAX_VALUE_CHARS   = 191;
	public const MAX_SEARCH_CHARS  = 191;
	public const MAX_PRESET_NAME   = 64;
	public const COMBINE_ALL       = 'all';
	public const COMBINE_ANY       = 'any';
	public const PROJECTION_FAMILY = 'server-page-v1';

	/** Text-family operator menu, wire names first (client) => typed name (index). */
	private const TEXT_OPERATORS = array(
		'contains'   => 'contains',
		'equals'     => 'eq',
		'startsWith' => 'prefix',
	);

	/** Numeric-family operator menu, wire names first (client) => typed name (index). */
	private const NUMERIC_OPERATORS = array(
		'eq'  => 'eq',
		'gt'  => 'gt',
		'gte' => 'gte',
		'lt'  => 'lt',
		'lte' => 'lte',
	);

	/**
	 * The operator menu a column's type family offers -- the SAME list the
	 * client builder shows in server mode and the editor shows for saved
	 * filter sets. Order is the display order.
	 *
	 * @return list<string>
	 */
	public static function client_operators( string $type ): array {
		$menu = ColumnType::is_numeric( $type ) ? self::NUMERIC_OPERATORS : self::TEXT_OPERATORS;
		return array_keys( $menu );
	}

	/** Whether $op is offered for a column of $type. */
	public static function is_client_operator( string $op, string $type ): bool {
		$menu = ColumnType::is_numeric( $type ) ? self::NUMERIC_OPERATORS : self::TEXT_OPERATORS;
		return isset( $menu[ $op ] );
	}

	/**
	 * The typed-index operator a wire operator resolves to, or null when the
	 * operator is not offered for that type family.
	 */
	public static function typed_operator( string $op, string $type ): ?string {
		$menu = ColumnType::is_numeric( $type ) ? self::NUMERIC_OPERATORS : self::TEXT_OPERATORS;
		return $menu[ $op ] ?? null;
	}

	/**
	 * The table's visitor-facing column whitelist: VISIBLE columns only. The
	 * builder is not limited to columns with a per-column filter control, and
	 * the server must accept exactly the columns the visitor can see -- never
	 * a hidden one (its values are not in the rendered projection at all).
	 *
	 * @param TableDef $table The table being filtered.
	 * @return array<string,ColumnDef> Visible columns keyed by column key.
	 */
	public static function visible_columns( TableDef $table ): array {
		$columns = array();
		foreach ( $table->columns()->visible() as $column ) {
			$columns[ $column->key() ] = $column;
		}
		return $columns;
	}

	/**
	 * Validates the client's condition list against the whitelist and builds
	 * the REST-layer WHERE NODE `Data\QuerySpec` parses -- a bare
	 * relation node `{relation, conditions}`, NOT a flat list, and never both
	 * shapes at once (QuerySpec rejects a `where` alongside `filters`).
	 *
	 * @param TableDef $table      The table the conditions filter.
	 * @param mixed    $conditions Untrusted wire list of {column, op, value}.
	 * @param string   $combine    'all' (AND) or 'any' (OR).
	 * @return array{relation:string,conditions:list<array{column:string,operator:string,value:string}>}|null Null when the list is empty (no predicate).
	 * @throws QueryException 400 `query_parameters` on ANY violation: not a list, over the count cap, unknown/hidden column, off-menu operator, over-length value.
	 */
	public static function conditions_node( TableDef $table, $conditions, string $combine ): ?array {
		if ( ! is_array( $conditions ) || array_values( $conditions ) !== $conditions || count( $conditions ) > self::MAX_CONDITIONS ) {
			throw self::invalid();
		}
		if ( ! in_array( $combine, array( self::COMBINE_ALL, self::COMBINE_ANY ), true ) ) {
			throw self::invalid();
		}
		if ( array() === $conditions ) {
			return null;
		}

		$columns    = self::visible_columns( $table );
		$normalized = array();
		foreach ( $conditions as $condition ) {
			if ( ! is_array( $condition ) || array() !== array_diff( array_keys( $condition ), array( 'column', 'op', 'value' ) ) ) {
				throw self::invalid();
			}
			$column_key = isset( $condition['column'] ) ? (string) $condition['column'] : '';
			$op         = isset( $condition['op'] ) ? (string) $condition['op'] : '';
			$value      = isset( $condition['value'] ) ? (string) $condition['value'] : '';
			if ( '' === $column_key || strlen( $column_key ) > self::MAX_COLUMN_CHARS || ! isset( $columns[ $column_key ] ) ) {
				throw self::invalid();
			}
			$typed = self::typed_operator( $op, $columns[ $column_key ]->type() );
			if ( null === $typed || '' === $value || strlen( $value ) > self::MAX_VALUE_CHARS ) {
				throw self::invalid();
			}
			$normalized[] = array(
				'column'   => $column_key,
				'operator' => $typed,
				'value'    => $value,
			);
		}

		return array(
			'relation'   => self::COMBINE_ANY === $combine ? 'or' : 'and',
			'conditions' => $normalized,
		);
	}

	/**
	 * Builds the REST-layer `search` parameter. The column list is EXACTLY
	 * the projection's keys -- `QueryService::validate_query_projection()`
	 * rejects a search whose columns are not precisely the projection the
	 * index was built with, and `QuerySpec::parse_search()` independently
	 * requires every named column to exist. One list satisfies both: the
	 * visible-column projection from projection() below.
	 *
	 * @param mixed $term Raw visitor search text from the request body.
	 * @param list<string> $keys The projection keys.
	 * @return array{value:string,columns:list<string>}|null Null for a blank term (no predicate).
	 * @throws QueryException 400 on an over-length or non-string term.
	 */
	public static function search_param( $term, array $keys ): ?array {
		if ( ! is_string( $term ) || strlen( $term ) > self::MAX_SEARCH_CHARS ) {
			throw self::invalid();
		}
		if ( '' === trim( $term ) ) {
			return null;
		}
		return array(
			'value'   => $term,
			'columns' => $keys,
		);
	}

	/**
	 * The display/search projection the server-mode page path uses: the
	 * table's visible columns in stored order. The context binds the hash to
	 * this feature's identity plus the column set, so an edit that reorders,
	 * hides or adds a column forces the honest 409 "rebuild" answer rather
	 * than answering from a stale projection. Shared by the route AND by the
	 * tests' index preparation so both cannot build mismatched projections.
	 */
	public static function projection( TableDef $table ): SearchProjection {
		return new SearchProjection( array_keys( self::visible_columns( $table ) ), self::PROJECTION_FAMILY . ':' . hash( 'sha256', $table->columns()->to_json() ) );
	}

	/**
	 * Sanitises the Display tab's saved-filter-sets submission through the
	 * SAME grammar the page route enforces -- a preset that survives this
	 * filter is by construction one the visitor-facing route accepts. Rows
	 * and whole presets that fail any rule are DROPPED silently: the editor
	 * form offers only grammar-legal choices (per-column-family operator
	 * menus), so a rejection here means a stale or crafted submission, which
	 * must never reach the stored settings.
	 *
	 * @param TableDef $table The table whose presets are being saved.
	 * @param mixed    $raw The `settings[filter_presets]` POST subtree.
	 * @return list<array{name:string,combine:string,conditions:list<array{column:string,op:string,value:string}>}>
	 */
	public static function sanitize_presets( TableDef $table, $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$columns = self::visible_columns( $table );
		$presets = array();
		foreach ( $raw as $entry ) {
			if ( count( $presets ) >= self::MAX_PRESETS || ! is_array( $entry ) || ! empty( $entry['remove'] ) ) {
				continue;
			}
			$name    = isset( $entry['name'] ) ? sanitize_text_field( (string) $entry['name'] ) : '';
			$combine = isset( $entry['combine'] ) && self::COMBINE_ANY === $entry['combine'] ? self::COMBINE_ANY : self::COMBINE_ALL;
			if ( '' === $name || strlen( $name ) > self::MAX_PRESET_NAME ) {
				continue;
			}

			$conditions = array();
			$rows       = isset( $entry['conditions'] ) && is_array( $entry['conditions'] ) ? $entry['conditions'] : array();
			foreach ( $rows as $row ) {
				if ( count( $conditions ) >= self::MAX_CONDITIONS || ! is_array( $row ) || ! empty( $row['remove'] ) ) {
					continue;
				}
				$column_key = isset( $row['column'] ) ? sanitize_key( (string) $row['column'] ) : '';
				// NOT sanitize_key(): the operator vocabulary is
				// case-sensitive ('startsWith'), and the is_client_operator()
				// whitelist below IS the sanitization -- anything outside the
				// closed menu is dropped, so nothing untrusted is ever kept.
				$op    = isset( $row['op'] ) && is_string( $row['op'] ) ? $row['op'] : '';
				$value = isset( $row['value'] ) ? sanitize_text_field( (string) $row['value'] ) : '';
				if ( '' === $column_key || strlen( $column_key ) > self::MAX_COLUMN_CHARS || ! isset( $columns[ $column_key ] ) ) {
					continue;
				}
				if ( ! self::is_client_operator( $op, $columns[ $column_key ]->type() ) ) {
					continue;
				}
				if ( '' === $value || strlen( $value ) > self::MAX_VALUE_CHARS ) {
					continue;
				}
				$conditions[] = array(
					'column' => $column_key,
					'op'     => $op,
					'value'  => $value,
				);
			}

			if ( array() === $conditions ) {
				continue;
			}
			$presets[] = array(
				'name'       => $name,
				'combine'    => $combine,
				'conditions' => $conditions,
			);
		}

		return $presets;
	}

	private static function invalid(): QueryException {
		return new QueryException( 'query_parameters', __( 'Use supported columns and bounded search, filters, sorting, and page options.', '404ops-data-tables' ) );
	}
}
