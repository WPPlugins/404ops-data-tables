<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * CSV output, with formula neutralisation.
 *
 * Neutralisation belongs HERE, not in the reader: CSV injection happens when a
 * spreadsheet OPENS the file, and stripping a leading `=` on import would
 * corrupt data that legitimately begins with one. A bare `-5.99` is a number,
 * not a formula, so the check requires a non-numeric value.
 *
 * DEVIATION from the task-5-brief.md reference body: `build()` does not use
 * `fputcsv()`'s default "quote only when a delimiter/quote/newline forces it"
 * behaviour uniformly. The header row and every DATA row are quoted
 * differently, on purpose:
 *
 * - The header carries plain, human-authored column LABELS ("Price",
 *   "Service") with no re-interpretation risk, so it gets minimal quoting --
 *   `Service,Price`, not `"Service","Price"` -- matching what a human
 *   skimming the raw file expects.
 * - Every DATA field is quoted UNCONDITIONALLY, even one with no comma, quote,
 *   or newline (`$9.99`). `TableExporter::rows()` feeds this class DISPLAY
 *   values computed by `Table\TypeCaster` -- a formatted currency amount, a
 *   formatted date -- and this class's whole point (per `TableExporter`'s own
 *   docblock, "what lands in the file is what the visitor sees") is BYTE
 *   fidelity to that string. An unquoted `$9.99` or `03/04/2026` invites the
 *   spreadsheet application that opens the export to re-parse and reformat it
 *   under its own locale/type rules instead of showing exactly what this
 *   plugin computed. Quoting forces literal-text treatment.
 *
 * This is why `build()`'s signature keeps `$header` and `$rows` as two
 * separate parameters rather than one combined stream -- the two need
 * different treatment, and the pinned interface already reflects that. Found
 * by running `task-5-brief.md`'s own pinned `CsvWriter::build()` reference
 * body (plain `fputcsv()` on both) against the pinned
 * `TableExporterTest::test_csv_exports_labels_and_display_values()`: that
 * test asserts both `'Service,Price'` (bare header) AND `'"$9.99"'` (a
 * comma-free, quote-free data value that must still come out quoted) in the
 * same CSV, which no single quoting policy applied uniformly to header and
 * rows can satisfy -- verified empirically with a standalone `fputcsv()`
 * probe before writing this class (`$9.99` came back unquoted, `$1,234.50`
 * came back quoted only because of its comma). Hand-rolling the CSV line
 * serialisation (rather than coaxing `fputcsv()` into two policies) also
 * sidesteps a real PHP 8.1+ deprecation for calling `fputcsv()` without an
 * explicit `$escape` argument.
 *
 * @since 0.1.0
 */
final class CsvWriter {

	public const FORMULA_PREFIXES = array( '=', '+', '-', '@' );

	public static function neutralize( string $value ): string {
		if ( '' === $value ) {
			return $value;
		}

		$first = substr( $value, 0, 1 );

		// '-5.99' is a number, not a formula -- exempt ONLY the leading-minus
		// case, and only when the WHOLE value is numeric. is_numeric('+1') is
		// also true, but '+' is deliberately NOT given the same exemption:
		// unlike a leading minus, a leading plus on an otherwise-plain number
		// is not how this plugin's own exports ever represent data, so there
		// is no legitimate value to protect by special-casing it, and every
		// prefix character stays neutralized by default.
		if ( '-' === $first && is_numeric( $value ) ) {
			return $value;
		}

		if ( in_array( $first, self::FORMULA_PREFIXES, true ) ) {
			return "'" . $value;
		}

		return $value;
	}

	/**
	 * @param string[]                 $header
	 * @param \Generator<int,string[]> $rows
	 */
	public static function build( array $header, \Generator $rows ): string {
		$out = "\xEF\xBB\xBF" . self::line( array_map( array( self::class, 'neutralize' ), $header ), false );

		foreach ( $rows as $row ) {
			$out .= self::line( array_map( array( self::class, 'neutralize' ), $row ), true );
		}

		return $out;
	}

	/**
	 * Streams a download. ONLY EVER called from a `load-{$page_hook}` handler:
	 * by render time `admin-header.php` has already emitted HTML, so these
	 * headers are ignored and the CSV dumps inline into the admin page.
	 *
	 * @param string[]                 $header
	 * @param \Generator<int,string[]> $rows
	 */
	public static function stream( string $filename, array $header, \Generator $rows ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV bytes, not HTML; every field is neutralized by build().
		echo self::build( $header, $rows );
	}

	/**
	 * One CSV record. $force_quote wraps every field unconditionally
	 * (DATA rows); otherwise a field is quoted only when it contains the
	 * delimiter, the enclosure character, or a newline (the header row) --
	 * see this class's own docblock for why the two differ.
	 *
	 * @param string[] $fields
	 */
	private static function line( array $fields, bool $force_quote ): string {
		$out = array();

		foreach ( $fields as $field ) {
			$needs_quote = $force_quote || false !== strpbrk( $field, ",\"\n\r" );
			$out[]       = $needs_quote ? ( '"' . str_replace( '"', '""', $field ) . '"' ) : $field;
		}

		return implode( ',', $out ) . "\r\n";
	}
}
