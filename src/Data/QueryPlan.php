<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Data;

use Ops404DataTables\Database\Schema;

/** Prepared SQL fragments shared by count/page, facets and keyset export. */
final class QueryPlan {
	private const FORMULA_ERROR_CODES = array(
		'ERROR_COMPLEXITY',
		'ERROR_DIVIDE_BY_ZERO',
		'ERROR_INVALID_AST',
		'ERROR_INVALID_NUMBER',
		'ERROR_NODE_LIMIT',
		'ERROR_NON_FINITE',
		'ERROR_OVERFLOW',
		'ERROR_REFERENCE_LIMIT',
		'ERROR_TRIG_DOMAIN',
		'ERROR_UNRESOLVED_REFERENCE',
	);

	public string $from;
	public string $where;
	public string $order;
	public string $select;
	public string $outer_order;
	public bool $text_order = false;
	/** True when the projection-less wide search composed per-column cell joins that already sit at the table ceiling. */
	public bool $wide_search_fallback = false;
	/** @var list<array{expression:string,direction:string,field:string,nullable:bool,state_index:?int}> */
	private array $sorts = array();
	/** @var array<string,string> */
	private array $aliases = array();
	private string $row_id = 'r.id';
	/** Alias every later cell join anchors to: the rows table, or the first typed index alias, or the search document alias. */
	private string $base = 'r';
	/** The driving alias's row-identity column: rows.id, or row_id on the typed index and search documents. */
	private string $base_row = 'r.id';
	/** True until the first typed alias promotion materializes an index-first FROM. */
	private bool $index_pending = false;
	private int $table_id;
	private int $batch_id;

