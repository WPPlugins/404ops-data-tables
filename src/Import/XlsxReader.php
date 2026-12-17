<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Reads .xlsx directly with ZipArchive + XMLReader. No PhpSpreadsheet, no
 * vendored spreadsheet library -- see the design spec §5.2 for the four reasons
 * (PHP floor, distribution hygiene, we need ~5% of it, and we must WRITE xlsx
 * anyway).
 *
 * Four hazards are handled explicitly, each with its own named test:
 *
 * 1. SPARSE CELLS. A row may skip columns entirely. Cells are mapped by their
 *    `r` reference (`A1`, `AB12`), NEVER by position -- position-mapping is the
 *    single most common xlsx-parsing bug and it shifts every later value in the
 *    affected row one column left, silently.
 * 2. ZIP BOMBS. Uncompressed sizes are summed BEFORE any part is extracted, and
 *    both an absolute ceiling and a compression-ratio ceiling are enforced.
 * 3. XXE AND INTERNAL ENTITY EXPANSION ("billion laughs"). Every XMLReader is
 *    opened with LIBXML_NONET, and LIBXML_NOENT is never passed. External
 *    entity loading is off by default in libxml >= 2.9, but the intent is
 *    stated explicitly so it survives a library downgrade. A SEPARATE attack
 *    -- entities defined and expanded entirely within the file's own
 *    internal DTD subset, no external fetch involved -- is small on disk, so
 *    guard_bomb()'s zip-level size/ratio check cannot see it. It does not
 *    reach this code either: readOuterXml()/readString() do not substitute a
 *    defined entity's expansion into the text this class reads, and
 *    independently, libxml2's own entity-expansion-amplification guard (the
 *    same >= 2.9 baseline as above) refuses a repeated/nested entity chain
 *    outright rather than expanding it. Verified directly against this
 *    class's exact read path (XMLReader + readOuterXml()/readString(), not
 *    DOMDocument or SimpleXML, which do not carry the same guarantee), up to
 *    a 10^8 amplification factor, with no memory growth.
 * 4. DATE SERIALS. The 1900 and 1904 systems, plus Excel's phantom
 *    1900-02-29 (serial 60), which offsets everything from 61 onward.
 *
 * Formulas are NEVER evaluated; the cached <v> is read.
 *
 * @since 0.1.0
 */
final class XlsxReader implements SheetLayoutReader {

	public const MAX_UNCOMPRESSED = 268435456; // 256 MB.
	public const MAX_RATIO        = 200;

	/** Excel's own maximum column is `XFD` (16384). Anything longer is malformed -- see column_index(). */
	public const MAX_COLUMN_LETTERS = 3;

	public static function is_supported(): bool {
		return class_exists( 'ZipArchive' ) && class_exists( 'XMLReader' );
	}

	/**
	 * @return array<int,string>
	 * @throws ImportException When the file cannot be opened.
	 */
	public function sheets( string $path ): array {
		$zip = $this->open( $path );

		$xml    = $this->part( $zip, 'xl/workbook.xml' );
		$names  = array();
		$reader = new \XMLReader();

		if ( $reader->XML( $xml, null, LIBXML_NONET ) ) {
			while ( $reader->read() ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- $nodeType/$localName are native \XMLReader properties (ext-xml), not this plugin's naming to change.
				if ( \XMLReader::ELEMENT === $reader->nodeType && 'sheet' === $reader->localName ) {
					$names[] = (string) $reader->getAttribute( 'name' );
				}
			}
			$reader->close();
		}

		$zip->close();

		return $names;
	}

