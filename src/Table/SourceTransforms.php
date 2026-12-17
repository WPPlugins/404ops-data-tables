<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * A table's SOURCE-SIDE TRANSFORMATIONS (dt#29, origin #22 P11): the
 * admin-defined, deterministic steps every import and refresh runs over each
 * source row BEFORE it lands, so a source that keeps arriving dirty (stray
 * spaces, shouting capitals, "1.234,56" amounts, "03/04/2026" dates, a
 * "Last, First" column that should be two) is cleaned the same way every
 * time without anyone re-editing the table after each refresh.
 *
 * THE STEPS ARE DATA, NEVER CODE. There is no user regex, no expression
 * language and no callback: each step is one of a closed set of operations
 * (`OPS`) with literal, bounded parameters, applied left to right over the
 * row's cells by plain string functions. A step can never execute anything
 * and can never backtrack catastrophically -- `find` is matched literally
 * (`str_replace` / `str_ireplace`), the number and date normalisers use
 * fixed, anchored patterns written here, and every text parameter is
 * bounded (`MAX_TEXT`, `MAX_SEPARATOR`). A step costs O(cell length).
 *
 * DETERMINISTIC: the same row through the same steps always lands the same
 * cells -- no clock, no locale, no randomness. Unparseable input is LEFT
 * UNCHANGED, never blanked: a "number" step that meets "n/a" keeps "n/a",
 * so a step can never destroy a value it does not understand.
 *
 * STRUCTURE-PRESERVING: steps read and write the table's EXISTING columns
 * by key (split writes its remainder INTO another existing column; join
 * reads another existing column), so a transformed row is exactly as wide
 * as the table -- the mapped and positional refresh paths' width checks
 * keep meaning the same thing.
 *
 * STORED IN TABLE SETTINGS (`source_transforms`), written only through
 * `TableRepository::update_source_pipeline()` -- like the hidden-row set an
 * ordinary editor save can neither erase nor forge it. Reads re-normalize:
 * a malformed stored step is dropped. Saves are validated as a whole by
 * `sanitize()`, which REFUSES (named codes) rather than silently trimming,
 * so an admin is never told a step is saved that is not.
 *
 * Pure PHP, no WordPress dependency -- unit tested as a bare TestCase like
 * the rest of this namespace. Error codes are turned into sentences by the
 * WordPress tier (`Admin\SourceRulesTab`).
 *
 * @since 3.28.0
 */
final class SourceTransforms {

	/** The table-settings key the steps are stored under. */
	public const SETTING = 'source_transforms';

	/** Steps per table. */
	public const MAX_STEPS = 20;

	/** Longest find / replace / fill text, in characters. */
	public const MAX_TEXT = 200;

	/** Longest split / join separator, in characters. */
	public const MAX_SEPARATOR = 20;

	public const OP_TRIM    = 'trim';
	public const OP_CASE    = 'case';
	public const OP_REPLACE = 'replace';
	public const OP_NUMBER  = 'number';
	public const OP_DATE    = 'date';
	public const OP_SPLIT   = 'split';
	public const OP_JOIN    = 'join';
	public const OP_FILL    = 'fill';

	/** The closed operation set. Anything else is never stored. */
	public const OPS = array( self::OP_TRIM, self::OP_CASE, self::OP_REPLACE, self::OP_NUMBER, self::OP_DATE, self::OP_SPLIT, self::OP_JOIN, self::OP_FILL );

	/** The case modes. */
	public const CASES = array( 'upper', 'lower', 'title', 'sentence' );

	/** The date input orders; output is always ISO `YYYY-MM-DD`. */
	public const DATE_ORDERS = array( 'dmy', 'mdy', 'ymd' );

	/** The decimal marks a number step reads; output always uses `.`. */
	public const DECIMALS = array( '.', ',' );

	public const ERROR_TOO_MANY       = 'too_many';
	public const ERROR_UNKNOWN_OP     = 'unknown_op';
	public const ERROR_COLUMN_MISSING = 'column_missing';
	public const ERROR_COLUMN_NEEDED  = 'column_needed';
	public const ERROR_FIND_EMPTY     = 'find_empty';
	public const ERROR_TEXT_LONG      = 'text_long';
	public const ERROR_SEPARATOR      = 'separator';
	public const ERROR_SAME_COLUMN    = 'same_column';
	public const ERROR_BAD_OPTION     = 'bad_option';

	/** Ops whose column may be '' (= every column). */
	private const ALL_COLUMNS_OK = array( self::OP_TRIM, self::OP_REPLACE );

	/** @var list<array<string,string|bool>> */
	private array $steps;

