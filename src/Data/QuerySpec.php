<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Data;

use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\TableDef;

/**
 * One bounded, normalized specification shared by pages, facets and exports.
 * The projection is supplied by the caller's policy, never by query parameters.
 * Predicate groups become postfix tokens, avoiding an unbounded recursive SQL AST.
 *
 * @phpstan-type PredicateToken array{column:string,operator:string,values:list<string>,field:string,relation:string,count:int}
 * @phpstan-type SortSpec array{column:string,direction:string,field:string}
 */
final class QuerySpec {
	public const MAX_SORTS      = 3;
	public const MAX_SET_VALUES = 50;
	public const MAX_DEPTH      = 3;
	public const VERSION        = 'query-spec-v2';

	private int $page;
	private int $per_page;
	/** @var array<string,ColumnDef> */
	private array $columns = array();
	/** @var list<string>|null */
	private ?array $projection;
	/** @var list<SortSpec> */
	private array $sorts = array();
	/** @var array<string,true> Server-identified formula columns with closed value states. */
	private array $stateful_columns = array();
	/** @var list<PredicateToken> */
	private array $tokens  = array();
	private string $search = '';
	/** @var list<string> */
	private array $search_columns = array();
	private int $leaves           = 0;
	private string $date_order;
	/** @var list<int> Server-restored hidden-row set (dt#23 / P12); never a request parameter. */
	private array $hidden_row_ids = array();

	/**
	 * @param array<string,mixed> $params
	 * @param array<mixed>|null $allowed_columns Validated server projection; null is administrator use; [] is denied.
	 * @param array<mixed>      $stateful_columns Server-restored formula keys; never request parameters.
	 */
	public function __construct( TableDef $table, array $params, ?array $allowed_columns = null, array $stateful_columns = array() ) {
		$this->date_order     = (string) $table->setting( 'date_order' );
		$this->hidden_row_ids = $table->hidden_rows()->ids();
		foreach ( $table->columns() as $column ) {
			$this->columns[ $column->key() ] = $column;
		}
		if ( array_values( $stateful_columns ) !== $stateful_columns || count( $stateful_columns ) > QueryService::MAX_COLUMNS ) {
			throw self::invalid();
		}
		foreach ( $stateful_columns as $key ) {
			if ( ! is_string( $key ) || ! isset( $this->columns[ $key ] ) || ! ColumnType::is_numeric( $this->columns[ $key ]->type() ) || isset( $this->stateful_columns[ $key ] ) ) {
				throw self::invalid();
			}
			$this->stateful_columns[ $key ] = true;
		}
		$this->projection = null;
		if ( null !== $allowed_columns ) {
			if ( array() === $allowed_columns || array_values( $allowed_columns ) !== $allowed_columns || count( $allowed_columns ) > QueryService::MAX_COLUMNS ) {
				throw self::invalid();
			}
			$allowed    = array();
			$projection = array();
			foreach ( $allowed_columns as $key ) {
				if ( ! is_string( $key ) || ! isset( $this->columns[ $key ] ) || isset( $allowed[ $key ] ) ) {
					throw self::invalid();
				}
				$allowed[ $key ] = $this->columns[ $key ];
				$projection[]    = $key;
			}
			$this->columns    = $allowed;
			$this->projection = $projection;
		}
		$known = array( 'page', 'per_page', 'sort', 'direction', 'filters', 'generation', 'sorts', 'search', 'where' );
		$page  = $params['page'] ?? 1;
		$size  = $params['per_page'] ?? 25;
		if ( array() !== array_diff( array_keys( $params ), $known ) || ! is_int( $page ) || $page < 1 || $page > 10000000 || ! is_int( $size ) || $size < 1 || $size > QueryService::MAX_PAGE ) {
			throw self::invalid();
		}
		$this->page     = $page;
		$this->per_page = $size;
		$this->parse_sorts( $params );
		$filters = $params['filters'] ?? array();
		if ( ! is_array( $filters ) || array_values( $filters ) !== $filters || count( $filters ) > QueryService::MAX_FILTERS ) {
			throw self::invalid();
		}
		if ( array_key_exists( 'where', $params ) ) {
			if ( array() !== $filters ) {
				throw self::invalid();
			}
			$this->parse_node( $params['where'], 0 );
		} elseif ( array() !== $filters ) {
			$this->parse_node(
				array(
					'relation'   => 'and',
					'conditions' => $filters,
				),
				0
			);
		}
		if ( array_key_exists( 'search', $params ) ) {
			$this->parse_search( $params['search'] );
		}
	}

