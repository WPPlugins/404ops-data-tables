<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

use Ops404DataTables\Support\Money;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * A streaming TYPED .xlsx workbook writer (dt#20): one sheet, a header row,
 * cells whose XLSX types follow the COLUMN types, sane column widths -- and
 * never a formula, a macro or a shared-string table.
 *
 * Typed cells (`TypeCaster::export_cell()`'s shape, the same conversion the
 * JSON writer consumes):
 *
 *  - num  -- `<v>` carries the stored decimal VERBATIM (`2480.0000` keeps
 *    its four digits in the file bytes; Excel then holds its double, which
 *    is the format's own precision ceiling -- an honest limit, not a bug in
 *    this writer).
 *  - date -- a numeric Excel 1900-date-system serial (days since
 *    1899-12-30, correct for every date from 1900-03-01 on) with a
 *    `yyyy-mm-dd` number format, so the cell IS a date. Dates outside the
 *    serial range degrade to ISO text rather than a wrong number.
 *  - time -- a day-fraction serial (seconds/86400, fixed 10 decimals) with
 *    an `hh:mm:ss` format.
 *  - str  -- an inline string, run through `CsvWriter::neutralize()` first
 *    for the same reason the existing `XlsxWriter` does it: a spreadsheet
 *    executes a leading `=`, `+`, `-` or `@` in a cell whatever the file
 *    extension is.
 *  - null -- no cell at all, matching the CSV path's empty field.
 *
 * GROUPS (dt#29, opt-in through `set_grouping()`): the report's group
 * breaks as Excel's own outline -- a bold heading row where a group starts,
 * its rows at outline level 1 (collapsible under the summary row, the way
 * Excel's Data > Subtotal lays a sheet out), and a bold subtotal row after
 * each group plus a grand total, carrying the EXACT decimal sums
 * (`DecimalSum`) as numbers in the column's own format. They are VALUES,
 * not `SUBTOTAL()` formulas: the no-formula rule below stands. A sum that
 * skipped non-numeric text says so as text, like the other documents.
 *
 * Currency and date/time columns carry per-column number formats (the
 * currency code and its minor-unit count come from `ColumnDef` and
 * `Support\Money`), numbers stay General. Formulas, macros, external
 * references and volatile functions are structurally impossible: this
 * writer emits no `<f>` element anywhere and no part of the package other
 * than the six spreadsheet parts below.
 *
 * DETERMINISTIC BYTES: the container is `DeterministicZip` (fixed entry
 * order, fixed 1980-01-01 entry timestamps, no extra fields), and every
 * XML part is generated from the input alone -- no clocks, no ids, no
 * plugin version. Two exports of the same columns and rows produce the
 * identical SHA-256 (pinned by tests).
 *
 * BOUNDED like the CSV path: every row's XML is handed to the sink the
 * moment it is built; nothing accumulates.
 *
 * PHP 8.0; no WordPress functions (unit-tested as a bare TestCase).
 *
 * @since 2.1.0
 */
final class TypedXlsxWriter {

	private const XML_HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

	private const SHEET_PART = 'xl/worksheets/sheet1.xml';

	/** Excel's 1900 date system is only unambiguous from this serial on. */
	private const FIRST_SAFE_DATE_SERIAL = 61;

	private ?DeterministicZip $zip = null;

	/** @var list<ColumnDef> */
	private array $columns;

	private string $sheet_name;

	private int $row_index = 0;

	/** @var array<int,int> Style index per column (0 = General). */
	private array $styles = array();

	/** @var array<int,int> Bold twin of each column's style (grouping only). */
	private array $bold_styles = array();

	private int $bold_text = 0;

	private ?GroupBreaks $groups = null;

	/** Group breaks and subtotals (`GroupBreaks`, over the same columns). Before start(). */
	public function set_grouping( GroupBreaks $groups ): void {
		if ( null !== $this->zip ) {
			throw new \LogicException( 'Set the grouping before start().' );
		}
		$this->groups = $groups;
	}

	/**
	 * @param list<ColumnDef> $columns
	 */
	public function __construct( string $sheet_name, array $columns ) {
		$this->sheet_name = self::sheet_name( $sheet_name );
		$this->columns    = $columns;
	}

	/**
	 * Opens the workbook against a byte sink and writes the header row. The
	 * sink receives every archive byte in order; the caller's cap/limit
	 * discipline applies to what passes through it exactly as it does for
	 * the CSV bytes.
	 *
	 * @param callable(string):void $sink
	 * @param list<string>          $labels Header labels, aligned with the columns.
	 */
	public function start( callable $sink, array $labels ): void {
		$this->zip = new DeterministicZip( $sink );

		$this->zip->file( '[Content_Types].xml', $this->content_types() );
		$this->zip->file( '_rels/.rels', $this->root_rels() );
		$this->zip->file( 'xl/workbook.xml', $this->workbook() );
		$this->zip->file( 'xl/_rels/workbook.xml.rels', $this->workbook_rels() );
		$this->zip->file( 'xl/styles.xml', $this->styles() );

		$this->zip->begin( self::SHEET_PART );
		$outline = null === $this->groups ? '' : '<sheetPr><outlinePr summaryBelow="1"/></sheetPr><sheetFormatPr defaultRowHeight="15" outlineLevelRow="1"/>';
		$this->sheet_write( self::XML_HEAD . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . $outline . $this->cols( $labels ) . '<sheetData>' );

		$cells = '';
		$index = 0;
		foreach ( $this->columns as $column ) {
			$label  = isset( $labels[ $index ] ) && '' !== $labels[ $index ] ? $labels[ $index ] : $column->label();
			$cells .= $this->inline_cell( $index, 1, $label );
			++$index;
		}
		$this->sheet_write( '<row r="1">' . $cells . '</row>' );
		$this->row_index = 1;
	}

	/**
	 * One data row. $cells is aligned with the columns passed to the
	 * constructor; each entry is `TypeCaster::export_cell()`'s shape or null.
	 *
	 * @param list<array{t:string,v:string|int}|null> $cells
	 */
	public function row( array $cells ): void {
		if ( null === $this->zip ) {
			throw new \LogicException( 'start() was not called' );
		}
		if ( null !== $this->groups ) {
			foreach ( $this->groups->before( $cells ) as $event ) {
				$this->group_row( $event );
			}
		}
		++$this->row_index;
		$xml   = '<row r="' . $this->row_index . '"' . ( null === $this->groups ? '' : ' outlineLevel="1"' ) . '>';
		$index = 0;
		foreach ( $this->columns as $column ) {
			$cell = $cells[ $index ] ?? null;
			++$index;
			if ( null !== $cell ) {
				$xml .= $this->cell( $index - 1, $this->row_index, $cell );
			}
		}
		// An all-null row still needs its <row> element so later row numbers
		// stay dense.
		$this->sheet_write( $xml . '</row>' );
	}

	/** Closes the sheet, the entry and the archive. */
	public function finish(): void {
		$zip = $this->zip;
		if ( null === $zip ) {
			throw new \LogicException( 'start() was not called' );
		}
		if ( null !== $this->groups ) {
			foreach ( $this->groups->finish() as $event ) {
				$this->group_row( $event );
			}
		}
		$zip->write( '</sheetData></worksheet>' );
		$zip->end();
		$zip->finish();
		$this->zip = null;
	}

	/**
	 * A group event as a row: the heading as bold text in the first cell; a
	 * subtotal or total with its label as bold text and each complete sum
	 * as a NUMBER in its column's format, bold (an annotated sum stays text).
	 *
	 * @param array{kind:string,text:string,cells:list<string>,sums:array<int,string>} $event
	 */
	private function group_row( array $event ): void {
		++$this->row_index;
		$xml = '<row r="' . $this->row_index . '">';
		if ( GroupBreaks::HEADING === $event['kind'] ) {
			$xml .= $this->inline_cell( 0, $this->row_index, $event['text'], $this->bold_text );
		} else {
			foreach ( $event['cells'] as $column => $text ) {
				if ( isset( $event['sums'][ $column ] ) ) {
					$xml .= '<c r="' . XlsxWriter::cell_ref( $column, $this->row_index ) . '" s="' . ( $this->bold_styles[ $column ] ?? $this->bold_text ) . '"><v>' . $event['sums'][ $column ] . '</v></c>';
				} elseif ( '' !== $text ) {
					$xml .= $this->inline_cell( $column, $this->row_index, $text, $this->bold_text );
				}
			}
		}
		$this->sheet_write( $xml . '</row>' );
	}

	private function sheet_write( string $bytes ): void {
		if ( null !== $this->zip ) {
			$this->zip->write( $bytes );
		}
	}

	/**
	 * @param array{t:string,v:string|int} $cell
	 */
	private function cell( int $col, int $row, array $cell ): string {
		$ref   = XlsxWriter::cell_ref( $col, $row );
		$style = $this->styles[ $col ] ?? 0;

		if ( 'num' === $cell['t'] ) {
			return '<c r="' . $ref . '"' . ( 0 === $style ? '' : ' s="' . $style . '"' ) . '><v>' . (string) $cell['v'] . '</v></c>';
		}

		if ( 'date' === $cell['t'] ) {
			$serial = self::date_serial( (string) $cell['v'] );
			if ( null !== $serial && $serial >= self::FIRST_SAFE_DATE_SERIAL ) {
				return '<c r="' . $ref . '" s="' . $style . '"><v>' . $serial . '</v></c>';
			}
			// Outside the unambiguous serial range (or unparseable, which
			// export_cell never lets happen for this kind): the ISO text,
			// never a wrong number.
			return $this->inline_cell( $col, $row, (string) $cell['v'] );
		}

		if ( 'time' === $cell['t'] ) {
			// Day fraction at a fixed 10 decimals: byte-deterministic, and
			// the sub-microsecond error is invisible at hh:mm:ss.
			return '<c r="' . $ref . '" s="' . $style . '"><v>' . sprintf( '%.10F', ( (int) $cell['v'] ) / 86400 ) . '</v></c>';
		}

		return $this->inline_cell( $col, $row, (string) $cell['v'] );
	}

	private function inline_cell( int $col, int $row, string $value, int $style = 0 ): string {
		return '<c r="' . XlsxWriter::cell_ref( $col, $row ) . '"' . ( 0 === $style ? '' : ' s="' . $style . '"' ) . ' t="inlineStr"><is><t xml:space="preserve">'
			. self::escape( CsvWriter::neutralize( $value ) )
			. '</t></is></c>';
	}

	private static function escape( string $value ): string {
		// Control characters other than tab/newline/CR are not representable
		// in XML 1.0; substituting the replacement character keeps the part
		// parsable instead of poisoning the whole workbook.
		$value = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', "\u{FFFD}", $value );
		return htmlspecialchars( is_string( $value ) ? $value : '', ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	/** Column widths from the header labels: readable, deterministic, no data lookahead.
	 *
	 * @param list<string> $labels
	 */
	private function cols( array $labels ): string {
		if ( array() === $this->columns ) {
			return '';
		}
		$cols = '';
		foreach ( $this->columns as $index => $column ) {
			$label = isset( $labels[ $index ] ) && '' !== $labels[ $index ] ? $labels[ $index ] : $column->label();
			$chars = self::chars( $label ) + 2;
			$width = max( 9.0, min( 45.0, (float) $chars ) );
			$cols .= '<col min="' . ( $index + 1 ) . '" max="' . ( $index + 1 ) . '" width="' . sprintf( '%.1F', $width ) . '" customWidth="1"/>';
		}
		return '<cols>' . $cols . '</cols>';
	}

	private static function chars( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	/**
	 * Builds styles.xml and assigns each column its style index. Number
	 * formats are deduplicated by format code; identical columns share one.
	 */
	private function styles(): string {
		$ids      = array();
		$next     = 164;
		$custom   = array();
		$use_keys = array();
		foreach ( $this->columns as $index => $column ) {
			$code = self::format_code( $column );
			if ( null === $code ) {
				$this->styles[ $index ] = 0;
				continue;
			}
			if ( ! isset( $ids[ $code ] ) ) {
				$ids[ $code ] = $next;
				$custom[]     = '<numFmt numFmtId="' . $next . '" formatCode="' . self::escape( $code ) . '"/>';
				++$next;
			}
			$use_keys[] = array( $index, $ids[ $code ] );
		}

		// cellXfs: index 0 is the default; each formatted column appends one xf.
		$xfs      = '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>';
		$position = 1;
		foreach ( $use_keys as $use_key ) {
			$this->styles[ $use_key[0] ] = $position;
			$xfs                        .= '<xf numFmtId="' . $use_key[1] . '" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>';
			++$position;
		}
		$fonts = '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>';
		if ( null !== $this->groups ) {
			// Grouping: a bold font, bold text, and a bold twin of each
			// formatted column's style for its sums.
			$fonts           = '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>';
			$this->bold_text = $position;
			$xfs            .= '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>';
			++$position;
			foreach ( $use_keys as $use_key ) {
				$this->bold_styles[ $use_key[0] ] = $position;
				$xfs                             .= '<xf numFmtId="' . $use_key[1] . '" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>';
				++$position;
			}
		}

		return self::XML_HEAD
			. '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. ( array() === $custom ? '' : '<numFmts count="' . count( $custom ) . '">' . implode( '', $custom ) . '</numFmts>' )
			. $fonts
			. '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
			. '<borders count="2"><border/><border/></borders>'
			. '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
			. '<cellXfs count="' . $position . '">' . $xfs . '</cellXfs>'
			. '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
			. '</styleSheet>';
	}

	/**
	 * The number format code for a column type, or null for General. The
	 * currency code is quoted literally (its minor-unit width follows
	 * `Support\Money`'s own exponent table).
	 */
	private static function format_code( ColumnDef $column ): ?string {
		switch ( $column->type() ) {
			case ColumnType::CURRENCY:
				return 0 === Money::minor_units( $column->currency() )
					? '"' . strtoupper( $column->currency() ) . '" #,##0'
					: '"' . strtoupper( $column->currency() ) . '" #,##0.' . str_repeat( '0', Money::minor_units( $column->currency() ) );
			case ColumnType::DATE:
				return 'yyyy-mm-dd';
			case ColumnType::TIME:
				return 'hh:mm:ss';
			default:
				return null;
		}
	}

	/** Excel's 1900 date-system anchor: 1899-12-30 00:00:00 UTC as a Unix timestamp. */
	private const EPOCH_1899_12_30 = -2209161600;

	/** Days between 1899-12-30 and a Y-m-d date, or null when out of range. */
	private static function date_serial( string $ymd ): ?int {
		$stamp = strtotime( $ymd . ' 00:00:00 UTC' );
		if ( ! is_int( $stamp ) ) {
			return null;
		}
		return intdiv( $stamp - self::EPOCH_1899_12_30, 86400 );
	}

	/** A legal, in-bounds sheet name: Excel refuses []:*?/\ and 32+ chars. */
	private static function sheet_name( string $name ): string {
		$name = preg_replace( '/[\[\]:*?\/\\\\\x00-\x1F]/u', ' ', $name );
		$name = is_string( $name ) ? trim( $name ) : '';
		if ( '' === $name ) {
			return 'Sheet1';
		}
		$slice = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 31, 'UTF-8' ) : substr( $name, 0, 31 );
		return '' === $slice ? 'Sheet1' : $slice;
	}

	private function content_types(): string {
		return self::XML_HEAD
			. '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
			. '<Default Extension="xml" ContentType="application/xml"/>'
			. '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
			. '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
			. '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
			. '</Types>';
	}

	private function root_rels(): string {
		return self::XML_HEAD
			. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
			. '</Relationships>';
	}

	private function workbook(): string {
		return self::XML_HEAD
			. '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
			. ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
			. '<sheets><sheet name="' . self::escape( $this->sheet_name ) . '" sheetId="1" r:id="rId1"/></sheets></workbook>';
	}

	private function workbook_rels(): string {
		return self::XML_HEAD
			. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
			. '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
			. '</Relationships>';
	}
}
