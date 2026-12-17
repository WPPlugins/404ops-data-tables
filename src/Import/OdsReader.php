<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Reads .ods (OpenDocument Spreadsheet) directly: ZipArchive for the container,
 * the repo's canonical-safe XML guard (XmlReader::parse) for content.xml. No
 * PhpSpreadsheet, no vendored library -- the same decision XlsxReader records,
 * for the same four reasons (PHP floor, distribution hygiene, we need a small
 * slice of the format, and the zip/XML extensions are already required for
 * .xlsx import on this same screen).
 *
 * THE MAPPING (dt#23 P12, named deferral from the wpDataTables slice):
 *
 * - `table:table` maps to a sheet; `sheets()` lists them by name, `rows()`
 *   reads one by index (default 0, the first sheet -- the same rule the .xlsx
 *   path applies).
 * - `table:table-cell` maps to a cell; `table:covered-table-cell` (the other
 *   half of a merged pair) is read as the empty cell it is, so the column
 *   positions after a merge stay honest.
 * - `office:value-type` types the column downstream through the normal
 *   TypeDetector pass: float/percentage/currency surface their `office:value`
 *   (number), date surfaces `office:date-value` as `Y-m-d` (the same shape
 *   XlsxReader's serial_to_date() emits), string surfaces its `text:p` runs
 *   concatenated (a multi-paragraph cell is one cell, through the DOM's
 *   textContent so nested `text:span` runs survive). Booleans surface as
 *   `1`/`0` -- exactly the .xlsx reader's boolean convention. Time-only cells
 *   have no typed counterpart in this pipeline, so they surface their raw
 *   `office:time-value` -- honest and stated, not guessed.
 *
 * THREE HAZARDS ARE HANDLED EXPLICITLY, EACH WITH ITS OWN NAMED TEST:
 *
 * 1. REPEATED CELLS. `table:number-columns-repeated` is how ODS encodes both
 *    sparse rows and -- crucially -- the filler LibreOffice writes at the end
 *    of EVERY row (tens of thousands of empty cells per row, every row). An
 *    empty cell occupies its column position but never EXTENDS the emitted
 *    row, so filler never turns a 5-column sheet into a 16384-column table;
 *    a repeat that would push a row past MAX_COLUMNS is refused outright
 *    rather than materialized.
 * 2. ZIP BOMBS. The same two ceilings as the .xlsx reader (absolute
 *    uncompressed size, compression ratio), summed BEFORE anything is
 *    extracted.
 * 3. XXE AND ENTITIES. content.xml goes through XmlReader::parse() -- the
 *    canonical-safe guard every other XML read in this plugin shares: a
 *    DOCTYPE or ENTITY declaration is refused before parsing, LIBXML_NONET is
 *    passed and LIBXML_NOENT never is.
 *
 * HONEST CAPS (each a refusal with a clear message, never a silent
 * truncation): content.xml is capped at MAX_CONTENT_BYTES -- the XML source's
 * own 512 KiB precedent (XmlReader::MAX_BYTES, which aliases
 * JsonReader::MAX_BYTES); rows at MAX_ROWS (the JSON/XML record cap); a cell
 * at MAX_CELL_BYTES (the JSON/XML cell cap); columns at MAX_COLUMNS (ODF's
 * and LibreOffice's own 16384-column ceiling, also Excel's).
 *
 * MERGED CELLS (dt#23): `layout()` reports each spanned lead cell's range in
 * the `SheetLayoutReader` shape, so a merge survives the upload through the
 * same `SheetMerges` plan / fill / store pipeline the .xlsx and .xls readers
 * feed; `rows()` itself is unchanged.
 *
 * Deferred (named): .ods WRITE (we export xlsx), embedded images and charts,
 * password-protected ODF (refused -- an encrypted ODF package has no
 * readable content.xml and fails the same clear way a corrupt archive does).
 *
 * @since 2.9.0
 */
final class OdsReader implements SheetLayoutReader {

	/** Mirrors XlsxReader::MAX_UNCOMPRESSED -- the same absolute ceiling for the same reason. */
	public const MAX_UNCOMPRESSED = 268435456; // 256 MB.
	/** Mirrors XlsxReader::MAX_RATIO -- a small file that expands catastrophically is refused. */
	public const MAX_RATIO = 200;

	/**
	 * The extracted content.xml cap: the XML source's own 512 KiB precedent.
	 * A real spreadsheet past this size is beyond what this import pipeline
	 * (which caps XML files, JSON files and single cells at the same orders)
	 * is scoped to take, and the failure is a clear refusal, not a truncation.
	 */
	public const MAX_CONTENT_BYTES = JsonReader::MAX_BYTES;

	/** The JSON/XML record cap -- one shared ceiling for every row source. */
	public const MAX_ROWS = XmlReader::MAX_RECORDS;
	/** The JSON/XML cell cap. */
	public const MAX_CELL_BYTES = XmlReader::MAX_CELL_BYTES;

	/**
	 * ODF 1.2 / LibreOffice 7.3+ allow 16384 columns (older builds 1024);
	 * the union is the refusal line. A row that reaches past it is either
	 * hostile or from a format this import never claimed to read.
	 */
	public const MAX_COLUMNS = 16384;

	/** ODF's and LibreOffice's own row ceiling; layout() never numbers past it. */
	public const MAX_SHEET_ROWS = 1048576;

	private const CONTENT_PART = 'content.xml';

	private const NS_OFFICE = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';
	private const NS_TABLE  = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';

	public static function is_supported(): bool {
		return class_exists( 'ZipArchive' ) && class_exists( 'SimpleXMLElement' );
	}

	/**
	 * @return array<int,string> Sheet names in document order.
	 * @throws ImportException When the file cannot be opened or is unsafe.
	 */
	public function sheets( string $path ): array {
		$names = array();
		foreach ( $this->tables( $path ) as $table ) {
			$names[] = self::table_attr( $table, 'name' );
		}

		return $names;
	}

	/**
	 * @return \Generator<int,string[]>
	 * @throws ImportException When the file cannot be opened, is unsafe, or
	 *                         breaks a cap.
	 */
	public function rows( string $path, int $sheet_index = 0 ): \Generator {
		$tables = $this->tables( $path );

		if ( ! isset( $tables[ $sheet_index ] ) ) {
			throw new ImportException(
				esc_html__( 'That worksheet does not exist in the workbook.', '404ops-data-tables' )
			);
		}

		$emitted = 0;

		foreach ( self::table_rows( $tables[ $sheet_index ] ) as $tr ) {
			$repeat_rows = max( 1, (int) self::table_attr( $tr, 'number-rows-repeated' ) );
			$row         = $this->row_cells( $tr );

			if ( null === $row ) {
				// An entirely empty repeated row is LibreOffice's own filler
				// (it appends hundreds of thousands of empty rows-repeated
				// cells); it is never materialized.
				continue;
			}

			for ( $r = 0; $r < $repeat_rows; $r++ ) {
				if ( $emitted >= self::MAX_ROWS ) {
					throw self::too_many_rows();
				}
				yield $row;
				++$emitted;
			}
		}
	}

	/**
	 * The sheet's row numbering and merged ranges (dt#23, the `.ods` half of
	 * "merged cells survive"), in the `SheetLayoutReader` shape.
	 *
	 * A merge in OpenDocument is written ON its lead cell:
	 * `table:number-columns-spanned` / `table:number-rows-spanned` on a
	 * `table:table-cell`, with the cells it hides written as
	 * `table:covered-table-cell`. The lead's position is therefore pure
	 * repeat arithmetic, and it is computed by the SAME `row_cells()` walk
	 * that `rows()` uses -- column positions advance by
	 * `table:number-columns-repeated` for every cell and covered cell alike,
	 * and row numbers advance by `table:number-rows-repeated` for EVERY row,
	 * streamed or not (an empty row, LibreOffice's filler included, is never
	 * streamed but still occupies its numbers). `rows` lists exactly the rows
	 * `rows()` yields, numbered 1-based; a repeated row that is streamed
	 * yields each copy, and each copy carries its own copy of any span on it.
	 *
	 * A span value that is not a plain positive integer of at most seven
	 * digits cannot be placed: it is counted in `dropped` (refused, and said)
	 * rather than guessed. The list is bounded at `SheetMerges::MAX_RANGES`
	 * and the overflow counted the same way -- and a huge repeat of a spanned
	 * row is counted arithmetically, never looped. Read-only: nothing is
	 * evaluated, and every guard `rows()` runs (archive, bomb, XML, caps)
	 * runs here too.
	 *
	 * @return array{rows:list<int>,merges:list<array{0:int,1:int,2:int,3:int}>,dropped:int}
	 * @throws ImportException When the file cannot be opened, is unsafe, or
	 *                         breaks a cap.
	 */
	public function layout( string $path, int $sheet_index = 0 ): array {
		$tables = $this->tables( $path );

		if ( ! isset( $tables[ $sheet_index ] ) ) {
			throw new ImportException(
				esc_html__( 'That worksheet does not exist in the workbook.', '404ops-data-tables' )
			);
		}

		$rows    = array();
		$merges  = array();
		$dropped = 0;
		$number  = 0; // The sheet row number BEFORE the current table-row.

		foreach ( self::table_rows( $tables[ $sheet_index ] ) as $tr ) {
			// The same copy count rows() uses, held under ODF's own sheet
			// ceiling so the numbering stays an exact integer whatever a
			// crafted attribute claims (rows() refuses past MAX_ROWS long
			// before the ceiling, so the clamp never changes what streams).
			$repeat_rows = min( self::MAX_SHEET_ROWS, max( 1, (int) self::table_attr( $tr, 'number-rows-repeated' ) ) );
			$spans       = array();
			$bad         = 0;
			$streamed    = null !== $this->row_cells( $tr, $spans, $bad );

			// A span that could not be read is refused once per copy of its row.
			$dropped += $bad * $repeat_rows;

			for ( $r = 0; ( $streamed || array() !== $spans ) && $r < $repeat_rows; $r++ ) {
				$at = $number + 1 + $r;

				if ( $streamed ) {
					if ( count( $rows ) >= self::MAX_ROWS ) {
						throw self::too_many_rows();
					}
					$rows[] = $at;
				}

				if ( ! $streamed && count( $merges ) >= SheetMerges::MAX_RANGES ) {
					// Only the bound is left to say: count the rest, never loop it.
					$dropped += count( $spans ) * ( $repeat_rows - $r );
					break;
				}

				foreach ( $spans as $span ) {
					if ( count( $merges ) >= SheetMerges::MAX_RANGES ) {
						++$dropped;
						continue;
					}
					$merges[] = array( $at, $span[0], $at + $span[1] - 1, $span[0] + $span[2] - 1 );
				}
			}

			$number += $repeat_rows;
		}

		return array(
			'rows'    => $rows,
			'merges'  => $merges,
			'dropped' => $dropped,
		);
	}

	private static function too_many_rows(): ImportException {
		return new ImportException(
			esc_html(
				sprintf(
				/* translators: %d: maximum number of rows. */
					__( 'The spreadsheet contains more than %d rows, which is over the import limit. No table was created.', '404ops-data-tables' ),
					self::MAX_ROWS
				)
			)
		);
	}

	/**
	 * One table-row's cells as a positional array, or null when the row holds
	 * no non-empty cell at all.
	 *
	 * The same walk reports the row's merge LEADS for layout(), so the column
	 * arithmetic that places a value and the arithmetic that places a merge
	 * can never disagree: `$spans` receives `array( col, rows, cols )` for
	 * every `table:table-cell` that spans more than one cell (once per
	 * `number-columns-repeated` copy -- a repeated lead is several leads, and
	 * the planner refuses the overlaps that makes), and `$bad` counts spans
	 * whose value could not be read. A covered cell never leads.
	 *
	 * @param list<array{0:int,1:int,2:int}> $spans Out: the row's merge leads.
	 * @param int                            $bad   Out: unreadable spans.
	 * @param-out list<array{0:int,1:int,2:int}> $spans
	 * @param-out int $bad
	 * @return string[]|null
	 * @throws ImportException On a hostile column repeat or an over-cap cell.
	 */
	private function row_cells( \SimpleXMLElement $tr, array &$spans = array(), int &$bad = 0 ): ?array {
		$cells   = array();
		$max_col = -1;
		$col     = 0;
		$spans   = array();
		$bad     = 0;

		foreach ( $tr->children( self::NS_TABLE ) as $cell ) {
			$local  = (string) $cell->getName();
			$is_cel = 'table-cell' === $local || 'covered-table-cell' === $local;

			if ( ! $is_cel ) {
				continue;
			}

			$value  = $this->cell_value( $cell );
			$repeat = max( 1, (int) self::table_attr( $cell, 'number-columns-repeated' ) );

			if ( $col + $repeat > self::MAX_COLUMNS ) {
				throw new ImportException(
					esc_html(
						sprintf(
						/* translators: %d: maximum number of columns. */
							__( 'The spreadsheet claims more than %d columns, which no spreadsheet can hold. The file was refused.', '404ops-data-tables' ),
							self::MAX_COLUMNS
						)
					)
				);
			}

			if ( 'table-cell' === $local ) {
				$down   = self::span( $cell, 'number-rows-spanned' );
				$across = self::span( $cell, 'number-columns-spanned' );
				if ( null === $down || null === $across ) {
					$bad += $repeat;
				} elseif ( $down > 1 || $across > 1 ) {
					for ( $k = 0; $k < $repeat; $k++ ) {
						$spans[] = array( $col + $k, $down, $across );
					}
				}
			}

			if ( '' !== $value ) {
				for ( $r = 0; $r < $repeat; $r++ ) {
					$cells[ $col ] = $value;
					$max_col       = max( $max_col, $col );
					++$col;
				}
				continue;
			}

			// An EMPTY cell (a sparse row's gap, a covered merge half, or --
			// overwhelmingly -- LibreOffice's trailing filler) needs no
			// materialized position: the emitted row fills every hole with ''
			// up to the last non-empty column, so the skip is O(1) and filler
			// can never widen the row.
			$col += $repeat;
		}

		if ( $max_col < 0 ) {
			return null;
		}

		$out = array();
		for ( $i = 0; $i <= $max_col; $i++ ) {
			$out[] = $cells[ $i ] ?? '';
		}

		return $out;
	}

	/**
	 * One cell's string value, typed by `office:value-type` -- see the class
	 * docblock for the full mapping.
	 *
	 * @throws ImportException When the value is over the cell cap.
	 */
	private function cell_value( \SimpleXMLElement $cell ): string {
		$type = self::office_attr( $cell, 'value-type' );

		switch ( $type ) {
			case 'float':
			case 'percentage':
			case 'currency':
				$value = self::office_attr( $cell, 'value' );
				break;
			case 'date':
				// office:date-value carries a full ISO timestamp
				// ("2026-08-03T00:00:00"); the date part is what this
				// pipeline types, the same Y-m-d shape the .xlsx reader
				// emits for serials.
				$value = self::office_attr( $cell, 'date-value' );
				if ( 1 === preg_match( '/^(\d{4}-\d{2}-\d{2})/', $value, $m ) ) {
					$value = $m[1];
				}
				break;
			case 'boolean':
				// The .xlsx reader's convention: booleans are their raw 0/1.
				$value = 'true' === self::office_attr( $cell, 'boolean-value' ) ? '1' : '0';
				break;
			case 'time':
				// No typed counterpart in this pipeline -- surfaced raw and
				// stated, never silently guessed into a date or a number.
				$value = self::office_attr( $cell, 'time-value' );
				break;
			default:
				// 'string', or a cell with no value-type at all: the text
				// content is the value.
				$value = '';
				foreach ( self::children( $cell, 'urn:oasis:names:tc:opendocument:xmlns:text:1.0', 'p' ) as $p ) {
					// Through the DOM so nested text:span runs survive -- the
					// plain (string) cast reads only direct text nodes (the
					// same SimpleXML quirk XmlReader::flatten() documents).
					// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- native DOM property name.
					$value .= (string) dom_import_simplexml( $p )->textContent;
				}
		}

		if ( strlen( $value ) > self::MAX_CELL_BYTES ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: %d: maximum cell size in bytes. */
						__( 'A spreadsheet cell exceeds the %d-byte cell limit. No table was created.', '404ops-data-tables' ),
						self::MAX_CELL_BYTES
					)
				)
			);
		}

		return $value;
	}

	/**
	 * The `table:table` elements, in document order, after every guard ran.
	 *
	 * @return \SimpleXMLElement[]
	 * @throws ImportException When the archive or its content.xml is unusable.
	 */
	private function tables( string $path ): array {
		$xml  = $this->content_xml( $path );
		$root = XmlReader::parse( $xml );

		// office:document-content > office:body > office:spreadsheet.
		$body        = self::children( $root, self::NS_OFFICE, 'body' )[0] ?? null;
		$spreadsheet = null === $body ? null : ( self::children( $body, self::NS_OFFICE, 'spreadsheet' )[0] ?? null );

		if ( null === $spreadsheet ) {
			throw new ImportException(
				esc_html__( 'The file is not an OpenDocument spreadsheet (no office:spreadsheet element).', '404ops-data-tables' )
			);
		}

		return self::children( $spreadsheet, self::NS_TABLE, 'table' );
	}

	/**
	 * Opens the zip, runs the bomb guard, and extracts content.xml under the
	 * content cap. Nothing is parsed before every guard has passed.
	 *
	 * @throws ImportException When the archive is missing, corrupt, unsafe, or
	 *                         over the content cap.
	 */
	private function content_xml( string $path ): string {
		if ( ! self::is_supported() ) {
			throw new ImportException(
				esc_html__( 'OpenDocument import needs the PHP zip and xml extensions, which are not enabled on this server. CSV import still works.', '404ops-data-tables' )
			);
		}

		if ( ! is_readable( $path ) ) {
			throw new ImportException(
				esc_html__( 'The uploaded spreadsheet could not be read.', '404ops-data-tables' )
			);
		}

		$zip = new \ZipArchive();

		if ( true !== $zip->open( $path ) ) {
			throw new ImportException(
				esc_html__( 'The uploaded file is not a valid .ods workbook.', '404ops-data-tables' )
			);
		}

		$this->guard_bomb( $zip );

		$xml = $zip->getFromName( self::CONTENT_PART );
		$zip->close();

		if ( false === $xml || '' === $xml ) {
			throw new ImportException(
				esc_html__( 'The file is not a valid .ods workbook (no content.xml).', '404ops-data-tables' )
			);
		}

		if ( strlen( $xml ) > self::MAX_CONTENT_BYTES ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: %d: maximum size of the extracted document, in bytes. */
						__( 'The .ods document is larger than %d bytes, which is over the import limit. No table was created.', '404ops-data-tables' ),
						self::MAX_CONTENT_BYTES
					)
				)
			);
		}

		return $xml;
	}

	/**
	 * Sums uncompressed sizes BEFORE extracting anything -- the same two
	 * ceilings (absolute, ratio) as XlsxReader::guard_bomb(), for the same
	 * reasons.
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

			$uncompressed += (int) $stat['size'];
			$compressed   += (int) $stat['comp_size'];
		}

		if ( $uncompressed > self::MAX_UNCOMPRESSED ) {
			$zip->close();
			throw new ImportException(
				esc_html__( 'That spreadsheet is too large to import safely.', '404ops-data-tables' )
			);
		}

		if ( $compressed > 0 && ( $uncompressed / $compressed ) > self::MAX_RATIO ) {
			$zip->close();
			throw new ImportException(
				esc_html__( 'That spreadsheet compresses suspiciously well and was refused.', '404ops-data-tables' )
			);
		}
	}

	/**
	 * Every `table:table-row` of a sheet, in document order -- including the
	 * rows ODF wraps in containers. A row is not always a direct child of
	 * `table:table`: LibreOffice writes the rows a sheet repeats when printed
	 * inside `table:table-header-rows`, grouped (outlined) rows inside
	 * `table:table-row-group` -- which nests, one level per outline level --
	 * and `table:table-rows` is the spec's plain wrapper. Reading only direct
	 * children silently dropped every one of those rows from the import
	 * (dt#23 follow-up: a data-loss fix). Containers are descended in place,
	 * so a wrapped row keeps its position and its repeat arithmetic, and
	 * rows() and layout() share this one walk, so merge row numbers stay
	 * exact across containers. Anything else (a soft page break, column
	 * definitions) is not a row and is skipped, as before. Depth is bounded
	 * by the XML parser's own nesting limit.
	 *
	 * @return \SimpleXMLElement[]
	 */
	private static function table_rows( \SimpleXMLElement $container ): array {
		$rows = array();
		foreach ( $container->children( self::NS_TABLE ) as $child ) {
			$local = (string) $child->getName();
			if ( 'table-row' === $local ) {
				$rows[] = $child;
			} elseif ( 'table-header-rows' === $local || 'table-row-group' === $local || 'table-rows' === $local ) {
				foreach ( self::table_rows( $child ) as $row ) {
					$rows[] = $row;
				}
			}
		}

		return $rows;
	}

	/**
	 * Children of $element whose qualified name is ($ns, $local). Matched by
	 * namespace URI, never by prefix -- ODS files are conventionally written
	 * with table:/office:/text: prefixes, but the mapping must not depend on
	 * a prefix that the format does not require.
	 *
	 * @return \SimpleXMLElement[]
	 */
	private static function children( \SimpleXMLElement $element, string $ns, string $local ): array {
		$out = array();
		foreach ( $element->children( $ns ) as $child ) {
			if ( (string) $child->getName() === $local ) {
				$out[] = $child;
			}
		}

		return $out;
	}

	/** An attribute in the table namespace, or '' when absent. */
	private static function table_attr( \SimpleXMLElement $element, string $name ): string {
		$value = $element->attributes( self::NS_TABLE )[ $name ] ?? null;

		return null === $value ? '' : (string) $value;
	}

	/**
	 * A `number-*-spanned` value: 1 when absent, the count when it is a plain
	 * positive integer of at most seven digits (far past any span the planner
	 * keeps, so a large real value is still placed and then refused by size),
	 * and null when it is anything else -- a span this reader cannot place.
	 */
	private static function span( \SimpleXMLElement $cell, string $name ): ?int {
		$raw = self::table_attr( $cell, $name );

		if ( '' === $raw ) {
			return 1;
		}

		if ( 1 !== preg_match( '/\A[0-9]{1,7}\z/D', $raw ) || 0 === (int) $raw ) {
			return null;
		}

		return (int) $raw;
	}

	/** An attribute in the office namespace, or '' when absent. */
	private static function office_attr( \SimpleXMLElement $element, string $name ): string {
		$value = $element->attributes( self::NS_OFFICE )[ $name ] ?? null;

		return null === $value ? '' : (string) $value;
	}
}
