<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

use Ops404DataTables\DbConnector\MysqlDriver;
use Ops404DataTables\DbConnector\TypeMap;

defined( 'ABSPATH' ) || exit;

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): QueryBuilderException carries a fixed reason code and a context of validated identifiers, integers and enums, never request text; it is rendered through QueryMessages and escaped at output.

/**
 * Definition -> read-only SELECT template. THE SERVER-SIDE BOUNDARY of the
 * visual query builder: the client never sends SQL, and this class is the
 * only thing that writes any.
 *
 * THREE LAYERS, EVERY IDENTIFIER, ALWAYS:
 *  1. Shape: `Definition` already refused any name that is not a plain
 *     `[A-Za-z0-9_]{1,64}` identifier.
 *  2. Whitelist: every table must be in the live `Catalog` (which holds only
 *     policy-allowed tables of the site's own database), and every column
 *     must be one the catalog lists FOR THAT TABLE. The policy is asked
 *     again here too, so a catalog built wrong still cannot admit a refused
 *     table.
 *  3. Quoting: `SchemaPolicy::quote()` backticks (doubling any backtick) --
 *     the last layer, never the only one.
 *
 * VALUES ARE ALWAYS PLACEHOLDERS. Every condition value and the LIMIT reach
 * SQL only as `%d` / `%s` placeholders with the value in `args()`, typed
 * against the column: integer columns take integer text (`%d`), decimal
 * columns numeric text, date columns `YYYY-MM-DD[ HH:MM[:SS]]`, time columns
 * `H:MM[:SS]`; anything else is `value_type`. LIKE values are escaped for
 * `%`/`_`/`\` before the wildcards are added. Operators map through a fixed
 * table to fixed SQL; an operator a column family does not offer is refused.
 *
 * SECRET COLUMNS ARE REFUSED WHEREVER THEY APPEAR -- select, join key,
 * condition, sort -- by walking `Definition::referenced()`. Personal columns
 * compile, flagged, so the service can import them hidden.
 *
 * FORCED META ROW EXCLUSIONS (SchemaPolicy::meta_key_exclusions()) are added
 * for every table with a `meta_key` column: in the WHERE for the first table,
 * in the ON clause for a joined one (so a LEFT JOIN stays a left join).
 *
 * READ-ONLY, PROVEN: the finished template is passed through the connector's
 * own read-only predicate (`MysqlDriver::is_read_only_statement()`: one
 * SELECT, no `;`, no INTO, no locking read) before it is returned. The
 * template holds no values, so a value can never trip -- or satisfy -- it.
 *
 * AGGREGATES, GROUPING, SUBQUERIES (since 3.28.0) keep all three layers:
 * an aggregate is a fixed function name from AGGREGATE_SQL around a
 * catalog-proven column; GROUP BY lists catalog-proven columns; HAVING
 * re-uses the SELECT expression of an aggregate output column (never a
 * name from the request) against a typed placeholder; a subquery reads ONE
 * allow-listed table under a minted alias (`s1`..), with the forced meta
 * exclusions and placeholder values -- see subquery(). `count()` wraps a
 * compiled query as a derived table for a live table's pager, and an
 * `$offset` pages one without ever reading past the definition's LIMIT.
 *
 * Pure PHP apart from TypeMap's translated notes, which are not used here.
 *
 * @since 3.19.0
 */
final class Compiler {

	/** Fixed operator -> SQL. The keys ARE Definition::OPERATORS minus the value-shaped ones handled inline. */
	private const COMPARE = array(
		'eq'  => '=',
		'ne'  => '<>',
		'lt'  => '<',
		'lte' => '<=',
		'gt'  => '>',
		'gte' => '>=',
	);

