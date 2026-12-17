<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Logical-to-visual reordering of one line of text for the PDF writer -- the
 * IMPLICIT part of the Unicode Bidirectional Algorithm (UAX #9), which is
 * what right-to-left table text needs.
 *
 * A PDF places glyphs left to right; Hebrew and Arabic are stored in reading
 * (logical) order. Drawn unreordered, "שלום" prints mirrored. This class
 * computes the visual order of a line the way UAX #9 does for text without
 * explicit directional controls:
 *
 *  1. Every character gets a bidi class from a compact table (`classify()`):
 *     strong L, R, AL; numbers EN, AN; separators/terminators ES, ET, CS;
 *     NSM (combining marks); WS; ON for other neutrals.
 *  2. The paragraph level is the caller's (the writer decides it once per
 *     paragraph from its first strong character, rules P2/P3 -- a line of an
 *     RTL paragraph that happens to start with a Latin word stays RTL).
 *  3. Weak types W1-W7, neutrals N1-N2 and implicit levels I1-I2 resolve a
 *     level per character; trailing whitespace returns to the paragraph level
 *     (L1); runs are reversed from the highest level down (L2); and
 *     characters at an odd level take their mirrored glyph for the paired
 *     brackets (L4, the common pairs only).
 *
 * WHAT IS DELIBERATELY NOT IMPLEMENTED (named, not accidental): explicit
 * embeddings, overrides and isolates (LRE/RLE/LRO/RLO/PDF, LRI/RLI/FSI/PDI --
 * the writer strips those invisible controls before layout), bracket-pair
 * resolution N0 (brackets resolve as ordinary neutrals), and the full
 * Bidi_Mirroring_Glyph list. The class table covers the scripts the writer
 * can draw (Latin, Greek, Cyrillic, Hebrew, Arabic, CJK) and treats anything
 * unlisted as L. Ordinary table text -- RTL words, numbers in RTL text,
 * Latin names inside Hebrew and vice versa, punctuation at the ends -- comes
 * out in the order a reader expects.
 *
 * Combining marks follow their base INTO the reversal (a mark ends up drawn
 * before its base in visual order) -- the same order a shaping engine hands a
 * renderer for RTL text, and the order the bundled fonts' zero-advance marks
 * are designed to be drawn in.
 *
 * PHP 8.0; no WordPress functions.
 *
 * @since 3.21.0
 */
final class PdfBidi {

	/** The paired brackets mirrored at odd levels (rule L4, common pairs). */
	private const MIRROR = array(
		'('        => ')',
		')'        => '(',
		'['        => ']',
		']'        => '[',
		'{'        => '}',
		'}'        => '{',
		'<'        => '>',
		'>'        => '<',
		"\u{AB}"   => "\u{BB}",
		"\u{BB}"   => "\u{AB}",
		"\u{2039}" => "\u{203A}",
		"\u{203A}" => "\u{2039}",
	);

	/** @var array<string,string> Character => bidi class, memoized (a document repeats few characters many times). */
	private static array $classes = array();

