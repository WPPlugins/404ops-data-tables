<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * One column's ordered CONDITIONAL FORMATTING rule list (P01), stored inside
 * `ColumnDef` (so inside the table config's columns_json) exactly the way
 * its sibling `CellFormat` is -- a column's presentation facts ride the
 * column's definition.
 *
 * Rules evaluate FIRST-MATCH-WINS in definition order: the first rule whose
 * condition satisfies the cell paints it, and later rules never compose on
 * top of it. One style per cell, decided deterministically, documented and
 * unit-pinned -- the alternative (every matching rule layering its class)
 * would make the visible style a function of CSS cascade order, which is
 * not a specification an admin can reason about.
 *
 * Evaluation is a PURE function of (rules, cell value): `first_match()`
 * reads the column's typed sort key through the SAME `TypeCaster` the sort
 * attribute uses and nothing else. No options table, no request state, no
 * clock -- so the unit tier pins every operator's answer as plain strings,
 * and the render seam cannot drift from the pinned semantics because it
 * calls exactly this method. Sort keys, exports and CAS fingerprints are
 * indifferent by construction: none of them consult a rule.
 *
 * Stored rules are re-validated on every read (`ColumnDef` feeds stored
 * JSON through `from_array()`), so a rule whose operator a later column
 * RETYPE made illegal stops applying without anyone having to re-save the
 * form -- `CellFormat::scoped()`'s rule, applied to operators.
 *
 * Pure PHP, no WordPress dependency -- this whole `Table` namespace is unit
 * tested as bare `PHPUnit\Framework\TestCase`s with no WordPress loaded.
 *
 * @since 2.10.0
 */
final class CellRules {

	/**
	 * Rules per column. Enough to layer bad -> warn -> good -> highlight
	 * first-match tiers over one column; bounded so a crafted submission can
	 * not inflate the stored config or the per-cell evaluation cost.
	 */
	public const MAX_RULES = 4;

	/**
	 * @var list<CellRule>
	 */
	private array $rules;

	/**
	 * @param list<CellRule> $rules
	 */
	private function __construct( array $rules ) {
		$this->rules = $rules;
	}

	/**
	 * Reads a stored/submitted rule list back into a CellRules, validating
	 * every entry against the owning column's type. Rows that cannot
	 * describe a legal rule, rows flagged `remove` (the editor's delete
	 * checkbox, the filter-presets editor's convention), and everything past
	 * MAX_RULES are dropped, never stored.
	 *
	 * @param array<int|string,mixed> $raw        The rule rows as submitted/stored.
	 * @param string                  $type       The owning column's (normalized) type.
	 * @param string                  $currency   The owning column's currency.
	 * @param string                  $date_order The table's date order, or '' for the read path's either-order acceptance.
	 */
	public static function from_array( array $raw, string $type, string $currency = 'USD', string $date_order = '' ): self {
		$rules = array();

		foreach ( $raw as $entry ) {
			if ( count( $rules ) >= self::MAX_RULES ) {
				break;
			}
			if ( ! is_array( $entry ) || ! empty( $entry['remove'] ) ) {
				continue;
			}

			$rule = CellRule::from_array( $entry, $type, $currency, $date_order );
			if ( null !== $rule ) {
				$rules[] = $rule;
			}
		}

		return new self( $rules );
	}

	/**
	 * The save-side filter for one column's editor submission: the rules
	 * worth storing, as arrays. An invalid rule is refused at save in the
	 * only sense that matters here -- it is never stored, so it can never
	 * reach the render seam (`CellFormat::sanitize_for()`'s contract).
	 *
	 * @param array<int|string,mixed> $raw The submitted rule rows.
	 * @return list<array{operator:string,value:string,style:string,bold:bool}>
	 */
	public static function sanitize_for( array $raw, string $type, string $currency = 'USD', string $date_order = '' ): array {
		return self::from_array( $raw, $type, $currency, $date_order )->to_array();
	}

	/**
	 * @return list<CellRule>
	 */
	public function all(): array {
		return $this->rules;
	}

	public function is_empty(): bool {
		return array() === $this->rules;
	}

	/**
	 * @return list<array{operator:string,value:string,style:string,bold:bool}>
	 */
	public function to_array(): array {
		$out = array();
		foreach ( $this->rules as $rule ) {
			$out[] = $rule->to_array();
		}

		return $out;
	}

	/**
	 * The first matching rule for one cell, in definition order, or null.
	 *
	 * THE ONE EVALUATION PATH, called from the display seam
	 * (`TypeCaster::conditional_format_class()`) in BOTH render modes -- the
	 * client-mode render and the server-mode page route share the exact
	 * cell loop, so the client never evaluates a rule and the two modes
	 * cannot disagree. The cell's typed sort key is computed once here, not
	 * per rule; each rule's operand goes through the same caster.
	 *
	 * EMPTY CELLS MATCH ONLY THE PRESENCE OPERATORS: an empty cell has no
	 * value, so no comparison against it has an answer. `not_equals` is
	 * deliberately false on an empty cell too -- the same documented stance
	 * the Pro highlighter takes -- so "is not empty" is the only way to
	 * select on presence.
	 *
	 * @param ColumnDef  $col    The column the rules belong to (the condition field itself: a rule can only ever ride a real column's definition, because it is stored INSIDE it).
	 * @param string     $raw    The cell's stored value.
	 * @param TypeCaster $caster The table's caster (carries its date order).
	 */
	public static function first_match( CellRules $rules, ColumnDef $col, string $raw, TypeCaster $caster ): ?CellRule {
		$list = $rules->all();

		if ( array() === $list ) {
			return null;
		}

		$trimmed  = trim( $raw );
		$cell_key = $caster->sort_key( $col, $trimmed );

		foreach ( $list as $rule ) {
			if ( self::rule_matches( $rule, $col, $caster, $trimmed, $cell_key ) ) {
				return $rule;
			}
		}

		return null;
	}

	/**
	 * One rule's answer for one cell. Every comparison reads the two typed
	 * sort keys -- the cell's (computed once by first_match()) and the
	 * operand's (through the same caster, so a currency threshold typed
	 * "$1,000" or "1000" compares identically).
	 *
	 * @param CellRule   $rule     The rule under test.
	 * @param ColumnDef  $col      The owning column.
	 * @param TypeCaster $caster   The table's caster.
	 * @param string     $trimmed  The cell's trimmed raw value ('' = empty cell).
	 * @param string     $cell_key The cell's typed sort key.
	 */
	private static function rule_matches( CellRule $rule, ColumnDef $col, TypeCaster $caster, string $trimmed, string $cell_key ): bool {
		$operator = $rule->operator();

		// Emptiness is a fact about the STORED value, answered before any
		// conversion: a numeric-family cell holding junk casts to a sort key
		// of '0', which is not an empty cell and must not report as one.
		if ( '' === $trimmed ) {
			return CellRule::IS_EMPTY === $operator;
		}
		if ( CellRule::IS_EMPTY === $operator ) {
			return false;
		}
		if ( CellRule::IS_NOT_EMPTY === $operator ) {
			return true;
		}

		$operand_key = $caster->sort_key( $col, $rule->value() );

		if ( CellRule::CONTAINS === $operator ) {
			// The filter builder's `contains`: a substring of the TYPED
			// (case-folded) value -- the typed index answers `contains` on
			// `str_val`, which is exactly this sort key. A text cell's key is
			// its case-folded stored text, so "urgent" matches "Urgent
			// repair" and a value is never matched against its own display
			// markup.
			return str_contains( $cell_key, $operand_key );
		}

		if ( ColumnType::is_numeric( $col->type() ) ) {
			// Exact decimal comparison -- the typed index compares a
			// DECIMAL(42,12) column, so string equality ("1.50" vs "1.5")
			// and float casts (silent drift past 2^53) are both wrong here.
			if ( ! CellRule::is_decimal_key( $cell_key ) || ! CellRule::is_decimal_key( $operand_key ) ) {
				// The guard's honest role is defence against a future
				// construction path handing the comparator bytes it would
				// mis-order, not junk detection: `TypeCaster::sort_key()`
				// answers '0' for numeric-family junk it cannot parse, and
				// there is no value that also catches real data. So a
				// non-empty unparseable cell ("n/a" in a number column)
				// compares as its sort key, zero -- the one documented
				// divergence from how emptiness is treated above, inherited
				// from the sort key itself (a sort must put every row
				// somewhere; a rule only answers the question the key
				// answers). Use is-empty / is-not-empty to select on
				// presence; that is what they are for.
				return false;
			}

			$cmp = self::compare_decimal( $cell_key, $operand_key );

			return match ( $operator ) {
				CellRule::GREATER_THAN => $cmp > 0,
				CellRule::LESS_THAN    => $cmp < 0,
				CellRule::NOT_EQUALS   => 0 !== $cmp,
				CellRule::EQUALS       => 0 === $cmp,
				default                => false, // Unreachable through the curated menus; a total guard, not a guess.
			};
		}

		// Text family: the keys are already case-folded by the same
		// conversion the client's sort folds against, so equals/not-equals
		// are case-insensitive without a second fold here.
		return match ( $operator ) {
			CellRule::NOT_EQUALS => $cell_key !== $operand_key,
			CellRule::EQUALS     => $cell_key === $operand_key,
			default              => false, // Unreachable through the curated menus; a total guard, not a guess.
		};
	}

	/**
	 * Exact decimal comparison of two validated decimal strings. Sign first,
	 * then integral part (length decides -- both sides are zero-trimmed, so
	 * longer is larger), then the fraction with trailing zeros removed.
	 * String work only, the discipline `Money` and `CellFormat`'s
	 * number formatting already run on: no float is constructed anywhere.
	 *
	 * @return int -1, 0 or 1 as $a is less than, equal to, or greater than $b.
	 */
	public static function compare_decimal( string $a, string $b ): int {
		$negative_a = '-' === ( $a[0] ?? '' );
		$negative_b = '-' === ( $b[0] ?? '' );

		if ( $negative_a !== $negative_b ) {
			// "-0" is zero: a zero-magnitude side sits AT zero, so the
			// comparison is decided by the sign of the OTHER side, never by
			// its own sign character.
			$zero_a = self::is_zero( $negative_a ? substr( $a, 1 ) : $a );
			$zero_b = self::is_zero( $negative_b ? substr( $b, 1 ) : $b );

			if ( $zero_a && $zero_b ) {
				return 0;
			}
			if ( $zero_a ) {
				return $negative_b ? 1 : -1;
			}
			if ( $zero_b ) {
				return $negative_a ? -1 : 1;
			}

			return $negative_a ? -1 : 1;
		}

		$magnitude = self::compare_magnitude(
			$negative_a ? substr( $a, 1 ) : $a,
			$negative_b ? substr( $b, 1 ) : $b
		);

		return $negative_a ? -$magnitude : $magnitude;
	}

	/** Whether an unsigned decimal's VALUE is zero ('0', '0.000', '000'). */
	private static function is_zero( string $unsigned ): bool {
		$parts = explode( '.', $unsigned, 2 );

		return '' === rtrim( $parts[0], '0' ) && '' === rtrim( $parts[1] ?? '', '0' );
	}

	/**
	 * @return int -1, 0 or 1 over the magnitudes of two unsigned decimals.
	 */
	private static function compare_magnitude( string $a, string $b ): int {
		$parts_a = explode( '.', $a, 2 );
		$parts_b = explode( '.', $b, 2 );

		$whole_a = self::trim_leading_zeros( $parts_a[0] );
		$whole_b = self::trim_leading_zeros( $parts_b[0] );

		$length = strlen( $whole_a ) - strlen( $whole_b );
		if ( 0 !== $length ) {
			return $length < 0 ? -1 : 1;
		}

		$cmp = strcmp( $whole_a, $whole_b );
		if ( 0 !== $cmp ) {
			return $cmp < 0 ? -1 : 1;
		}

		// Trailing zeros removed, so "5" and "50" fraction digits compare
		// equal and the strcmp is digit-exact.
		$cmp = strcmp( rtrim( $parts_a[1] ?? '', '0' ), rtrim( $parts_b[1] ?? '', '0' ) );

		return 0 === $cmp ? 0 : ( $cmp < 0 ? -1 : 1 );
	}

	private static function trim_leading_zeros( string $digits ): string {
		$trimmed = ltrim( $digits, '0' );

		return '' === $trimmed ? '0' : $trimmed;
	}
}
