<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): TemplateRefused carries a fixed reason code and a fixed English message; it is never rendered.

defined( 'ABSPATH' ) || exit;

/**
 * A strict, BOUNDED reader for zip archives held in memory (dt#29: the
 * uploaded Word template) -- deliberately not `ZipArchive`, which is not on
 * every host and which answers questions this class must refuse to ask.
 *
 * What it accepts is the plain shape every Office application writes:
 * one disk, no zip64, no encryption, entries stored or deflated. Everything
 * else is REFUSED (`TemplateRefused::UNSAFE_ZIP` / `NOT_ZIP`) before a byte
 * is inflated:
 *
 *  - the end-of-central-directory record must be the last thing in the file
 *    (its comment length accounted for to the byte), on disk 0, naming at
 *    most MAX_ENTRIES entries and a central directory inside the file;
 *  - each entry: method 0 or 8, no encryption flag, an uncompressed size of
 *    at most MAX_ENTRY_BYTES, all of them together at most MAX_TOTAL_BYTES,
 *    and a deflate ratio of at most MAX_RATIO -- the declared sizes of a
 *    zip bomb fail here, without inflating anything;
 *  - entry names: printable, at most 255 bytes, relative, no `..` or empty
 *    segment, no backslash, and unique ignoring case (OPC part names are
 *    case-insensitive, and two spellings of one part is how a validator
 *    and a consumer are made to read different bytes);
 *  - reading an entry re-checks its LOCAL header against the central one
 *    (signature, method, name), inflates with the declared size as a HARD
 *    bound (`gzinflate`'s max length: a stream that would grow past its
 *    declared size stops there), and requires the exact size and CRC-32.
 *
 * Pure and WordPress-free.
 *
 * @since 3.28.0
 */
final class ZipReader {

	/** Most entries an archive may name. */
	public const MAX_ENTRIES = 1000;

	/** Largest uncompressed entry. */
	public const MAX_ENTRY_BYTES = 8388608;

	/** Largest uncompressed total. */
	public const MAX_TOTAL_BYTES = 33554432;

	/** Largest uncompressed-to-compressed ratio for a deflated entry. */
	public const MAX_RATIO = 200;

	private string $bytes;

	/** @var array<string,array{method:int,crc:int,csize:int,usize:int,offset:int}> Entry name => its central-directory facts. */
	private array $entries = array();

	private int $directory_at = 0;

	/** @throws TemplateRefused When the archive is not one this reader accepts. */
	public function __construct( string $bytes ) {
		$this->bytes = $bytes;
		$this->read_directory();
	}

	/**
	 * The entry names, in central-directory order.
	 *
	 * @return list<string>
	 */
	public function names(): array {
		return array_keys( $this->entries );
	}

	/** Whether an entry exists (exact name). */
	public function has( string $name ): bool {
		return isset( $this->entries[ $name ] );
	}

