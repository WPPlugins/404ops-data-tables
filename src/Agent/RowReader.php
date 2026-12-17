<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Agent;

use Ops404AgentGate\Extensions\Context as GateContext;
use Ops404AiAgentConnector\Integration\Context as ConnectorContext;
use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\QueryService;
use Ops404DataTables\Data\RowMatcher;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Frontend\FilterGrammar;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\TableDef;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The three READ tools (scope `404ops-data-tables:tables:read`): list tables, query
 * a table's rows, describe one column. Every answer is the visitor
 * projection `TableAccess` defines -- visible columns, no hidden row, no dark
 * table, no personal-by-construction source -- for a table the acting user
 * may use.
 *
 * NO SQL FROM AN AGENT, AND NO SECOND FILTER LANGUAGE. A query's conditions
 * are the server-mode filter builder's own wire shape (`{column, op,
 * value}` with an all/any combine) validated by `Frontend\FilterGrammar` --
 * visible columns only, the per-type operator menu, bounded values, at most
 * eight conditions -- and evaluated over the table's stored rows
 * (`Data\RowRepository::stream()`, hidden rows excluded at the source) by
 * `Data\RowMatcher`, the evaluator "Ask about this table" already runs.
 * Sorting is the same matcher's comparator, on a visible, sortable column.
 *
 * BOUNDS. Up to MAX_SCAN visible rows, a query or description streams the
 * stored rows (`source: rows`). A BIGGER table is read through its typed
 * query index instead (dt#29; `source: query_index`): `Data\QueryService`,
 * the server-mode page path, with the table's hidden rows excluded by the
 * query spec itself and the same where-node `FilterGrammar` builds for the
 * page route -- never a silent sample of the first rows. The index must be
 * READY (an administrator builds it from the Query tab or
 * `POST /tables/{id}/query-index`); a read never builds one, so an absent,
 * building or stale index answers `index_not_ready` (409). The index's own
 * semantics are named in every such answer: it compares a blank number,
 * currency, date or time cell as 0, which the streamed path treats as
 * missing. A page is at most 50 rows (Agent Gate's own page size); every
 * cell is clipped to MAX_CELL characters with the cut marked; an answer that
 * would still pass MAX_RESPONSE bytes is refused, asking for fewer columns or
 * a smaller page.
 *
 * Read-only: nothing here writes, schedules or builds anything.
 *
 * @since 3.23.0
 */
final class RowReader {

	/** The most visible rows a query or description streams; bigger tables go through the query index. */
	public const MAX_SCAN = 5000;

	/** How many index rows a description reads, in order, looking for a filled smallest or largest value. */
	public const EXTREME_PROBE = 100;

	/** Cells are clipped to this many characters. */
	public const MAX_CELL = 1000;

	/** The most JSON bytes a query answer may carry (Agent Gate refuses over 256 KiB). */
	public const MAX_RESPONSE = 200000;

	/** The most tables a non-administrator's listing scans for the tables they edit. */
	public const MAX_LIST_SCAN = 1000;

	/** The most distinct values a description tracks exactly. */
	public const MAX_DISTINCT = 10000;

	private TableRepository $tables;
	private RowRepository $rows;
	private RowWriter $writer;
	private QueryService $queries;
	private int $max_scan;

	/**
	 * @param int $max_scan The streamed-read bound (MAX_SCAN; a smaller value only in tests).
	 */
	public function __construct( TableRepository $tables, RowRepository $rows, RowWriter $writer, ?QueryService $queries = null, int $max_scan = self::MAX_SCAN ) {
		$this->tables   = $tables;
		$this->rows     = $rows;
		$this->writer   = $writer;
		$this->queries  = $queries ?? new QueryService();
		$this->max_scan = $max_scan;
	}

	/**
	 * `404ops-data-tables/list_tables`.
	 *
	 * @param array<string,mixed> $args Validated arguments.
	 * @return array<string,mixed>
	 */
	public function list_tables( array $args, GateContext|ConnectorContext $context ): array {
		list( $page, $per_page ) = $context->paging( $args );
		$user_id                 = $context->user_id();
		$search                  = isset( $args['search'] ) ? trim( sanitize_text_field( (string) $args['search'] ) ) : '';
		$truncated               = false;

		if ( user_can( $user_id, \Ops404DataTables\Admin\Menu::CAPABILITY ) ) {
			$total = $this->tables->count( $search );
			$found = $this->tables->all( $per_page, ( $page - 1 ) * $per_page, $search );
		} else {
			// The tables a per-table editor may use are found by scanning:
			// editing rights live in each table's settings. Bounded, and the
			// answer says when the bound was reached.
			$mine    = array();
			$scanned = 0;
			while ( $scanned < self::MAX_LIST_SCAN ) {
				$batch = $this->tables->all( TableRepository::MAX_LIMIT, $scanned, $search );
				foreach ( $batch as $table ) {
					if ( null !== TableAccess::authority( $table, $user_id ) ) {
						$mine[] = $table;
					}
				}
				$scanned += count( $batch );
				if ( count( $batch ) < TableRepository::MAX_LIMIT ) {
					break;
				}
			}
			$truncated = $scanned >= self::MAX_LIST_SCAN;
			$total     = count( $mine );
			$found     = array_slice( $mine, ( $page - 1 ) * $per_page, $per_page );
		}

		$items = array();
		foreach ( $found as $table ) {
			$authority = TableAccess::authority( $table, $user_id );
			if ( null === $authority ) {
				continue;
			}
			$items[] = $this->summary( $table, $authority, $context );
		}

		$out = $context->page( $items, $page, $per_page, $total );
		if ( $truncated ) {
			$out['note'] = sprintf(
				/* translators: %d: how many tables were scanned. */
				__( 'Only the newest %d tables were checked for ones you may edit.', '404ops-data-tables' ),
				self::MAX_LIST_SCAN
			);
		}

		return $out;
	}

	/**
	 * One table as an agent sees it.
	 *
	 * @return array<string,mixed>
	 */
	private function summary( TableDef $table, string $authority, GateContext|ConnectorContext $context ): array {
		$refusal = TableAccess::rows_refusal( $table );
		$item    = array(
			'id'             => $table->id(),
			'name'           => $context->clip( $table->name(), 200 ),
			'source_type'    => $table->source_type(),
			'source'         => Sources::labels()[ $table->source_type() ] ?? $table->source_type(),
			'columns'        => self::column_list( TableAccess::columns( $table ) ),
			'rows_available' => null === $refusal,
		);

		if ( null === $refusal ) {
			$item['row_count'] = $this->rows->count( $table->id(), $table->active_batch_id(), $table->hidden_rows()->ids() );
		} else {
			$item['unavailable_reason'] = $refusal['code'];
		}

		$item['can_edit_rows'] = null === $refusal && ! is_wp_error( $this->writer->editable( $table, $authority ) );
		$item['can_refresh']   = TableAccess::FULL === $authority && null !== $this->writer->refresh_operation( $table );

		return $item;
	}

	/**
	 * @param array<string,ColumnDef> $columns
	 * @return list<array<string,string>>
	 */
	private static function column_list( array $columns ): array {
		$out = array();
		foreach ( $columns as $column ) {
			$entry = array(
				'key'   => $column->key(),
				'label' => $column->label(),
				'type'  => $column->type(),
			);
			if ( 'currency' === $column->type() ) {
				$entry['currency'] = $column->currency();
			}
			$out[] = $entry;
		}

		return $out;
	}

	/**
	 * `404ops-data-tables/query_rows`.
	 *
	 * @param array<string,mixed> $args Validated arguments.
	 * @return array<string,mixed>|WP_Error
	 */
	public function query_rows( array $args, GateContext|ConnectorContext $context ) {
		$table = $this->readable( (int) ( $args['table_id'] ?? 0 ), $context->user_id() );
		if ( is_wp_error( $table ) ) {
			return $table;
		}
		$columns = TableAccess::columns( $table );

		// The projection: the requested visible columns, or all of them.
		$projection = $columns;
		if ( isset( $args['columns'] ) && is_array( $args['columns'] ) && array() !== $args['columns'] ) {
			$projection = array();
			foreach ( $args['columns'] as $key ) {
				if ( ! is_string( $key ) || ! isset( $columns[ $key ] ) ) {
					return self::unknown_column();
				}
				$projection[ $key ] = $columns[ $key ];
			}
		}

		// The conditions: the filter builder's own grammar, validated by it.
		$node = null;
		try {
			$conditions = self::decode_conditions( $args['conditions'] ?? '' );
			$node       = FilterGrammar::conditions_node( $table, $conditions, isset( $args['combine'] ) ? (string) $args['combine'] : FilterGrammar::COMBINE_ALL );
		} catch ( QueryException $error ) {
			return new WP_Error(
				'bad_conditions',
				__( 'The conditions are not valid. Send a JSON list (at most 8) of {"column": key, "op": operator, "value": text} naming visible columns; text columns take contains, equals or startsWith, and number, currency, date and time columns take eq, gt, gte, lt or lte.', '404ops-data-tables' ),
				array( 'status' => 400 )
			);
		}

		$sort = null;
		if ( isset( $args['sort_column'] ) && '' !== $args['sort_column'] ) {
			$key = (string) $args['sort_column'];
			if ( ! isset( $columns[ $key ] ) || ! $columns[ $key ]->is_sortable() ) {
				return new WP_Error( 'bad_sort', __( 'Sort by a visible, sortable column key.', '404ops-data-tables' ), array( 'status' => 400 ) );
			}
			$sort = $key;
		}

		if ( $this->indexed( $table ) ) {
			return $this->indexed_query( $table, $columns, $projection, $node, $sort, $args, $context );
		}

		$caster  = $table->caster();
		$matches = array();
		$scanned = 0;
		foreach ( $this->rows->stream( $table->id(), $table->active_batch_id(), $table->hidden_rows()->ids() ) as $row ) {
			++$scanned;
			if ( null !== $node && ! self::matches( $node, $columns, $caster, $row['data'] ) ) {
				continue;
			}
			$matches[] = $row;
		}

		if ( null !== $sort ) {
			$direction = isset( $args['sort_direction'] ) && 'desc' === $args['sort_direction'] ? 'desc' : 'asc';
			$compare   = RowMatcher::comparator( $columns[ $sort ], $caster, $direction );
			usort(
				$matches,
				static fn ( array $x, array $y ): int => $compare( (string) ( $x['data'][ $sort ] ?? '' ), (string) ( $y['data'][ $sort ] ?? '' ) )
			);
		}

		list( $page, $per_page ) = $context->paging( $args );
		$items                   = array();
		foreach ( array_slice( $matches, ( $page - 1 ) * $per_page, $per_page ) as $row ) {
			$cells = array();
			foreach ( $projection as $key => $_column ) {
				$cells[ $key ] = $context->clip( (string) ( $row['data'][ $key ] ?? '' ), self::MAX_CELL );
			}
			$items[] = array(
				'id'       => (int) $row['id'],
				'revision' => (int) $row['edit_revision'],
				'cells'    => $cells,
			);
		}

		$out             = $context->page( $items, $page, $per_page, count( $matches ) );
		$out['table_id'] = $table->id();
		$out['columns']  = self::column_list( $projection );
		$out['scanned']  = $scanned;
		$out['source']   = 'rows';

		if ( strlen( (string) wp_json_encode( $out ) ) > self::MAX_RESPONSE ) {
			return new WP_Error( 'result_too_large', __( 'That page is too large to return. Ask for fewer columns or a smaller per_page.', '404ops-data-tables' ), array( 'status' => 413 ) );
		}

		return $out;
	}

	/**
	 * `404ops-data-tables/describe_column`.
	 *
	 * @param array<string,mixed> $args Validated arguments.
	 * @return array<string,mixed>|WP_Error
	 */
	public function describe_column( array $args, GateContext|ConnectorContext $context ) {
		$table = $this->readable( (int) ( $args['table_id'] ?? 0 ), $context->user_id() );
		if ( is_wp_error( $table ) ) {
			return $table;
		}
		$columns = TableAccess::columns( $table );
		$key     = (string) ( $args['column'] ?? '' );
		if ( ! isset( $columns[ $key ] ) ) {
			return self::unknown_column();
		}
		$column = $columns[ $key ];

		if ( $this->indexed( $table ) ) {
			return $this->indexed_describe( $table, $column, $context );
		}

		$caster   = $table->caster();
		$typed    = $caster->is_numeric_sort( $column );
		$rows     = 0;
		$blank    = 0;
		$invalid  = 0;
		$distinct = array();
		$capped   = false;
		$min      = null;
		$max      = null;

		foreach ( $this->rows->stream( $table->id(), $table->active_batch_id(), $table->hidden_rows()->ids() ) as $row ) {
			++$rows;
			$raw = (string) ( $row['data'][ $key ] ?? '' );
			if ( '' === trim( $raw ) ) {
				++$blank;
				continue;
			}
			if ( $typed && ! $caster->is_valid_value( $column, $raw ) ) {
				++$invalid;
				continue;
			}

			// Distinct by what the column MEANS: the sort key for a typed
			// column ("40" and "40.00" are one price), the case-folded text
			// otherwise.
			$identity = $typed ? $caster->sort_key( $column, $raw ) : mb_strtolower( trim( $raw ) );
			if ( isset( $distinct[ $identity ] ) || count( $distinct ) < self::MAX_DISTINCT ) {
				$distinct[ $identity ] = true;
			} else {
				$capped = true;
			}

			if ( $typed ) {
				$sort_key = (float) $caster->sort_key( $column, $raw );
				if ( null === $min || $sort_key < $min['key'] ) {
					$min = array(
						'key' => $sort_key,
						'raw' => $raw,
					);
				}
				if ( null === $max || $sort_key > $max['key'] ) {
					$max = array(
						'key' => $sort_key,
						'raw' => $raw,
					);
				}
			}
		}

		$out = array(
			'table_id' => $table->id(),
			'column'   => self::column_list( array( $key => $column ) )[0],
			'source'   => 'rows',
			'rows'     => $rows,
			'filled'   => $rows - $blank - $invalid,
			'blank'    => $blank,
			'distinct' => count( $distinct ),
		);
		if ( $capped ) {
			$out['distinct_is_lower_bound'] = true;
		}
		if ( $typed ) {
			$out['invalid'] = $invalid;
			$out['min']     = null === $min ? null : array(
				'value'   => $context->clip( $min['raw'], self::MAX_CELL ),
				'display' => $context->clip( $caster->display( $column, $min['raw'] ), self::MAX_CELL ),
			);
			$out['max']     = null === $max ? null : array(
				'value'   => $context->clip( $max['raw'], self::MAX_CELL ),
				'display' => $context->clip( $caster->display( $column, $max['raw'] ), self::MAX_CELL ),
			);
		}

		return $out;
	}

	/**
	 * The table, when the user may read its rows.
	 *
	 * @return TableDef|WP_Error
	 */
	private function readable( int $table_id, int $user_id ) {
		$table = TableAccess::find( $this->tables, $table_id, $user_id );
		if ( is_wp_error( $table ) ) {
			return $table;
		}

		return TableAccess::rows_error( $table ) ?? $table;
	}

	/** Whether $table has more visible rows than a read streams, so the query index answers. */
	private function indexed( TableDef $table ): bool {
		return $this->rows->count( $table->id(), $table->active_batch_id(), $table->hidden_rows()->ids() ) > $this->max_scan;
	}

	/**
	 * `query_rows` over the typed query index (dt#29): the same validated
	 * where-node, sort and projection, served by `QueryService::query()` --
	 * the server-mode page path -- with the hidden rows excluded by its
	 * query spec. Revisions come from the stored rows of the page, so an
	 * update_cell can still name the revision it read.
	 *
	 * @param array<string,ColumnDef>                                                                       $columns    Visible columns.
	 * @param array<string,ColumnDef>                                                                       $projection The answered columns.
	 * @param array{relation:string,conditions:list<array{column:string,operator:string,value:string}>}|null $node
	 * @param array<string,mixed>                                                                           $args
	 * @return array<string,mixed>|WP_Error
	 */
	private function indexed_query( TableDef $table, array $columns, array $projection, ?array $node, ?string $sort, array $args, GateContext|ConnectorContext $context ) {
		$allowed = array_keys( $projection );
		foreach ( null === $node ? array() : $node['conditions'] as $condition ) {
			if ( ! $columns[ $condition['column'] ]->is_filterable() ) {
				return new WP_Error( 'column_not_filterable', __( 'On a table this size, conditions go through the query index, and that column is not filterable. Filter on a filterable column.', '404ops-data-tables' ), array( 'status' => 400 ) );
			}
			$allowed[] = $condition['column'];
		}
		if ( null !== $sort ) {
			$allowed[] = $sort;
		}
		$allowed = array_values( array_unique( $allowed ) );
		if ( count( $allowed ) > QueryService::MAX_COLUMNS ) {
			return new WP_Error(
				'too_many_columns',
				sprintf(
					/* translators: %d: the most columns one indexed read may name. */
					__( 'On a table this size, a query may involve at most %d columns. Ask for fewer columns.', '404ops-data-tables' ),
					QueryService::MAX_COLUMNS
				),
				array( 'status' => 400 )
			);
		}

		list( $page, $per_page ) = $context->paging( $args );
		$params                  = array(
			'page'       => $page,
			'per_page'   => $per_page,
			'sorts'      => null === $sort ? array() : array(
				array(
					'column'    => $sort,
					'direction' => isset( $args['sort_direction'] ) && 'desc' === $args['sort_direction'] ? 'desc' : 'asc',
				),
			),
			'generation' => '',
		);
		if ( null !== $node ) {
			$params['where'] = $node;
		}

		try {
			$result = $this->queries->query( $table->id(), $params, $allowed );
		} catch ( QueryException $error ) {
			return $this->index_error( $error );
		}

		$revisions = array();
		$ids       = array_map( static fn ( array $row ): int => (int) $row['id'], $result['rows'] );
		foreach ( array() === $ids ? array() : $this->rows->by_ids( $ids ) as $stored ) {
			$revisions[ $stored['id'] ] = $stored['edit_revision'];
		}

		$items = array();
		foreach ( $result['rows'] as $row ) {
			$cells = array();
			foreach ( $projection as $key => $_column ) {
				$cells[ $key ] = $context->clip( (string) ( $row['data'][ $key ] ?? '' ), self::MAX_CELL );
			}
			$items[] = array(
				'id'       => (int) $row['id'],
				'revision' => (int) ( $revisions[ (int) $row['id'] ] ?? 0 ),
				'cells'    => $cells,
			);
		}

		$out             = $context->page( $items, $page, $per_page, (int) $result['total'] );
		$out['table_id'] = $table->id();
		$out['columns']  = self::column_list( $projection );
		$out['source']   = 'query_index';
		$out['note']     = self::index_note();

		if ( strlen( (string) wp_json_encode( $out ) ) > self::MAX_RESPONSE ) {
			return new WP_Error( 'result_too_large', __( 'That page is too large to return. Ask for fewer columns or a smaller per_page.', '404ops-data-tables' ), array( 'status' => 413 ) );
		}

		return $out;
	}

	/**
	 * `describe_column` over the typed query index (dt#29): the visible row
	 * count, the distinct values (when the column is filterable: the index's
	 * own grouping), and for a number, currency, date or time column the
	 * smallest and largest FILLED value, found by reading the index in order
	 * (at most EXTREME_PROBE rows from each end, so a column whose blank
	 * cells -- indexed as 0 -- crowd one end past that answers null there,
	 * and says so). The filled/blank/invalid counts are the streamed path's;
	 * the index cannot tell a blank typed cell from 0, so it does not
	 * pretend to.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	private function indexed_describe( TableDef $table, ColumnDef $column, GateContext|ConnectorContext $context ) {
		$key    = $column->key();
		$caster = $table->caster();
		$typed  = $caster->is_numeric_sort( $column );

		try {
			$rows     = (int) $this->queries->query(
				$table->id(),
				array(
					'page'       => 1,
					'per_page'   => 1,
					'generation' => '',
				),
				array( $key )
			)['total'];
			$distinct = null;
			if ( $column->is_filterable() ) {
				$distinct = (int) $this->queries->facet(
					$table->id(),
					array( 'generation' => '' ),
					$key,
					array( $key ),
					array(
						'page'     => 1,
						'per_page' => 1,
					)
				)['total'];
			}
			$min = $typed && $column->is_sortable() ? $this->index_extreme( $table, $column, 'asc' ) : null;
			$max = $typed && $column->is_sortable() ? $this->index_extreme( $table, $column, 'desc' ) : null;
		} catch ( QueryException $error ) {
			return $this->index_error( $error );
		}

		$out = array(
			'table_id' => $table->id(),
			'column'   => self::column_list( array( $key => $column ) )[0],
			'source'   => 'query_index',
			'rows'     => $rows,
			'distinct' => $distinct,
		);
		if ( $typed ) {
			$out['min'] = null === $min ? null : array(
				'value'   => $context->clip( $min, self::MAX_CELL ),
				'display' => $context->clip( $caster->display( $column, $min ), self::MAX_CELL ),
			);
			$out['max'] = null === $max ? null : array(
				'value'   => $context->clip( $max, self::MAX_CELL ),
				'display' => $context->clip( $caster->display( $column, $max ), self::MAX_CELL ),
			);
		}
		$out['note'] = self::index_note() . ' ' . sprintf(
			/* translators: %d: rows read from each end of the index order. */
			__( 'Filled, blank and invalid counts are reported only for tables small enough to read row by row. Distinct values follow the index, which groups a blank typed cell with 0; the smallest and largest values are the first filled ones among the %d rows read from each end of the index order (null when none was found there).', '404ops-data-tables' ),
			self::EXTREME_PROBE
		);

		return $out;
	}

	/**
	 * The first filled, valid value of $column in the index's $direction
	 * order, reading at most EXTREME_PROBE rows.
	 *
	 * @throws QueryException From the index.
	 */
	private function index_extreme( TableDef $table, ColumnDef $column, string $direction ): ?string {
		$caster = $table->caster();
		$result = $this->queries->query(
			$table->id(),
			array(
				'page'       => 1,
				'per_page'   => self::EXTREME_PROBE,
				'sorts'      => array(
					array(
						'column'    => $column->key(),
						'direction' => $direction,
					),
				),
				'generation' => '',
			),
			array( $column->key() )
		);
		foreach ( $result['rows'] as $row ) {
			$raw = (string) ( $row['data'][ $column->key() ] ?? '' );
			if ( '' !== trim( $raw ) && $caster->is_valid_value( $column, $raw ) ) {
				return $raw;
			}
		}

		return null;
	}

	/**
	 * A query-index refusal as the agent's answer: a request the index's
	 * own spec refuses is a 400; anything else -- no index, a build in
	 * progress, a stale generation, a busy table, an unsupported database --
	 * is `index_not_ready`, naming the closed reason kind and who builds it.
	 */
	private function index_error( QueryException $error ): WP_Error {
		if ( 'query_parameters' === $error->error_code() ) {
			return new WP_Error( 'bad_conditions', __( 'The query index refused those conditions, sort or columns. On a table this size, name filterable columns for conditions and sortable columns for the sort.', '404ops-data-tables' ), array( 'status' => 400 ) );
		}

		return new WP_Error(
			'index_not_ready',
			sprintf(
				/* translators: %d: the most rows a read streams. */
				__( 'This table has more than %d rows, so agent reads go through its query index, which is not ready (not built, being built, or out of date). An administrator prepares it from the table\'s Query tab; an agent read never builds it.', '404ops-data-tables' ),
				$this->max_scan
			),
			array(
				'status' => 409,
				'reason' => $error->error_code(),
			)
		);
	}

	/** What every index-path answer says about the index's semantics. */
	private static function index_note(): string {
		return __( 'Read through the table\'s query index (the table is too large to read row by row). On the index, a blank number, currency, date or time cell compares and sorts as 0.', '404ops-data-tables' );
	}

	/**
	 * Decodes the conditions argument: a JSON list (a string, so it travels
	 * unchanged through a REST query string) or, from an MCP client, the
	 * list itself.
	 *
	 * @param mixed $raw
	 * @return array<mixed>
	 * @throws QueryException On anything that is not a list.
	 */
	private static function decode_conditions( $raw ): array {
		if ( is_array( $raw ) ) {
			return $raw;
		}
		if ( ! is_string( $raw ) ) {
			throw new QueryException( 'query_parameters', 'conditions' );
		}
		if ( '' === trim( $raw ) ) {
			return array();
		}
		$decoded = json_decode( $raw, true, 4 );
		if ( ! is_array( $decoded ) ) {
			throw new QueryException( 'query_parameters', 'conditions' );
		}

		return $decoded;
	}

	/**
	 * A FilterGrammar node evaluated over one row's stored cells.
	 *
	 * @param array{relation:string,conditions:list<array{column:string,operator:string,value:string}>} $node
	 * @param array<string,ColumnDef>                                                                  $columns
	 * @param array<string,string>                                                                     $data
	 */
	private static function matches( array $node, array $columns, \Ops404DataTables\Table\TypeCaster $caster, array $data ): bool {
		$any = 'or' === $node['relation'];
		foreach ( $node['conditions'] as $condition ) {
			$hit = RowMatcher::passes( $columns[ $condition['column'] ], $caster, (string) ( $data[ $condition['column'] ] ?? '' ), $condition['operator'], $condition['value'] );
			if ( $any && $hit ) {
				return true;
			}
			if ( ! $any && ! $hit ) {
				return false;
			}
		}

		return ! $any;
	}

	private static function unknown_column(): WP_Error {
		return new WP_Error( 'unknown_column', __( 'Name visible column keys, as list_tables reports them.', '404ops-data-tables' ), array( 'status' => 400 ) );
	}
}
