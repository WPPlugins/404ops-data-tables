<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * One TrueType font as the PDF writer embeds it: a CID-keyed composite font
 * (`/Type0`, `/Identity-H`, a `CIDFontType2` descendant) holding a SUBSET of
 * the glyphs the document drew, with a `/ToUnicode` map so the text stays
 * searchable and copyable.
 *
 * THE NUMBERING IS THE WHOLE TRICK, and it is what makes a streaming writer
 * able to subset at all. Pages are written while rows are still arriving, so
 * the glyph ids in a page's content must be final the moment the page is
 * written -- long before the document knows which glyphs it will use. So the
 * content does not carry the font's glyph ids: it carries CIDs this class
 * hands out IN ORDER OF FIRST USE (1, 2, 3...; 0 is .notdef). At the end, the
 * subset font is built with its glyphs in exactly that order -- CID n is
 * subset glyph n -- so `/CIDToGIDMap /Identity` holds and nothing written
 * earlier ever needs revisiting. First-use order is a pure function of the
 * input, which is what keeps the file deterministic.
 *
 * ONE CID PER (glyph, text) PAIR, not per glyph: `/ToUnicode` maps a CID to
 * ONE string, and one glyph can be reached from two texts (the bundled Arabic
 * font draws U+0627 and its isolated form U+FE8D with the same glyph, and
 * shaping maps both back to U+0627 -- that is the same pair; a font whose
 * Latin "A" and Greek "Alpha" share an outline would be two pairs). Two pairs
 * get two CIDs and the outline is copied twice in the subset: a few bytes, so
 * that copy and search return exactly the text that was drawn.
 *
 * The text a CID maps to is LOGICAL (`ArabicShaper::logical()`): a shaped
 * presentation form copies out as its base letter, the lam-alef ligature as
 * lam + alef.
 *
 * PHP 8.0; no WordPress functions.
 *
 * @since 3.21.0
 */
final class PdfEmbeddedFont {

	/** CIDs are two bytes in `/Identity-H`. */
	private const MAX_CID = 0xFFFF;

	private TrueTypeFont $font;

	private string $resource;

	/** @var array<string,int> "glyph|text" => CID. */
	private array $cids = array();

	/** @var list<int> CID => original glyph id. */
	private array $glyphs = array( 0 );

	/** @var list<string> CID => the logical UTF-8 text it stands for. */
	private array $texts = array( '' );

	/** @var array<int,string> Code point => its 4-hex-digit CID, once assigned. */
	private array $hex = array();

	/**
	 * @param TrueTypeFont $font     The font to draw with.
	 * @param string       $name The page resource name (`E1`...); fixed by the
	 *                           font's place in the stack, never by input.
	 */
	public function __construct( TrueTypeFont $font, string $name ) {
		$this->font     = $font;
		$this->resource = $name;
	}

	public function font(): TrueTypeFont {
		return $this->font;
	}

	public function resource(): string {
		return $this->resource;
	}

	/** Whether anything was drawn with this font (an unused font is never written). */
	public function used(): bool {
		return count( $this->glyphs ) > 1;
	}

	/** Glyph-text pairs drawn so far (CIDs assigned, .notdef excluded). */
	public function count(): int {
		return count( $this->glyphs ) - 1;
	}

	/**
	 * The CID, as four hex digits for an `/Identity-H` string, that draws a
	 * code point -- assigned on first use.
	 *
	 * @throws \RuntimeException Past 65535 distinct glyph-text pairs.
	 */
	public function encode( int $code_point ): string {
		if ( isset( $this->hex[ $code_point ] ) ) {
			return $this->hex[ $code_point ];
		}
		$glyph = $this->font->glyph( $code_point );
		$text  = ArabicShaper::logical( $code_point );
		$key   = $glyph . '|' . $text;
		if ( ! isset( $this->cids[ $key ] ) ) {
			if ( count( $this->glyphs ) > self::MAX_CID ) {
				throw new \RuntimeException( 'A PDF font can address at most 65535 glyphs.' );
			}
			$this->cids[ $key ] = count( $this->glyphs );
			$this->glyphs[]     = $glyph;
			$this->texts[]      = $text;
		}
		$this->hex[ $code_point ] = sprintf( '%04X', $this->cids[ $key ] );

		return $this->hex[ $code_point ];
	}

