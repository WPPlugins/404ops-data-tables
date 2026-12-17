<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

defined( 'ABSPATH' ) || exit;

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): QueryBuilderException carries a fixed reason code and a context of validated identifiers, integers and enums, never request text; it is rendered through QueryMessages and escaped at output.

/**
 * A query builder definition: the STRUCTURED query the browser sends and the
 * table stores -- never SQL. This class proves SHAPE only (types, bounds,
 * references, the operator vocabulary); whether the tables and columns exist
 * and may be read is the Compiler's job against the live catalog.
 *
 * The wire shape (and the stored shape -- they are one):
 *
 *     {
 *       "tables":  [ {"name": "wp_posts"},
 *                    {"name": "wp_postmeta", "join": "left",
 *                     "on": {"t": 0, "c": "ID", "to": "post_id"}} ],
 *       "columns": [ {"t": 0, "c": "post_title", "label": "Title"}, ... ],
 *       "where":   {"match": "all", "groups": [
 *                    {"match": "any", "conditions": [
 *                      {"t": 1, "c": "meta_key", "op": "eq", "value": "price"} ]} ]},
 *       "order":   [ {"t": 0, "c": "post_date", "dir": "desc"} ],
 *       "limit":   100
 *     }
 *
 * Columns are referenced by TABLE POSITION (`t`) and column NAME (`c`): the
 * SQL aliases (`t0`, `t1`, ...) and output aliases (`c1`, ...) are minted by
 * the compiler, so no alias a request could choose ever reaches SQL.
 *
 * REFUSED HERE, by name: a joined table with no join condition (a CARTESIAN
 * product -- every table after the first must join on a column of an
 * EARLIER table), a join type other than inner/left, an operator outside
 * the fixed vocabulary, a table or column name that is not a plain
 * identifier, and anything over the bounds below. `where` is AND/OR groups
 * ONE level deep: a group of conditions, and a top-level match across
 * groups -- no nesting beyond that.
 *
 * SINCE 3.28.0 (dt#29), all still structured, all still allow-listed:
 *
 *  - a join may match on up to MAX_JOIN_KEYS column pairs (`on` plus
 *    `"and": [{"c": ..., "to": ...}]`, every pair on the same earlier table);
 *  - a column may carry `"agg"` (COUNT, COUNT DISTINCT, SUM, AVG, MIN, MAX),
 *    `"group"` lists GROUP BY columns, and `"having"` compares AGGREGATE
 *    output columns (by position, `"col"`) with typed values. With any
 *    aggregate or grouping, every plain selected or sorted column must be
 *    grouped (`ungrouped_column`: the ONLY_FULL_GROUP_BY rule, enforced
 *    here instead of left to the server's sql_mode);
 *  - `order` may sort by an output column position (`{"col": n}`);
 *  - a condition may be a bounded SUBQUERY (`in_sub`, `not_in_sub`,
 *    `exists`, `not_exists`) against one column of ONE other table, with
 *    at most MAX_SUB_CONDITIONS plain conditions on that table and no
 *    nesting -- MAX_SUBQUERIES per definition.
 *
 * Pure PHP.
 *
 * @since 3.19.0
 */
final class Definition {

	public const MAX_TABLES     = 6;
	public const MAX_COLUMNS    = 40;
	public const MAX_GROUPS     = 5;
	public const MAX_CONDITIONS = 10;
	public const MAX_IN_VALUES  = 20;
	public const MAX_ORDER      = 3;
	public const MAX_VALUE      = 191;
	public const MAX_LABEL      = 100;
	public const MAX_ROWS       = 5000;
	public const DEFAULT_ROWS   = 100;
	public const MAX_JSON_BYTES = 32768;

	/** Since 3.28.0: extra key pairs on one join (a multi-column join key, up to MAX_JOIN_KEYS pairs in all). */
	public const MAX_JOIN_KEYS = 3;
	/** Since 3.28.0: GROUP BY columns. */
	public const MAX_GROUP_BY = 6;
	/** Since 3.28.0: IN / EXISTS subqueries per definition, and conditions inside each. */
	public const MAX_SUBQUERIES     = 3;
	public const MAX_SUB_CONDITIONS = 5;

	public const INNER = 'inner';
	public const LEFT  = 'left';

