<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Basic Arabic shaping for the PDF writer: each letter takes its contextual
 * form (isolated, initial, medial, final) and lam + alef become their
 * mandatory ligature -- through the Unicode ARABIC PRESENTATION FORMS, the
 * pure-PHP route that needs no OpenType layout engine.
 *
 * WHY THIS IS ENOUGH TO BE READABLE, AND WHERE IT STOPS. Arabic letters
 * change shape by their neighbours; drawn in their isolated forms (what a
 * writer with no shaping prints) a word is a row of disconnected letters.
 * The presentation-form code points (U+FE70-FEFF, and U+FB50-FBFF for the
 * Persian and Urdu letters below) name each contextual shape, and the bundled
 * Noto Sans Arabic maps every one of them to the right glyph, so choosing
 * the form here is the shaping. It does NOT do what a full shaper (HarfBuzz)
 * does with the font's GSUB/GPOS tables: optional ligatures beyond lam-alef,
 * mark positioning (vowel marks sit at their default offset, not attached to
 * tall letters), kashida justification, or the contextual alternates of
 * Nastaliq. Named deferrals; the result is correct letter joining, which is
 * what makes table text legible.
 *
 * THE ALGORITHM (Unicode's joining model, ArabicShaping.txt): every letter
 * has a joining type -- D (dual: joins both sides), R (right: joins only the
 * letter before it), U (joins nothing), T (transparent: vowel marks, skipped
 * when looking for neighbours) or C (join-causing: tatweel, ZWJ). A letter
 * joins the previous letter when that one can join forward (D or C) and it
 * can join backward (D, R or C); it joins the next when it is D (or C) and
 * the next can join backward. Both: medial; previous only: final; next only:
 * initial; neither: isolated. A letter is treated as D only when this table
 * has its initial AND medial forms -- otherwise R -- so a neighbour never
 * takes a joining form towards a letter that cannot join back.
 *
 * COPY AND SEARCH: the shaped text is what gets DRAWN; what a reader copies
 * must be the original letters. `logical()` maps every presentation form back
 * to its base letter(s) (the ligature to lam + alef), and the PDF writer uses
 * it to build the `/ToUnicode` map -- so search and copy see "لا", never
 * U+FEFB.
 *
 * LOGICAL ORDER IN, LOGICAL ORDER OUT: shaping runs before line wrapping and
 * before `PdfBidi` reorders a line for display.
 *
 * PHP 8.0; no WordPress functions.
 *
 * @since 3.21.0
 */
final class ArabicShaper {

	/**
	 * Base letter => [isolated, final, initial, medial] presentation forms
	 * (0 where the form does not exist). Checked against the Unicode
	 * character names by `ArabicShaperTest`.
	 */
	private const FORMS = array(
		0x0621 => array( 0xFE80, 0, 0, 0 ),
		0x0622 => array( 0xFE81, 0xFE82, 0, 0 ),
		0x0623 => array( 0xFE83, 0xFE84, 0, 0 ),
		0x0624 => array( 0xFE85, 0xFE86, 0, 0 ),
		0x0625 => array( 0xFE87, 0xFE88, 0, 0 ),
		0x0626 => array( 0xFE89, 0xFE8A, 0xFE8B, 0xFE8C ),
		0x0627 => array( 0xFE8D, 0xFE8E, 0, 0 ),
		0x0628 => array( 0xFE8F, 0xFE90, 0xFE91, 0xFE92 ),
		0x0629 => array( 0xFE93, 0xFE94, 0, 0 ),
		0x062A => array( 0xFE95, 0xFE96, 0xFE97, 0xFE98 ),
		0x062B => array( 0xFE99, 0xFE9A, 0xFE9B, 0xFE9C ),
		0x062C => array( 0xFE9D, 0xFE9E, 0xFE9F, 0xFEA0 ),
		0x062D => array( 0xFEA1, 0xFEA2, 0xFEA3, 0xFEA4 ),
		0x062E => array( 0xFEA5, 0xFEA6, 0xFEA7, 0xFEA8 ),
		0x062F => array( 0xFEA9, 0xFEAA, 0, 0 ),
		0x0630 => array( 0xFEAB, 0xFEAC, 0, 0 ),
		0x0631 => array( 0xFEAD, 0xFEAE, 0, 0 ),
		0x0632 => array( 0xFEAF, 0xFEB0, 0, 0 ),
		0x0633 => array( 0xFEB1, 0xFEB2, 0xFEB3, 0xFEB4 ),
		0x0634 => array( 0xFEB5, 0xFEB6, 0xFEB7, 0xFEB8 ),
		0x0635 => array( 0xFEB9, 0xFEBA, 0xFEBB, 0xFEBC ),
		0x0636 => array( 0xFEBD, 0xFEBE, 0xFEBF, 0xFEC0 ),
		0x0637 => array( 0xFEC1, 0xFEC2, 0xFEC3, 0xFEC4 ),
		0x0638 => array( 0xFEC5, 0xFEC6, 0xFEC7, 0xFEC8 ),
		0x0639 => array( 0xFEC9, 0xFECA, 0xFECB, 0xFECC ),
		0x063A => array( 0xFECD, 0xFECE, 0xFECF, 0xFED0 ),
		0x0641 => array( 0xFED1, 0xFED2, 0xFED3, 0xFED4 ),
		0x0642 => array( 0xFED5, 0xFED6, 0xFED7, 0xFED8 ),
		0x0643 => array( 0xFED9, 0xFEDA, 0xFEDB, 0xFEDC ),
		0x0644 => array( 0xFEDD, 0xFEDE, 0xFEDF, 0xFEE0 ),
		0x0645 => array( 0xFEE1, 0xFEE2, 0xFEE3, 0xFEE4 ),
		0x0646 => array( 0xFEE5, 0xFEE6, 0xFEE7, 0xFEE8 ),
		0x0647 => array( 0xFEE9, 0xFEEA, 0xFEEB, 0xFEEC ),
		0x0648 => array( 0xFEED, 0xFEEE, 0, 0 ),
		0x0649 => array( 0xFEEF, 0xFEF0, 0, 0 ),
		0x064A => array( 0xFEF1, 0xFEF2, 0xFEF3, 0xFEF4 ),
		// Persian and Urdu letters (Presentation Forms-A).
		0x0671 => array( 0xFB50, 0xFB51, 0, 0 ),
		0x0679 => array( 0xFB66, 0xFB67, 0xFB68, 0xFB69 ),
		0x067E => array( 0xFB56, 0xFB57, 0xFB58, 0xFB59 ),
		0x0686 => array( 0xFB7A, 0xFB7B, 0xFB7C, 0xFB7D ),
		0x0688 => array( 0xFB88, 0xFB89, 0, 0 ),
		0x0691 => array( 0xFB8C, 0xFB8D, 0, 0 ),
		0x0698 => array( 0xFB8A, 0xFB8B, 0, 0 ),
		0x06A9 => array( 0xFB8E, 0xFB8F, 0xFB90, 0xFB91 ),
		0x06AF => array( 0xFB92, 0xFB93, 0xFB94, 0xFB95 ),
		0x06BA => array( 0xFB9E, 0xFB9F, 0, 0 ),
		0x06BE => array( 0xFBAA, 0xFBAB, 0xFBAC, 0xFBAD ),
		0x06C0 => array( 0xFBA4, 0xFBA5, 0, 0 ),
		0x06C1 => array( 0xFBA6, 0xFBA7, 0xFBA8, 0xFBA9 ),
		0x06CC => array( 0xFBFC, 0xFBFD, 0xFBFE, 0xFBFF ),
		0x06D2 => array( 0xFBAE, 0xFBAF, 0, 0 ),
	);

	/** Lam + (alef variant) => [isolated, final] ligature. */
	private const LAM_ALEF = array(
		0x0622 => array( 0xFEF5, 0xFEF6 ),
		0x0623 => array( 0xFEF7, 0xFEF8 ),
		0x0625 => array( 0xFEF9, 0xFEFA ),
		0x0627 => array( 0xFEFB, 0xFEFC ),
	);

	private const LAM = 0x0644;

	private const TATWEEL = 0x0640;

	private const ZWJ = 0x200D;

	/** @var array<int,string> Code point => joining type, memoized. */
	private static array $types = array();

	/** @var array<int,string>|null Presentation form => logical text, built on first use. */
	private static ?array $reverse = null;

	/** Whether a string holds anything this class would reshape (a cheap pre-check). */
	public static function applies( string $text ): bool {
		return 1 === preg_match( '/[\x{0621}-\x{064A}\x{0671}-\x{06D2}]/u', $text );
	}

	/**
	 * Every presentation form this shaper can produce: what a font must map
	 * for shaping to be worth doing with it.
	 *
	 * @return list<int>
	 */
	public static function forms(): array {
		$all = array();
		foreach ( self::FORMS as $forms ) {
			foreach ( $forms as $form ) {
				if ( 0 !== $form ) {
					$all[] = $form;
				}
			}
		}
		foreach ( self::LAM_ALEF as $pair ) {
			$all[] = $pair[0];
			$all[] = $pair[1];
		}

		return $all;
	}

	/**
	 * Shapes UTF-8 text (logical order in, logical order out). Characters
	 * this table does not know pass through unchanged.
	 *
	 * @param string        $text Valid UTF-8.
	 * @param callable|null $has  `fn( int $code_point ): bool` -- whether the font
	 *                            in use draws a form. A form it lacks is never
	 *                            produced (the base letter is kept instead), so
	 *                            shaping can make text less joined, never `?`.
	 */
	public static function shape( string $text, ?callable $has = null ): string {
		if ( ! self::applies( $text ) ) {
			return $text;
		}
		$points = self::code_points( $text );
		$count  = count( $points );
		$types  = array();
		foreach ( $points as $point ) {
			if ( ! isset( self::$types[ $point ] ) ) {
				self::$types[ $point ] = self::joining_type( $point );
			}
			$types[] = self::$types[ $point ];
		}

		$out = array();
		for ( $i = 0; $i < $count; ++$i ) {
			$point = $points[ $i ];
			if ( ! isset( self::FORMS[ $point ] ) ) {
				$out[] = $point;
				continue;
			}
			$previous   = self::neighbour( $types, $i, -1 );
			$joins_prev = null !== $previous && in_array( $types[ $previous ], array( 'D', 'C' ), true ) && in_array( $types[ $i ], array( 'D', 'R' ), true );

			// Lam followed directly (marks aside) by an alef: one ligature
			// glyph, final when the lam joined the letter before it.
			if ( self::LAM === $point ) {
				$next = self::neighbour( $types, $i, 1 );
				if ( null !== $next && isset( self::LAM_ALEF[ $points[ $next ] ] ) ) {
					$ligature = self::LAM_ALEF[ $points[ $next ] ][ $joins_prev ? 1 : 0 ];
					if ( null !== $has && ! $has( $ligature ) ) {
						$out[] = $point;
						continue;
					}
					$out[] = $ligature;
					// The marks between lam and alef stay, after the ligature.
					for ( $mark = $i + 1; $mark < $next; ++$mark ) {
						$out[] = $points[ $mark ];
					}
					// The ligature is right-joining: it ends the joined run, so
					// the alef's slot is now a non-joining break for the next letter.
					$types[ $next ] = 'U';
					$i              = $next;
					continue;
				}
			}

			$next       = self::neighbour( $types, $i, 1 );
			$joins_next = 'D' === $types[ $i ] && null !== $next && in_array( $types[ $next ], array( 'D', 'R', 'C' ), true );
			$forms      = self::FORMS[ $point ];
			if ( $joins_prev && $joins_next ) {
				$form = $forms[3];
			} elseif ( $joins_prev ) {
				$form = $forms[1];
			} elseif ( $joins_next ) {
				$form = $forms[2];
			} else {
				$form = $forms[0];
			}
			$out[] = 0 !== $form && ( null === $has || $has( $form ) ) ? $form : $point;
		}

		return self::utf8( $out );
	}

	/**
	 * The logical text a drawn character stands for: a presentation form's
	 * base letter (the lam-alef ligature's two letters), anything else
	 * itself. Used for the PDF `/ToUnicode` map.
	 */
	public static function logical( int $code_point ): string {
		if ( null === self::$reverse ) {
			$reverse = array();
			foreach ( self::FORMS as $base => $forms ) {
				foreach ( $forms as $form ) {
					if ( 0 !== $form ) {
						$reverse[ $form ] = self::utf8( array( $base ) );
					}
				}
			}
			foreach ( self::LAM_ALEF as $alef => $pair ) {
				$reverse[ $pair[0] ] = self::utf8( array( self::LAM, $alef ) );
				$reverse[ $pair[1] ] = self::utf8( array( self::LAM, $alef ) );
			}
			self::$reverse = $reverse;
		}

		return self::$reverse[ $code_point ] ?? self::utf8( array( $code_point ) );
	}

	/**
	 * The joining type: D, R, C, T or U (see the class docblock). A letter
	 * the table lacks initial/medial forms for is R, whatever Unicode says,
	 * so it never invites a join it cannot draw.
	 */
	private static function joining_type( int $point ): string {
		if ( isset( self::FORMS[ $point ] ) ) {
			$forms = self::FORMS[ $point ];
			if ( 0x0621 === $point ) {
				return 'U';
			}

			// The table holds an initial form exactly when it holds a medial one.
			return 0 !== $forms[3] ? 'D' : 'R';
		}
		if ( self::TATWEEL === $point || self::ZWJ === $point ) {
			return 'C';
		}
		if ( ( $point >= 0x0610 && $point <= 0x061A ) || ( $point >= 0x064B && $point <= 0x065F ) || 0x0670 === $point
			|| ( $point >= 0x06D6 && $point <= 0x06DC ) || ( $point >= 0x06DF && $point <= 0x06E4 ) || ( $point >= 0x06E7 && $point <= 0x06E8 ) || ( $point >= 0x06EA && $point <= 0x06ED ) ) {
			return 'T';
		}

		return 'U';
	}

	/**
	 * The nearest non-transparent position before (-1) or after (+1) $i.
	 *
	 * @param array<int,string> $types
	 */
	private static function neighbour( array $types, int $i, int $step ): ?int {
		$count = count( $types );
		for ( $j = $i + $step; $j >= 0 && $j < $count; $j += $step ) {
			if ( 'T' !== $types[ $j ] ) {
				return $j;
			}
		}

		return null;
	}

	/** @return list<int> */
	private static function code_points( string $text ): array {
		$points = array();
		$chars  = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		foreach ( is_array( $chars ) ? $chars : array() as $char ) {
			$points[] = (int) \mb_ord( $char, 'UTF-8' );
		}

		return $points;
	}

	/** @param list<int> $points */
	private static function utf8( array $points ): string {
		$out = '';
		foreach ( $points as $point ) {
			$out .= (string) \mb_chr( $point, 'UTF-8' );
		}

		return $out;
	}
}
