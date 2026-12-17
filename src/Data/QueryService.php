<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Data;

use Ops404DataTables\Database\Schema;
use Ops404DataTables\Table\TableDef;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Formula\Configuration as FormulaConfiguration;
use Ops404DataTables\Formula\MaterializedCell;
use Ops404DataTables\Formula\MaterializationException;
use Ops404DataTables\Formula\Materializer;
use Ops404DataTables\Formula\Registry as FormulaRegistry;
use Ops404DataTables\Formula\FormulaQueryRow;
use Ops404DataTables\Table\ColumnSet;

/**
 * Maintained, administrator-started index and bounded typed query service.
 * No request reads more than CHUNK_SIZE raw rows while building, or MAX_PAGE
 * rows while querying. Incomplete or changed generations never answer queries.
 *
 * All repository writes invalidate under QueryLock before changing data. A
 * state-row write barrier also waits for invalidations still pending inside a
 * caller's outer transaction. Queries use ONE InnoDB SELECT for the generation
 * anchor, filtered count, and bounded rows: they cannot mix snapshots even if a
 * previously deferred outer transaction commits after our lock acquisition.
 * No transaction-control SQL can commit a caller's transaction accidentally.
 */
final class QueryService {
	public const MAX_PAGE            = 100;
	public const MAX_FILTERS         = 8;
	public const CHUNK_SIZE          = 200;
	public const MAX_COLUMNS         = 64;
	public const MAX_LOGICAL_COLUMNS = 128;
	public const MAX_ROW_BYTES       = 65536;
	/** Byte budget for one batched build statement (server packet default is 16 MiB). */
	private const MAX_STATEMENT_BYTES = 4 * 1024 * 1024;

	/** @return array<string,mixed> */
	public function status( int $table_id, bool $current = false, ?SearchProjection $projection = null ): array {
		$this->require_supported();
		return QueryReadGuard::run(
			function () use ( $table_id, $current, $projection ): array {
				$this->require_innodb();
				// Locking reads wait for pending publication/invalidation while
				// preserving the caller's old consistent-read snapshot. MariaDB
				// innodb_snapshot_isolation=ON can reject changed rows with1020;
				// that remains a safe database failure, never a stale-data retry.
				$window_support = FacetSummaries::supported();
				$table          = $this->table( $table_id, $current );
				if ( null !== $projection ) {
					SearchDocuments::require_storage();
					$projection->validate( $this->logical_table( $table, $this->materializer( $table )->configuration() ) );
				}
				return $this->public_state( $table, $this->state( $table_id, $current ), $projection, $window_support );
			}
		);
	}

