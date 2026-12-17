<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

/**
 * The dt#20 layout subset's one options object: HOW a `DocxWriter` document
 * is laid out, as opposed to WHAT is in it.
 *
 * Every field is a CLOSED, curated value -- never free-form user styling:
 *
 *  - `presentation`: `flat` (the document the writer has always produced: a
 *    title line, then the table) or `report` (a title PAGE -- title,
 *    provenance line and an optional introduction -- an explicit page
 *    break, then the bordered table with its header row repeating on
 *    every printed page, and an optional footer line after it).
 *  - `font` / `size`: the document-level default typeface and body size,
 *    carried by the writer's minimal styles part. Both are enum members,
 *    not strings a caller types: six Word-universal core faces, four body
 *    sizes in half-points. Arbitrary fonts, colors and imported template
 *    files stay named NON-features.
 *  - `paper`: the page size, one of PAPERS -- `a4` (the default every
 *    document had before the option existed), `letter` (US Letter),
 *    `legal` (US Legal), `a3`, `a5` and `tabloid` (11 x 17 in; Ledger is
 *    the same sheet turned landscape, which the column count decides).
 *    Members, never dimensions a caller types. Word and PDF both follow it.
 *  - `margins`: the four page margins in whole MILLIMETRES, each in
 *    MIN_MARGIN_MM..MAX_MARGIN_MM (a closed integer range; anything else
 *    reads as the 20 mm default every document had). Word and PDF both
 *    follow them; the PDF's column thresholds are derived from the usable
 *    width they leave (`PdfWriter::landscape_above()` / `max_columns()`).
 *  - `page_numbers`: the running page footer of BOTH documents, `page`
 *    ("Page n", the default) or `page_of_total` ("Page n of N"): the PDF
 *    writes the numbers itself, the Word document carries PAGE / NUMPAGES
 *    fields in a footer part that Word fills in.
 *  - `pdf_profile`: `standard` (the default: the PDF this writer has
 *    always produced), `tagged` (a tagged PDF: structure tree, /Lang,
 *    /MarkInfo -- docs/pdf-export.md) or `pdfa` (tagged AND PDF/A-2b-style:
 *    every font embedded, XMP metadata, an sRGB OutputIntent). PDF only.
 *  - `intro` / `footer`: the report flavor's optional static text. Both
 *    are length-bounded and whole-field-refused (an over-bound or
 *    wrongly-typed store reads as absent), and the WRITER escapes every
 *    byte of them at output -- this class does no escaping because it
 *    holds plain display text, exactly like the title and subtitle.
 *
 * `from_array()` is the single normalizer every read goes through
 * (admin save, stored settings, tests), so a corrupted or hand-edited
 * store degrades to the defaults instead of reaching a document. It is
 * pure and WordPress-free: the writer stays unit-testable as a bare
 * TestCase, and so does this.
 *
 * PHP 8.0; no WordPress functions.
 *
 * @since 3.3.0
 */
final class DocxLayout {

	public const PRESENTATION_FLAT   = 'flat';
	public const PRESENTATION_REPORT = 'report';

	/** The one section-boundary option: break the page between title page and data. */
	public const PRESENTATIONS = array( self::PRESENTATION_FLAT, self::PRESENTATION_REPORT );

	/**
	 * Six Word-universal core faces: metric-safe on every Word since 2007,
	 * so the default document needs no embedded or downloaded font. This
	 * list IS the feature's whole styling surface by design.
	 */
	public const FONTS = array(
		'Arial',
		'Calibri',
		'Courier New',
		'Georgia',
		'Times New Roman',
		'Verdana',
	);

	/**
	 * Body sizes in half-points: 9, 10, 11 and 12 pt. The title line keeps
	 * the writer's own fixed display size on top of whatever body size is
	 * in force; nothing here scales it.
	 */
	public const SIZES = array( 18, 20, 22, 24 );

	public const PAPER_A4      = 'a4';
	public const PAPER_LETTER  = 'letter';
	public const PAPER_LEGAL   = 'legal';
	public const PAPER_A3      = 'a3';
	public const PAPER_A5      = 'a5';
	public const PAPER_TABLOID = 'tabloid';

	/**
	 * The page sizes: A4 (210 x 297 mm), US Letter (8.5 x 11 in), US Legal
	 * (8.5 x 14 in), A3 (297 x 420 mm), A5 (148 x 210 mm) and Tabloid
	 * (11 x 17 in; turned landscape it is Ledger).
	 */
	public const PAPERS = array( self::PAPER_A4, self::PAPER_LETTER, self::PAPER_LEGAL, self::PAPER_A3, self::PAPER_A5, self::PAPER_TABLOID );

