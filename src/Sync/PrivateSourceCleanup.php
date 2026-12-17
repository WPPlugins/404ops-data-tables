<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Sync;

/** Free cleanup seam: removing an owned encrypted credential requires no Pro decryption code. */
final class PrivateSourceCleanup {
	public const PREFIX = 'ops404_data_tables_private_connection_';

	public static function deleted_table( int $id, string $source_ref ): bool {
		global $wpdb;
		if ( '' === $source_ref ) {
			return true;
		}
		$source = json_decode( $source_ref, true, 40 );
		if ( ! is_array( $source ) || ! is_string( $source['connection'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{48}$/D', $source['connection'] ) ) {
			return false;
		}
		$db      = $wpdb;
		$blog    = get_current_blog_id();
		$options = $wpdb->options;
		if ( ! is_string( $options ) || 1 !== preg_match( '/^[A-Za-z0-9_]+$/D', $options ) ) {
			return false;
		}
		$name  = self::PREFIX . $source['connection'];
		$where = $db->prepare( 'option_name = %s', $name );
		if ( ! is_string( $where ) ) {
			return false; }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared name with validated captured identifier; no option-cache ownership assumption.
		$row = $db->get_row( "SELECT option_id, option_value, autoload FROM `{$options}` WHERE {$where}", ARRAY_A );
		if ( $db !== $wpdb || $db->options !== $options || get_current_blog_id() !== $blog || '' !== $db->last_error ) {
			return false; }
		if ( null === $row ) {
			return true; }
		if ( ! is_string( $row['option_value'] ?? null ) || strlen( $row['option_value'] ) > 16384 || 'no' !== ( $row['autoload'] ?? null ) ) {
			return false; }
		$data = json_decode( $row['option_value'], true, 8 );
		if ( ! is_array( $data ) || 1 !== ( $data['version'] ?? null ) || ( $data['id'] ?? null ) !== $source['connection'] || ( $data['table'] ?? null ) !== $id ) {
			return false; }
		$exact = $db->prepare( "option_id = %d AND option_name = %s AND HEX(option_value) = %s AND autoload = 'no'", $row['option_id'], $name, strtoupper( bin2hex( $row['option_value'] ) ) );
		if ( ! is_string( $exact ) ) {
			return false; }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Deletes only the observed encrypted row belonging to the deleted table, not a concurrent replacement.
		$removed = $db->query( "DELETE FROM `{$options}` WHERE {$exact}" );
		if ( $db !== $wpdb || $db->options !== $options || get_current_blog_id() !== $blog || 1 !== $removed ) {
			return false; }
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		return true;
	}
}
