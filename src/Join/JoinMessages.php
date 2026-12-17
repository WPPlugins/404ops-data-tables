<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

defined( 'ABSPATH' ) || exit;

/**
 * The translated sentence for a JoinException -- built from its reason and
 * its bounded, value-free context only. Nothing here can echo a cell: the
 * context never holds one, and the row indexes it may name are capped.
 *
 * @since 3.14.0
 */
final class JoinMessages {

	/**
	 * Plain text (not HTML): escape at output.
	 */
	public static function text( JoinException $error ): string {
		$context = $error->context();
		$side    = self::side( isset( $context['side'] ) && is_string( $context['side'] ) ? $context['side'] : '' );

		switch ( $error->reason() ) {
			case JoinException::DUPLICATE_KEYS:
				$indexes = isset( $context['indexes'] ) && is_array( $context['indexes'] ) ? array_slice( array_map( 'intval', $context['indexes'] ), 0, JoinEngine::ERROR_INDEXES ) : array();
				return sprintf(
					/* translators: 1: number of right-hand rows whose key is shared with another row, 2: comma-separated row indexes. */
					__( 'The right-hand join key is not unique, so a row could match more than one row: %1$d right-hand row(s) share a key with another row (first offending row indexes: %2$s). Choose a right-hand key with one row per value, swap the tables so the table with repeated keys is on the left, or allow repeated right-hand keys (one-to-many). Nothing was built.', '404ops-data-tables' ),
					isset( $context['count'] ) ? (int) $context['count'] : 0,
					implode( ', ', $indexes )
				);
			case JoinException::RIGHT_TOO_LARGE:
				return sprintf(
					/* translators: %s: the limit that was passed, such as "100000 rows". */
					__( 'The right-hand table is too large to join in memory (limit: %s). Nothing was built.', '404ops-data-tables' ),
					isset( $context['limit'] ) ? (string) $context['limit'] : ''
				);
			case JoinException::TOO_MANY_ROWS:
				return sprintf(
					/* translators: %s: the maximum number of result rows. */
					__( 'The result would have more than %s rows, which is the limit for this join. Nothing was built and any previous result was kept.', '404ops-data-tables' ),
					number_format_i18n( isset( $context['max'] ) ? (int) $context['max'] : JoinEngine::MAX_OUTPUT_ROWS )
				);
			case JoinException::ROW_TOO_LARGE:
				return sprintf(
					/* translators: %s: the maximum stored size of one result row, in bytes. */
					__( 'A result row would be larger than %s bytes, which is more than a table can store and index. Choose fewer or shorter columns. Nothing was built.', '404ops-data-tables' ),
					number_format_i18n( isset( $context['max'] ) ? (int) $context['max'] : JoinEngine::MAX_ROW_BYTES )
				);
			case JoinException::TOO_MANY_COLUMNS:
				return sprintf(
					/* translators: %d: the maximum number of result columns. */
					__( 'A join table may have at most %d columns. Untick some columns.', '404ops-data-tables' ),
					isset( $context['max'] ) ? (int) $context['max'] : JoinSpec::MAX_COLUMNS
				);
			case JoinException::NO_COLUMNS:
				return __( 'Choose at least one column to include in the result.', '404ops-data-tables' );
			case JoinException::SELF_JOIN:
				return __( 'A table cannot be joined to itself. Choose two different tables.', '404ops-data-tables' );
			case JoinException::UNKNOWN_TABLE:
				/* translators: %s: "left-hand" or "right-hand". */
				return sprintf( __( 'The %s table no longer exists.', '404ops-data-tables' ), $side );
			case JoinException::INELIGIBLE:
				return sprintf(
					/* translators: 1: "left-hand" or "right-hand", 2: the reason. */
					__( 'The %1$s table cannot be joined: %2$s.', '404ops-data-tables' ),
					$side,
					self::ineligible_reason( isset( $context['why'] ) && is_string( $context['why'] ) ? $context['why'] : '' )
				);
			case JoinException::UNKNOWN_KEY:
				/* translators: %s: "left-hand" or "right-hand". */
				return sprintf( __( 'The %s join key is not a column of that table.', '404ops-data-tables' ), $side );
			case JoinException::KEY_HIDDEN:
				/* translators: %s: "left-hand" or "right-hand". */
				return sprintf( __( 'The %s join key column is hidden. A join key must be a visible column.', '404ops-data-tables' ), $side );
			case JoinException::KEY_TYPE:
				/* translators: %s: "left-hand" or "right-hand". */
				return sprintf( __( 'The %s join key must be a text or number column. Date, time, currency and other types cannot be join keys in this version.', '404ops-data-tables' ), $side );
			case JoinException::KEY_FAMILY_MISMATCH:
				return __( 'The two join keys must be the same kind of column: both text or both number.', '404ops-data-tables' );
			case JoinException::BAD_JOIN_TYPE:
				return __( 'The join type must be inner, left, right or full.', '404ops-data-tables' );
			case JoinException::TOO_MANY_KEYS:
				return sprintf(
					/* translators: %d: the maximum number of key pairs. */
					__( 'A join matches on at most %d key column pairs.', '404ops-data-tables' ),
					isset( $context['max'] ) ? (int) $context['max'] : JoinSpec::MAX_KEYS
				);
			case JoinException::VIRTUAL_UNAVAILABLE:
				return __( 'A virtual join is computed when it is viewed, which needs the 404ops Data Tables Pro add-on. Build a stored join instead. Nothing was built.', '404ops-data-tables' );
			case JoinException::VIRTUAL_NO_REBUILD:
				return __( 'This is a virtual join: it is computed from its source tables every time it is viewed, so there is nothing to rebuild.', '404ops-data-tables' );
			case JoinException::COLUMN_INVALID:
				return __( 'A column chosen for the result is not a visible column of its table.', '404ops-data-tables' );
			case JoinException::DATE_ORDER_MISMATCH:
				return __( 'The two tables read dates in a different order (day/month), so a date column cannot be copied into one result. Leave the date columns out or align the tables\' date order first.', '404ops-data-tables' );
			case JoinException::INPUT_CHANGED:
				return __( 'A source table changed while the join was being built (its rows, hidden rows or column visibility moved). Nothing was published; the previous result was kept. Build again.', '404ops-data-tables' );
			case JoinException::COLUMNS_CHANGED:
				return __( 'This join table\'s columns were changed after it was built (a column was added, removed or replaced), so it cannot be rebuilt in place. Build a new join instead.', '404ops-data-tables' );
			case JoinException::BROKEN:
				return __( 'This join\'s stored definition is missing or unreadable, so it cannot be rebuilt. Build a new join instead. Until then the table stays unavailable to visitors.', '404ops-data-tables' );
			case JoinException::NOT_A_JOIN:
				return __( 'That table is not a join table.', '404ops-data-tables' );
			case JoinException::SAVE_FAILED:
				return __( 'The join could not be saved. It was not published; try again.', '404ops-data-tables' );
			case JoinException::IMPORT_FAILED:
				return isset( $context['message'] ) && is_string( $context['message'] ) && '' !== $context['message'] ? wp_strip_all_tags( $context['message'] ) : __( 'The join could not be written. Nothing was published.', '404ops-data-tables' );
			default:
				return __( 'The join definition is not valid. Nothing was built.', '404ops-data-tables' );
		}
	}

