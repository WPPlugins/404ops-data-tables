<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Data;

use Ops404DataTables\Database\Schema;
use Ops404DataTables\Formula\MaterializationException;
use Ops404DataTables\Formula\Materializer;
use Ops404DataTables\Formula\MaterializedCell;
use Ops404DataTables\Formula\MaterializedRow;
use Ops404DataTables\Formula\Configuration;

defined( 'ABSPATH' ) || exit;

/** Generation-owned canonical formula payloads. Callers hold QueryLock. */
final class FormulaRows {
	private const MAX_ROW_BYTES = 65536;
	private const MAX_CHUNK     = 200;
	/** Byte budget for one batched payload statement (server packet default is 16 MiB). */
	private const MAX_STATEMENT_BYTES = 4 * 1024 * 1024;

	public static function require_storage(): void {
		if ( ! Schema::formula_materialization_ready() ) {
			throw new QueryException( 'query_database_unsupported', esc_html__( 'The formula index storage upgrade has not completed. Existing table tools remain available.', '404ops-data-tables' ), 503 );
		}
	}

	/** @param array<string,mixed> $state Delete prior generations while this build owns state. */
	public static function clear( array $state ): void {
		global $wpdb;
		$rows   = Schema::formula_rows_table();
		$states = Schema::index_state_table();
		$owner  = self::OWNER_PREDICATE;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifiers and prepared captured owner only. Own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		if ( false === $wpdb->query( $wpdb->prepare( "DELETE f FROM %i f INNER JOIN %i s ON s.table_id=f.table_id WHERE {$owner}", $rows, $states, ...self::owner_args( $state ) ) ) ) {
			throw QueryException::database();
		}
	}

