<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

defined( 'ABSPATH' ) || exit;

/**
 * A refused or failed join build.
 *
 * The exception carries a MACHINE reason plus a small, BOUNDED context (counts,
 * a handful of row indexes, a column-family name) and never a cell value: a
 * join reads cells from two tables and an error that echoed one would turn a
 * failed build into a disclosure channel. `getMessage()` is a plain English
 * rendering for logs and unit tests (the join engine is pure PHP and cannot
 * call gettext); the admin UI shows `Join\JoinMessages::text()`'s translated
 * sentence built from the same reason and context.
 *
 * Every reason a build can fail is a NAMED reason, and every failure leaves
 * the prior accepted batch (and the table beside it) untouched -- the table
 * either publishes a complete, verified result or does not change.
 *
 * @since 3.14.0
 */
final class JoinException extends \RuntimeException {

	public const SPEC_INVALID        = 'spec_invalid';
	public const UNKNOWN_TABLE       = 'unknown_table';
	public const SELF_JOIN           = 'self_join';
	public const INELIGIBLE          = 'ineligible';
	public const UNKNOWN_KEY         = 'unknown_key';
	public const KEY_HIDDEN          = 'key_hidden';
	public const KEY_TYPE            = 'key_type';
	public const KEY_FAMILY_MISMATCH = 'key_family_mismatch';
	public const BAD_JOIN_TYPE       = 'bad_join_type';
	public const NO_COLUMNS          = 'no_columns';
	public const TOO_MANY_COLUMNS    = 'too_many_columns';
	public const COLUMN_INVALID      = 'column_invalid';
	public const DATE_ORDER_MISMATCH = 'date_order_mismatch';
	public const DUPLICATE_KEYS      = 'duplicate_keys';
	public const RIGHT_TOO_LARGE     = 'right_too_large';
	public const TOO_MANY_ROWS       = 'too_many_rows';
	public const ROW_TOO_LARGE       = 'row_too_large';
	public const INPUT_CHANGED       = 'input_changed';
	public const COLUMNS_CHANGED     = 'columns_changed';
	public const BROKEN              = 'broken';
	public const NOT_A_JOIN          = 'not_a_join';
	public const IMPORT_FAILED       = 'import_failed';
	public const SAVE_FAILED         = 'save_failed';
	public const TOO_MANY_KEYS       = 'too_many_keys';
	public const VIRTUAL_UNAVAILABLE = 'virtual_unavailable';
	public const VIRTUAL_NO_REBUILD  = 'virtual_no_rebuild';

	/** @var string */
	private string $reason;

	/** @var array<string,mixed> */
	private array $context;

	/**
	 * @param array<string,mixed> $context Bounded, value-free detail.
	 */
	public function __construct( string $reason, array $context = array() ) {
		$this->reason  = $reason;
		$this->context = $context;

		parent::__construct( self::english( $reason, $context ) );
	}

	public function reason(): string {
		return $this->reason;
	}

	/** @return array<string,mixed> */
	public function context(): array {
		return $this->context;
	}

	/**
	 * @param array<string,mixed> $context
	 */
	private static function english( string $reason, array $context ): string {
		$side = isset( $context['side'] ) && is_string( $context['side'] ) ? $context['side'] : '';

		switch ( $reason ) {
			case self::DUPLICATE_KEYS:
				$indexes = isset( $context['indexes'] ) && is_array( $context['indexes'] ) ? array_slice( array_map( 'intval', $context['indexes'] ), 0, 5 ) : array();
				return sprintf(
					'The right-hand key is not unique: %d row(s) share a key with another row (first offending row indexes: %s).',
					isset( $context['count'] ) ? (int) $context['count'] : 0,
					implode( ', ', $indexes )
				);
			case self::RIGHT_TOO_LARGE:
				return sprintf( 'The right-hand table is too large to join in memory (%s limit).', isset( $context['limit'] ) ? (string) $context['limit'] : '' );
			case self::TOO_MANY_ROWS:
				return sprintf( 'The result would exceed %d rows.', isset( $context['max'] ) ? (int) $context['max'] : 0 );
			case self::ROW_TOO_LARGE:
				return sprintf( 'A result row would exceed %d bytes.', isset( $context['max'] ) ? (int) $context['max'] : 0 );
			case self::TOO_MANY_COLUMNS:
				return sprintf( 'A join may have at most %d result columns.', isset( $context['max'] ) ? (int) $context['max'] : 0 );
			case self::KEY_TYPE:
				return sprintf( 'The %s join key must be a text or number column.', $side );
			case self::INELIGIBLE:
				return sprintf( 'The %s table cannot be joined (%s).', $side, isset( $context['why'] ) ? (string) $context['why'] : '' );
			case self::SPEC_INVALID:
				return 'The join definition is not valid' . ( isset( $context['detail'] ) ? ' (' . (string) $context['detail'] . ')' : '' ) . '.';
			default:
				return 'Join refused: ' . $reason . ( '' !== $side ? ' (' . $side . ')' : '' ) . '.';
		}
	}
}
