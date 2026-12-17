<?php
/** @package Ops404DataTables */
namespace Ops404DataTables\Data;

use Ops404DataTables\Database\Schema;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnType;

/** Fixed-width, complete typed groups, published only with their owning generation. */
final class FacetSummaries {
	public const VERSION = 1;

	/** Unknown/older servers keep the existing exact non-window path. */
	public static function supports_version( string $version ): bool {
		if ( false !== stripos( $version, 'MariaDB' ) ) {
			return 1 === preg_match( '/(?:^|5\.5\.5-)([0-9]+\.[0-9]+\.[0-9]+)-MariaDB/i', $version, $parts ) && version_compare( $parts[1], '10.2.0', '>=' );
		}
		return 1 === preg_match( '/^([0-9]+\.[0-9]+\.[0-9]+)(?:[-+].*)?$/D', $version, $parts ) && version_compare( $parts[1], '8.0.0', '>=' );
	}

	public static function supported(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- session or advisory-lock statement: it names no table and returns no stored rows, so there is nothing to escape or cache.
		$version = $wpdb->get_var( 'SELECT VERSION()' );
		self::check();
		return is_string( $version ) && self::supports_version( $version );
	}

	public static function require_storage(): void {
		if ( ! Schema::facet_summaries_ready() ) {
			throw new QueryException( 'query_database_unsupported', esc_html__( 'The facet summary storage upgrade has not completed. Existing table tools remain available.', '404ops-data-tables' ), 503 );
		}
	}

	/** @param array<string,mixed> $state */
	private static function owner( array $state ): string {
		global $wpdb;
		return $wpdb->prepare( "s.table_id = %d AND s.batch_id = %d AND s.generation = %s AND s.build_token = %s AND s.state = 'building' AND s.definition_hash = %s AND s.formula_graph_hash = %s AND s.formula_schema_hash = %s AND s.logical_columns = %d AND s.formula_verify_cursor = %d AND s.formula_verify_rows = %d AND s.projection_hash = %s AND s.projection_columns_json = %s AND s.cursor_id = %d AND s.rows_done = %d AND s.facet_cursor = %d AND s.facet_version = %d", $state['table_id'], $state['batch_id'], $state['generation'], $state['build_token'], $state['definition_hash'], $state['formula_graph_hash'], $state['formula_schema_hash'], $state['logical_columns'], $state['formula_verify_cursor'], $state['formula_verify_rows'], $state['projection_hash'], $state['projection_columns_json'], $state['cursor_id'], $state['rows_done'], $state['facet_cursor'], $state['facet_version'] );
	}

	/**
	 * Clear only this table while the captured new build still owns publication.
	 * @param array<string,mixed> $state
	 */
	public static function clear( array $state ): void {
		$sets   = Schema::facet_sets_table();
		$groups = Schema::facet_groups_table();
		$states = Schema::index_state_table();
		$owner  = self::owner( $state );
		self::write( "DELETE g FROM {$groups} g INNER JOIN {$sets} f ON f.id = g.set_id INNER JOIN {$states} s ON s.table_id = f.table_id WHERE {$owner}" );
		self::write( "DELETE f FROM {$sets} f INNER JOIN {$states} s ON s.table_id = f.table_id WHERE {$owner}" );
	}