	/** The smallest and largest margin, in whole millimetres. */
	public const MIN_MARGIN_MM = 10;
	public const MAX_MARGIN_MM = 50;

	/** The margin every document had before margins were an option: 2 cm (1134 twips). */
	public const DEFAULT_MARGIN_MM = 20;

	/** The four sides, in the order `margins()` returns them. */
	public const MARGIN_SIDES = array( 'top', 'right', 'bottom', 'left' );

	public const PDF_STANDARD = 'standard';
	public const PDF_TAGGED   = 'tagged';
	public const PDF_A        = 'pdfa';

	/** The PDF profiles: the plain document, a tagged one, or tagged PDF/A-2b. */
	public const PDF_PROFILES = array( self::PDF_STANDARD, self::PDF_TAGGED, self::PDF_A );

	public const PAGE_NUMBERS_PAGE  = 'page';
	public const PAGE_NUMBERS_TOTAL = 'page_of_total';

	/** The running page footer (PDF and Word): "Page n" or "Page n of N". */
	public const PAGE_NUMBERS = array( self::PAGE_NUMBERS_PAGE, self::PAGE_NUMBERS_TOTAL );

	public const DEFAULT_PRESENTATION = self::PRESENTATION_FLAT;
	public const DEFAULT_PAPER        = self::PAPER_A4;
	public const DEFAULT_PAGE_NUMBERS = self::PAGE_NUMBERS_PAGE;
	public const DEFAULT_PDF_PROFILE  = self::PDF_STANDARD;
	public const DEFAULT_FONT         = 'Calibri';
	public const DEFAULT_SIZE         = 22;

	/**
	 * Hard byte bounds on the report flavor's static text. Bounds, not
	 * licensing: a title-page introduction rides every exported document's
	 * bytes, so its worst case must be finite. An over-bound store is not
	 * truncated here -- it is REFUSED (read as absent), the same
	 * whole-field rule the detail-title setting applies.
	 */
	public const MAX_INTRO_BYTES  = 5000;
	public const MAX_FOOTER_BYTES = 500;

	private string $presentation;

	private string $font;

	private int $size;

	private string $intro;

	private string $footer;

	private string $paper;

	private string $page_numbers;

	/** @var array{top:int,right:int,bottom:int,left:int} */
	private array $margins;

	private string $pdf_profile;

	/**
	 * @param string $presentation One of PRESENTATIONS.
	 * @param string $font         One of FONTS.
	 * @param int    $size         One of SIZES (half-points).
	 * @param string $intro        Report-flavor introduction (plain text).
	 * @param string $footer       Report-flavor footer line (plain text).
	 * @param string $paper        One of PAPERS.
	 * @param string $page_numbers One of PAGE_NUMBERS.
	 * @param array<string,mixed> $margins Millimetres per side (`top`, `right`, `bottom`,
	 *                                     `left`); a missing or out-of-range side is the default.
	 * @param string $pdf_profile  One of PDF_PROFILES.
	 */
	public function __construct(
		string $presentation = self::DEFAULT_PRESENTATION,
		string $font = self::DEFAULT_FONT,
		int $size = self::DEFAULT_SIZE,
		string $intro = '',
		string $footer = '',
		string $paper = self::DEFAULT_PAPER,
		string $page_numbers = self::DEFAULT_PAGE_NUMBERS,
		array $margins = array(),
		string $pdf_profile = self::DEFAULT_PDF_PROFILE
	) {
		$this->presentation = in_array( $presentation, self::PRESENTATIONS, true ) ? $presentation : self::DEFAULT_PRESENTATION;
		$this->font         = in_array( $font, self::FONTS, true ) ? $font : self::DEFAULT_FONT;
		$this->size         = in_array( $size, self::SIZES, true ) ? $size : self::DEFAULT_SIZE;
		$this->intro        = self::bounded_text( $intro, self::MAX_INTRO_BYTES );
		$this->footer       = self::bounded_text( $footer, self::MAX_FOOTER_BYTES );
		$this->paper        = in_array( $paper, self::PAPERS, true ) ? $paper : self::DEFAULT_PAPER;
		$this->page_numbers = in_array( $page_numbers, self::PAGE_NUMBERS, true ) ? $page_numbers : self::DEFAULT_PAGE_NUMBERS;
		$this->pdf_profile  = in_array( $pdf_profile, self::PDF_PROFILES, true ) ? $pdf_profile : self::DEFAULT_PDF_PROFILE;
		$this->margins      = array(
			'top'    => self::margin_value( $margins['top'] ?? null ),
			'right'  => self::margin_value( $margins['right'] ?? null ),
			'bottom' => self::margin_value( $margins['bottom'] ?? null ),
			'left'   => self::margin_value( $margins['left'] ?? null ),
		);
	}