	/** @return array<string,mixed> */
	public function start( int $table_id, ?SearchProjection $projection = null ): array {
		$this->require_supported();
		return QueryLock::run(
			$table_id,
			function () use ( $table_id, $projection ): array {
				global $wpdb;
				$this->require_innodb();
				QueryLock::reset_invalidation_memos();
				$this->barrier( $table_id );
				$table        = $this->table( $table_id, true );
				$materializer = $this->materializer( $table );
				$formulas     = $materializer->configuration();
				$columns      = $this->materialization_columns( $table, $formulas );
				SearchDocuments::require_storage();
				FormulaRows::require_storage();
				if ( null !== $projection ) {
					$projection->validate( $this->logical_table( $table, $formulas ) );
				}
				$rows_table = Schema::rows_table();
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema identifiers and closed SQL fragments only; every data value is prepared before composition. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
				$total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$rows_table} WHERE table_id = %d AND batch_id = %d FOR UPDATE", $table_id, $table->active_batch_id() ) );
				$this->check_error();
				$state = array(
					'table_id'                => $table_id,
					'batch_id'                => $table->active_batch_id(),
					'state'                   => 'building',
					'generation'              => bin2hex( random_bytes( 16 ) ),
					'build_token'             => bin2hex( random_bytes( 16 ) ),
					'definition_hash'         => $this->fingerprint( $table, $formulas ),
					'formula_graph_hash'      => $formulas->graph_hash(),
					'formula_schema_hash'     => $formulas->source_schema_hash(),
					'logical_columns'         => count( $columns ),
					'formula_verify_cursor'   => 0,
					'formula_verify_rows'     => 0,
					'projection_hash'         => null === $projection ? '' : $projection->hash(),
					'projection_columns_json' => null === $projection ? '[]' : $projection->columns_json(),
					'cursor_id'               => 0,
					'rows_done'               => 0,
					'total_rows'              => (int) $total,
					'max_text_bytes'          => 0,
					'facet_version'           => FacetSummaries::supported() ? FacetSummaries::VERSION : 0,
					'facet_cursor'            => 0,
					'facet_build_ms'          => 0,
					'reason'                  => '',
				);
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
				if ( false === $wpdb->replace( Schema::index_state_table(), $state ) ) {
					throw QueryException::database();
				}
				try {
					$this->assert_build( $table, $state, $projection );
					$index  = Schema::index_table();
					$states = Schema::index_state_table();
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifiers and prepared build identity. Own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
					if ( false === $wpdb->query( $wpdb->prepare( "DELETE i FROM {$index} i INNER JOIN {$states} s ON s.table_id = i.table_id WHERE i.table_id = %d AND s.generation = %s AND s.build_token = %s AND s.state = 'building'", $table_id, $state['generation'], $state['build_token'] ) ) ) {
						throw QueryException::database();
					}
					SearchDocuments::clear( $table_id, (string) $state['generation'], (string) $state['build_token'] );
					FormulaRows::clear( $state );
					FacetSummaries::require_storage();
					FacetSummaries::clear( $state );
					$this->assert_build( $table, $state, $projection );
				} catch ( QueryException $error ) {
					$this->fail( $table_id, $error->error_code(), $state );
					throw $error;
				}
				return $this->public_state( $table, $state, $projection );
			}
		);
	}

	/** @return array<string,mixed> */
	public function advance( int $table_id, string $build_token, ?SearchProjection $projection = null ): array {
		$this->require_supported();
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/D', $build_token ) ) {
			throw $this->stale();
		}
		return QueryLock::run(
			$table_id,
			function () use ( $table_id, $build_token, $projection ): array {
				global $wpdb;
				$this->require_innodb();
				QueryLock::reset_invalidation_memos();
				$this->barrier( $table_id );
				$table = $this->table( $table_id, true );
				$state = $this->state( $table_id, true );
				if ( null === $state || 'building' !== $state['state'] || ! hash_equals( (string) $state['build_token'], $build_token ) || ! $this->matches( $table, $state ) || ! $this->projection_matches( $state, $projection ) ) {
					throw $this->stale();
				}
				$before = $state;
				try {
					SearchDocuments::require_storage();
					$materializer = $this->materializer( $table );
					$formulas     = $materializer->configuration();
					$columns      = $this->materialization_columns( $table, $formulas );
					if ( null !== $projection ) {
						$projection->validate( $this->logical_table( $table, $formulas ) );
					}
					if ( FacetSummaries::VERSION === (int) ( $state['facet_version'] ?? 0 ) && (int) $state['rows_done'] === (int) $state['total_rows'] ) {
						FacetSummaries::require_storage();
						if ( count( $columns ) > (int) $state['facet_cursor'] ) {
							$built = FacetSummaries::build( $before, $columns[ (int) $state['facet_cursor'] ] );
							++$state['facet_cursor'];
							$state['facet_build_ms'] = $built['build_ms'];
							// A table with no formula columns still publishes in the
							// tick that finishes its last facet column. With formulas,
							// verification starts on the next tick instead, so every
							// tick does one bounded unit of work and the phase is
							// observable to the progress UI.
							if ( ! $formulas->has_formulas() && count( $columns ) === (int) $state['facet_cursor'] ) {
								FacetSummaries::complete( $before, $columns );
								$this->assert_materialization_complete( $table, $before, count( $columns ), $formulas );
								$state['state']       = 'ready';
								$state['build_token'] = '';
							}
						} elseif ( $formulas->has_formulas() && (int) $state['formula_verify_rows'] < (int) $state['total_rows'] ) {
							$verified                       = FormulaRows::verify_chunk( $before, $materializer, self::CHUNK_SIZE );
							$state['formula_verify_cursor'] = $verified['cursor'];
							$state['formula_verify_rows']  += $verified['rows'];
						} else {
							FacetSummaries::complete( $before, $columns );
							$this->assert_materialization_complete( $table, $before, count( $columns ), $formulas );
							$state['state']       = 'ready';
							$state['build_token'] = '';
						}
					} else {
						$rows_table = Schema::rows_table();
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema identifiers and closed SQL fragments only; every data value is prepared before composition. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
						$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, LEFT(CAST(data AS BINARY), 65537) AS data FROM {$rows_table} WHERE table_id = %d AND batch_id = %d AND id > %d ORDER BY id ASC LIMIT %d FOR UPDATE", $table_id, $table->active_batch_id(), (int) $state['cursor_id'], self::CHUNK_SIZE ), ARRAY_A );
						$this->check_error();
						if ( ! is_array( $rows ) ) {
							throw QueryException::database();
						}
						$index = Schema::index_table();
						// Typed cells have no generation column. A same-connection query
						// hook can finish a newer build before this SQL executes, so the
						// write itself must bind the captured owner, not only a PHP check.
						// Identical for every row in the chunk, so it is prepared once.
						$states       = Schema::index_state_table();
						$owner        = array( $before['generation'], $before['build_token'], $before['definition_hash'], $before['formula_graph_hash'], $before['formula_schema_hash'], $before['logical_columns'], $before['projection_hash'], $before['projection_columns_json'] );
						$cell_batch   = array();
						$cell_bytes   = 0;
						$payload_rows = array();
						$documents    = array();
						foreach ( $rows as $row ) {
							if ( strlen( (string) $row['data'] ) > self::MAX_ROW_BYTES ) {
								throw QueryValue::unsupported();
							}
							$data = json_decode( (string) $row['data'], true );
							if ( ! is_array( $data ) ) {
								throw QueryValue::unsupported();
							}
							$values  = array();
							$display = array();
							foreach ( $this->columns( $table ) as $column ) {
								$raw = $data[ $column->key() ] ?? '';
								if ( ! is_string( $raw ) && ! is_numeric( $raw ) ) {
									throw QueryValue::unsupported();
								}
								$value  = QueryValue::normalize( $column, (string) $raw, (string) $table->setting( 'date_order' ) );
								$search = QueryValue::search_value( $column, (string) $raw, (string) $table->setting( 'date_order' ) );
								if ( null !== $projection ) {
									$display[ $column->key() ] = $search;
								}
								$numeric = ColumnType::is_numeric( $column->type() );
								if ( ! $numeric ) {
									$state['max_text_bytes'] = max( (int) $state['max_text_bytes'], strlen( $value ) );
								}
								$values[] = array( $table_id, $table->active_batch_id(), $column->key(), (int) $row['id'], $numeric ? '' : $value, (int) $numeric, $numeric ? $value : '', $search, 0, '' );
							}
							try {
								$materialized = $materializer->evaluate( $data );
							} catch ( MaterializationException | \InvalidArgumentException $error ) {
								throw $this->stale();
							}
							if ( $formulas->has_formulas() ) {
								if ( null === $materialized || ! hash_equals( $formulas->graph_hash(), $materialized->graph_hash() ) ) {
									throw $this->stale();
								}
								$metadata = array_column( $formulas->columns(), null, 'key' );
								foreach ( $materialized->cells() as $cell ) {
									if ( ! isset( $metadata[ $cell->key() ] ) ) {
										throw $this->stale();
									}
									$value  = MaterializedCell::VALUE === $cell->state() ? $cell->value() : null;
									$search = null !== $value && true === $metadata[ $cell->key() ]['searchable'] ? $value : '';
									if ( null !== $projection ) {
										$display[ $cell->key() ] = $search;
									}
									$values[] = array( $table_id, $table->active_batch_id(), $cell->key(), (int) $row['id'], '', (int) ( null !== $value ), $value ?? '', $search, $cell->state(), $cell->error_code() );
								}
							} elseif ( null !== $materialized ) {
								throw $this->stale();
							}
							// Buffer this row's cells; the batch flushes as one
							// statement per byte budget. Rows already written by a
							// stopped earlier attempt are idempotent upserts.
							$row_bytes = 0;
							foreach ( $values as $cell_values ) {
								$row_bytes += 256 + 2 * array_sum( array_map( static fn ( $v ): int => strlen( (string) $v ), $cell_values ) );
							}
							if ( array() !== $cell_batch && $cell_bytes + $row_bytes > self::MAX_STATEMENT_BYTES ) {
								$this->index_cells( $index, $states, $owner, $cell_batch );
								$cell_batch = array();
								$cell_bytes = 0;
							}
							foreach ( $values as $cell_values ) {
								$cell_batch[] = $cell_values;
							}
							$cell_bytes += $row_bytes;
							if ( null !== $materialized ) {
								$payload_rows[ (int) $row['id'] ] = $materialized;
							}
							if ( null !== $projection ) {
								$documents[ (int) $row['id'] ] = $projection->document( $display );
							}
							$state['cursor_id'] = (int) $row['id'];
							++$state['rows_done'];
						}
						if ( array() !== $cell_batch ) {
							$this->index_cells( $index, $states, $owner, $cell_batch );
						}
						FormulaRows::write_chunk( $before, $payload_rows );
						if ( null !== $projection ) {
							SearchDocuments::write_all( $table_id, $table->active_batch_id(), (string) $state['generation'], $documents );
						}
						if ( (int) $state['rows_done'] > (int) $state['total_rows'] ) {
							throw $this->stale();
						}
						if ( count( $rows ) < self::CHUNK_SIZE || (int) $state['rows_done'] === (int) $state['total_rows'] ) {
							// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema identifiers and closed SQL fragments only; every data value is prepared before composition. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
							$actual = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$rows_table} WHERE table_id = %d AND batch_id = %d FOR UPDATE", $table_id, $table->active_batch_id() ) );
							$this->check_error();
							// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema identifiers and closed SQL fragments only; every data value is prepared before composition. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
							$indexed = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$index} WHERE table_id = %d AND batch_id = %d FOR UPDATE", $table_id, $table->active_batch_id() ) );
							$this->check_error();
							if ( (int) $actual !== (int) $state['total_rows'] || (int) $state['rows_done'] !== (int) $actual || (int) $indexed !== (int) $actual * count( $columns ) ) {
								throw $this->stale();
							}
							if ( null !== $projection && SearchDocuments::count( $table_id, $table->active_batch_id(), (string) $state['generation'] ) !== (int) $actual ) {
								throw $this->stale();
							}
							if ( FacetSummaries::VERSION !== (int) ( $state['facet_version'] ?? 0 ) ) {
								if ( $formulas->has_formulas() ) {
									throw $this->stale();
								}
								$state['state']       = 'ready';
								$state['build_token'] = '';
							}
						}
					}
					$this->assert_build( $table, $before, $projection );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
					$updated = $wpdb->update(
						Schema::index_state_table(),
						array(
							'cursor_id'             => $state['cursor_id'],
							'rows_done'             => $state['rows_done'],
							'max_text_bytes'        => $state['max_text_bytes'],
							'facet_cursor'          => $state['facet_cursor'],
							'facet_build_ms'        => $state['facet_build_ms'],
							'formula_verify_cursor' => $state['formula_verify_cursor'],
							'formula_verify_rows'   => $state['formula_verify_rows'],
							'state'                 => $state['state'],
							'build_token'           => $state['build_token'],
						),
						array(
							'table_id'              => $table_id,
							'generation'            => $state['generation'],
							'build_token'           => $build_token,
							'definition_hash'       => $before['definition_hash'],
							'formula_graph_hash'    => $before['formula_graph_hash'],
							'formula_schema_hash'   => $before['formula_schema_hash'],
							'logical_columns'       => $before['logical_columns'],
							'formula_verify_cursor' => $before['formula_verify_cursor'],
							'formula_verify_rows'   => $before['formula_verify_rows'],
							'facet_cursor'          => $before['facet_cursor'],
							'state'                 => 'building',
						)
					);
					if ( false === $updated ) {
						throw QueryException::database();
					}
					if ( 1 !== $updated ) {
						throw $this->stale();
					}
					return $this->public_state( $table, $state, $projection );
				} catch ( QueryException $error ) {
					$this->fail( $table_id, $error->error_code(), $before );
					throw $error;
				}
			}
		);
	}

	/**
	 * @param array<string,mixed> $params
	 * @param list<string>|null $allowed_columns Server-selected projection; null preserves administrator access.
	 * @return array<string,mixed>
	 */
	public function query( int $table_id, array $params, ?array $allowed_columns = null, ?SearchProjection $projection = null ): array {
		$this->require_supported();
		return QueryReadGuard::run(
			function () use ( $table_id, $params, $allowed_columns, $projection ): array {
				global $wpdb;
				[ $table, $state ] = $this->ready( $table_id, $params, $projection );
				$formulas          = $this->materializer( $table )->configuration();
				if ( $formulas->has_formulas() ) {
					FormulaRows::require_storage();
				}
				$query_table = $this->logical_table( $table, $formulas );
				$spec        = new QuerySpec( $query_table, $params, $allowed_columns, array_column( $formulas->columns(), 'key' ) );
				$this->validate_query_projection( $spec, $allowed_columns, $projection );
				$plan           = new QueryPlan( $table_id, $table->active_batch_id(), $spec, true, $projection, (string) $state['generation'] );
				$count_plan     = new QueryPlan( $table_id, $table->active_batch_id(), $spec, false, $projection, (string) $state['generation'], false );
				$limit          = $wpdb->prepare( ' LIMIT %d OFFSET %d', $spec->per_page(), ( $spec->page() - 1 ) * $spec->per_page() );
				$anchor         = $this->anchor( $table, $state, $projection );
				$formula_rows   = Schema::formula_rows_table();
				$formula_select = $formulas->has_formulas() ? ',formula_data.graph_hash AS formula_graph_hash,formula_data.payload_json AS formula_payload_json,formula_data.payload_hash AS formula_payload_hash,formula_data.verification_hash AS formula_verification_hash' : '';
				$formula_join   = $formulas->has_formulas() ? " LEFT JOIN {$formula_rows} formula_data ON formula_data.table_id=s.table_id AND formula_data.batch_id=s.batch_id AND formula_data.generation=s.generation AND formula_data.row_id=page_rows.id" : '';
				$page_rows      = $this->page_rows_sql( $plan, $limit, $table_id, $table->active_batch_id() );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- QueryPlan and anchor compose only prepared values and closed identifiers/operators.
				$sql    = 'SELECT s.generation, totals.total, page_rows.*' . $formula_select . ' ' . $anchor['from'] . " CROSS JOIN (SELECT COUNT(*) AS total {$count_plan->from} WHERE {$count_plan->where}) totals LEFT JOIN ({$page_rows}) page_rows ON 1 = 1{$formula_join} WHERE {$anchor['where']} ORDER BY {$plan->outer_order}";
				$result = QueryTextOrder::run( $plan->text_order ? (int) $state['max_text_bytes'] : 0, fn(): array => $this->execute( $sql ) );
				$this->verify_read( $table, $state, $projection );
				$total = (int) $result[0]['total'];
				return array(
					'rows'        => $this->result_rows( $result, $spec, $formulas ),
					'total'       => $total,
					'page'        => $spec->page(),
					'per_page'    => $spec->per_page(),
					'total_pages' => (int) ceil( $total / $spec->per_page() ),
					'generation'  => (string) $state['generation'],
					'batch_id'    => $table->active_batch_id(),
				);
			}
		);
	}

	/**
	 * Exact per-column sums over EVERY row the predicate matches (the
	 * merged-cells slice's server-mode footer): one aggregate scan on the
	 * SAME validated plan shape `query()` runs, so a footer sum and the
	 * page it sits above can never disagree about which rows were read.
	 *
	 * NOT touching the QueryPlan class: this composes one like every other
	 * read here, with `column()` adding the lazy typed-cell joins for the
	 * summed keys. The sums ride `num_val` -- the typed index's numeric
	 * encoding (minor units for currency, decimals for number) -- so the
	 * caller formats the answer through `Table\CellSums::format_sum()`,
	 * the same function the client-mode render uses.
	 *
	 * The generation anchor wraps the aggregate exactly like `query()`'s
	 * count: if the anchor row does not match, the statement returns no row
	 * at all and `execute()` throws stale -- an absent generation can never
	 * answer with numbers.
	 *
	 * @param array<string,mixed> $params Same predicate specification as query(); paging is ignored.
	 * @param array<int,string> $keys Column keys to sum (must be number/currency columns of this table).
	 * @param list<string>|null $allowed_columns Server-selected projection.
	 * @return array<string,string> Column key => SUM(num_val) decimal string ('0' when no row contributes).
	 */
	public function sums( int $table_id, array $params, array $keys, ?array $allowed_columns = null, ?SearchProjection $projection = null ): array {
		$this->require_supported();
		$keys = array_values( $keys );
		if ( array() === $keys ) {
			return array();
		}
		return QueryReadGuard::run(
			function () use ( $table_id, $params, $keys, $allowed_columns, $projection ): array {
				global $wpdb;
				[ $table, $state ] = $this->ready( $table_id, $params, $projection );
				$formulas          = $this->materializer( $table )->configuration();
				if ( $formulas->has_formulas() ) {
					FormulaRows::require_storage();
				}
				$query_table = $this->logical_table( $table, $formulas );
				$spec        = new QuerySpec( $query_table, $params, $allowed_columns, array_column( $formulas->columns(), 'key' ) );
				$this->validate_query_projection( $spec, $allowed_columns, $projection );
				$plan = new QueryPlan( $table_id, $table->active_batch_id(), $spec, false, $projection, (string) $state['generation'], false );

				// The lazy joins materialize here: one typed-cell alias per
				// summed key, selected as that row's numeric value.
				$values = array();
				$sums   = array();
				foreach ( $keys as $index => $key ) {
					$alias    = $plan->column( $key );
					$values[] = $alias . '.num_val AS v' . $index;
					$sums[]   = 'COALESCE(SUM(m.v' . $index . "), '0') AS sum" . $index;
				}
				if ( '' === $plan->from ) {
					throw QueryException::database();
				}

				$anchor = $this->anchor( $table, $state, $projection );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- QueryPlan and anchor compose only prepared values and closed identifiers/operators; the aliases above are generated names.
				$sql    = 'SELECT s.generation, agg.* ' . $anchor['from'] . ' CROSS JOIN (SELECT ' . implode( ', ', $sums ) . ' FROM (SELECT ' . $plan->row_id() . ' AS m_id, ' . implode( ', ', $values ) . ' ' . $plan->from . ' WHERE ' . $plan->where . ') m) agg WHERE ' . $anchor['where'];
				$result = $this->execute( $sql );
				$this->verify_read( $table, $state, $projection );

				$out = array();
				foreach ( $keys as $index => $key ) {
					$value       = $result[0][ 'sum' . $index ] ?? null;
					$out[ $key ] = null === $value ? '0' : (string) $value;
				}
				return $out;
			}
		);
	}

	/**
	 * One batched typed-cell write for a byte-budget group of the tick's rows:
	 * the exact statement shape of the per-row insert, still bound to the
	 * captured build owner through the state-row join, with the same upsert.
	 * Batching changes only how many rows share the statement.
	 * @param list<mixed> $owner
	 * @param list<list<int|string>> $cells
	 */
	private function index_cells( string $index, string $states, array $owner, array $cells ): void {
		global $wpdb;
		$row = 'SELECT %d AS table_id,%d AS batch_id,%s AS col_key,%d AS row_id,%s AS str_val,CASE WHEN %d=1 THEN %s ELSE NULL END AS num_val,%s AS search_val,%d AS value_state,%s AS error_code';
		$selects = implode( ' UNION ALL ', array_fill( 0, count( $cells ), $row ) );
		$args = array_merge( array( $index ), array_merge( ...$cells ), array( $states ), $owner );
		$predicate = "s.generation = %s AND s.build_token = %s AND s.state = 'building' AND s.definition_hash = %s AND s.formula_graph_hash = %s AND s.formula_schema_hash = %s AND s.logical_columns = %d AND s.projection_hash = %s AND s.projection_columns_json = %s";
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Interpolated SQL consists only of fixed placeholder templates.
		if ( false === $wpdb->query( $wpdb->prepare( "INSERT INTO %i (table_id,batch_id,col_key,row_id,str_val,num_val,search_val,value_state,error_code) SELECT v.table_id,v.batch_id,v.col_key,v.row_id,v.str_val,v.num_val,v.search_val,v.value_state,v.error_code FROM ({$selects}) v INNER JOIN %i s ON s.table_id = v.table_id AND s.batch_id = v.batch_id WHERE {$predicate} ON DUPLICATE KEY UPDATE str_val=VALUES(str_val),num_val=VALUES(num_val),search_val=VALUES(search_val),value_state=VALUES(value_state),error_code=VALUES(error_code)", $args ) ) ) {
			throw QueryException::database();
		}
	}

	/**
	 * Whole-result choices. Search narrows groups, never the group's matching-row count.
	 * @param array<string,mixed> $params Same predicate specification as query().
	 * @param list<string>|null $allowed_columns Server-selected projection.
	 * @param array<string,mixed> $options page, per_page and optional display-text search.
	 * @return array<string,mixed>
	 */
	public function facet( int $table_id, array $params, string $column, ?array $allowed_columns = null, array $options = array(), ?SearchProjection $projection = null ): array {
		$this->require_supported();
		return QueryReadGuard::run(
			function () use ( $table_id, $params, $column, $allowed_columns, $options, $projection ): array {
				global $wpdb;
				[ $table, $state ] = $this->ready( $table_id, $params, $projection );
				$formulas          = $this->materializer( $table )->configuration();
				if ( $formulas->has_formulas() ) {
					FormulaRows::require_storage();
				}
				$query_table = $this->logical_table( $table, $formulas );
				$spec        = new QuerySpec( $query_table, $params, $allowed_columns, array_column( $formulas->columns(), 'key' ) );
				$this->validate_query_projection( $spec, $allowed_columns, $projection );
				$definition = $spec->column( $column );
				$page       = $options['page'] ?? 1;
				$size       = $options['per_page'] ?? 50;
				$search     = $options['search'] ?? '';
				if ( array() !== array_diff( array_keys( $options ), array( 'page', 'per_page', 'search' ) ) || ! is_int( $page ) || $page < 1 || $page > 10000000 || ! is_int( $size ) || $size < 1 || $size > self::MAX_PAGE || ! is_string( $search ) ) {
					throw new QueryException( 'query_parameters', esc_html__( 'Use valid choice paging and search options.', '404ops-data-tables' ) );
				}
				$search  = QueryValue::search_term( $search );
				$plan    = new QueryPlan( $table_id, $table->active_batch_id(), $spec, false, $projection, (string) $state['generation'], false );
				$alias   = $plan->column( $column );
				$numeric = ColumnType::is_numeric( $definition->type() );
				$field   = $alias . ( $numeric ? '.num_val' : '.str_val' );
				$from    = $plan->from;
				$where   = $plan->where;
				$row_id  = $plan->row_id();
				if ( array() === $spec->tokens() && '' === $spec->search() ) {
					// A ready generation contains exactly one typed cell per row
					// and column. With no row predicate, group those cells directly:
					// source JSON is needed only for the selected representatives.
					// The normal same-statement generation/policy anchor and read
					// guard still reject changed, incomplete or stale generations.
					$index = Schema::index_table();
					$from  = "FROM {$index} {$alias}";
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- QueryPlan supplies a closed generated alias; all data uses placeholders.
					$where  = $wpdb->prepare( "{$alias}.table_id = %d AND {$alias}.batch_id = %d AND {$alias}.col_key = %s", $table_id, $table->active_batch_id(), $column );
					$row_id = $alias . '.row_id';
					// This branch REPLACES the plan's FROM/WHERE with a direct
					// scan of the column's typed cells, so the plan's hidden-row
					// predicate (dt#23 / P12) is not in it -- re-apply it on THIS
					// branch's own row identity, or a facet lists (and counts)
					// values that exist only in rows the table hides.
					if ( array() !== $spec->hidden_row_ids() ) {
						$where .= ' AND ' . $row_id . ' NOT IN (' . implode( ',', array_map( 'intval', $spec->hidden_row_ids() ) ) . ')';
					}
				}
				$representative = "MIN({$row_id})";
				$having         = '';
				if ( '' !== $search ) {
					$match          = $alias . '.search_val LIKE ' . $wpdb->prepare( '%s', '%' . $wpdb->esc_like( $search ) . '%' );
					$having         = ' HAVING MAX(' . $match . ') = 1';
					$representative = 'MIN(CASE WHEN ' . $match . ' THEN ' . $row_id . ' ELSE NULL END)';
				}
				$groups         = "SELECT {$alias}.value_state,{$field} AS value_key,{$alias}.error_code,COUNT(*) AS matches,{$representative} AS representative_id {$from} WHERE {$where} GROUP BY {$alias}.value_state,{$field},{$alias}.error_code{$having}";
				$limit          = $wpdb->prepare( ' LIMIT %d OFFSET %d', $size, ( $page - 1 ) * $size );
				$anchor         = $this->anchor( $table, $state, $projection );
				$rows           = Schema::rows_table();
				$formula_rows   = Schema::formula_rows_table();
				$formula_select = $formulas->has_formulas() ? ',formula_data.graph_hash AS formula_graph_hash,formula_data.payload_json AS formula_payload_json,formula_data.payload_hash AS formula_payload_hash,formula_data.verification_hash AS formula_verification_hash' : '';
				$formula_join   = $formulas->has_formulas() ? " LEFT JOIN {$formula_rows} formula_data ON formula_data.table_id=s.table_id AND formula_data.batch_id=s.batch_id AND formula_data.generation=s.generation AND formula_data.row_id=choices.representative_id" : '';
				$sql            = 'SELECT s.generation,totals.total,choices.value_state,choices.value_key,choices.error_code,choices.matches,choices.representative_id AS indexed_row_id,representative.data' . $formula_select . ' ' . $anchor['from'] . " CROSS JOIN (SELECT COUNT(*) AS total FROM ({$groups}) grouped_values) totals LEFT JOIN ({$groups} ORDER BY value_state ASC,value_key ASC,error_code ASC{$limit}) choices ON 1 = 1 LEFT JOIN {$rows} representative ON representative.id = choices.representative_id AND representative.table_id = s.table_id AND representative.batch_id = s.batch_id{$formula_join} WHERE {$anchor['where']} ORDER BY choices.value_state ASC,choices.value_key ASC,choices.error_code ASC";
				// The precomputed summaries count EVERY row of the generation, so they can
				// never answer for a table that hides any (dt#23 / P12): those tables
				// take the grouped query above, whose predicate excludes them.
				if ( FacetSummaries::VERSION === (int) ( $state['facet_version'] ?? 0 ) && array() === $spec->tokens() && '' === $spec->search() && '' === $search && array() === $spec->hidden_row_ids() ) {
					FacetSummaries::require_storage();
					$sql     = $this->summary_facet_sql( $table, $state, $column, $numeric, $page, $size, $anchor, $formulas->has_formulas() );
					$result  = $this->execute( $sql );
					$present = array_filter( $result, static fn( array $item ): bool => null !== $item['ordinal'] );
					if ( count( $present ) !== min( $size, max( 0, (int) $result[0]['total'] - ( $page - 1 ) * $size ) ) ) {
						throw $this->stale();
					}
					foreach ( $result as $item ) {
						if ( null !== $item['ordinal'] && ( null === $item['data'] || null === $item['indexed_row_id'] ) ) {
							throw $this->stale();
						}
					}
				} else {
					$result = QueryTextOrder::run( $numeric ? 0 : (int) $state['max_text_bytes'], fn(): array => $this->execute( $sql ) );
				}
				$this->verify_read( $table, $state, $projection );
				$total          = (int) $result[0]['total'];
				$choices        = array();
				$formula_column = isset( array_column( $formulas->columns(), null, 'key' )[ $column ] );
				foreach ( $result as $row ) {
					if ( null !== $row['indexed_row_id'] && ( $formula_column || null !== $row['value_key'] ) ) {
						$merged = $this->query_row( $row, $formulas );
						$choice = array(
							'value' => (string) ( $merged['data'][ $column ] ?? '' ),
							'key'   => (string) $row['value_key'],
							'count' => (int) $row['matches'],
						);
						if ( $formula_column ) {
							$formula_state = $merged['states'][ $column ] ?? null;
							$ranks         = array(
								'value' => 0,
								'null'  => 1,
								'error' => 2,
							);
							if ( ! is_array( $formula_state ) || ! isset( $ranks[ $formula_state['state'] ] ) || $ranks[ $formula_state['state'] ] !== (int) $row['value_state'] || (string) ( $formula_state['error_code'] ?? '' ) !== (string) $row['error_code'] ) {
								throw $this->stale();
							}
							$choice['state']      = $formula_state['state'];
							$choice['error_code'] = $formula_state['error_code'];
						}
						$choices[] = $choice;
					}
				}
				return array(
					'choices'     => $choices,
					'total'       => $total,
					'page'        => $page,
					'per_page'    => $size,
					'total_pages' => (int) ceil( $total / $size ),
					'has_more'    => $page * $size < $total,
					'generation'  => (string) $state['generation'],
					'batch_id'    => $table->active_batch_id(),
				);
			}
		);
	}

	/**
	 * @param array<string,mixed> $state
	 * @param array{from:string,where:string} $anchor
	 */
	private function summary_facet_sql( TableDef $table, array $state, string $column, bool $is_numeric, int $page, int $size, array $anchor, bool $formulas = false ): string {
		global $wpdb;
		if ( (int) ( $state['logical_columns'] ?? count( $this->columns( $table ) ) ) !== (int) $state['facet_cursor'] ) {
			throw $this->stale();
		}
		$sets           = Schema::facet_sets_table();
		$groups         = Schema::facet_groups_table();
		$index          = Schema::index_table();
		$rows           = Schema::rows_table();
		$formula_rows   = Schema::formula_rows_table();
		$field          = $is_numeric ? 'i.num_val' : 'i.str_val';
		$formula_select = $formulas ? ',formula_data.graph_hash AS formula_graph_hash,formula_data.payload_json AS formula_payload_json,formula_data.payload_hash AS formula_payload_hash,formula_data.verification_hash AS formula_verification_hash' : '';
		$formula_join   = $formulas ? " LEFT JOIN {$formula_rows} formula_data ON formula_data.table_id=s.table_id AND formula_data.batch_id=s.batch_id AND formula_data.generation=s.generation AND formula_data.row_id=g.representative_row_id" : '';
		// Set total remains available on off-end pages; ordinal range is a primary-key lookup.
		$where = $wpdb->prepare( 'f.col_key=%s AND f.total_rows=%d', $column, $state['total_rows'] );
		$range = $wpdb->prepare( 'g.ordinal > %d AND g.ordinal <= %d', ( $page - 1 ) * $size, $page * $size );
		return 'SELECT s.generation,f.group_count AS total,g.ordinal,i.value_state,' . $field . ' AS value_key,i.error_code,g.matches,representative.data,i.row_id AS indexed_row_id' . $formula_select . ' ' . $anchor['from'] . " INNER JOIN {$sets} f ON f.table_id=s.table_id AND f.batch_id=s.batch_id AND f.generation=s.generation AND f.ready=1 AND {$where} LEFT JOIN {$groups} g ON g.set_id=f.id AND {$range} LEFT JOIN {$index} i ON i.table_id=s.table_id AND i.batch_id=s.batch_id AND i.col_key=f.col_key AND i.row_id=g.representative_row_id LEFT JOIN {$rows} representative ON representative.id=g.representative_row_id AND representative.table_id=s.table_id AND representative.batch_id=s.batch_id{$formula_join} WHERE {$anchor['where']} ORDER BY g.ordinal ASC";
	}

	/**
	 * Generation-bound keyset iteration, without COUNT or growing OFFSET.
	 * The caller owns export row/byte/time limits and rechecks its policy per chunk.
	 * @param array<string,mixed> $params Same query specification; generation is required. Paging is ignored.
	 * @param list<string>|null $allowed_columns Server-selected projection.
	 * @return array<string,mixed>
	 */
	public function chunk( int $table_id, array $params, ?array $allowed_columns = null, ?string $cursor = null, int $limit = 100, ?SearchProjection $projection = null ): array {
		$this->require_supported();
		if ( $limit < 1 || $limit > self::MAX_PAGE || ! isset( $params['generation'] ) || ! is_string( $params['generation'] ) || '' === $params['generation'] ) {
			throw $this->stale();
		}
		return QueryReadGuard::run(
			function () use ( $table_id, $params, $allowed_columns, $cursor, $limit, $projection ): array {
				global $wpdb;
				[ $table, $state ] = $this->ready( $table_id, $params, $projection );
				$formulas          = $this->materializer( $table )->configuration();
				if ( $formulas->has_formulas() ) {
					FormulaRows::require_storage();
				}
				$query_table = $this->logical_table( $table, $formulas );
				$spec        = new QuerySpec( $query_table, $params, $allowed_columns, array_column( $formulas->columns(), 'key' ) );
				$this->validate_query_projection( $spec, $allowed_columns, $projection );
				$plan     = new QueryPlan( $table_id, $table->active_batch_id(), $spec, true, $projection, (string) $state['generation'] );
				$identity = hash( 'sha256', $table_id . ':' . $state['generation'] . ':' . $state['definition_hash'] . ':' . $spec->fingerprint() );
				if ( null !== $cursor ) {
					$plan->after( $cursor, $identity );
				}
				$bounded        = $wpdb->prepare( ' LIMIT %d', $limit + 1 );
				$anchor         = $this->anchor( $table, $state, $projection );
				$formula_rows   = Schema::formula_rows_table();
				$formula_select = $formulas->has_formulas() ? ',formula_data.graph_hash AS formula_graph_hash,formula_data.payload_json AS formula_payload_json,formula_data.payload_hash AS formula_payload_hash,formula_data.verification_hash AS formula_verification_hash' : '';
				$formula_join   = $formulas->has_formulas() ? " LEFT JOIN {$formula_rows} formula_data ON formula_data.table_id=s.table_id AND formula_data.batch_id=s.batch_id AND formula_data.generation=s.generation AND formula_data.row_id=page_rows.id" : '';
				$page_rows      = $this->page_rows_sql( $plan, $bounded, $table_id, $table->active_batch_id() );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- QueryPlan and anchor compose only prepared values and closed identifiers/operators.
				$sql    = 'SELECT s.generation, page_rows.*' . $formula_select . ' ' . $anchor['from'] . " LEFT JOIN ({$page_rows}) page_rows ON 1 = 1{$formula_join} WHERE {$anchor['where']} ORDER BY {$plan->outer_order}";
				$result = QueryTextOrder::run( $plan->text_order ? (int) $state['max_text_bytes'] : 0, fn(): array => $this->execute( $sql ) );
				$this->verify_read( $table, $state, $projection );
				$present = array_values( array_filter( $result, static fn( array $row ): bool => null !== $row['id'] ) );
				$more    = count( $present ) > $limit;
				$present = array_slice( $present, 0, $limit );
				return array(
					'rows'        => $this->result_rows( $present, $spec, $formulas ),
					'generation'  => (string) $state['generation'],
					'batch_id'    => $table->active_batch_id(),
					'has_more'    => $more,
					'next_cursor' => $more ? $plan->cursor( $present[ count( $present ) - 1 ], $identity ) : null,
				);
			}
		);
	}

	/**
	 * Late row lookup: the bounded ordered selection runs over the plan's
	 * driving table WITHOUT the row payload, then only the chosen page's rows
	 * are fetched by primary key. A deep sorted page used to drag every row's
	 * LONGTEXT through the sort; now the sort sees narrow sort keys and the
	 * payload join touches per_page rows at most. The fallback
	 * projection-less wide search keeps the historical single-layer shape:
	 * its 59 direct cell joins already sit at the 61-table ceiling and cannot
	 * absorb one more.
	 */
	private function page_rows_sql( QueryPlan $plan, string $limit, int $table_id, int $batch_id ): string {
		global $wpdb;
		$rows = Schema::rows_table();
		if ( '' === $plan->from ) {
			throw QueryException::database();
		}
		if ( $plan->wide_search_fallback ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- QueryPlan composes prepared values and closed fragments only.
			return "SELECT r.id, r.data, {$plan->select} {$plan->from} WHERE {$plan->where} ORDER BY {$plan->order}{$limit}";
		}
		$page_select = '';
		foreach ( $plan->sort_value_columns() as $column ) {
			$page_select .= ', sel.' . $column;
		}
		$sel = 'SELECT ' . $plan->row_id() . ' AS sel_id' . ( '' === $plan->select ? '' : ', ' . $plan->select ) . ' ' . $plan->from . ' WHERE ' . $plan->where . ' ORDER BY ' . $plan->order . $limit;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Schema identifier; identity values are prepared.
		return 'SELECT pr.id, pr.data' . $page_select . " FROM ({$sel}) sel INNER JOIN {$rows} pr ON pr.id = sel.sel_id AND " . $wpdb->prepare( 'pr.table_id = %d AND pr.batch_id = %d', $table_id, $batch_id );
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array{TableDef,array<string,mixed>}
	 */
	private function ready( int $table_id, array $params, ?SearchProjection $projection = null ): array {
		$this->require_innodb();
		$table = $this->table( $table_id, true );
		$state = $this->state( $table_id, true );
		$this->columns( $table );
		if ( null !== $projection ) {
			SearchDocuments::require_storage();
			$projection->validate( $this->logical_table( $table, $this->materializer( $table )->configuration() ) );
			if ( ! $this->projection_matches( $state, $projection ) ) {
				throw $this->stale();
			}
		}
		if ( null === $state || 'ready' !== $state['state'] || ! $this->matches( $table, $state ) || ( isset( $params['generation'] ) && ( ! is_string( $params['generation'] ) || ( '' !== $params['generation'] && ! hash_equals( (string) $state['generation'], $params['generation'] ) ) ) ) ) {
			throw $this->stale();
		}
		return array( $table, $state );
	}

	/** @param array<string,mixed> $before */
	private function verify_read( TableDef $table, array $before, ?SearchProjection $projection = null ): void {
		$current = $this->table( $table->id(), true );
		$after   = $this->state( $table->id(), true );
		if ( null !== $projection ) {
			$projection->validate( $this->logical_table( $current, $this->materializer( $current )->configuration() ) );
			if ( ! $this->projection_matches( $after, $projection ) ) {
				throw $this->stale();
			}
		}
		if ( null === $after || 'ready' !== $after['state'] || ! $this->matches( $current, $after ) || ! hash_equals( (string) $before['generation'], (string) $after['generation'] ) || ! hash_equals( (string) $before['definition_hash'], (string) $after['definition_hash'] ) || (int) $before['batch_id'] !== (int) $after['batch_id'] ) {
			throw $this->stale();
		}
	}

	/**
	 * @param array<string,mixed> $state
	 * @return array{from:string,where:string}
	 */
	private function anchor( TableDef $table, array $state, ?SearchProjection $projection = null ): array {
		global $wpdb;
		$states = Schema::index_state_table();
		$tables = Schema::tables_table();
		return array(
			'from'  => "FROM {$states} s INNER JOIN {$tables} t ON t.id = s.table_id",
			'where' => $wpdb->prepare( 's.table_id = %d AND s.batch_id = %d AND s.generation = %s AND s.definition_hash = %s AND s.formula_graph_hash = %s AND s.formula_schema_hash = %s AND s.logical_columns = %d AND s.state = %s AND t.active_batch_id = s.batch_id', $table->id(), $table->active_batch_id(), $state['generation'], $state['definition_hash'], $state['formula_graph_hash'], $state['formula_schema_hash'], $state['logical_columns'], 'ready' ) . ( null === $projection ? '' : $wpdb->prepare( ' AND s.projection_hash = %s AND s.projection_columns_json = %s', $projection->hash(), $projection->columns_json() ) ),
		);
	}

	/** @return list<array<string,mixed>> */
	private function execute( string $sql ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- QueryPlan and anchor compose only prepared values and closed identifiers/operators. Own-table read: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; uncached by design: this engine writes the table through $wpdb directly, with no cache-invalidation seam, so a persistent object cache could serve a stale row.
		$result = $wpdb->get_results( $sql, ARRAY_A );
		$this->check_error();
		if ( ! is_array( $result ) || array() === $result ) {
			throw $this->stale();
		}
		return array_values( $result );
	}

	/** @return array<string,mixed> */
	private function data( string $json ): array {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			throw QueryException::database();
		}
		return $data;
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array{data:array<string,mixed>,states:array<string,array{state:string,value:string|null,error_code:string|null}>}
	 */
	private function query_row( array $row, FormulaConfiguration $formulas ): array {
		$data = $this->data( (string) $row['data'] );
		if ( ! $formulas->has_formulas() ) {
			return array(
				'data'   => $data,
				'states' => array(),
			);
		}
		try {
			$verified = new FormulaQueryRow( $formulas, (int) ( $row['id'] ?? $row['indexed_row_id'] ?? 0 ), (string) $row['data'], (string) $row['formula_graph_hash'], (string) $row['formula_payload_json'], (string) $row['formula_payload_hash'], (string) $row['formula_verification_hash'] );
			return $verified->merge( $data );
		} catch ( \InvalidArgumentException $error ) {
			throw $this->stale();
		}
	}

	/**
	 * @param list<array<string,mixed>> $result
	 * @return list<array{id:int,data:array<string,mixed>,formula_states?:array<string,array{state:string,value:string|null,error_code:string|null}>}>
	 */
	private function result_rows( array $result, QuerySpec $spec, FormulaConfiguration $formulas ): array {
		$output = array();
		foreach ( $result as $row ) {
			if ( null !== $row['id'] ) {
				$data   = $this->data( (string) $row['data'] );
				$states = array();
				if ( $formulas->has_formulas() ) {
					try {
						$verified = new FormulaQueryRow( $formulas, (int) $row['id'], (string) $row['data'], (string) $row['formula_graph_hash'], (string) $row['formula_payload_json'], (string) $row['formula_payload_hash'], (string) $row['formula_verification_hash'] );
						$merged   = $verified->merge( $data );
						$data     = $merged['data'];
						$states   = $merged['states'];
					} catch ( \InvalidArgumentException $error ) {
						throw $this->stale();
					}
				}
				$item = array(
					'id'   => (int) $row['id'],
					'data' => $spec->project( $data, $states ),
				);
				if ( $formulas->has_formulas() ) {
					$item['formula_states'] = $spec->project_states( $states );
				}
				$output[] = $item;
			}
		}
		return $output;
	}

	private function logical_table( TableDef $table, FormulaConfiguration $formulas ): TableDef {
		return new TableDef( $table->id(), $table->name(), $table->slug(), $table->source_type(), $table->source_ref(), new ColumnSet( $this->materialization_columns( $table, $formulas ) ), $table->settings(), $table->active_batch_id(), $table->row_count(), $table->revision(), $table->sync_schedule(), $table->sync_new_cols(), $table->next_sync_at(), $table->last_sync_at(), $table->last_status(), $table->last_error(), $table->next_col_seq(), $table->is_template() );
	}

	private function table( int $table_id, bool $current = false ): TableDef {
		global $wpdb;
		$name = Schema::tables_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema identifiers and closed SQL fragments only; every data value is prepared before composition. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$name} WHERE id = %d" . ( $current ? ' FOR UPDATE' : '' ), $table_id ), ARRAY_A );
		$table = is_array( $row ) ? TableDef::from_row( $row ) : null;
		$this->check_error();
		if ( null === $table ) {
			throw new QueryException( 'query_table_missing', esc_html__( 'This table no longer exists.', '404ops-data-tables' ), 404 );
		}
		return $table;
	}

	/** @return array<string,mixed>|null */
	private function state( int $table_id, bool $current = false ): ?array {
		global $wpdb;
		$table = Schema::index_state_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema identifiers and closed SQL fragments only; every data value is prepared before composition. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
		$state = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE table_id = %d" . ( $current ? ' FOR UPDATE' : '' ), $table_id ), ARRAY_A );
		$this->check_error();
		return is_array( $state ) ? $state : null;
	}

	private function barrier( int $table_id ): void {
		global $wpdb;
		$table = Schema::index_state_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema identifiers and closed SQL fragments only; every data value is prepared before composition. Own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET table_id = table_id WHERE table_id = %d", $table_id ) ) ) {
			throw QueryException::database();
		}
	}

	/** @param array<string,mixed> $expected Only this attempted build may fail. */
	private function fail( int $table_id, string $reason, array $expected ): void {
		global $wpdb;
		// Even if this write fails, the existing building state cannot answer queries.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		$wpdb->update(
			Schema::index_state_table(),
			array(
				'state'       => 'failed',
				'reason'      => $reason,
				'build_token' => '',
			),
			array(
				'table_id'    => $table_id,
				'generation'  => $expected['generation'],
				'build_token' => $expected['build_token'],
				'state'       => 'building',
			)
		);
	}

	/** @param array<string,mixed> $state */
	private function matches( TableDef $table, array $state ): bool {
		try {
			$formulas = $this->materializer( $table )->configuration();
			$columns  = $this->materialization_columns( $table, $formulas );
		} catch ( QueryException $error ) {
			return false;
		}
		return $table->active_batch_id() === (int) $state['batch_id']
			&& hash_equals( $this->fingerprint( $table, $formulas ), (string) $state['definition_hash'] )
			&& hash_equals( $formulas->graph_hash(), (string) ( $state['formula_graph_hash'] ?? '' ) )
			&& hash_equals( $formulas->source_schema_hash(), (string) ( $state['formula_schema_hash'] ?? '' ) )
			&& count( $columns ) === (int) ( $state['logical_columns'] ?? -1 );
	}

	private function fingerprint( TableDef $table, ?FormulaConfiguration $formulas = null ): string {
		$formulas = $formulas ?? $this->materializer( $table )->configuration();
		return hash( 'sha256', QueryValue::VERSION . ':formula-materialization-v2:' . QueryValue::presentation_fingerprint() . ':' . $table->id() . ':' . $table->active_batch_id() . ':' . $table->columns()->to_json() . ':' . (string) wp_json_encode( $table->settings() ) . ':' . $formulas->source_schema_hash() . ':' . $formulas->graph_hash() );
	}

	private function materializer( TableDef $table ): Materializer {
		try {
			$materializer = FormulaRegistry::materializer( $table );
			$materializer->configuration();
			return $materializer;
		} catch ( \InvalidArgumentException | \RuntimeException $error ) {
			throw $this->stale();
		}
	}

	/** @return list<ColumnDef> */
	private function materialization_columns( TableDef $table, FormulaConfiguration $formulas ): array {
		$columns = $this->columns( $table );
		$seen    = array_fill_keys( array_map( static fn( ColumnDef $column ): string => $column->key(), $columns ), true );
		foreach ( $formulas->columns() as $formula ) {
			if ( isset( $seen[ $formula['key'] ] ) ) {
				throw new QueryException( 'query_columns', esc_html__( 'A formula column conflicts with the source schema.', '404ops-data-tables' ) );
			}
			$columns[]               = new ColumnDef( $formula['key'], $formula['label'], $formula['result_type'], $formula['currency'], $formula['visible'], $formula['sortable'], $formula['filterable'] );
			$seen[ $formula['key'] ] = true;
		}
		if ( count( $columns ) > self::MAX_LOGICAL_COLUMNS ) {
			throw new QueryException( 'query_columns', esc_html__( 'The indexed preview supports up to 64 source and 64 formula columns.', '404ops-data-tables' ) );
		}
		return $columns;
	}

	/** @return list<ColumnDef> */
	private function columns( TableDef $table ): array {
		$columns = iterator_to_array( $table->columns() );
		if ( count( $columns ) > self::MAX_COLUMNS ) {
			throw new QueryException( 'query_columns', esc_html__( 'The indexed preview supports at most 64 columns per table.', '404ops-data-tables' ) );
		}
		$seen = array();
		foreach ( $columns as $column ) {
			if ( 1 !== preg_match( '/^[a-z0-9_-]{1,64}$/D', $column->key() ) || isset( $seen[ $column->key() ] ) ) {
				throw new QueryException( 'query_columns', esc_html__( 'The table contains a column key that cannot be indexed.', '404ops-data-tables' ) );
			}
			$seen[ $column->key() ] = true;
		}
		return array_values( $columns );
	}

	/** @return list<string> */
	private function operators( ColumnDef $column ): array {
		return ColumnType::is_numeric( $column->type() ) ? array( 'eq', 'gt', 'gte', 'lt', 'lte' ) : array( 'eq', 'prefix' );
	}

	/**
	 * @param array<string,mixed>|null $state
	 * @return array<string,mixed>
	 */
	private function public_state( TableDef $table, ?array $state, ?SearchProjection $projection = null, ?bool $window_support = null ): array {
		$physical = $this->columns( $table );
		$formulas = $this->materializer( $table )->configuration();
		$logical  = $this->materialization_columns( $table, $formulas );
		$columns  = array();
		foreach ( $logical as $column ) {
			$columns[] = array(
				'key'        => $column->key(),
				'label'      => $column->label(),
				'type'       => $column->type(),
				'operators'  => $this->operators( $column ),
				'sortable'   => $column->is_sortable(),
				'filterable' => $column->is_filterable(),
			);
		}
		$name = null === $state ? 'absent' : (string) $state['state'];
		if ( null !== $state && ! $this->matches( $table, $state ) ) {
			$name = 'dirty';
		}
		$reason      = (string) ( $state['reason'] ?? '' );
		$messages    = array(
			'data_changed'            => __( 'Table data or settings changed. Rebuild the index.', '404ops-data-tables' ),
			'query_unsupported_value' => QueryValue::unsupported()->getMessage(),
			'query_stale'             => __( 'Table data changed during the build. Rebuild the index.', '404ops-data-tables' ),
		);
		$build_phase = 'rows';
		if ( 'building' === $name && (int) ( $state['rows_done'] ?? 0 ) === (int) ( $state['total_rows'] ?? 0 ) && FacetSummaries::VERSION === (int) ( $state['facet_version'] ?? 0 ) ) {
			$build_phase = (int) ( $state['facet_cursor'] ?? 0 ) < (int) ( $state['logical_columns'] ?? count( $columns ) ) ? 'facets' : ( (int) ( $state['logical_columns'] ?? 0 ) > count( $physical ) && (int) ( $state['formula_verify_rows'] ?? 0 ) < (int) ( $state['total_rows'] ?? 0 ) ? 'formula_verification' : 'publication' );
		}
		return array(
			'state'                   => $name,
			'facet_summaries_ready'   => 'ready' === $name && FacetSummaries::VERSION === (int) ( $state['facet_version'] ?? 0 ) && (int) ( $state['facet_cursor'] ?? 0 ) === (int) ( $state['logical_columns'] ?? count( $columns ) ),
			'facet_mode'              => FacetSummaries::VERSION === (int) ( $state['facet_version'] ?? 0 ) ? 'summaries' : 'legacy',
			'facet_windows_supported' => $window_support ?? ( FacetSummaries::VERSION === (int) ( $state['facet_version'] ?? 0 ) ),
			'facet_columns_done'      => (int) ( $state['facet_cursor'] ?? 0 ),
			'facet_columns_total'     => (int) ( $state['logical_columns'] ?? count( $columns ) ),
			'facet_last_build_ms'     => (int) ( $state['facet_build_ms'] ?? 0 ),
			'build_phase'             => $build_phase,
			'formula_rows_verified'   => (int) ( $state['formula_verify_rows'] ?? 0 ),
			'formula_rows_total'      => (int) ( $state['logical_columns'] ?? count( $columns ) ) > count( $physical ) ? (int) ( $state['total_rows'] ?? 0 ) : 0,
			'projection_hash'         => (string) ( $state['projection_hash'] ?? '' ),
			'projection_ready'        => null !== $projection && 'ready' === $name && $this->projection_matches( $state, $projection ),
			'rows_done'               => (int) ( $state['rows_done'] ?? 0 ),
			'total_rows'              => (int) ( $state['total_rows'] ?? 0 ),
			'token'                   => 'building' === $name ? (string) ( $state['build_token'] ?? '' ) : '',
			'generation'              => (string) ( $state['generation'] ?? '' ),
			'reason'                  => '' === $reason ? '' : ( $messages[ $reason ] ?? QueryException::database()->getMessage() ),
			'supported_columns'       => $columns,
			'batch_id'                => $table->active_batch_id(),
			'chunk_size'              => self::CHUNK_SIZE,
			'semantics'               => QueryValue::VERSION,
		);
	}

	private function check_error(): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			throw QueryException::database();
		}
	}

	private function require_supported(): void {
		if ( ! QueryLock::supported() ) {
			throw new QueryException( 'query_database_unsupported', esc_html__( 'The indexed preview requires the standard WordPress MySQL or MariaDB connection. The existing table tools remain available.', '404ops-data-tables' ), 503 );
		}
	}

	private function require_innodb(): void {
		global $wpdb;
		foreach ( array( Schema::tables_table(), Schema::rows_table(), Schema::index_table(), Schema::index_state_table() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			$this->check_error();
			if ( 'InnoDB' !== $engine ) {
				throw new QueryException( 'query_database_unsupported', esc_html__( 'The indexed preview requires InnoDB storage for its tables. The existing table tools remain available.', '404ops-data-tables' ), 503 );
			}
		}
		$index = Schema::index_table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier and column name; check the actual storage contract after upgrades. Own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
		$columns = $wpdb->get_results( "SHOW FULL COLUMNS FROM {$index} WHERE Field IN ('str_val','search_val')", ARRAY_A );
		$this->check_error();
		if ( ! is_array( $columns ) || 2 !== count( $columns ) ) {
			throw new QueryException( 'query_database_unsupported', esc_html__( 'The indexed preview storage upgrade has not completed. The existing table tools remain available.', '404ops-data-tables' ), 503 );
		}
		foreach ( $columns as $column ) {
			if ( 'utf8mb4_bin' !== $column['Collation'] || 'text' !== strtolower( $column['Type'] ) ) {
				throw new QueryException( 'query_database_unsupported', esc_html__( 'The indexed preview storage upgrade has not completed. The existing table tools remain available.', '404ops-data-tables' ), 503 );
			}
		}
	}

	/** @param array<string,mixed>|null $state */
	private function projection_matches( ?array $state, ?SearchProjection $projection ): bool {
		return null !== $state && hash_equals( null === $projection ? '' : $projection->hash(), (string) ( $state['projection_hash'] ?? '' ) ) && ( null === $projection ? '[]' : $projection->columns_json() ) === (string) ( $state['projection_columns_json'] ?? '[]' );
	}

	/** @param list<string>|null $allowed */
	private function validate_query_projection( QuerySpec $spec, ?array $allowed, ?SearchProjection $projection ): void {
		if ( null !== $projection && ( ( null !== $allowed && $allowed !== $projection->keys() ) || ( '' !== $spec->search() && $spec->search_columns() !== $projection->keys() ) ) ) {
			throw $this->stale();
		}
	}

	/** @param array<string,mixed> $before */
	private function assert_build( TableDef $table, array $before, ?SearchProjection $projection ): void {
		$current = $this->table( $table->id(), true );
		$state   = $this->state( $table->id(), true );
		if ( null !== $projection ) {
			$projection->validate( $this->logical_table( $current, $this->materializer( $current )->configuration() ) );
		}
		if ( null === $state || 'building' !== $state['state'] || ! $this->matches( $current, $before ) || ! $this->projection_matches( $state, $projection ) || ! hash_equals( (string) $before['generation'], (string) $state['generation'] ) || ! hash_equals( (string) $before['build_token'], (string) $state['build_token'] ) || ! hash_equals( (string) $before['definition_hash'], (string) $state['definition_hash'] ) || ! hash_equals( (string) $before['formula_graph_hash'], (string) ( $state['formula_graph_hash'] ?? '' ) ) || ! hash_equals( (string) $before['formula_schema_hash'], (string) ( $state['formula_schema_hash'] ?? '' ) ) || (int) ( $state['logical_columns'] ?? -1 ) !== (int) $before['logical_columns'] || (int) ( $state['formula_verify_cursor'] ?? -1 ) !== (int) $before['formula_verify_cursor'] || (int) ( $state['formula_verify_rows'] ?? -1 ) !== (int) $before['formula_verify_rows'] || (int) $before['cursor_id'] !== (int) $state['cursor_id'] || (int) $before['rows_done'] !== (int) $state['rows_done'] || (int) ( $before['facet_cursor'] ?? 0 ) !== (int) ( $state['facet_cursor'] ?? 0 ) ) {
			throw $this->stale();
		}
	}

	/** @param array<string,mixed> $state */
	private function assert_materialization_complete( TableDef $table, array $state, int $logical_columns, FormulaConfiguration $formulas ): void {
		global $wpdb;
		$rows  = Schema::rows_table();
		$index = Schema::index_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier and prepared table/batch identity. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
		$actual = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$rows} WHERE table_id=%d AND batch_id=%d FOR UPDATE", $table->id(), $table->active_batch_id() ) );
		$this->check_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier and prepared table/batch identity. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
		$indexed = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$index} WHERE table_id=%d AND batch_id=%d FOR UPDATE", $table->id(), $table->active_batch_id() ) );
		$this->check_error();
		if ( (int) $actual !== (int) $state['total_rows'] || (int) $indexed !== (int) $actual * $logical_columns ) {
			throw $this->stale();
		}
		if ( $formulas->has_formulas() ) {
			FormulaRows::complete( $state, (int) $actual, $formulas );
		}
	}

	private function stale(): QueryException {
		return new QueryException( 'query_stale', __( 'The index is missing or has changed. Rebuild it, then reload the preview.', '404ops-data-tables' ), 409 );
	}
}