	/**
	 * @return \Generator<int,string[]>
	 * @throws ImportException When the file cannot be opened or is unsafe.
	 */
	public function rows( string $path, int $sheet_index = 0 ): \Generator {
		$zip = $this->open( $path );

		$date1904 = $this->is_1904( $zip );
		$shared   = $this->shared_strings( $zip );
		$styles   = $this->date_styles( $zip );
		$target   = $this->sheet_path( $zip, $sheet_index );

		$xml    = $this->part( $zip, $target );
		$reader = new \XMLReader();

		if ( ! $reader->XML( $xml, null, LIBXML_NONET ) ) {
			$zip->close();
			throw new ImportException(
				esc_html__( 'The worksheet could not be read.', '404ops-data-tables' )
			);
		}

		$row     = array();
		$max_col = -1;

		while ( $reader->read() ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- $nodeType/$localName are native \XMLReader properties (ext-xml), not this plugin's naming to change.
			if ( \XMLReader::ELEMENT === $reader->nodeType && 'row' === $reader->localName ) {
				$row     = array();
				$max_col = -1;
				continue;
			}

			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- $nodeType/$localName are native \XMLReader properties (ext-xml), not this plugin's naming to change.
			if ( \XMLReader::END_ELEMENT === $reader->nodeType && 'row' === $reader->localName ) {
				$out = array();
				for ( $i = 0; $i <= $max_col; $i++ ) {
					$out[] = $row[ $i ] ?? '';
				}

				if ( array() !== $out ) {
					yield $out;
				}
				continue;
			}

			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- $nodeType/$localName are native \XMLReader properties (ext-xml), not this plugin's naming to change.
			if ( \XMLReader::ELEMENT === $reader->nodeType && 'c' === $reader->localName ) {
				$ref   = (string) $reader->getAttribute( 'r' );
				$type  = (string) $reader->getAttribute( 't' );
				$style = $reader->getAttribute( 's' );
				$index = '' === $ref ? $max_col + 1 : self::column_index( $ref );

				$value = $this->cell_value( $reader, $type, $shared );

				// A numeric cell whose style is a date format is a serial.
				if ( '' === $type && '' !== $value && null !== $style && isset( $styles[ (int) $style ] ) && is_numeric( $value ) ) {
					$value = self::serial_to_date( (float) $value, $date1904 );
				}

				$row[ $index ] = $value;
				$max_col       = max( $max_col, $index );
			}
		}

		$reader->close();
		$zip->close();
	}

	/** The most merged ranges layout() reports; a crafted sheet cannot grow the list without bound (the bound every format shares). */
	public const MAX_MERGES = SheetMerges::MAX_RANGES;

	/**
	 * The sheet's row numbering and merged ranges (dt#23 "XLSX merges").
	 *
	 * `rows()` yields a row only when it carries at least one cell, so the
	 * Nth yielded row is NOT necessarily worksheet row N -- a blank spacer
	 * row vanishes from the stream. `rows` here lists the worksheet row
	 * NUMBER of every yielded row, in yield order, so a merge written in
	 * worksheet coordinates can be located in the stream exactly.
	 *
	 * `merges` are the `<mergeCell ref="A2:B3"/>` ranges as
	 * `array( first_row, first_col, last_row, last_col )`: rows are worksheet
	 * numbers (1-based), columns zero-based. Malformed, reversed or
	 * single-cell refs are dropped, and the list is capped at MAX_MERGES --
	 * the cap is a bound on memory, and what it cuts is counted in `dropped`
	 * so the caller can say so. Read-only: nothing is evaluated.
	 *
	 * @return array{rows:list<int>,merges:list<array{0:int,1:int,2:int,3:int}>,dropped:int}
	 * @throws ImportException When the file cannot be opened or is unsafe.
	 */
	public function layout( string $path, int $sheet_index = 0 ): array {
		$zip    = $this->open( $path );
		$target = $this->sheet_path( $zip, $sheet_index );
		$xml    = $this->part( $zip, $target );
		$zip->close();

		$reader = new \XMLReader();
		if ( ! $reader->XML( $xml, null, LIBXML_NONET ) ) {
			throw new ImportException( esc_html__( 'The worksheet could not be read.', '404ops-data-tables' ) );
		}

		$rows    = array();
		$merges  = array();
		$dropped = 0;
		$number  = 0;
		$has     = false;

		while ( $reader->read() ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- native \XMLReader properties.
			$type = $reader->nodeType;
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- native \XMLReader properties.
			$name = $reader->localName;

			if ( \XMLReader::ELEMENT === $type && 'row' === $name ) {
				$ref    = (string) $reader->getAttribute( 'r' );
				$number = 1 === preg_match( '/\A[0-9]{1,7}\z/', $ref ) ? (int) $ref : $number + 1;
				$has    = false;
				continue;
			}

			if ( \XMLReader::ELEMENT === $type && 'c' === $name ) {
				$has = true;
				continue;
			}

			if ( \XMLReader::END_ELEMENT === $type && 'row' === $name ) {
				if ( $has ) {
					$rows[] = $number;
				}
				continue;
			}

			if ( \XMLReader::ELEMENT === $type && 'mergeCell' === $name ) {
				$range = self::parse_range( (string) $reader->getAttribute( 'ref' ) );
				if ( null === $range ) {
					continue;
				}
				if ( count( $merges ) >= self::MAX_MERGES ) {
					++$dropped;
					continue;
				}
				$merges[] = $range;
			}
		}

		$reader->close();

		return array(
			'rows'    => $rows,
			'merges'  => $merges,
			'dropped' => $dropped,
		);
	}

