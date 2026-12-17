<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Export;

use Ops404DataTables\Export\ColumnFormat;
use Ops404DataTables\Export\DocxLayout;
use Ops404DataTables\Export\DocxWriter;
use Ops404DataTables\Export\GroupBreaks;
use Ops404DataTables\Export\PdfWriter;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/** Report layout shared by administrator and published exports. */
final class Report {

	/** The settings key this class owns inside the table's settings JSON. */
	public const SETTING = 'docx_report';

	/**
	 * Hard bounds on the admin-authored text. Matching `DocxLayout`'s read
	 * bounds exactly, so a value the editor accepted is never silently
	 * refused at read time -- the two sides cannot drift because these are
	 * the SAME numbers the layout enforces.
	 */
	public const MAX_TITLE_BYTES  = 200;
	public const MAX_INTRO_BYTES  = DocxLayout::MAX_INTRO_BYTES;
	public const MAX_FOOTER_BYTES = DocxLayout::MAX_FOOTER_BYTES;

	/** Most per-column entries stored (a bound, far above any table's column count). */
	public const MAX_COLUMN_SETTINGS = 500;

	/** A stored column key: the shape every source's keys have. */
	private const KEY_PATTERN = '/\A[A-Za-z0-9_.\-]{1,100}\z/';

	/**
	 * The report flavor as stored, read back and re-normalized. A stored
	 * shape corrupted after the fact (a hand-edited settings row, an older
	 * build) degrades field by field to the defaults -- never to a fatal
	 * and never to arbitrary bytes in a document.
	 *
	 * @return array{presentation:string,font:string,size:int,title:string,intro:string,footer:string,paper:string,page_numbers:string,margins:array{top:int,right:int,bottom:int,left:int},pdf_profile:string,logo:int,group_by:string,xlsx_groups:bool,template:bool,columns:array<string,array{align:string,width:int,sum:bool}>}
	 */
	public static function from_table( TableDef $table ): array {
		$raw = $table->setting( self::SETTING );
		$raw = is_array( $raw ) ? $raw : array();

		$layout = DocxLayout::from_array( $raw );
		$title  = isset( $raw['title'] ) && is_string( $raw['title'] ) ? $raw['title'] : '';

		return array(
			'presentation' => $layout->presentation(),
			'font'         => $layout->font(),
			'size'         => $layout->size(),
			'title'        => strlen( $title ) > self::MAX_TITLE_BYTES ? '' : $title,
			'intro'        => $layout->intro(),
			'footer'       => $layout->footer(),
			'paper'        => $layout->paper(),
			'page_numbers' => $layout->page_numbers(),
			'margins'      => $layout->margins(),
			'pdf_profile'  => $layout->pdf_profile(),
			'logo'         => isset( $raw['logo'] ) && is_int( $raw['logo'] ) && $raw['logo'] > 0 ? $raw['logo'] : 0,
			'group_by'     => isset( $raw['group_by'] ) && is_string( $raw['group_by'] ) && 1 === preg_match( self::KEY_PATTERN, $raw['group_by'] ) ? $raw['group_by'] : '',
			'xlsx_groups'  => isset( $raw['xlsx_groups'] ) && is_scalar( $raw['xlsx_groups'] ) && true === $raw['xlsx_groups'],
			'template'     => isset( $raw['template'] ) && is_scalar( $raw['template'] ) && true === $raw['template'],
			'columns'      => self::column_settings( $raw['columns'] ?? null ),
		);
	}

	/**
	 * The document title in force: the admin's report title when one is
	 * stored, otherwise the table's own name -- the same title the flat
	 * document has always carried.
	 */
	public static function title( TableDef $table ): string {
		$title = self::from_table( $table )['title'];

		return '' === $title ? $table->name() : $title;
	}

	/** The "Exported Y-m-d" provenance line: the ONE clock input of a document export. */
	public static function subtitle(): string {
		return sprintf(
			/* translators: %s: export date, as Y-m-d. */
			__( 'Exported %s', '404ops-data-tables' ),
			gmdate( 'Y-m-d' )
		);
	}