	/**
	 * @param list<array<string,string|bool>> $steps Already normalized.
	 */
	private function __construct( array $steps ) {
		$this->steps = $steps;
	}

	public static function none(): self {
		return new self( array() );
	}

	/**
	 * Reads stored JSON (or any untrusted value) back into steps. Malformed
	 * steps are dropped, never repaired into something nobody saved; steps
	 * past MAX_STEPS are dropped so no writer can exceed the bound.
	 *
	 * @param mixed $raw
	 */
	public static function from_array( $raw ): self {
		if ( ! is_array( $raw ) ) {
			return self::none();
		}

		$steps = array();
		foreach ( array_values( $raw ) as $candidate ) {
			if ( count( $steps ) >= self::MAX_STEPS ) {
				break;
			}
			$step = self::normalize( $candidate );
			if ( null !== $step['step'] && null === $step['error'] ) {
				$steps[] = $step['step'];
			}
		}

		return new self( $steps );
	}

	/**
	 * The save-side validation, as a whole: every submitted step must be a
	 * known operation whose columns are REAL columns of this table and whose
	 * text parameters are within their bounds. Blank rows (no operation
	 * picked) are skipped -- that is an unused form row, not an error. Any
	 * other problem REFUSES the save, naming the step (1-based) and the
	 * reason; nothing is truncated.
	 *
	 * @param mixed     $raw     The submitted steps list.
	 * @param ColumnSet $columns The table's real columns.
	 * @return array{transforms:self,errors:list<array{step:int,code:string}>}
	 */
	public static function sanitize( $raw, ColumnSet $columns ): array {
		$steps  = array();
		$errors = array();

		$list = is_array( $raw ) ? array_values( $raw ) : array();
		foreach ( $list as $index => $candidate ) {
			if ( ! is_array( $candidate ) || '' === trim( (string) ( is_scalar( $candidate['op'] ?? null ) ? $candidate['op'] : '' ) ) ) {
				continue;
			}

			$normal = self::normalize( $candidate );
			if ( null !== $normal['error'] || null === $normal['step'] ) {
				$errors[] = array(
					'step' => $index + 1,
					'code' => $normal['error'] ?? self::ERROR_UNKNOWN_OP,
				);
				continue;
			}

			$step = $normal['step'];
			foreach ( self::columns_of( $step ) as $key ) {
				if ( null === $columns->get( $key ) ) {
					$errors[] = array(
						'step' => $index + 1,
						'code' => self::ERROR_COLUMN_MISSING,
					);
					continue 2;
				}
			}

			$steps[] = $step;
		}

		if ( count( $steps ) > self::MAX_STEPS ) {
			$errors[] = array(
				'step' => self::MAX_STEPS + 1,
				'code' => self::ERROR_TOO_MANY,
			);
		}

		return array(
			'transforms' => new self( array() === $errors ? $steps : array() ),
			'errors'     => $errors,
		);
	}

