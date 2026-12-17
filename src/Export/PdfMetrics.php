<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * The PDF writer's font knowledge (dt#20 P09): the Adobe core-font advance
 * widths, the Windows-1252 (WinAnsi) encoder, and the mapping from the
 * Word layout's curated font names to the PDF core families.
 *
 * WHY THIS CLASS EXISTS AT ALL: a PDF that names one of the 14 standard
 * fonts and embeds nothing is only as good as the writer's idea of how wide
 * each glyph is -- the viewer supplies the glyphs, but the WRITER must know
 * their advances to wrap a cell at its column width and to measure column
 * widths. Those advances are the published Adobe Font Metrics (AFM) values
 * for the standard fonts (Helvetica, Helvetica-Bold, Times-Roman,
 * Times-Bold, Courier, Courier-Bold), reproduced here as PHP constant
 * arrays indexed by WinAnsi code. They were extracted, once, from the AFM
 * widths ReportLab ships for those fonts (which are the Adobe files'
 * `WX` values keyed by glyph name) through the PDF specification's
 * WinAnsiEncoding glyph-name table, and are PINNED by
 * `PdfMetricsTest` against hand-verifiable published values (and a digest of
 * the whole table, so an accidental edit cannot pass as a re-derivation).
 * No font file is read at runtime, no library is loaded.
 *
 * THE FONT MAPPING (an honest downgrade, documented where the admin sees
 * it): the Word layout offers six Word-universal faces. A PDF that embeds
 * no font can only use the standard 14, so the mapping is by GENERIC
 * FAMILY -- Arial, Verdana and Calibri become Helvetica (a sans-serif
 * choice stays sans-serif; Calibri is not a PDF core font, so an admin who
 * picks it gets Helvetica, and the Export tab says so), Times New Roman
 * and Georgia become Times, Courier New becomes Courier. Metric-compatible
 * for the ones that are (Arial/Courier New/Times New Roman track
 * Helvetica/Courier/Times by design); a like-for-like family for the rest.
 *
 * THE ENCODING, AND WHAT IT CANNOT DO: text is written as single bytes in
 * `/WinAnsiEncoding` (Windows-1252). That covers Latin-script Western
 * European text, the euro sign and the typographic punctuation (curly
 * quotes, en/em dashes, ellipsis, bullet). It does NOT cover CJK, Cyrillic,
 * Greek, Arabic/Hebrew (and their right-to-left shaping), or emoji: a
 * standard font has no glyphs for them and nothing here embeds one. Those
 * characters are NEVER silently dropped -- each becomes one visible `?` and
 * is COUNTED, and the count reaches the response as the
 * `X-Ops404-Pdf-Substituted` header. A 4-byte UTF-8 character is ONE
 * substitution (one glyph replaced by one `?`), never four; an invalid byte
 * is one. Since dt#20's Unicode slice, a writer with an embedded font stack
 * keeps such characters (`normalize_marked()`) when a font draws them, and
 * the core fonts keep exactly the job described here.
 *
 * Whitespace is normalized rather than substituted: tab becomes a space, CR
 * and CRLF become LF (the writer treats LF as a hard line break inside a
 * cell). Every other control byte (C0, DEL, C1) is not text and becomes a
 * counted `?` -- visible, never silently gone, and never able to reach a PDF
 * string as a raw control byte.
 *
 * PHP 8.0; no WordPress functions.
 *
 * @since 3.14.0
 */
final class PdfMetrics {

	public const FAMILY_HELVETICA = 'helvetica';
	public const FAMILY_TIMES     = 'times';
	public const FAMILY_COURIER   = 'courier';

	/**
	 * The documented font mapping, keyed by `DocxLayout::FONTS` member. A
	 * name outside the map (impossible through `DocxLayout`, which only
	 * ever holds a member) reads as Helvetica.
	 */
	public const FONT_FAMILIES = array(
		'Arial'           => self::FAMILY_HELVETICA,
		'Calibri'         => self::FAMILY_HELVETICA,
		'Verdana'         => self::FAMILY_HELVETICA,
		'Times New Roman' => self::FAMILY_TIMES,
		'Georgia'         => self::FAMILY_TIMES,
		'Courier New'     => self::FAMILY_COURIER,
	);