	/**
	 * A PDF writer for this table, titled, dated and laid out the way the
	 * Word export is (same title, same "Exported Y-m-d" provenance line --
	 * the ONE clock input, supplied here so the writer stays pure -- same
	 * layout), drawing what the core fonts cannot with the embedded font
	 * stack (`PdfFonts::stack()`: the bundled Noto faces and the admin's
	 * installed font, if it verifies), with the column formats, logo, group
	 * breaks and language of this table's report. Not yet started: the caller
	 * checks the column count against `pdf_accepts_columns()` first.
	 *
	 * @param list<ColumnDef> $columns The authorized projection's columns, in export order.
	 */
	public static function pdf_writer( TableDef $table, array $columns = array() ): PdfWriter {
		$writer = new PdfWriter( self::title( $table ), self::subtitle(), self::layout( $table ), true, PdfFonts::stack() );
		// The running footer in the site's language: the writer calls no
		// translation function, so its texts are supplied here.
		$writer->set_page_labels( self::page_label(), self::page_of_total_label() );
		$writer->set_language( self::language() );
		if ( array() !== $columns ) {
			$formats = self::column_formats( $table, $columns );
			$writer->set_columns( $formats );
			$groups = self::grouping( $table, $columns, $formats );
			if ( null !== $groups ) {
				$writer->set_grouping( $groups );
			}
		}
		$logo = ReportLogo::for_table( $table );
		if ( null !== $logo ) {
			$writer->set_logo( $logo['image'], $logo['alt'] );
		}

		return $writer;
	}

	/**
	 * A Word writer for this table: the same title, provenance line,
	 * layout, column formats, logo and group breaks as the PDF, the
	 * localized page-number footer, and -- when the table opts in and the
	 * site's template verifies -- the admin's Word template.
	 *
	 * @param list<ColumnDef> $columns The authorized projection's columns, in export order.
	 */
	public static function docx_writer( TableDef $table, array $columns = array() ): DocxWriter {
		$writer = new DocxWriter( self::title( $table ), self::subtitle(), self::layout( $table ) );
		$writer->set_page_labels( self::page_label(), self::page_of_total_label() );
		$writer->set_language( self::language() );
		if ( array() !== $columns ) {
			$formats = self::column_formats( $table, $columns );
			$writer->set_columns( $formats );
			$groups = self::grouping( $table, $columns, $formats );
			if ( null !== $groups ) {
				$writer->set_grouping( $groups );
			}
		}
		$logo = ReportLogo::for_table( $table );
		if ( null !== $logo ) {
			$writer->set_logo( $logo['image'], $logo['alt'] );
		}
		if ( self::from_table( $table )['template'] ) {
			$template = DocxTemplates::verified_template();
			if ( null !== $template ) {
				$writer->set_template( $template );
			}
		}

		return $writer;
	}

	/**
	 * The XLSX export's group breaks: only when the table's report groups
	 * AND the admin asked for grouped workbooks (a workbook is data first;
	 * heading and subtotal rows are opt-in there).
	 *
	 * @param list<ColumnDef> $columns
	 */
	public static function xlsx_grouping( TableDef $table, array $columns ): ?GroupBreaks {
		if ( ! self::from_table( $table )['xlsx_groups'] ) {
			return null;
		}

		return self::grouping( $table, $columns, self::column_formats( $table, $columns ) );
	}

	/**
	 * The column formats for the projected columns: number and currency
	 * columns are numeric (right-aligned under `auto`, summed unless the
	 * admin turned it off), the stored alignment and width applied by key.
	 *
	 * @param list<ColumnDef> $columns
	 * @return list<ColumnFormat>
	 */
	public static function column_formats( TableDef $table, array $columns ): array {
		$settings = self::from_table( $table )['columns'];
		$formats  = array();
		foreach ( $columns as $column ) {
			$numeric   = in_array( $column->type(), array( ColumnType::NUMBER, ColumnType::CURRENCY ), true );
			$setting   = $settings[ $column->key() ] ?? array(
				'align' => ColumnFormat::ALIGN_AUTO,
				'width' => 0,
				'sum'   => true,
			);
			$formats[] = new ColumnFormat( $setting['align'], $setting['width'], $numeric, $setting['sum'] );
		}

		return $formats;
	}