	/**
	 * @param array<string,mixed> $state
	 * @return array{groups:int,build_ms:int}
	 */
	public static function build( array $state, ColumnDef $column ): array {
		global $wpdb;
		self::require_storage();
		$started = microtime( true );
		$sets    = Schema::facet_sets_table();
		$groups  = Schema::facet_groups_table();
		$states  = Schema::index_state_table();
		$index   = Schema::index_table();
		$owner   = self::owner( $state );
		// Allocation itself is anchored: reentrant callbacks cannot create a set for an obsolete owner.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Schema identifiers, closed typed expressions and prepared captured owner/data only.
		self::write( $wpdb->prepare( "INSERT INTO {$sets} (table_id,batch_id,generation,col_key) SELECT s.table_id,s.batch_id,s.generation,%s FROM {$states} s WHERE {$owner} ON DUPLICATE KEY UPDATE id=id", $column->key() ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifiers, closed typed expressions and prepared captured owner/data only. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
		$set = $wpdb->get_row( $wpdb->prepare( "SELECT f.* FROM {$sets} f INNER JOIN {$states} s ON s.table_id=f.table_id AND s.batch_id=f.batch_id AND s.generation=f.generation WHERE {$owner} AND f.col_key=%s FOR UPDATE", $column->key() ), ARRAY_A );
		self::check();
		if ( ! is_array( $set ) ) {
			throw self::stale();
		}
		$id = (int) $set['id'];
		if ( 1 === (int) $set['ready'] ) {
			self::verify_set( $id, (int) $state['total_rows'], (int) $set['group_count'] );
			return array(
				'groups'   => (int) $set['group_count'],
				'build_ms' => (int) $set['build_ms'],
			);
		}
		// An interrupted INSERT or marker write is replaced, never added twice.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Schema identifiers, closed typed expressions and prepared captured owner/data only.
		self::write( $wpdb->prepare( "DELETE g FROM {$groups} g INNER JOIN {$sets} f ON f.id=g.set_id INNER JOIN {$states} s ON s.table_id=f.table_id AND s.batch_id=f.batch_id AND s.generation=f.generation WHERE f.id=%d AND {$owner}", $id ) );
		$numeric = ColumnType::is_numeric( $column->type() );
		$field   = $numeric ? 'i.num_val' : 'i.str_val';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Schema identifiers, closed typed expressions and prepared captured owner/data only.
		$grouped = $wpdb->prepare( "SELECT i.value_state,{$field} AS value_key,i.error_code,COUNT(*) AS matches,MIN(i.row_id) AS representative_id FROM {$index} i WHERE i.table_id=%d AND i.batch_id=%d AND i.col_key=%s GROUP BY i.value_state,{$field},i.error_code", $state['table_id'], $state['batch_id'], $column->key() );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Schema identifiers, closed typed expressions and prepared captured owner/data only.
		$sql = $wpdb->prepare( "INSERT INTO {$groups} (set_id,ordinal,representative_row_id,matches) SELECT %d,ROW_NUMBER() OVER (ORDER BY v.value_state ASC,v.value_key ASC,v.error_code ASC),v.representative_id,v.matches FROM ({$grouped}) v INNER JOIN {$states} s ON s.table_id=%d WHERE {$owner}", $id, $state['table_id'] );
		QueryTextOrder::run( $numeric ? 0 : (int) $state['max_text_bytes'], static fn() => self::write( $sql ) );
		$count   = self::verify_set( $id, (int) $state['total_rows'] );
		$elapsed = (int) ceil( ( microtime( true ) - $started ) * 1000 );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Schema identifiers, closed typed expressions and prepared captured owner/data only.
		$updated = self::write( $wpdb->prepare( "UPDATE {$sets} f INNER JOIN {$states} s ON s.table_id=f.table_id AND s.batch_id=f.batch_id AND s.generation=f.generation SET f.ready=1,f.group_count=%d,f.total_rows=%d,f.build_ms=%d WHERE f.id=%d AND {$owner}", $count, $state['total_rows'], $elapsed, $id ) );
		if ( 1 !== $updated ) {
			throw self::stale();
		}
		return array(
			'groups'   => $count,
			'build_ms' => $elapsed,
		);
	}

	private static function verify_set( int $id, int $rows, ?int $expected = null ): int {
		global $wpdb;
		$groups = Schema::facet_groups_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifiers, closed typed expressions and prepared captured owner/data only. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
		$value = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS groups_count,COALESCE(SUM(matches),0) AS rows_count,COALESCE(MIN(ordinal),0) AS first_ordinal,COALESCE(MAX(ordinal),0) AS last_ordinal,COALESCE(MIN(matches),1) AS minimum_matches FROM {$groups} WHERE set_id=%d FOR UPDATE", $id ), ARRAY_A );
		self::check();
		if ( ! is_array( $value ) || (int) $value['rows_count'] !== $rows || (int) $value['last_ordinal'] !== (int) $value['groups_count'] || ( 0 < (int) $value['groups_count'] ? 1 : 0 ) !== (int) $value['first_ordinal'] || 1 > (int) $value['minimum_matches'] || ( null !== $expected && $expected !== (int) $value['groups_count'] ) ) {
			throw self::stale();
		}
		return (int) $value['groups_count'];
	}

	/**
	 * @param array<string,mixed> $state
	 * @param list<ColumnDef> $columns
	 */
	public static function complete( array $state, array $columns ): void {
		global $wpdb;
		$sets = Schema::facet_sets_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifiers, closed typed expressions and prepared captured owner/data only. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
		$values = $wpdb->get_results( $wpdb->prepare( "SELECT col_key,ready,total_rows FROM {$sets} WHERE table_id=%d AND batch_id=%d AND generation=%s ORDER BY col_key FOR UPDATE", $state['table_id'], $state['batch_id'], $state['generation'] ), ARRAY_A );
		self::check();
		$keys = array_map( static fn( ColumnDef $column ): string => $column->key(), $columns );
		sort( $keys, SORT_STRING );
		$actual = is_array( $values ) ? array_column( $values, 'col_key' ) : array();
		sort( $actual, SORT_STRING );
		if ( ! is_array( $values ) || $actual !== $keys ) {
			throw self::stale();
		}
		foreach ( $values as $value ) {
			if ( 1 !== (int) $value['ready'] || (int) $state['total_rows'] !== (int) $value['total_rows'] ) {
				throw self::stale();
			}
		}
	}

	/** Exact deletion ownership is the table ID; no unrelated sets or generations are enumerated. */
	public static function delete_table( int $table_id ): void {
		global $wpdb;
		$sets   = Schema::facet_sets_table();
		$groups = Schema::facet_groups_table();
		// A partly completed additive upgrade must not make ordinary deletion
		// depend on optional storage being complete or correctly indexed.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
		$sets_exist = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $sets ) ) );
		self::check();
		if ( null === $sets_exist ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
		$groups_exist = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $groups ) ) );
		self::check();
		if ( null !== $groups_exist ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Schema identifiers and prepared table ID only.
			self::write( $wpdb->prepare( "DELETE g FROM {$groups} g INNER JOIN {$sets} f ON f.id=g.set_id WHERE f.table_id=%d", $table_id ) );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Schema identifiers, closed typed expressions and prepared captured owner/data only.
		self::write( $wpdb->prepare( "DELETE FROM {$sets} WHERE table_id=%d", $table_id ) );
	}

	/** Prepared SQL or closed Schema/owner fragments only. */
	private static function write( string $sql ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Constructed exclusively from Schema identifiers and prepared data in this class. $sql was prepared above from fixed Schema identifiers and placeholders (no request data reaches the identifier); a statement run through query() (write, transaction or session control) has nothing to cache.
		$result = $wpdb->query( $sql );
		if ( false === $result ) {
			throw QueryException::database();
		}
		return (int) $result;
	}

	private static function check(): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			throw QueryException::database();
		}
	}

	private static function stale(): QueryException {
		return new QueryException( 'query_stale', __( 'The facet preparation changed or is incomplete. Rebuild the index.', '404ops-data-tables' ), 409 );
	}
}