	/** The PDF BaseFont names per family: regular, bold. */
	public const BASE_FONTS = array(
		self::FAMILY_HELVETICA => array( 'Helvetica', 'Helvetica-Bold' ),
		self::FAMILY_TIMES     => array( 'Times-Roman', 'Times-Bold' ),
		self::FAMILY_COURIER   => array( 'Courier', 'Courier-Bold' ),
	);

	/**
	 * The 27 Windows-1252 code points above U+00FF or in the C1 range that
	 * the encoding maps into 0x80-0x9F. (0x81, 0x8D, 0x8F, 0x90 and 0x9D are
	 * undefined in cp1252 and so absent: those characters substitute.) Code
	 * points U+00A0-U+00FF map to their own byte and are derived, not listed.
	 */
	private const SPECIALS = array(
		"\u{20AC}" => "\x80",
		"\u{201A}" => "\x82",
		"\u{0192}" => "\x83",
		"\u{201E}" => "\x84",
		"\u{2026}" => "\x85",
		"\u{2020}" => "\x86",
		"\u{2021}" => "\x87",
		"\u{02C6}" => "\x88",
		"\u{2030}" => "\x89",
		"\u{0160}" => "\x8A",
		"\u{2039}" => "\x8B",
		"\u{0152}" => "\x8C",
		"\u{017D}" => "\x8E",
		"\u{2018}" => "\x91",
		"\u{2019}" => "\x92",
		"\u{201C}" => "\x93",
		"\u{201D}" => "\x94",
		"\u{2022}" => "\x95",
		"\u{2013}" => "\x96",
		"\u{2014}" => "\x97",
		"\u{02DC}" => "\x98",
		"\u{2122}" => "\x99",
		"\u{0161}" => "\x9A",
		"\u{203A}" => "\x9B",
		"\u{0153}" => "\x9C",
		"\u{017E}" => "\x9E",
		"\u{0178}" => "\x9F",
	);

	/**
	 * One UTF-8 unit per match, or one control byte, or one whitespace
	 * normalization. The multi-byte alternatives are the RFC 3629 well-formed
	 * sequences (no overlongs, no surrogates, nothing above U+10FFFF); the
	 * final `[\x80-\xFF]` claims every stray or truncated byte singly, so a
	 * malformed string yields one substitution per bad byte and the scan
	 * always makes progress. Byte-mode on purpose (no `u` flag): the pattern
	 * must survive invalid input instead of failing the whole string.
	 */
	private const UNIT_PATTERN = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|\r\n?|\t'
		. '|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]'
		. '|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}|[\x80-\xFF]/';

	/** The substitution marker: undefined in cp1252, never a real output byte. */
	private const MARKER = "\x81";

	/** The UTF-8 pipeline's substitution marker: U+FFFF, a noncharacter (see normalize_marked()). */
	public const MARKER_UTF8 = "\u{FFFF}";

	/** @var array<string,string>|null UTF-8 sequence => cp1252 byte, built on first use. */
	private static ?array $map = null;

	/** @var array<string,array<int,int>> */
	private static array $widths = array();

	/** The PDF core family a Word layout font name maps to. */
	public static function core_family_for( string $word_font ): string {
		return self::FONT_FAMILIES[ $word_font ] ?? self::FAMILY_HELVETICA;
	}

	/** The PDF BaseFont name for a family and weight. */
	public static function base_font( string $family, bool $bold ): string {
		$names = self::BASE_FONTS[ $family ] ?? self::BASE_FONTS[ self::FAMILY_HELVETICA ];

		return $bold ? $names[1] : $names[0];
	}

	/**
	 * The advance widths for a family and weight, keyed by WinAnsi code
	 * (32..255), in 1/1000 em.
	 *
	 * @return array<int,int>
	 */
	public static function widths( string $family, bool $bold ): array {
		$key = $family . ( $bold ? '-bold' : '' );
		if ( ! isset( self::$widths[ $key ] ) ) {
			$table = self::table( $family, $bold );
			$map   = array();
			foreach ( $table as $index => $width ) {
				$map[ $index + 32 ] = $width;
			}
			self::$widths[ $key ] = $map;
		}

		return self::$widths[ $key ];
	}