	private static function side( string $side ): string {
		return JoinSpec::SIDE_LEFT === $side ? __( 'left-hand', '404ops-data-tables' ) : __( 'right-hand', '404ops-data-tables' );
	}

	private static function ineligible_reason( string $why ): string {
		switch ( $why ) {
			case 'join':
				return __( 'it is itself a join table (joins cannot be chained)', '404ops-data-tables' );
			case 'virtual':
				return __( 'it is a virtual join, which has no stored rows to read', '404ops-data-tables' );
			case 'unavailable':
				return __( 'it is a join that is unavailable to visitors right now (rebuild it first)', '404ops-data-tables' );
			case 'chain_depth':
				return sprintf(
					/* translators: %d: the maximum number of nested joins. */
					__( 'joins can be nested at most %d deep', '404ops-data-tables' ),
					JoinGuard::MAX_CHAIN_DEPTH
				);
			case 'woo_order':
				return __( 'WooCommerce orders are private customer data', '404ops-data-tables' );
			case 'woo_customer':
				return __( 'WooCommerce customers are private customer data', '404ops-data-tables' );
			case 'private_json':
				return __( 'private API tables are never copied', '404ops-data-tables' );
			case 'form_entries':
				return __( 'form entries are never copied', '404ops-data-tables' );
			case 'site_query':
				return __( 'site database queries are never copied into a join', '404ops-data-tables' );
			case 'template':
				return __( 'templates are not data', '404ops-data-tables' );
			case 'live':
				return __( 'live database tables hold no stored rows to copy', '404ops-data-tables' );
			case 'managed':
				return __( 'it is under a separately published view', '404ops-data-tables' );
			case 'empty':
				return __( 'it has no rows yet', '404ops-data-tables' );
			default:
				return __( 'it is not eligible', '404ops-data-tables' );
		}
	}
}