	/** @param array<string,mixed> $params */
	private function parse_sorts( array $params ): void {
		$legacy    = $params['sort'] ?? '';
		$direction = $params['direction'] ?? 'asc';
		if ( ! is_string( $legacy ) || ! in_array( $direction, array( 'asc', 'desc' ), true ) ) {
			throw self::invalid();
		}
		$sorts = array_key_exists( 'sorts', $params ) ? $params['sorts'] : ( '' === $legacy ? array() : array(
			array(
				'column'    => $legacy,
				'direction' => $direction,
			),
		) );
		if ( ( array_key_exists( 'sorts', $params ) && '' !== $legacy ) || ! is_array( $sorts ) || array_values( $sorts ) !== $sorts || count( $sorts ) > self::MAX_SORTS ) {
			throw self::invalid();
		}
		$seen = array();
		foreach ( $sorts as $sort ) {
			if ( ! is_array( $sort ) || count( $sort ) !== 2 || ! isset( $sort['column'], $sort['direction'] ) || ! is_string( $sort['column'] ) || ! in_array( $sort['direction'], array( 'asc', 'desc' ), true ) || isset( $seen[ $sort['column'] ] ) ) {
				throw self::invalid();
			}
			$column                  = $this->column( $sort['column'], false );
			$this->sorts[]           = array(
				'column'    => $column->key(),
				'direction' => $sort['direction'],
				'field'     => self::field( $column ),
			);
			$seen[ $sort['column'] ] = true;
		}
		if ( array() === $this->sorts ) {
			$this->sorts[] = array(
				'column'    => '',
				'direction' => $direction,
				'field'     => 'row_index',
			);
		}
	}

	/** @param mixed $node Untrusted bounded group or leaf. */
	private function parse_node( $node, int $depth ): void {
		if ( ! is_array( $node ) || $depth > self::MAX_DEPTH ) {
			throw self::invalid();
		}
		if ( isset( $node['relation'] ) ) {
			$children = $node['conditions'] ?? null;
			if ( count( $node ) !== 2 || ! in_array( $node['relation'], array( 'and', 'or' ), true ) || ! is_array( $children ) || array() === $children || array_values( $children ) !== $children || count( $children ) > QueryService::MAX_FILTERS ) {
				throw self::invalid();
			}
			foreach ( $children as $child ) {
				$this->parse_node( $child, $depth + 1 );
			}
			$this->tokens[] = array(
				'column'   => '',
				'operator' => '',
				'values'   => array(),
				'field'    => '',
				'relation' => $node['relation'],
				'count'    => count( $children ),
			);
			return;
		}
		if ( ++$this->leaves > QueryService::MAX_FILTERS || count( $node ) !== 3 || ! isset( $node['column'], $node['operator'], $node['value'] ) || ! is_string( $node['column'] ) || ! is_string( $node['operator'] ) ) {
			throw self::invalid();
		}
		$column = $this->column( $node['column'] );
		if ( ! in_array( $node['operator'], self::operators( $column ), true ) ) {
			throw self::invalid();
		}
		$set = in_array( $node['operator'], array( 'in', 'not_in' ), true );
		$raw = $set ? $node['value'] : array( $node['value'] );
		if ( ! is_array( $raw ) || array() === $raw || array_values( $raw ) !== $raw || count( $raw ) > self::MAX_SET_VALUES ) {
			throw self::invalid();
		}
		$values = array();
		foreach ( $raw as $value ) {
			if ( ! is_string( $value ) ) {
				throw self::invalid();
			}
			// Stateful columns' predicates normalize in MAJOR units (see
			// QueryValue::normalize_stateful) — the typed index stores the
			// engine's precision decimal, not a source column's minor units.

			$values[] = isset( $this->stateful_columns[ $column->key() ] )
				? QueryValue::normalize_stateful( $column, $value, $this->date_order )
				: QueryValue::normalize( $column, $value, $this->date_order );
		}
		$this->tokens[] = array(
			'column'   => $column->key(),
			'operator' => $node['operator'],
			'values'   => array_values( array_unique( $values ) ),
			'field'    => self::field( $column ),
			'relation' => '',
			'count'    => 0,
		);
	}

	/** @param mixed $search Untrusted global substring search. */
	private function parse_search( $search ): void {
		if ( ! is_array( $search ) || count( $search ) !== 2 || ! isset( $search['value'], $search['columns'] ) || ! is_string( $search['value'] ) || ! is_array( $search['columns'] ) || array() === $search['columns'] || array_values( $search['columns'] ) !== $search['columns'] || count( $search['columns'] ) > QueryService::MAX_COLUMNS ) {
			throw self::invalid();
		}
		$this->search = QueryValue::search_term( $search['value'] );
		foreach ( $search['columns'] as $key ) {
			if ( ! is_string( $key ) || ! isset( $this->columns[ $key ] ) || in_array( $key, $this->search_columns, true ) ) {
				throw self::invalid();
			}
			// Global search includes approved display fields independently of
			// whether their dedicated per-column filter control is enabled.
			$this->search_columns[] = $key;
		}
	}

