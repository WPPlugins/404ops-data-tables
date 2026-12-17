<?php
/** @package Ops404DataTables */
namespace Ops404DataTables\Data;

/** Full TEXT order/group semantics without leaking session options to callers. */
final class QueryTextOrder {
	/**
	 * @template T
	 * @param callable():T $operation
	 * @return T
	 */
	public static function run( int $required, callable $operation ) {
		global $wpdb;
		if ( $required <= 0 ) {
			return $operation();
		}
		if ( $required > QueryValue::MAX_TEXT_BYTES ) {
			throw QueryException::database();
		}
		// max_sort_length bounds the collation sort key, not the UTF-8
		// payload. utf8mb4_bin can use three weight bytes per character,
		// including ASCII characters stored in one byte. Reserve four bytes
		// per possible character plus a terminator, rounded to its 8-byte
		// setting granularity. This also covers MariaDB's bounded filesort.
		$required      = (int) ( ceil( ( $required * 4 + 8 ) / 8 ) * 8 );
		$db            = $wpdb;
		$connection    = $db->__get( 'dbh' );
		$connection_id = $connection instanceof \mysqli ? $connection->thread_id : 0;
		$before        = $db->get_var( 'SELECT @@session.max_sort_length' );
		if ( ! is_string( $before ) || ! ctype_digit( $before ) ) {
			throw QueryException::database();
		}
		if ( (int) $before >= $required ) {
			return $operation();
		}
		try {
			if ( false === $db->query( $db->prepare( 'SET SESSION max_sort_length = %d', (int) ( ceil( $required / 8 ) * 8 ) ) ) || (int) $db->get_var( 'SELECT @@session.max_sort_length' ) < $required ) {
				throw QueryException::database();
			}
			return $operation();
		} finally {
			if ( $wpdb !== $db || $db->__get( 'dbh' ) !== $connection || ! $connection instanceof \mysqli || $connection->thread_id !== $connection_id || false === $db->query( $db->prepare( 'SET SESSION max_sort_length = %d', (int) $before ) ) || $before !== $db->get_var( 'SELECT @@session.max_sort_length' ) ) {
				throw QueryException::database();
			}
		}
	}
}