	/**
	 * One step, validated and rebuilt in canonical key order (never the
	 * submitted array echoed back, so no extra key can ride through).
	 *
	 * @param mixed $raw
	 * @return array{step:array<string,string|bool>|null,error:string|null}
	 */
	private static function normalize( $raw ): array {
		$fail = static function ( string $code ): array {
			return array(
				'step'  => null,
				'error' => $code,
			);
		};

		if ( ! is_array( $raw ) ) {
			return $fail( self::ERROR_UNKNOWN_OP );
		}

		$op = is_string( $raw['op'] ?? null ) ? $raw['op'] : '';
		if ( ! in_array( $op, self::OPS, true ) ) {
			return $fail( self::ERROR_UNKNOWN_OP );
		}

		$col = self::key( $raw['col'] ?? '' );
		if ( null === $col ) {
			return $fail( self::ERROR_COLUMN_MISSING );
		}
		if ( '' === $col && ! in_array( $op, self::ALL_COLUMNS_OK, true ) ) {
			return $fail( self::ERROR_COLUMN_NEEDED );
		}

		$step = array(
			'op'  => $op,
			'col' => $col,
		);

		switch ( $op ) {
			case self::OP_TRIM:
				$step['collapse'] = self::flag( $raw['collapse'] ?? false );
				break;
			case self::OP_CASE:
				$mode = is_string( $raw['mode'] ?? null ) ? $raw['mode'] : '';
				if ( ! in_array( $mode, self::CASES, true ) ) {
					return $fail( self::ERROR_BAD_OPTION );
				}
				$step['mode'] = $mode;
				break;
			case self::OP_REPLACE:
				$find = self::text( $raw['find'] ?? '' );
				$with = self::text( $raw['with'] ?? '' );
				if ( null === $find || null === $with ) {
					return $fail( self::ERROR_TEXT_LONG );
				}
				if ( '' === $find ) {
					return $fail( self::ERROR_FIND_EMPTY );
				}
				$step['find']  = $find;
				$step['with']  = $with;
				$step['whole'] = self::flag( $raw['whole'] ?? false );
				$step['ci']    = self::flag( $raw['ci'] ?? false );
				break;
			case self::OP_NUMBER:
				$decimal = is_string( $raw['decimal'] ?? null ) ? $raw['decimal'] : '.';
				if ( ! in_array( $decimal, self::DECIMALS, true ) ) {
					return $fail( self::ERROR_BAD_OPTION );
				}
				$step['decimal'] = $decimal;
				break;
			case self::OP_DATE:
				$order = is_string( $raw['order'] ?? null ) ? $raw['order'] : '';
				if ( ! in_array( $order, self::DATE_ORDERS, true ) ) {
					return $fail( self::ERROR_BAD_OPTION );
				}
				$step['order'] = $order;
				break;
			case self::OP_SPLIT:
			case self::OP_JOIN:
				$other = self::key( $raw['other'] ?? '' );
				if ( null === $other || '' === $other ) {
					return $fail( self::ERROR_COLUMN_NEEDED );
				}
				if ( $other === $col ) {
					return $fail( self::ERROR_SAME_COLUMN );
				}
				$sep = $raw['sep'] ?? '';
				$sep = is_string( $sep ) ? $sep : '';
				if ( mb_strlen( $sep ) > self::MAX_SEPARATOR || ( self::OP_SPLIT === $op && '' === $sep ) ) {
					return $fail( self::ERROR_SEPARATOR );
				}
				$step['other'] = $other;
				$step['sep']   = $sep;
				if ( self::OP_JOIN === $op ) {
					$step['clear'] = self::flag( $raw['clear'] ?? false );
				}
				break;
			case self::OP_FILL:
				$with = self::text( $raw['with'] ?? '' );
				if ( null === $with ) {
					return $fail( self::ERROR_TEXT_LONG );
				}
				$step['with'] = $with;
				break;
		}

		return array(
			'step'  => $step,
			'error' => null,
		);
	}

	/**
	 * A column key, '' for "none given", or null for a malformed one.
	 *
	 * @param mixed $raw
	 */
	private static function key( $raw ): ?string {
		if ( ! is_string( $raw ) ) {
			return null;
		}
		if ( '' === $raw ) {
			return '';
		}

		return 1 === preg_match( '/^[a-z0-9_-]{1,64}$/D', $raw ) ? $raw : null;
	}

	/**
	 * A bounded literal text parameter, or null when over the bound.
	 *
	 * @param mixed $raw
	 */
	private static function text( $raw ): ?string {
		$text = is_scalar( $raw ) ? (string) $raw : '';

		return mb_strlen( $text ) > self::MAX_TEXT ? null : $text;
	}

	/**
	 * @param mixed $raw
	 */
	private static function flag( $raw ): bool {
		return true === $raw || 1 === $raw || '1' === $raw || 'on' === $raw;
	}

	/**
	 * The columns a step reads or writes (never '').
	 *
	 * @param array<string,string|bool> $step
	 * @return list<string>
	 */
	private static function columns_of( array $step ): array {
		$keys = array();
		if ( '' !== $step['col'] ) {
			$keys[] = (string) $step['col'];
		}
		if ( isset( $step['other'] ) && '' !== $step['other'] ) {
			$keys[] = (string) $step['other'];
		}

		return $keys;
	}

	public function is_empty(): bool {
		return array() === $this->steps;
	}

	public function count(): int {
		return count( $this->steps );
	}

	/**
	 * The stored shape.
	 *
	 * @return list<array<string,string|bool>>
	 */
	public function to_array(): array {
		return $this->steps;
	}

	/**
	 * Steps that name a column this table no longer has, 1-based index =>
	 * the missing key. Such a step is skipped by apply() (a missing cell is
	 * never invented) and listed by the admin screen until it is fixed or
	 * removed -- never silently dropped.
	 *
	 * @return array<int,string>
	 */
	public function broken( ColumnSet $columns ): array {
		$out = array();
		foreach ( $this->steps as $index => $step ) {
			foreach ( self::columns_of( $step ) as $key ) {
				if ( null === $columns->get( $key ) ) {
					$out[ $index + 1 ] = $key;
					break;
				}
			}
		}

		return $out;
	}

