<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * The PDF writer's FALLBACK CHAIN of embedded fonts: an ordered list of
 * faces (each a regular TrueType font and optionally its bold), consulted
 * for every character the standard PDF core fonts cannot draw.
 *
 * HOW A CHARACTER FINDS ITS FONT (per character, context-free, so measuring
 * and drawing can never disagree): a character Windows-1252 can encode is
 * drawn in the core font, exactly as before embedding existed -- so a
 * Latin-only document is byte-identical with or without a stack, and embeds
 * nothing. Any other character goes to the FIRST face whose regular font
 * maps it; bold text uses that face's bold font when it has one that maps
 * the character, its regular otherwise (an admin-supplied font has no bold:
 * since dt#29 the writer then SYNTHESIZES the weight -- the regular outline
 * filled and stroked, `synthesizes_bold()` -- rather than print a CJK header
 * lighter than the Latin one beside it). A character no face maps
 * is not drawable -- the writer prints a counted `?` for it, as it always has.
 *
 * Faces are fixed at construction, and so are their resource names
 * (`/E1`, `/E2`... by position: regular then bold), so the same stack always
 * names the same font the same way. Only fonts that drew something are ever
 * written into the file.
 *
 * SHAPING lives here because it depends on the fonts: Arabic text is shaped
 * (`ArabicShaper`) only into presentation forms some face actually draws.
 *
 * PHP 8.0; no WordPress functions.
 *
 * @since 3.21.0
 */
final class PdfFontStack {

	/**
	 * Invisible formatting characters: zero-width spaces/joiners, the bidi
	 * marks/embeddings/isolates, word joiner, BOM, variation selectors. They
	 * have no glyph by definition, so they are neither drawn nor counted as
	 * substitutions (ZWJ/ZWNJ still steer Arabic joining before removal).
	 */
	private const INVISIBLE = '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{FE00}-\x{FE0F}]/u';

	/** @var list<array{0:PdfEmbeddedFont,1:PdfEmbeddedFont|null}> */
	private array $faces = array();

	/** @var array<int,int> Code point => face index, or -1 for none. */
	private array $face_of = array();

	/** @var array<int,array{0:int,1:int}> Code point => [regular width, bold width]. */
	private array $widths = array();

	private ?bool $shapes = null;

	/**
	 * @param list<array{0:TrueTypeFont,1:TrueTypeFont|null}> $faces Regular and optional bold, in fallback order.
	 */
	public function __construct( array $faces ) {
		foreach ( $faces as $index => $face ) {
			$this->faces[] = array(
				new PdfEmbeddedFont( $face[0], 'E' . ( 2 * $index + 1 ) ),
				null === $face[1] ? null : new PdfEmbeddedFont( $face[1], 'E' . ( 2 * $index + 2 ) ),
			);
		}
	}

	/** Whether any face draws this code point. */
	public function covers( int $code_point ): bool {
		return $this->face( $code_point ) >= 0;
	}

	/**
	 * The font that draws a code point at a weight, or null when none does.
	 */
	public function font_for( int $code_point, bool $bold ): ?PdfEmbeddedFont {
		$face = $this->face( $code_point );
		if ( $face < 0 ) {
			return null;
		}
		$pair = $this->faces[ $face ];
		if ( $bold && null !== $pair[1] && $pair[1]->font()->covers( $code_point ) ) {
			return $pair[1];
		}

		return $pair[0];
	}

	/**
	 * Whether bold text in this code point's face has no bold font to use
	 * (the face has none, or its bold lacks the character): the writer then
	 * draws the regular outline with a synthesized weight -- filled AND
	 * stroked (text render mode 2), which thickens the strokes without
	 * changing the advance, so measuring is unaffected. A true bold face
	 * stays a named deferral for installed fonts (docs/pdf-unicode.md).
	 */
	public function synthesizes_bold( int $code_point ): bool {
		$face = $this->face( $code_point );
		if ( $face < 0 ) {
			return false;
		}
		$pair = $this->faces[ $face ];

		return null === $pair[1] || ! $pair[1]->font()->covers( $code_point );
	}

	/** A code point's advance in 1/1000 em at a weight (0 when no face draws it). */
	public function width( int $code_point, bool $bold ): int {
		if ( ! isset( $this->widths[ $code_point ] ) ) {
			$regular = $this->font_for( $code_point, false );
			$heavy   = $this->font_for( $code_point, true );

			$this->widths[ $code_point ] = array(
				null === $regular ? 0 : $regular->font()->width( $regular->font()->glyph( $code_point ) ),
				null === $heavy ? 0 : $heavy->font()->width( $heavy->font()->glyph( $code_point ) ),
			);
		}

		return $this->widths[ $code_point ][ $bold ? 1 : 0 ];
	}

	/**
	 * Arabic shaping into the presentation forms the stack can draw, then
	 * the invisible formatting characters removed (after shaping: ZWJ/ZWNJ
	 * decide joins first).
	 */
	public function prepare( string $text ): string {
		if ( ArabicShaper::applies( $text ) && $this->shapes() ) {
			$text = ArabicShaper::shape( $text, fn( int $code_point ): bool => $this->covers( $code_point ) );
		}

		return (string) preg_replace( self::INVISIBLE, '', $text );
	}

	/**
	 * Every font, in resource order (`E1`, `E2`, ...): the writer writes the
	 * ones that were used.
	 *
	 * @return list<PdfEmbeddedFont>
	 */
	public function fonts(): array {
		$all = array();
		foreach ( $this->faces as $pair ) {
			$all[] = $pair[0];
			if ( null !== $pair[1] ) {
				$all[] = $pair[1];
			}
		}

		return $all;
	}

	/** Whether shaping is worthwhile: some face draws the basic Arabic forms. */
	private function shapes(): bool {
		if ( null === $this->shapes ) {
			// Beh's four forms and the lam-alef ligature: a face that maps
			// these carries the presentation-forms block.
			$this->shapes = $this->covers( 0xFE8F ) && $this->covers( 0xFE92 ) && $this->covers( 0xFEFB );
		}

		return $this->shapes;
	}

	private function face( int $code_point ): int {
		if ( ! isset( $this->face_of[ $code_point ] ) ) {
			$found = -1;
			foreach ( $this->faces as $index => $pair ) {
				if ( $pair[0]->font()->covers( $code_point ) ) {
					$found = $index;
					break;
				}
			}
			$this->face_of[ $code_point ] = $found;
		}

		return $this->face_of[ $code_point ];
	}
}
