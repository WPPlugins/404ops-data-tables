<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Reads legacy .xls workbooks: the OLE2 compound file (OleCompoundFile) is
 * opened for its `Workbook` stream, and that stream is parsed as BIFF 8 --
 * the record format every Excel 97 through Excel 2003 workbook writes (and
 * every later Excel writes for "Excel 97-2003 Workbook (*.xls)").
 *
 * VERSION SCOPE, STATED EXACTLY: BIFF 8 ONLY. The first BOF record's version
 * field is checked (0x0600), and the stream NAME is checked with it -- BIFF 5
 * and earlier workbooks store their data in a stream named `Book`, while BIFF
 * 8 uses `Workbook`. A `Book`-only container or a lower version number fails
 * with a message that names the limitation. BIFF 5-and-earlier is not a
 * smaller version of the same format: it replaces SST/LABELSST with inline
 * LABEL records, packs XF differently (nibbles, not the u16 pair BIFF 8
 * uses -- verified against a real writer), and reorders several record
 * layouts. Supporting it would mean a second audit surface for files that
 * are ~30 years old; re-saving as .xlsx (or .xls from Excel 97 onward) is
 * the honest answer, and the reader says so.
 *
 * RECORDS HANDLED (every one fixture-pinned): BOF/EOF/CONTINUE (structure),
 * SST (shared strings, across CONTINUE boundaries, with the 8-bit/16-bit
 * character switch the boundary rules allow), LABELSST, NUMBER, RK, MULRK,
 * FORMULA (cached values ONLY -- formulas are never evaluated; the string/
 * boolean/error cached forms follow the FormValue layout verified against an
 * independent BIFF 8 writer), STRING (a FORMULA's cached string), DIMENSIONS
 * and BOUNDSHEET (sheet bounds and enumeration), XF + FORMAT (which numeric
 * cells are DATES), the 1904 date-system record, and FILEPASS.
 *
 * DATES: there is no "date" record in BIFF -- a date is a NUMBER/RK whose
 * cell XF points at a date format (built-in ids 14-22, 27-36, 45-47, 50-58,
 * plus any FORMAT record whose string carries a date token, the same
 * heuristic XlsxReader applies). The serial converts through the SAME
 * serial_to_date() the .xlsx reader uses -- the 1900 system's phantom
 * 1900-02-29 included -- and the 1904 flag is honoured when the workbook
 * declares it.
 *
 * CORRUPTION FAILS CLOSED, EVERY TIME: a truncated record, a record whose
 * length runs past the end of the stream, a cell outside the format's own
 * 65536 x 256 grid, a DIMENSIONS record that claims more than that, an SST
 * that runs out of bytes before its own string count, an out-of-range
 * LABELSST index (the .xlsx reader is deliberately lenient there; this one
 * is not -- the SST count is parsed under the same strictness, so an
 * out-of-range index means the file lied or was truncated, and either way a
 * silent blank cell would be the one wrong answer). A FILEPASS record means
 * the workbook is encrypted: refused, by name.
 *
 * HONEST CAPS: 65536 rows and 256 columns -- the format's OWN ceiling, not a
 * policy (BIFF 8 cell coordinates simply do not go further); MAX_FILE_BYTES
 * on the container (the same 256 MB ceiling the zip readers enforce);
 * MAX_STREAM_BYTES on the Workbook stream, which bounds the single-pass SST
 * and record scans the way the XML/JSON sources' byte caps bound theirs.
 *
 * MERGED CELLS (dt#23): `layout()` reads the sheet's MERGEDCELLS records into
 * the `SheetLayoutReader` shape, so a merge survives the upload through the
 * same `SheetMerges` plan / fill / store pipeline the .xlsx and .ods readers
 * feed. `rows()` never reads them: a malformed MERGEDCELLS record refuses the
 * merges, never the workbook.
 *
 * Deferred (named): .xls WRITE (we export xlsx); formula evaluation (cached
 * values only, see FORMULA above); embedded charts, images and drawing
 * objects (their substreams are skipped, their cells never carried data);
 * password-protected workbooks (refused via FILEPASS).
 *
 * @since 2.9.0
 */
final class XlsReader implements SheetLayoutReader {

	/** BIFF 8's own row ceiling -- the format's, not a policy. */
	public const MAX_ROWS = 65536;
	/** BIFF 8's own column ceiling (the format stores columns in one byte). */
	public const MAX_COLS = 256;

	/** The .xls container gets the same absolute ceiling the zip readers enforce. */
	public const MAX_FILE_BYTES = OleCompoundFile::MAX_FILE_BYTES;

	/**
	 * The Workbook stream cap. A .xls stream is read whole and scanned in
	 * single passes (SST across CONTINUE records cannot be streamed), so this
	 * bounds the parse the way XmlReader::MAX_BYTES bounds the XML sources.
	 * Real Excel 97-2003 workbooks are orders of magnitude below it.
	 */
	public const MAX_STREAM_BYTES = 33554432; // 32 MB.

	public const BIFF8 = 0x0600;

	private const REC_EOF         = 0x000A;
	private const REC_CONTINUE    = 0x003C;
	private const REC_FILEPASS    = 0x004F;
	private const REC_BOUNDSHEET  = 0x0085;
	private const REC_SST         = 0x00FC;
	private const REC_LABELSST    = 0x00FD;
	private const REC_NUMBER      = 0x0203;
	private const REC_FORMULA     = 0x0006;
	private const REC_STRING      = 0x0207;
	private const REC_XF          = 0x00E0;
	private const REC_1904        = 0x0156;
	private const REC_MULRK       = 0x00BD;
	private const REC_RK          = 0x027E;
	private const REC_DIMENSIONS  = 0x0200;
	private const REC_FORMAT      = 0x041E;
	private const REC_BOF         = 0x0809;
	private const REC_MERGEDCELLS = 0x00E5;

	/** BIFF 8's built-in date/time format ids ([MS-XLS] 2.5.148). */
	private const BUILTIN_DATE_FORMATS = array( 14, 15, 16, 17, 18, 19, 20, 21, 22, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 45, 46, 47, 50, 51, 52, 53, 54, 55, 56, 57, 58 );

	/** BIFF 8's error literals, keyed by the FormValue error code. */
	private const ERRORS = array(
		0x00 => '#NULL!',
		0x07 => '#DIV/0!',
		0x0F => '#VALUE!',
		0x17 => '#REF!',
		0x1D => '#NAME?',
		0x24 => '#NUM!',
		0x2A => '#N/A',
	);

	private OleCompoundFile $ole;
	private string $stream;
	private bool $date1904 = false;
	/** @var array<int,bool> XF index => the format is a date format. */
	private array $date_styles = array();
	/** @var array<int,string> The shared string table. */
	private array $sst       = array();
	private bool $sst_parsed = false;
	private int $sst_offset  = -1;
	/** @var list<string> The sheet's MERGEDCELLS record bodies, in stream order (walk() fills it). */
	private array $merge_records = array();

	public static function is_supported(): bool {
		// No optional extension is involved: the OLE and BIFF parsers below
		// use only string/unpack/mbstring -- the same floor WordPress itself
		// requires.
		return true;
	}

	/**
	 * @return array<int,string> Sheet names in workbook order.
	 * @throws ImportException When the file cannot be opened, is corrupt, or
	 *                         is BIFF 5 or earlier.
	 */
	public function sheets( string $path ): array {
		$this->open( $path );
		$sheets = $this->parse_globals();

		$names = array();
		foreach ( $sheets as $sheet ) {
			$names[] = $sheet['name'];
		}

		return $names;
	}

	/**
	 * @return \Generator<int,string[]>
	 * @throws ImportException When the file cannot be opened, is corrupt,
	 *                         truncated, encrypted, BIFF 5 or earlier, or
	 *                         breaks a cap.
	 */
	public function rows( string $path, int $sheet_index = 0 ): \Generator {
		foreach ( $this->walk( $path, $sheet_index ) as $row ) {
			yield $row;
		}
	}

	/**
	 * The sheet's row numbering and merged ranges (dt#23, the `.xls` half of
	 * "merged cells survive"), in the `SheetLayoutReader` shape.
	 *
	 * `rows` comes from the SAME record walk `rows()` runs, so it lists
	 * exactly the rows `rows()` yields (a row with no value-bearing cell
	 * record is never streamed), numbered 1-based (the BIFF row index + 1).
	 *
	 * `merges` come from the sheet's MERGEDCELLS records (0x00E5, [MS-XLS]
	 * 2.4.168): cmcs (u16), then cmcs Ref8 entries of rwFirst, rwLast,
	 * colFirst, colLast (u16 each). Excel writes at most 1026 ranges per
	 * record and simply writes another MERGEDCELLS record for the rest, so
	 * every one in the sheet's own substream is read (a chart substream's are
	 * not). The record is never continued: a CONTINUE that follows one is
	 * ignored, exactly as the cell walk ignores every CONTINUE outside the
	 * SST -- its bytes are never read as ranges.
	 *
	 * FAILS CLOSED: a record whose length is not exactly 2 + 8 x cmcs (short,
	 * long, or truncated mid-range) means the ranges cannot be trusted, so
	 * the WHOLE layout is refused (ImportException) and no merge is kept --
	 * the rows import exactly as before. A single range that is reversed,
	 * one cell, or past the format's 256-column grid is dropped (the same
	 * per-range rule XlsxReader applies to a malformed ref), and the list is
	 * bounded at `SheetMerges::MAX_RANGES` with the overflow counted.
	 *
	 * @return array{rows:list<int>,merges:list<array{0:int,1:int,2:int,3:int}>,dropped:int}
	 * @throws ImportException When the file or its merged-cell records are
	 *                         corrupt.
	 */
	public function layout( string $path, int $sheet_index = 0 ): array {
		$rows = array();
		foreach ( $this->walk( $path, $sheet_index ) as $number => $row ) {
			$rows[] = $number + 1;
		}

		$merges  = array();
		$dropped = 0;

		foreach ( $this->merge_records as $data ) {
			$len = strlen( $data );
			if ( $len < 2 || 2 + 8 * $this->u16( $data, 0 ) !== $len ) {
				throw $this->corrupt( 'merged cells' );
			}

			for ( $at = 2; $at < $len; $at += 8 ) {
				// Ref8: rwFirst, rwLast, colFirst, colLast -- rows BEFORE columns.
				$first_row = $this->u16( $data, $at );
				$last_row  = $this->u16( $data, $at + 2 );
				$first_col = $this->u16( $data, $at + 4 );
				$last_col  = $this->u16( $data, $at + 6 );

				if ( $last_row < $first_row || $last_col < $first_col || ( $first_row === $last_row && $first_col === $last_col ) || $last_col >= self::MAX_COLS ) {
					continue;
				}
				if ( count( $merges ) >= SheetMerges::MAX_RANGES ) {
					++$dropped;
					continue;
				}
				$merges[] = array( $first_row + 1, $first_col, $last_row + 1, $last_col );
			}
		}

		return array(
			'rows'    => $rows,
			'merges'  => $merges,
			'dropped' => $dropped,
		);
	}

	/**
	 * The one sheet walk behind rows() and layout(): yields every row as
	 * BIFF row index => cells, and collects the sheet's MERGEDCELLS bodies
	 * into `$merge_records` as it passes them (layout() reads them once the
	 * walk is done; rows() never looks).
	 *
	 * @return \Generator<int,string[]>
	 * @throws ImportException See rows().
	 */
	private function walk( string $path, int $sheet_index ): \Generator {
		$this->open( $path );
		$sheets = $this->parse_globals();

		if ( ! isset( $sheets[ $sheet_index ] ) ) {
			throw new ImportException(
				esc_html__( 'That worksheet does not exist in the workbook.', '404ops-data-tables' )
			);
		}

		$offset = $sheets[ $sheet_index ]['offset'];

		if ( $offset < 0 || $offset + 4 > strlen( $this->stream ) ) {
			throw $this->corrupt( 'sheet bounds' );
		}

		$bof = $this->record_at( $offset );
		if ( self::REC_BOF !== $bof['id'] || self::BIFF8 !== $this->u16( $bof['data'], 0 ) ) {
			throw $this->corrupt( 'sheet bounds' );
		}

		$pos          = $bof['next'];
		$row          = -1;
		$cells        = array();
		$max_col      = -1;
		$bof_depth    = 0;
		$pending_next = null; // A FORMULA's cached string: the offset after its STRING record.
		$stream_len   = strlen( $this->stream );

		while ( $pos + 4 <= $stream_len ) {
			$rec    = $this->record_at( $pos );
			$header = $pos; // The record's own header offset, for FORMULA's peek at the record that follows it.
			$pos    = $rec['next'];

			if ( self::REC_BOF === $rec['id'] ) {
				// A chart or pivot substream inside the sheet: skip its
				// records until its own EOF, never mistaking that EOF for
				// the sheet's.
				++$bof_depth;
				continue;
			}

			if ( self::REC_EOF === $rec['id'] ) {
				if ( $bof_depth > 0 ) {
					--$bof_depth;
					continue;
				}
				break; // The sheet's own EOF.
			}

			if ( $bof_depth > 0 ) {
				continue;
			}

			$value    = null;
			$cell     = $this->cell_pos( $rec );
			$cell_row = -1;
			$cell_col = -1;

			if ( null !== $cell ) {
				$cell_row = $cell[0];
				$cell_col = $cell[1];
				$this->guard_pos( $cell_row, $cell_col );
				if ( $cell_row !== $row ) {
					if ( $max_col >= 0 ) {
						yield $row => $this->emit( $cells, $max_col );
					}
					$row     = $cell_row;
					$cells   = array();
					$max_col = -1;
				}
			}

			switch ( $rec['id'] ) {
				case self::REC_DIMENSIONS:
					$this->guard_dimensions( $rec['data'] );
					break;

				case self::REC_NUMBER:
					$value = $this->styled_number( $this->double( $rec['data'], 6 ), $this->u16( $rec['data'], 4 ) );
					break;

				case self::REC_RK:
					$value = $this->styled_number( self::rk_to_float( $this->u32( $rec['data'], 6 ) ), $this->u16( $rec['data'], 4 ) );
					break;

				case self::REC_MULRK:
					foreach ( $this->mulrk_values( $rec['data'] ) as $entry ) {
						$col = $entry[0];
						$this->guard_pos( $cell_row, $col );
						$cells[ $col ] = $this->styled_number( $entry[1], $entry[2] );
						$max_col       = max( $max_col, $col );
					}
					break;

				case self::REC_LABELSST:
					$this->ensure_sst();
					$isst  = $this->u32( $rec['data'], 6 );
					$value = $this->sst[ $isst ] ?? null;
					if ( null === $value ) {
						// The SST's own count was parsed strictly; an index
						// past it means the file lied or was truncated.
						throw $this->corrupt( 'shared string table' );
					}
					break;

				case self::REC_FORMULA:
					$value = $this->formula_value( $rec['data'], $header, $pending_next );
					if ( null !== $pending_next ) {
						// The cached value is a string that lives in the
						// immediately following STRING record: skip to it.
						$pos          = $pending_next;
						$pending_next = null;
					}
					break;

				case self::REC_FILEPASS:
					throw new ImportException(
						esc_html__( 'This .xls workbook is password-protected. Encrypted workbooks are not supported; remove the password and try again.', '404ops-data-tables' )
					);

				case self::REC_MERGEDCELLS:
					$this->merge_records[] = $rec['data'];
					break;
			}

			if ( null !== $value && null !== $cell ) {
				$cells[ $cell[1] ] = $value;
				$max_col           = max( $max_col, $cell[1] );
			}
		}

		if ( $max_col >= 0 ) {
			yield $row => $this->emit( $cells, $max_col );
		}
	}

	/**
	 * Opens the container, finds the Workbook stream, refuses BIFF 5 and
	 * earlier BY NAME, and enforces the stream cap.
	 *
	 * @throws ImportException On any of the above.
	 */
	private function open( string $path ): void {
		$this->ole = new OleCompoundFile( $path );

		// This reader is a long-lived service object: every rows()/sheets()
		// call parses one file, so ALL per-file parse state resets here -- a
		// previous file's SST or style table must never leak into the next
		// file's cells.
		$this->date1904      = false;
		$this->date_styles   = array();
		$this->sst           = array();
		$this->sst_parsed    = false;
		$this->sst_offset    = -1;
		$this->merge_records = array();

		if ( $this->ole->has( 'Workbook' ) ) {
			$stream = $this->ole->stream( 'Workbook' );
		} elseif ( $this->ole->has( 'Book' ) ) {
			// A `Book` stream is the BIFF 5-and-earlier container name.
			throw new ImportException(
				esc_html__( 'This .xls file is in the Excel 5/95 (BIFF 5) format or older, which is not supported. Re-save the file as .xlsx or as an Excel 97-2003 workbook and try again.', '404ops-data-tables' )
			);
		} else {
			throw new ImportException(
				esc_html__( 'The file is not a valid .xls workbook (no workbook stream).', '404ops-data-tables' )
			);
		}

		if ( strlen( $stream ) > self::MAX_STREAM_BYTES ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: %d: maximum workbook stream size, in bytes. */
						__( 'The .xls workbook is larger than %d bytes, which is over the import limit. No table was created.', '404ops-data-tables' ),
						self::MAX_STREAM_BYTES
					)
				)
			);
		}

		$this->stream = $stream;
	}

	/**
	 * The workbook-globals substream: the first BOF, then records up to its
	 * EOF. Collects BOUNDSHEET (sheet order, names, data offsets), XF and
	 * FORMAT (which numbers are dates), the 1904 flag, FILEPASS (refused),
	 * and the SST's offset (parsed on first use).
	 *
	 * @return array<int,array{offset:int,name:string}>
	 * @throws ImportException When the stream is not BIFF 8 or is corrupt.
	 */
	private function parse_globals(): array {
		$rec = $this->record_at( 0 );

		if ( self::REC_BOF !== $rec['id'] ) {
			throw $this->corrupt( 'workbook header' );
		}

		$version = $this->u16( $rec['data'], 0 );

		if ( self::BIFF8 !== $version ) {
			// BIFF 8 is 0x0600. Anything lower is Excel 95 or older (0x0500
			// BIFF 5, 0x0400 BIFF 4, ...) -- refused, by name.
			throw new ImportException(
				esc_html__( 'This .xls file is in the Excel 5/95 (BIFF 5) format or older, which is not supported. Re-save the file as .xlsx or as an Excel 97-2003 workbook and try again.', '404ops-data-tables' )
			);
		}

		$sheets     = array();
		$pos        = $rec['next'];
		$custom     = array();
		$xf_ifmts   = array();
		$stream_len = strlen( $this->stream );

		while ( $pos + 4 <= $stream_len ) {
			$rec = $this->record_at( $pos );
			$pos = $rec['next'];

			switch ( $rec['id'] ) {
				case self::REC_EOF:
					// FORMAT records may legally follow the XF records that
					// reference them, so the date-format resolution happens
					// only once the whole globals substream is in hand.
					$this->resolve_date_styles( $xf_ifmts, $custom );

					return $sheets;

				case self::REC_FILEPASS:
					throw new ImportException(
						esc_html__( 'This .xls workbook is password-protected. Encrypted workbooks are not supported; remove the password and try again.', '404ops-data-tables' )
					);

				case self::REC_BOUNDSHEET:
					if ( strlen( $rec['data'] ) < 8 ) {
						throw $this->corrupt( 'sheet bounds' );
					}
					$offset = $this->u32( $rec['data'], 0 );
					$cch    = ord( $rec['data'][6] );
					$flags  = ord( $rec['data'][7] );
					$bytes  = $cch * ( ( $flags & 0x01 ) ? 2 : 1 );
					if ( strlen( $rec['data'] ) < 8 + $bytes ) {
						throw $this->corrupt( 'sheet bounds' );
					}
					$raw      = substr( $rec['data'], 8, $bytes );
					$sheets[] = array(
						'offset' => $offset,
						'name'   => ( $flags & 0x01 )
							? mb_convert_encoding( $raw, 'UTF-8', 'UTF-16LE' )
							: $raw,
					);
					break;

				case self::REC_XF:
					if ( strlen( $rec['data'] ) < 4 ) {
						throw $this->corrupt( 'format table' );
					}
					// BIFF 8 XF: ifnt (u16) then ifmt (u16) -- NOT BIFF 5's
					// nibble packing. Verified record-by-record against a
					// real BIFF 8 writer.
					$xf_ifmts[] = $this->u16( $rec['data'], 2 );
					break;

				case self::REC_FORMAT:
					if ( strlen( $rec['data'] ) < 5 ) {
						throw $this->corrupt( 'format table' );
					}
					$ifmt = $this->u16( $rec['data'], 0 );
					$str  = $this->biff_string( substr( $rec['data'], 2 ), $consumed );
					// The same date-token heuristic XlsxReader applies to
					// custom format codes.
					$custom[ $ifmt ] = 1 === preg_match( '/[dmyhs]/i', $str );
					break;

				case self::REC_1904:
					$this->date1904 = 0 !== $this->u16( $rec['data'], 0 );
					break;

				case self::REC_SST:
					$this->sst_offset = $pos - 4 - $rec['length'];
					break;
			}
		}

		// No EOF: the globals substream ran off the end of the stream.
		throw $this->corrupt( 'workbook header' );
	}

	/**
	 * XF index => is its format a date format. Built-in date ids per
	 * [MS-XLS] 2.5.148, plus custom FORMAT ids whose code carries a date
	 * token.
	 *
	 * @param array<int,int>       $xf_ifmts The ifmt of every XF record, in order.
	 * @param array<int,bool>      $custom   Custom format id => is a date.
	 */
	private function resolve_date_styles( array $xf_ifmts, array $custom ): void {
		foreach ( $xf_ifmts as $index => $ifmt ) {
			$this->date_styles[ $index ] = in_array( $ifmt, self::BUILTIN_DATE_FORMATS, true )
				|| ( isset( $custom[ $ifmt ] ) && $custom[ $ifmt ] );
		}
	}

	/**
	 * The record's row/column when the record IS a value-bearing cell record;
	 * null for every other record type.
	 *
	 * @param array{id:int,length:int,data:string,next:int} $rec
	 * @return array{0:int,1:int}|null
	 */
	private function cell_pos( array $rec ): ?array {
		switch ( $rec['id'] ) {
			case self::REC_NUMBER:
			case self::REC_RK:
			case self::REC_LABELSST:
			case self::REC_FORMULA:
				if ( strlen( $rec['data'] ) < 6 ) {
					throw $this->corrupt( 'cell record' );
				}

				return array( $this->u16( $rec['data'], 0 ), $this->u16( $rec['data'], 2 ) );
			case self::REC_MULRK:
				if ( strlen( $rec['data'] ) < 6 ) {
					throw $this->corrupt( 'cell record' );
				}

				return array( $this->u16( $rec['data'], 0 ), $this->u16( $rec['data'], 2 ) );
		}

		return null;
	}

	private function guard_pos( int $row, int $col ): void {
		if ( $row < 0 || $row >= self::MAX_ROWS || $col < 0 || $col >= self::MAX_COLS ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: 1: maximum rows, 2: maximum columns. */
						__( 'The .xls workbook has a cell outside its own %1$d-row x %2$d-column limits and was refused as corrupt.', '404ops-data-tables' ),
						self::MAX_ROWS,
						self::MAX_COLS
					)
				)
			);
		}
	}

	/**
	 * The sheet's own DIMENSIONS record: whatever it claims must fit the
	 * format's ceiling. BIFF 8 stores rowLast/colLast exclusive.
	 */
	private function guard_dimensions( string $data ): void {
		if ( strlen( $data ) < 10 ) {
			throw $this->corrupt( 'dimensions' );
		}

		$row_last = $this->u32( $data, 4 );
		$col_last = $this->u16( $data, 8 );

		if ( $row_last > self::MAX_ROWS || $col_last > self::MAX_COLS ) {
			throw $this->corrupt( 'dimensions' );
		}
	}

	/**
	 * MULRK: row (u16), colFirst (u16), then (xf u16 + rk u32) per cell, then
	 * colLast (u16). Returns [col, value, xf] triples.
	 *
	 * @return array<int,array{0:int,1:float,2:int}>
	 */
	private function mulrk_values( string $data ): array {
		$len = strlen( $data );

		if ( $len < 6 ) {
			throw $this->corrupt( 'cell record' );
		}

		$col_first = $this->u16( $data, 2 );
		$col_last  = $this->u16( $data, $len - 2 );
		$count     = intdiv( $len - 6, 6 );

		if ( $col_first + $count - 1 !== $col_last || $count < 1 ) {
			throw $this->corrupt( 'cell record' );
		}

		$out = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$base  = 4 + 6 * $i;
			$out[] = array(
				$col_first + $i,
				self::rk_to_float( $this->u32( $data, $base + 2 ) ),
				$this->u16( $data, $base ),
			);
		}

		return $out;
	}

	/**
	 * A FORMULA record's CACHED value -- the formula itself is never
	 * evaluated. Layout (verified against an independent BIFF 8 writer and
	 * [MS-XLS] 2.5.122): 8 bytes; when the last two are FF FF the result is
	 * special, and the first two carry the type: 0000 string (a STRING record
	 * follows immediately), 0001 boolean (byte 2), 0002 error (byte 2), 0003
	 * empty string.
	 *
	 * @param string   $data The record body.
	 * @param int      $pos  Offset of the record header in the stream.
	 * @param int|null $next Out: the stream offset AFTER the consumed STRING record, or null.
	 */
	private function formula_value( string $data, int $pos, ?int &$next ): string {
		$next = null;

		if ( strlen( $data ) < 14 ) {
			throw $this->corrupt( 'formula record' );
		}

		if ( 0xFFFF !== $this->u16( $data, 12 ) ) {
			return $this->styled_number( $this->double( $data, 6 ), $this->u16( $data, 4 ) );
		}

		// The type lives in the FIRST two bytes of the 8-byte value field
		// (body offset 6), the boolean/error payload in its third byte
		// (body offset 8).
		switch ( $this->u16( $data, 6 ) ) {
			case 0x0000: // Cached string: the STRING record follows immediately.
				$rec = $this->record_at( $pos + 4 + strlen( $data ) );
				if ( self::REC_STRING !== $rec['id'] ) {
					// Absent STRING record: an empty cell, not a parse error
					// (the next record is simply something else and stays
					// unconsumed).
					return '';
				}
				$next = $rec['next'];

				return $this->biff_string( $rec['data'], $consumed );
			case 0x0001: // Boolean, the .xlsx reader's 0/1 convention.
				return ord( $data[8] ) ? '1' : '0';
			case 0x0002: // Error: surfaced as the literal, like the .xlsx reader.
				return self::ERRORS[ ord( $data[8] ) ] ?? '';
			case 0x0003: // Empty string result.
				return '';
		}

		throw $this->corrupt( 'formula record' );
	}

	/**
	 * A BIFF 8 unicode string: cch (u16), flags (u8), then 1- or 2-byte
	 * characters (flag bit 0), with optional rich-text runs and ext data
	 * skipped.
	 *
	 * @param string   $data     The bytes starting at the string's length field.
	 * @param int|null $consumed Out: how many bytes the string used.
	 * @param-out int  $consumed
	 */
	private function biff_string( string $data, ?int &$consumed = null ): string {
		$len = strlen( $data );

		if ( $len < 3 ) {
			throw $this->corrupt( 'string' );
		}

		$cch   = $this->u16( $data, 0 );
		$flags = ord( $data[2] );
		$wide  = 0 !== ( $flags & 0x01 );
		$width = $wide ? 2 : 1;
		$pos   = 3;

		if ( $len < $pos + $cch * $width ) {
			throw $this->corrupt( 'string' );
		}

		$raw  = substr( $data, $pos, $cch * $width );
		$pos += $cch * $width;

		if ( 0 !== ( $flags & 0x08 ) ) { // fRichSt: run count (u16) + 4 bytes per run.
			if ( $len < $pos + 2 ) {
				throw $this->corrupt( 'string' );
			}
			$runs = $this->u16( $data, $pos );
			$pos += 2 + 4 * $runs;
			if ( $len < $pos ) {
				throw $this->corrupt( 'string' );
			}
		}

		if ( 0 !== ( $flags & 0x04 ) ) { // fExtSt: byte size (u32) + payload.
			if ( $len < $pos + 4 ) {
				throw $this->corrupt( 'string' );
			}
			$pos += 4 + $this->u32( $data, $pos );
			if ( $len < $pos ) {
				throw $this->corrupt( 'string' );
			}
		}

		$consumed = $pos;

		return $wide ? mb_convert_encoding( $raw, 'UTF-8', 'UTF-16LE' ) : $raw;
	}

	/**
	 * Parses the SST on first use. The table may span CONTINUE records, and
	 * at each boundary the character-width flag byte is REPEATED and may
	 * CHANGE -- a string's characters never straddle a boundary without it.
	 *
	 * @throws ImportException When the SST is missing, truncated, or its own
	 *                         count cannot be satisfied.
	 */
	private function ensure_sst(): void {
		if ( $this->sst_parsed ) {
			return;
		}
		$this->sst_parsed = true;

		if ( $this->sst_offset < 0 ) {
			// LABELSST with no SST record: the file lied.
			throw $this->corrupt( 'shared string table' );
		}

		$rec = $this->record_at( $this->sst_offset );

		if ( self::REC_SST !== $rec['id'] ) {
			throw $this->corrupt( 'shared string table' );
		}

		// The SST body plus every immediately-following CONTINUE body.
		$segments   = array( $rec['data'] );
		$pos        = $rec['next'];
		$stream_len = strlen( $this->stream );

		while ( $pos + 4 <= $stream_len ) {
			$cont = $this->record_at( $pos );

			if ( self::REC_CONTINUE !== $cont['id'] ) {
				break;
			}

			$segments[] = $cont['data'];
			$pos        = $cont['next'];
		}

		$seg = 0;
		$off = 0;

		$byte = static function () use ( $segments, &$seg, &$off ): int {
			if ( ! isset( $segments[ $seg ] ) || $off >= strlen( $segments[ $seg ] ) ) {
				++$seg;
				$off = 0;
			}
			if ( ! isset( $segments[ $seg ] ) || $off >= strlen( $segments[ $seg ] ) ) {
				throw new ImportException(
					esc_html__( 'The .xls workbook is truncated or corrupt and was refused.', '404ops-data-tables' )
				);
			}

			return ord( $segments[ $seg ][ $off++ ] );
		};

		$u16 = static function () use ( $byte ): int {
			return $byte() | ( $byte() << 8 );
		};

		$u32 = static function () use ( $u16 ): int {
			return $u16() | ( $u16() << 16 );
		};

		// Segment 0 opens with cstTotal (u32) and cstUnique (u32).
		$u32(); // Total references -- informational.
		$unique = $u32();

		if ( $unique < 0 || $unique > 1000000 ) {
			throw $this->corrupt( 'shared string table' );
		}

		for ( $i = 0; $i < $unique; $i++ ) {
			$cch   = $u16();
			$flags = $byte();
			$wide  = 0 !== ( $flags & 0x01 );
			// The rich/ext bits belong to the string as a whole; a boundary's
			// repeated flag byte only re-states the character WIDTH.
			$rich  = 0 !== ( $flags & 0x08 );
			$ext   = 0 !== ( $flags & 0x04 );
			$chars = '';

			for ( $left = $cch; $left > 0; ) {
				// The boundary rule: mid-string, the next segment opens with
				// a fresh flag byte whose width may differ.
				if ( ! isset( $segments[ $seg ] ) || $off >= strlen( $segments[ $seg ] ) ) {
					++$seg;
					$off = 0;
					if ( ! isset( $segments[ $seg ] ) ) {
						throw new ImportException(
							esc_html__( 'The .xls workbook is truncated or corrupt and was refused.', '404ops-data-tables' )
						);
					}
					$wide = 0 !== ( $byte() & 0x01 );
				}

				$available = intdiv( strlen( $segments[ $seg ] ) - $off, $wide ? 2 : 1 );

				if ( 0 === $available ) {
					// A partial character cannot straddle the boundary.
					throw $this->corrupt( 'shared string table' );
				}

				$take   = min( $left, $available );
				$raw    = substr( $segments[ $seg ], $off, $take * ( $wide ? 2 : 1 ) );
				$off   += $take * ( $wide ? 2 : 1 );
				$left  -= $take;
				$chars .= $wide ? mb_convert_encoding( $raw, 'UTF-8', 'UTF-16LE' ) : $raw;
			}

			if ( $rich ) {
				$runs = $u16();
				for ( $r = 0; $r < $runs * 4; $r++ ) {
					$byte();
				}
			}

			if ( $ext ) {
				$ext_size = $u32();
				for ( $r = 0; $r < $ext_size; $r++ ) {
					$byte();
				}
			}

			$this->sst[] = $chars;
		}
	}

	/**
	 * A NUMBER/RK value rendered as its cell: a date when its XF carries a
	 * date format (converted through the shared serial_to_date(), 1900 and
	 * 1904 systems alike), otherwise the number as text.
	 */
	private function styled_number( float $value, int $xf ): string {
		if ( $this->date_styles[ $xf ] ?? false ) {
			return XlsxReader::serial_to_date( $value, $this->date1904 );
		}

		return self::number_to_string( $value );
	}

	/**
	 * PHP's default float cast uses scientific notation from 1e15; imported
	 * spreadsheets speak plain digits, so integral values below that are
	 * printed as integers.
	 */
	private static function number_to_string( float $value ): string {
		if ( floor( $value ) === $value && abs( $value ) < 1.0E+15 ) {
			return (string) (int) $value;
		}

		return (string) $value;
	}

	/**
	 * RK value decomposition ([MS-XLS] 2.5.198): bit 0 = divide by 100,
	 * bit 1 = the top 30 bits are a signed integer, otherwise they are the
	 * high 32 bits of an IEEE double.
	 */
	public static function rk_to_float( int $rk ): float {
		$div100 = 0 !== ( $rk & 0x1 );

		if ( 0 !== ( $rk & 0x2 ) ) {
			$raw = $rk & 0xFFFFFFFC;
			if ( 0 !== ( $raw & 0x80000000 ) ) {
				$raw -= 4294967296; // To signed 32.
			}
			$value = intdiv( $raw, 4 ); // Exact: $raw is a multiple of 4.
		} else {
			// The low 32 bits of the double are zero; pack low then high.
			$unpack = unpack( 'e', pack( 'V2', 0, $rk & 0xFFFFFFFC ) );
			$value  = false === $unpack ? 0.0 : (float) $unpack[1];
		}

		return $div100 ? $value / 100 : $value;
	}

	/**
	 * @param array<int,string> $cells
	 * @return array<int,string>
	 */
	private function emit( array $cells, int $max_col ): array {
		$out = array();
		for ( $i = 0; $i <= $max_col; $i++ ) {
			$out[] = $cells[ $i ] ?? '';
		}

		return $out;
	}

	/**
	 * One BIFF record: id (u16), length (u16), body. A record that claims
	 * more bytes than the stream holds is truncation, and truncation is
	 * refused -- never papered over.
	 *
	 * @return array{id:int,length:int,data:string,next:int}
	 * @throws ImportException When the record runs past the end of the stream.
	 */
	private function record_at( int $offset ): array {
		if ( $offset < 0 || $offset + 4 > strlen( $this->stream ) ) {
			throw new ImportException(
				esc_html__( 'The .xls workbook is truncated or corrupt and was refused.', '404ops-data-tables' )
			);
		}

		$id   = $this->u16( $this->stream, $offset );
		$len  = $this->u16( $this->stream, $offset + 2 );
		$body = $offset + 4;

		if ( $body + $len > strlen( $this->stream ) ) {
			throw new ImportException(
				esc_html__( 'The .xls workbook is truncated or corrupt and was refused.', '404ops-data-tables' )
			);
		}

		return array(
			'id'     => $id,
			'length' => $len,
			'data'   => substr( $this->stream, $body, $len ),
			'next'   => $body + $len,
		);
	}

	private function u16( string $data, int $offset ): int {
		$unpack = unpack( 'v', substr( $data, $offset, 2 ) );

		return false === $unpack ? 0 : (int) $unpack[1];
	}

	private function u32( string $data, int $offset ): int {
		$unpack = unpack( 'V', substr( $data, $offset, 4 ) );

		return false === $unpack ? 0 : (int) $unpack[1];
	}

	private function double( string $data, int $offset ): float {
		$unpack = unpack( 'e', substr( $data, $offset, 8 ) );

		return false === $unpack ? 0.0 : (float) $unpack[1];
	}

	private function corrupt( string $what ): ImportException {
		return new ImportException(
			esc_html(
				sprintf(
					/* translators: 1: the internal file structure that failed (dimensions, format table, shared string table). */
					__( 'The .xls workbook is corrupt (%1$s) and was refused.', '404ops-data-tables' ),
					$what
				)
			)
		);
	}
}
