<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * A byte-deterministic ZIP container writer for generated documents (dt#20).
 *
 * WHY HAND-ROLLED: `ZipArchive::addFromString()` stamps every entry with the
 * CURRENT time, so two exports of the identical input differ in bytes a
 * pinned checksum can see -- the exact defect this repository's
 * reproducible-archive discipline exists to stop. No WordPress API and no composer
 * dependency produces a deterministic streaming archive, so this is a small,
 * audited, dependency-free writer:
 *
 *  - Every entry carries the FIXED DOS timestamp 1980-01-01 00:00:00 (the
 *    ZIP epoch's first representable instant).
 *  - Entries are written in the FIXED order the caller opens them; nothing
 *    is sorted or discovered from a filesystem.
 *  - No extra fields, no comments, no OS variability: version-made-by is
 *    always Unix/2.0, external attributes are always a plain 0644 file.
 *  - Entries are DEFLATE (method 8) via incremental `deflate_add()` at a
 *    fixed level, so an arbitrarily large part streams through a bounded
 *    buffer instead of being built in memory. Sizes and CRC are not known
 *    before the data, so every local header sets the streaming bit (3) and
 *    is followed by a data descriptor carrying the real values -- the same
 *    shape streaming ZIP writers (e.g. Java's ZipOutputStream) have emitted
 *    for decades and Excel, unzip and ZipArchive all read.
 *
 * Determinism contract: two writers fed the same entries, the same order and
 * the same byte sequence per entry produce byte-identical archives in the
 * same PHP/zlib build. The pinned unit tests assert exactly that (identical
 * SHA-256) plus the fixed member metadata.
 *
 * PHP 8.0; no WordPress functions (unit-tested as a bare TestCase).
 *
 * @since 2.1.0
 */
final class DeterministicZip {

	/** 1980-01-01 in DOS date format (bits 9-15: year 1980, bits 5-8: month, bits 0-4: day). */
	private const DOS_DATE = 0x0021;

	/** 00:00:00 in DOS time format. */
	private const DOS_TIME = 0x0000;

	private const FLAG_STREAMING = 0x0008;

	private const FLAG_UTF8 = 0x0800;

	/** Unix (3 << 8) + ZIP specification 2.0, for every entry. */
	private const VERSION_MADE_BY = 0x0314;

	/** ZIP 2.0 -- the version that introduced deflate. */
	private const VERSION_NEEDED = 20;

	/** A plain readable regular file (0100644 << 16), for every entry. */
	private const EXTERNAL_ATTRIBUTES = 0x81A40000;

	private const ENTRY_FLAGS = self::FLAG_STREAMING | self::FLAG_UTF8;

	/** @var callable(string):void */
	private $sink;

	/** @var list<array{name:string,crc:int,csize:int,usize:int,offset:int}> */
	private array $entries = array();

	private int $offset = 0;

	/** @var array{name:string,offset:int,crc:\HashContext,csize:int,usize:int,deflate:\DeflateContext}|null */
	private $open;

	/**
	 * @param callable(string):void $sink Receives every archive byte, in order.
	 */
	public function __construct( callable $sink ) {
		$this->sink = $sink;
	}

	/**
	 * Begins one streamed entry. Bytes then flow through write() and the
	 * entry is sealed by end(). Nothing is buffered beyond the deflate
	 * window, which is what keeps a large sheet's memory bounded the same
	 * way the CSV export's row loop is.
	 */
	public function begin( string $name ): void {
		if ( null !== $this->open ) {
			throw new \LogicException( 'a zip entry is already open' );
		}
		$name    = $this->entry_name( $name );
		$deflate = deflate_init( ZLIB_ENCODING_RAW, array( 'level' => 6 ) );
		if ( false === $deflate ) {
			throw new \RuntimeException( 'deflate_init() failed' );
		}
		$header = pack( 'V', 0x04034b50 )
			. pack( 'v', self::VERSION_NEEDED )
			. pack( 'v', self::ENTRY_FLAGS )
			. pack( 'v', 8 ) // method: deflate.
			. pack( 'v', self::DOS_TIME )
			. pack( 'v', self::DOS_DATE )
			. pack( 'V', 0 ) // crc32 -- in the data descriptor (streaming bit).
			. pack( 'V', 0 ) // compressed size -- same.
			. pack( 'V', 0 ) // uncompressed size -- same.
			. pack( 'v', strlen( $name ) )
			. pack( 'v', 0 ) // extra length.
			. $name;
		$offset = $this->offset;
		$this->emit( $header );
		$this->open = array(
			'name'    => $name,
			'offset'  => $offset,
			'crc'     => hash_init( 'crc32b' ),
			'csize'   => 0,
			'usize'   => 0,
			'deflate' => $deflate,
		);
	}

	/** Streams uncompressed bytes into the open entry. */
	public function write( string $bytes ): void {
		$entry = $this->require_open();
		if ( '' === $bytes ) {
			return;
		}
		$entry['usize'] += strlen( $bytes );
		hash_update( $entry['crc'], $bytes );
		$out = deflate_add( $entry['deflate'], $bytes, ZLIB_NO_FLUSH );
		if ( false === $out ) {
			throw new \RuntimeException( 'deflate_add() failed' );
		}
		if ( '' !== $out ) {
			$entry['csize'] += strlen( $out );
			$this->emit( $out );
		}
		$this->open = $entry;
	}

	/** Seals the open entry: flushes deflate, emits the data descriptor. */
	public function end(): void {
		$entry = $this->require_open();

		$out = deflate_add( $entry['deflate'], '', ZLIB_FINISH );
		if ( false === $out ) {
			throw new \RuntimeException( 'deflate_add() finish failed' );
		}
		if ( '' !== $out ) {
			$entry['csize'] += strlen( $out );
			$this->emit( $out );
		}

		$crc32 = unpack( 'N', (string) hash_final( $entry['crc'], true ) );
		if ( false === $crc32 ) {
			throw new \RuntimeException( 'hash_final() produced no crc32' );
		}

		// Data descriptor, optional-signature form (the one ZipOutputStream
		// writes): the real crc and sizes follow the compressed bytes.
		$this->emit( pack( 'V', 0x08074b50 ) . pack( 'V', $crc32[1] ) . pack( 'V', $entry['csize'] ) . pack( 'V', $entry['usize'] ) );

		$this->entries[] = array(
			'name'   => $entry['name'],
			'crc'    => $crc32[1],
			'csize'  => $entry['csize'],
			'usize'  => $entry['usize'],
			'offset' => $entry['offset'],
		);
		$this->open      = null;
	}

	/**
	 * Writes one small, fully-known entry (a static document part) in a
	 * single step. Same header style as begin()/end(): uniformity is easier
	 * to audit than two header formats, and the extra 16 descriptor bytes on
	 * a 400-byte part are noise.
	 */
	public function file( string $name, string $contents ): void {
		$this->begin( $name );
		$this->write( $contents );
		$this->end();
	}

	/**
	 * Writes the central directory and the end record. Nothing may be
	 * written after this.
	 */
	public function finish(): void {
		if ( null !== $this->open ) {
			throw new \LogicException( 'a zip entry is still open' );
		}
		$start = $this->offset;
		$count = count( $this->entries );

		foreach ( $this->entries as $entry ) {
			$this->emit(
				pack( 'V', 0x02014b50 )
				. pack( 'v', self::VERSION_MADE_BY )
				. pack( 'v', self::VERSION_NEEDED )
				. pack( 'v', self::ENTRY_FLAGS )
				. pack( 'v', 8 ) // method: deflate.
				. pack( 'v', self::DOS_TIME )
				. pack( 'v', self::DOS_DATE )
				. pack( 'V', $entry['crc'] )
				. pack( 'V', $entry['csize'] )
				. pack( 'V', $entry['usize'] )
				. pack( 'v', strlen( $entry['name'] ) )
				. pack( 'v', 0 ) // extra length.
				. pack( 'v', 0 ) // comment length.
				. pack( 'v', 0 ) // disk start.
				. pack( 'v', 0 ) // internal attributes.
				. pack( 'V', self::EXTERNAL_ATTRIBUTES )
				. pack( 'V', $entry['offset'] )
				. $entry['name']
			);
		}

		$size = $this->offset - $start;
		$this->emit(
			pack( 'V', 0x06054b50 )
			. pack( 'v', 0 ) // this disk.
			. pack( 'v', 0 ) // central directory disk.
			. pack( 'v', $count )
			. pack( 'v', $count )
			. pack( 'V', $size )
			. pack( 'V', $start )
			. pack( 'v', 0 ) // comment length.
		);
	}

	/**
	 * Rejects the two names a caller could get wrong silently: empty names
	 * and backslash separators (the ZIP separator is always forward slash).
	 */
	private function entry_name( string $name ): string {
		$name = str_replace( '\\', '/', $name );
		if ( '' === $name ) {
			throw new \InvalidArgumentException( 'empty zip entry name' );
		}
		return $name;
	}

	/**
	 * @return array{name:string,offset:int,crc:\HashContext,csize:int,usize:int,deflate:\DeflateContext}
	 */
	private function require_open(): array {
		if ( null === $this->open ) {
			throw new \LogicException( 'no zip entry is open' );
		}
		/** @var array{name:string,offset:int,crc:\HashContext,csize:int,usize:int,deflate:\DeflateContext} $entry */
		$entry = $this->open;
		return $entry;
	}

	private function emit( string $bytes ): void {
		if ( '' !== $bytes ) {
			( $this->sink )( $bytes );
			$this->offset += strlen( $bytes );
		}
	}
}
