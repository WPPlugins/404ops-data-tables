<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Plain-text, translated messages for every QueryBuilderException reason.
 * Context values are identifiers that already passed the identifier check,
 * integers and enums; the result is PLAIN TEXT that callers escape at output
 * (REST JSON, esc_html()).
 *
 * @since 3.19.0
 */
final class QueryMessages {

	public static function text( QueryBuilderException $error ): string {
		$context = $error->context();
		$table   = (string) ( $context['table'] ?? '' );
		$column  = (string) ( $context['column'] ?? '' );
		$max     = (int) ( $context['max'] ?? 0 );

		switch ( $error->reason() ) {
			case QueryBuilderException::DEFINITION_TOO_BIG:
			case QueryBuilderException::SHAPE:
				return __( 'The query definition is not valid. Reload the builder and try again.', '404ops-data-tables' );
			case QueryBuilderException::TOO_MANY_TABLES:
				/* translators: %d: the maximum number of tables. */
				return sprintf( __( 'A query can read at most %d tables.', '404ops-data-tables' ), $max );
			case QueryBuilderException::NO_COLUMNS:
				return __( 'Choose at least one column.', '404ops-data-tables' );
			case QueryBuilderException::TOO_MANY_COLUMNS:
				/* translators: %d: the maximum number of columns. */
				return sprintf( __( 'A query can return at most %d columns.', '404ops-data-tables' ), $max );
			case QueryBuilderException::CARTESIAN:
				/* translators: %s: table name. */
				return sprintf( __( '"%s" has no join condition. Every added table must be joined on a column of an earlier table; a join without one would pair every row with every row.', '404ops-data-tables' ), $table );
			case QueryBuilderException::BAD_JOIN_TYPE:
				return __( 'Joins are inner or left.', '404ops-data-tables' );
			case QueryBuilderException::BAD_JOIN_KEYS:
				/* translators: %d: the maximum number of key pairs. */
				return sprintf( __( 'A join matches on at most %d column pairs, all on the same earlier table.', '404ops-data-tables' ), $max );
			case QueryBuilderException::BAD_AGGREGATE:
				return __( 'A column uses a summary the builder does not offer (count, count distinct, sum, average, minimum, maximum).', '404ops-data-tables' );
			case QueryBuilderException::BAD_GROUP:
				/* translators: %d: the maximum number of group-by columns. */
				return sprintf( __( 'Group by at most %d columns.', '404ops-data-tables' ), $max );
			case QueryBuilderException::HAVING_NOT_AGGREGATE:
				/* translators: %s: column name. */
				return sprintf( __( 'A summary filter can only test a summarised column; "%s" is not summarised.', '404ops-data-tables' ), $column );
			case QueryBuilderException::UNGROUPED_COLUMN:
				/* translators: %s: column name. */
				return sprintf( __( '"%s" is neither summarised nor grouped. Once a query summarises, every other selected or sorted column must be in the group-by list.', '404ops-data-tables' ), $column );
			case QueryBuilderException::BAD_SUBQUERY:
				return sprintf(
					/* translators: 1: the maximum number of subqueries, 2: the maximum number of conditions in one. */
					__( 'A query may use at most %1$d subquery filters, each reading one table with at most %2$d conditions and no subquery inside it.', '404ops-data-tables' ),
					$max,
					(int) ( $context['conditions'] ?? 0 )
				);
			case QueryBuilderException::BAD_REFERENCE:
				return __( 'A column refers to a table that is not in the query (a join can only use tables added before it).', '404ops-data-tables' );
			case QueryBuilderException::BAD_OPERATOR:
				return __( 'A filter uses a comparison the builder does not offer.', '404ops-data-tables' );
			case QueryBuilderException::TOO_MANY_FILTERS:
				/* translators: 1: the maximum number of filter groups, 2: the maximum number of conditions per group. */
				return sprintf( __( 'Filters are limited to %1$d groups of %2$d conditions.', '404ops-data-tables' ), (int) ( $context['groups'] ?? 0 ), (int) ( $context['conditions'] ?? 0 ) );
			case QueryBuilderException::BAD_VALUE:
				/* translators: %d: the maximum length or count. */
				return sprintf( __( 'A filter value is missing or too long (at most %d).', '404ops-data-tables' ), $max );
			case QueryBuilderException::BAD_ORDER:
				/* translators: %d: the maximum number of sort columns. */
				return sprintf( __( 'Sort by at most %d columns, ascending or descending.', '404ops-data-tables' ), $max );
			case QueryBuilderException::BAD_LIMIT:
				/* translators: %d: the maximum number of rows. */
				return sprintf( __( 'The row limit must be between 1 and %d.', '404ops-data-tables' ), $max );
			case QueryBuilderException::BAD_IDENTIFIER:
				return __( 'A table or column name is not valid. Choose tables and columns from the lists.', '404ops-data-tables' );
			case QueryBuilderException::TABLE_REFUSED:
				/* translators: 1: table name, 2: the reason it cannot be read. */
				return sprintf( __( '"%1$s" cannot be queried: %2$s.', '404ops-data-tables' ), $table, self::refusal( (string) ( $context['reason'] ?? '' ) ) );
			case QueryBuilderException::TABLE_UNKNOWN:
				/* translators: %s: table name. */
				return sprintf( __( '"%s" is not a table of this site\'s database.', '404ops-data-tables' ), $table );
			case QueryBuilderException::COLUMN_UNKNOWN:
				/* translators: 1: column name, 2: table name. */
				return sprintf( __( '"%1$s" is not a column of "%2$s". The table may have changed; reload the builder.', '404ops-data-tables' ), $column, $table );
			case QueryBuilderException::COLUMN_SECRET:
				/* translators: 1: column name, 2: table name. */
				return sprintf( __( '"%1$s" in "%2$s" holds secrets (passwords, keys or tokens) and can never be read, filtered, sorted or joined on.', '404ops-data-tables' ), $column, $table );
			case QueryBuilderException::OPERATOR_TYPE:
				/* translators: %s: column name. */
				return sprintf( __( 'That comparison is not available for "%s". Choose one from its list.', '404ops-data-tables' ), $column );
			case QueryBuilderException::VALUE_TYPE:
				return sprintf(
					/* translators: 1: column name, 2: the expected value format. */
					__( 'The value for "%1$s" must be %2$s.', '404ops-data-tables' ),
					$column,
					self::format( (string) ( $context['family'] ?? '' ) )
				);
			case QueryBuilderException::AGGREGATE_TYPE:
				/* translators: %s: column name. */
				return sprintf( __( 'Sum and average need a number column; "%s" is not one.', '404ops-data-tables' ), $column );
			case QueryBuilderException::SUBQUERY_TYPE:
				/* translators: 1: column name, 2: table name. */
				return sprintf( __( '"%1$s" cannot be compared with the subquery column of "%2$s": they hold different kinds of values.', '404ops-data-tables' ), $column, $table );
			case QueryBuilderException::NOT_READ_ONLY:
				return __( 'The query could not be proven read-only, so it was not run.', '404ops-data-tables' );
			case QueryBuilderException::TIMEOUT:
				/* translators: %d: seconds. */
				return sprintf( __( 'The query took longer than %d seconds and was stopped. Add a filter, join on indexed keys or lower the row limit.', '404ops-data-tables' ), (int) ( $context['seconds'] ?? 0 ) );
			case QueryBuilderException::DATABASE:
				return __( 'The database refused the query. A table or column may have changed; reload the builder and try again.', '404ops-data-tables' );
			case QueryBuilderException::PERMISSION:
				return __( 'You do not have permission to query the site database.', '404ops-data-tables' );
			case QueryBuilderException::NOT_QUERY_TABLE:
				return __( 'That table was not built with the query builder.', '404ops-data-tables' );
			case QueryBuilderException::BROKEN_SOURCE:
				return __( 'This table\'s saved query is missing or unreadable. Build it again in the query builder.', '404ops-data-tables' );
			case QueryBuilderException::COLUMNS_CHANGED:
				/* translators: 1: the number of columns the table has, 2: the number of columns the query returns. */
				return sprintf( __( 'This table has %1$d columns and the query now returns %2$d. Save it as a new table instead; existing data was retained.', '404ops-data-tables' ), (int) ( $context['table_columns'] ?? 0 ), (int) ( $context['query_columns'] ?? 0 ) );
			case QueryBuilderException::LIVE_UNAVAILABLE:
				return __( 'Serving a query live needs the 404ops Data Tables Pro add-on. The table was not changed.', '404ops-data-tables' );
			case QueryBuilderException::BAD_LIVE:
				return __( 'The live setting is not valid. Choose a cache time from the list.', '404ops-data-tables' );
			case QueryBuilderException::IMPORT_FAILED:
				$message = (string) ( $context['message'] ?? '' );

				return '' !== $message ? wp_strip_all_tags( $message ) : __( 'The rows could not be written. Existing data was retained.', '404ops-data-tables' );
			default:
				return __( 'The query could not be run.', '404ops-data-tables' );
		}
	}