	/**
	 * The group breaks, when the stored group column is IN THE PROJECTION
	 * (an unpublished column never groups a public document), with the
	 * localized labels.
	 *
	 * @param list<ColumnDef>    $columns
	 * @param list<ColumnFormat> $formats
	 */
	private static function grouping( TableDef $table, array $columns, array $formats ): ?GroupBreaks {
		$key = self::from_table( $table )['group_by'];
		if ( '' === $key ) {
			return null;
		}
		foreach ( $columns as $index => $column ) {
			if ( $column->key() === $key ) {
				return new GroupBreaks(
					$index,
					$column->label(),
					$formats,
					array(
						/* translators: 1: the grouping column's label, 2: the group's value. Keep %1$s and %2$s. */
						'heading'  => __( '%1$s: %2$s', '404ops-data-tables' ),
						/* translators: shown as the value of a group whose cells are empty. */
						'empty'    => __( '(empty)', '404ops-data-tables' ),
						'subtotal' => __( 'Subtotal', '404ops-data-tables' ),
						'total'    => __( 'Total', '404ops-data-tables' ),
						/* translators: 1: the exact sum, 2: how many cells were not numbers. Keep %1$s and %2$d. */
						'skipped'  => __( '%1$s (%2$d not summed)', '404ops-data-tables' ),
					)
				);
			}
		}

		return null;
	}

	/** The "Page n" footer text, localized. */
	private static function page_label(): string {
		/* translators: %1$d: the page number. Keep %1$d. */
		return __( 'Page %1$d', '404ops-data-tables' );
	}

	/** The "Page n of N" footer text, localized. */
	private static function page_of_total_label(): string {
		/* translators: 1: the page number, 2: the total number of pages. Keep %1$d and %2$d. */
		return __( 'Page %1$d of %2$d', '404ops-data-tables' );
	}

	/** The site language as a BCP 47 tag (`en_GB` becomes `en-GB`), for /Lang and Word's proofing. */
	public static function language(): string {
		return str_replace( '_', '-', (string) get_locale() );
	}

	/** Whether this table's PDF can hold this many columns on its configured paper and margins. */
	public static function pdf_accepts_columns( TableDef $table, int $columns ): bool {
		return PdfWriter::accepts_columns_for( $columns, self::layout( $table ) );
	}

	/**
	 * The 400 message for a table with too many columns for a PDF page: it
	 * names the limit and the two ways out, because a refusal that does not
	 * say what to do next is just a wall. (A squashed PDF would be the
	 * silent alternative -- refused by design.)
	 */
	public static function pdf_too_wide_message( ?TableDef $table = null ): string {
		return sprintf(
			/* translators: %d: the maximum number of columns in a PDF export. */
			__( 'A PDF export holds at most %d columns. Choose fewer columns, or export as XLSX instead. No file was downloaded.', '404ops-data-tables' ),
			PdfWriter::max_columns_for( null === $table ? new DocxLayout() : self::layout( $table ) )
		);
	}

	/** The writer layout for this table's Word and PDF exports. */
	public static function layout( TableDef $table ): DocxLayout {
		return DocxLayout::from_array( self::from_table( $table ) );
	}

