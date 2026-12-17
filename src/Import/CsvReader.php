<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Streaming CSV reader. No shell-out, no extension beyond ext-mbstring.
 *
 * Yields RAW field strings, verbatim. Nothing here interprets a value -- a
 * leading `=` is preserved on the way IN (neutralising it would corrupt data
 * that legitimately starts with `=`); `Export\CsvWriter::neutralize()` handles
 * it on the way OUT, which is where CSV injection actually happens.
 *
 * `rows()` is genuinely O(row) in memory, not O(file): it never calls
 * file_get_contents() or otherwise materialises the whole upload as one PHP
 * string. See rows_from_handle()'s docblock for the three encoding cases it
 * handles and why each stays memory-bounded. `rows_from_string()` is
 * deliberately NOT streaming -- its signature takes the whole CSV as one
 * in-memory string, so its caller has already paid that memory cost before
 * calling it; it exists for content that is small or already in memory
 * (tests, an already-fetched remote body), not for large uploads. That path
 * is `rows()`, which takes a file path precisely so it never has to hold the
 * whole thing at once.
 *
 * @since 0.1.0
 */
final class CsvReader {

	private const SNIFF_BYTES = 65536;

	/**
	 * Read chunk size for transcode_to_temp()'s UTF-16 pass. Arbitrary but
	 * bounded -- large enough to keep the read loop's syscall count sane on a
	 * multi-hundred-MB upload, small enough that this method's own transient
	 * memory use never approaches file size.
	 */
	private const TRANSCODE_CHUNK_BYTES = 1048576;

	private string $delimiter;
	private string $enclosure;

	public function __construct( string $delimiter = ',', string $enclosure = '"' ) {
		$this->delimiter = '' === $delimiter ? ',' : $delimiter;
		$this->enclosure = $enclosure;
	}

	public static function autodetect( string $sample ): self {
		return new self( DelimiterDetector::detect( $sample ) );
	}

	public function delimiter(): string {
		return $this->delimiter;
	}

