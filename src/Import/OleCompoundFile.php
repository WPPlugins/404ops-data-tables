<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * A minimal OLE2 compound-file (CFB) reader -- just enough to hand the
 * `Workbook` stream of a legacy .xls to XlsReader. Hand-rolled because the
 * one composer dependency that ships one is exactly the kind the plugin's
 * dependency policy refuses (see XlsxReader's docblock): the format's core is
 * small, and every structural assumption gets its own failure and its own
 * test.
 *
 * WHAT IS IMPLEMENTED: the 512-byte header and its signature/sector-size
 * checks; the DIFAT (header entries plus continuation sectors) and the FAT it
 * locates; the directory chain; and stream reads on both the normal (sector)
 * path and the mini-stream path (streams under the 4096-byte cutoff live in
 * the root entry's own chain, addressed through the mini FAT -- a real Excel
 * 97 workbook stream is usually above the cutoff, but a tiny one is legal and
 * a reader that only handles the big case is a reader that lies).
 *
 * EVERY STRUCTURAL VIOLATION FAILS CLOSED with ImportException -- a bad
 * signature, a sector size the format does not allow, a chain that loops, a
 * sector or directory offset past the end of the file, a stream that ends
 * before its own declared size. Nothing is guessed; nothing is truncated into
 * silence. The whole container is read once into memory under MAX_FILE_BYTES
 * (the .xlsx reader's absolute ceiling), which bounds every loop below.
 *
 * @since 2.9.0
 */
final class OleCompoundFile {

	public const SIGNATURE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

	/** Mirrors XlsxReader::MAX_UNCOMPRESSED -- the .xls container gets the same absolute ceiling. */
	public const MAX_FILE_BYTES = 268435456; // 256 MB.

	private const ENDOFCHAIN = 0xFFFFFFFE;
	private const FREESECT   = 0xFFFFFFFF;

	/** Chain-walk guards: a loop or a runaway chain is corruption, and both must end in a refusal, not a hang. */
	private const MAX_CHAIN_STEPS = 200000;
	private const MAX_FAT_SECTORS = 65536;
	private const MAX_DIR_ENTRIES = 4096;
	private const MAX_DIFAT_STEPS = 2048;

	private string $bytes;
	private int $sector_size;
	/** @var array<int,int> Sector number => next sector (or a terminal marker). */
	private array $fat = array();
	/** @var array<int,int> Mini sector number => next mini sector. */
	private array $mini_fat = array();
	/** @var array<string,array{start:int,size:int,type:int}> By LOWERCASED name; the root entry is stored under ''. */
	private array $entries = array();

	public function __construct( string $path ) {
		if ( ! is_readable( $path ) ) {
			throw new ImportException(
				esc_html__( 'The uploaded workbook could not be read.', '404ops-data-tables' )
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local uploaded-file path (from wp_handle_upload()), not a remote URL; wp_remote_get() does not apply.
		$this->bytes = (string) file_get_contents( $path );

		if ( strlen( $this->bytes ) > self::MAX_FILE_BYTES ) {
			throw new ImportException(
				esc_html__( 'That workbook is too large to import safely.', '404ops-data-tables' )
			);
		}

		$this->parse_header();
		$this->parse_fat();
		$this->parse_directory();
	}

	/** @return string[] Stream names in directory order. */
	public function stream_names(): array {
		$names = array();
		foreach ( $this->entries as $name => $entry ) {
			if ( 2 === $entry['type'] ) {
				$names[] = $name;
			}
		}

		return $names;
	}

	public function has( string $name ): bool {
		return isset( $this->entries[ strtolower( $name ) ] );
	}

	/**
	 * A stream's full contents (the whole stream, at once -- the Workbook
	 * stream of a capped container is bounded and every record read below it
	 * is bounded again).
	 *
	 * @throws ImportException When the stream is missing or the file is corrupt.
	 */
	public function stream( string $name ): string {
		$entry = $this->entries[ strtolower( $name ) ] ?? null;

		if ( null === $entry || 2 !== $entry['type'] ) {
			throw new ImportException(
				esc_html__( 'The file is not a valid .xls workbook (no workbook stream).', '404ops-data-tables' )
			);
		}

		if ( 0 === $entry['size'] ) {
			return '';
		}

		if ( $entry['size'] < 4096 ) {
			return $this->read_mini( $entry['start'], $entry['size'] );
		}

		return $this->read_chain( $entry['start'], $entry['size'], $this->sector_size );
	}

	private function parse_header(): void {
		if ( strlen( $this->bytes ) < 512 || self::SIGNATURE !== substr( $this->bytes, 0, 8 ) ) {
			throw new ImportException(
				esc_html__( 'The file is not a valid .xls workbook (not an OLE2 compound file).', '404ops-data-tables' )
			);
		}

		$sector_pow = $this->u16( 30 );

		// The format allows 512 (2^9) and 4096 (2^12) byte sectors only.
		if ( 9 !== $sector_pow && 12 !== $sector_pow ) {
			throw new ImportException(
				esc_html__( 'The .xls workbook has an invalid sector size and was refused.', '404ops-data-tables' )
			);
		}

		$this->sector_size = 1 << $sector_pow;

		if ( 6 !== $this->u16( 32 ) ) {
			throw new ImportException(
				esc_html__( 'The .xls workbook has an invalid mini-sector size and was refused.', '404ops-data-tables' )
			);
		}
	}

	private function parse_fat(): void {
		$first_difat = $this->u32( 0x44 );
		$difat_count = $this->u32( 0x48 );

		$sectors = array();
		$seen    = array();

		// The header's own DIFAT: 109 entries starting at byte 76.
		for ( $i = 0; $i < 109; $i++ ) {
			$entry = $this->u32( 76 + 4 * $i );
			if ( self::FREESECT === $entry || self::ENDOFCHAIN === $entry ) {
				continue;
			}
			$sectors[] = $entry;
		}

		// DIFAT continuation sectors, chained through their last entry.
		$next = $first_difat;
		for ( $step = 0; self::ENDOFCHAIN !== $next && self::FREESECT !== $next; $step++ ) {
			if ( $step > self::MAX_DIFAT_STEPS || $difat_count < $step || isset( $seen[ $next ] ) || ! $this->sector_in_range( $next ) ) {
				throw $this->corrupt( 'allocation table' );
			}
			$seen[ $next ] = true;

			$base = ( $next + 1 ) * $this->sector_size;
			for ( $i = 0; $i < $this->sector_size / 4 - 1; $i++ ) {
				$entry = $this->u32( $base + 4 * $i );
				if ( self::FREESECT === $entry || self::ENDOFCHAIN === $entry ) {
					continue;
				}
				$sectors[] = $entry;
			}

			$next = $this->u32( $base + $this->sector_size - 4 );
		}

		if ( count( $sectors ) > self::MAX_FAT_SECTORS ) {
			throw $this->corrupt( 'allocation table' );
		}

		foreach ( array_unique( $sectors ) as $sector ) {
			if ( ! $this->sector_in_range( $sector ) ) {
				throw $this->corrupt( 'allocation table' );
			}

			$base = ( $sector + 1 ) * $this->sector_size;
			// Sector size is always a multiple of 4 here, so 'V*' is exact.
			$entries = unpack( 'V*', substr( $this->bytes, $base, $this->sector_size ) );
			if ( false === $entries ) {
				throw $this->corrupt( 'allocation table' );
			}
			foreach ( $entries as $entry ) {
				$this->fat[] = $entry;
			}
		}

		// The mini FAT sectors are located by following the FAT chain from the
		// header's first-mini-FAT sector for the declared count -- they are
		// NOT necessarily contiguous.
		$first_mini  = $this->u32( 0x3C );
		$mini_count  = $this->u32( 0x40 );
		$mini_sector = $first_mini;

		for ( $s = 0; $s < $mini_count; $s++ ) {
			if ( ! $this->sector_in_range( $mini_sector ) ) {
				throw $this->corrupt( 'mini allocation table' );
			}
			$base    = ( $mini_sector + 1 ) * $this->sector_size;
			$entries = unpack( 'V*', substr( $this->bytes, $base, $this->sector_size ) );
			if ( false === $entries ) {
				throw $this->corrupt( 'mini allocation table' );
			}
			foreach ( $entries as $entry ) {
				$this->mini_fat[] = $entry;
			}
			$mini_sector = isset( $this->fat[ $mini_sector ] ) ? $this->fat[ $mini_sector ] : self::ENDOFCHAIN;
			if ( self::ENDOFCHAIN === $mini_sector && $s + 1 < $mini_count ) {
				// The declared count cannot be satisfied: truncated or corrupt.
				throw $this->corrupt( 'mini allocation table' );
			}
		}
	}

	private function parse_directory(): void {
		$first_dir = $this->u32( 0x30 );

		$dir_bytes = $this->read_chain( $first_dir, PHP_INT_MAX, $this->sector_size );
		if ( strlen( $dir_bytes ) < 128 ) {
			throw $this->corrupt( 'directory' );
		}

		$count = intdiv( strlen( $dir_bytes ), 128 );
		if ( $count > self::MAX_DIR_ENTRIES ) {
			throw $this->corrupt( 'directory' );
		}

		for ( $i = 0; $i < $count; $i++ ) {
			$entry = substr( $dir_bytes, $i * 128, 128 );
			$type  = ord( $entry[66] );

			if ( 0 === $type ) {
				continue; // Unallocated slot.
			}

			if ( 1 !== $type && 2 !== $type && 5 !== $type ) {
				throw $this->corrupt( 'directory' );
			}

			$name_len  = min( 64, $this->u16_at( $entry, 64 ) );
			$name_len -= $name_len % 2; // UTF-16LE: a partial code unit is corruption, not a name.
			$raw_name  = substr( $entry, 0, $name_len );
			$name      = mb_convert_encoding( $raw_name, 'UTF-8', 'UTF-16LE' );
			$name      = rtrim( $name, "\0" );

			if ( '' === $name ) {
				throw $this->corrupt( 'directory' );
			}

			$node = array(
				'start' => $this->u32_at( $entry, 116 ),
				'size'  => $this->u64_at( $entry, 120 ),
				'type'  => $type,
			);

			if ( 5 === $type ) {
				// The root entry: its stream is the mini stream container.
				$this->entries[''] = $node;
				continue;
			}

			$this->entries[ strtolower( $name ) ] = $node;
		}

		if ( ! isset( $this->entries[''] ) ) {
			throw $this->corrupt( 'directory' );
		}
	}

	/** Follows a FAT chain, collecting exactly $size bytes (or the whole chain when $size is PHP_INT_MAX). */
	private function read_chain( int $start, int $size, int $sector_size ): string {
		if ( self::ENDOFCHAIN === $start ) {
			if ( $size > 0 && PHP_INT_MAX !== $size ) {
				throw $this->corrupt( 'stream' );
			}

			return '';
		}

		$total_sectors = intdiv( strlen( $this->bytes ) - $this->sector_size, $this->sector_size );
		$out           = '';
		$sector        = $start;
		$seen          = array();

		for ( $step = 0; self::ENDOFCHAIN !== $sector; $step++ ) {
			if ( $step > self::MAX_CHAIN_STEPS || isset( $seen[ $sector ] ) || $sector >= count( $this->fat ) || $sector >= $total_sectors ) {
				throw $this->corrupt( 'stream' );
			}
			$seen[ $sector ] = true;

			$out .= substr( $this->bytes, ( $sector + 1 ) * $sector_size, $sector_size );

			$sector = $this->fat[ $sector ];
		}

		if ( PHP_INT_MAX === $size ) {
			return $out;
		}

		if ( strlen( $out ) < $size ) {
			// The stream's own declared size cannot be satisfied: truncated
			// or corrupt, and either way a silent short read is forbidden.
			throw new ImportException(
				esc_html__( 'The .xls workbook is truncated or corrupt and was refused.', '404ops-data-tables' )
			);
		}

		return substr( $out, 0, $size );
	}

	/** Mini-stream reads: the mini sectors live inside the ROOT entry's chain. */
	private function read_mini( int $start, int $size ): string {
		$root = $this->entries[''];
		if ( 0 === $root['size'] && self::ENDOFCHAIN === $root['start'] ) {
			throw $this->corrupt( 'mini stream' );
		}

		$mini_stream = $this->read_chain( $root['start'], $root['size'], $this->sector_size );

		$out       = '';
		$mini      = $start;
		$seen      = array();
		$remaining = $size;

		for ( $step = 0; $remaining > 0; $step++ ) {
			if ( self::ENDOFCHAIN === $mini || $step > self::MAX_CHAIN_STEPS || isset( $seen[ $mini ] ) || $mini >= count( $this->mini_fat ) ) {
				throw $this->corrupt( 'mini stream' );
			}
			$seen[ $mini ] = true;

			$offset = $mini * 64;
			if ( $offset + 64 > strlen( $mini_stream ) ) {
				throw $this->corrupt( 'mini stream' );
			}

			$out       .= substr( $mini_stream, $offset, 64 );
			$remaining -= 64;

			$mini = $this->mini_fat[ $mini ];
		}

		return substr( $out, 0, $size );
	}

	private function sector_in_range( int $sector ): bool {
		return $sector >= 0 && $sector < intdiv( strlen( $this->bytes ) - $this->sector_size, $this->sector_size );
	}

	private function corrupt( string $what ): ImportException {
		return new ImportException(
			esc_html(
				sprintf(
					/* translators: 1: the internal file structure that failed (allocation table, directory, stream). */
					__( 'The .xls workbook is corrupt (%1$s) and was refused.', '404ops-data-tables' ),
					$what
				)
			)
		);
	}

	private function u16( int $offset ): int {
		return $this->u16_at( $this->bytes, $offset );
	}

	private function u32( int $offset ): int {
		return $this->u32_at( $this->bytes, $offset );
	}

	private function u16_at( string $data, int $offset ): int {
		$unpack = unpack( 'v', substr( $data, $offset, 2 ) );

		return false === $unpack ? 0 : (int) $unpack[1];
	}

	private function u32_at( string $data, int $offset ): int {
		$unpack = unpack( 'V', substr( $data, $offset, 4 ) );

		return false === $unpack ? 0 : (int) $unpack[1];
	}

	private function u64_at( string $data, int $offset ): int {
		$unpack = unpack( 'P', substr( $data, $offset, 8 ) );

		return false === $unpack ? 0 : (int) $unpack[1];
	}
}