	/**
	 * Reduces a submission (the export tab's own POST namespace) to the
	 * storable shape. This method receives the raw array and leaf-sanitizes
	 * every field itself, then hard-bounds the text by truncation the way
	 * the detail-title save applies its bound -- truncation FIRST, so the
	 * layout constructor's whole-field read bound can never refuse a value
	 * this method just stored. Whatever survives is re-run through
	 * `DocxLayout` semantics on every read, so the stored bytes can never
	 * disagree with the writer's enums. With the table, per-column settings
	 * and the group column are kept only for its own column keys, and the
	 * logo only when it is a JPEG or PNG Media Library image.
	 *
	 * @param array<string,mixed> $raw
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $raw, ?TableDef $table = null ): array {
		$presentation = isset( $raw['presentation'] ) && is_string( $raw['presentation'] ) ? sanitize_key( $raw['presentation'] ) : '';
		$font         = isset( $raw['font'] ) && is_string( $raw['font'] ) ? sanitize_text_field( $raw['font'] ) : '';
		$size         = isset( $raw['size'] ) && is_scalar( $raw['size'] ) ? (int) $raw['size'] : 0;
		$paper        = isset( $raw['paper'] ) && is_string( $raw['paper'] ) ? sanitize_key( $raw['paper'] ) : '';
		$page_numbers = isset( $raw['page_numbers'] ) && is_string( $raw['page_numbers'] ) ? sanitize_key( $raw['page_numbers'] ) : '';
		$profile      = isset( $raw['pdf_profile'] ) && is_string( $raw['pdf_profile'] ) ? sanitize_key( $raw['pdf_profile'] ) : '';
		$margins      = array();
		foreach ( DocxLayout::MARGIN_SIDES as $side ) {
			$value = is_array( $raw['margins'] ?? null ) && isset( $raw['margins'][ $side ] ) && is_scalar( $raw['margins'][ $side ] ) && '' !== trim( (string) $raw['margins'][ $side ] ) ? (int) $raw['margins'][ $side ] : DocxLayout::DEFAULT_MARGIN_MM;

			$margins[ $side ] = $value;
		}

		// The curated enums are the whole decision surface: a submitted
		// value that is not an exact member stores as the default, never as
		// an error and never as whatever the submission carried -- the same
		// closed-enum rule the detail destination applies. (Margins out of
		// range are clamped by the layout to the default, the same rule.)
		$layout = new DocxLayout(
			in_array( $presentation, DocxLayout::PRESENTATIONS, true ) ? $presentation : DocxLayout::DEFAULT_PRESENTATION,
			in_array( $font, DocxLayout::FONTS, true ) ? $font : DocxLayout::DEFAULT_FONT,
			in_array( $size, DocxLayout::SIZES, true ) ? $size : DocxLayout::DEFAULT_SIZE,
			isset( $raw['intro'] ) && is_string( $raw['intro'] ) ? self::bound_utf8( sanitize_textarea_field( $raw['intro'] ), self::MAX_INTRO_BYTES ) : '',
			isset( $raw['footer'] ) && is_string( $raw['footer'] ) ? self::bound_utf8( sanitize_text_field( $raw['footer'] ), self::MAX_FOOTER_BYTES ) : '',
			in_array( $paper, DocxLayout::PAPERS, true ) ? $paper : DocxLayout::DEFAULT_PAPER,
			in_array( $page_numbers, DocxLayout::PAGE_NUMBERS, true ) ? $page_numbers : DocxLayout::DEFAULT_PAGE_NUMBERS,
			$margins,
			in_array( $profile, DocxLayout::PDF_PROFILES, true ) ? $profile : DocxLayout::DEFAULT_PDF_PROFILE
		);

		$title = isset( $raw['title'] ) && is_string( $raw['title'] ) ? sanitize_text_field( $raw['title'] ) : '';

		$keys = array();
		if ( null !== $table ) {
			foreach ( $table->columns() as $column ) {
				$keys[ $column->key() ] = true;
			}
		}
		$group_by = isset( $raw['group_by'] ) && is_string( $raw['group_by'] ) ? sanitize_text_field( $raw['group_by'] ) : '';
		$columns  = array();
		if ( is_array( $raw['columns'] ?? null ) ) {
			foreach ( $raw['columns'] as $key => $setting ) {
				$key = (string) $key;
				if ( ! isset( $keys[ $key ] ) || ! is_array( $setting ) || count( $columns ) >= self::MAX_COLUMN_SETTINGS ) {
					continue;
				}
				$align = isset( $setting['align'] ) && is_string( $setting['align'] ) ? sanitize_key( $setting['align'] ) : '';
				$width = isset( $setting['width'] ) && is_scalar( $setting['width'] ) ? (int) $setting['width'] : 0;

				$columns[ $key ] = array(
					'align' => in_array( $align, ColumnFormat::ALIGNS, true ) ? $align : ColumnFormat::ALIGN_AUTO,
					'width' => $width >= 0 && $width <= ColumnFormat::MAX_WEIGHT ? $width : 0,
					'sum'   => ! ( isset( $setting['sum'] ) && is_scalar( $setting['sum'] ) && '0' === (string) $setting['sum'] ),
				);
			}
		}

		return array_merge(
			$layout->to_array(),
			array(
				'title'       => self::bound_utf8( $title, self::MAX_TITLE_BYTES ),
				'logo'        => ReportLogo::accepts( isset( $raw['logo'] ) && is_scalar( $raw['logo'] ) ? absint( $raw['logo'] ) : 0 ),
				'group_by'    => isset( $keys[ $group_by ] ) ? $group_by : '',
				'xlsx_groups' => isset( $raw['xlsx_groups'] ) && is_scalar( $raw['xlsx_groups'] ) && '1' === (string) $raw['xlsx_groups'],
				'template'    => isset( $raw['template'] ) && is_scalar( $raw['template'] ) && '1' === (string) $raw['template'],
				'columns'     => $columns,
			)
		);
	}

	/**
	 * Stored per-column settings, re-normalized on read: well-shaped keys,
	 * closed values, bounded count.
	 *
	 * @return array<string,array{align:string,width:int,sum:bool}>
	 */
	private static function column_settings( mixed $raw ): array {
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $key => $setting ) {
			$key = (string) $key;
			if ( count( $out ) >= self::MAX_COLUMN_SETTINGS || 1 !== preg_match( self::KEY_PATTERN, $key ) || ! is_array( $setting ) ) {
				continue;
			}
			$align = $setting['align'] ?? '';
			$width = $setting['width'] ?? 0;

			$out[ $key ] = array(
				'align' => is_string( $align ) && in_array( $align, ColumnFormat::ALIGNS, true ) ? $align : ColumnFormat::ALIGN_AUTO,
				'width' => is_int( $width ) && $width >= 0 && $width <= ColumnFormat::MAX_WEIGHT ? $width : 0,
				'sum'   => false !== ( $setting['sum'] ?? true ),
			);
		}

		return $out;
	}

	/**
	 * Truncation to a BYTE bound that never splits a UTF-8 character: the
	 * bounds are byte bounds (matching `DocxLayout`'s own byte-counted read
	 * bound exactly), and a byte-wise `substr` alone could leave half a
	 * multi-byte sequence in the stored text. Walking back over at most
	 * three continuation bytes to the last character's start, then keeping
	 * it only when its whole sequence survived the cut, is the whole rule.
	 */
	private static function bound_utf8( string $text, int $max_bytes ): string {
		if ( strlen( $text ) <= $max_bytes ) {
			return $text;
		}
		$cut   = substr( $text, 0, $max_bytes );
		$end   = strlen( $cut ) - 1;
		$start = $end;
		while ( $start >= 0 && ( ord( $cut[ $start ] ) & 0xC0 ) === 0x80 ) {
			--$start;
		}
		if ( $start < 0 ) {
			return '';
		}
		$lead = ord( $cut[ $start ] );
		$need = $lead < 0x80 ? 1 : ( $lead < 0xE0 ? 2 : ( $lead < 0xF0 ? 3 : 4 ) );

		return strlen( $cut ) - $start >= $need ? $cut : substr( $cut, 0, $start );
	}
}