	/**
	 * @return \Generator<int,string[]>
	 * @throws ImportException When the file cannot be read.
	 */
	public function rows( string $path ): \Generator {
		if ( ! is_readable( $path ) ) {
			throw new ImportException(
				esc_html__( 'The uploaded file could not be read.', '404ops-data-tables' )
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- $path is a local uploaded-file path, not a remote URL; wp_remote_get() does not apply. WP_Filesystem's get_contents() reads the whole file into one string, which is exactly the unbounded-memory defect this method exists to avoid -- incremental fread()/fgetcsv() has no WP_Filesystem equivalent.
		$handle = fopen( $path, 'rb' );

		if ( false === $handle ) {
			throw new ImportException(
				esc_html__( 'The uploaded file could not be read.', '404ops-data-tables' )
			);
		}

		try {
			yield from $this->rows_from_handle( $handle );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see the fopen() note above; a real file handle, not a stream socket.
			fclose( $handle );
		}
	}

	/**
	 * @return \Generator<int,string[]>
	 */
	public function rows_from_string( string $csv ): \Generator {
		$csv = self::normalize_encoding( $csv );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 'php://temp' is a PHP stream wrapper, not a filesystem path; WP_Filesystem's API takes real paths only and cannot address it.
		$handle = fopen( 'php://temp', 'r+' );

		if ( false === $handle ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- see the fopen() note above; same 'php://temp' stream handle.
		fwrite( $handle, $csv );
		rewind( $handle );

		yield from $this->read_rows_from_handle( $handle, null );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see the fopen() note above; a 'php://temp' handle, not a stream socket (which WordPress Plugin Check separately flags fclose() on -- this is not that case).
		fclose( $handle );
	}

	/**
	 * The genuinely-streaming path `rows()` delegates to once the file is
	 * open. Three cases, each memory-bounded for a different, explicit
	 * reason -- never by loading the whole file:
	 *
	 * 1. A UTF-8 BOM, or no BOM with a UTF-8-valid head: the handle is
	 *    positioned past any BOM and read directly by fgetcsv(). No
	 *    conversion happens, so there is no memory hazard to begin with.
	 * 2. A UTF-16 BOM: genuinely multi-byte, and fgetcsv() cannot parse
	 *    UTF-16 bytes directly -- its delimiter/quote/newline bytes only mean
	 *    what they mean in a single-byte-clean encoding. transcode_to_temp()
	 *    converts it to UTF-8 first, chunk by chunk, into a spill-to-disk
	 *    php://temp handle -- see that method's docblock for why a chunk
	 *    boundary can never corrupt a character.
	 * 3. No BOM, and the bounded 64KB head is not valid UTF-8:
	 *    mb_detect_encoding() guesses from a single-byte-only candidate list
	 *    (see the call below). A single-byte character is never split by ANY
	 *    boundary, so converting each fgetcsv()-parsed FIELD after the fact --
	 *    rather than the whole file before -- is exactly as correct and
	 *    strictly O(field) instead of O(file).
	 *
	 * @param resource $handle
	 * @return \Generator<int,string[]>
	 */
	private function rows_from_handle( $handle ): \Generator {
		$bom = self::detect_bom( $handle );

		if ( 'UTF-16LE' === $bom || 'UTF-16BE' === $bom ) {
			$working = self::transcode_to_temp( $handle, $bom );

			try {
				yield from $this->read_rows_from_handle( $working, null );
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- 'php://temp' handle, see rows_from_string()'s note above.
				fclose( $working );
			}

			return;
		}

		if ( 'UTF-8-BOM' === $bom ) {
			yield from $this->read_rows_from_handle( $handle, null );
			return;
		}

		// No BOM. Sniff a BOUNDED head to decide -- never the whole file --
		// then rewind so the real read starts at byte 0. Same bound, same
		// intent as normalize_encoding()'s own SNIFF_BYTES sniff; only the
		// full-file conversion that used to follow it is gone.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- $handle is either the local uploaded-file handle opened in rows() or the php://temp handle from transcode_to_temp(); WP_Filesystem has no bounded/incremental read primitive, only get_contents(), which reads the whole file -- exactly the defect being fixed.
		$head = fread( $handle, self::SNIFF_BYTES );
		$head = false === $head ? '' : $head;
		fseek( $handle, 0, SEEK_SET );

		if ( ! mb_check_encoding( $head, 'UTF-8' ) ) {
			$guess = mb_detect_encoding( $head, array( 'UTF-8', 'Windows-1252', 'ISO-8859-1' ), true );

			yield from $this->read_rows_from_handle( $handle, false === $guess ? 'ISO-8859-1' : $guess );
			return;
		}

		yield from $this->read_rows_from_handle( $handle, null );
	}

	/**
	 * Must be called with $handle positioned at byte 0. Leaves $handle
	 * positioned exactly where the real read should start: past a UTF-8 BOM,
	 * past a UTF-16 BOM (2 bytes), or rewound to 0 when there was no BOM.
	 *
	 * @param resource $handle
	 * @return 'UTF-8-BOM'|'UTF-16LE'|'UTF-16BE'|null
	 */
	private static function detect_bom( $handle ): ?string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- see the fread() note in rows_from_handle() above; same handle, same reasoning.
		$peek = fread( $handle, 3 );
		$peek = false === $peek ? '' : $peek;

		if ( strlen( $peek ) >= 3 && 0 === strncmp( $peek, "\xEF\xBB\xBF", 3 ) ) {
			// Position is already past all 3 BOM bytes -- nothing to seek.
			return 'UTF-8-BOM';
		}

		if ( strlen( $peek ) >= 2 && 0 === strncmp( $peek, "\xFF\xFE", 2 ) ) {
			fseek( $handle, 2, SEEK_SET );
			return 'UTF-16LE';
		}

		if ( strlen( $peek ) >= 2 && 0 === strncmp( $peek, "\xFE\xFF", 2 ) ) {
			fseek( $handle, 2, SEEK_SET );
			return 'UTF-16BE';
		}

		fseek( $handle, 0, SEEK_SET );
		return null;
	}

	/**
	 * Converts a UTF-16 stream to UTF-8 ahead of fgetcsv(), chunk by chunk,
	 * into a php://temp handle -- memory-bounded because php://temp spills to
	 * a real temp file past its in-memory threshold, so this never holds more
	 * than roughly TRANSCODE_CHUNK_BYTES of source at once, regardless of
	 * total file size.
	 *
	 * ext-iconv is not in this plugin's permitted extension set
	 * (global-constraints.md's stock-image guard), so this hand-rolls the one
	 * thing an `convert.iconv.*` stream filter would otherwise give for free:
	 * safety at a chunk boundary. UTF-16 code units are 2 bytes; a surrogate
	 * PAIR (an astral character, e.g. an emoji) is two consecutive units, 4
	 * bytes, and must never be split across chunks. utf16_safe_prefix_length()
	 * holds back an incomplete trailing unit (odd byte count) AND a
	 * complete-but-lone high surrogate (0xD800-0xDBFF) as the last unit,
	 * carrying both into the next chunk, where the low surrogate that
	 * completes it is guaranteed to still be contiguous. mb_convert_encoding()
	 * therefore only ever sees whole units and whole pairs -- it can no more
	 * see a split character here than the whole-file conversion this replaces
	 * could.
	 *
	 * @param resource $handle positioned just past the UTF-16 BOM.
	 * @return resource
	 */
	private static function transcode_to_temp( $handle, string $from_encoding ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 'php://temp' stream wrapper, see rows_from_string()'s note above.
		$tmp = fopen( 'php://temp', 'r+' );

		if ( false === $tmp ) {
			throw new ImportException(
				esc_html__( 'The uploaded file could not be read.', '404ops-data-tables' )
			);
		}

		$leftover = '';

		while ( ! feof( $handle ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- see the fread() note in rows_from_handle() above; same reasoning, bounded chunked read of the local uploaded-file handle.
			$chunk = fread( $handle, self::TRANSCODE_CHUNK_BYTES );

			if ( false === $chunk || '' === $chunk ) {
				break;
			}

			$data     = $leftover . $chunk;
			$safe_len = self::utf16_safe_prefix_length( $data, $from_encoding );
			$leftover = substr( $data, $safe_len );

			if ( $safe_len > 0 ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- see rows_from_string()'s note above; same 'php://temp' handle.
				fwrite( $tmp, (string) mb_convert_encoding( substr( $data, 0, $safe_len ), 'UTF-8', $from_encoding ) );
			}
		}

		if ( '' !== $leftover ) {
			// A malformed/truncated trailing sequence -- substituted, not
			// fatal, matching normalize_encoding()'s own documented policy.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- see rows_from_string()'s note above; same 'php://temp' handle.
			fwrite( $tmp, (string) mb_convert_encoding( $leftover, 'UTF-8', $from_encoding ) );
		}

		rewind( $tmp );

		return $tmp;
	}

	/**
	 * The longest byte-prefix of a UTF-16 chunk that is safe to convert right
	 * now: an even number of bytes and, if the final code unit in that prefix
	 * is a high surrogate (0xD800-0xDBFF), one unit (2 bytes) shorter still --
	 * see transcode_to_temp()'s docblock for why.
	 */
	private static function utf16_safe_prefix_length( string $data, string $from_encoding ): int {
		$len  = strlen( $data );
		$even = $len - ( $len % 2 );

		if ( $even < 2 ) {
			return 0;
		}

		$b0   = ord( $data[ $even - 2 ] );
		$b1   = ord( $data[ $even - 1 ] );
		$unit = 'UTF-16BE' === $from_encoding ? ( $b0 << 8 ) | $b1 : ( $b1 << 8 ) | $b0;

		return ( $unit >= 0xD800 && $unit <= 0xDBFF ) ? $even - 2 : $even;
	}

	/**
	 * Reads fgetcsv() rows from $handle's CURRENT position onward. When
	 * $field_encoding is given, each field is converted to UTF-8 from that
	 * encoding AFTER fgetcsv() has already split the row into fields -- safe
	 * only because every caller of this method that passes a non-null
	 * $field_encoding uses a single-byte source encoding, where no
	 * delimiter/quote/escape/newline byte can ever be part of a multi-byte
	 * character (there are none) or be misread as one.
	 *
	 * @param resource $handle
	 * @return \Generator<int,string[]>
	 */
	private function read_rows_from_handle( $handle, ?string $field_encoding ): \Generator {
		while ( true ) {
			$fields = fgetcsv( $handle, 0, $this->delimiter, $this->enclosure, '\\' );

			// Deviation from the brief (documented in task-4-report.md): fgetcsv()'s
			// declared return type is array|false, never bare null (confirmed via
			// ReflectionFunction), so a `null === $fields` clause here was dead code
			// -- PHPStan level 8 correctly flags a strict comparison that can never be
			// true. The blank-line case is an array containing a single null element,
			// which the very next check below already handles correctly.
			if ( false === $fields ) {
				break;
			}

			// fgetcsv yields array( null ) for a blank line.
			if ( array( null ) === $fields ) {
				continue;
			}

			$row = array_map(
				static function ( $field ) use ( $field_encoding ): string {
					$value = null === $field ? '' : (string) $field;

					return null === $field_encoding ? $value : (string) mb_convert_encoding( $value, 'UTF-8', $field_encoding );
				},
				$fields
			);

			if ( '' === implode( '', $row ) ) {
				continue;
			}

			yield $row;
		}
	}

	/**
	 * Strips a BOM and converts to UTF-8. Invalid sequences are substituted,
	 * never fatal -- a mangled character is recoverable, a fatal on upload is
	 * not.
	 *
	 * Used by rows_from_string() only -- rows() has its own streaming
	 * equivalent (rows_from_handle() + detect_bom()) that never materialises
	 * the whole file as one string. This method's own signature (a whole
	 * string in, a whole string out) is structurally unstreamable, which is
	 * fine for its one caller: rows_from_string()'s own signature already
	 * commits ITS caller to holding the whole CSV in memory.
	 */
	public static function normalize_encoding( string $raw ): string {
		if ( 0 === strncmp( $raw, "\xEF\xBB\xBF", 3 ) ) {
			return substr( $raw, 3 );
		}

		if ( 0 === strncmp( $raw, "\xFF\xFE", 2 ) ) {
			return (string) mb_convert_encoding( substr( $raw, 2 ), 'UTF-8', 'UTF-16LE' );
		}

		if ( 0 === strncmp( $raw, "\xFE\xFF", 2 ) ) {
			return (string) mb_convert_encoding( substr( $raw, 2 ), 'UTF-8', 'UTF-16BE' );
		}

		$head = substr( $raw, 0, self::SNIFF_BYTES );

		if ( ! mb_check_encoding( $head, 'UTF-8' ) ) {
			$guess = mb_detect_encoding( $head, array( 'UTF-8', 'Windows-1252', 'ISO-8859-1' ), true );

			return (string) mb_convert_encoding( $raw, 'UTF-8', false === $guess ? 'ISO-8859-1' : $guess );
		}

		return $raw;
	}
}