	/**
	 * Runs every step, in order, over one row. Keys absent from the row are
	 * never created: a step naming a missing column is a no-op, so a row
	 * comes out exactly as wide as it went in.
	 *
	 * @param array<string,string> $data Column key => raw cell.
	 * @return array<string,string>
	 */
	public function apply( array $data ): array {
		foreach ( $this->steps as $step ) {
			$data = self::run( $step, $data );
		}

		return $data;
	}

	/**
	 * @param array<string,string|bool> $step
	 * @param array<string,string>      $data
	 * @return array<string,string>
	 */
	private static function run( array $step, array $data ): array {
		$col  = (string) $step['col'];
		$keys = '' === $col ? array_keys( $data ) : ( array_key_exists( $col, $data ) ? array( $col ) : array() );

		switch ( $step['op'] ) {
			case self::OP_TRIM:
				foreach ( $keys as $key ) {
					$data[ $key ] = self::trim( $data[ $key ], (bool) $step['collapse'] );
				}
				return $data;
			case self::OP_CASE:
				foreach ( $keys as $key ) {
					$data[ $key ] = self::recase( $data[ $key ], (string) $step['mode'] );
				}
				return $data;
			case self::OP_REPLACE:
				foreach ( $keys as $key ) {
					$data[ $key ] = self::replace( $data[ $key ], (string) $step['find'], (string) $step['with'], (bool) $step['whole'], (bool) $step['ci'] );
				}
				return $data;
			case self::OP_NUMBER:
				foreach ( $keys as $key ) {
					$data[ $key ] = self::number( $data[ $key ], (string) $step['decimal'] );
				}
				return $data;
			case self::OP_DATE:
				foreach ( $keys as $key ) {
					$data[ $key ] = self::date( $data[ $key ], (string) $step['order'] );
				}
				return $data;
			case self::OP_SPLIT:
				$other = (string) $step['other'];
				if ( array() === $keys || ! array_key_exists( $other, $data ) ) {
					return $data;
				}
				$sep = (string) $step['sep'];
				$at  = mb_strpos( $data[ $col ], $sep );
				if ( false === $at ) {
					return $data;
				}
				$head           = mb_substr( $data[ $col ], 0, $at );
				$tail           = mb_substr( $data[ $col ], $at + mb_strlen( $sep ) );
				$data[ $col ]   = self::trim( $head, false );
				$data[ $other ] = self::trim( $tail, false );
				return $data;
			case self::OP_JOIN:
				$other = (string) $step['other'];
				if ( array() === $keys || ! array_key_exists( $other, $data ) ) {
					return $data;
				}
				$left         = $data[ $col ];
				$right        = $data[ $other ];
				$data[ $col ] = '' === $left || '' === $right ? $left . $right : $left . (string) $step['sep'] . $right;
				if ( ! empty( $step['clear'] ) ) {
					$data[ $other ] = '';
				}
				return $data;
			case self::OP_FILL:
				foreach ( $keys as $key ) {
					if ( '' === self::trim( $data[ $key ], false ) ) {
						$data[ $key ] = (string) $step['with'];
					}
				}
				return $data;
		}

		return $data;
	}

	/**
	 * Unicode-aware trim (NBSP and the other horizontal/vertical spaces
	 * included), optionally collapsing internal whitespace runs to one space.
	 */
	private static function trim( string $value, bool $collapse ): string {
		$trimmed = preg_replace( '/^[\s\x{00A0}\x{FEFF}]+|[\s\x{00A0}\x{FEFF}]+$/u', '', $value );
		if ( ! is_string( $trimmed ) ) {
			return trim( $value );
		}
		if ( $collapse ) {
			$collapsed = preg_replace( '/[\s\x{00A0}]+/u', ' ', $trimmed );
			$trimmed   = is_string( $collapsed ) ? $collapsed : $trimmed;
		}

		return $trimmed;
	}

	private static function recase( string $value, string $mode ): string {
		switch ( $mode ) {
			case 'upper':
				return mb_strtoupper( $value );
			case 'lower':
				return mb_strtolower( $value );
			case 'title':
				return mb_convert_case( mb_strtolower( $value ), MB_CASE_TITLE );
			case 'sentence':
				$lower = mb_strtolower( $value );
				if ( 1 === preg_match( '/^(\P{L}*)(\p{L})(.*)$/su', $lower, $parts ) ) {
					return $parts[1] . mb_strtoupper( $parts[2] ) . $parts[3];
				}
				return $lower;
		}

		return $value;
	}

