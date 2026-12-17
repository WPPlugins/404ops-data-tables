<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * Decides which column of an EXISTING table each column of a template lands
 * on. A pure function of (target columns, template): no I/O, no WordPress, so
 * every rule below is a unit test and the preview screen and the apply write
 * cannot disagree -- they call the same code.
 *
 * THE RULES, IN ORDER
 *
 *  1. LABEL FIRST. A template column matches the first not-yet-matched target
 *     column whose label is equal after trimming and case-folding. Strictly
 *     one-to-one, and duplicates pair up IN ORDER (a template with two "Price"
 *     columns lands on the target's first "Price" and then its second), so
 *     two columns never fight over one partner.
 *  2. POSITION SECOND, ONLY WHEN THE TYPES ARE COMPATIBLE. A template column
 *     that found no label partner may take the target column at the SAME
 *     POSITION -- but only if that column is still unmatched AND the two types
 *     are compatible (`types_compatible()`). Position is a guess (the headers
 *     were renamed, or the file arrived in a different language); a guess
 *     across types would put a date column's alignment on a name column, so
 *     across types it is refused, and the column is listed as unmatched
 *     instead.
 *
 * Column COUNTS need not be equal: extra template columns are unmatched and
 * ignored (and listed), extra target columns are unmatched and untouched.
 *
 * COMPATIBLE TYPES: the same type, or the number/currency pair (one is the
 * other with a symbol -- a "Price" that arrived as plain numbers is still the
 * same column). Every other pair is incompatible on purpose; text vs URL vs
 * email vs image are NOT interchangeable here, because a stricter rule only
 * ever costs an admin one unmatched line in the preview, while a looser one
 * lets a guess apply to the wrong kind of value.
 *
 * @since 3.14.0
 */
final class TemplateMapper {

	public static function map( ColumnSet $target, Template $template ): TemplateMapping {
		$target_cols = array();
		foreach ( $target as $col ) {
			$target_cols[] = $col;
		}

		$used    = array();
		$matches = array();
		$open    = array();

		// Pass 1: label. Walk the template in order so duplicate labels pair
		// up in order.
		$count = $template->column_count();
		for ( $ordinal = 0; $ordinal < $count; $ordinal++ ) {
			$want  = self::fold( $template->column_label( $ordinal ) );
			$found = null;

			foreach ( $target_cols as $index => $col ) {
				if ( isset( $used[ $index ] ) ) {
					continue;
				}
				if ( self::fold( $col->label() ) === $want ) {
					$found = $index;
					break;
				}
			}

			if ( null === $found ) {
				$open[] = $ordinal;
				continue;
			}

			$used[ $found ]      = true;
			$matches[ $ordinal ] = array(
				'template' => $ordinal,
				'key'      => $target_cols[ $found ]->key(),
				'by'       => TemplateMapping::BY_LABEL,
			);
		}

		// Pass 2: position, for what pass 1 left open.
		$unmatched_template = array();
		foreach ( $open as $ordinal ) {
			$col = $target_cols[ $ordinal ] ?? null;

			if ( null !== $col && ! isset( $used[ $ordinal ] ) && self::types_compatible( $template->column_type( $ordinal ), $col->type() ) ) {
				$used[ $ordinal ]    = true;
				$matches[ $ordinal ] = array(
					'template' => $ordinal,
					'key'      => $col->key(),
					'by'       => TemplateMapping::BY_POSITION,
				);
				continue;
			}

			$unmatched_template[] = $ordinal;
		}

		ksort( $matches );

		$unmatched_target = array();
		foreach ( $target_cols as $index => $col ) {
			if ( ! isset( $used[ $index ] ) ) {
				$unmatched_target[] = $col->key();
			}
		}

		return new TemplateMapping( array_values( $matches ), $unmatched_template, $unmatched_target );
	}

	/**
	 * Whether a template column of type $a may pair with a target column of
	 * type $b on POSITION alone. See the class docblock for why the set is
	 * this small.
	 */
	public static function types_compatible( string $a, string $b ): bool {
		if ( $a === $b ) {
			return true;
		}

		$quantity = array( ColumnType::NUMBER, ColumnType::CURRENCY );

		return in_array( $a, $quantity, true ) && in_array( $b, $quantity, true );
	}

	/**
	 * The comparison form of a label: trimmed (including a non-breaking
	 * space, which a spreadsheet header often carries) and case-folded.
	 * Nothing else is normalized -- no whitespace collapsing, no accent
	 * folding -- because "exact match" is the promise the preview makes.
	 */
	private static function fold( string $label ): string {
		$trimmed = preg_replace( '/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $label );

		return mb_strtolower( is_string( $trimmed ) ? $trimmed : trim( $label ) );
	}
}