	/**
	 * The width of cp1252 text in 1/1000 em. Bytes with no table entry
	 * (control bytes, which the encoder never emits) count as zero.
	 *
	 * @param array<int,int> $widths From widths().
	 */
	public static function text_width( string $bytes, array $widths ): int {
		if ( '' === $bytes ) {
			return 0;
		}
		$total = 0;
		foreach ( count_chars( $bytes, 1 ) as $byte => $times ) {
			$total += $times * ( $widths[ $byte ] ?? 0 );
		}

		return $total;
	}

	/**
	 * UTF-8 text to Windows-1252 bytes, for a PDF string in
	 * `/WinAnsiEncoding`. Counts every substitution into `$substituted`
	 * (accumulated -- the caller owns the running total).
	 *
	 * @param string $text        UTF-8 (possibly malformed) text.
	 * @param int    $substituted Running substitution count, incremented in place.
	 */
	public static function encode( string $text, int &$substituted ): string {
		return self::settle( self::encode_marked( $text ), $substituted );
	}

	/**
	 * The same encoding with every substitution left as the MARKER byte
	 * (0x81, which cp1252 leaves undefined and the encoder never otherwise
	 * emits). One marker is one substituted character and one byte, so a
	 * caller can clip the text to N characters FIRST and count only the
	 * substitutions that survive the clip -- then `settle()` it. That is
	 * what lets the writer report the `?` a reader can actually see.
	 */
	public static function encode_marked( string $text ): string {
		if ( 1 === preg_match( '/\A[\x20-\x7E]*\z/', $text ) ) {
			return $text;
		}
		$map = self::map();
		$out = preg_replace_callback(
			self::UNIT_PATTERN,
			static function ( array $found ) use ( $map ): string {
				$unit = $found[0];
				if ( "\r\n" === $unit || "\r" === $unit ) {
					return "\n";
				}
				if ( "\t" === $unit ) {
					return ' ';
				}

				return $map[ $unit ] ?? self::MARKER;
			},
			$text
		);
		if ( ! is_string( $out ) ) {
			// A PCRE failure must not become silent loss: refuse loudly.
			throw new \RuntimeException( 'PDF text encoding failed.' );
		}

		return $out;
	}

	/**
	 * The UTF-8 counterpart of `encode_marked()` for a writer that can EMBED
	 * fonts (dt#20, Unicode PDF): the same unit-by-unit normalization (tab to
	 * space, CR/CRLF to LF, control bytes and malformed bytes to a marker),
	 * but the text STAYS UTF-8, and a character outside Windows-1252 is kept
	 * when the font stack draws it (after Arabic shaping and with invisible
	 * formatting characters removed -- `PdfFontStack::prepare()`), and only
	 * otherwise becomes the marker. The marker here is U+FFFF (a
	 * noncharacter: never text, and an input U+FFFF is itself undrawable and
	 * marked), one per substituted character, so the same clip-then-count
	 * order holds. `settle_utf8()` turns markers into counted `?`.
	 *
	 * With no stack this marks every non-Windows-1252 character, exactly as
	 * `encode_marked()` does.
	 */
	public static function normalize_marked( string $text, ?PdfFontStack $fonts ): string {
		if ( 1 === preg_match( '/\A[\x20-\x7E]*\z/', $text ) ) {
			return $text;
		}
		$map = self::map();
		$out = preg_replace_callback(
			self::UNIT_PATTERN,
			static function ( array $found ) use ( $map, $fonts ): string {
				$unit = $found[0];
				if ( "\r\n" === $unit || "\r" === $unit ) {
					return "\n";
				}
				if ( "\t" === $unit ) {
					return ' ';
				}
				if ( isset( $map[ $unit ] ) ) {
					return $unit;
				}
				// A control byte, a stray byte, or (with no stack to try) any
				// character the core fonts lack.
				return strlen( $unit ) < 2 || null === $fonts || 0x9F >= (int) \mb_ord( $unit, 'UTF-8' ) ? self::MARKER_UTF8 : $unit;
			},
			$text
		);
		if ( ! is_string( $out ) ) {
			throw new \RuntimeException( 'PDF text encoding failed.' );
		}
		if ( null === $fonts || 1 !== preg_match( '/[^\x00-\x7F]/', $out ) ) {
			return $out;
		}
		$out = $fonts->prepare( $out );
		$out = preg_replace_callback(
			'/[^\x00-\x7F]/u',
			static function ( array $found ) use ( $map, $fonts ): string {
				$char = $found[0];
				if ( isset( $map[ $char ] ) || self::MARKER_UTF8 === $char ) {
					return $char;
				}

				return $fonts->covers( (int) \mb_ord( $char, 'UTF-8' ) ) ? $char : self::MARKER_UTF8;
			},
			$out
		);
		if ( ! is_string( $out ) ) {
			throw new \RuntimeException( 'PDF text encoding failed.' );
		}

		return $out;
	}