	/**
	 * LITERAL find/replace. Case-insensitive matching folds ASCII letters
	 * (PHP's `str_ireplace`); a whole-cell match compares the full cell.
	 */
	private static function replace( string $value, string $find, string $with, bool $whole, bool $ci ): string {
		if ( $whole ) {
			$same = $ci ? 0 === strcasecmp( $value, $find ) : $value === $find;

			return $same ? $with : $value;
		}

		return $ci ? str_ireplace( $find, $with, $value ) : str_replace( $find, $with, $value );
	}

	/**
	 * "1.234,56" / "$ 1,234.56" / "(12)" / "12 %" -> "1234.56" / "-12" / "12":
	 * thousands marks, spaces and up to three leading/trailing symbol
	 * characters dropped, the decimal mark made `.`, accounting parentheses
	 * made a minus. Anything that is not then a plain decimal is returned
	 * UNCHANGED.
	 */
	private static function number( string $value, string $decimal ): string {
		$text = self::trim( $value, false );
		if ( '' === $text || mb_strlen( $text ) > 64 ) {
			return $value;
		}

		if ( 1 !== preg_match( '/^(\()?\s*([^\d\s\-+().,]{0,3})\s*([-+])?\s*(\d[\d.,\'\s\x{00A0}]*)\s*([^\d\s\-+().,]{0,3})\s*(\))?$/u', $text, $m ) ) {
			return $value;
		}

		$open  = '' !== $m[1];
		$close = '' !== ( $m[6] ?? '' );
		if ( $open !== $close ) {
			return $value;
		}
		$negative = $open || '-' === $m[3];

		// Spaces and apostrophes are thousands marks in every locale that
		// uses them; the other punctuation mark is the thousands mark only
		// when it really groups threes ("1.234,5" yes, "1.5" with a comma
		// decimal no -- that is left unchanged rather than read as 15).
		$digits    = (string) preg_replace( '/[\s\x{00A0}\']/u', '', $m[4] );
		$thousands = '.' === $decimal ? ',' : '.';
		$parts     = explode( ',' === $decimal ? ',' : '.', $digits );
		if ( count( $parts ) > 2 ) {
			return $value;
		}
		$whole = $parts[0];
		$frac  = $parts[1] ?? null;
		if ( false !== strpos( $whole, $thousands ) ) {
			if ( 1 !== preg_match( '/^\d{1,3}(?:' . preg_quote( $thousands, '/' ) . '\d{3})+$/D', $whole ) ) {
				return $value;
			}
			$whole = str_replace( $thousands, '', $whole );
		}
		if ( 1 !== preg_match( '/^\d+$/D', $whole ) || ( null !== $frac && 1 !== preg_match( '/^\d+$/D', $frac ) ) ) {
			return $value;
		}

		$digits = ltrim( $whole, '0' ) . ( null !== $frac ? '.' . $frac : '' );
		if ( '' === $digits || '.' === $digits[0] ) {
			$digits = '0' . $digits;
		}

		return ( $negative && 1 === preg_match( '/[1-9]/', $digits ) ? '-' : '' ) . $digits;
	}

	/**
	 * A day/month/year date in the given order (separators `/ . -` or a
	 * space; two-digit years pivot at 70 -> 1970..2069) to ISO `YYYY-MM-DD`.
	 * An ISO date already passes through. A date that does not exist on the
	 * calendar, or any other text, is returned UNCHANGED.
	 */
	private static function date( string $value, string $order ): string {
		$text = self::trim( $value, false );

		if ( 1 === preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})$/D', $text, $iso ) ) {
			return self::ymd( (int) $iso[1], (int) $iso[2], (int) $iso[3] ) ?? $value;
		}

		if ( 1 !== preg_match( '/^(\d{1,4})[\/.\- ](\d{1,2})[\/.\- ](\d{1,4})$/D', $text, $m ) ) {
			return $value;
		}

		switch ( $order ) {
			case 'dmy':
				list( $d, $mo, $y ) = array( $m[1], $m[2], $m[3] );
				break;
			case 'mdy':
				list( $mo, $d, $y ) = array( $m[1], $m[2], $m[3] );
				break;
			default:
				list( $y, $mo, $d ) = array( $m[1], $m[2], $m[3] );
		}

		if ( strlen( $d ) > 2 || ( 4 !== strlen( $y ) && 2 !== strlen( $y ) ) ) {
			return $value;
		}

		$year = (int) $y;
		if ( 2 === strlen( $y ) ) {
			$year += $year < 70 ? 2000 : 1900;
		}

		return self::ymd( $year, (int) $mo, (int) $d ) ?? $value;
	}

	private static function ymd( int $year, int $month, int $day ): ?string {
		if ( $year < 1 || ! checkdate( $month, $day, $year ) ) {
			return null;
		}

		return sprintf( '%04d-%02d-%02d', $year, $month, $day );
	}
}