	/** Fixed aggregate -> SQL function. The keys ARE Definition::AGGREGATES. */
	private const AGGREGATE_SQL = array(
		'count'          => 'COUNT(',
		'count_distinct' => 'COUNT(DISTINCT ',
		'sum'            => 'SUM(',
		'avg'            => 'AVG(',
		'min'            => 'MIN(',
		'max'            => 'MAX(',
	);

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param int|null $row_cap A lower row cap than the definition's own limit (the preview's, or a live page's size).
	 * @param int      $offset  Rows to skip (a live page, since 3.28.0). The window never reaches past the definition's own limit.
	 * @throws QueryBuilderException Every schema, policy, operator and value refusal.
	 */
	public static function compile( Definition $definition, Catalog $catalog, SchemaPolicy $policy, ?int $row_cap = null, int $offset = 0 ): CompiledQuery {
		$tables = $definition->tables();

		foreach ( $definition->table_names() as $name ) {
			$why = $policy->table_refusal( $name );
			if ( null !== $why ) {
				throw new QueryBuilderException(
					QueryBuilderException::TABLE_REFUSED,
					array(
						'table'  => $name,
						'reason' => $why,
					)
				);
			}
			if ( ! $catalog->has_table( $name ) ) {
				throw new QueryBuilderException( QueryBuilderException::TABLE_UNKNOWN, array( 'table' => $name ) );
			}
		}

		foreach ( $definition->referenced() as $ref ) {
			self::known( $catalog, $ref[0], $ref[1] );
			if ( SchemaPolicy::CLASS_SECRET === $policy->column_class( $ref[0], $ref[1] ) ) {
				throw new QueryBuilderException(
					QueryBuilderException::COLUMN_SECRET,
					array(
						'table'  => $ref[0],
						'column' => $ref[1],
					)
				);
			}
		}

		$args = array();

		// SELECT list, with compiler-minted output aliases c1..cN.
		$select  = array();
		$columns = array();
		$exprs   = array();
		$labels  = self::labels( $definition, $policy );
		foreach ( $definition->columns() as $i => $column ) {
			$name = $tables[ $column['t'] ]['name'];
			$meta = (array) $catalog->column( $name, $column['c'] );
			$agg  = $column['agg'] ?? '';
			$expr = self::ref( $column['t'], $column['c'] );
			if ( '' !== $agg ) {
				self::require_aggregate_type( $agg, $column['c'], Catalog::comparison_kind( (string) ( $meta['type'] ?? '' ) ) );
				$expr = self::AGGREGATE_SQL[ $agg ] . $expr . ')';
			}
			$exprs[]   = $expr;
			$select[]  = $expr . ' AS ' . SchemaPolicy::quote( 'c' . ( $i + 1 ) );
			$columns[] = array(
				'label'    => $labels[ $i ],
				'type'     => self::output_type( $agg, (string) ( $meta['column_type'] ?? '' ), Catalog::comparison_kind( (string) ( $meta['type'] ?? '' ) ) ),
				'personal' => SchemaPolicy::CLASS_PERSONAL === self::output_class( $policy, $name, $column['c'], $agg ),
				'table'    => $name,
				'column'   => $column['c'],
			);
		}

		$sql = 'SELECT ' . implode( ', ', $select ) . ' FROM ' . SchemaPolicy::quote( $tables[0]['name'] ) . ' AS ' . self::alias( 0 );

		foreach ( $tables as $i => $table ) {
			if ( 0 === $i || null === $table['on'] ) {
				continue;
			}
			$pairs = array();
			foreach ( Definition::join_pairs( $table['on'] ) as $pair ) {
				$pairs[] = self::ref( $table['on']['t'], $pair['c'] ) . ' = ' . self::ref( $i, $pair['to'] );
			}
			$on   = implode( ' AND ', $pairs );
			$on  .= self::meta_exclusion( $catalog, $policy, self::alias( $i ), $table['name'], $args, ' AND ' );
			$sql .= ( Definition::LEFT === $table['join'] ? ' LEFT JOIN ' : ' INNER JOIN ' ) . SchemaPolicy::quote( $table['name'] ) . ' AS ' . self::alias( $i ) . ' ON ' . $on;
		}

		$where   = array();
		$exclude = self::meta_exclusion( $catalog, $policy, self::alias( 0 ), $tables[0]['name'], $args, '' );
		if ( '' !== $exclude ) {
			$where[] = $exclude;
		}
		$filters = self::where( $definition, $catalog, $policy, $args );
		if ( '' !== $filters ) {
			$where[] = $filters;
		}
		if ( array() !== $where ) {
			$sql .= ' WHERE ' . implode( ' AND ', $where );
		}

		$group = array();
		foreach ( $definition->group() as $ref ) {
			$group[] = self::ref( $ref['t'], $ref['c'] );
		}
		if ( array() !== $group ) {
			$sql .= ' GROUP BY ' . implode( ', ', $group );
		}

		$having = self::having( $definition, $catalog, $exprs, $args );
		if ( '' !== $having ) {
			$sql .= ' HAVING ' . $having;
		}

		$order = array();
		foreach ( $definition->order() as $sort ) {
			$target  = isset( $sort['col'] ) ? SchemaPolicy::quote( 'c' . ( (int) $sort['col'] + 1 ) ) : self::ref( (int) $sort['t'], (string) $sort['c'] );
			$order[] = $target . ( 'desc' === $sort['dir'] ? ' DESC' : ' ASC' );
		}
		if ( array() !== $order ) {
			$sql .= ' ORDER BY ' . implode( ', ', $order );
		}

		$limit = null === $row_cap ? $definition->limit() : max( 1, min( $row_cap, $definition->limit() ) );
		if ( $offset > 0 ) {
			// A live page: never past the definition's own limit, so paging
			// can read no row the stored query would not have returned.
			$limit  = max( 0, min( $limit, $definition->limit() - $offset ) );
			$sql   .= ' LIMIT %d OFFSET %d';
			$args[] = $limit;
			$args[] = $offset;
		} else {
			$sql   .= ' LIMIT %d';
			$args[] = $limit;
		}

		if ( ! MysqlDriver::is_read_only_statement( $sql ) ) {
			throw new QueryBuilderException( QueryBuilderException::NOT_READ_ONLY );
		}

		return new CompiledQuery( $sql, $args, $columns );
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * The ROW COUNT of a compiled query, as its own statement: the whole
	 * (limited) query as a derived table, counted. It holds the same
	 * placeholders in the same order, so it binds the same values -- and
	 * it can never count more than the definition's own LIMIT (a live
	 * table's pager reads this, since 3.28.0).
	 *
	 * @throws QueryBuilderException NOT_READ_ONLY (unreachable by construction).
	 */
	public static function count( CompiledQuery $query ): CompiledQuery {
		$sql = 'SELECT COUNT(*) AS ' . SchemaPolicy::quote( 'n' ) . ' FROM (' . $query->sql() . ') AS ' . SchemaPolicy::quote( 'q' );
		if ( ! MysqlDriver::is_read_only_statement( $sql ) ) {
			throw new QueryBuilderException( QueryBuilderException::NOT_READ_ONLY );
		}

		return new CompiledQuery( $sql, $query->args(), array() );
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * The privacy class of one OUTPUT column: a COUNT reveals no value of
	 * the column it counts, so it is plain; every other aggregate (and a
	 * plain column) carries the column's own class -- MIN(user_email) IS an
	 * email. QueryGuard asks this same function, so the import's "hidden"
	 * and the visitor guard's "personal" can never disagree.
	 */
	public static function output_class( SchemaPolicy $policy, string $table, string $column, string $agg ): string {
		$class = $policy->column_class( $table, $column );
		if ( SchemaPolicy::CLASS_SECRET !== $class && ( 'count' === $agg || 'count_distinct' === $agg ) ) {
			return SchemaPolicy::CLASS_PLAIN;
		}

		return $class;
	}

	/**
	 * The ColumnType of an output column: counts and sums are numbers, an
	 * average is a number, MIN/MAX keep the column's own type.
	 */
	private static function output_type( string $agg, string $column_type, string $family ): string {
		if ( 'count' === $agg || 'count_distinct' === $agg || 'avg' === $agg ) {
			return TypeMap::map( 'decimal' )['type'];
		}
		if ( 'sum' === $agg ) {
			return TypeMap::map( 'integer' === $family ? 'bigint' : 'decimal' )['type'];
		}

		return TypeMap::map( $column_type )['type'];
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * SUM and AVG are arithmetic: integer and decimal columns only. COUNT,
	 * COUNT DISTINCT, MIN and MAX take any column.
	 *
	 * @throws QueryBuilderException AGGREGATE_TYPE.
	 */
	private static function require_aggregate_type( string $agg, string $column, string $family ): void {
		if ( ( 'sum' === $agg || 'avg' === $agg ) && 'integer' !== $family && 'decimal' !== $family ) {
			throw new QueryBuilderException(
				QueryBuilderException::AGGREGATE_TYPE,
				array(
					'column' => $column,
					'agg'    => $agg,
				)
			);
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * The value family an aggregate output compares in (HAVING): counts are
	 * integers, SUM/AVG decimals, MIN/MAX the column's own family.
	 */
	private static function aggregate_family( string $agg, string $family ): string {
		if ( 'count' === $agg || 'count_distinct' === $agg ) {
			return 'integer';
		}
		if ( 'sum' === $agg || 'avg' === $agg ) {
			return 'decimal';
		}

		return $family;
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * HAVING: each condition compares an aggregate's EXPRESSION (re-used
	 * from the SELECT list, never a request string) with a typed
	 * placeholder. '' when there are none.
	 *
	 * @param list<string>     $exprs The SELECT expressions, by output position.
	 * @param list<int|string> $args  Appended to, in placeholder order.
	 * @throws QueryBuilderException OPERATOR_TYPE or VALUE_TYPE.
	 */
	private static function having( Definition $definition, Catalog $catalog, array $exprs, array &$args ): string {
		$having = $definition->having();
		if ( array() === $having['conditions'] ) {
			return '';
		}
		$tables  = $definition->tables();
		$columns = $definition->columns();
		$parts   = array();
		foreach ( $having['conditions'] as $condition ) {
			$column = $columns[ $condition['col'] ];
			$meta   = (array) $catalog->column( $tables[ $column['t'] ]['name'], $column['c'] );
			$family = self::aggregate_family( (string) ( $column['agg'] ?? '' ), Catalog::comparison_kind( (string) ( $meta['type'] ?? '' ) ) );
			if ( ! in_array( $condition['op'], Catalog::operators_for( $family ), true ) ) {
				throw new QueryBuilderException(
					QueryBuilderException::OPERATOR_TYPE,
					array(
						'column' => $column['c'],
						'op'     => $condition['op'],
					)
				);
			}
			$parts[] = $exprs[ $condition['col'] ] . ' ' . self::COMPARE[ $condition['op'] ] . ' ' . self::placeholder( $family, $condition['value'], $column['c'], $args );
		}

		return '(' . implode( 'any' === $having['match'] ? ' OR ' : ' AND ', $parts ) . ')';
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @throws QueryBuilderException When the column is not one the catalog lists for that table.
	 */
	private static function known( Catalog $catalog, string $table, string $column ): void {
		if ( null === $catalog->column( $table, $column ) ) {
			throw new QueryBuilderException(
				QueryBuilderException::COLUMN_UNKNOWN,
				array(
					'table'  => $table,
					'column' => $column,
				)
			);
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	private static function alias( int $index ): string {
		return SchemaPolicy::quote( 't' . $index );
	}

	private static function ref( int $table, string $column ): string {
		return self::alias( $table ) . '.' . SchemaPolicy::quote( $column );
	}

	/**
	 * A column of a subquery's table, under its compiler-minted alias.
	 */
	private static function sub_ref( string $alias, string $column ): string {
		return $alias . '.' . SchemaPolicy::quote( $column );
	}

	/**
	 * The labels, in select order: the definition's own where given,
	 * otherwise the column name -- or `table.column` (unprefixed table) when
	 * two selected columns share a name. Collisions left after that take a
	 * numeric suffix.
	 *
	 * @return list<string>
	 */
	private static function labels( Definition $definition, SchemaPolicy $policy ): array {
		$tables = $definition->tables();
		$counts = array();
		foreach ( $definition->columns() as $column ) {
			$counts[ $column['c'] ] = ( $counts[ $column['c'] ] ?? 0 ) + 1;
		}

		$out  = array();
		$seen = array();
		foreach ( $definition->columns() as $column ) {
			$label = $column['label'];
			if ( '' === $label ) {
				$label = $counts[ $column['c'] ] > 1 ? $policy->unprefixed( $tables[ $column['t'] ]['name'] ) . '.' . $column['c'] : $column['c'];
				$agg   = $column['agg'] ?? '';
				if ( '' !== $agg ) {
					// The function and the column, e.g. COUNT of ID reads "COUNT(ID)".
					$label = self::AGGREGATE_SQL[ $agg ] . $label . ')';
				}
			}
			$base = $label;
			$n    = 2;
			while ( isset( $seen[ strtolower( $label ) ] ) ) {
				$label = $base . ' ' . $n;
				++$n;
			}
			$seen[ strtolower( $label ) ] = true;
			$out[]                        = $label;
		}

		return $out;
	}

	/**
	 * The forced `meta_key NOT LIKE ...` conjunction for a table that has a
	 * meta_key column, or '' for any other table.
	 *
	 * @param list<int|string> $args Appended to, in placeholder order.
	 */
	private static function meta_exclusion( Catalog $catalog, SchemaPolicy $policy, string $alias, string $table, array &$args, string $glue ): string {
		if ( null === $catalog->column( $table, 'meta_key' ) ) {
			return '';
		}
		$parts = array();
		foreach ( $policy->meta_key_exclusions( $table ) as $pattern ) {
			$parts[] = self::sub_ref( $alias, 'meta_key' ) . ' NOT LIKE %s';
			$args[]  = $pattern;
		}

		return $glue . '(' . implode( ' AND ', $parts ) . ')';
	}

	/**
	 * The user's conditions: groups joined by the top-level match, each
	 * group's conditions joined by its own. '' when there are none.
	 *
	 * @param list<int|string> $args Appended to, in placeholder order.
	 */
	private static function where( Definition $definition, Catalog $catalog, SchemaPolicy $policy, array &$args ): string {
		$where  = $definition->where();
		$tables = $definition->tables();
		$groups = array();
		$subs   = 0;
		foreach ( $where['groups'] as $group ) {
			$parts = array();
			foreach ( $group['conditions'] as $condition ) {
				$outer  = self::ref( (int) $condition['t'], (string) $condition['c'] );
				$meta   = (array) $catalog->column( $tables[ (int) $condition['t'] ]['name'], (string) $condition['c'] );
				$family = Catalog::comparison_kind( (string) ( $meta['type'] ?? '' ) );
				if ( isset( $condition['sub'] ) && is_array( $condition['sub'] ) ) {
					++$subs;
					/** @var array{table:string,column:string,where:array{match:string,conditions:list<array{c:string,op:string,value:string|list<string>}>}} $sub */
					$sub     = $condition['sub'];
					$parts[] = self::subquery( (string) $condition['op'], $outer, (string) $condition['c'], $family, $sub, $subs, $catalog, $policy, $args );
					continue;
				}
				/** @var array{c:string,op:string,value:string|list<string>} $condition */
				$parts[] = self::condition( $condition, $outer, $family, $args );
			}
			$groups[] = '(' . implode( 'any' === $group['match'] ? ' OR ' : ' AND ', $parts ) . ')';
		}
		if ( array() === $groups ) {
			return '';
		}

		return '(' . implode( 'any' === $where['match'] ? ' OR ' : ' AND ', $groups ) . ')';
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * One bounded subquery (since 3.28.0). The subquery's table and every
	 * column it names were proven against the allow-list and the catalog
	 * with the rest of the definition (`Definition::table_names()` /
	 * `referenced()`), its alias is compiler-minted (`s1`..`s3`), its
	 * values are placeholders, and the SAME forced meta-row exclusion the
	 * main query gets is added to its WHERE -- without it, an EXISTS over
	 * usermeta could test `session_tokens` values one guess at a time.
	 *
	 *  - `in_sub` / `not_in_sub`: `outer [NOT] IN (SELECT s.col FROM t AS s
	 *    WHERE s.col IS NOT NULL ...)` -- uncorrelated; the IS NOT NULL keeps
	 *    NOT IN from collapsing to "no rows" when the column holds a NULL.
	 *  - `exists` / `not_exists`: `[NOT] EXISTS (SELECT 1 FROM t AS s WHERE
	 *    s.col = outer ...)` -- correlated on exactly that pair.
	 *
	 * Both columns must compare in the same family (`subquery_type`).
	 *
	 * @param array{table:string,column:string,where:array{match:string,conditions:list<array{c:string,op:string,value:string|list<string>}>}} $sub
	 * @param list<int|string>                                                                                                                 $args
	 * @throws QueryBuilderException SUBQUERY_TYPE, OPERATOR_TYPE or VALUE_TYPE.
	 */
	private static function subquery( string $op, string $outer, string $outer_column, string $outer_family, array $sub, int $number, Catalog $catalog, SchemaPolicy $policy, array &$args ): string {
		$alias  = SchemaPolicy::quote( 's' . $number );
		$meta   = (array) $catalog->column( $sub['table'], $sub['column'] );
		$family = Catalog::comparison_kind( (string) ( $meta['type'] ?? '' ) );
		if ( $family !== $outer_family ) {
			throw new QueryBuilderException(
				QueryBuilderException::SUBQUERY_TYPE,
				array(
					'column' => $outer_column,
					'table'  => $sub['table'],
				)
			);
		}

		$inner  = self::sub_ref( $alias, $sub['column'] );
		$exists = 'exists' === $op || 'not_exists' === $op;
		$where  = array( $exists ? $inner . ' = ' . $outer : $inner . ' IS NOT NULL' );

		$exclude = self::meta_exclusion( $catalog, $policy, $alias, $sub['table'], $args, '' );
		if ( '' !== $exclude ) {
			$where[] = $exclude;
		}

		$parts = array();
		foreach ( $sub['where']['conditions'] as $condition ) {
			$cmeta   = (array) $catalog->column( $sub['table'], $condition['c'] );
			$parts[] = self::condition( $condition, self::sub_ref( $alias, $condition['c'] ), Catalog::comparison_kind( (string) ( $cmeta['type'] ?? '' ) ), $args );
		}
		if ( array() !== $parts ) {
			$where[] = '(' . implode( 'any' === $sub['where']['match'] ? ' OR ' : ' AND ', $parts ) . ')';
		}

		$body = ' FROM ' . SchemaPolicy::quote( $sub['table'] ) . ' AS ' . $alias . ' WHERE ' . implode( ' AND ', $where );
		if ( $exists ) {
			return ( 'not_exists' === $op ? 'NOT ' : '' ) . 'EXISTS (SELECT 1' . $body . ')';
		}

		return $outer . ( 'not_in_sub' === $op ? ' NOT IN' : ' IN' ) . ' (SELECT ' . $inner . $body . ')';
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param array{c:string,op:string,value:string|list<string>} $condition
	 * @param string                                              $col The column reference, already quoted under its alias.
	 * @param list<int|string>                                    $args
	 * @throws QueryBuilderException When the operator or value does not fit the column.
	 */
	private static function condition( array $condition, string $col, string $family, array &$args ): string {
		$op = $condition['op'];

		if ( ! in_array( $op, Catalog::operators_for( $family ), true ) ) {
			throw new QueryBuilderException(
				QueryBuilderException::OPERATOR_TYPE,
				array(
					'column' => $condition['c'],
					'op'     => $op,
				)
			);
		}

		if ( 'is_empty' === $op || 'not_empty' === $op ) {
			if ( 'text' !== $family ) {
				return $col . ( 'is_empty' === $op ? ' IS NULL' : ' IS NOT NULL' );
			}
			$args[] = '';

			return 'is_empty' === $op ? '(' . $col . ' IS NULL OR ' . $col . ' = %s)' : '(' . $col . ' IS NOT NULL AND ' . $col . ' <> %s)';
		}

		if ( 'in' === $op ) {
			$marks = array();
			foreach ( (array) $condition['value'] as $value ) {
				$marks[] = self::placeholder( $family, (string) $value, $condition['c'], $args );
			}

			return $col . ' IN (' . implode( ', ', $marks ) . ')';
		}

		$value = is_string( $condition['value'] ) ? $condition['value'] : '';

		if ( isset( self::COMPARE[ $op ] ) ) {
			return $col . ' ' . self::COMPARE[ $op ] . ' ' . self::placeholder( $family, $value, $condition['c'], $args );
		}

		// LIKE family (text only, enforced by operators_for()).
		$escaped = addcslashes( $value, '_%\\' );
		switch ( $op ) {
			case 'starts':
				$args[] = $escaped . '%';
				break;
			case 'ends':
				$args[] = '%' . $escaped;
				break;
			default:
				$args[] = '%' . $escaped . '%';
		}

		return $col . ( 'not_contains' === $op ? ' NOT LIKE %s' : ' LIKE %s' );
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * One typed placeholder, its value appended to $args.
	 *
	 * @param list<int|string> $args
	 * @throws QueryBuilderException When the value is not valid for the column's family.
	 */
	private static function placeholder( string $family, string $value, string $column, array &$args ): string {
		$patterns = array(
			'integer' => '/^-?[0-9]{1,19}$/D',
			'decimal' => '/^-?[0-9]{1,30}(\.[0-9]{1,30})?$/D',
			'date'    => '/^[0-9]{4}-[0-9]{2}-[0-9]{2}( [0-9]{2}:[0-9]{2}(:[0-9]{2})?)?$/D',
			'time'    => '/^-?[0-9]{1,3}:[0-9]{2}(:[0-9]{2})?$/D',
		);
		if ( isset( $patterns[ $family ] ) ) {
			$value = trim( $value ); // Typed families only: a text value is compared exactly as typed.
		}
		if ( isset( $patterns[ $family ] ) && 1 !== preg_match( $patterns[ $family ], $value ) ) {
			throw new QueryBuilderException(
				QueryBuilderException::VALUE_TYPE,
				array(
					'column' => $column,
					'family' => $family,
				)
			);
		}
		if ( 'integer' === $family ) {
			$args[] = (int) $value;

			return '%d';
		}
		$args[] = $value;

		return '%s';
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
}