	/** The UTF-8 marker's counterpart of `settle()`. */
	public static function settle_utf8( string $marked, int &$substituted ): string {
		$count = substr_count( $marked, self::MARKER_UTF8 );
		if ( 0 === $count ) {
			return $marked;
		}
		$substituted += $count;
		return str_replace( self::MARKER_UTF8, '?', $marked );
	}

	/**
	 * The Windows-1252 byte for one UTF-8 character, or null when the core
	 * fonts cannot draw it. ASCII maps to itself.
	 */
	public static function cp1252_byte( string $char ): ?string {
		if ( 1 === strlen( $char ) ) {
			return ord( $char ) < 0x80 ? $char : null;
		}

		return self::map()[ $char ] ?? null;
	}

	/**
	 * Turns markers into the visible `?` and adds their number to the
	 * running substitution count.
	 *
	 * @param int $substituted Running substitution count, incremented in place.
	 */
	public static function settle( string $marked, int &$substituted ): string {
		$count = substr_count( $marked, self::MARKER );
		if ( 0 === $count ) {
			return $marked;
		}
		$substituted += $count;

		return str_replace( self::MARKER, '?', $marked );
	}

	/** @return array<string,string> */
	private static function map(): array {
		if ( null === self::$map ) {
			$map = self::SPECIALS;
			for ( $code = 0xA0; $code <= 0xFF; ++$code ) {
				$map[ chr( 0xC0 | ( $code >> 6 ) ) . chr( 0x80 | ( $code & 0x3F ) ) ] = chr( $code );
			}
			self::$map = $map;
		}

		return self::$map;
	}

	/** @return array<int,int> */
	private static function table( string $family, bool $bold ): array {
		if ( self::FAMILY_TIMES === $family ) {
			return $bold ? self::TIMES_BOLD : self::TIMES_ROMAN;
		}
		if ( self::FAMILY_COURIER === $family ) {
			return $bold ? self::COURIER_BOLD : self::COURIER;
		}

		return $bold ? self::HELVETICA_BOLD : self::HELVETICA;
	}

	// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.ArrayItemNoNewLine -- The AFM data tables: 224 widths each, laid out 16 to a row (one row per 16 codes) so the tables stay auditable against the Adobe files; one-per-line would be 1,344 lines of noise.

	/** Codes 0x20-0xFF, one advance width (1/1000 em) per code; index = code - 32. */
	public const HELVETICA = array(
		278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
		556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
		1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
		667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
		333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
		556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584, 350,
		556, 350, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 350, 611, 350,
		350, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 350, 500, 667,
		278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333,
		400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611,
		667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
		722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
		556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278,
		556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500,
	);

	/** Codes 0x20-0xFF, one advance width (1/1000 em) per code; index = code - 32. */
	public const HELVETICA_BOLD = array(
		278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
		556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
		975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
		667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
		333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
		611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584, 350,
		556, 350, 278, 556, 500, 1000, 556, 556, 333, 1000, 667, 333, 1000, 350, 611, 350,
		350, 278, 278, 500, 500, 350, 556, 1000, 333, 1000, 556, 333, 944, 350, 500, 667,
		278, 333, 556, 556, 556, 556, 280, 556, 333, 737, 370, 556, 584, 333, 737, 333,
		400, 584, 333, 333, 333, 611, 556, 278, 333, 333, 365, 556, 834, 834, 834, 611,
		722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
		722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
		556, 556, 556, 556, 556, 556, 889, 556, 556, 556, 556, 556, 278, 278, 278, 278,
		611, 611, 611, 611, 611, 611, 611, 584, 611, 611, 611, 611, 611, 556, 611, 556,
	);