	/** An entry's declared uncompressed size. */
	public function size( string $name ): int {
		return $this->entries[ $name ]['usize'] ?? 0;
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * An entry's bytes, verified.
	 *
	 * @throws TemplateRefused When the entry is missing, inconsistent or damaged.
	 */
	public function read( string $name ): string {
		if ( ! isset( $this->entries[ $name ] ) ) {
			throw new TemplateRefused( TemplateRefused::NOT_WORD, 'A required part is missing.' );
		}
		$entry = $this->entries[ $name ];
		$at    = $entry['offset'];
		if ( $at + 30 > $this->directory_at || "PK\x03\x04" !== substr( $this->bytes, $at, 4 ) ) {
			throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'A local header is missing.' );
		}
		$local = unpack( 'vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vname/vextra', (string) substr( $this->bytes, $at + 4, 26 ) );
		if ( ! is_array( $local ) || $local['method'] !== $entry['method'] || substr( $this->bytes, $at + 30, $local['name'] ) !== $name ) {
			throw new TemplateRefused( TemplateRefused::UNSAFE_ZIP, 'A local header disagrees with the central directory.' );
		}
		$data_at = $at + 30 + $local['name'] + $local['extra'];
		if ( $data_at + $entry['csize'] > $this->directory_at ) {
			throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'An entry runs past its archive.' );
		}
		$data = (string) substr( $this->bytes, $data_at, $entry['csize'] );
		if ( 8 === $entry['method'] ) {
			$data = 0 === $entry['usize'] ? ( '' === $data || "\x03\x00" === $data ? '' : false ) : @gzinflate( $data, $entry['usize'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a damaged stream is refused below.
		}
		if ( ! is_string( $data ) || strlen( $data ) !== $entry['usize'] || ( crc32( $data ) & 0xFFFFFFFF ) !== $entry['crc'] ) {
			throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'An entry is damaged.' );
		}

		return $data;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	private function read_directory(): void {
		$length = strlen( $this->bytes );
		if ( $length < 22 ) {
			throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'The file is too short to be a zip archive.' );
		}
		$tail = substr( $this->bytes, max( 0, $length - 65557 ) );
		$eocd = strrpos( $tail, "PK\x05\x06" );
		if ( false === $eocd ) {
			throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'The file is not a zip archive.' );
		}
		$eocd += $length - strlen( $tail );
		if ( $eocd + 22 > $length ) {
			throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'The archive\'s end record is truncated.' );
		}
		$end = unpack( 'vdisk/vstart/vhere/vtotal/Vsize/Voffset/vcomment', (string) substr( $this->bytes, $eocd + 4, 18 ) );
		if ( ! is_array( $end ) || $eocd + 22 + $end['comment'] !== $length ) {
			throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'The archive does not end with its directory.' );
		}
		if ( 0 !== $end['disk'] || 0 !== $end['start'] || $end['here'] !== $end['total'] || 0xFFFF === $end['total'] || 0xFFFFFFFF === $end['offset'] || ( $eocd >= 20 && "PK\x06\x07" === substr( $this->bytes, $eocd - 20, 4 ) ) ) {
			throw new TemplateRefused( TemplateRefused::UNSAFE_ZIP, 'Multi-disk and zip64 archives are not read.' );
		}
		if ( $end['total'] > self::MAX_ENTRIES ) {
			throw new TemplateRefused( TemplateRefused::UNSAFE_ZIP, 'The archive has too many entries.' );
		}
		if ( $end['offset'] + $end['size'] > $eocd ) {
			throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'The central directory lies outside the archive.' );
		}
		$this->directory_at = $end['offset'];

		$at    = $end['offset'];
		$total = 0;
		$seen  = array();
		for ( $index = 0; $index < $end['total']; ++$index ) {
			if ( $at + 46 > $eocd || "PK\x01\x02" !== substr( $this->bytes, $at, 4 ) ) {
				throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'A central directory entry is malformed.' );
			}
			$entry = unpack( 'vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Voffset', (string) substr( $this->bytes, $at + 4, 42 ) );
			if ( ! is_array( $entry ) ) {
				throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'A central directory entry is malformed.' );
			}
			$name = (string) substr( $this->bytes, $at + 46, $entry['name'] );
			$at  += 46 + $entry['name'] + $entry['extra'] + $entry['comment'];
			if ( $at > $eocd ) {
				throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'A central directory entry runs past the directory.' );
			}
			if ( 0 !== ( $entry['flags'] & 0x0001 ) || 0 !== ( $entry['flags'] & 0x0040 ) ) {
				throw new TemplateRefused( TemplateRefused::UNSAFE_ZIP, 'Encrypted entries are not read.' );
			}
			if ( 0 !== $entry['method'] && 8 !== $entry['method'] ) {
				throw new TemplateRefused( TemplateRefused::UNSAFE_ZIP, 'Only stored and deflated entries are read.' );
			}
			if ( 0xFFFFFFFF === $entry['csize'] || 0xFFFFFFFF === $entry['usize'] || 0xFFFFFFFF === $entry['offset'] || 0 !== $entry['disk'] ) {
				throw new TemplateRefused( TemplateRefused::UNSAFE_ZIP, 'Zip64 entries are not read.' );
			}
			if ( 0 === $entry['method'] && $entry['csize'] !== $entry['usize'] ) {
				throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'A stored entry has two sizes.' );
			}
			$total += $entry['usize'];
			if ( $entry['usize'] > self::MAX_ENTRY_BYTES || $total > self::MAX_TOTAL_BYTES || ( 8 === $entry['method'] && $entry['usize'] > self::MAX_RATIO * max( 1, $entry['csize'] ) ) ) {
				throw new TemplateRefused( TemplateRefused::UNSAFE_ZIP, 'An entry would inflate past the reader\'s bounds.' );
			}
			if ( $entry['offset'] >= $end['offset'] ) {
				throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'An entry lies outside the archive.' );
			}
			if ( ! self::safe_name( $name ) ) {
				throw new TemplateRefused( TemplateRefused::UNSAFE_ZIP, 'An entry name is not a safe relative path.' );
			}
			$folded = strtolower( $name );
			if ( isset( $seen[ $folded ] ) ) {
				throw new TemplateRefused( TemplateRefused::UNSAFE_ZIP, 'Two entries share one name.' );
			}
			$seen[ $folded ]        = true;
			$this->entries[ $name ] = array(
				'method' => $entry['method'],
				'crc'    => $entry['crc'],
				'csize'  => $entry['csize'],
				'usize'  => $entry['usize'],
				'offset' => $entry['offset'],
			);
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/** A relative path of printable segments: no traversal, no absolute path, no backslash. */
	private static function safe_name( string $name ): bool {
		if ( '' === $name || strlen( $name ) > 255 || 1 !== preg_match( '/\A[\x20-\x7E]+\z/', $name ) || str_contains( $name, '\\' ) || str_starts_with( $name, '/' ) ) {
			return false;
		}
		$segments = explode( '/', str_ends_with( $name, '/' ) ? substr( $name, 0, -1 ) : $name );
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}

		return true;
	}
}