	/** The COMPLETE operator vocabulary. Anything else is `bad_operator`. */
	public const OPERATORS = array( 'eq', 'ne', 'lt', 'lte', 'gt', 'gte', 'contains', 'not_contains', 'starts', 'ends', 'in', 'is_empty', 'not_empty' );

	/** Operators that take no value. */
	public const UNARY = array( 'is_empty', 'not_empty' );

	/**
	 * The SUBQUERY operators (since 3.28.0): the condition's column against
	 * one column of ONE other allowed table, filtered by plain conditions on
	 * that table -- `IN (SELECT ...)` / `NOT IN (SELECT ...)` (uncorrelated),
	 * or `EXISTS (SELECT 1 ... WHERE sub.column = outer.column ...)`
	 * (correlated on exactly that pair). No subquery nests another.
	 */
	public const SUBQUERY_OPERATORS = array( 'in_sub', 'not_in_sub', 'exists', 'not_exists' );

	/** The aggregate vocabulary (since 3.28.0). Anything else is `bad_aggregate`. */
	public const AGGREGATES = array( 'count', 'count_distinct', 'sum', 'avg', 'min', 'max' );

	/** HAVING compares an aggregate with a value through these operators only. */
	public const HAVING_OPERATORS = array( 'eq', 'ne', 'lt', 'lte', 'gt', 'gte' );

	/** @var list<array{name:string,join:string,on:array{t:int,c:string,to:string,and?:list<array{c:string,to:string}>}|null}> */
	private array $tables;

	/** @var list<array{t:int,c:string,label:string,agg?:string}> */
	private array $columns;

	/** @var array{match:string,groups:list<array{match:string,conditions:list<array<string,mixed>>}>} */
	private array $where;

	/** @var list<array{t:int,c:string}> */
	private array $group;

	/** @var array{match:string,conditions:list<array{col:int,op:string,value:string}>} */
	private array $having;

	/** @var list<array<string,int|string>> Each `{t,c,dir}` or `{col,dir}`. */
	private array $order;

	private int $limit;