	/**
	 * 'A2:C3' => array( 2, 0, 3, 2 ); anything that is not a well-formed,
	 * forward, multi-cell range is null.
	 *
	 * @return array{0:int,1:int,2:int,3:int}|null
	 */
	private static function parse_range( string $ref ): ?array {
		if ( 1 !== preg_match( '/\A([A-Z]{1,3})([0-9]{1,7}):([A-Z]{1,3})([0-9]{1,7})\z/D', $ref, $m ) ) {
			return null;
		}

		$first_col = self::column_index( $m[1] . '1' );
		$last_col  = self::column_index( $m[3] . '1' );
		$first_row = (int) $m[2];
		$last_row  = (int) $m[4];

		if ( $first_row < 1 || $last_row < $first_row || $last_col < $first_col || ( $first_row === $last_row && $first_col === $last_col ) ) {
			return null;
		}

		return array( $first_row, $first_col, $last_row, $last_col );
	}

	/**
	 * 'A1' => 0, 'AB12' => 27. Two-letter and three-letter columns are real and
	 * common; a single-letter parser silently mis-maps everything past Z.
	 */
	/**
	 * The letter run is capped at MAX_COLUMN_LETTERS deliberately, and the cap
	 * is a refusal rather than a truncation. Excel's own maximum column is
	 * `XFD` (16384) -- three letters -- so a longer run cannot come from a
	 * real workbook. Without the cap the accumulator below silently overflows
	 * PHP's integer range at 15 letters and becomes a float, which this
	 * method's `: int` return type then rejects with an uncaught \TypeError.
	 * That is NOT this class's documented failure mode: ImportException
	 * extends \RuntimeException, a different branch of \Throwable entirely,
	 * so every caller's catch block misses it and a ~1.4 KB crafted file
	 * takes down the import with a fatal. guard_bomb() cannot see this one --
	 * the payload is far too small to trip any size or ratio check.
	 */
	public static function column_index( string $ref ): int {
		$letters = '';

		foreach ( str_split( strtoupper( $ref ) ) as $ch ) {
			if ( $ch < 'A' || $ch > 'Z' ) {
				break;
			}
			$letters .= $ch;

			if ( strlen( $letters ) > self::MAX_COLUMN_LETTERS ) {
				throw new ImportException(
					esc_html__( 'This spreadsheet has a malformed cell reference and cannot be read.', '404ops-data-tables' )
				);
			}
		}

		if ( '' === $letters ) {
			return 0;
		}

		$index = 0;
		foreach ( str_split( $letters ) as $ch ) {
			$index = ( $index * 26 ) + ( ord( $ch ) - 64 );
		}

		return $index - 1;
	}

	/**
	 * Excel's 1900 system believes 1900 was a leap year, so serial 60 is the
	 * non-existent 1900-02-29 and every serial from 61 onward is one day ahead
	 * of the true count.
	 */
	public static function serial_to_date( float $serial, bool $date1904 ): string {
		if ( $date1904 ) {
			$epoch = gmmktime( 0, 0, 0, 1, 1, 1904 );

			return (string) gmdate( 'Y-m-d', (int) ( $epoch + ( $serial * DAY_IN_SECONDS ) ) );
		}

		$days = (int) $serial;

		if ( $days > 59 ) {
			--$days;
		}

		$epoch = gmmktime( 0, 0, 0, 12, 31, 1899 );

		return (string) gmdate( 'Y-m-d', (int) ( $epoch + ( $days * DAY_IN_SECONDS ) ) );
	}