	public function column( string $key, bool $filterable = true ): ColumnDef {
		if ( ! isset( $this->columns[ $key ] ) || ( $filterable ? ! $this->columns[ $key ]->is_filterable() : ! $this->columns[ $key ]->is_sortable() ) ) {
			throw self::invalid();
		}
		return $this->columns[ $key ];
	}

	public function page(): int {
		return $this->page; }
	public function per_page(): int {
		return $this->per_page; }
	/** @return list<SortSpec> */
	public function sorts(): array {
		return $this->sorts; }
	public function is_stateful_sort( string $key ): bool {
		return isset( $this->stateful_columns[ $key ] ); }
	/** @return list<PredicateToken> */
	public function tokens(): array {
		return $this->tokens; }
	public function search(): string {
		return $this->search; }
	/** @return list<string> */
	public function search_columns(): array {
		return $this->search_columns; }

	/**
	 * @param array<string,mixed>                                                $data
	 * @param array<string,array{state:string,value:?string,error_code:?string}> $formula_states Verified formula states for this row.
	 * @return array<string,mixed>
	 */
	public function project( array $data, array $formula_states = array() ): array {
		if ( null === $this->projection ) {
			$result = $data;
		} else {
			$result = array();
			foreach ( $this->projection as $key ) {
				$result[ $key ] = $data[ $key ] ?? '';
			}
		}
		foreach ( $this->project_states( $formula_states ) as $key => $state ) {
			// Formula payloads distinguish an absent result from the historical
			// empty-string presentation of a missing physical projection key.
			$result[ $key ] = 'value' === $state['state'] ? $state['value'] : null;
		}
		return $result;
	}

	/**
	 * @param array<string,array{state:string,value:?string,error_code:?string}> $states
	 * @return array<string,array{state:string,value:?string,error_code:?string}>
	 */
	public function project_states( array $states ): array {
		if ( null === $this->projection ) {
			return $states;
		}
		return array_intersect_key( $states, array_flip( $this->projection ) );
	}

	/**
	 * The rows this query must never return: the table's hidden set (dt#23 /
	 * P12), restored from the server-side table config -- a request has no
	 * parameter that can name, add or remove one. `QueryPlan` turns it into
	 * a `NOT IN` on the plan's own row identity, so page, count, facets,
	 * footer sums and keyset export all honor it through this one seam.
	 *
	 * @return list<int>
	 */
	public function hidden_row_ids(): array {
		return $this->hidden_row_ids;
	}

	public function fingerprint(): string {
		$parts = array( $this->projection, $this->sorts, $this->tokens, $this->search, $this->search_columns );
		if ( array() !== $this->hidden_row_ids ) {
			// A continuation issued before rows were hidden (or unhidden)
			// must not resume against a different visible set. Tables with
			// no hidden rows keep their existing identities exactly.
			$parts[] = array( 'hidden' => $this->hidden_row_ids );
		}
		$stateful_sorts = array();
		foreach ( $this->sorts as $sort ) {
			if ( isset( $this->stateful_columns[ $sort['column'] ] ) ) {
				$stateful_sorts[] = $sort['column'];
			}
		}
		if ( array() === $stateful_sorts ) {
			// Preserve existing physical-only continuation identities exactly.
			return hash( 'sha256', self::VERSION . ':' . (string) wp_json_encode( $parts ) );
		}
		return hash( 'sha256', self::VERSION . ':formula-state-v1:' . (string) wp_json_encode( array( $parts, $stateful_sorts ) ) );
	}

	/** @return list<string> */
	public static function operators( ColumnDef $column ): array {
		return ColumnType::is_numeric( $column->type() ) ? array( 'eq', 'gt', 'gte', 'lt', 'lte', 'in', 'not_in' ) : array( 'eq', 'prefix', 'contains', 'in', 'not_in' );
	}

	private static function field( ColumnDef $column ): string {
		return ColumnType::is_numeric( $column->type() ) ? 'num_val' : 'str_val';
	}

	private static function invalid(): QueryException {
		return new QueryException( 'query_parameters', __( 'Use supported columns and bounded search, filters, sorting, and page options.', '404ops-data-tables' ) );
	}
}