	/** Whether a string holds any strong right-to-left character (a cheap pre-check). */
	public static function has_rtl( string $text ): bool {
		return 1 === preg_match( '/[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $text );
	}

	/**
	 * The paragraph's base direction from its first strong character (rules
	 * P2/P3): true for right-to-left. No strong character: left-to-right.
	 */
	public static function is_rtl_paragraph( string $text ): bool {
		if ( ! self::has_rtl( $text ) ) {
			return false;
		}
		foreach ( self::chars( $text ) as $char ) {
			$class = self::classify( $char );
			if ( 'L' === $class ) {
				return false;
			}
			if ( 'R' === $class || 'AL' === $class ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * One line in visual (left-to-right drawing) order.
	 *
	 * @param string $line Valid UTF-8, one line, logical order.
	 * @param bool   $rtl  The paragraph direction (see is_rtl_paragraph()).
	 */
	public static function visual( string $line, bool $rtl ): string {
		if ( ! $rtl && ! self::has_rtl( $line ) ) {
			return $line;
		}
		$chars = self::chars( $line );
		$count = count( $chars );
		if ( 0 === $count ) {
			return '';
		}
		$base  = $rtl ? 1 : 0;
		$sos   = $rtl ? 'R' : 'L';
		$types = array();
		foreach ( $chars as $char ) {
			if ( ! isset( self::$classes[ $char ] ) ) {
				self::$classes[ $char ] = self::classify( $char );
			}
			$types[] = self::$classes[ $char ];
		}
		$original = $types;

		// W1: a mark takes the type of what it follows (ON after a neutral start).
		for ( $i = 0; $i < $count; ++$i ) {
			if ( 'NSM' === $types[ $i ] ) {
				$types[ $i ] = 0 === $i ? $sos : $types[ $i - 1 ];
			}
		}
		// W2: a European number after Arabic letters is an Arabic number.
		$last_strong = $sos;
		for ( $i = 0; $i < $count; ++$i ) {
			if ( in_array( $types[ $i ], array( 'L', 'R', 'AL' ), true ) ) {
				$last_strong = $types[ $i ];
			} elseif ( 'EN' === $types[ $i ] && 'AL' === $last_strong ) {
				$types[ $i ] = 'AN';
			}
		}
		// W3: Arabic letters are R from here on.
		foreach ( $types as $i => $type ) {
			if ( 'AL' === $type ) {
				$types[ $i ] = 'R';
			}
		}
		// W4: one separator between two numbers of the same kind joins them.
		for ( $i = 1; $i < $count - 1; ++$i ) {
			if ( 'ES' === $types[ $i ] && 'EN' === $types[ $i - 1 ] && 'EN' === $types[ $i + 1 ] ) {
				$types[ $i ] = 'EN';
			} elseif ( 'CS' === $types[ $i ] && $types[ $i - 1 ] === $types[ $i + 1 ] && in_array( $types[ $i - 1 ], array( 'EN', 'AN' ), true ) ) {
				$types[ $i ] = $types[ $i - 1 ];
			}
		}
		// W5: terminators (currency, %, #) next to European numbers are numbers.
		for ( $i = 0; $i < $count; ++$i ) {
			if ( 'ET' !== $types[ $i ] ) {
				continue;
			}
			$end = $i;
			while ( $end < $count && 'ET' === $types[ $end ] ) {
				++$end;
			}
			$touches = ( $i > 0 && 'EN' === $types[ $i - 1 ] ) || ( $end < $count && 'EN' === $types[ $end ] );
			for ( $j = $i; $j < $end; ++$j ) {
				$types[ $j ] = $touches ? 'EN' : 'ON';
			}
			$i = $end - 1;
		}
		// W6: remaining separators and terminators are neutral.
		foreach ( $types as $i => $type ) {
			if ( in_array( $type, array( 'ES', 'ET', 'CS' ), true ) ) {
				$types[ $i ] = 'ON';
			}
		}
		// W7: European numbers in a left-to-right context are L.
		$last_strong = $sos;
		for ( $i = 0; $i < $count; ++$i ) {
			if ( 'L' === $types[ $i ] || 'R' === $types[ $i ] ) {
				$last_strong = $types[ $i ];
			} elseif ( 'EN' === $types[ $i ] && 'L' === $last_strong ) {
				$types[ $i ] = 'L';
			}
		}
		// N1/N2: a neutral run between two same-direction sides takes it;
		// otherwise the paragraph direction. Numbers count as R here.
		for ( $i = 0; $i < $count; ++$i ) {
			if ( ! in_array( $types[ $i ], array( 'ON', 'WS' ), true ) ) {
				continue;
			}
			$end = $i;
			while ( $end < $count && in_array( $types[ $end ], array( 'ON', 'WS' ), true ) ) {
				++$end;
			}
			$before = $i > 0 ? self::strength( $types[ $i - 1 ] ) : $sos;
			$after  = $end < $count ? self::strength( $types[ $end ] ) : $sos;
			$side   = $before === $after ? $before : $sos;
			for ( $j = $i; $j < $end; ++$j ) {
				$types[ $j ] = $side;
			}
			$i = $end - 1;
		}
		// I1/I2: implicit levels.
		$levels = array();
		foreach ( $types as $type ) {
			if ( 0 === $base ) {
				$levels[] = 'R' === $type ? 1 : ( 'AN' === $type || 'EN' === $type ? 2 : 0 );
			} else {
				$levels[] = 'L' === $type || 'AN' === $type || 'EN' === $type ? 2 : 1;
			}
		}
		// L1: trailing whitespace returns to the paragraph level.
		for ( $i = $count - 1; $i >= 0 && 'WS' === $original[ $i ]; --$i ) {
			$levels[ $i ] = $base;
		}
		// L4 (before reordering, by resolved level): mirror brackets at odd levels.
		foreach ( $chars as $i => $char ) {
			if ( 1 === $levels[ $i ] % 2 && isset( self::MIRROR[ $char ] ) ) {
				$chars[ $i ] = self::MIRROR[ $char ];
			}
		}
		// L2: reverse every run at or above each level, from the highest down to 1.
		$highest = max( $levels );
		for ( $level = $highest; $level >= 1; --$level ) {
			for ( $i = 0; $i < $count; ++$i ) {
				if ( $levels[ $i ] < $level ) {
					continue;
				}
				$end = $i;
				while ( $end < $count && $levels[ $end ] >= $level ) {
					++$end;
				}
				$run    = array_reverse( array_slice( $chars, $i, $end - $i ) );
				$run_lv = array_reverse( array_slice( $levels, $i, $end - $i ) );
				array_splice( $chars, $i, $end - $i, $run );
				array_splice( $levels, $i, $end - $i, $run_lv );
				$i = $end - 1;
			}
		}

		return implode( '', $chars );
	}

	/** For N1: strong L, or R (R, AN and EN all count as R). */
	private static function strength( string $type ): string {
		return 'L' === $type ? 'L' : 'R';
	}

	/**
	 * The bidi class of one character, from compact ranges (see the class
	 * docblock for what is covered).
	 */
	public static function classify( string $char ): string {
		$point = (int) \mb_ord( $char, 'UTF-8' );
		if ( $point < 0x80 ) {
			if ( $point >= 0x30 && $point <= 0x39 ) {
				return 'EN';
			}
			if ( ( $point >= 0x41 && $point <= 0x5A ) || ( $point >= 0x61 && $point <= 0x7A ) ) {
				return 'L';
			}
			if ( 0x20 === $point ) {
				return 'WS';
			}
			if ( 0x2B === $point || 0x2D === $point ) {
				return 'ES';
			}
			if ( 0x23 === $point || 0x24 === $point || 0x25 === $point ) {
				return 'ET';
			}
			if ( 0x2C === $point || 0x2E === $point || 0x2F === $point || 0x3A === $point ) {
				return 'CS';
			}
			return 'ON';
		}
		if ( 0xA0 === $point ) {
			return 'CS';
		}
		if ( ( $point >= 0xA2 && $point <= 0xA5 ) || 0xB0 === $point || 0xB1 === $point || ( $point >= 0x20A0 && $point <= 0x20CF ) || 0x2030 === $point || 0x2031 === $point || 0x066A === $point ) {
			return 'ET';
		}
		if ( 0xB2 === $point || 0xB3 === $point || 0xB9 === $point || ( $point >= 0x2070 && $point <= 0x2079 ) || ( $point >= 0x2080 && $point <= 0x2089 ) || ( $point >= 0x06F0 && $point <= 0x06F9 ) ) {
			return 'EN';
		}
		if ( ( $point >= 0x0660 && $point <= 0x0669 ) || 0x066B === $point || 0x066C === $point ) {
			return 'AN';
		}
		if ( ( $point >= 0x0300 && $point <= 0x036F ) || ( $point >= 0x0591 && $point <= 0x05BD ) || 0x05BF === $point || 0x05C1 === $point || 0x05C2 === $point
			|| 0x05C4 === $point || 0x05C5 === $point || 0x05C7 === $point || ( $point >= 0x0610 && $point <= 0x061A ) || ( $point >= 0x064B && $point <= 0x065F ) || 0x0670 === $point
			|| ( $point >= 0x06D6 && $point <= 0x06DC ) || ( $point >= 0x06DF && $point <= 0x06E4 ) || 0x06E7 === $point || 0x06E8 === $point || ( $point >= 0x06EA && $point <= 0x06ED ) ) {
			return 'NSM';
		}
		if ( ( $point >= 0x0590 && $point <= 0x05FF ) || ( $point >= 0x07C0 && $point <= 0x085F ) || ( $point >= 0xFB1D && $point <= 0xFB4F ) ) {
			return 'R';
		}
		if ( ( $point >= 0x0600 && $point <= 0x07BF ) || ( $point >= 0x0860 && $point <= 0x08FF ) || ( $point >= 0xFB50 && $point <= 0xFDFF ) || ( $point >= 0xFE70 && $point <= 0xFEFF ) ) {
			return 'AL';
		}
		if ( ( $point >= 0xA1 && $point <= 0xBF ) || ( $point >= 0x2000 && $point <= 0x206F ) || ( $point >= 0x2190 && $point <= 0x2BFF ) || ( $point >= 0x3000 && $point <= 0x303F && 0x3005 !== $point && 0x3006 !== $point ) || ( $point >= 0xFF01 && $point <= 0xFF0F ) ) {
			return 'ON';
		}

		return 'L';
	}

	/** @return list<string> */
	private static function chars( string $text ): array {
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );

		return is_array( $chars ) ? $chars : array();
	}
}