	/**
	 * The five objects that embed this font, numbered from $first: the Type0
	 * font (what the page resources point at), its CIDFontType2 descendant,
	 * the font descriptor, the subset program (`/FontFile2`) and the
	 * `/ToUnicode` CMap. Streams are returned raw; the writer measures,
	 * compresses and frames them like every other stream.
	 *
	 * @return list<array{dict:string,stream:?string,length1:bool}>
	 */
	public function objects( int $first ): array {
		$name       = $this->subset_tag() . '+' . $this->font->postscript_name();
		$descriptor = $this->font->descriptor();
		$flags      = 4 | ( $descriptor['fixed_pitch'] ? 1 : 0 );

		$widths = array();
		foreach ( $this->glyphs as $glyph ) {
			$widths[] = $this->font->width( $glyph );
		}

		return array(
			array(
				'dict'    => '<< /Type /Font /Subtype /Type0 /BaseFont /' . $name . ' /Encoding /Identity-H /DescendantFonts [' . ( $first + 1 ) . ' 0 R] /ToUnicode ' . ( $first + 4 ) . ' 0 R >>',
				'stream'  => null,
				'length1' => false,
			),
			array(
				'dict'    => '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /' . $name
					. ' /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor ' . ( $first + 2 ) . ' 0 R'
					. ' /DW ' . $widths[0] . ' /W [0 [' . implode( ' ', $widths ) . ']] /CIDToGIDMap /Identity >>',
				'stream'  => null,
				'length1' => false,
			),
			array(
				'dict'    => '<< /Type /FontDescriptor /FontName /' . $name . ' /Flags ' . $flags
					. ' /FontBBox [' . implode( ' ', $descriptor['bbox'] ) . '] /ItalicAngle ' . self::number( $descriptor['italic_angle'] )
					. ' /Ascent ' . $descriptor['ascent'] . ' /Descent ' . $descriptor['descent'] . ' /CapHeight ' . $descriptor['cap_height']
					. ' /StemV 80 /FontFile2 ' . ( $first + 3 ) . ' 0 R >>',
				'stream'  => null,
				'length1' => false,
			),
			array(
				'dict'    => '',
				'stream'  => $this->font->subset( $this->glyphs, $this->drawn_code_points() ),
				'length1' => true,
			),
			array(
				'dict'    => '',
				'stream'  => $this->to_unicode(),
				'length1' => false,
			),
		);
	}

	/**
	 * Code point DRAWN => CID, for the subset's own cmap (the drawn code
	 * point, so a shaped presentation form maps to its own glyph).
	 *
	 * @return array<int,int>
	 */
	private function drawn_code_points(): array {
		$map = array();
		foreach ( $this->hex as $code_point => $hex ) {
			$map[ $code_point ] = (int) hexdec( $hex );
		}

		return $map;
	}

	/**
	 * The `/ToUnicode` CMap: every CID to its logical text as UTF-16BE, in
	 * blocks of at most 100 entries (the CMap syntax's limit).
	 */
	public function to_unicode(): string {
		$entries = array();
		foreach ( $this->texts as $cid => $text ) {
			if ( 0 === $cid || '' === $text ) {
				continue;
			}
			$entries[] = sprintf( '<%04X>', $cid ) . ' <' . strtoupper( bin2hex( (string) mb_convert_encoding( $text, 'UTF-16BE', 'UTF-8' ) ) ) . '>';
		}
		$body = '';
		foreach ( array_chunk( $entries, 100 ) as $chunk ) {
			$body .= count( $chunk ) . " beginbfchar\n" . implode( "\n", $chunk ) . "\nendbfchar\n";
		}

		return "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
			. "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
			. "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n"
			. "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
			. $body
			. "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
	}

	/**
	 * The six-letter subset tag PDF requires before a subset's name: derived
	 * from the font and the exact glyph list, so the same document always
	 * gets the same tag and two different subsets (almost) never share one.
	 */
	private function subset_tag(): string {
		$digest = hash( 'sha256', $this->font->postscript_name() . "\n" . implode( ',', $this->glyphs ) . "\n" . implode( "\0", $this->texts ), true );
		$tag    = '';
		for ( $i = 0; $i < 6; ++$i ) {
			$tag .= chr( 65 + ord( $digest[ $i ] ) % 26 );
		}

		return $tag;
	}

	private static function number( float $value ): string {
		if ( abs( $value ) < 0.005 ) {
			return '0';
		}

		return rtrim( rtrim( sprintf( '%.2F', $value ), '0' ), '.' );
	}
}