	/** Codes 0x20-0xFF, one advance width (1/1000 em) per code; index = code - 32. */
	public const TIMES_ROMAN = array(
		250, 333, 408, 500, 500, 833, 778, 180, 333, 333, 500, 564, 250, 333, 250, 278,
		500, 500, 500, 500, 500, 500, 500, 500, 500, 500, 278, 278, 564, 564, 564, 444,
		921, 722, 667, 667, 722, 611, 556, 722, 722, 333, 389, 722, 611, 889, 722, 722,
		556, 722, 667, 556, 611, 722, 722, 944, 722, 722, 611, 333, 278, 333, 469, 500,
		333, 444, 500, 444, 500, 444, 333, 500, 500, 278, 278, 500, 278, 778, 500, 500,
		500, 500, 333, 389, 278, 500, 500, 722, 500, 500, 444, 480, 200, 480, 541, 350,
		500, 350, 333, 500, 444, 1000, 500, 500, 333, 1000, 556, 333, 889, 350, 611, 350,
		350, 333, 333, 444, 444, 350, 500, 1000, 333, 980, 389, 333, 722, 350, 444, 722,
		250, 333, 500, 500, 500, 500, 200, 500, 333, 760, 276, 500, 564, 333, 760, 333,
		400, 564, 300, 300, 333, 500, 453, 250, 333, 300, 310, 500, 750, 750, 750, 444,
		722, 722, 722, 722, 722, 722, 889, 667, 611, 611, 611, 611, 333, 333, 333, 333,
		722, 722, 722, 722, 722, 722, 722, 564, 722, 722, 722, 722, 722, 722, 556, 500,
		444, 444, 444, 444, 444, 444, 667, 444, 444, 444, 444, 444, 278, 278, 278, 278,
		500, 500, 500, 500, 500, 500, 500, 564, 500, 500, 500, 500, 500, 500, 500, 500,
	);

	/** Codes 0x20-0xFF, one advance width (1/1000 em) per code; index = code - 32. */
	public const TIMES_BOLD = array(
		250, 333, 555, 500, 500, 1000, 833, 278, 333, 333, 500, 570, 250, 333, 250, 278,
		500, 500, 500, 500, 500, 500, 500, 500, 500, 500, 333, 333, 570, 570, 570, 500,
		930, 722, 667, 722, 722, 667, 611, 778, 778, 389, 500, 778, 667, 944, 722, 778,
		611, 778, 722, 556, 667, 722, 722, 1000, 722, 722, 667, 333, 278, 333, 581, 500,
		333, 500, 556, 444, 556, 444, 333, 500, 556, 278, 333, 556, 278, 833, 556, 500,
		556, 556, 444, 389, 333, 556, 500, 722, 500, 500, 444, 394, 220, 394, 520, 350,
		500, 350, 333, 500, 500, 1000, 500, 500, 333, 1000, 556, 333, 1000, 350, 667, 350,
		350, 333, 333, 500, 500, 350, 500, 1000, 333, 1000, 389, 333, 722, 350, 444, 722,
		250, 333, 500, 500, 500, 500, 220, 500, 333, 747, 300, 500, 570, 333, 747, 333,
		400, 570, 300, 300, 333, 556, 540, 250, 333, 300, 330, 500, 750, 750, 750, 500,
		722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 389, 389, 389, 389,
		722, 722, 778, 778, 778, 778, 778, 570, 778, 722, 722, 722, 722, 722, 611, 556,
		500, 500, 500, 500, 500, 500, 722, 444, 444, 444, 444, 444, 278, 278, 278, 278,
		500, 556, 500, 500, 500, 500, 500, 570, 500, 556, 556, 556, 556, 500, 556, 500,
	);

	/** Codes 0x20-0xFF, one advance width (1/1000 em) per code; index = code - 32. */
	public const COURIER = array(
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
	);

	/** Codes 0x20-0xFF, one advance width (1/1000 em) per code; index = code - 32. */
	public const COURIER_BOLD = array(
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
		600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600, 600,
	);
	// phpcs:enable WordPress.Arrays.ArrayDeclarationSpacing.ArrayItemNoNewLine
}