	/** A margin in whole millimetres: exactly an in-range integer, otherwise the default. */
	private static function margin_value( mixed $value ): int {
		return is_int( $value ) && $value >= self::MIN_MARGIN_MM && $value <= self::MAX_MARGIN_MM ? $value : self::DEFAULT_MARGIN_MM;
	}

	/**
	 * The one normalizer every stored or submitted shape reads through.
	 * Unknown keys are ignored; every known key falls back to its default
	 * unless it arrives exactly valid -- a corrupted store can change
	 * nothing, because there is no input that produces a non-member value.
	 *
	 * @param array<string,mixed> $raw
	 */
	public static function from_array( array $raw ): self {
		$size = isset( $raw['size'] ) && is_int( $raw['size'] ) ? $raw['size'] : self::DEFAULT_SIZE;

		return new self(
			isset( $raw['presentation'] ) && is_string( $raw['presentation'] ) ? $raw['presentation'] : self::DEFAULT_PRESENTATION,
			isset( $raw['font'] ) && is_string( $raw['font'] ) ? $raw['font'] : self::DEFAULT_FONT,
			$size,
			isset( $raw['intro'] ) && is_string( $raw['intro'] ) ? $raw['intro'] : '',
			isset( $raw['footer'] ) && is_string( $raw['footer'] ) ? $raw['footer'] : '',
			isset( $raw['paper'] ) && is_string( $raw['paper'] ) ? $raw['paper'] : self::DEFAULT_PAPER,
			isset( $raw['page_numbers'] ) && is_string( $raw['page_numbers'] ) ? $raw['page_numbers'] : self::DEFAULT_PAGE_NUMBERS,
			isset( $raw['margins'] ) && is_array( $raw['margins'] ) ? $raw['margins'] : array(),
			isset( $raw['pdf_profile'] ) && is_string( $raw['pdf_profile'] ) ? $raw['pdf_profile'] : self::DEFAULT_PDF_PROFILE
		);
	}

	public function presentation(): string {
		return $this->presentation;
	}

	/** True when the document carries the report structure (title page, break, footer). */
	public function is_report(): bool {
		return self::PRESENTATION_REPORT === $this->presentation;
	}

	public function font(): string {
		return $this->font;
	}

	public function size(): int {
		return $this->size;
	}

	public function intro(): string {
		return $this->intro;
	}

	public function footer(): string {
		return $this->footer;
	}

	public function paper(): string {
		return $this->paper;
	}

	public function page_numbers(): string {
		return $this->page_numbers;
	}

	/** True when the page footer reads "Page n of N" rather than "Page n". */
	public function numbers_pages_of_total(): bool {
		return self::PAGE_NUMBERS_TOTAL === $this->page_numbers;
	}

	/**
	 * The four margins in whole millimetres.
	 *
	 * @return array{top:int,right:int,bottom:int,left:int}
	 */
	public function margins(): array {
		return $this->margins;
	}

	/**
	 * One margin in twips (1/1440 in), rounded to the nearest twip: the unit
	 * Word stores, and the one the PDF derives its points from (twips / 20)
	 * so the two documents can never disagree about a margin. 20 mm is the
	 * 1134 twips (56.7 pt) both documents always had.
	 */
	public function margin_twips( string $side ): int {
		return (int) round( ( $this->margins[ $side ] ?? self::DEFAULT_MARGIN_MM ) * 1440 / 25.4 );
	}

	/** One margin in PDF points: its twips over 20. */
	public function margin_points( string $side ): float {
		return $this->margin_twips( $side ) / 20;
	}

	public function pdf_profile(): string {
		return $this->pdf_profile;
	}

	/** True when the PDF carries a structure tree (tagged, and PDF/A which is tagged too). */
	public function is_tagged(): bool {
		return self::PDF_STANDARD !== $this->pdf_profile;
	}

	/** True when the PDF is written PDF/A-2b-style (every font embedded, XMP, OutputIntent). */
	public function is_pdfa(): bool {
		return self::PDF_A === $this->pdf_profile;
	}

	/**
	 * The normalized shape `from_array()` reads back: what the settings store.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'presentation' => $this->presentation,
			'font'         => $this->font,
			'size'         => $this->size,
			'intro'        => $this->intro,
			'footer'       => $this->footer,
			'paper'        => $this->paper,
			'page_numbers' => $this->page_numbers,
			'margins'      => $this->margins,
			'pdf_profile'  => $this->pdf_profile,
		);
	}

	/** Plain text that must fit its bound whole: over-bound reads as absent. */
	private static function bounded_text( string $text, int $max_bytes ): string {
		if ( '' === $text || strlen( $text ) > $max_bytes ) {
			return '';
		}

		return $text;
	}
}
