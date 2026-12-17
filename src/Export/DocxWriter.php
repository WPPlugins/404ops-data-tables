<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * A streaming .docx (Open XML wordprocessing document) writer (dt#20): one
 * section, a title paragraph, a header row, and the data rows as a real
 * Word TABLE -- the DOCX half of the deferred "templated reports" item,
 * built on the same seams as the typed workbook.
 *
 * WHAT THIS IS, HONESTLY: a laid-out tabular document, not a report
 * template engine. The dt#20 named deferral -- "template/layout engine" --
 * is delivered here only as its deterministic, dependency-free SUBSET
 * (`DocxLayout`), and deliberately no further:
 *
 *  - IN: the header row repeats on every printed page (Word's native
 *    `tblHeader` row property -- one flag, no layout engine);
 *  - IN: an explicit page break between the report flavor's title page and
 *    the data (Word's native `w:br w:type="page"` -- one element);
 *  - IN: a document-level default font and body size, carried by a minimal
 *    `word/styles.xml` part, both from curated enums (`DocxLayout::FONTS`,
 *    `::SIZES`) plus the run-level weight and sizes the document already
 *    composes (the bold header, the fixed title size);
 *  - IN: the admin-chosen "report" presentation -- title page (title,
 *    provenance line, optional bounded introduction), page break, the
 *    table, an optional footer line. The same data, laid out as a report.
 *  - IN since dt#29: the layout's paper (six sizes) and four margins, the
 *    page turned landscape above the SAME derived column threshold as the
 *    PDF (`PdfWriter::landscape_above_for()`); a page FOOTER part with
 *    Word's own PAGE (and NUMPAGES) fields -- "Page n" or "Page n of N",
 *    the PDF option's twin, localized by the caller (`set_page_labels()`);
 *    per-column alignment and relative widths (`set_columns()`: a fixed
 *    table grid in twips); a logo image (`set_logo()`: the JPEG or PNG
 *    file's own bytes as a media part, drawn inline above the title); group
 *    headings and exact subtotals (`set_grouping()`); soft hyphens as
 *    Word's own optional hyphens; the document language (`set_language()`);
 *    and an admin's validated Word TEMPLATE (`set_template()`, a
 *    `DocxTemplate`): its styles, theme, numbering, font table, and its
 *    header and footer replace the writer's own.
 *
 *  - STILL OUT: arbitrary fonts or colors from user input beyond the
 *    curated enums (a template brings its own, validated), macros, and any
 *    part of a template the validator does not name (`DocxTemplate`).
 *
 * What a Word document adds over the CSV/JSON/XLSX formats is a document a
 * non-technical recipient opens by double-clicking: a titled, bordered
 * table they can annotate and forward.
 *
 * CELL TEXT is typed-ish DISPLAY text, not typed cells -- a .docx table has
 * no cell type system, only runs:
 *
 *  - num  -- the stored decimal VERBATIM (`2480.0000` keeps its four
 *    digits in the file bytes), exactly what the JSON and XLSX exports
 *    carry. Right-aligned (the column's alignment, `ColumnFormat`).
 *  - date -- the canonical `Y-m-d` string the typed conversion already
 *    normalized to.
 *  - time -- the canonical display string `HH:MM:SS` built from the
 *    stored second count.
 *  - str  -- the text as stored. Deliberately NOT `CsvWriter::neutralize()`d,
 *    unlike the XLSX writer's inline strings: neutralization exists because
 *    a SPREADSHEET application executes a leading `=` in a cell, and Word
 *    executes nothing -- a table cell run is inert text. Neutralizing here
 *    would corrupt data that legitimately begins with `=` (the same reason
 *    the reader never strips it, per CsvWriter's own docblock), so the
 *    hostile-formula discipline stops at the formats that need it. Every
 *    cell is XML-escaped either way.
 *  - null -- an EMPTY cell: the row keeps its full grid (a `w:tc` per
 *    column, whatever the value), so the document's table never raggedly
 *    shifts a column the way an omitted XLSX cell may not.
 *
 * DETERMINISTIC BYTES: the container is `DeterministicZip` (fixed entry
 * order, fixed 1980-01-01 entry timestamps, no extra fields), and the
 * package parts are generated from the input alone. The writer itself reads
 * NO clock: the document's provenance line (an export date) is composed by
 * the CALLER and passed in as the subtitle, so it is part of the writer's
 * input like any other string -- the same discipline that keeps this
 * unit-testable as a bare TestCase. Two writers fed the same title,
 * subtitle, layout and rows produce the identical SHA-256 (pinned by
 * tests, across a clock tick).
 *
 * BOUNDED like the CSV and XLSX paths: every paragraph and every row's XML
 * is handed to the sink the moment it is built; nothing accumulates beyond
 * the deflate window.
 *
 * XML SAFETY: the document part is XML, so every text node -- title,
 * subtitle, label, cell -- goes through the same escape as the workbook's
 * (`htmlspecialchars` ENT_XML1 plus the control-character substitution that
 * keeps unrepresentable bytes from poisoning the part).
 *
 * PHP 8.0; no WordPress functions (unit-tested as a bare TestCase).
 *
 * @since 2.8.0
 */
final class DocxWriter {

	private const XML_HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

	private const DOCUMENT_PART = 'word/document.xml';

	private const DOCUMENT_RELS_PART = 'word/_rels/document.xml.rels';

	private const STYLES_PART = 'word/styles.xml';

	private const FOOTER_PART = 'word/footer1.xml';

	private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

	private const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

	private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';

	private const ROOT_RELS = self::XML_HEAD
		. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
		. '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
		. '</Relationships>';

	/** Bordered grid: the six tblBorders children, in schema order. */
	private const TABLE_BORDERS = '<w:tblBorders>'
		. '<w:top w:val="single" w:sz="4" w:space="0" w:color="auto"/>'
		. '<w:left w:val="single" w:sz="4" w:space="0" w:color="auto"/>'
		. '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="auto"/>'
		. '<w:right w:val="single" w:sz="4" w:space="0" w:color="auto"/>'
		. '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="auto"/>'
		. '<w:insideV w:val="single" w:sz="4" w:space="0" w:color="auto"/>'
		. '</w:tblBorders>';

	/**
	 * Each paper's portrait [width, height] in twips (1/1440 in): A4, US
	 * Letter, US Legal, A3, A5 and Tabloid. Nothing discovered from the
	 * environment.
	 */
	private const PAGE_SIZES = array(
		DocxLayout::PAPER_A4      => array( 11906, 16838 ),
		DocxLayout::PAPER_LETTER  => array( 12240, 15840 ),
		DocxLayout::PAPER_LEGAL   => array( 12240, 20160 ),
		DocxLayout::PAPER_A3      => array( 16838, 23811 ),
		DocxLayout::PAPER_A5      => array( 8391, 11906 ),
		DocxLayout::PAPER_TABLOID => array( 15840, 24480 ),
	);

	/** EMUs per point (DrawingML extents). */
	private const EMU_PER_POINT = 12700;

	/** The running footer's default texts (the caller localizes them). */
	public const PAGE_LABEL          = 'Page %1$d';
	public const PAGE_OF_TOTAL_LABEL = 'Page %1$d of %2$d';

	private const MAX_LABEL_BYTES = 200;

	private ?DeterministicZip $zip = null;

	private string $title;

	private string $subtitle;

	private DocxLayout $layout;

	private string $page_label = self::PAGE_LABEL;

	private string $total_label = self::PAGE_OF_TOTAL_LABEL;

	/** @var list<ColumnFormat> */
	private array $formats = array();

	private ?ReportImage $logo = null;

	private string $logo_alt = '';

	private ?GroupBreaks $groups = null;

	private string $language = '';

	private ?DocxTemplate $template = null;

	private int $columns = 0;

	/** @var list<int> Column widths in twips (the table grid). */
	private array $grid = array();

	private bool $landscape = false;

	/** @var list<array{path:string,type:string|null,rel:string|null,ref:string|null,bytes:string}>|null The package parts, built once at start(). */
	private ?array $parts = null;

	/**
	 * @param string          $title    The document's title line (the caller
	 *                                  composes it -- typically the table name).
	 * @param string          $subtitle An optional provenance line under the
	 *                                  title (typically the export date). An
	 *                                  input like any other: the writer reads
	 *                                  no clock itself.
	 * @param DocxLayout|null $layout   The layout subset in force. Null (and
	 *                                  any caller that predates it) reads as
	 *                                  the DEFAULT layout: the flat document
	 *                                  this class has always produced, now
	 *                                  with a repeating header row and the
	 *                                  minimal styles part declaring its
	 *                                  document defaults.
	 */
	public function __construct( string $title, string $subtitle = '', ?DocxLayout $layout = null ) {
		$this->title    = $title;
		$this->subtitle = $subtitle;
		$this->layout   = $layout ?? new DocxLayout();
	}

	/**
	 * The footer's texts, localized by the caller: `%1$d` becomes Word's
	 * PAGE field, `%2$d` its NUMPAGES field, `%%` a percent sign. A format
	 * missing its placeholders (or over 200 bytes) keeps the English
	 * default. Before start().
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
	 * Per-column alignment, relative width and summing, one per label.
	 * Before start().
	 *
	 * @param list<ColumnFormat> $formats
	 */
	public function set_columns( array $formats ): void {
		$this->before_start();
		$this->formats = $formats;
	}

	/** A logo above the title (`ReportImage`); $alt is its description. Before start(). */
	public function set_logo( ReportImage $image, string $alt ): void {
		$this->before_start();
		$this->logo     = $image;
		$this->logo_alt = $alt;
	}

	/** Group breaks and subtotals (`GroupBreaks`). Before start(). */
	public function set_grouping( GroupBreaks $groups ): void {
		$this->before_start();
		$this->groups = $groups;
	}

	/** The document language (BCP 47, e.g. `en-GB`) for Word's proofing; anything else is ignored. Before start(). */
	public function set_language( string $tag ): void {
		$this->before_start();
		if ( 1 === preg_match( '/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{1,8}){0,4}\z/', $tag ) ) {
			$this->language = $tag;
		}
	}

	/** An admin's validated Word template: its styles, header and footer are the document's. Before start(). */
	public function set_template( DocxTemplate $template ): void {
		$this->before_start();
		$this->template = $template;
	}

	/**
	 * Opens the document against a byte sink and writes the front matter
	 * (title lines, or the report flavor's title page and page break) and
	 * the table's header row. The sink receives every archive byte in
	 * order; the caller's cap/limit discipline applies to what passes
	 * through it exactly as it does for the CSV bytes.
	 *
	 * @param callable(string):void $sink
	 * @param list<string>          $labels Header labels, one per column.
	 */
	public function start( callable $sink, array $labels ): void {
		$this->columns = count( $labels );
		if ( array() !== $this->formats && count( $this->formats ) !== $this->columns ) {
			throw new \InvalidArgumentException( 'One column format per label.' );
		}
		if ( array() === $this->formats ) {
			$this->formats = array_fill( 0, $this->columns, new ColumnFormat() );
		}
		$this->landscape = $this->columns > PdfWriter::landscape_above_for( $this->layout );
		$this->grid      = $this->grid_widths();

		$this->zip   = new DeterministicZip( $sink );
		$this->parts = null;

		$parts = $this->package_parts();
		$this->zip->file( '[Content_Types].xml', $this->content_types( $parts ) );
		$this->zip->file( '_rels/.rels', self::ROOT_RELS );
		$this->zip->file( self::DOCUMENT_RELS_PART, $this->document_rels() );
		foreach ( $parts as $part ) {
			$this->zip->file( $part['path'], $part['bytes'] );
		}

		$this->zip->begin( self::DOCUMENT_PART );
		$this->document_write(
			self::XML_HEAD . '<w:document xmlns:w="' . self::NS_W . '"'
			. ( $this->needs_r_namespace() ? ' xmlns:r="' . self::NS_R . '"' : '' )
			. ( null !== $this->logo ? ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"' : '' )
			. '><w:body>'
		);

		if ( null !== $this->logo ) {
			$this->document_write( $this->logo_paragraph( $this->logo ) );
		}
		// The title line and the provenance line under it are the same two
		// paragraphs in BOTH presentations; the report flavor stands them on
		// their own page and adds the bounded introduction before the break.
		// With a template, they take its Title and Subtitle styles instead
		// of the writer's direct formatting.
		$title_style = null === $this->template ? null : $this->template->style_id( 'Title' );
		$this->document_write(
			null === $title_style
				? '<w:p><w:pPr><w:spacing w:after="120"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="32"/><w:szCs w:val="32"/></w:rPr>'
					. self::runs_text( $this->title ) . '</w:r></w:p>'
				: '<w:p><w:pPr><w:pStyle w:val="' . self::escape( $title_style ) . '"/></w:pPr><w:r>' . self::runs_text( $this->title ) . '</w:r></w:p>'
		);
		if ( '' !== $this->subtitle ) {
			$subtitle_style = null === $this->template ? null : $this->template->style_id( 'Subtitle' );
			$this->document_write(
				null === $subtitle_style
					? '<w:p><w:pPr><w:spacing w:after="240"/></w:pPr><w:r><w:rPr><w:color w:val="595959"/></w:rPr>'
						. self::runs_text( $this->subtitle ) . '</w:r></w:p>'
					: '<w:p><w:pPr><w:pStyle w:val="' . self::escape( $subtitle_style ) . '"/></w:pPr><w:r>' . self::runs_text( $this->subtitle ) . '</w:r></w:p>'
			);
		}
		if ( $this->layout->is_report() ) {
			if ( '' !== $this->layout->intro() ) {
				$this->document_write(
					'<w:p><w:pPr><w:spacing w:after="240"/></w:pPr><w:r>'
					. self::runs_text( $this->layout->intro() ) . '</w:r></w:p>'
				);
			}
			// The one explicit section boundary the layout subset offers: the
			// title page ENDS here, the data starts on a fresh page. Word's
			// native break -- one element, fully deterministic.
			$this->document_write( '<w:p><w:r><w:br w:type="page"/></w:r></w:p>' );
		}

		// The grid: fixed widths in twips when the admin chose relative
		// widths, otherwise equal shares Word autofits from the content.
		$weighted = null !== ColumnFormat::weights( $this->formats );
		$grid     = '<w:tblGrid>';
		foreach ( $this->grid as $width ) {
			$grid .= '<w:gridCol w:w="' . $width . '"/>';
		}
		$this->document_write(
			'<w:tbl><w:tblPr>'
			. ( $weighted ? '<w:tblW w:w="' . array_sum( $this->grid ) . '" w:type="dxa"/>' : '<w:tblW w:w="0" w:type="auto"/>' )
			. self::TABLE_BORDERS
			. ( $weighted ? '<w:tblLayout w:type="fixed"/>' : '' )
			. '</w:tblPr>' . $grid . '</w:tblGrid>'
		);

		// tblHeader: Word repeats this row at the top of every page the table
		// spans. One native row property, not a layout engine -- and strictly
		// better in BOTH presentations, so it is not an option.
		$cells = '';
		foreach ( $labels as $column => $label ) {
			$cells .= '<w:tc><w:tcPr>' . $this->cell_width( $column ) . '<w:shd w:val="clear" w:color="auto" w:fill="F2F2F2"/></w:tcPr>' . self::cell_paragraph( $label, true, $this->formats[ $column ]->resolved() ) . '</w:tc>';
		}
		$this->document_write( '<w:tr><w:trPr><w:tblHeader/></w:trPr>' . $cells . '</w:tr>' );
	}

	/**
	 * One data row. $cells is aligned with the labels passed to start();
	 * each entry is `TypeCaster::export_cell()`'s shape or null.
	 *
	 * @param list<array{t:string,v:string|int}|null> $cells
	 */
	public function row( array $cells ): void {
		if ( null === $this->zip ) {
			throw new \LogicException( 'start() was not called' );
		}
		if ( null !== $this->groups ) {
			foreach ( $this->groups->before( $cells ) as $event ) {
				$this->document_write( $this->group_row( $event ) );
			}
		}
		$xml = '<w:tr>';
		foreach ( $cells as $column => $cell ) {
			$format = $this->formats[ $column ] ?? new ColumnFormat();
			$width  = $this->cell_width( $column );
			$xml   .= '<w:tc>' . ( '' === $width ? '' : '<w:tcPr>' . $width . '</w:tcPr>' ) . self::cell_paragraph( CellText::of( $cell ), false, $format->resolved( null !== $cell && 'num' === $cell['t'] ) ) . '</w:tc>';
		}
		$this->document_write( $xml . '</w:tr>' );
	}

	/** Closes the table, the body, the entry and the archive. */
	public function finish(): void {
		$zip = $this->zip;
		if ( null === $zip ) {
			throw new \LogicException( 'start() was not called' );
		}
		if ( null !== $this->groups ) {
			foreach ( $this->groups->finish() as $event ) {
				$this->document_write( $this->group_row( $event ) );
			}
		}
		// Word requires a paragraph after a table before the section break.
		// The report flavor's footer line IS that paragraph when present;
		// otherwise the bare one keeps the body exactly as it has always
		// been.
		$footer = $this->layout->is_report() && '' !== $this->layout->footer()
			? '<w:p><w:pPr><w:spacing w:before="240"/></w:pPr><w:r><w:rPr><w:color w:val="595959"/><w:sz w:val="18"/><w:szCs w:val="18"/></w:rPr>'
				. self::runs_text( $this->layout->footer() ) . '</w:r></w:p>'
			: '<w:p/>';
		$zip->write( '</w:tbl>' . $footer . $this->section() . '</w:body></w:document>' );
		$zip->end();
		$zip->finish();
		$this->zip = null;
	}

	private function before_start(): void {
		if ( null !== $this->zip ) {
			throw new \LogicException( 'Set the document options before start().' );
		}
	}

	/**
	 * The section: header and footer references (the template's, or the
	 * writer's own page-number footer), the page size (turned landscape
	 * above the derived column threshold), and the margins in twips. The
	 * footer sits half the bottom margin above the page edge, so it never
	 * pushes the body up.
	 */
	private function section(): string {
		list( $width, $height ) = self::PAGE_SIZES[ $this->layout->paper() ] ?? self::PAGE_SIZES[ DocxLayout::PAPER_A4 ];
		$size                   = $this->landscape
			? '<w:pgSz w:w="' . $height . '" w:h="' . $width . '" w:orient="landscape"/>'
			: '<w:pgSz w:w="' . $width . '" w:h="' . $height . '"/>';
		$refs                   = '';
		foreach ( $this->relationships() as $rel ) {
			if ( 'header' === $rel['ref'] || 'footer' === $rel['ref'] ) {
				$refs .= '<w:' . $rel['ref'] . 'Reference w:type="default" r:id="' . $rel['id'] . '"/>';
			}
		}
		$top    = $this->layout->margin_twips( 'top' );
		$bottom = $this->layout->margin_twips( 'bottom' );

		return '<w:sectPr>' . $refs . $size
			. '<w:pgMar w:top="' . $top . '" w:right="' . $this->layout->margin_twips( 'right' ) . '" w:bottom="' . $bottom . '" w:left="' . $this->layout->margin_twips( 'left' )
			. '" w:header="' . intdiv( $top, 2 ) . '" w:footer="' . intdiv( $bottom, 2 ) . '" w:gutter="0"/></w:sectPr>';
	}

	/**
	 * Every part besides the document and the package's own rels, in the
	 * order they are written: styles (the writer's or the template's), the
	 * template's other parts, the page-number footer (unless the template
	 * brings a footer), the logo. Each carries its content type (null: the
	 * extension's Default) and, when the document part links it, its
	 * relationship.
	 *
	 * @return list<array{path:string,type:string|null,rel:string|null,ref:string|null,bytes:string}>
	 */
	private function package_parts(): array {
		if ( null !== $this->parts ) {
			return $this->parts;
		}
		$parts      = array(
			array(
				'path'  => self::STYLES_PART,
				'type'  => 'application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml',
				'rel'   => 'styles',
				'ref'   => null,
				'bytes' => null === $this->template ? $this->styles_part() : $this->template->styles(),
			),
		);
		$has_footer = false;
		if ( null !== $this->template ) {
			foreach ( $this->template->parts() as $part ) {
				$parts[]    = $part;
				$has_footer = $has_footer || 'footer' === $part['ref'];
			}
		}
		if ( ! $has_footer ) {
			$parts[] = array(
				'path'  => self::FOOTER_PART,
				'type'  => 'application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml',
				'rel'   => 'footer',
				'ref'   => 'footer',
				'bytes' => $this->footer_part(),
			);
		}
		if ( null !== $this->logo ) {
			$parts[] = array(
				'path'  => 'word/media/logo.' . $this->logo->extension(),
				'type'  => null,
				'rel'   => 'image',
				'ref'   => 'logo',
				'bytes' => $this->logo->bytes(),
			);
		}
		$this->parts = $parts;

		return $parts;
	}

	/**
	 * The document part's relationships, numbered in part order (rId1...).
	 *
	 * @return list<array{id:string,type:string,target:string,ref:string|null}>
	 */
	private function relationships(): array {
		$rels = array();
		foreach ( $this->package_parts() as $part ) {
			if ( null === $part['rel'] ) {
				continue;
			}
			$rels[] = array(
				'id'     => 'rId' . ( count( $rels ) + 1 ),
				'type'   => $part['rel'],
				'target' => substr( $part['path'], strlen( 'word/' ) ),
				'ref'    => $part['ref'],
			);
		}

		return $rels;
	}

	/** @param list<array{path:string,type:string|null,rel:string|null,ref:string|null,bytes:string}> $parts */
	private function content_types( array $parts ): string {
		$defaults  = array(
			'rels' => 'application/vnd.openxmlformats-package.relationships+xml',
			'xml'  => 'application/xml',
		);
		$overrides = '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>';
		foreach ( $parts as $part ) {
			if ( null === $part['type'] ) {
				// A media part (or a template part's own .rels): typed by its
				// extension's Default, declared once.
				$extension = strtolower( (string) pathinfo( $part['path'], PATHINFO_EXTENSION ) );
				if ( ! isset( $defaults[ $extension ] ) ) {
					$defaults[ $extension ] = 'jpg' === $extension || 'jpeg' === $extension ? 'image/jpeg' : 'image/' . $extension;
				}
				continue;
			}
			$overrides .= '<Override PartName="/' . self::escape( $part['path'] ) . '" ContentType="' . self::escape( $part['type'] ) . '"/>';
		}
		$xml = self::XML_HEAD . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">';
		foreach ( $defaults as $extension => $type ) {
			$xml .= '<Default Extension="' . self::escape( (string) $extension ) . '" ContentType="' . self::escape( $type ) . '"/>';
		}

		return $xml . $overrides . '</Types>';
	}

	private function document_rels(): string {
		$xml = self::XML_HEAD . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
		foreach ( $this->relationships() as $rel ) {
			$xml .= '<Relationship Id="' . $rel['id'] . '" Type="' . self::REL . $rel['type'] . '" Target="' . self::escape( $rel['target'] ) . '"/>';
		}

		return $xml . '</Relationships>';
	}

	/** Whether the document part names relationships (it always names its footer or the template's parts). */
	private function needs_r_namespace(): bool {
		foreach ( $this->relationships() as $rel ) {
			if ( null !== $rel['ref'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The page-number footer: one right-aligned 9 pt grey paragraph, the
	 * localized label with Word's PAGE (and NUMPAGES) fields where its
	 * placeholders were. Word computes the numbers when it lays the
	 * document out; the cached result in each field is `1`, what a reader
	 * that does not compute fields shows.
	 */
	private function footer_part(): string {
		$format = $this->layout->numbers_pages_of_total() ? $this->total_label : $this->page_label;
		$pieces = preg_split( '/(%1\$d|%2\$d)/', str_replace( '%%', "\u{E000}", $format ), -1, PREG_SPLIT_DELIM_CAPTURE );
		$runs   = '';
		$rpr    = '<w:rPr><w:color w:val="595959"/><w:sz w:val="18"/><w:szCs w:val="18"/></w:rPr>';
		foreach ( is_array( $pieces ) ? $pieces : array() as $piece ) {
			if ( '%1$d' === $piece || '%2$d' === $piece ) {
				$runs .= '<w:fldSimple w:instr=" ' . ( '%1$d' === $piece ? 'PAGE' : 'NUMPAGES' ) . ' "><w:r>' . $rpr . '<w:t>1</w:t></w:r></w:fldSimple>';
				continue;
			}
			if ( '' !== $piece ) {
				$runs .= '<w:r>' . $rpr . '<w:t xml:space="preserve">' . self::escape( str_replace( "\u{E000}", '%', $piece ) ) . '</w:t></w:r>';
			}
		}

		return self::XML_HEAD . '<w:ftr xmlns:w="' . self::NS_W . '"><w:p><w:pPr><w:jc w:val="right"/></w:pPr>' . $runs . '</w:p></w:ftr>';
	}

	/**
	 * The logo paragraph: the image inline, at most 48 pt tall and 40% of the
	 * usable width (the PDF's box), its aspect kept, with its description.
	 */
	private function logo_paragraph( ReportImage $logo ): string {
		$id = '';
		foreach ( $this->relationships() as $rel ) {
			if ( 'logo' === $rel['ref'] ) {
				$id = $rel['id'];
			}
		}
		list( $width, $height ) = $logo->fit( $this->usable_twips() / 20 * PdfWriter::LOGO_MAX_WIDTH_SHARE, PdfWriter::LOGO_MAX_HEIGHT );
		$cx                     = (int) round( $width * self::EMU_PER_POINT );
		$cy                     = (int) round( $height * self::EMU_PER_POINT );
		$alt                    = self::escape( '' === trim( $this->logo_alt ) ? $this->title : $this->logo_alt );
		$a                      = 'http://schemas.openxmlformats.org/drawingml/2006/main';
		$pic                    = 'http://schemas.openxmlformats.org/drawingml/2006/picture';

		return '<w:p><w:pPr><w:spacing w:after="120"/></w:pPr><w:r><w:drawing>'
			. '<wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="' . $cx . '" cy="' . $cy . '"/>'
			. '<wp:docPr id="1" name="Logo" descr="' . $alt . '"/>'
			. '<wp:cNvGraphicFramePr><a:graphicFrameLocks xmlns:a="' . $a . '" noChangeAspect="1"/></wp:cNvGraphicFramePr>'
			. '<a:graphic xmlns:a="' . $a . '"><a:graphicData uri="' . $pic . '"><pic:pic xmlns:pic="' . $pic . '">'
			. '<pic:nvPicPr><pic:cNvPr id="1" name="logo.' . $logo->extension() . '" descr="' . $alt . '"/><pic:cNvPicPr/></pic:nvPicPr>'
			. '<pic:blipFill><a:blip r:embed="' . $id . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
			. '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
			. '</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>';
	}

	/** The usable width in twips: the oriented page width less the left and right margins. */
	private function usable_twips(): int {
		list( $width, $height ) = self::PAGE_SIZES[ $this->layout->paper() ] ?? self::PAGE_SIZES[ DocxLayout::PAPER_A4 ];

		return ( $this->landscape ? $height : $width ) - $this->layout->margin_twips( 'left' ) - $this->layout->margin_twips( 'right' );
	}

	/**
	 * The table grid in twips: the admin's relative widths as shares of the
	 * usable width (the last column absorbing the rounding, so the table
	 * meets the right margin exactly), or equal shares Word autofits.
	 *
	 * @return list<int>
	 */
	private function grid_widths(): array {
		if ( 0 === $this->columns ) {
			return array();
		}
		$usable  = $this->usable_twips();
		$weights = ColumnFormat::weights( $this->formats ) ?? array_fill( 0, $this->columns, 1 );
		$sum     = array_sum( $weights );
		$grid    = array();
		$taken   = 0;
		foreach ( $weights as $index => $weight ) {
			$width  = $index === $this->columns - 1 ? $usable - $taken : intdiv( $usable * $weight, $sum );
			$grid[] = $width;
			$taken += $width;
		}

		return $grid;
	}

	private function cell_width( int $column ): string {
		return null === ColumnFormat::weights( $this->formats ) ? '' : '<w:tcW w:w="' . ( $this->grid[ $column ] ?? 0 ) . '" w:type="dxa"/>';
	}

	/**
	 * A group event as a table row: a heading spans every column (bold, a
	 * light fill, kept with the row after it); a subtotal or total is bold
	 * under a heavier top rule, its sums aligned like their columns.
	 *
	 * @param array{kind:string,text:string,cells:list<string>,sums:array<int,string>} $event
	 */
	private function group_row( array $event ): string {
		if ( GroupBreaks::HEADING === $event['kind'] ) {
			return '<w:tr><w:trPr><w:cantSplit/></w:trPr><w:tc><w:tcPr>' . ( null === ColumnFormat::weights( $this->formats ) ? '' : '<w:tcW w:w="' . array_sum( $this->grid ) . '" w:type="dxa"/>' )
				. '<w:gridSpan w:val="' . $this->columns . '"/><w:shd w:val="clear" w:color="auto" w:fill="F9F9F9"/></w:tcPr>'
				. self::cell_paragraph( $event['text'], true, ColumnFormat::ALIGN_LEFT, true ) . '</w:tc></w:tr>';
		}
		$size = GroupBreaks::TOTAL === $event['kind'] ? '12' : '8';
		$xml  = '<w:tr><w:trPr><w:cantSplit/></w:trPr>';
		foreach ( $event['cells'] as $column => $text ) {
			$format = $this->formats[ $column ] ?? new ColumnFormat();
			$xml   .= '<w:tc><w:tcPr>' . $this->cell_width( $column ) . '<w:tcBorders><w:top w:val="single" w:sz="' . $size . '" w:space="0" w:color="auto"/></w:tcBorders></w:tcPr>'
				. self::cell_paragraph( $text, true, $format->resolved( $format->summed() ) ) . '</w:tc>';
		}

		return $xml . '</w:tr>';
	}

	/**
	 * The minimal styles part: the document-level defaults the curated
	 * layout carries (one core font, one body size, the language when the
	 * caller names one) and the default paragraph style Word expects a
	 * styles part to name. Nothing else -- no named character styles, no
	 * theme, no font table: the six curated faces are metric-safe core
	 * fonts that need none.
	 */
	private function styles_part(): string {
		$font = self::escape( $this->layout->font() );
		$size = (string) $this->layout->size();

		return self::XML_HEAD
			. '<w:styles xmlns:w="' . self::NS_W . '">'
			. '<w:docDefaults><w:rPrDefault><w:rPr>'
			. '<w:rFonts w:ascii="' . $font . '" w:hAnsi="' . $font . '" w:eastAsia="' . $font . '" w:cs="' . $font . '"/>'
			. '<w:sz w:val="' . $size . '"/><w:szCs w:val="' . $size . '"/>'
			. ( '' === $this->language ? '' : '<w:lang w:val="' . self::escape( $this->language ) . '"/>' )
			. '</w:rPr></w:rPrDefault>'
			. '<w:pPrDefault><w:pPr><w:spacing w:after="0" w:line="240" w:lineRule="auto"/></w:pPr></w:pPrDefault>'
			. '</w:docDefaults>'
			. '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
			. '</w:styles>';
	}

	private function document_write( string $bytes ): void {
		if ( null !== $this->zip ) {
			$this->zip->write( $bytes );
		}
	}

	/**
	 * One table-cell paragraph: tight spacing, optional bold (the header
	 * row), the alignment (`left` writes nothing: Word's default), the text
	 * as a single escaped run. An empty text emits no run -- the paragraph
	 * alone is the empty cell. Escaping happens HERE, at the point of output;
	 * callers pass plain display text.
	 *
	 * @param string $text      Plain cell or label text.
	 * @param bool   $bold      Header-row weight.
	 * @param string $align     left, center or right.
	 * @param bool   $keep_next Keep with the next row (a group heading).
	 */
	private static function cell_paragraph( string $text, bool $bold = false, string $align = ColumnFormat::ALIGN_LEFT, bool $keep_next = false ): string {
		$run = '' === $text
			? ''
			: '<w:r>' . ( $bold ? '<w:rPr><w:b/></w:rPr>' : '' ) . self::runs_text( $text ) . '</w:r>';
		return '<w:p><w:pPr>' . ( $keep_next ? '<w:keepNext/>' : '' ) . '<w:spacing w:after="0" w:line="240" w:lineRule="auto"/>'
			. ( ColumnFormat::ALIGN_LEFT === $align ? '' : '<w:jc w:val="' . $align . '"/>' ) . '</w:pPr>' . $run . '</w:p>';
	}

	/**
	 * The text of one run: `<w:t>` with the escaped text, a soft hyphen
	 * (U+00AD) becoming Word's own optional hyphen (`<w:softHyphen/>`) so
	 * Word breaks there with a hyphen and shows nothing otherwise.
	 */
	private static function runs_text( string $text ): string {
		$pieces = explode( "\u{00AD}", $text );
		$out    = array();
		foreach ( $pieces as $piece ) {
			$out[] = '' === $piece ? '' : '<w:t xml:space="preserve">' . self::escape( $piece ) . '</w:t>';
		}

		return implode( '<w:softHyphen/>', $out );
	}

	private static function escape( string $value ): string {
		// Control characters other than tab/newline/CR are not representable
		// in XML 1.0; substituting the replacement character keeps the part
		// parsable instead of poisoning the whole document -- the same
		// discipline as the workbook writer's escape.
		$value = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', "\u{FFFD}", $value );
		return htmlspecialchars( is_string( $value ) ? $value : '', ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}
}