	/** @param array<string,mixed> $state */
	public static function write( array $state, int $row_id, MaterializedRow $row ): void {
		global $wpdb;
		if ( $row_id < 1 || ! hash_equals( (string) $state['formula_graph_hash'], $row->graph_hash() ) ) {
			throw self::stale();
		}
		$rows   = Schema::formula_rows_table();
		$states = Schema::index_state_table();
		$owner  = self::OWNER_PREDICATE;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Fixed identifiers, prepared canonical payload and captured owner only.
		$sql = $wpdb->prepare( "INSERT INTO {$rows} (table_id,batch_id,generation,row_id,graph_hash,payload_json,payload_hash,verification_hash) SELECT s.table_id,s.batch_id,s.generation,%d,%s,%s,%s,'' FROM {$states} s WHERE {$owner} ON DUPLICATE KEY UPDATE graph_hash=VALUES(graph_hash),payload_json=VALUES(payload_json),payload_hash=VALUES(payload_hash),verification_hash=''", $row_id, $row->graph_hash(), $row->payload_json(), $row->payload_hash(), ...self::owner_args( $state ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared immediately above. $sql was prepared above from fixed Schema identifiers and placeholders (no request data reaches the identifier); a statement run through query() (write, transaction or session control) has nothing to cache.
		$written = $wpdb->query( $sql );
		if ( false === $written ) {
			if ( '' !== $wpdb->last_error ) {
				throw QueryException::database();
			}
			throw self::stale();
		}
		if ( 0 === $written ) {
			// A process can stop after the payload INSERT but before advancing
			// cursor_id. Distinguish that exact idempotent row from a stale owner;
			// no database error or ambiguous writer result is retried here.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed identifiers, prepared payload and captured owner only. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$rows} f INNER JOIN {$states} s ON s.table_id=f.table_id AND s.batch_id=f.batch_id AND s.generation=f.generation WHERE f.row_id=%d AND f.graph_hash=%s AND f.payload_json=%s AND f.payload_hash=%s AND {$owner} FOR UPDATE", $row_id, $row->graph_hash(), $row->payload_json(), $row->payload_hash(), ...self::owner_args( $state ) ) );
			if ( '' !== $wpdb->last_error ) {
				throw QueryException::database();
			}
			if ( '1' !== (string) $existing ) {
				throw self::stale();
			}
		}
	}

	/**
	 * Batched write for one build tick: the same per-row graph-hash check,
	 * the same generation-owned owner binding and the same upsert as
	 * write(), but a byte-budget batch of payloads per statement instead of
	 * one round trip per row. Payloads remain bounded per statement
	 * (MAX_STATEMENT_BYTES), so a worst-case table degrades to write()'s
	 * per-row shape rather than an oversized packet.
	 *
	 * @param array<string,mixed> $state
	 * @param array<int,MaterializedRow> $rows row_id => materialized row
	 */
	public static function write_chunk( array $state, array $rows ): void {
		global $wpdb;
		if ( array() === $rows ) {
			return;
		}
		$rows_table = Schema::formula_rows_table();
		$states     = Schema::index_state_table();
		$statement  = array();
		$batch_ids  = array();
		$bytes      = 0;
		foreach ( $rows as $row_id => $row ) {
			// @phpstan-ignore-next-line function.alreadyNarrowedType (a caller answering a string-keyed map is real defence, same stance EditController takes on apply_filters())
			if ( ! is_int( $row_id ) || $row_id < 1 || ! $row instanceof MaterializedRow || ! hash_equals( (string) $state['formula_graph_hash'], $row->graph_hash() ) ) {
				throw self::stale();
			}
			$statement[] = array( (int) $state['table_id'], (int) $state['batch_id'], $row_id, $row->graph_hash(), $row->payload_json(), $row->payload_hash() );
			$bytes      += 384 + 2 * strlen( $row->payload_json() );
			$batch_ids[] = $row_id;
			if ( $bytes >= self::MAX_STATEMENT_BYTES ) {
				self::write_batch( $state, $rows_table, $states, $statement, $batch_ids );
				$statement = array();
				$batch_ids = array();
				$bytes     = 0;
			}
		}
		if ( array() !== $statement ) {
			self::write_batch( $state, $rows_table, $states, $statement, $batch_ids );
		}
	}

	/**
	 * @param array<string,mixed> $state
	 * @param list<array{int,int,int,string,string,string}> $rows
	 * @param list<int> $row_ids
	 */
	private static function write_batch( array $state, string $rows_table, string $states, array $rows, array $row_ids ): void {
		global $wpdb;
		$selects = implode( ' UNION ALL ', array_fill( 0, count( $rows ), 'SELECT %d AS table_id,%d AS batch_id,%d AS row_id,%s AS graph_hash,%s AS payload_json,%s AS payload_hash' ) );
		$args = array_merge( array( $rows_table ), array_merge( ...$rows ), array( $states ), self::owner_args( $state ) );
		$predicate = self::OWNER_PREDICATE;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Both fragments contain fixed placeholder templates.
		$written = $wpdb->query( $wpdb->prepare( "INSERT INTO %i (table_id,batch_id,generation,row_id,graph_hash,payload_json,payload_hash,verification_hash) SELECT s.table_id,s.batch_id,s.generation,v.row_id,v.graph_hash,v.payload_json,v.payload_hash,'' FROM ({$selects}) v INNER JOIN %i s ON s.table_id = v.table_id AND s.batch_id = v.batch_id WHERE {$predicate} ON DUPLICATE KEY UPDATE graph_hash=VALUES(graph_hash),payload_json=VALUES(payload_json),payload_hash=VALUES(payload_hash),verification_hash=''", $args ) );

		if ( false === $written ) {
			if ( '' !== $wpdb->last_error ) {
				throw QueryException::database();
			}
			throw self::stale();
		}
		if ( 0 === (int) $written ) {
			// A process can stop after a payload INSERT but before advancing
			// cursor_id, so a full re-run of this tick legitimately changes
			// nothing. Distinguish that exact idempotent batch from a stale
			// owner by counting the generation-owned payloads for the batch's
			// row ids; payload equality is re-proven per row by complete()'s
			// integrity pass before publication, which is strictly stronger
			// than write()'s single-row probe here.
			$row_placeholders = implode( ',', array_fill( 0, count( $row_ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed identifiers, generated placeholder list and prepared captured owner/ids/hash only. Own-table read: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; uncached by design: this engine writes the table through $wpdb directly, with no cache-invalidation seam, so a persistent object cache could serve a stale row.
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT f.row_id) FROM {$rows_table} f INNER JOIN {$states} s ON s.table_id=f.table_id AND s.batch_id=f.batch_id AND s.generation=f.generation WHERE f.row_id IN ({$row_placeholders}) AND f.graph_hash=%s AND {$predicate}", array_merge( $row_ids, array( $state['formula_graph_hash'] ), self::owner_args( $state ) ) ) );
			if ( '' !== $wpdb->last_error ) {
				throw QueryException::database();
			}
			if ( count( $row_ids ) !== (int) $existing ) {
				throw self::stale();
			}
		}
	}

	/**
	 * Re-evaluate and verify one bounded source-row window against both stores.
	 *
	 * @param array<string,mixed> $state
	 * @return array{cursor:int,rows:int}
	 */
	public static function verify_chunk( array $state, Materializer $materializer, int $limit ): array {
		global $wpdb;
		if ( $limit < 1 || $limit > self::MAX_CHUNK ) {
			throw self::stale();
		}
		$configuration = $materializer->configuration();
		if ( ! $configuration->has_formulas() || ! hash_equals( (string) $state['formula_graph_hash'], $configuration->graph_hash() ) || ! hash_equals( (string) $state['formula_schema_hash'], $configuration->source_schema_hash() ) ) {
			throw self::stale();
		}
		$source = Schema::rows_table();
		$rows   = Schema::formula_rows_table();
		$states = Schema::index_state_table();
		$owner  = self::OWNER_PREDICATE;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Fixed identifiers and a prepared captured owner/cursor/limit only.
		$sql = $wpdb->prepare( "SELECT r.id,LEFT(CAST(r.data AS BINARY),65537) AS source_data,f.graph_hash,f.payload_json,f.payload_hash FROM {$source} r INNER JOIN {$states} s ON s.table_id=r.table_id AND s.batch_id=r.batch_id LEFT JOIN {$rows} f ON f.table_id=r.table_id AND f.batch_id=r.batch_id AND f.generation=s.generation AND f.row_id=r.id WHERE {$owner} AND r.id>%d ORDER BY r.id ASC LIMIT %d FOR UPDATE", array_merge( self::owner_args( $state ), array( $state['formula_verify_cursor'], $limit ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared immediately above. Own-table read: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; uncached by design: this engine writes the table through $wpdb directly, with no cache-invalidation seam, so a persistent object cache could serve a stale row.
		$source_rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( self::database_failed() || ! is_array( $source_rows ) || array() === $source_rows || count( $source_rows ) > $limit || (int) $state['formula_verify_rows'] + count( $source_rows ) > (int) $state['total_rows'] ) {
			throw self::stale();
		}

		$metadata = array_column( $configuration->columns(), null, 'key' );
		$keys     = array_keys( $metadata );
		sort( $keys, SORT_STRING );
		$searchable    = array_map( static fn( array $column ): bool => true === $column['searchable'], $metadata );
		$expected      = array();
		$materialized  = array();
		$source_hashes = array();
		$row_ids       = array();
		foreach ( $source_rows as $source_row ) {
			$data_json = (string) $source_row['source_data'];
			if ( strlen( $data_json ) > self::MAX_ROW_BYTES ) {
				throw self::stale();
			}
			$data = json_decode( $data_json, true, 16 );
			if ( ! is_array( $data ) ) {
				throw self::stale();
			}
			try {
				$row = $materializer->evaluate( $data );
			} catch ( MaterializationException | \InvalidArgumentException $error ) {
				throw self::stale();
			}
			if ( null === $row || ! is_string( $source_row['graph_hash'] ) || ! is_string( $source_row['payload_json'] ) || ! is_string( $source_row['payload_hash'] ) || ! $row->matches_persisted( $source_row['graph_hash'], $source_row['payload_json'], $source_row['payload_hash'] ) ) {
				throw self::stale();
			}
			$row_id = (int) $source_row['id'];
			if ( $row_id < 1 || isset( $expected[ $row_id ] ) ) {
				throw self::stale();
			}
			$cells = array();
			foreach ( $row->cells() as $cell ) {
				$cells[ $cell->key() ] = $cell;
			}
			ksort( $cells, SORT_STRING );
			if ( array_keys( $cells ) !== $keys ) {
				throw self::stale();
			}
			$expected[ $row_id ]      = $cells;
			$materialized[ $row_id ]  = $row;
			$source_hashes[ $row_id ] = hash( 'sha256', $data_json );
			$row_ids[]                = $row_id;
		}

		$index            = Schema::index_table();
		$row_placeholders = implode( ',', array_fill( 0, count( $row_ids ), '%d' ) );
		$key_placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Fixed identifiers, generated placeholder lists and prepared captured owner/IDs/keys only.
		$typed_sql = $wpdb->prepare( "SELECT i.row_id,i.col_key,i.str_val,i.num_val,i.search_val,i.value_state,i.error_code FROM {$index} i INNER JOIN {$states} s ON s.table_id=i.table_id AND s.batch_id=i.batch_id WHERE {$owner} AND i.row_id IN ({$row_placeholders}) AND i.col_key IN ({$key_placeholders}) ORDER BY i.row_id ASC,i.col_key ASC FOR UPDATE", array_merge( self::owner_args( $state ), $row_ids, $keys ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared immediately above. Own-table read: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; uncached by design: this engine writes the table through $wpdb directly, with no cache-invalidation seam, so a persistent object cache could serve a stale row.
		$typed_rows = $wpdb->get_results( $typed_sql, ARRAY_A );
		if ( self::database_failed() || ! is_array( $typed_rows ) || count( $typed_rows ) !== count( $row_ids ) * count( $keys ) ) {
			throw self::stale();
		}
		$seen = array();
		foreach ( $typed_rows as $typed ) {
			$row_id = (int) $typed['row_id'];
			$key    = (string) $typed['col_key'];
			if ( ! isset( $expected[ $row_id ][ $key ], $metadata[ $key ] ) || isset( $seen[ $row_id ][ $key ] ) || ! is_string( $typed['str_val'] ) || ( null !== $typed['num_val'] && ! is_string( $typed['num_val'] ) ) || ! is_string( $typed['search_val'] ) || ! is_string( $typed['value_state'] ) || 1 !== preg_match( '/\A[0-9]{1,3}\z/D', $typed['value_state'] ) || ! is_string( $typed['error_code'] ) ) {
				throw self::stale();
			}
			/** @var MaterializedCell $cell */
			$cell = $expected[ $row_id ][ $key ];
			if ( ! $cell->matches_storage( $typed['num_val'], $typed['str_val'], $typed['search_val'], (int) $typed['value_state'], $typed['error_code'], true === $metadata[ $key ]['searchable'] ) ) {
				throw self::stale();
			}
			$seen[ $row_id ][ $key ] = true;
		}
		foreach ( $expected as $row_id => $cells ) {
			if ( ! isset( $seen[ $row_id ] ) ) {
				throw self::stale();
			}
			ksort( $seen[ $row_id ], SORT_STRING );
			if ( array_keys( $seen[ $row_id ] ) !== $keys ) {
				throw self::stale();
			}
		}

		$certificates = implode( ' UNION ALL ', array_fill( 0, count( $row_ids ), 'SELECT %d AS row_id,%s AS verification_hash' ) );
		$certificate_args = array( $rows );
		foreach ( $row_ids as $row_id ) {
			$certificate_args[] = $row_id;
			$certificate_args[] = $materialized[ $row_id ]->verification_hash( $row_id, $source_hashes[ $row_id ], $searchable );
		}
		$certificate_args = array_merge( $certificate_args, array( $states ), self::owner_args( $state ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed identifiers, prepared certificate rows and captured owner only. Own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		$certified = $wpdb->query( $wpdb->prepare( "UPDATE %i f INNER JOIN ({$certificates}) v ON v.row_id=f.row_id INNER JOIN %i s ON s.table_id=f.table_id AND s.batch_id=f.batch_id AND s.generation=f.generation SET f.verification_hash=v.verification_hash WHERE {$owner}", $certificate_args ) );
		if ( false === $certified ) {
			throw QueryException::database();
		}
		if ( (int) $certified < 0 || (int) $certified > count( $row_ids ) ) {
			throw self::stale();
		}
		// MySQL reports changed rows, so a retry after the certificates committed
		// may legitimately report zero. Prove every expected certificate and the
		// exact owner under the lock instead of treating affected_rows as matches.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed identifiers, prepared certificate rows and captured owner only. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
		$confirmed = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i f INNER JOIN ({$certificates}) v ON v.row_id=f.row_id AND v.verification_hash=f.verification_hash INNER JOIN %i s ON s.table_id=f.table_id AND s.batch_id=f.batch_id AND s.generation=f.generation WHERE {$owner} FOR UPDATE", $certificate_args ) );
		if ( self::database_failed() ) {
			throw QueryException::database();
		}
		if ( count( $row_ids ) !== (int) $confirmed ) {
			throw self::stale();
		}
		return array(
			'cursor' => (int) end( $row_ids ),
			'rows'   => count( $row_ids ),
		);
	}

	/** @param array<string,mixed> $state Exact payload cardinality and integrity before publication. */
	public static function complete( array $state, int $expected_rows, Configuration $configuration ): void {
		global $wpdb;
		if ( $expected_rows !== (int) $state['formula_verify_rows'] || ! $configuration->has_formulas() || ! hash_equals( (string) $state['formula_graph_hash'], $configuration->graph_hash() ) ) {
			throw self::stale();
		}
		$rows   = Schema::formula_rows_table();
		$source = Schema::rows_table();
		$states = Schema::index_state_table();
		$index  = Schema::index_table();
		$owner  = self::OWNER_PREDICATE;
		$keys   = array_column( $configuration->columns(), 'key' );
		sort( $keys, SORT_STRING );
		// The integrity query below joins payloads to source rows. Count the
		// generation-owned payload relation independently so an extra orphan can
		// never disappear through that inner join and still publish.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed identifiers and captured owner only. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
		$payload_rows = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i f INNER JOIN %i s ON s.table_id=f.table_id AND s.batch_id=f.batch_id AND s.generation=f.generation WHERE {$owner} FOR UPDATE", $rows, $states, ...self::owner_args( $state ) ) );
		if ( self::database_failed() ) {
			throw QueryException::database();
		}
		if ( $expected_rows !== (int) $payload_rows ) {
			throw self::stale();
		}
		$key_placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- session or advisory-lock statement: it names no table and returns no stored rows, so there is nothing to escape or cache.
		$prior_group_len = $wpdb->get_var( 'SELECT @@SESSION.group_concat_max_len' );
		if ( self::database_failed() || ! is_numeric( $prior_group_len ) || (int) $prior_group_len < 1 ) {
			throw QueryException::database();
		}
		$target_group_len  = max( 8192, (int) $prior_group_len );
		$set_group_len_sql = $wpdb->prepare( 'SET SESSION group_concat_max_len=%d', $target_group_len );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared immediately above. Session or advisory-lock statement: it names no table and returns no stored rows, so there is nothing to escape or cache.
		if ( (int) $prior_group_len !== $target_group_len && false === $wpdb->query( $set_group_len_sql ) ) {
			throw QueryException::database();
		}
		$cell_hash_sql    = "LOWER(SHA2(CONCAT(i.col_key,0x00,CAST(i.value_state AS CHAR),0x00,COALESCE(CAST(i.num_val AS CHAR),''),0x00,i.str_val,0x00,i.search_val,0x00,i.error_code),256))";
		$typed_concat_sql = "GROUP_CONCAT({$cell_hash_sql} ORDER BY BINARY i.col_key SEPARATOR '')";
		// The typed-cell lookup is probed per payload row through the index
		// primary key (table_id, batch_id, col_key, row_id). Without the hint,
		// MariaDB 10.11 picks a block nested loop over EVERY candidate cell for
		// every derived payload row — a 100k-row completion measured at ~30
		// minutes of pure join comparison; the forced primary-key probe keeps
		// the same result at a bounded two lookups per row and key.
		//
		// The join is INNER, not LEFT, deliberately and provably: with LEFT,
		// the null-complemented ref access drives MariaDB into the BNL join
		// buffer anyway (a 100k completion measured at ~34 minutes of unpack
		// work), while INNER keeps pure eq_ref primary-key probes (same 100k
		// completion at seconds). A payload row missing every typed cell still
		// cannot publish: row_count is asserted against expected below, and a
		// dropped row shortens it exactly as LEFT's typed_count=0 would have
		// tripped invalid_rows — the proof is identical, the plan is not.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed identifiers, closed hash expressions, generated placeholders and prepared captured owner/keys/hash only.
		$sql = $wpdb->prepare( "SELECT COUNT(*) AS row_count,COALESCE(MAX(v.row_id),0) AS final_source_id,COALESCE(SUM(CASE WHEN v.graph_hash=%s AND v.payload_hash=v.actual_payload_hash AND v.typed_count=%d AND v.typed_hash_bytes=%d AND v.verification_hash=LOWER(SHA2(CONCAT(v.source_hash,0x00,v.graph_hash,0x00,v.payload_hash,0x00,v.typed_hash,0x00,CAST(v.row_id AS CHAR)),256)) THEN 0 ELSE 1 END),0) AS invalid_rows FROM (SELECT p.row_id,p.graph_hash,p.payload_hash,p.verification_hash,p.actual_payload_hash,p.source_hash,COUNT(i.col_key) AS typed_count,OCTET_LENGTH({$typed_concat_sql}) AS typed_hash_bytes,LOWER(SHA2({$typed_concat_sql},256)) AS typed_hash FROM (SELECT f.table_id,f.batch_id,f.row_id,f.graph_hash,f.payload_hash,f.verification_hash,LOWER(SHA2(f.payload_json,256)) AS actual_payload_hash,LOWER(SHA2(CAST(r.data AS BINARY),256)) AS source_hash FROM {$rows} f INNER JOIN {$states} s ON s.table_id=f.table_id AND s.batch_id=f.batch_id AND s.generation=f.generation INNER JOIN {$source} r ON r.table_id=f.table_id AND r.batch_id=f.batch_id AND r.id=f.row_id WHERE {$owner}) p INNER JOIN {$index} i FORCE INDEX (PRIMARY) ON i.table_id=p.table_id AND i.batch_id=p.batch_id AND i.row_id=p.row_id AND i.col_key IN ({$key_placeholders}) GROUP BY p.row_id,p.graph_hash,p.payload_hash,p.verification_hash,p.actual_payload_hash,p.source_hash) v FOR UPDATE", array_merge( array( $state['formula_graph_hash'], count( $keys ), 64 * count( $keys ) ), self::owner_args( $state ), $keys ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared immediately above. Own-table read: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; uncached by design: this engine writes the table through $wpdb directly, with no cache-invalidation seam, so a persistent object cache could serve a stale row.
		$actual                = $wpdb->get_row( $sql, ARRAY_A );
		$query_failed          = self::database_failed();
		$restore_group_len_sql = $wpdb->prepare( 'SET SESSION group_concat_max_len=%d', (int) $prior_group_len );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared immediately above. Session or advisory-lock statement: it names no table and returns no stored rows, so there is nothing to escape or cache.
		$restored = (int) $prior_group_len === $target_group_len || false !== $wpdb->query( $restore_group_len_sql );
		if ( ! $restored || $query_failed ) {
			throw QueryException::database();
		}
		if ( ! is_array( $actual ) || $expected_rows !== (int) $actual['row_count'] || (int) $state['formula_verify_cursor'] !== (int) $actual['final_source_id'] || 0 !== (int) $actual['invalid_rows'] ) {
			throw self::stale();
		}
	}

	/** Exact table ownership cleanup; optional storage may be mid-upgrade. */
	public static function delete_table( int $table_id ): void {
		global $wpdb;
		$table = Schema::formula_rows_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( '' !== $wpdb->last_error ) {
			throw QueryException::database();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Schema identifier and prepared table ID.
		$sql = $wpdb->prepare( "DELETE FROM {$table} WHERE table_id=%d", $table_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared immediately above. $sql was prepared above from fixed Schema identifiers and placeholders (no request data reaches the identifier); a statement run through query() (write, transaction or session control) has nothing to cache.
		if ( null !== $exists && false === $wpdb->query( $sql ) ) {
			throw QueryException::database();
		}
	}

	/** @param array<string,mixed> $state */
	private const OWNER_PREDICATE = "s.table_id=%d AND s.batch_id=%d AND s.generation=%s AND s.build_token=%s AND s.state='building' AND s.definition_hash=%s AND s.formula_graph_hash=%s AND s.formula_schema_hash=%s AND s.logical_columns=%d AND s.formula_verify_cursor=%d AND s.formula_verify_rows=%d";

	/** @param array<string,mixed> $state
	 * @return list<mixed>
	 */
	private static function owner_args( array $state ): array {
		return array( $state['table_id'], $state['batch_id'], $state['generation'], $state['build_token'], $state['definition_hash'], $state['formula_graph_hash'], $state['formula_schema_hash'], $state['logical_columns'], $state['formula_verify_cursor'], $state['formula_verify_rows'] );
	}

	private static function stale(): QueryException {
		return new QueryException( 'query_stale', __( 'The formula preparation changed or is incomplete. Rebuild the index.', '404ops-data-tables' ), 409 );
	}

	/** @phpstan-impure */
	private static function database_failed(): bool {
		global $wpdb;
		return '' !== $wpdb->last_error;
	}
}