	/**
	 * @throws ImportException When the archive is missing, corrupt, or unsafe.
	 */
	private function open( string $path ): \ZipArchive {
		if ( ! self::is_supported() ) {
			throw new ImportException(
				esc_html__( 'Excel import needs the PHP zip and xml extensions, which are not enabled on this server.', '404ops-data-tables' )
			);
		}

		if ( ! is_readable( $path ) ) {
			throw new ImportException(
				esc_html__( 'The uploaded workbook could not be read.', '404ops-data-tables' )
			);
		}

		$zip = new \ZipArchive();

		if ( true !== $zip->open( $path ) ) {
			throw new ImportException(
				esc_html__( 'The uploaded file is not a valid .xlsx workbook.', '404ops-data-tables' )
			);
		}

		$this->guard_bomb( $zip );

		return $zip;
	}

	/**
	 * Sums uncompressed sizes BEFORE extracting anything. Both ceilings matter:
	 * the absolute one stops a merely huge file, the ratio one stops a small
	 * file that expands catastrophically.
	 *
	 * @throws ImportException When either ceiling is exceeded.
	 */
	private function guard_bomb( \ZipArchive $zip ): void {
		$uncompressed = 0;
		$compressed   = 0;

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- $numFiles is a native \ZipArchive property (ext-zip), not this plugin's naming to change.
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );

			if ( ! is_array( $stat ) ) {
				continue;
			}

