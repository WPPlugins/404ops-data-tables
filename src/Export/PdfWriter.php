<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * A streaming, hand-rolled PDF 1.4 writer (dt#20 P09): a titled document on
 * the layout's paper with the data as a ruled table -- the PDF half of the
 * "templated reports" item, on the same seams as the Word document and with
 * the same honesty.
 *
 * WHAT THIS IS, HONESTLY: a laid-out tabular document, not a layout engine
 * and not a general PDF library. There is no PDF library in this plugin and
 * none was added: PDF 1.4 for one shape of document -- text, rules, a grey
 * fill and one optional logo image on fixed-size pages -- is a few hundred
 * lines whose every byte this file can account for. It is also exactly why
 * the limits below are LIMITS: what the writer cannot do it refuses or
 * reports, never approximates quietly.
 *
 * FONTS AND UNICODE: Windows-1252 text uses the PDF standard core fonts
 * (Helvetica, Times, Courier; regular and bold) named by `/BaseFont` with
 * `/WinAnsiEncoding` and nothing embedded (`PdfMetrics` documents the
 * mapping from the Word layout's font names -- Calibri becomes Helvetica --
 * and carries the AFM advance widths the wrapping needs). Since dt#20's
 * Unicode slice, every other character goes to the optional embedded font
 * stack (`PdfFontStack`: subsets with `/ToUnicode`, written after the last
 * page because only then is the glyph set known), with right-to-left lines
 * reordered (`PdfBidi`) and right-aligned, and Arabic shaped
 * (`ArabicShaper`). A Windows-1252 document is byte-identical with or
 * without a stack. What no font draws becomes a visible `?` and is COUNTED
 * (`substituted()`). Without a stack the writer is the Latin-only one: every
 * character outside Windows-1252 is a counted `?`. Bold text in a face with
 * no bold font (an admin-installed CJK font) is drawn with a SYNTHESIZED
 * weight -- the regular outline filled and stroked, `PdfFontStack::
 * synthesizes_bold()` -- since dt#29. See docs/pdf-unicode.md.
 *
 * STREAMING, AND WHY MEMORY IS ONE PAGE: objects go to the sink as each page
 * completes. A PDF's cross-reference table lives at the END of the file, so
 * nothing needs revisiting: the writer counts every byte it hands the sink
 * (`$offset`), records where each object began, reserves the object numbers
 * of the catalog and the page tree up front (pages point at their parent
 * before the parent exists), and writes the tree, catalog, xref and trailer
 * last. The only rows held back are the width sample (at most SAMPLE_ROWS,
 * below); after that a page's content stream is built, deflated and written,
 * and the buffer dropped.
 *
 * BYTE-DETERMINISTIC: no /CreationDate, no /ModDate, no /Producer, no
 * object-number or ordering that depends on anything but the input, and
 * the writer reads NO clock -- the "Exported Y-m-d" provenance is the
 * caller's subtitle string, exactly as for `DocxWriter`. Page streams are
 * deflated with `gzcompress` at the FIXED level DEFLATE_LEVEL. Honest
 * caveat: the compressed bytes are a function of the input AND the zlib
 * build (zlib, zlib-ng and libdeflate may emit different valid streams for
 * the same input), so the byte-exact golden fixture is pinned with
 * compression OFF (the constructor's `$compress` flag exists for that and
 * for debugging), and compressed output is pinned to be identical
 * run-to-run on a given build. The plain and tagged documents carry no
 * /ID; the PDF/A profile must (PDF/A-2 6.1.3), and its /ID is the MD5 of
 * the file's own bytes up to the trailer -- deterministic too.
 *
 * LAYOUT (all curated, none of it input-driven):
 *  - The layout's paper (`DocxLayout::PAPERS`: A4, the default, US Letter,
 *    US Legal, A3, A5 or Tabloid), portrait, and its four margins
 *    (`DocxLayout::margins()`, 2 cm by default: the DOCX section's 1134
 *    twips; points are the twips over 20, so Word and PDF agree). Both
 *    column thresholds are DERIVED from the usable width the paper and the
 *    left and right margins leave, not tuned per paper: the WHOLE document
 *    turns landscape when an equal share of the portrait width would be
 *    under PORTRAIT_COLUMN_SHARE (`landscape_above()`), decided from the
 *    column count alone -- known at start(), before any row -- so a
 *    document never changes orientation mid-way.
 *  - A table whose equal share of the LANDSCAPE width would be under
 *    MIN_COLUMN_SHARE is REFUSED (`accepts_columns()`; start() throws)
 *    rather than squashed: below roughly 50 pt a column holds three
 *    characters and the honest answer is "choose fewer columns or export
 *    XLSX". That is 14 columns on A4 (MAX_COLUMNS) and 13 on US Letter at
 *    the default margins (`max_columns()`; docs/pdf-export.md has the
 *    table for every paper). The route turns this into a 400 before a byte
 *    exists.
 *  - The running footer is "Page n" by default, or "Page n of N" when the
 *    layout asks (`DocxLayout::page_numbers()`); both texts are the
 *    caller's localized formats (`set_page_labels()`). The total is unknown
 *    while streaming, so the "of N" footer is NOT in the page's content
 *    stream: each page's `/Contents` is an ARRAY -- its body stream, written
 *    as the page completes, and a small footer stream whose object number
 *    is reserved then and which finish() writes once the total is known
 *    (an ordinary content stream, so the text extracts like any other and
 *    its glyphs reach the embedded subsets, which are written after it).
 *    No placeholder is rewritten and nothing is buffered beyond one object
 *    number per page. `flat` presentation puts the title and
 *    provenance line above the table; `report` stands them, with the
 *    bounded introduction, on their own title page. The report footer line
 *    closes the table, as in the Word document. An optional LOGO
 *    (`set_logo()`: a JPEG or PNG `ReportImage`) stands above the title.
 *  - The header row repeats on every page (grey fill, bold); rows NEVER
 *    split across pages; cells word-wrap at their column width, break at
 *    soft hyphens and after hyphens inside a word (a visible hyphen where a
 *    soft one breaks, nothing where it does not), an over-long word is
 *    otherwise hard-split, and a row is as tall as its tallest cell.
 *  - Column widths come from a bounded, deterministic pre-scan of the
 *    header plus the first SAMPLE_ROWS rows: the longest word is a
 *    column's minimum, its average text its preferred width, and the
 *    widths are scaled proportionally to the usable width. It is a
 *    SAMPLE, not a full pass (which would force buffering every row): a
 *    later row with a longer word than the sample saw is wrapped or
 *    hard-split, never overflows or clips silently. An admin's RELATIVE
 *    widths (`set_columns()`, `ColumnFormat::weights()`) replace the
 *    derivation with shares of the usable width. Alignment is per column:
 *    numbers right, text at the start of the line, unless the admin chose.
 *  - GROUPS (`set_grouping()`, `GroupBreaks`): a full-width heading row
 *    where a run of equal group values starts -- kept on the page of the
 *    row that follows it -- and, for summed numeric columns, a bold
 *    subtotal row where it ends and a grand total after the last row.
 *  - Cell text longer than MAX_CELL_CHARS is clipped with an ellipsis, and
 *    so is a cell so tall it would not fit a page beside the header (the
 *    "never split" rule needs every row to fit one page). Both are COUNTED
 *    (`clipped()`); nothing is truncated without a number to show for it.
 *
 * PROFILES (`DocxLayout::pdf_profile()`, dt#29):
 *  - `standard`: the document above, exactly.
 *  - `tagged`: a TAGGED PDF -- a structure tree (StructTreeRoot >
 *    Document > H1, P, Figure, Table > TR > TH/TD), every drawn text run
 *    marked content with an MCID the page's ParentTree entry resolves,
 *    rules, fills, repeated header rows and page numbers marked as
 *    artifacts, `/MarkInfo << /Marked true >>`, the caller's `/Lang`, and
 *    `/DisplayDocTitle`. Structure elements are written as each page
 *    completes (a row's TR and cells at its page's end), so memory stays
 *    one page plus one reference per table row.
 *  - `pdfa`: tagged, and PDF/A-2b-style: EVERY font embedded (the core
 *    fonts are not, so all text, Latin included, is set in the embedded
 *    Noto Sans subsets -- whichever family the layout names), an XMP
 *    metadata stream (pdfaid part 2, conformance B, dc:title equal to the
 *    /Info title), an OutputIntent carrying a generated sRGB ICC profile
 *    (`IccProfile`), and a deterministic trailer /ID. Needs the font
 *    stack; start() refuses without one.
 *
 * VALUES: numbers verbatim, dates canonical, null and error states empty
 * -- through `CellText`, the SAME conversion the Word writer uses.
 *
 * STRINGS ARE INERT: every string reaches the file through `pdf_string()`
 * (backslash, parentheses and `%` escaped; control bytes cannot exist --
 * `PdfMetrics::encode` already replaced them), stream lengths are counted
 * from the bytes actually written, and no caller text is ever a name,
 * dictionary key or object number. The document title also rides /Info as a
 * UTF-16BE hex string (the only place the FULL Unicode title survives), as
 * do the logo's alternate text and the language tag (both escaped).
 *
 * PHP 8.0; no WordPress functions (unit-tested as a bare TestCase).
 *
 * @since 3.14.0
 */
final class PdfWriter {

	/** Above this many columns an A4 document is refused (`max_columns()` per paper). */
	public const MAX_COLUMNS = 14;

	/** Above this many columns an A4 document is landscape (`landscape_above()` per paper). */
	public const LANDSCAPE_ABOVE = 8;

	/**
	 * The narrowest equal share of the LANDSCAPE usable width, in points, a
	 * column may have: under it the table is refused (about three characters
	 * at body sizes). A4 landscape: 728.49 / 50 = 14.6, so 14 columns;
	 * US Letter landscape: 678.6 / 50 = 13.6, so 13.
	 */
	public const MIN_COLUMN_SHARE = 50.0;

	/**
	 * The narrowest equal share of the PORTRAIT usable width, in points:
	 * under it the whole document turns landscape. A4 portrait:
	 * 481.88 / 60 = 8.03; US Letter portrait: 498.6 / 60 = 8.31 -- 8 on both.
	 */
	public const PORTRAIT_COLUMN_SHARE = 60.0;

	/** The running footer's default text (the caller localizes it, `set_page_labels()`). */
	public const PAGE_LABEL = 'Page %1$d';

	/** The "Page n of N" footer's default text. */
	public const PAGE_OF_TOTAL_LABEL = 'Page %1$d of %2$d';

	/** Longest localized footer format accepted, in bytes; longer reads as absent. */
	private const MAX_LABEL_BYTES = 200;

	/** Rows measured (beside the header) to derive column widths. */
	public const SAMPLE_ROWS = 200;

	/** Longest cell text kept, in characters; the rest becomes an ellipsis. */
	public const MAX_CELL_CHARS = 500;

	/** The fixed deflate level for page streams. */
	public const DEFLATE_LEVEL = 6;

	/** The tallest a logo is drawn, in points (about 1.7 cm). */
	public const LOGO_MAX_HEIGHT = 48.0;

	/** The widest a logo is drawn, as a share of the usable width. */
	public const LOGO_MAX_WIDTH_SHARE = 0.4;

	/** The language tag a tagged document carries when the caller names none. */
	public const DEFAULT_LANGUAGE = 'en';

	/** A4 in points (210 x 297 mm). */
	private const PAGE_SHORT = 595.28;
	private const PAGE_LONG  = 841.89;

	/**
	 * Each paper's short and long side in points (1/72 in): A4 (210 x 297
	 * mm), US Letter (8.5 x 11 in), US Legal (8.5 x 14 in), A3 (297 x 420
	 * mm), A5 (148 x 210 mm) and Tabloid (11 x 17 in). The millimetre sizes
	 * are mm x 72 / 25.4, rounded to two decimals.
	 */
	private const PAPER_SIZES = array(
		DocxLayout::PAPER_A4      => array( self::PAGE_SHORT, self::PAGE_LONG ),
		DocxLayout::PAPER_LETTER  => array( 612.0, 792.0 ),
		DocxLayout::PAPER_LEGAL   => array( 612.0, 1008.0 ),
		DocxLayout::PAPER_A3      => array( 841.89, 1190.55 ),
		DocxLayout::PAPER_A5      => array( 419.53, 595.28 ),
		DocxLayout::PAPER_TABLOID => array( 792.0, 1224.0 ),
	);

	/** 2 cm: the default margin on every side (the DOCX section's 1134 twips). */
	public const MARGIN = 56.7;

	private const PAD_X = 4.0;
	private const PAD_Y = 3.0;

	/** Line height as a multiple of the font size. */
	private const LEADING = 1.2;

	/** Baseline distance below a line box's top, as a multiple of the size. */
	private const BASELINE = 0.95;

	private const TITLE_SIZE  = 16.0;
	private const FOOTER_SIZE = 9.0;

	/**
	 * Slack, in 1/1000 em, on every wrap limit: absorbs the sub-hundredth-of-a-
	 * point the width rounding removes so a word sized exactly to its column
	 * is not split by float noise. About 0.02 pt at body sizes; no visual effect.
	 */
	private const WRAP_SLACK = 2.0;

	/** Narrowest a column may be: two paddings and a glyph or two. */
	private const MIN_COLUMN = 20.0;

	/**
	 * Marks every line of a right-to-left paragraph between `wrap()` and
	 * `line_ops()` (U+200F RIGHT-TO-LEFT MARK: invisible, and removed from all
	 * input by `PdfFontStack::prepare()`, so any one present is the writer's).
	 */
	private const RTL_LINE = "\u{200F}";

	/** The clip ellipsis (Windows-1252 0x85 in the core fonts). */
	private const ELLIPSIS = "\u{2026}";

	/** SOFT HYPHEN: a break opportunity, drawn as a hyphen only where a line breaks at it. */
	private const SHY = "\u{00AD}";

	/** Synthesized bold: the stroke width as a share of the font size. */
	private const SYNTHETIC_BOLD = 0.03;

	/** The page's graphics defaults (hairline grey rules); restored after anything that changes them. */
	private const PAGE_STATE = '0.5 w 0.6 G';

	private const OBJ_CATALOG = 1;
	private const OBJ_PAGES   = 2;
	private const OBJ_FONT    = 3; // Regular; bold is 4. PDF/A: the XMP metadata and the OutputIntent.
	private const OBJ_INFO    = 5;
	private const OBJ_FIRST   = 6;

	private string $title;

	private string $subtitle;

	private DocxLayout $layout;

	private bool $compress;

	/** The embedded fallback fonts; null is the Latin-only writer (a counted `?` for the rest). */
	private ?PdfFontStack $fonts;

	/** @var array{0:array<string,int>,1:array<string,int>} Per-character widths, regular and bold. */
	private array $char_widths = array( array(), array() );

	/** @var array{0:array<string,array{0:string|null,1:string}>,1:array<string,array{0:string|null,1:string}>} Per-character drawing (glyph_for()), regular and bold. */
	private array $glyph_cache = array( array(), array() );

	/** @var callable(string):void|null */
	private $sink = null;

	private int $offset = 0;

	/** @var array<int,int> Object number => byte offset of `N 0 obj`. */
	private array $offsets = array();

	private int $next_object = self::OBJ_FIRST;

	/** @var list<int> Page object numbers, in order. */
	private array $kids = array();

	private int $substituted = 0;

	private int $clipped = 0;

	private string $page_label = self::PAGE_LABEL;

	private string $total_label = self::PAGE_OF_TOTAL_LABEL;

	/** @var list<array{0:int,1:int}> "Page n of N" mode: [reserved footer object, page number] per page. */
	private array $deferred_footers = array();

	private bool $landscape = false;

	private float $page_w = self::PAGE_SHORT;

	private float $page_h = self::PAGE_LONG;

	private float $m_top = self::MARGIN;

	private float $m_right = self::MARGIN;

	private float $m_bottom = self::MARGIN;

	private float $m_left = self::MARGIN;

	private float $size = 11.0;

	/** @var array<int,int> */
	private array $w_regular = array();

	/** @var array<int,int> */
	private array $w_bold = array();

	/** The page resource names of the regular and bold text fonts: the core fonts, or (PDF/A) the embedded Noto Sans. */
	private string $font_regular = 'F1';

	private string $font_bold = 'F2';

	/** PDF/A: nothing is drawn in a core font. */
	private bool $embed_all = false;

	private bool $tagged = false;

	private string $language = self::DEFAULT_LANGUAGE;

	/** @var \HashContext|null PDF/A: the running MD5 of the file, for the trailer /ID. */
	private $digest = null;

	// Report content.
	/** @var list<ColumnFormat> */
	private array $formats = array();

	private ?ReportImage $logo = null;

	private string $logo_alt = '';

	private int $logo_object = 0;

	private ?GroupBreaks $groups = null;

	/** @var array{lines:list<string>,height:float}|null A group heading waiting for the row it is kept with. */
	private ?array $pending_heading = null;

	// Page state.
	private bool $page_open = false;

	private int $page_no = 0;

	private string $ops = '';

	private float $y = 0.0;

	private bool $header_on_page = false;

	// Table state.
	/** @var list<string> Encoded, clipped header labels. */
	private array $labels = array();

	/** @var list<bool> Whether each header label was already clipped by the character limit. */
	private array $label_clipped = array();

	/**
	 * Items held for the width sample: data rows, and the group headings and
	 * summary rows between them, in order.
	 *
	 * @var list<array{kind:string,cells:list<string>,clipped:list<bool>,aligns:list<string>}>
	 */
	private array $sample = array();

	/** Data rows in the sample (the headings and summaries are not counted). */
	private int $sample_rows = 0;

	/** Set by prepare_cell(): the cell it just prepared hit the character limit. */
	private bool $cell_clipped = false;

	private bool $laid = false;

	private bool $started = false;

	private int $rows = 0;

	/** @var list<float> */
	private array $col_x = array();

	/** @var list<float> */
	private array $col_w = array();

	/** @var list<float> Wrap limits per column, in 1/1000 em units. */
	private array $limits = array();

	/** @var list<list<string>> */
	private array $header_lines = array();

	private float $header_h = 0.0;

	private int $max_data_lines = 1;

	// Tagged-PDF state (docs/pdf-export.md, "Tagged PDF").
	private int $obj_struct_root = 0;

	private int $obj_document = 0;

	private int $obj_parent_tree = 0;

	private int $obj_table = 0;

	/** @var list<int> The Document element's children, in reading order. */
	private array $doc_kids = array();

	/** The Table element's children: ` N 0 R` per TR, held as text (one reference per row). */
	private string $table_kids = '';

	/** @var array<int,array{type:string,alt:string,mcrs:list<array{0:int,1:int}>,bbox?:string}> Front-matter elements: [page index, MCID] per drawn line. */
	private array $blocks = array();

	/** @var list<int> This page: MCID => the structure element it belongs to. */
	private array $page_parents = array();

	/** @var list<array{tr:int,cells:list<array{obj:int,type:string,mcid:int|null,attrs:string}>}> This page's table rows, written at its end. */
	private array $page_rows = array();

	/** The ParentTree's `/Nums` body: ` i N 0 R` per page. */
	private string $parent_nums = '';

	/** Whether the first header row was tagged (repeats are artifacts). */
	private bool $header_tagged = false;

	/**
	 * @param string          $title    The document's title (typically the table name).
	 * @param string          $subtitle The provenance line under the title (typically the
	 *                                  export date) -- an input like any other: the writer
	 *                                  reads no clock.
	 * @param DocxLayout|null $layout   The layout in force: presentation (flat/report), the
	 *                                  font (mapped to a PDF core family by `PdfMetrics`),
	 *                                  body size, paper, margins, profile, and the report
	 *                                  intro/footer. Null reads as the default layout.
	 * @param bool              $compress Deflate page streams (default). Off, streams are
	 *                                    written as-is: the golden fixtures and debugging.
	 * @param PdfFontStack|null $fonts    Embedded fonts for what the core fonts cannot
	 *                                    draw (`PdfFontStack`); null keeps the Latin-only
	 *                                    writer: every such character a counted `?`.
	 */
	public function __construct( string $title, string $subtitle = '', ?DocxLayout $layout = null, bool $compress = true, ?PdfFontStack $fonts = null ) {
		$this->title    = $title;
		$this->subtitle = $subtitle;
		$this->layout   = $layout ?? new DocxLayout();
		$this->compress = $compress;
		$this->fonts    = $fonts;
	}

	/** Whether a table with this many columns can be laid out at all on this paper (default margins). */
	public static function accepts_columns( int $columns, string $paper = DocxLayout::PAPER_A4 ): bool {
		return $columns >= 1 && $columns <= self::max_columns( $paper );
	}

	/** The most columns a table may have on this paper at the default margins: its landscape width over MIN_COLUMN_SHARE. */
	public static function max_columns( string $paper = DocxLayout::PAPER_A4 ): int {
		return (int) floor( ( self::paper_size( $paper )[1] - 2 * self::MARGIN ) / self::MIN_COLUMN_SHARE );
	}

	/** Above this many columns a document on this paper is landscape (default margins): its portrait width over PORTRAIT_COLUMN_SHARE. */
	public static function landscape_above( string $paper = DocxLayout::PAPER_A4 ): int {
		return (int) floor( ( self::paper_size( $paper )[0] - 2 * self::MARGIN ) / self::PORTRAIT_COLUMN_SHARE );
	}

	/** `max_columns()` for a whole layout: its paper AND its left and right margins. */
	public static function max_columns_for( DocxLayout $layout ): int {
		return (int) floor( ( self::paper_size( $layout->paper() )[1] - $layout->margin_points( 'left' ) - $layout->margin_points( 'right' ) ) / self::MIN_COLUMN_SHARE );
	}

	/** `landscape_above()` for a whole layout: its paper AND its left and right margins. */
	public static function landscape_above_for( DocxLayout $layout ): int {
		return (int) floor( ( self::paper_size( $layout->paper() )[0] - $layout->margin_points( 'left' ) - $layout->margin_points( 'right' ) ) / self::PORTRAIT_COLUMN_SHARE );
	}

	/** `accepts_columns()` for a whole layout. */
	public static function accepts_columns_for( int $columns, DocxLayout $layout ): bool {
		return $columns >= 1 && $columns <= self::max_columns_for( $layout );
	}

	/**
	 * A paper's [short, long] side in points; an unknown name is A4 (the layout never passes one).
	 *
	 * @return array{0:float,1:float}
	 */
	public static function paper_size( string $paper ): array {
		return self::PAPER_SIZES[ $paper ] ?? self::PAPER_SIZES[ DocxLayout::PAPER_A4 ];
	}

	/**
	 * The running footer's texts, localized by the caller (the writer calls
	 * no translation function): `%1$d` is the page number, `%2$d` the total,
	 * `%%` a literal percent sign. A format missing its placeholder (or over
	 * MAX_LABEL_BYTES) is ignored and the English default stays: a broken
	 * translation cannot take the page numbers off the page. Before start().
	 */
	public function set_page_labels( string $page, string $page_of_total ): void {
		$this->before_start();
		if ( strlen( $page ) <= self::MAX_LABEL_BYTES && str_contains( $page, '%1$d' ) ) {
			$this->page_label = $page;
		}
		if ( strlen( $page_of_total ) <= self::MAX_LABEL_BYTES && str_contains( $page_of_total, '%1$d' ) && str_contains( $page_of_total, '%2$d' ) ) {
			$this->total_label = $page_of_total;
		}
	}

	/**
	 * Per-column alignment, relative width and summing (`ColumnFormat`), one
	 * per label passed to start(). Without it every column is `auto`: widths
	 * derived, numbers (typed `num` cells) right-aligned. Before start().
	 *
	 * @param list<ColumnFormat> $formats
	 */
	public function set_columns( array $formats ): void {
		$this->before_start();
		$this->formats = $formats;
	}

	/**
	 * A logo above the title (`ReportImage`, already validated), at most
	 * LOGO_MAX_HEIGHT tall and LOGO_MAX_WIDTH_SHARE of the usable width, its
	 * aspect kept. $alt is its alternate text (the tagged profiles' /Alt).
	 * Before start().
	 */
	public function set_logo( ReportImage $image, string $alt ): void {
		$this->before_start();
		$this->logo     = $image;
		$this->logo_alt = $alt;
	}

	/** Group breaks and subtotals (`GroupBreaks`, over the same columns). Before start(). */
	public function set_grouping( GroupBreaks $groups ): void {
		$this->before_start();
		$this->groups = $groups;
	}

	/**
	 * The document language for the tagged profiles' `/Lang` (a BCP 47 tag
	 * such as `en-GB`); anything that is not tag-shaped keeps the default
	 * `en`. Before start().
	 */
	public function set_language( string $tag ): void {
		$this->before_start();
		if ( 1 === preg_match( '/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{1,8}){0,4}\z/', $tag ) ) {
			$this->language = $tag;
		}
	}

	/**
	 * Opens the document against a byte sink: the file header, the fonts and
	 * info dictionary, and the front matter (title lines, or the report
	 * flavor's title page). The table's header row is placed with the first
	 * rows, once the column widths are known.
	 *
	 * @param callable(string):void $sink
	 * @param list<string>          $labels Header labels, one per column.
	 * @throws \InvalidArgumentException When the column count is not accepted, the column
	 *                                   formats do not match it, or PDF/A has no font stack.
	 */
	public function start( callable $sink, array $labels ): void {
		$columns = count( $labels );
		$paper   = $this->layout->paper();
		if ( ! self::accepts_columns_for( $columns, $this->layout ) ) {
			throw new \InvalidArgumentException( 'A PDF table takes 1 to ' . (int) self::max_columns_for( $this->layout ) . ' columns on this paper.' );
		}
		if ( array() !== $this->formats && count( $this->formats ) !== $columns ) {
			throw new \InvalidArgumentException( 'One column format per label.' );
		}
		if ( $this->layout->is_pdfa() && ( null === $this->fonts || ! $this->fonts->covers( 0x41 ) || ! $this->fonts->covers( 0x20AC ) ) ) {
			throw new \InvalidArgumentException( 'A PDF/A document embeds every font: it needs the embedded font stack.' );
		}
		if ( array() === $this->formats ) {
			$this->formats = array_fill( 0, $columns, new ColumnFormat() );
		}
		$size            = self::paper_size( $paper );
		$this->sink      = $sink;
		$this->landscape = $columns > self::landscape_above_for( $this->layout );
		$this->page_w    = $this->landscape ? $size[1] : $size[0];
		$this->page_h    = $this->landscape ? $size[0] : $size[1];
		$this->m_top     = $this->layout->margin_points( 'top' );
		$this->m_right   = $this->layout->margin_points( 'right' );
		$this->m_bottom  = $this->layout->margin_points( 'bottom' );
		$this->m_left    = $this->layout->margin_points( 'left' );
		$this->size      = $this->layout->size() / 2;
		$this->tagged    = $this->layout->is_tagged();
		$this->embed_all = $this->layout->is_pdfa();
		$family          = PdfMetrics::core_family_for( $this->layout->font() );
		$this->w_regular = PdfMetrics::widths( $family, false );
		$this->w_bold    = PdfMetrics::widths( $family, true );
		$this->started   = true;
		if ( $this->embed_all && null !== $this->fonts ) {
			$regular = $this->fonts->font_for( 0x41, false );
			$bold    = $this->fonts->font_for( 0x41, true );
			if ( null !== $regular && null !== $bold ) {
				$this->font_regular = $regular->resource();
				$this->font_bold    = $bold->resource();
			}
			$this->digest = hash_init( 'md5' );
		}

		foreach ( $labels as $label ) {
			$this->labels[]        = $this->prepare_cell( $label );
			$this->label_clipped[] = $this->cell_clipped;
		}

		// The second line is a binary comment: it marks the file as binary
		// for transfer tools, as the specification recommends.
		$this->emit( "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n" );
		if ( $this->embed_all ) {
			$this->stream_raw( self::OBJ_FONT, '/Type /Metadata /Subtype /XML', $this->xmp(), '' );
			$icc = $this->next_object++;
			$this->object( self::OBJ_FONT + 1, '<< /Type /OutputIntent /S /GTS_PDFA1 /OutputConditionIdentifier ' . self::pdf_string( IccProfile::DESCRIPTION ) . ' /Info ' . self::pdf_string( IccProfile::DESCRIPTION ) . ' /DestOutputProfile ' . $icc . ' 0 R >>' );
			$this->stream_object( $icc, IccProfile::srgb(), false, '/N 3' );
		} else {
			$this->object( self::OBJ_FONT, self::font_dict( PdfMetrics::base_font( $family, false ) ) );
			$this->object( self::OBJ_FONT + 1, self::font_dict( PdfMetrics::base_font( $family, true ) ) );
		}
		$this->object( self::OBJ_INFO, '<< /Title <' . self::utf16_hex( $this->info_title() ) . '> >>' );
		if ( $this->tagged ) {
			$this->obj_struct_root = $this->next_object++;
			$this->obj_document    = $this->next_object++;
			$this->obj_parent_tree = $this->next_object++;
		}
		if ( null !== $this->logo ) {
			$this->write_logo_objects( $this->logo );
		}

		$this->front_matter();
	}

	/**
	 * One data row. $cells is aligned with the labels passed to start();
	 * each entry is `TypeCaster::export_cell()`'s shape or null.
	 *
	 * @param list<array{t:string,v:string|int}|null> $cells
	 */
	public function row( array $cells ): void {
		if ( ! $this->started ) {
			throw new \LogicException( 'start() was not called' );
		}
		if ( count( $cells ) !== count( $this->labels ) ) {
			throw new \LogicException( 'A row must carry one cell per column.' );
		}
		if ( null !== $this->groups ) {
			foreach ( $this->groups->before( $cells ) as $event ) {
				$this->group_event( $event );
			}
		}
		$prepared = array();
		$clipped  = array();
		$aligns   = array();
		foreach ( $cells as $column => $cell ) {
			$prepared[] = $this->prepare_cell( CellText::of( $cell ) );
			$clipped[]  = $this->cell_clipped;
			$aligns[]   = $this->formats[ $column ]->resolved( null !== $cell && 'num' === $cell['t'] );
		}
		++$this->rows;
		$this->item(
			array(
				'kind'    => 'row',
				'cells'   => $prepared,
				'clipped' => $clipped,
				'aligns'  => $aligns,
			)
		);
	}

	/** Places what is pending, closes the last page and writes the file's tail. */
	public function finish(): void {
		if ( ! $this->started ) {
			throw new \LogicException( 'start() was not called' );
		}
		if ( null !== $this->groups ) {
			foreach ( $this->groups->finish() as $event ) {
				$this->group_event( $event );
			}
		}
		if ( ! $this->laid ) {
			$this->lay_out();
		}
		if ( ! $this->header_on_page || ! $this->page_open ) {
			// A table with no rows still shows its header (the Word writer's
			// behaviour too), and a report whose title page is the last page
			// still needs the table's page.
			$this->ensure_page_for( $this->header_h );
		}
		$footer = $this->layout->is_report() ? $this->layout->footer() : '';
		if ( '' !== $footer ) {
			$lines = $this->wrap( $this->prepare_text( $footer ), false, self::FOOTER_SIZE, $this->usable_width() );
			$this->flow( $lines, false, self::FOOTER_SIZE, '0.35 g', 0.0, 12.0, $this->block( 'P' ) );
		}
		if ( $this->page_open ) {
			$this->end_page();
		}

		// "Page n of N": the total is known now. Each page's reserved footer
		// stream is written BEFORE the embedded fonts, so the glyphs it draws
		// are in the subsets and their /ToUnicode maps.
		$total = count( $this->kids );
		foreach ( $this->deferred_footers as $deferred ) {
			$this->stream_object( $deferred[0], $this->footer_ops( $this->page_label_text( $deferred[1], $total ) ), false );
		}

		$embedded = $this->write_embedded_fonts();
		$xobjects = 0 === $this->logo_object ? '' : ' /XObject << /Im1 ' . $this->logo_object . ' 0 R >>';
		$core     = $this->embed_all ? '' : '/F1 ' . self::OBJ_FONT . ' 0 R /F2 ' . ( self::OBJ_FONT + 1 ) . ' 0 R';
		$this->object(
			self::OBJ_PAGES,
			'<< /Type /Pages /Kids [' . implode( ' ', array_map( static fn( int $n ): string => $n . ' 0 R', $this->kids ) ) . '] /Count ' . count( $this->kids )
				. ' /MediaBox [0 0 ' . self::n( $this->page_w ) . ' ' . self::n( $this->page_h ) . ']'
				. ' /Resources << /Font << ' . ltrim( $core . $embedded ) . ' >>' . $xobjects . ' >> >>'
		);
		$catalog = '';
		if ( $this->tagged ) {
			$this->write_structure();
			$catalog = ' /MarkInfo << /Marked true >> /StructTreeRoot ' . $this->obj_struct_root . ' 0 R /Lang ' . self::pdf_string( $this->language )
				. ' /ViewerPreferences << /DisplayDocTitle true >>';
		}
		if ( $this->embed_all ) {
			$catalog .= ' /Metadata ' . self::OBJ_FONT . ' 0 R /OutputIntents [' . ( self::OBJ_FONT + 1 ) . ' 0 R]';
		}
		$this->object( self::OBJ_CATALOG, '<< /Type /Catalog /Pages ' . self::OBJ_PAGES . ' 0 R' . $catalog . ' >>' );

		$size   = $this->next_object;
		$xref   = $this->offset;
		$tables = "xref\n0 " . $size . "\n0000000000 65535 f \n";
		for ( $number = 1; $number < $size; ++$number ) {
			$tables .= sprintf( "%010d 00000 n \n", $this->offsets[ $number ] ?? 0 );
		}
		$id = '';
		if ( null !== $this->digest ) {
			// The MD5 of every byte before the trailer: the file names itself.
			hash_update( $this->digest, $tables );
			$hex          = strtoupper( hash_final( $this->digest ) );
			$this->digest = null;
			$id           = ' /ID [<' . $hex . '> <' . $hex . '>]';
		}
		$this->emit(
			$tables . "trailer\n<< /Size " . $size . ' /Root ' . self::OBJ_CATALOG . ' 0 R /Info ' . self::OBJ_INFO . ' 0 R' . $id . " >>\nstartxref\n" . $xref . "\n%%EOF\n"
		);
		$this->sink    = null;
		$this->started = false;
	}

	/** Characters replaced by a visible `?` (outside Windows-1252, or not text). */
	public function substituted(): int {
		return $this->substituted;
	}

	/** Cells whose text was clipped with an ellipsis. */
	public function clipped(): int {
		return $this->clipped;
	}

	/** Data rows accepted so far. */
	public function rows(): int {
		return $this->rows;
	}

	/** Pages written so far (the final count after finish()). */
	public function pages(): int {
		return count( $this->kids );
	}

	/** Whether the document is landscape (decided from the column count). */
	public function is_landscape(): bool {
		return $this->landscape;
	}

	/**
	 * A PDF literal string for cp1252 text: `(` ... `)` with the delimiters
	 * and backslash escaped, `%` and any control byte written as octal
	 * escapes so no byte of caller text can end the string, open a comment
	 * or look like structure. (The encoder has already removed control
	 * bytes; this is the writer's own last line of defence.)
	 */
	public static function pdf_string( string $bytes ): string {
		$out = '';
		$len = strlen( $bytes );
		for ( $i = 0; $i < $len; ++$i ) {
			$code = ord( $bytes[ $i ] );
			if ( 0x5C === $code || 0x28 === $code || 0x29 === $code ) {
				$out .= '\\' . $bytes[ $i ];
			} elseif ( $code < 0x20 || 0x7F === $code || 0x25 === $code ) {
				$out .= sprintf( '\\%03o', $code );
			} else {
				$out .= $bytes[ $i ];
			}
		}

		return '(' . $out . ')';
	}

	private function before_start(): void {
		if ( $this->started ) {
			throw new \LogicException( 'Set the document options before start().' );
		}
	}

	private function usable_width(): float {
		return $this->page_w - $this->m_left - $this->m_right;
	}

	// --- Front matter -----------------------------------------------------

	private function front_matter(): void {
		$usable = $this->usable_width();
		$this->begin_page();

		if ( null !== $this->logo ) {
			$this->draw_logo( $this->logo, $usable );
		}
		$this->flow( $this->wrap( $this->prepare_text( $this->title ), true, self::TITLE_SIZE, $usable ), true, self::TITLE_SIZE, '0 g', 0.0, 6.0, $this->block( 'H1' ) );
		if ( '' !== $this->subtitle ) {
			$this->flow( $this->wrap( $this->prepare_text( $this->subtitle ), false, $this->size, $usable ), false, $this->size, '0.35 g', 0.0, 12.0, $this->block( 'P' ) );
		}
		if ( $this->layout->is_report() ) {
			if ( '' !== $this->layout->intro() ) {
				$this->flow( $this->wrap( $this->prepare_text( $this->layout->intro() ), false, $this->size, $usable ), false, $this->size, '0 g', 0.0, 0.0, $this->block( 'P' ) );
			}
			// The title page ENDS here; the table starts on a fresh page.
			$this->end_page();
		}
	}

	/** The logo at the top left of the first page, the cursor moved below it. */
	private function draw_logo( ReportImage $logo, float $usable ): void {
		list( $width, $height ) = $logo->fit( $usable * self::LOGO_MAX_WIDTH_SHARE, self::LOGO_MAX_HEIGHT );
		$bottom                 = $this->y - $height;
		$draw                   = 'q ' . self::n( $width ) . ' 0 0 ' . self::n( $height ) . ' ' . self::n( $this->m_left ) . ' ' . self::n( $bottom ) . " cm /Im1 Do Q\n";
		if ( $this->tagged ) {
			$figure                          = $this->block( 'Figure', '' === trim( $this->logo_alt ) ? $this->title : $this->logo_alt );
			$this->blocks[ $figure ]['bbox'] = self::n( $this->m_left ) . ' ' . self::n( $bottom ) . ' ' . self::n( $this->m_left + $width ) . ' ' . self::n( $this->y );
			$draw                            = $this->marked( 'Figure', $figure ) . $draw . "EMC\n";
		}
		$this->ops .= $draw;
		$this->y    = $bottom - 8.0;
	}

	/** Writes the logo's image XObject (and its soft mask) once, at start(). */
	private function write_logo_objects( ReportImage $logo ): void {
		$image             = $logo->pdf_xobject();
		$this->logo_object = $this->next_object++;
		$smask             = '';
		if ( null !== $image['smask'] ) {
			$mask  = $this->next_object++;
			$smask = ' /SMask ' . $mask . ' 0 R';
			$this->stream_raw( $mask, $image['smask']['dict'], $image['smask']['data'], $image['smask']['filter'] );
		}
		$this->stream_raw( $this->logo_object, $image['dict'] . $smask, $image['data'], $image['filter'] );
	}

	// --- Column widths and rows -------------------------------------------

	/**
	 * Takes one table item (a data row, a group heading or a summary row):
	 * held for the width sample until SAMPLE_ROWS data rows are in, placed
	 * directly after that.
	 *
	 * @param array{kind:string,cells:list<string>,clipped:list<bool>,aligns:list<string>} $item
	 */
	private function item( array $item ): void {
		if ( ! $this->laid ) {
			$this->sample[] = $item;
			if ( 'row' === $item['kind'] && ++$this->sample_rows >= self::SAMPLE_ROWS ) {
				$this->lay_out();
			}
			return;
		}
		$this->place_item( $item );
	}

	/**
	 * A group event from `GroupBreaks`, as a table item: the heading's text
	 * prepared like any cell, a summary row's cells aligned like their
	 * columns' numbers.
	 *
	 * @param array{kind:string,text:string,cells:list<string>,sums:array<int,string>} $event
	 */
	private function group_event( array $event ): void {
		if ( GroupBreaks::HEADING === $event['kind'] ) {
			$this->item(
				array(
					'kind'    => GroupBreaks::HEADING,
					'cells'   => array( $this->prepare_cell( $event['text'] ) ),
					'clipped' => array( $this->cell_clipped ),
					'aligns'  => array( ColumnFormat::ALIGN_LEFT ),
				)
			);
			return;
		}
		$cells   = array();
		$clipped = array();
		$aligns  = array();
		foreach ( $event['cells'] as $column => $text ) {
			$cells[]   = $this->prepare_cell( $text );
			$clipped[] = $this->cell_clipped;
			$aligns[]  = $this->formats[ $column ]->resolved( $this->formats[ $column ]->summed() );
		}
		$this->item(
			array(
				'kind'    => $event['kind'],
				'cells'   => $cells,
				'clipped' => $clipped,
				'aligns'  => $aligns,
			)
		);
	}

	/** Derives the column widths from the sample, places the header and flushes the sample. */
	private function lay_out(): void {
		$columns = count( $this->labels );
		$usable  = $this->usable_width();
		$scale   = $this->size / 1000;
		$floor   = max( self::MIN_COLUMN, 2 * self::PAD_X );
		$weights = ColumnFormat::weights( $this->formats );

		if ( null !== $weights ) {
			// The admin's relative widths: shares of the usable width.
			$sum    = array_sum( $weights );
			$widths = array();
			foreach ( $weights as $weight ) {
				$widths[] = max( $floor, $usable * $weight / $sum );
			}
		} else {
			$mins  = array();
			$prefs = array();
			for ( $column = 0; $column < $columns; ++$column ) {
				$min = $this->longest_word( $this->labels[ $column ], true );
				$sum = 0;
				foreach ( $this->sample as $item ) {
					if ( GroupBreaks::HEADING === $item['kind'] ) {
						continue;
					}
					$bold = 'row' !== $item['kind'];
					$min  = max( $min, $this->longest_word( $item['cells'][ $column ], $bold ) );
					if ( ! $bold ) {
						$sum += $this->measure( str_replace( "\n", ' ', $item['cells'][ $column ] ), false );
					}
				}
				$average = $this->sample_rows > 0 ? $sum / $this->sample_rows : 0;
				$mins[]  = max( $floor, $min * $scale + 2 * self::PAD_X );
				$prefs[] = max( $mins[ $column ], $average * $scale + 2 * self::PAD_X );
			}

			$sum_min  = array_sum( $mins );
			$sum_pref = array_sum( $prefs );
			if ( $sum_min >= $usable ) {
				// Even the longest words do not fit: the over-long ones hard-split.
				$widths = self::fair_share( $mins, $usable );
			} elseif ( $sum_pref <= $usable ) {
				$widths = array();
				foreach ( $prefs as $pref ) {
					$widths[] = $pref * $usable / $sum_pref;
				}
			} else {
				$widths = array();
				foreach ( $mins as $column => $min ) {
					$widths[] = $min + ( $prefs[ $column ] - $min ) * ( $usable - $sum_min ) / ( $sum_pref - $sum_min );
				}
			}
		}

		// Two decimals per column, ROUNDED DOWN, the last absorbing the
		// remainder so the table's right edge is exactly the margin. Down,
		// because a column sized to its longest word must still hold that
		// word: rounding up-or-down could shave a hair off and split "Column".
		// (The wrap limit carries WRAP_SLACK for the same float-noise reason.)
		$x     = $this->m_left;
		$taken = 0.0;
		$last  = $columns - 1;
		foreach ( $widths as $column => $width ) {
			$width  = $column === $last ? round( $usable - $taken, 2 ) : floor( $width * 100 ) / 100;
			$taken += $width;

			$this->col_x[]  = $x;
			$this->col_w[]  = $width;
			$this->limits[] = ( $width - 2 * self::PAD_X ) * 1000 / $this->size + self::WRAP_SLACK;
			$x             += $width;
		}

		// The header row, capped so a page always holds it plus a row.
		$body_h     = $this->page_h - $this->m_top - $this->m_bottom;
		$leading    = $this->size * self::LEADING;
		$header_max = max( 1, (int) floor( ( $body_h * 0.25 - 2 * self::PAD_Y ) / $leading ) );
		$most       = 1;
		foreach ( $this->labels as $column => $label ) {
			$lines = $this->cap_lines( $this->wrap( $label, true, $this->size, $this->col_w[ $column ] - 2 * self::PAD_X ), $header_max, true, $this->limits[ $column ], ! $this->label_clipped[ $column ] );

			$this->header_lines[] = $lines;
			$most                 = max( $most, count( $lines ) );
		}
		$this->header_h       = 2 * self::PAD_Y + $most * $leading;
		$this->max_data_lines = max( 1, (int) floor( ( $body_h - $this->header_h - 2 * self::PAD_Y ) / $leading ) );
		$this->laid           = true;

		$sample            = $this->sample;
		$this->sample      = array();
		$this->sample_rows = 0;
		foreach ( $sample as $item ) {
			$this->place_item( $item );
		}
	}

	/**
	 * Fair-share narrowing when even the longest words do not fit: every
	 * column whose minimum is at or under an equal share keeps its whole
	 * minimum (no word in it splits), and what remains is shared equally by
	 * the rest -- so it is the over-long words that hard-split, not the short
	 * ones in their neighbours. Deterministic, sums exactly to the usable
	 * width, and never narrower than usable/columns (52 pt at the widest).
	 *
	 * @param list<float> $mins
	 * @return list<float>
	 */
	private static function fair_share( array $mins, float $usable ): array {
		$fixed   = array();
		$share   = $usable / count( $mins );
		$columns = count( $mins );
		for ( $pass = 0; $pass <= $columns; ++$pass ) {
			$taken = 0.0;
			foreach ( $fixed as $width ) {
				$taken += $width;
			}
			$share   = ( $usable - $taken ) / max( 1, count( $mins ) - count( $fixed ) );
			$changed = false;
			foreach ( $mins as $column => $min ) {
				if ( ! isset( $fixed[ $column ] ) && $min <= $share ) {
					$fixed[ $column ] = $min;
					$changed          = true;
				}
			}
			if ( ! $changed ) {
				break;
			}
		}
		$widths = array();
		foreach ( $mins as $column => $unused ) {
			$widths[] = $fixed[ $column ] ?? $share;
		}

		return $widths;
	}

	/**
	 * Places one table item once the widths are known. A group heading is
	 * held until the next item, and the two are placed on one page together
	 * (a heading never ends a page alone).
	 *
	 * @param array{kind:string,cells:list<string>,clipped:list<bool>,aligns:list<string>} $item
	 */
	private function place_item( array $item ): void {
		$leading = $this->size * self::LEADING;
		if ( GroupBreaks::HEADING === $item['kind'] ) {
			$limit                 = ( $this->usable_width() - 2 * self::PAD_X ) * 1000 / $this->size + self::WRAP_SLACK;
			$lines                 = $this->cap_lines( $this->wrap( $item['cells'][0], true, $this->size, $this->usable_width() - 2 * self::PAD_X ), $this->max_data_lines, true, $limit, ! $item['clipped'][0] );
			$this->pending_heading = array(
				'lines'  => $lines,
				'height' => 2 * self::PAD_Y + count( $lines ) * $leading,
			);
			return;
		}
		$bold  = 'row' !== $item['kind'];
		$lines = array();
		$most  = 1;
		foreach ( $item['cells'] as $column => $text ) {
			$wrapped = $this->cap_lines( $this->wrap( $text, $bold, $this->size, $this->col_w[ $column ] - 2 * self::PAD_X ), $this->max_data_lines, $bold, $this->limits[ $column ], ! $item['clipped'][ $column ] );
			$lines[] = $wrapped;
			$most    = max( $most, count( $wrapped ) );
		}
		$height  = 2 * self::PAD_Y + $most * $leading;
		$heading = $this->pending_heading;
		$this->ensure_page_for( $height + ( null === $heading ? 0.0 : $heading['height'] ) );
		if ( null !== $heading ) {
			$this->pending_heading = null;
			$this->draw_heading( $heading['lines'], $heading['height'] );
		}
		$this->draw_row( $lines, $height, $bold ? $item['kind'] : 'row', $item['aligns'] );
	}

	/**
	 * Makes sure the open page can take a row of this height (and the header
	 * if it is not yet on the page); opens the next page otherwise. The
	 * header is drawn as part of opening the table's page.
	 */
	private function ensure_page_for( float $height ): void {
		$need = $height + ( $this->header_on_page ? 0.0 : $this->header_h );
		if ( $this->page_open && $this->y - $need < $this->m_bottom ) {
			$this->end_page();
		}
		if ( ! $this->page_open ) {
			$this->begin_page();
		}
		if ( ! $this->header_on_page ) {
			$aligns = array();
			foreach ( $this->formats as $format ) {
				$aligns[] = $format->resolved();
			}
			$this->draw_row( $this->header_lines, $this->header_h, 'header', $aligns );
			$this->header_on_page = true;
		}
	}

	/**
	 * One table row at the cursor: the grey fill (header only), the cell
	 * rules, the wrapped lines, then the cursor moves down. A subtotal or
	 * total row is bold under a heavier rule.
	 *
	 * @param list<list<string>> $cell_lines
	 * @param string             $kind   `row`, `header`, or a GroupBreaks summary kind.
	 * @param list<string>       $aligns Per column: left, center or right.
	 */
	private function draw_row( array $cell_lines, float $height, string $kind, array $aligns ): void {
		$top     = $this->y;
		$bottom  = $top - $height;
		$left    = $this->m_left;
		$width   = $this->usable_width();
		$leading = $this->size * self::LEADING;
		$header  = 'header' === $kind;
		$bold    = 'row' !== $kind;

		$rules = '';
		if ( $header ) {
			$rules .= '0.949 g ' . self::n( $left ) . ' ' . self::n( $bottom ) . ' ' . self::n( $width ) . ' ' . self::n( $height ) . " re f\n";
		}
		$rules .= self::n( $left ) . ' ' . self::n( $bottom ) . ' ' . self::n( $width ) . ' ' . self::n( $height ) . ' re';
		foreach ( array_slice( $this->col_x, 1 ) as $x ) {
			$rules .= ' ' . self::n( $x ) . ' ' . self::n( $bottom ) . ' m ' . self::n( $x ) . ' ' . self::n( $top ) . ' l';
		}
		$rules .= " S\n";
		if ( GroupBreaks::SUBTOTAL === $kind || GroupBreaks::TOTAL === $kind ) {
			// The summary's top rule, heavier: the sum is read against it.
			$rules .= ( GroupBreaks::TOTAL === $kind ? '1.5' : '1' ) . ' w 0.3 G ' . self::n( $left ) . ' ' . self::n( $top ) . ' m ' . self::n( $left + $width ) . ' ' . self::n( $top ) . ' l S ' . self::PAGE_STATE . "\n";
		}
		$rules .= "0 g\n";

		// Tagged: the first header row is the table's TH row; repeats on
		// later pages, like the rules, are artifacts.
		$tag_row = $this->tagged && ( ! $header || ! $this->header_tagged );
		if ( $this->tagged ) {
			$this->ops .= "/Artifact BMC\n" . $rules . "EMC\n";
		} else {
			$this->ops .= $rules;
		}
		$cells = array();
		$tr    = 0;
		if ( $tag_row ) {
			$tr = $this->table_row();
			if ( $header ) {
				$this->header_tagged = true;
			}
		} elseif ( $this->tagged ) {
			$this->ops .= "/Artifact BMC\n";
		}

		foreach ( $cell_lines as $column => $lines ) {
			$block = $this->text_block( $lines, $bold ? $this->font_bold : $this->font_regular, $this->size, $this->col_x[ $column ] + self::PAD_X, $top - self::PAD_Y, $leading, $this->col_w[ $column ] - 2 * self::PAD_X, $aligns[ $column ] ?? ColumnFormat::ALIGN_LEFT );
			if ( $tag_row ) {
				$type    = $header ? 'TH' : 'TD';
				$element = $this->next_object++;
				$mcid    = null;
				if ( self::has_text( $lines ) ) {
					$mcid  = $this->mcid( $element );
					$block = '/' . $type . ' << /MCID ' . $mcid . " >> BDC\n" . $block . "EMC\n";
				}
				$cells[] = array(
					'obj'   => $element,
					'type'  => $type,
					'mcid'  => $mcid,
					'attrs' => $header ? ' /A << /O /Table /Scope /Column >>' : '',
				);
			}
			$this->ops .= $block;
		}
		if ( $tag_row ) {
			$this->page_rows[] = array(
				'tr'    => $tr,
				'cells' => $cells,
			);
		} elseif ( $this->tagged ) {
			$this->ops .= "EMC\n";
		}
		$this->y = $bottom;
	}

	/**
	 * A group heading: one full-width bold cell on a light fill.
	 *
	 * @param list<string> $lines
	 */
	private function draw_heading( array $lines, float $height ): void {
		$top    = $this->y;
		$bottom = $top - $height;
		$left   = $this->m_left;
		$width  = $this->usable_width();
		$rules  = '0.976 g ' . self::n( $left ) . ' ' . self::n( $bottom ) . ' ' . self::n( $width ) . ' ' . self::n( $height ) . " re f\n"
			. self::n( $left ) . ' ' . self::n( $bottom ) . ' ' . self::n( $width ) . ' ' . self::n( $height ) . " re S\n0 g\n";
		$block  = $this->text_block( $lines, $this->font_bold, $this->size, $left + self::PAD_X, $top - self::PAD_Y, $this->size * self::LEADING, $width - 2 * self::PAD_X, ColumnFormat::ALIGN_LEFT );
		if ( $this->tagged ) {
			$tr                = $this->table_row();
			$element           = $this->next_object++;
			$mcid              = $this->mcid( $element );
			$this->ops        .= "/Artifact BMC\n" . $rules . "EMC\n/TD << /MCID " . $mcid . " >> BDC\n" . $block . "EMC\n";
			$this->page_rows[] = array(
				'tr'    => $tr,
				'cells' => array(
					array(
						'obj'   => $element,
						'type'  => 'TD',
						'mcid'  => $mcid,
						'attrs' => ' /A << /O /Table /ColSpan ' . count( $this->labels ) . ' >>',
					),
				),
			);
		} else {
			$this->ops .= $rules . $block;
		}
		$this->y = $bottom;
	}

	// --- Text -------------------------------------------------------------

	/**
	 * Lays lines down the page from the cursor, opening pages as they fill.
	 * In the tagged profiles each drawn line is marked content of $block
	 * (a front-matter structure element).
	 *
	 * @param list<string> $lines
	 * @param float        $gap_before Space above the first line (skipped at a page top).
	 * @param float        $gap_after  Space below the last line.
	 */
	private function flow( array $lines, bool $bold, float $size, string $color, float $gap_before, float $gap_after, int $block = 0 ): void {
		$leading = $size * self::LEADING;
		if ( ! $this->page_open ) {
			$this->begin_page();
		} elseif ( $gap_before > 0.0 && $this->y < $this->page_h - $this->m_top ) {
			$this->y -= $gap_before;
		}
		foreach ( $lines as $line ) {
			if ( $this->y - $leading < $this->m_bottom ) {
				$this->end_page();
				$this->begin_page();
			}
			if ( '' !== $line && self::RTL_LINE !== $line ) {
				$text = $color . "\n" . $this->text_block( array( $line ), $bold ? $this->font_bold : $this->font_regular, $size, $this->m_left, $this->y, $leading, $this->usable_width(), ColumnFormat::ALIGN_LEFT );
				if ( $this->tagged && $block > 0 ) {
					$text = $this->marked( $this->block_type( $block ), $block ) . $text . "EMC\n";
				}
				$this->ops .= $text;
			}
			$this->y -= $leading;
		}
		$this->y -= $gap_after;
	}

	/**
	 * One text object: font and size, the leading, the first baseline, then
	 * each line (an empty line only advances).
	 *
	 * @param list<string> $lines
	 * @param float        $inner The width lines align within (right, center, and right-to-left).
	 */
	private function text_block( array $lines, string $font, float $size, float $x, float $top, float $leading, float $inner, string $align ): string {
		$ops = 'BT /' . $font . ' ' . self::n( $size ) . ' Tf ' . self::n( $leading ) . ' TL ' . self::n( $x ) . ' ' . self::n( $top - $size * self::BASELINE ) . " Td\n";
		foreach ( $lines as $index => $line ) {
			if ( $index > 0 ) {
				$ops .= "T*\n";
			}
			if ( '' !== $line ) {
				$ops .= $this->line_ops( $line, $font, $size, $inner, $align );
			}
		}

		return $ops . "ET\n";
	}

	/**
	 * The operators that draw one line, inside a text object whose font is
	 * $font (the regular or bold text font).
	 *
	 * A left-aligned line of Windows-1252 text is ONE literal string in the
	 * core font -- byte for byte what the Latin-only writer always produced.
	 * Otherwise the line is put in visual order (`PdfBidi`, when it holds
	 * right-to-left text), cut into runs by the font that draws each character
	 * (the core font, or an embedded font from the stack), and each run is
	 * drawn in its own font: core runs as escaped literal strings, embedded
	 * runs as hex CID strings (`<0001000A>` -- hex digits only, so no caller
	 * text can ever end one). Each `Tj` advances by the widths the writer
	 * measured, so consecutive runs simply continue the line. The core font
	 * is restored at the line's end. A right- or center-aligned line, and
	 * every line of a right-to-left paragraph (marked by the leading RLM
	 * `wrap()` puts there; "left" is its START, the right edge), is moved
	 * within $inner by a relative move, undone after the line so `T*` still
	 * starts the next line at the left edge. A run in a face with no bold
	 * font, in bold text, is filled AND stroked (render mode 2): a
	 * synthesized weight, the page's stroke state restored after it.
	 */
	private function line_ops( string $line, string $font, float $size, float $inner, string $align ): string {
		$rtl = str_starts_with( $line, self::RTL_LINE );
		if ( $rtl ) {
			$line = substr( $line, strlen( self::RTL_LINE ) );
			if ( '' === $line ) {
				return '';
			}
		}
		$plain = ! $this->embed_all && ! $rtl && 1 !== preg_match( '/[^\x00-\x7F]/', $line );
		if ( $plain && ColumnFormat::ALIGN_LEFT === $align ) {
			return self::pdf_string( $line ) . " Tj\n";
		}
		$bold = $font === $this->font_bold;

		$ops   = '';
		$shift = 0.0;
		$where = ColumnFormat::ALIGN_LEFT === $align && $rtl ? ColumnFormat::ALIGN_RIGHT : $align;
		if ( ColumnFormat::ALIGN_LEFT !== $where && $inner > 0.0 ) {
			$room  = $inner - $this->measure( $line, $bold ) * $size / 1000;
			$shift = ColumnFormat::ALIGN_CENTER === $where ? $room / 2 : $room;
			$shift = $shift > 0.005 ? $shift : 0.0;
			if ( $shift > 0.0 ) {
				$ops .= self::n( $shift ) . " 0 Td\n";
			}
		}
		if ( $plain ) {
			$ops .= self::pdf_string( $line ) . " Tj\n";
			return $shift > 0.0 ? $ops . self::n( -$shift ) . " 0 Td\n" : $ops;
		}
		$visual = null !== $this->fonts && ( $rtl || PdfBidi::has_rtl( $line ) ) ? PdfBidi::visual( $line, $rtl ) : $line;

		// Runs: consecutive characters drawn by the same font. Key '' is the
		// core font (payload: Windows-1252 bytes); otherwise the embedded
		// font's resource name (payload: hex CIDs), with a trailing `*` when
		// its bold is synthesized.
		$runs   = array();
		$last   = -1;
		$glyphs = &$this->glyph_cache[ $bold ? 1 : 0 ];
		foreach ( self::chars( $visual ) as $char ) {
			if ( ! isset( $glyphs[ $char ] ) ) {
				$glyphs[ $char ] = $this->glyph_for( $char, $bold );
			}
			list( $key, $payload ) = $glyphs[ $char ];
			if ( null === $key ) {
				continue; // Unreachable: prepare_*() turned every undrawable character into a counted `?`.
			}
			if ( $last >= 0 && $runs[ $last ][0] === $key ) {
				$runs[ $last ][1] .= $payload;
				continue;
			}
			$runs[] = array( $key, $payload );
			++$last;
		}

		$current = $font;
		foreach ( $runs as $run ) {
			$synthetic = str_ends_with( $run[0], '*' );
			$target    = '' === $run[0] ? $font : rtrim( $run[0], '*' );
			if ( $target !== $current ) {
				$ops    .= '/' . $target . ' ' . self::n( $size ) . " Tf\n";
				$current = $target;
			}
			$string = '' === $run[0] ? self::pdf_string( $run[1] ) : '<' . $run[1] . '>';
			if ( $synthetic ) {
				$ops .= '2 Tr 0 G ' . self::n( $size * self::SYNTHETIC_BOLD ) . " w\n" . $string . " Tj\n0 Tr " . self::PAGE_STATE . "\n";
				continue;
			}
			$ops .= $string . " Tj\n";
		}
		if ( $current !== $font ) {
			$ops .= '/' . $font . ' ' . self::n( $size ) . " Tf\n";
		}
		if ( $shift > 0.0 ) {
			$ops .= self::n( -$shift ) . " 0 Td\n";
		}

		return $ops;
	}

	/**
	 * How one character is drawn at a weight: [run key, payload] -- the core
	 * font ('' and its Windows-1252 byte) or an embedded font (its resource
	 * name, `*`-suffixed when the bold is synthesized, and the character's
	 * four-hex-digit CID, assigned on first use). [null, ''] for a character
	 * nothing draws (never reached: prepare_*() substitutes those). Cached
	 * per character by line_ops(). PDF/A never uses the core font.
	 *
	 * @return array{0:string|null,1:string}
	 */
	private function glyph_for( string $char, bool $bold ): array {
		if ( ! $this->embed_all ) {
			$byte = PdfMetrics::cp1252_byte( $char );
			if ( null !== $byte ) {
				return array( '', $byte );
			}
		}
		$fonts = $this->fonts;
		if ( null === $fonts ) {
			return array( null, '' );
		}
		$code_point = (int) \mb_ord( $char, 'UTF-8' );
		$embedded   = $fonts->font_for( $code_point, $bold );
		if ( null === $embedded ) {
			return array( null, '' );
		}
		$key = $embedded->resource() . ( $bold && $fonts->synthesizes_bold( $code_point ) ? '*' : '' );

		return array( $key, $embedded->encode( $code_point ) );
	}

	/**
	 * The width of prepared text in 1/1000 em: core characters by the AFM
	 * widths, embedded ones by their font's `/W` widths (the SAME rounded
	 * values the file declares), the paragraph marker and a soft hyphen as
	 * zero. ASCII takes the byte-counting fast path the Latin-only writer
	 * always used (not under PDF/A, where nothing is in a core font).
	 */
	private function measure( string $text, bool $bold ): int {
		$widths = $bold ? $this->w_bold : $this->w_regular;
		if ( ! $this->embed_all && 1 !== preg_match( '/[^\x00-\x7F]/', $text ) ) {
			return PdfMetrics::text_width( $text, $widths );
		}
		$total = 0;
		$cache = &$this->char_widths[ $bold ? 1 : 0 ];
		foreach ( self::chars( $text ) as $char ) {
			if ( ! isset( $cache[ $char ] ) ) {
				$byte = $this->embed_all ? null : PdfMetrics::cp1252_byte( $char );
				if ( self::SHY === $char || self::RTL_LINE === $char ) {
					$cache[ $char ] = 0;
				} elseif ( null !== $byte ) {
					$cache[ $char ] = $widths[ ord( $byte ) ] ?? 0;
				} elseif ( null !== $this->fonts ) {
					$cache[ $char ] = $this->fonts->width( (int) \mb_ord( $char, 'UTF-8' ), $bold );
				} else {
					$cache[ $char ] = 0;
				}
			}
			$total += $cache[ $char ];
		}

		return $total;
	}

	/** Front matter and footer text: normalized, counted, drawable. */
	private function prepare_text( string $text ): string {
		return PdfMetrics::settle_utf8( $this->drawable( PdfMetrics::normalize_marked( $text, $this->fonts ) ), $this->substituted );
	}

	/**
	 * A cell's text as the writer will draw it: normalized (and, with a font
	 * stack, shaped), clipped with an ellipsis past MAX_CELL_CHARS
	 * characters. Substitutions are counted only for the text that SURVIVES
	 * the clip (what the reader can see), and a pre-clip bounds the work a
	 * pathologically large cell can cost.
	 */
	private function prepare_cell( string $text ): string {
		$marked = $this->drawable( PdfMetrics::normalize_marked( strlen( $text ) > 4 * self::MAX_CELL_CHARS + 4 ? substr( $text, 0, 4 * self::MAX_CELL_CHARS + 4 ) : $text, $this->fonts ) );

		$length             = 1 === preg_match( '/[^\x00-\x7F]/', $marked ) ? mb_strlen( $marked, 'UTF-8' ) : strlen( $marked );
		$this->cell_clipped = $length > self::MAX_CELL_CHARS;
		if ( $this->cell_clipped ) {
			$marked = mb_substr( $marked, 0, self::MAX_CELL_CHARS - 1, 'UTF-8' ) . self::ELLIPSIS;
			++$this->clipped;
		}

		return PdfMetrics::settle_utf8( $marked, $this->substituted );
	}

	/**
	 * PDF/A only: a Windows-1252 character the embedded stack does not draw
	 * is marked too (there is no core font to fall back on). The bundled
	 * Noto Sans covers all of Windows-1252, so this is a guard, not a path.
	 */
	private function drawable( string $marked ): string {
		if ( ! $this->embed_all || null === $this->fonts ) {
			return $marked;
		}
		$fonts = $this->fonts;
		$out   = preg_replace_callback(
			'/[^\n]/u',
			static function ( array $found ) use ( $fonts ): string {
				$char = $found[0];
				if ( PdfMetrics::MARKER_UTF8 === $char || self::SHY === $char || self::RTL_LINE === $char ) {
					return $char;
				}

				return $fonts->covers( (int) \mb_ord( $char, 'UTF-8' ) ) ? $char : PdfMetrics::MARKER_UTF8;
			},
			$marked
		);

		return is_string( $out ) ? $out : $marked;
	}

	/**
	 * Greedy word wrap at a width in points. LF is a hard break; runs of
	 * spaces collapse. A word is broken, in this order of preference: not
	 * at all (it moves to the next line whole); at a SOFT HYPHEN (U+00AD) --
	 * the line then ends in a visible hyphen, and a soft hyphen where no
	 * break happens is not drawn at all; after a hyphen that follows a
	 * letter (so `well-known` can break, `-12.5` and `2026-10-15` cannot);
	 * and only then hard-split at the column edge. Trailing blank lines are
	 * dropped but at least one (possibly empty) line remains. Every line of
	 * a right-to-left paragraph (its first strong character is Hebrew or
	 * Arabic, decided per PARAGRAPH so a line that happens to start with a
	 * Latin word keeps its direction) starts with the RTL_LINE marker, which
	 * `line_ops()` reads and removes.
	 *
	 * @return list<string>
	 */
	private function wrap( string $text, bool $bold, float $size, float $inner ): array {
		$limit = max( 1.0, $inner ) * 1000 / $size + self::WRAP_SLACK;
		$space = $this->embed_all ? $this->measure( ' ', $bold ) : ( ( $bold ? $this->w_bold : $this->w_regular )[32] ?? 0 );
		$lines = array();
		foreach ( explode( "\n", $text ) as $paragraph ) {
			$first  = count( $lines );
			$line   = '';
			$line_w = 0;
			foreach ( explode( ' ', $paragraph ) as $word ) {
				if ( '' === $word ) {
					continue;
				}
				$whole  = str_replace( self::SHY, '', $word );
				$word_w = $this->measure( $whole, $bold );
				if ( '' !== $line ) {
					if ( $line_w + $space + $word_w <= $limit ) {
						$line   .= ' ' . $whole;
						$line_w += $space + $word_w;
						continue;
					}
					// The word does not fit the rest of the line: its longest
					// head that does (at a soft hyphen or after a hyphen) ends
					// this line, the tail continues below.
					$split = $this->fit_head( $word, $bold, $limit - $line_w - $space );
					if ( null !== $split ) {
						$lines[] = $line . ' ' . $split[0];
						$word    = $split[1];
						$whole   = str_replace( self::SHY, '', $word );
						$word_w  = $this->measure( $whole, $bold );
					} else {
						$lines[] = $line;
					}
					$line   = '';
					$line_w = 0;
				}
				while ( $word_w > $limit ) {
					$split = $this->fit_head( $word, $bold, $limit );
					if ( null === $split ) {
						break;
					}
					$lines[] = $split[0];
					$word    = $split[1];
					$whole   = str_replace( self::SHY, '', $word );
					$word_w  = $this->measure( $whole, $bold );
				}
				if ( $word_w <= $limit ) {
					$line   = $whole;
					$line_w = $word_w;
					continue;
				}
				$parts  = $this->hard_split( $whole, $bold, $limit );
				$line   = (string) array_pop( $parts );
				$lines  = array_merge( $lines, $parts );
				$line_w = $this->measure( $line, $bold );
			}
			$lines[] = $line;
			if ( null !== $this->fonts && PdfBidi::is_rtl_paragraph( $paragraph ) ) {
				$total = count( $lines );
				for ( $index = $first; $index < $total; ++$index ) {
					$lines[ $index ] = self::RTL_LINE . $lines[ $index ];
				}
			}
		}
		$count = count( $lines );
		while ( $count > 1 && ( '' === end( $lines ) || self::RTL_LINE === end( $lines ) ) ) {
			array_pop( $lines );
			--$count;
		}

		return array_values( $lines );
	}

	/**
	 * The longest head of a word that fits a width, broken at a soft hyphen
	 * (the head then ends in a visible `-`) or after a hyphen that follows a
	 * letter: [head as drawn, the rest of the word (soft hyphens kept)], or
	 * null when no break point gives a head that fits.
	 *
	 * @return array{0:string,1:string}|null
	 */
	private function fit_head( string $word, bool $bold, float $width ): ?array {
		if ( $width <= 0.0 || ( ! str_contains( $word, self::SHY ) && ! str_contains( $word, '-' ) ) ) {
			return null;
		}
		$chars = self::chars( $word );
		$best  = null;
		$count = count( $chars );
		for ( $i = 1; $i < $count - 1; ++$i ) {
			$soft = self::SHY === $chars[ $i ];
			$hard = '-' === $chars[ $i ] && 1 === preg_match( '/\A\p{L}\z/u', $chars[ $i - 1 ] );
			if ( ! $soft && ! $hard ) {
				continue;
			}
			$head = str_replace( self::SHY, '', implode( '', array_slice( $chars, 0, $soft ? $i : $i + 1 ) ) ) . ( $soft ? '-' : '' );
			if ( '' === trim( $head, '-' ) || $this->measure( $head, $bold ) > $width ) {
				break;
			}
			$best = array( $head, implode( '', array_slice( $chars, $i + 1 ) ) );
		}

		return $best;
	}

	/**
	 * Splits an over-long word into chunks that each fit the limit (at
	 * least one character per chunk, so it always terminates).
	 *
	 * @return list<string>
	 */
	private function hard_split( string $word, bool $bold, float $limit ): array {
		$parts   = array();
		$current = '';
		$total   = 0;
		$chars   = 1 === preg_match( '/[^\x00-\x7F]/', $word ) ? self::chars( $word ) : str_split( $word );
		foreach ( $chars as $char ) {
			$advance = $this->measure( $char, $bold );
			if ( '' !== $current && $total + $advance > $limit ) {
				$parts[] = $current;
				$current = '';
				$total   = 0;
			}
			$current .= $char;
			$total   += $advance;
		}
		$parts[] = $current;

		return $parts;
	}

	/**
	 * Caps a cell at a number of lines; past it the last kept line ends in an
	 * ellipsis that fits. The cell is counted as clipped -- once: a cell the
	 * character limit already counted is not counted again for its height.
	 *
	 * @param list<string> $lines
	 * @param bool         $count Whether this clip is a new clipped cell.
	 * @return list<string>
	 */
	private function cap_lines( array $lines, int $max, bool $bold, float $limit, bool $count ): array {
		if ( count( $lines ) <= $max ) {
			return $lines;
		}
		$lines = array_slice( $lines, 0, $max );
		$last  = rtrim( $lines[ $max - 1 ], ' ' );
		while ( '' !== $last && $this->measure( $last . self::ELLIPSIS, $bold ) > $limit ) {
			$last = mb_substr( $last, 0, -1, 'UTF-8' );
		}
		$lines[ $max - 1 ] = $last . self::ELLIPSIS;
		if ( $count ) {
			++$this->clipped;
		}

		return array_values( $lines );
	}

	/**
	 * The characters of valid UTF-8 text.
	 *
	 * @return list<string>
	 */
	private static function chars( string $text ): array {
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );

		return is_array( $chars ) ? $chars : array();
	}

	/** The width, in 1/1000 em, of a text's longest whitespace-delimited word. */
	private function longest_word( string $text, bool $bold ): int {
		$longest = 0;
		$words   = preg_split( '/[ \n]+/', str_replace( self::SHY, '', $text ), -1, PREG_SPLIT_NO_EMPTY );
		foreach ( is_array( $words ) ? $words : array() as $word ) {
			$longest = max( $longest, $this->measure( $word, $bold ) );
		}

		return $longest;
	}

	/** @param list<string> $lines */
	private static function has_text( array $lines ): bool {
		foreach ( $lines as $line ) {
			if ( '' !== $line && self::RTL_LINE !== $line ) {
				return true;
			}
		}

		return false;
	}

	// --- Pages and objects ------------------------------------------------

	private function begin_page(): void {
		++$this->page_no;
		$this->page_open      = true;
		$this->header_on_page = false;
		$this->y              = $this->page_h - $this->m_top;
		// Graphics defaults for the page: hairline grey rules, black fill.
		$this->ops = self::PAGE_STATE . " 0 g\n";
	}

	/**
	 * Adds the running footer, deflates and writes the page's two objects.
	 * In "Page n of N" mode the footer is not drawn here: a third object
	 * number is reserved for it, the page's /Contents names both streams,
	 * and finish() writes the footer stream once the total is known. Tagged:
	 * the page names its ParentTree entry, and the structure elements of the
	 * table rows drawn on it are written now that its object number exists.
	 */
	private function end_page(): void {
		$deferred = $this->layout->numbers_pages_of_total();
		if ( ! $deferred ) {
			$this->ops .= $this->footer_ops( $this->page_label_text( $this->page_no, 0 ) );
		}

		$data = $this->ops;
		if ( $this->compress ) {
			$deflated = gzcompress( $data, self::DEFLATE_LEVEL );
			if ( false === $deflated ) {
				throw new \RuntimeException( 'PDF page compression failed.' );
			}
			$data = $deflated;
		}
		$content = $this->next_object++;
		$page    = $this->next_object++;

		// /Length is the byte count of what lies between `stream\n` and the
		// EOL before `endstream`: measured from the bytes, never estimated.
		$this->offsets[ $content ] = $this->offset;
		$this->emit(
			$content . " 0 obj\n<< /Length " . strlen( $data ) . ( $this->compress ? ' /Filter /FlateDecode' : '' ) . " >>\nstream\n" . $data . "\nendstream\nendobj\n"
		);
		$contents = $content . ' 0 R';
		if ( $deferred ) {
			$footer                   = $this->next_object++;
			$this->deferred_footers[] = array( $footer, $this->page_no );
			$contents                 = '[' . $content . ' 0 R ' . $footer . ' 0 R]';
		}
		$tags = $this->tagged ? ' /StructParents ' . count( $this->kids ) . ' /Tabs /S' : '';
		$this->object( $page, '<< /Type /Page /Parent ' . self::OBJ_PAGES . ' 0 R /Contents ' . $contents . $tags . ' >>' );
		if ( $this->tagged ) {
			$this->write_page_structure( $page );
		}
		$this->kids[] = $page;

		$this->page_open = false;
		$this->ops       = '';
	}

	/** The running footer's text for a page: the localized format, its placeholders filled. */
	private function page_label_text( int $page, int $total ): string {
		$format = $this->layout->numbers_pages_of_total() ? $this->total_label : $this->page_label;

		return strtr(
			$format,
			array(
				'%1$d' => (string) $page,
				'%2$d' => (string) $total,
				'%%'   => '%',
			)
		);
	}

	/**
	 * The running footer's operators: the label, right-aligned at the right
	 * margin in the 9 pt regular face, below the body. Prepared like any
	 * other text (a localized label in another script is drawn by the
	 * embedded fonts; what nothing draws is a counted `?`), so the English
	 * default is byte for byte the footer the writer always drew. Tagged: a
	 * pagination artifact.
	 */
	private function footer_ops( string $label ): string {
		$lines  = $this->wrap( $this->prepare_text( $label ), false, self::FOOTER_SIZE, $this->usable_width() );
		$widest = 0;
		foreach ( $lines as $line ) {
			$widest = max( $widest, $this->measure( $line, false ) );
		}
		$width = $widest * self::FOOTER_SIZE / 1000;
		$ops   = "0.35 g\n" . $this->text_block( $lines, $this->font_regular, self::FOOTER_SIZE, $this->page_w - $this->m_right - $width, $this->m_bottom - 20.0 + self::FOOTER_SIZE * self::BASELINE, self::FOOTER_SIZE * self::LEADING, $width, ColumnFormat::ALIGN_LEFT );

		return $this->tagged ? "/Artifact << /Type /Pagination >> BDC\n" . $ops . "EMC\n" : $ops;
	}

	/**
	 * Writes every embedded font that drew something -- after the last page,
	 * because only then is the glyph set (and so the subset) known -- and
	 * returns their page-resource entries (` /E1 N 0 R`...). Fonts that drew
	 * nothing write nothing, so a Latin-only document is unchanged by the
	 * stack's presence. Order is the stack's resource order: deterministic.
	 */
	private function write_embedded_fonts(): string {
		if ( null === $this->fonts ) {
			return '';
		}
		$entries = '';
		foreach ( $this->fonts->fonts() as $font ) {
			if ( ! $font->used() ) {
				continue;
			}
			$first              = $this->next_object;
			$this->next_object += 5;
			foreach ( $font->objects( $first ) as $index => $part ) {
				if ( null === $part['stream'] ) {
					$this->object( $first + $index, $part['dict'] );
					continue;
				}
				$this->stream_object( $first + $index, $part['stream'], $part['length1'] );
			}
			$entries .= ' /' . $font->resource() . ' ' . $first . ' 0 R';
		}

		return $entries;
	}

	// --- Tagged PDF ---------------------------------------------------------

	/**
	 * A front-matter structure element (H1, P, Figure) under the Document,
	 * its object number reserved now (its marked content is recorded line
	 * by line, and it is written at finish()). 0 when untagged.
	 */
	private function block( string $type, string $alt = '' ): int {
		if ( ! $this->tagged ) {
			return 0;
		}
		$element                  = $this->next_object++;
		$this->blocks[ $element ] = array(
			'type' => $type,
			'alt'  => $alt,
			'mcrs' => array(),
		);
		$this->doc_kids[]         = $element;

		return $element;
	}

	/** A table row's TR element: the Table element reserved with the first row. */
	private function table_row(): int {
		if ( 0 === $this->obj_table ) {
			$this->obj_table  = $this->next_object++;
			$this->doc_kids[] = $this->obj_table;
		}
		$tr                = $this->next_object++;
		$this->table_kids .= ' ' . $tr . ' 0 R';

		return $tr;
	}

	/** The next MCID on this page, belonging to $element. */
	private function mcid( int $element ): int {
		$this->page_parents[] = $element;

		return count( $this->page_parents ) - 1;
	}

	/** A front-matter element's structure type (`H1`, `P`, `Figure`). */
	private function block_type( int $element ): string {
		return $this->blocks[ $element ]['type'] ?? 'P';
	}

	/** `BDC` opening marked content of a structure type: a fresh MCID on this page, recorded against the element. */
	private function marked( string $type, int $element ): string {
		$mcid                               = $this->mcid( $element );
		$this->blocks[ $element ]['mcrs'][] = array( count( $this->kids ), $mcid );

		return '/' . $type . ' << /MCID ' . $mcid . " >> BDC\n";
	}

	/** At a page's end: its rows' TR and cell elements, then its ParentTree array. */
	private function write_page_structure( int $page ): void {
		foreach ( $this->page_rows as $row ) {
			$refs = array();
			foreach ( $row['cells'] as $cell ) {
				$refs[] = $cell['obj'] . ' 0 R';
				$this->object( $cell['obj'], '<< /Type /StructElem /S /' . $cell['type'] . ' /P ' . $row['tr'] . ' 0 R /Pg ' . $page . ' 0 R' . ( null === $cell['mcid'] ? '' : ' /K ' . $cell['mcid'] ) . $cell['attrs'] . ' >>' );
			}
			$this->object( $row['tr'], '<< /Type /StructElem /S /TR /P ' . $this->obj_table . ' 0 R /K [' . implode( ' ', $refs ) . '] >>' );
		}
		$parents = $this->next_object++;
		$this->object( $parents, '[' . implode( ' ', array_map( static fn( int $n ): string => $n . ' 0 R', $this->page_parents ) ) . ']' );
		$this->parent_nums .= ' ' . count( $this->kids ) . ' ' . $parents . ' 0 R';
		$this->page_rows    = array();
		$this->page_parents = array();
	}

	/** At finish(): the front-matter elements, the Table, the Document, the ParentTree and the root. */
	private function write_structure(): void {
		foreach ( $this->blocks as $element => $block ) {
			$kids = array();
			foreach ( $block['mcrs'] as $mcr ) {
				$kids[] = '<< /Type /MCR /Pg ' . $this->kids[ $mcr[0] ] . ' 0 R /MCID ' . $mcr[1] . ' >>';
			}
			$extra = '';
			if ( 'Figure' === $block['type'] ) {
				$extra = ' /Alt <' . self::utf16_hex( self::xml_safe( $block['alt'] ) ) . '>' . ( isset( $block['bbox'] ) ? ' /A << /O /Layout /BBox [' . $block['bbox'] . '] >>' : '' );
			}
			$this->object( $element, '<< /Type /StructElem /S /' . $block['type'] . ' /P ' . $this->obj_document . ' 0 R /K [' . implode( ' ', $kids ) . ']' . $extra . ' >>' );
		}
		if ( 0 !== $this->obj_table ) {
			$this->object( $this->obj_table, '<< /Type /StructElem /S /Table /P ' . $this->obj_document . ' 0 R /K [' . ltrim( $this->table_kids ) . '] >>' );
		}
		$this->object( $this->obj_document, '<< /Type /StructElem /S /Document /P ' . $this->obj_struct_root . ' 0 R /K [' . implode( ' ', array_map( static fn( int $n ): string => $n . ' 0 R', $this->doc_kids ) ) . '] >>' );
		$this->object( $this->obj_parent_tree, '<< /Nums [' . ltrim( $this->parent_nums ) . '] >>' );
		$this->object( $this->obj_struct_root, '<< /Type /StructTreeRoot /K ' . $this->obj_document . ' 0 R /ParentTree ' . $this->obj_parent_tree . ' 0 R /ParentTreeNextKey ' . count( $this->kids ) . ' >>' );
	}

	// --- PDF/A ----------------------------------------------------------------

	/**
	 * The title as /Info and the XMP carry it. PDF/A requires the two to
	 * agree, and XML 1.0 cannot carry control characters, so under PDF/A both
	 * get the title with those removed (and any invalid UTF-8 replaced);
	 * otherwise /Info carries the title exactly as given, as it always did.
	 */
	private function info_title(): string {
		return $this->embed_all ? self::xml_safe( $this->title ) : $this->title;
	}

	private static function xml_safe( string $text ): string {
		$text = mb_scrub( $text, 'UTF-8' );

		return (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|\x{FFFE}|\x{FFFF}/u', '', $text );
	}

	/**
	 * The XMP metadata packet PDF/A-2b needs: the PDF/A identification
	 * (part 2, conformance B), the format, and dc:title equal to /Info's
	 * title. Written uncompressed (PDF/A forbids a filter on it).
	 */
	private function xmp(): string {
		$title = htmlspecialchars( $this->info_title(), ENT_QUOTES | ENT_XML1, 'UTF-8' );

		return "<?xpacket begin=\"\u{FEFF}\" id=\"W5M0MpCehiHzreSzNTczkc9d\"?>\n"
			. "<x:xmpmeta xmlns:x=\"adobe:ns:meta/\">\n"
			. "<rdf:RDF xmlns:rdf=\"http://www.w3.org/1999/02/22-rdf-syntax-ns#\">\n"
			. "<rdf:Description rdf:about=\"\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\" xmlns:pdfaid=\"http://www.aiim.org/pdfa/ns/id/\">\n"
			. "<dc:format>application/pdf</dc:format>\n"
			. '<dc:title><rdf:Alt><rdf:li xml:lang="x-default">' . $title . "</rdf:li></rdf:Alt></dc:title>\n"
			. "<pdfaid:part>2</pdfaid:part>\n"
			. "<pdfaid:conformance>B</pdfaid:conformance>\n"
			. "</rdf:Description>\n</rdf:RDF>\n</x:xmpmeta>\n"
			. '<?xpacket end="w"?>';
	}

	// --- Objects --------------------------------------------------------------

	/**
	 * A stream object: deflated at DEFLATE_LEVEL when compressing, /Length
	 * measured from the bytes written; `/Length1` (a font program's
	 * uncompressed size, which `/FontFile2` requires) when asked; $extra
	 * dictionary entries after them.
	 */
	private function stream_object( int $number, string $data, bool $length1, string $extra = '' ): void {
		$raw = strlen( $data );
		if ( $this->compress ) {
			$deflated = gzcompress( $data, self::DEFLATE_LEVEL );
			if ( false === $deflated ) {
				throw new \RuntimeException( 'PDF stream compression failed.' );
			}
			$data = $deflated;
		}
		$this->offsets[ $number ] = $this->offset;
		$this->emit(
			$number . " 0 obj\n<< /Length " . strlen( $data ) . ( $this->compress ? ' /Filter /FlateDecode' : '' ) . ( $length1 ? ' /Length1 ' . $raw : '' ) . ( '' === $extra ? '' : ' ' . $extra ) . " >>\nstream\n" . $data . "\nendstream\nendobj\n"
		);
	}

	/**
	 * A stream whose data is ALREADY encoded (an image) or must stay
	 * unencoded (the XMP metadata): written as given, with its filter named.
	 */
	private function stream_raw( int $number, string $dict, string $data, string $filter ): void {
		$this->offsets[ $number ] = $this->offset;
		$this->emit(
			$number . " 0 obj\n<< /Length " . strlen( $data ) . ( '' === $filter ? '' : ' /Filter /' . $filter ) . ' ' . $dict . " >>\nstream\n" . $data . "\nendstream\nendobj\n"
		);
	}

	private function object( int $number, string $body ): void {
		$this->offsets[ $number ] = $this->offset;
		$this->emit( $number . " 0 obj\n" . $body . "\nendobj\n" );
	}

	/** Every byte of the file passes here, so the offset is exact by construction. */
	private function emit( string $bytes ): void {
		$this->offset += strlen( $bytes );
		if ( null !== $this->digest ) {
			hash_update( $this->digest, $bytes );
		}
		if ( null !== $this->sink ) {
			( $this->sink )( $bytes );
		}
	}

	private static function font_dict( string $base_font ): string {
		return '<< /Type /Font /Subtype /Type1 /BaseFont /' . $base_font . ' /Encoding /WinAnsiEncoding >>';
	}

	/** The title as a UTF-16BE hex string body (BOM first) for /Info. */
	private static function utf16_hex( string $text ): string {
		$utf16 = mb_convert_encoding( $text, 'UTF-16BE', 'UTF-8' );

		return 'FEFF' . strtoupper( bin2hex( $utf16 ) );
	}

	/** A number in PDF syntax: two decimals at most, no exponent, locale-proof. */
	private static function n( float $value ): string {
		if ( abs( $value ) < 0.005 ) {
			return '0';
		}

		return rtrim( rtrim( sprintf( '%.2F', $value ), '0' ), '.' );
	}
}
