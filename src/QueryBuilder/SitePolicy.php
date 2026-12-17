<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * The WordPress edge of SchemaPolicy: this site's prefixes, its user tables
 * and the two site-owner filters.
 *
 * - `ops404_data_tables_query_builder_tables` (string[]): extra table names
 *   the builder may read. They must still be BASE TABLEs of the site's own
 *   database (the catalog reads only `DATABASE()`), and they still pass
 *   every refusal except "not this site's prefix" -- this plugin's store,
 *   the options table and secret-named tables stay out.
 * - `ops404_data_tables_query_builder_column_class` (string $class, string
 *   $table, string $column): mark a column MORE sensitive (`personal`,
 *   `secret`). A downgrade is ignored by SchemaPolicy.
 *
 * Built fresh on every call: the filters are the site owner's live answer,
 * and a changed answer is exactly what the privacy fingerprint exists to
 * notice.
 *
 * @since 3.19.0
 */
final class SitePolicy {

	public static function current(): SchemaPolicy {
		global $wpdb;

		/**
		 * Extra tables of THIS site's database the query builder may read.
		 *
		 * @since 3.19.0
		 * @param mixed $tables Full table names (a list of strings). Default empty.
		 */
		$explicit = apply_filters( 'ops404_data_tables_query_builder_tables', array() );

		return new SchemaPolicy(
			(string) $wpdb->prefix,
			(string) $wpdb->base_prefix,
			is_multisite(),
			(string) $wpdb->users,
			(string) $wpdb->usermeta,
			is_array( $explicit ) ? $explicit : array(),
			static function ( string $sensitivity, string $table, string $column ): string {
				/**
				 * Marks a column more sensitive for the query builder. Only an
				 * escalation (plain -> personal -> secret) takes effect.
				 *
				 * @since 3.19.0
				 * @param mixed  $sensitivity The current class: `plain`, `personal` or `secret`.
				 * @param string $table       Full table name.
				 * @param string $column      Column name.
				 */
				$asked = apply_filters( 'ops404_data_tables_query_builder_column_class', $sensitivity, $table, $column );

				return is_string( $asked ) ? $asked : $sensitivity;
			}
		);
	}
}