	/**
	 * Why a table is not on the allow-list, as a clause.
	 */
	public static function refusal( string $reason ): string {
		switch ( $reason ) {
			case 'plugin_store':
				return __( 'it is this plugin\'s own storage, whose hidden and private rows must not be read around', '404ops-data-tables' );
			case 'options':
				return __( 'site options hold API keys and credentials', '404ops-data-tables' );
			case 'secret_table':
				return __( 'its name says it stores sessions, tokens, keys or passwords', '404ops-data-tables' );
			case 'network':
				return __( 'it belongs to the whole network, not this site', '404ops-data-tables' );
			case 'other_site':
				return __( 'it belongs to another site of this network', '404ops-data-tables' );
			case 'identifier':
				return __( 'its name is not a plain table name', '404ops-data-tables' );
			default:
				return __( 'it is not one of this site\'s tables', '404ops-data-tables' );
		}
	}

	private static function format( string $family ): string {
		switch ( $family ) {
			case 'integer':
				return __( 'a whole number', '404ops-data-tables' );
			case 'decimal':
				return __( 'a number', '404ops-data-tables' );
			case 'date':
				return __( 'a date as YYYY-MM-DD (optionally with HH:MM:SS)', '404ops-data-tables' );
			case 'time':
				return __( 'a time as HH:MM or HH:MM:SS', '404ops-data-tables' );
			default:
				return __( 'text', '404ops-data-tables' );
		}
	}
}