	public function __construct( int $table_id, int $batch_id, QuerySpec $spec, bool $ordered_page = false, ?SearchProjection $projection = null, string $generation = '', bool $include_order = true ) {
		global $wpdb;
		$this->table_id = $table_id;
		$this->batch_id = $batch_id;
		// Count/facet consumers use the same validated predicates without
		// manufacturing order-only joins. Existing callers retain full ordering.
		$sorts = $include_order ? $spec->sorts() : array();
		// -- driving-table choice (the gap-4 performance lineage) ---------------
		// A deep page used to pay one scattered clustered-index lookup per row
		// when the rows table drove the join, because typed cells of one column
		// are stored contiguously by (table_id, batch_id, col_key, row_id) but
		// were probed in row order. Three driving choices replace that:
		//  - a projection search drives from its one search document, so the
		//    substring scan reads documents sequentially instead of per-row;
		//  - an ordered page without row predicates drives from the first sort
		//    column's own cell range and never touches the rows table until the
		//    bounded page is chosen (late row lookup);
		//  - a count over row predicates reads the first predicate column's
		//    cells directly: the rows join it 1:1 on the primary key and adds
		//    no row the cell range does not already cover.
		if ( '' !== $spec->search() && null !== $projection ) {
			$documents      = Schema::search_documents_table();
			$rows_table     = Schema::rows_table();
			$this->from     = "FROM {$documents} qsearch STRAIGHT_JOIN {$rows_table} r ON r.id = qsearch.row_id AND r.table_id = qsearch.table_id AND r.batch_id = qsearch.batch_id";
			$this->where    = $wpdb->prepare( 'qsearch.table_id = %d AND qsearch.batch_id = %d AND qsearch.generation = %s', $table_id, $batch_id, $generation );
			$this->base     = 'qsearch';
			$this->row_id   = 'qsearch.row_id';
			$this->base_row = 'qsearch.row_id';
		} elseif ( $ordered_page && array() === $spec->tokens() && '' === $spec->search() && array() !== $sorts && '' !== $sorts[0]['column'] ) {
			$this->from          = '';
			$this->where         = '';
			$this->index_pending = true;
		} elseif ( ! $ordered_page && array() !== $spec->tokens() ) {
			$this->from          = '';
			$this->where         = '';
			$this->index_pending = true;
		} else {
			$this->from  = 'FROM ' . Schema::rows_table() . ' r';
			$this->where = $wpdb->prepare( 'r.table_id = %d AND r.batch_id = %d', $table_id, $batch_id );
		}
		if ( $ordered_page && 1 === count( $sorts ) && 'num_val' === $sorts[0]['field'] && ! $spec->is_stateful_sort( $sorts[0]['column'] ) && 'asc' === $sorts[0]['direction'] && array() === $spec->tokens() && '' === $spec->search() ) {
			// An unfiltered numeric page can walk the maintained value/row-ID
			// index directly. Starting from raw rows instead makes a late CSV
			// chunk filesort the remaining table again for every 100 rows.
			$index = Schema::index_table();
			$rows  = Schema::rows_table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Schema identifiers and index name; all data is prepared.
			$this->from                           = "FROM {$index} q0 FORCE INDEX (sort_num) STRAIGHT_JOIN {$rows} r ON r.id = q0.row_id AND r.table_id = q0.table_id AND r.batch_id = q0.batch_id";
			$this->where                          = $wpdb->prepare( 'q0.table_id = %d AND q0.batch_id = %d AND q0.col_key = %s', $table_id, $batch_id, $sorts[0]['column'] );
			$this->aliases[ $sorts[0]['column'] ] = 'q0';
			$this->row_id                         = 'q0.row_id';
			$this->index_pending                  = false;
		}
		$order  = array();
		$outer  = array();
		$select = array();
		foreach ( $sorts as $sort ) {
			if ( $spec->is_stateful_sort( $sort['column'] ) ) {
				// A formula cell sorts by its closed state first, so values
				// precede nulls and errors in either requested direction.
				$alias       = $this->column( $sort['column'] );
				$state_index = count( $this->sorts );
				$components  = array(
					array(
						'expression'  => $alias . '.value_state',
						'direction'   => 'ASC',
						'field'       => 'value_state',
						'nullable'    => false,
						'state_index' => $state_index,
					),
					array(
						'expression'  => $alias . '.num_val',
						'direction'   => strtoupper( $sort['direction'] ),
						'field'       => 'formula_num_val',
						'nullable'    => true,
						'state_index' => $state_index,
					),
					array(
						'expression'  => $alias . '.error_code COLLATE utf8mb4_bin',
						'direction'   => 'ASC',
						'field'       => 'formula_error_code',
						'nullable'    => false,
						'state_index' => $state_index,
					),
				);
			} else {
				$expression = '' === $sort['column'] ? 'r.row_index' : $this->column( $sort['column'] ) . '.' . $sort['field'];
				$components = array(
					array(
						'expression'  => $expression,
						'direction'   => strtoupper( $sort['direction'] ),
						'field'       => $sort['field'],
						'nullable'    => false,
						'state_index' => null,
					),
				);
			}
			foreach ( $components as $component ) {
				$number           = count( $this->sorts );
				$this->sorts[]    = $component;
				$this->text_order = $this->text_order || 'str_val' === $component['field'];
				$order[]          = $component['expression'] . ' ' . $component['direction'];
				$outer[]          = 'page_rows.sort_value' . $number . ' ' . $component['direction'];
				$select[]         = $component['expression'] . ' AS sort_value' . $number;
			}
		}
		$order[]           = $this->row_id . ' ASC';
		$outer[]           = 'page_rows.id ASC';
		$this->order       = implode( ', ', $order );
		$this->outer_order = implode( ', ', $outer );
		$this->select      = implode( ', ', $select );
		$stack             = array();
		foreach ( $spec->tokens() as $token ) {
			if ( '' !== $token['relation'] ) {
				$children = array_splice( $stack, -$token['count'] );
				$stack[]  = '(' . implode( ' ' . strtoupper( $token['relation'] ) . ' ', $children ) . ')';
				continue;
			}
			$field = $this->column( $token['column'] ) . '.' . $token['field'];
			if ( in_array( $token['operator'], array( 'in', 'not_in' ), true ) ) {
				$values = array();
				foreach ( $token['values'] as $value ) {
					$values[] = $this->value( $value, $token['field'] );
				}
				$stack[] = $field . ( 'in' === $token['operator'] ? ' IN (' : ' NOT IN (' ) . implode( ',', $values ) . ')';
				continue;
			}
			$operators = array(
				'eq'       => '=',
				'gt'       => '>',
				'gte'      => '>=',
				'lt'       => '<',
				'lte'      => '<=',
				'prefix'   => 'LIKE',
				'contains' => 'LIKE',
			);
			$value     = $token['values'][0];
			if ( in_array( $token['operator'], array( 'prefix', 'contains' ), true ) ) {
				$value = ( 'contains' === $token['operator'] ? '%' : '' ) . $wpdb->esc_like( $value ) . '%';
			}
			$stack[] = $field . ' ' . $operators[ $token['operator'] ] . ' ' . $this->value( $value, $token['field'] );
		}
		if ( array() !== $stack ) {
			$this->where .= ( '' === $this->where ? '' : ' AND ' ) . $stack[0];
		}
		if ( '' !== $spec->search() && null !== $projection ) {
			if ( $projection->keys() !== $spec->search_columns() || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $generation ) ) {
				throw new QueryException( 'query_stale', esc_html__( 'The search projection changed. Rebuild it, then reload the preview.', '404ops-data-tables' ), 409 );
			}
			// One complete ordered document replaces all global-search cell joins;
			// the document is the driving table (see the constructor), so only the
			// substring predicate is appended here.
			$this->where .= ( '' === $this->where ? '' : ' AND ' ) . 'qsearch.search_text COLLATE utf8mb4_bin LIKE ' . $wpdb->prepare( '%s', '%' . $wpdb->esc_like( $spec->search() ) . '%' );
		} elseif ( '' !== $spec->search() ) {
			$index                      = Schema::index_table();
			$base                       = $this->base;
			$base_row                   = $this->base_row;
			$parts                      = array();
			$this->wide_search_fallback = true;
			foreach ( $spec->search_columns() as $key ) {
				// Reuse direct aliases for ordinary projections. Reserve one
				// joined table for a later facet column, keeping the containing
				// query below MySQL's 61-table limit even with 64 search fields.
				if ( isset( $this->aliases[ $key ] ) || count( $this->aliases ) < 59 ) {
					$parts[] = $this->column( $key ) . '.search_val';
					continue;
				}
				// Only overflow fields need a correlated scalar lookup. Preserve
				// complete values and caller order, including phrases spanning
				// the direct-join/scalar boundary and intervening empty fields.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema identifier; every key is prepared.
				$parts[] = $wpdb->prepare( "COALESCE((SELECT qs.search_val FROM {$index} qs WHERE qs.table_id = {$base}.table_id AND qs.batch_id = {$base}.batch_id AND qs.row_id = {$base_row} AND qs.col_key = %s),'')", $key );
			}
			$this->where .= " AND CONCAT_WS(' '," . implode( ',', $parts ) . ') COLLATE utf8mb4_bin LIKE ' . $wpdb->prepare( '%s', '%' . $wpdb->esc_like( $spec->search() ) . '%' );
		}
		// HIDDEN ROWS (dt#23 / P12), last and on the plan's OWN row identity
		// (`row_id`): the alias the driving-table choice above -- rows table,
		// typed index, or search document -- actually settled on, which is
		// why this one predicate is right in every branch, count and facet
		// plans included. The ids are the table's server-side hidden set
		// (QuerySpec::hidden_row_ids(): cast ints, bounded by HiddenRows::MAX),
		// never request text.
		$hidden = $spec->hidden_row_ids();
		if ( array() !== $hidden ) {
			$this->where .= ( '' === $this->where ? '' : ' AND ' ) . $this->row_id . ' NOT IN (' . implode( ',', array_map( 'intval', $hidden ) ) . ')';
		}
	}

	/** Returns the closed alias for an already policy-validated column. */
	public function column( string $key ): string {
		global $wpdb;
		if ( ! isset( $this->aliases[ $key ] ) ) {
			$alias = 'q' . count( $this->aliases );
			$index = Schema::index_table();
			if ( $this->index_pending ) {
				// The first typed alias becomes the driving table: one contiguous
				// clustered range per column instead of a lookup per row.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema and generated alias identifiers; every identity value is prepared.
				$this->from = "FROM {$index} {$alias}";
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Generated alias identifier; the identity values and key are prepared.
				$this->where         = $wpdb->prepare( "{$alias}.table_id = %d AND {$alias}.batch_id = %d AND {$alias}.col_key = %s", $this->table_id, $this->batch_id, $key );
				$this->base          = $alias;
				$this->row_id        = "{$alias}.row_id";
				$this->base_row      = "{$alias}.row_id";
				$this->index_pending = false;
			} else {
				$base     = $this->base;
				$base_row = $this->base_row;
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema and generated alias identifiers; the key is prepared.
				$this->from .= $wpdb->prepare( " INNER JOIN {$index} {$alias} ON {$alias}.table_id = {$base}.table_id AND {$alias}.batch_id = {$base}.batch_id AND {$alias}.row_id = {$base_row} AND {$alias}.col_key = %s", $key );
			}
			$this->aliases[ $key ] = $alias;
		}
		return $this->aliases[ $key ];
	}

	/** Row identity expression of the plan's driving table. */
	public function row_id(): string {
		return $this->row_id;
	}

	/** @return list<string> The sort-value column names this plan's select exposes. */
	public function sort_value_columns(): array {
		$columns = array();
		foreach ( array_keys( $this->sorts ) as $number ) {
			$columns[] = 'sort_value' . $number;
		}
		return $columns;
	}

	private function value( string $value, string $field ): string {
		global $wpdb;
		return 'num_val' === $field ? $wpdb->prepare( 'CAST(%s AS DECIMAL(42,12))', $value ) : $wpdb->prepare( '%s', $value );
	}

	/** @param array<string,mixed> $row */
	public function cursor( array $row, string $identity ): string {
		$values = array();
		foreach ( $this->sorts as $number => $_sort ) {
			$key = 'sort_value' . $number;
			if ( ! array_key_exists( $key, $row ) || ( null !== $row[ $key ] && ! is_string( $row[ $key ] ) ) ) {
				throw self::invalid_cursor();
			}
			$values[] = $row[ $key ];
		}
		$this->validate_cursor_values( $values );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Bounded data-only continuation, never executable code.
		return base64_encode(
			(string) wp_json_encode(
				array(
					'identity' => $identity,
					'id'       => (int) $row['id'],
					'values'   => $values,
				),
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			)
		);
	}

	/** Adds a strict lexicographic keyset, including the ascending row-ID tie. */
	public function after( string $cursor, string $identity ): void {
		if ( strlen( $cursor ) > 524288 ) {
			throw self::invalid_cursor();
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Strict data decoding followed by bounded JSON and field validation.
		$decoded = base64_decode( $cursor, true );
		$data    = false === $decoded ? null : json_decode( $decoded, true, 8 );
		if ( ! is_array( $data ) || count( $data ) !== 3 || ! isset( $data['identity'], $data['id'], $data['values'] ) || ! is_string( $data['identity'] ) || ! hash_equals( $identity, $data['identity'] ) || ! is_int( $data['id'] ) || $data['id'] < 1 || ! is_array( $data['values'] ) || array_values( $data['values'] ) !== $data['values'] || count( $data['values'] ) !== count( $this->sorts ) ) {
			throw self::invalid_cursor();
		}
		/** @var list<string|null> $values */
		$values = $data['values'];
		$this->validate_cursor_values( $values );
		$equals = array();
		$terms  = array();
		foreach ( $this->sorts as $number => $sort ) {
			$value   = $values[ $number ];
			$literal = $this->cursor_literal( $value, $sort['field'] );
			if ( null !== $value ) {
				$terms[] = '(' . implode( ' AND ', array_merge( $equals, array( $sort['expression'] . ( 'ASC' === $sort['direction'] ? ' > ' : ' < ' ) . $literal ) ) ) . ')';
			}
			$equals[] = $sort['expression'] . ( $sort['nullable'] ? '<=>' : '=' ) . $literal;
		}
		global $wpdb;
		$terms[]      = '(' . implode( ' AND ', array_merge( $equals, array( $this->row_id . $wpdb->prepare( ' > %d', $data['id'] ) ) ) ) . ')';
		$this->where .= ' AND (' . implode( ' OR ', $terms ) . ')';
	}

	/** @param list<string|null> $values */
	private function validate_cursor_values( array $values ): void {
		foreach ( $this->sorts as $number => $sort ) {
			$value = $values[ $number ] ?? null;
			if ( 'value_state' === $sort['field'] ) {
				if ( ! is_string( $value ) || ! in_array( $value, array( '0', '1', '2' ), true ) ) {
					throw self::invalid_cursor();
				}
				continue;
			}
			if ( 'formula_num_val' === $sort['field'] ) {
				$state = $values[ (int) $sort['state_index'] ] ?? null;
				if ( ( '0' === $state && ! self::is_formula_decimal_cursor( $value ) ) || ( '0' !== $state && null !== $value ) ) {
					throw self::invalid_cursor();
				}
				continue;
			}
			if ( 'formula_error_code' === $sort['field'] ) {
				$state = $values[ (int) $sort['state_index'] ] ?? null;
				if ( ( '2' === $state && ( ! is_string( $value ) || ! in_array( $value, self::FORMULA_ERROR_CODES, true ) ) ) || ( '2' !== $state && '' !== $value ) ) {
					throw self::invalid_cursor();
				}
				continue;
			}
			if ( ! is_string( $value ) || strlen( $value ) > QueryValue::MAX_TEXT_BYTES || ! mb_check_encoding( $value, 'UTF-8' ) || ( 'str_val' !== $sort['field'] && ! self::is_decimal_cursor( $value ) ) ) {
				throw self::invalid_cursor();
			}
		}
	}

	/** @param string|null $value */
	private function cursor_literal( $value, string $field ): string {
		global $wpdb;
		if ( null === $value ) {
			return 'NULL';
		}
		if ( 'value_state' === $field ) {
			return $wpdb->prepare( '%d', (int) $value );
		}
		if ( in_array( $field, array( 'num_val', 'row_index', 'formula_num_val' ), true ) ) {
			return $this->value( $value, 'num_val' );
		}
		return $wpdb->prepare( '%s', $value );
	}

	/** @param mixed $value */
	private static function is_decimal_cursor( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^-?(?:0|[1-9][0-9]{0,29})(?:\.[0-9]{1,12})?$/D', $value );
	}

	/**
	 * A negative zero would order before a value equal to it.
	 *
	 * @param mixed $value
	 */
	private static function is_formula_decimal_cursor( $value ): bool {
		return self::is_decimal_cursor( $value ) && 1 !== preg_match( '/^-0(?:\.0+)?$/D', (string) $value );
	}

	private static function invalid_cursor(): QueryException {
		return new QueryException( 'query_cursor', esc_html__( 'The continuation does not match this query. Restart from the beginning.', '404ops-data-tables' ), 409 );
	}
}
