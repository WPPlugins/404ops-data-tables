<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Minimal .xlsx writer: a zip of five small XML parts.
 *
 * Every cell is written as an INLINE STRING (`t="inlineStr"`). That avoids a
 * shared-string table entirely, which halves the code and removes a whole class
 * of index-out-of-range bug -- at the cost of a slightly larger file, which is
 * the right trade for an export nobody re-opens a thousand times.
 *
 * Every cell also goes through `CsvWriter::neutralize()` before it is
 * written, same as `CsvWriter::build()`'s own CSV output -- a spreadsheet
 * opening a `.xlsx` file executes a leading `=`, `+`, `-` or `@` exactly the
 * same way it would in a `.csv`. There is no reader-side equivalent here:
 * neutralisation belongs at write time only, for the same reason
 * `CsvWriter`'s own docblock gives.
 *
 * DEVIATION from the task-5-brief.md reference body: `build()` writes its zip
 * to a plain `tempnam( sys_get_temp_dir(), ... )` path and cleans up with
 * `unlink()`, not `wp_tempnam()` / `wp_delete_file()`. `ZipArchive::open()`
 * needs a real filesystem path either way -- no stream wrapper is a stand-in
 * -- so this is a pure dependency removal with zero behaviour change, needed
 * because the pinned `XlsxWriterTest` is a bare `PHPUnit\Framework\TestCase`
 * with no WordPress loaded and no Brain Monkey mocking, and three of its
 * tests call `build()` directly. `wp_tempnam()`/`wp_delete_file()` would
 * fatal there as undefined functions. This codebase already carries the same
 * fix for the same reason in `tests/Unit/Import/CsvReaderTest.php` (see its
 * `phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink` comments:
 * "wp_delete_file() is unavailable in this bare TestCase (no WordPress
 * loaded)"), and `Import\CsvReader` itself never calls a WP filesystem
 * function for the same structural reason.
 *
 * @since 0.1.0
 */
final class XlsxWriter {

	public static function is_supported(): bool {
		return class_exists( 'ZipArchive' );
	}

	public static function cell_ref( int $col, int $row ): string {
		$letters = '';
		$n       = $col + 1;

		while ( $n > 0 ) {
			$rem     = ( $n - 1 ) % 26;
			$letters = chr( 65 + $rem ) . $letters;
			$n       = intdiv( $n - $rem - 1, 26 );
		}

		return $letters . $row;
	}

	/**
	 * @param string[]                 $header
	 * @param \Generator<int,string[]> $rows
	 */
	public static function build( string $sheet_name, array $header, \Generator $rows ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_tempnam -- see this class's own docblock: unit-tested as a bare PHPUnit\Framework\TestCase with no WordPress loaded, so wp_tempnam() is unavailable; ZipArchive needs a real filesystem path regardless of which temp-name helper creates it.
		$path = tempnam( sys_get_temp_dir(), 'ops404-dt-export' );

		if ( false === $path ) {
			return '';
		}

		$zip = new \ZipArchive();
		$zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );

		$zip->addFromString( '[Content_Types].xml', self::content_types() );
		$zip->addFromString( '_rels/.rels', self::root_rels() );
		$zip->addFromString( 'xl/workbook.xml', self::workbook( $sheet_name ) );
		$zip->addFromString( 'xl/_rels/workbook.xml.rels', self::workbook_rels() );
		$zip->addFromString( 'xl/worksheets/sheet1.xml', self::sheet( $header, $rows ) );

		$zip->close();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- see this class's own docblock; reads back the temp file this same method just wrote, not a remote URL.
		$bytes = file_get_contents( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- see this class's own docblock; wp_delete_file() is unavailable in the bare-TestCase unit suite.
		unlink( $path ); // nosemgrep: php.lang.security.unlink-use.unlink-use -- $path is this method's own tempnam() output above (line 67), never request-controlled.

		return false === $bytes ? '' : $bytes;
	}

	/**
	 * ONLY EVER called from a `load-{$page_hook}` handler -- see
	 * `CsvWriter::stream()`'s own docblock for why.
	 *
	 * @param string[]                 $header
	 * @param \Generator<int,string[]> $rows
	 */
	public static function stream( string $filename, string $sheet_name, array $header, \Generator $rows ): void {
		nocache_headers();
		header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary xlsx bytes, not HTML.
		echo self::build( $sheet_name, $header, $rows );
	}

	/**
	 * @param string[]                 $header
	 * @param \Generator<int,string[]> $rows
	 */
	private static function sheet( array $header, \Generator $rows ): string {
		$xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

		$xml .= self::row( $header, 1 );
		$n    = 2;

		foreach ( $rows as $row ) {
			$xml .= self::row( $row, $n );
			++$n;
		}

		return $xml . '</sheetData></worksheet>';
	}

	/**
	 * @param string[] $cells
	 */
	private static function row( array $cells, int $index ): string {
		$xml = '<row r="' . $index . '">';
		$col = 0;

		foreach ( $cells as $cell ) {
			// CsvWriter::neutralize(), not a copy of it: CsvWriter::build()
			// and XlsxWriter::build() are each called directly by OTHER
			// tasks' report/activity exports (T16, T24), not only through
			// TableExporter's shared rows() generator -- neutralizing once
			// in TableExporter::rows() instead of here would leave those
			// other callers' .xlsx output unprotected.
			$xml .= '<c r="' . self::cell_ref( $col, $index ) . '" t="inlineStr"><is><t>'
				. htmlspecialchars( CsvWriter::neutralize( $cell ), ENT_QUOTES | ENT_XML1, 'UTF-8' )
				. '</t></is></c>';
			++$col;
		}

		return $xml . '</row>';
	}

	private static function content_types(): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
			. '<Default Extension="xml" ContentType="application/xml"/>'
			. '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
			. '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
			. '</Types>';
	}

	private static function root_rels(): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
			. '</Relationships>';
	}

	private static function workbook( string $sheet_name ): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
			. ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
			. '<sheets><sheet name="' . htmlspecialchars( substr( $sheet_name, 0, 31 ), ENT_QUOTES | ENT_XML1, 'UTF-8' )
			. '" sheetId="1" r:id="rId1"/></sheets></workbook>';
	}

	private static function workbook_rels(): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
			. '</Relationships>';
	}
}