	/**
	 * @param list<array{name:string,join:string,on:array{t:int,c:string,to:string,and?:list<array{c:string,to:string}>}|null}> $tables
	 * @param list<array{t:int,c:string,label:string,agg?:string}>                                                              $columns
	 * @param array{match:string,groups:list<array{match:string,conditions:list<array<string,mixed>>}>}                         $where
	 * @param list<array{t:int,c:string}>                                                                                       $group
	 * @param array{match:string,conditions:list<array{col:int,op:string,value:string}>}                                        $having
	 * @param list<array<string,int|string>>                                                                                    $order
	 */
	private function __construct( array $tables, array $columns, array $where, array $group, array $having, array $order, int $limit ) {
		$this->tables  = $tables;
		$this->columns = $columns;
		$this->where   = $where;
		$this->group   = $group;
		$this->having  = $having;
		$this->order   = $order;
		$this->limit   = $limit;
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @throws QueryBuilderException Every shape refusal.
	 */
	public static function from_json( string $json ): self {
		if ( strlen( $json ) > self::MAX_JSON_BYTES ) {
			throw new QueryBuilderException( QueryBuilderException::DEFINITION_TOO_BIG, array( 'max' => self::MAX_JSON_BYTES ) );
		}
		$raw = json_decode( $json, true );
		if ( ! is_array( $raw ) ) {
			throw new QueryBuilderException( QueryBuilderException::SHAPE );
		}

		return self::from_array( $raw );
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param mixed $raw
	 * @throws QueryBuilderException Every shape refusal.
	 */
	public static function from_array( $raw ): self {
		if ( ! is_array( $raw ) ) {
			throw new QueryBuilderException( QueryBuilderException::SHAPE );
		}

		$tables  = self::parse_tables( $raw['tables'] ?? null );
		$count   = count( $tables );
		$columns = self::parse_columns( $raw['columns'] ?? null, $count );
		$subs    = 0;
		$where   = self::parse_where( $raw['where'] ?? null, $count, $subs );
		$group   = self::parse_group( $raw['group'] ?? null, $count );
		$having  = self::parse_having( $raw['having'] ?? null, $columns );
		$order   = self::parse_order( $raw['order'] ?? null, $count, count( $columns ) );
		$limit   = self::parse_limit( $raw['limit'] ?? self::DEFAULT_ROWS );

		self::require_grouped( $columns, $group, $having, $order );

		return new self( $tables, $columns, $where, $group, $having, $order, $limit );
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * The canonical array form -- what is stored, fingerprinted and sent back
	 * to the builder to reopen it. The 3.28.0 keys (`group`, `having`) appear
	 * only when used, so a plain definition keeps its 3.19.0 shape.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		$tables = array();
		foreach ( $this->tables as $i => $table ) {
			$entry = array( 'name' => $table['name'] );
			if ( $i > 0 && null !== $table['on'] ) {
				$entry['join'] = $table['join'];
				$entry['on']   = $table['on'];
			}
			$tables[] = $entry;
		}

		$out = array(
			'tables'  => $tables,
			'columns' => $this->columns,
			'where'   => $this->where,
			'order'   => $this->order,
			'limit'   => $this->limit,
		);
		if ( array() !== $this->group ) {
			$out['group'] = $this->group;
		}
		if ( array() !== $this->having['conditions'] ) {
			$out['having'] = $this->having;
		}

		return $out;
	}

	/** @return list<array{name:string,join:string,on:array{t:int,c:string,to:string,and?:list<array{c:string,to:string}>}|null}> */
	public function tables(): array {
		return $this->tables;
	}

	/** @return list<array{t:int,c:string,label:string,agg?:string}> */
	public function columns(): array {
		return $this->columns;
	}

	/** @return array{match:string,groups:list<array{match:string,conditions:list<array<string,mixed>>}>} */
	public function where(): array {
		return $this->where;
	}

	/** @return list<array{t:int,c:string}> */
	public function group(): array {
		return $this->group;
	}

	/** @return array{match:string,conditions:list<array{col:int,op:string,value:string}>} */
	public function having(): array {
		return $this->having;
	}

	/** @return list<array<string,int|string>> */
	public function order(): array {
		return $this->order;
	}

	public function limit(): int {
		return $this->limit;
	}

	/**
	 * Whether the query aggregates (any aggregate column, or any GROUP BY).
	 */
	public function aggregates(): bool {
		if ( array() !== $this->group ) {
			return true;
		}
		foreach ( $this->columns as $column ) {
			if ( isset( $column['agg'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Every key pair one join matches on: the `on` pair first, then its
	 * `and` pairs, all against the same earlier table.
	 *
	 * @param array{t:int,c:string,to:string,and?:list<array{c:string,to:string}>} $on
	 * @return list<array{c:string,to:string}>
	 */
	public static function join_pairs( array $on ): array {
		$pairs = array(
			array(
				'c'  => $on['c'],
				'to' => $on['to'],
			),
		);
		foreach ( $on['and'] ?? array() as $pair ) {
			$pairs[] = $pair;
		}

		return $pairs;
	}

	/**
	 * Every TABLE the definition reads: the joined tables, then each
	 * subquery's table, in a stable order. The allow-list check and the
	 * privacy fingerprint both walk this one list.
	 *
	 * @return list<string>
	 */
	public function table_names(): array {
		$out = array();
		foreach ( $this->tables as $table ) {
			$out[] = $table['name'];
		}
		foreach ( $this->subqueries() as $sub ) {
			$out[] = $sub['table'];
		}

		return $out;
	}

	/**
	 * Every subquery, in where order.
	 *
	 * @return list<array{table:string,column:string,where:array{match:string,conditions:list<array{c:string,op:string,value:string|list<string>}>}}>
	 */
	public function subqueries(): array {
		$out = array();
		foreach ( $this->where['groups'] as $group ) {
			foreach ( $group['conditions'] as $condition ) {
				if ( isset( $condition['sub'] ) && is_array( $condition['sub'] ) ) {
					/** @var array{table:string,column:string,where:array{match:string,conditions:list<array{c:string,op:string,value:string|list<string>}>}} $sub */
					$sub   = $condition['sub'];
					$out[] = $sub;
				}
			}
		}

		return $out;
	}

	/**
	 * Every (table name, column name) pair the definition READS anywhere --
	 * selected, joined on, filtered, grouped, sorted, or inside a subquery
	 * -- in a stable order. The privacy fingerprint and the secret-column
	 * refusal both walk this one list, so no reference can be classified by
	 * one and missed by the other.
	 *
	 * @return list<array{0:string,1:string}>
	 */
	public function referenced(): array {
		$out = array();
		foreach ( $this->tables as $table ) {
			if ( null !== $table['on'] ) {
				foreach ( self::join_pairs( $table['on'] ) as $pair ) {
					$out[] = array( $this->tables[ $table['on']['t'] ]['name'], $pair['c'] );
					$out[] = array( $table['name'], $pair['to'] );
				}
			}
		}
		foreach ( $this->columns as $column ) {
			$out[] = array( $this->tables[ $column['t'] ]['name'], $column['c'] );
		}
		foreach ( $this->where['groups'] as $group ) {
			foreach ( $group['conditions'] as $condition ) {
				$out[] = array( $this->tables[ (int) $condition['t'] ]['name'], (string) $condition['c'] );
			}
		}
		foreach ( $this->group as $ref ) {
			$out[] = array( $this->tables[ $ref['t'] ]['name'], $ref['c'] );
		}
		foreach ( $this->order as $order ) {
			if ( isset( $order['t'], $order['c'] ) ) {
				$out[] = array( $this->tables[ (int) $order['t'] ]['name'], (string) $order['c'] );
			}
		}
		foreach ( $this->subqueries() as $sub ) {
			$out[] = array( $sub['table'], $sub['column'] );
			foreach ( $sub['where']['conditions'] as $condition ) {
				$out[] = array( $sub['table'], $condition['c'] );
			}
		}

		return $out;
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param mixed $raw
	 * @return list<array{name:string,join:string,on:array{t:int,c:string,to:string,and?:list<array{c:string,to:string}>}|null}>
	 */
	private static function parse_tables( $raw ): array {
		if ( ! is_array( $raw ) || array() === $raw || ! array_is_list( $raw ) ) {
			throw new QueryBuilderException( QueryBuilderException::SHAPE );
		}
		if ( count( $raw ) > self::MAX_TABLES ) {
			throw new QueryBuilderException( QueryBuilderException::TOO_MANY_TABLES, array( 'max' => self::MAX_TABLES ) );
		}

		$out = array();
		foreach ( $raw as $i => $table ) {
			if ( ! is_array( $table ) ) {
				throw new QueryBuilderException( QueryBuilderException::SHAPE );
			}
			$name = self::identifier( $table['name'] ?? null );

			if ( 0 === $i ) {
				$out[] = array(
					'name' => $name,
					'join' => '',
					'on'   => null,
				);
				continue;
			}

			// EVERY table after the first joins on a condition, or the
			// definition is refused: a missing condition is a cartesian
			// product, which multiplies rows until the limit hides the damage.
			$on = $table['on'] ?? null;
			if ( ! is_array( $on ) || ! isset( $on['t'], $on['c'], $on['to'] ) ) {
				throw new QueryBuilderException( QueryBuilderException::CARTESIAN, array( 'table' => $name ) );
			}
			$join = $table['join'] ?? null;
			if ( self::INNER !== $join && self::LEFT !== $join ) {
				throw new QueryBuilderException( QueryBuilderException::BAD_JOIN_TYPE );
			}
			$from = self::index( $on['t'], $i ); // Must be an EARLIER table.

			$parsed = array(
				't'  => $from,
				'c'  => self::identifier( $on['c'] ),
				'to' => self::identifier( $on['to'] ),
			);

			// A multi-column join key (since 3.28.0): more pairs on the SAME
			// earlier table, all ANDed in the ON clause.
			$more = $on['and'] ?? null;
			if ( null !== $more && array() !== $more ) {
				if ( ! is_array( $more ) || ! array_is_list( $more ) || count( $more ) > self::MAX_JOIN_KEYS - 1 ) {
					throw new QueryBuilderException( QueryBuilderException::BAD_JOIN_KEYS, array( 'max' => self::MAX_JOIN_KEYS ) );
				}
				$pairs = array();
				foreach ( $more as $pair ) {
					if ( ! is_array( $pair ) ) {
						throw new QueryBuilderException( QueryBuilderException::BAD_JOIN_KEYS, array( 'max' => self::MAX_JOIN_KEYS ) );
					}
					$pairs[] = array(
						'c'  => self::identifier( $pair['c'] ?? null ),
						'to' => self::identifier( $pair['to'] ?? null ),
					);
				}
				$parsed['and'] = $pairs;
			}

			$out[] = array(
				'name' => $name,
				'join' => $join,
				'on'   => $parsed,
			);
		}

		return $out;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param mixed $raw
	 * @return list<array{t:int,c:string,label:string,agg?:string}>
	 */
	private static function parse_columns( $raw, int $tables ): array {
		if ( ! is_array( $raw ) || array() === $raw ) {
			throw new QueryBuilderException( QueryBuilderException::NO_COLUMNS );
		}
		if ( ! array_is_list( $raw ) ) {
			throw new QueryBuilderException( QueryBuilderException::SHAPE );
		}
		if ( count( $raw ) > self::MAX_COLUMNS ) {
			throw new QueryBuilderException( QueryBuilderException::TOO_MANY_COLUMNS, array( 'max' => self::MAX_COLUMNS ) );
		}

		$out = array();
		foreach ( $raw as $column ) {
			if ( ! is_array( $column ) ) {
				throw new QueryBuilderException( QueryBuilderException::SHAPE );
			}
			$entry = array(
				't'     => self::index( $column['t'] ?? null, $tables ),
				'c'     => self::identifier( $column['c'] ?? null ),
				'label' => self::label( $column['label'] ?? '' ),
			);
			$agg   = $column['agg'] ?? '';
			if ( '' !== $agg ) {
				if ( ! is_string( $agg ) || ! in_array( $agg, self::AGGREGATES, true ) ) {
					throw new QueryBuilderException( QueryBuilderException::BAD_AGGREGATE );
				}
				$entry['agg'] = $agg;
			}
			$out[] = $entry;
		}

		return $out;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param mixed $raw
	 * @return array{match:string,groups:list<array{match:string,conditions:list<array<string,mixed>>}>}
	 */
	private static function parse_where( $raw, int $tables, int &$subs ): array {
		if ( null === $raw || array() === $raw ) {
			return array(
				'match'  => 'all',
				'groups' => array(),
			);
		}
		if ( ! is_array( $raw ) ) {
			throw new QueryBuilderException( QueryBuilderException::SHAPE );
		}
		$groups = $raw['groups'] ?? array();
		if ( ! is_array( $groups ) || ! array_is_list( $groups ) ) {
			throw new QueryBuilderException( QueryBuilderException::SHAPE );
		}
		if ( count( $groups ) > self::MAX_GROUPS ) {
			throw new QueryBuilderException(
				QueryBuilderException::TOO_MANY_FILTERS,
				array(
					'groups'     => self::MAX_GROUPS,
					'conditions' => self::MAX_CONDITIONS,
				)
			);
		}

		$out = array();
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || ! isset( $group['conditions'] ) || ! is_array( $group['conditions'] ) || ! array_is_list( $group['conditions'] ) ) {
				throw new QueryBuilderException( QueryBuilderException::SHAPE );
			}
			if ( count( $group['conditions'] ) > self::MAX_CONDITIONS ) {
				throw new QueryBuilderException(
					QueryBuilderException::TOO_MANY_FILTERS,
					array(
						'groups'     => self::MAX_GROUPS,
						'conditions' => self::MAX_CONDITIONS,
					)
				);
			}
			$conditions = array();
			foreach ( $group['conditions'] as $condition ) {
				$conditions[] = self::parse_condition( $condition, $tables, $subs );
			}
			if ( array() === $conditions ) {
				continue; // An empty group constrains nothing; dropping it is not a coercion.
			}
			$out[] = array(
				'match'      => self::match( $group['match'] ?? 'all' ),
				'conditions' => $conditions,
			);
		}

		return array(
			'match'  => self::match( $raw['match'] ?? 'all' ),
			'groups' => $out,
		);
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param mixed $raw
	 * @return array<string,mixed> `{t,c,op,value}`, plus `sub` for a subquery operator.
	 */
	private static function parse_condition( $raw, int $tables, int &$subs ): array {
		if ( ! is_array( $raw ) ) {
			throw new QueryBuilderException( QueryBuilderException::SHAPE );
		}
		$op = $raw['op'] ?? null;
		if ( is_string( $op ) && in_array( $op, self::SUBQUERY_OPERATORS, true ) ) {
			++$subs;
			if ( $subs > self::MAX_SUBQUERIES ) {
				throw new QueryBuilderException(
					QueryBuilderException::BAD_SUBQUERY,
					array(
						'max'        => self::MAX_SUBQUERIES,
						'conditions' => self::MAX_SUB_CONDITIONS,
					)
				);
			}

			return array(
				't'     => self::index( $raw['t'] ?? null, $tables ),
				'c'     => self::identifier( $raw['c'] ?? null ),
				'op'    => $op,
				'value' => '',
				'sub'   => self::parse_subquery( $raw['sub'] ?? null ),
			);
		}

		$plain = self::parse_plain( $raw );

		return array(
			't'     => self::index( $raw['t'] ?? null, $tables ),
			'c'     => $plain['c'],
			'op'    => $plain['op'],
			'value' => $plain['value'],
		);
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * A plain (non-subquery) condition's column, operator and value.
	 *
	 * @param array<mixed> $raw
	 * @return array{c:string,op:string,value:string|list<string>}
	 */
	private static function parse_plain( array $raw ): array {
		$op = $raw['op'] ?? null;
		if ( ! is_string( $op ) || ! in_array( $op, self::OPERATORS, true ) ) {
			throw new QueryBuilderException( QueryBuilderException::BAD_OPERATOR );
		}

		$value = $raw['value'] ?? '';
		if ( in_array( $op, self::UNARY, true ) ) {
			$value = '';
		} elseif ( 'in' === $op ) {
			if ( ! is_array( $value ) || array() === $value || count( $value ) > self::MAX_IN_VALUES || ! array_is_list( $value ) ) {
				throw new QueryBuilderException( QueryBuilderException::BAD_VALUE, array( 'max' => self::MAX_IN_VALUES ) );
			}
			$list = array();
			foreach ( $value as $item ) {
				$list[] = self::value( $item );
			}
			$value = $list;
		} else {
			$value = self::value( $value );
		}

		return array(
			'c'     => self::identifier( $raw['c'] ?? null ),
			'op'    => $op,
			'value' => $value,
		);
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * A subquery: ONE table, the ONE column it yields (IN) or correlates on
	 * (EXISTS), and at most MAX_SUB_CONDITIONS plain conditions on that same
	 * table -- never another subquery (no nesting, by construction: only
	 * plain operators parse here).
	 *
	 * @param mixed $raw
	 * @return array{table:string,column:string,where:array{match:string,conditions:list<array{c:string,op:string,value:string|list<string>}>}}
	 */
	private static function parse_subquery( $raw ): array {
		$bounds = array(
			'max'        => self::MAX_SUBQUERIES,
			'conditions' => self::MAX_SUB_CONDITIONS,
		);
		if ( ! is_array( $raw ) ) {
			throw new QueryBuilderException( QueryBuilderException::BAD_SUBQUERY, $bounds );
		}
		$where      = $raw['where'] ?? array();
		$where      = is_array( $where ) ? $where : null;
		$conditions = null === $where ? null : ( $where['conditions'] ?? array() );
		if ( ! is_array( $conditions ) || ! array_is_list( $conditions ) || count( $conditions ) > self::MAX_SUB_CONDITIONS ) {
			throw new QueryBuilderException( QueryBuilderException::BAD_SUBQUERY, $bounds );
		}

		$parsed = array();
		foreach ( $conditions as $condition ) {
			if ( ! is_array( $condition ) ) {
				throw new QueryBuilderException( QueryBuilderException::SHAPE );
			}
			if ( in_array( $condition['op'] ?? null, self::SUBQUERY_OPERATORS, true ) ) {
				throw new QueryBuilderException( QueryBuilderException::BAD_SUBQUERY, $bounds ); // No nesting.
			}
			$parsed[] = self::parse_plain( $condition );
		}

		return array(
			'table'  => self::identifier( $raw['table'] ?? null ),
			'column' => self::identifier( $raw['column'] ?? null ),
			'where'  => array(
				'match'      => self::match( $where['match'] ?? 'all' ),
				'conditions' => $parsed,
			),
		);
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param mixed $raw
	 * @return list<array{t:int,c:string}>
	 */
	private static function parse_group( $raw, int $tables ): array {
		if ( null === $raw || array() === $raw ) {
			return array();
		}
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > self::MAX_GROUP_BY ) {
			throw new QueryBuilderException( QueryBuilderException::BAD_GROUP, array( 'max' => self::MAX_GROUP_BY ) );
		}

		$out  = array();
		$seen = array();
		foreach ( $raw as $ref ) {
			if ( ! is_array( $ref ) ) {
				throw new QueryBuilderException( QueryBuilderException::BAD_GROUP, array( 'max' => self::MAX_GROUP_BY ) );
			}
			$entry = array(
				't' => self::index( $ref['t'] ?? null, $tables ),
				'c' => self::identifier( $ref['c'] ?? null ),
			);
			$key   = $entry['t'] . ':' . $entry['c'];
			if ( isset( $seen[ $key ] ) ) {
				continue; // Grouping by a column twice is grouping by it once.
			}
			$seen[ $key ] = true;
			$out[]        = $entry;
		}

		return $out;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * HAVING: conditions on AGGREGATE output columns, referenced by their
	 * 0-based position in `columns`.
	 *
	 * @param mixed                                                 $raw
	 * @param list<array{t:int,c:string,label:string,agg?:string}> $columns
	 * @return array{match:string,conditions:list<array{col:int,op:string,value:string}>}
	 */
	private static function parse_having( $raw, array $columns ): array {
		if ( null === $raw || array() === $raw ) {
			return array(
				'match'      => 'all',
				'conditions' => array(),
			);
		}
		$conditions = is_array( $raw ) ? ( $raw['conditions'] ?? array() ) : null;
		if ( ! is_array( $conditions ) || ! array_is_list( $conditions ) || count( $conditions ) > self::MAX_CONDITIONS ) {
			throw new QueryBuilderException(
				QueryBuilderException::TOO_MANY_FILTERS,
				array(
					'groups'     => self::MAX_GROUPS,
					'conditions' => self::MAX_CONDITIONS,
				)
			);
		}

		$out = array();
		foreach ( $conditions as $condition ) {
			if ( ! is_array( $condition ) ) {
				throw new QueryBuilderException( QueryBuilderException::SHAPE );
			}
			$col = self::index( $condition['col'] ?? null, count( $columns ) );
			if ( ! isset( $columns[ $col ]['agg'] ) ) {
				throw new QueryBuilderException( QueryBuilderException::HAVING_NOT_AGGREGATE, array( 'column' => $columns[ $col ]['c'] ) );
			}
			$op = $condition['op'] ?? null;
			if ( ! is_string( $op ) || ! in_array( $op, self::HAVING_OPERATORS, true ) ) {
				throw new QueryBuilderException( QueryBuilderException::BAD_OPERATOR );
			}
			$out[] = array(
				'col'   => $col,
				'op'    => $op,
				'value' => self::value( $condition['value'] ?? '' ),
			);
		}

		return array(
			'match'      => self::match( $raw['match'] ?? 'all' ),
			'conditions' => $out,
		);
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param mixed $raw
	 * @return list<array<string,int|string>>
	 */
	private static function parse_order( $raw, int $tables, int $columns ): array {
		if ( null === $raw || array() === $raw ) {
			return array();
		}
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > self::MAX_ORDER ) {
			throw new QueryBuilderException( QueryBuilderException::BAD_ORDER, array( 'max' => self::MAX_ORDER ) );
		}

		$out = array();
		foreach ( $raw as $order ) {
			if ( ! is_array( $order ) ) {
				throw new QueryBuilderException( QueryBuilderException::BAD_ORDER, array( 'max' => self::MAX_ORDER ) );
			}
			$dir = $order['dir'] ?? 'asc';
			if ( 'asc' !== $dir && 'desc' !== $dir ) {
				throw new QueryBuilderException( QueryBuilderException::BAD_ORDER, array( 'max' => self::MAX_ORDER ) );
			}
			if ( array_key_exists( 'col', $order ) ) {
				// By output column position (since 3.28.0) -- how an
				// aggregate is sorted on.
				$out[] = array(
					'col' => self::index( $order['col'], $columns ),
					'dir' => $dir,
				);
				continue;
			}
			$out[] = array(
				't'   => self::index( $order['t'] ?? null, $tables ),
				'c'   => self::identifier( $order['c'] ?? null ),
				'dir' => $dir,
			);
		}

		return $out;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * THE GROUPING RULE (ONLY_FULL_GROUP_BY, enforced here so the answer
	 * never depends on the server's sql_mode): once the query aggregates,
	 * every plain selected column and every column sort must be one of the
	 * GROUP BY columns -- otherwise MySQL would return an arbitrary row's
	 * value for it. HAVING without any aggregate column is refused at parse
	 * (`having_not_aggregate`), so it can only appear in an aggregate query.
	 *
	 * @param list<array{t:int,c:string,label:string,agg?:string}>                 $columns
	 * @param list<array{t:int,c:string}>                                           $group
	 * @param array{match:string,conditions:list<array{col:int,op:string,value:string}>} $having
	 * @param list<array<string,int|string>>                                        $order
	 */
	private static function require_grouped( array $columns, array $group, array $having, array $order ): void {
		$aggregate = array() !== $group || array() !== $having['conditions'];
		foreach ( $columns as $column ) {
			if ( isset( $column['agg'] ) ) {
				$aggregate = true;
			}
		}
		if ( ! $aggregate ) {
			return;
		}

		$grouped = array();
		foreach ( $group as $ref ) {
			$grouped[ $ref['t'] . ':' . $ref['c'] ] = true;
		}
		foreach ( $columns as $column ) {
			if ( ! isset( $column['agg'] ) && ! isset( $grouped[ $column['t'] . ':' . $column['c'] ] ) ) {
				throw new QueryBuilderException( QueryBuilderException::UNGROUPED_COLUMN, array( 'column' => $column['c'] ) );
			}
		}
		foreach ( $order as $sort ) {
			if ( isset( $sort['t'], $sort['c'] ) && ! isset( $grouped[ $sort['t'] . ':' . $sort['c'] ] ) ) {
				throw new QueryBuilderException( QueryBuilderException::UNGROUPED_COLUMN, array( 'column' => (string) $sort['c'] ) );
			}
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param mixed $raw
	 */
	private static function parse_limit( $raw ): int {
		if ( is_string( $raw ) && 1 === preg_match( '/^[0-9]{1,6}$/D', $raw ) ) {
			$raw = (int) $raw;
		}
		if ( ! is_int( $raw ) || $raw < 1 || $raw > self::MAX_ROWS ) {
			throw new QueryBuilderException( QueryBuilderException::BAD_LIMIT, array( 'max' => self::MAX_ROWS ) );
		}

		return $raw;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * A table (or output column) position: an integer in [0, $below).
	 *
	 * @param mixed $raw
	 */
	private static function index( $raw, int $below ): int {
		if ( is_string( $raw ) && 1 === preg_match( '/^[0-9]{1,2}$/D', $raw ) ) {
			$raw = (int) $raw;
		}
		if ( ! is_int( $raw ) || $raw < 0 || $raw >= $below ) {
			throw new QueryBuilderException( QueryBuilderException::BAD_REFERENCE );
		}

		return $raw;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param mixed $raw
	 */
	private static function identifier( $raw ): string {
		if ( ! is_string( $raw ) || ! SchemaPolicy::is_identifier( $raw ) ) {
			throw new QueryBuilderException( QueryBuilderException::BAD_IDENTIFIER );
		}

		return $raw;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param mixed $raw
	 */
	private static function match( $raw ): string {
		if ( 'all' !== $raw && 'any' !== $raw ) {
			throw new QueryBuilderException( QueryBuilderException::SHAPE );
		}

		return $raw;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * A condition value: text of at most MAX_VALUE characters. Numbers arrive
	 * as numbers from JSON; they are carried as their text. The compiler
	 * types it against the column.
	 *
	 * @param mixed $raw
	 */
	private static function value( $raw ): string {
		if ( is_int( $raw ) || is_float( $raw ) ) {
			$raw = (string) $raw;
		}
		if ( ! is_string( $raw ) || mb_strlen( $raw, 'UTF-8' ) > self::MAX_VALUE || 1 !== preg_match( '//u', $raw ) ) {
			throw new QueryBuilderException( QueryBuilderException::BAD_VALUE, array( 'max' => self::MAX_VALUE ) );
		}

		return $raw;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * A column label: text with control characters replaced, trimmed, at
	 * most MAX_LABEL characters. Blank means "the compiler's default
	 * label". It is DATA, like any column label: every surface escapes it
	 * at output, so nothing here pretends to sanitize markup.
	 *
	 * @param mixed $raw
	 */
	private static function label( $raw ): string {
		if ( ! is_string( $raw ) || 1 !== preg_match( '//u', $raw ) ) {
			throw new QueryBuilderException( QueryBuilderException::SHAPE );
		}
		$text = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $raw ) );

		return mb_substr( $text, 0, self::MAX_LABEL, 'UTF-8' );
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
}
