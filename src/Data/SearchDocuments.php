<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Data;

use Ops404DataTables\Database\Schema;

/** Generation-scoped storage; callers hold the existing table write boundary. */
final class SearchDocuments {
	/** Byte budget for one batched document statement (server packet default is 16 MiB). */
	private const MAX_STATEMENT_BYTES = 4 * 1024 * 1024;

	public static function require_storage(): void {
		if ( ! Schema::search_documents_ready() ) {
			throw new QueryException( 'query_database_unsupported', esc_html__( 'The search document storage upgrade has not completed. The existing table tools remain available.', '404ops-data-tables' ), 503 );
		}
	}

	public static function clear( int $table_id, string $generation, string $token ): void {
		global $wpdb;
		$table = Schema::search_documents_table();
		$state = Schema::index_state_table();
		// A reentrant newer build must not lose its documents to this old cleanup.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifiers and prepared build identity. Own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		if ( false === $wpdb->query( $wpdb->prepare( "DELETE d FROM {$table} d INNER JOIN {$state} s ON s.table_id = d.table_id WHERE d.table_id = %d AND s.generation = %s AND s.build_token = %s AND s.state = 'building'", $table_id, $generation, $token ) ) ) {
			throw QueryException::database();
		}
	}

	public static function write( int $table_id, int $batch_id, string $generation, int $row_id, string $document ): void {
		global $wpdb;
		$table = Schema::search_documents_table();
		if ( $table_id < 1 || $row_id < 1 || $batch_id < 1 || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $generation ) || strlen( $document ) > SearchProjection::MAX_BYTES || ! mb_check_encoding( $document, 'UTF-8' ) ) {
			throw QueryValue::unsupported();
		}
		// Keep the SQL text ASCII so wpdb's table-name parser can handle a full-sized Unicode document.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own-table upsert with a bound identifier and values.
		if ( false === $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (table_id,batch_id,generation,row_id,search_text) VALUES (%d,%d,%s,%d,UNHEX(%s)) ON DUPLICATE KEY UPDATE search_text=VALUES(search_text)', $table, $table_id, $batch_id, $generation, $row_id, bin2hex( $document ) ) ) ) {
			throw QueryException::database();
		}
	}

	/**
	 * Batched write for one build tick: the same per-document validation and
	 * the same upsert as write(), but a byte-budget batch of documents per
	 * statement instead of one round trip per row. Documents remain bounded
	 * per statement (MAX_STATEMENT_BYTES), so a worst-case table degrades to
	 * write()'s per-row shape rather than an oversized packet.
	 * @param array<int,string> $documents row_id => document
	 */
	public static function write_all( int $table_id, int $batch_id, string $generation, array $documents ): void {
		global $wpdb;
		if ( array() === $documents ) {
			return;
		}
		if ( $table_id < 1 || $batch_id < 1 || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $generation ) ) {
			throw QueryValue::unsupported();
		}
		$table     = Schema::search_documents_table();
		$statement = array();
		$bytes     = 0;
		foreach ( $documents as $row_id => $document ) {
			// @phpstan-ignore-next-line function.alreadyNarrowedType (a caller answering a string-keyed map is real defence, same stance EditController takes on apply_filters())
			if ( ! is_int( $row_id ) || $row_id < 1 || ! is_string( $document ) || strlen( $document ) > SearchProjection::MAX_BYTES || ! mb_check_encoding( $document, 'UTF-8' ) ) {
				throw QueryValue::unsupported();
			}
			$statement[] = array( $table_id, $batch_id, $generation, $row_id, bin2hex( $document ) );
			$bytes      += 128 + 2 * strlen( $document );
			if ( $bytes >= self::MAX_STATEMENT_BYTES ) {
				self::write_batch( $table, $statement );
				$statement = array();
				$bytes     = 0;
			}
		}
		if ( array() !== $statement ) {
			self::write_batch( $table, $statement );
		}
	}

	/** @param list<array{int,int,string,int,string}> $rows */
	private static function write_batch( string $table, array $rows ): void {
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $rows ), '(%d,%d,%s,%d,UNHEX(%s))' ) );
		$args = array_merge( array( $table ), ...$rows );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Only the repeated placeholder list is interpolated.
		if ( false === $wpdb->query( $wpdb->prepare( "INSERT INTO %i (table_id,batch_id,generation,row_id,search_text) VALUES {$placeholders} ON DUPLICATE KEY UPDATE search_text=VALUES(search_text)", $args ) ) ) {
			throw QueryException::database();
		}
	}

	public static function count( int $table_id, int $batch_id, string $generation ): int {
		global $wpdb;
		$table = Schema::search_documents_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier; all data is prepared. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE table_id = %d AND batch_id = %d AND generation = %s FOR UPDATE", $table_id, $batch_id, $generation ) );
		if ( '' !== $wpdb->last_error || null === $count ) {
			throw QueryException::database();
		}
		return (int) $count;
	}
}