			// Deviation from task-5-brief.md (documented in task-5-report.md): the pinned
			// body used `$stat['size'] ?? 0` / `$stat['comp_size'] ?? 0`. PHPStan level 8
			// flags both `?? 0`s as dead: ZipArchive::statIndex()'s stubbed return shape
			// declares 'size' and 'comp_size' as always-present, non-nullable ints once
			// $stat is proven to be an array (the is_array() guard just above), so the
			// fallback can never run. Same class of finding as Task 4's CsvReader dead-code
			// fix (task-4-report.md) -- removed rather than suppressed.
			$uncompressed += (int) $stat['size'];
			$compressed   += (int) $stat['comp_size'];
		}

		if ( $uncompressed > self::MAX_UNCOMPRESSED ) {
			$zip->close();
			throw new ImportException(
				esc_html__( 'That workbook is too large to import safely.', '404ops-data-tables' )
			);
		}

		if ( $compressed > 0 && ( $uncompressed / $compressed ) > self::MAX_RATIO ) {
			$zip->close();
			throw new ImportException(
				esc_html__( 'That workbook compresses suspiciously well and was refused.', '404ops-data-tables' )
			);
		}
	}

	private function part( \ZipArchive $zip, string $name ): string {
		$contents = $zip->getFromName( $name );

		return false === $contents ? '' : $contents;
	}

	private function is_1904( \ZipArchive $zip ): bool {
		return false !== strpos( $this->part( $zip, 'xl/workbook.xml' ), 'date1904="1"' );
	}

	/**
	 * @return string[]
	 */
	private function shared_strings( \ZipArchive $zip ): array {
		$xml = $this->part( $zip, 'xl/sharedStrings.xml' );

		if ( '' === $xml ) {
			return array();
		}

		$strings = array();
		$reader  = new \XMLReader();

		if ( ! $reader->XML( $xml, null, LIBXML_NONET ) ) {
			return array();
		}

		$current = null;

		while ( $reader->read() ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- $nodeType/$localName are native \XMLReader properties (ext-xml), not this plugin's naming to change.
			if ( \XMLReader::ELEMENT === $reader->nodeType && 'si' === $reader->localName ) {
				$current = '';
				continue;
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- $nodeType/$localName are native \XMLReader properties (ext-xml), not this plugin's naming to change.
			if ( \XMLReader::END_ELEMENT === $reader->nodeType && 'si' === $reader->localName ) {
				$strings[] = (string) $current;
				$current   = null;
				continue;
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- $nodeType/$localName are native \XMLReader properties (ext-xml), not this plugin's naming to change.
			if ( null !== $current && \XMLReader::ELEMENT === $reader->nodeType && 't' === $reader->localName ) {
				$current .= $reader->readString();
			}
		}

		$reader->close();

		return $strings;
	}

	/**
	 * cellXfs index => true when its numFmtId is a date format.
	 *
	 * @return array<int,bool>
	 */
	private function date_styles( \ZipArchive $zip ): array {
		$xml = $this->part( $zip, 'xl/styles.xml' );

		if ( '' === $xml ) {
			return array();
		}

		// Built-in date/time formats, plus any custom id at or above 164 whose
		// format code contains a date token.
		$builtin = array( 14, 15, 16, 17, 18, 19, 20, 21, 22, 45, 46, 47 );
		$custom  = array();

		if ( 1 === preg_match_all( '/<numFmt[^>]*numFmtId="(\d+)"[^>]*formatCode="([^"]*)"/', $xml, $m, PREG_SET_ORDER ) || array() !== $m ) {
			foreach ( $m as $match ) {
				if ( 1 === preg_match( '/[dmyhs]/i', $match[2] ) ) {
					$custom[] = (int) $match[1];
				}
			}
		}

		$date_formats = array_merge( $builtin, $custom );
		$styles       = array();
		$index        = 0;

		if ( 1 === preg_match( '#<cellXfs[^>]*>(.*?)</cellXfs>#s', $xml, $block ) ) {
			preg_match_all( '/<xf[^>]*numFmtId="(\d+)"/', $block[1], $xfs, PREG_SET_ORDER );

			foreach ( $xfs as $xf ) {
				$styles[ $index ] = in_array( (int) $xf[1], $date_formats, true );
				++$index;
			}
		}

		return array_filter( $styles );
	}

	/**
	 * @throws ImportException When the requested sheet does not exist.
	 */
	private function sheet_path( \ZipArchive $zip, int $sheet_index ): string {
		$sheets = array();
		$xml    = $this->part( $zip, 'xl/workbook.xml' );

		preg_match_all( '/<sheet[^>]*r:id="([^"]+)"/', $xml, $m, PREG_SET_ORDER );
		foreach ( $m as $match ) {
			$sheets[] = $match[1];
		}

		if ( ! isset( $sheets[ $sheet_index ] ) ) {
			$zip->close();
			throw new ImportException(
				esc_html__( 'That worksheet does not exist in the workbook.', '404ops-data-tables' )
			);
		}

		$rels    = $this->part( $zip, 'xl/_rels/workbook.xml.rels' );
		$rid     = preg_quote( $sheets[ $sheet_index ], '/' );
		$pattern = '/<Relationship[^>]*Id="' . $rid . '"[^>]*Target="([^"]+)"/';

		if ( 1 === preg_match( $pattern, $rels, $target ) ) {
			$path = ltrim( $target[1], '/' );

			return 0 === strpos( $path, 'xl/' ) ? $path : 'xl/' . $path;
		}

		return 'xl/worksheets/sheet' . ( $sheet_index + 1 ) . '.xml';
	}

	/**
	 * @param string[] $shared
	 */
	private function cell_value( \XMLReader $reader, string $type, array $shared ): string {
		$node = $reader->readOuterXml();

		if ( 'inlineStr' === $type ) {
			if ( 1 === preg_match( '#<(?:\w+:)?t[^>]*>(.*?)</(?:\w+:)?t>#s', $node, $m ) ) {
				return html_entity_decode( $m[1], ENT_QUOTES | ENT_XML1, 'UTF-8' );
			}

			return '';
		}

		if ( 1 !== preg_match( '#<(?:\w+:)?v[^>]*>(.*?)</(?:\w+:)?v>#s', $node, $m ) ) {
			return '';
		}

		$raw = html_entity_decode( $m[1], ENT_QUOTES | ENT_XML1, 'UTF-8' );

		if ( 's' === $type ) {
			$index = (int) $raw;

			// Out of range yields an empty cell, never a PHP notice.
			return $shared[ $index ] ?? '';
		}

		return $raw;
	}
}
