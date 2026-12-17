<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): FontRefused carries a fixed reason code and a fixed message with at most an integer or a table tag from this class's own constants; it is never rendered -- the admin surface maps the CODE to translated, escaped text (PdfFontSection::refusal_message()).

/**
 * A strict, read-only TrueType reader and glyph SUBSETTER for the PDF
 * writer's embedded fonts (dt#20, "embedded Unicode fonts") -- enough of the
 * OpenType format to answer three questions and write one file:
 *
 *  - which glyph draws this character (`glyph()`: the Unicode `cmap`,
 *    format 4 or 12),
 *  - how wide that glyph is (`width()`: `hmtx`, scaled to 1/1000 em -- the
 *    unit the PDF `/W` array and the writer's line-wrapping both use, so the
 *    width the writer wraps by IS the width the viewer advances by),
 *  - what the glyph's outline bytes are (`glyf`/`loca`), and
 *  - `subset()`: a new, valid TrueType file holding ONLY the glyphs a
 *    document used, renumbered in a caller-given order (plus the components
 *    composite glyphs reference), for a PDF `/FontFile2`.
 *
 * WHY HAND-ROLLED: the same reason the writer is -- no font library ships
 * with this plugin and none was added; the slice of the format needed here is
 * small, and every byte written can be accounted for and tested.
 *
 * A LARGE FONT IS FILE-BACKED, NOT LOADED: above IN_MEMORY_BYTES the file
 * stays on disk and is read by `fseek` at the tables and glyphs actually
 * needed. A CJK font is 10-20 MB and 30,000+ glyphs; an export that draws 400
 * of them reads the table directory, the character map, and those 400
 * glyphs' metrics and outlines -- never the whole file. (The small bundled
 * faces are read once into memory.) Lookups are cached per character / per
 * glyph.
 *
 * WHAT IS REFUSED (a `FontRefused` with a stable reason code, never a
 * best-effort read): collections (.ttc), CFF outlines (.otf -- a PDF embeds
 * those as a different font type, and subsetting CFF is its own project),
 * WOFF, files over MAX_BYTES, any table pointing outside the file, no
 * Unicode cmap, and fonts whose OS/2 `fsType` licence bits forbid embedding
 * (restricted licence, bitmap-only) or subsetting -- the writer only ever
 * embeds subsets, so a font that forbids them is not used rather than
 * embedded whole. A VARIABLE font is accepted only when its default instance
 * is the regular weight (`wght` default 350-450 or no weight axis): the
 * `glyf` outlines ARE the default instance, and applying `gvar` deltas to
 * reach another weight is not implemented (named deferral; Google's Noto CJK
 * variable fonts default to Thin, which is why they are refused here).
 *
 * WHAT THE SUBSET CARRIES: `glyf`, `loca` (long), `hmtx`, `hhea`, `maxp`,
 * `head` (checksum adjustment recomputed), `OS/2` and `name` as-is (the
 * copyright and licence strings travel with the embedded font), `post`
 * reduced to version 3 (no glyph names to renumber), and `cvt `/`fpgm`/`prep`
 * as-is (glyph instructions may call into them), and a small `cmap` of its
 * own (format 12) for the characters drawn -- a CID-keyed PDF font addresses
 * glyphs directly (`/CIDToGIDMap /Identity`) and text extraction goes
 * through the PDF `/ToUnicode` map, but some consumers expect a cmap, and it
 * makes the subset checkable character by character. Tables are
 * written in tag order with their checksums: the bytes are a pure function
 * of the source file and the glyph list.
 *
 * PHP 8.0; no WordPress functions.
 *
 * @since 3.21.0
 */
final class TrueTypeFont {

	/** The largest font file read at all (a full CJK font is ~10-20 MB). */
	public const MAX_BYTES = 33554432;

	/** Tables the reader needs; a font missing one is MALFORMED. */
	private const REQUIRED = array( 'cmap', 'glyf', 'head', 'hhea', 'hmtx', 'loca', 'maxp' );

	/** Copied verbatim into a subset when present (bounded by MAX_COPIED_TABLE). */
	private const COPIED = array( 'OS/2', 'cvt ', 'fpgm', 'name', 'prep' );

	private const MAX_COPIED_TABLE = 1048576;

	/** A cmap subtable larger than this is refused (a full CJK format 12 map is a few hundred KB). */
	private const MAX_CMAP_BYTES = 4194304;

	/** One glyph's outline larger than this is MALFORMED (real glyphs are a few KB at most). */
	private const MAX_GLYPH_BYTES = 65536;

	/**
	 * Fonts up to this size are read into memory once (the bundled faces are
	 * 12-162 KB: one read beats many seeks); larger ones -- a CJK font --
	 * stay on disk and are read by offset.
	 */
	private const IN_MEMORY_BYTES = 2097152;

	/** @var resource|null */
	private $handle = null;

	/** The whole file, when it is small enough to hold (see IN_MEMORY_BYTES). */
	private ?string $bytes = null;

	private string $path;

	private int $size;

	/** @var array<string,array{0:int,1:int}> Tag => [offset, length]. */
	private array $tables = array();

	private int $units_per_em;

	private int $num_glyphs;

	private int $num_hmetrics;

	private int $loca_long;

	/** @var array{0:int,1:int,2:int,3:int} */
	private array $bbox;

	private int $ascent;

	private int $descent;

	private int $cap_height;

	private float $italic_angle = 0.0;

	private bool $fixed_pitch = false;

	private int $weight = 400;

	private string $postscript_name = 'Embedded';

	private string $cmap = '';

	private int $cmap_format = 0;

	/** @var array<int,int> Code point => glyph id (0 when absent). */
	private array $glyph_cache = array();

	/** @var array<int,int> Glyph id => width in 1/1000 em. */
	private array $width_cache = array();

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @throws FontRefused When the file is not a TrueType font this reader takes.
	 */
	public function __construct( string $path ) {
		$this->path = $path;
		$size       = is_file( $path ) ? filesize( $path ) : false;
		if ( false === $size ) {
			throw new FontRefused( FontRefused::UNREADABLE, 'The font file is missing.' );
		}
		if ( $size > self::MAX_BYTES ) {
			throw new FontRefused( FontRefused::TOO_LARGE, 'The font file is larger than ' . self::MAX_BYTES . ' bytes.' );
		}
		$this->size = (int) $size;
		if ( $this->size <= self::IN_MEMORY_BYTES ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local font file (bundled, or the admin's verified upload), never a URL.
			$bytes = file_get_contents( $path );
			if ( false === $bytes || strlen( $bytes ) !== $this->size ) {
				throw new FontRefused( FontRefused::UNREADABLE, 'The font file cannot be read.' );
			}
			$this->bytes = $bytes;
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- random access into a local font file by offset; WP_Filesystem has no seek.
			$handle = fopen( $path, 'rb' );
			if ( false === $handle ) {
				throw new FontRefused( FontRefused::UNREADABLE, 'The font file cannot be opened.' );
			}
			$this->handle = $handle;
		}

		$this->read_directory();
		$this->read_metrics();
		$this->read_licence_and_names();
		$this->read_cmap();
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	public function __destruct() {
		if ( is_resource( $this->handle ) ) {
			fclose( $this->handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- pairs the fopen() above.
		}
	}

	/** The file this font was read from. */
	public function path(): string {
		return $this->path;
	}

	/**
	 * The font's PostScript name, reduced to `[A-Za-z0-9-]` (at most 40
	 * characters): it becomes a PDF NAME (`/BaseFont`), and a name is
	 * structure, so nothing from a file reaches one unfiltered.
	 */
	public function postscript_name(): string {
		return $this->postscript_name;
	}

	public function units_per_em(): int {
		return $this->units_per_em;
	}

	public function glyph_count(): int {
		return $this->num_glyphs;
	}

	/** usWeightClass from OS/2 (400 when the table is absent). */
	public function weight(): int {
		return $this->weight;
	}

	/**
	 * The glyph that draws a code point, or 0 (.notdef) when the font has
	 * none.
	 */
	public function glyph( int $code_point ): int {
		if ( isset( $this->glyph_cache[ $code_point ] ) ) {
			return $this->glyph_cache[ $code_point ];
		}
		$glyph = 12 === $this->cmap_format ? $this->lookup_format12( $code_point ) : $this->lookup_format4( $code_point );
		if ( $glyph >= $this->num_glyphs ) {
			$glyph = 0;
		}
		$this->glyph_cache[ $code_point ] = $glyph;

		return $glyph;
	}

	/** Whether the font draws this code point (has a real glyph for it). */
	public function covers( int $code_point ): bool {
		return 0 !== $this->glyph( $code_point );
	}

	/**
	 * A glyph's advance width in 1/1000 em, ROUNDED to an integer -- the
	 * exact value the PDF `/W` array will carry, so measuring with it and
	 * drawing with it cannot disagree.
	 */
	public function width( int $glyph ): int {
		if ( isset( $this->width_cache[ $glyph ] ) ) {
			return $this->width_cache[ $glyph ];
		}
		$width                       = (int) round( $this->advance( $glyph ) * 1000 / $this->units_per_em );
		$this->width_cache[ $glyph ] = $width;

		return $width;
	}

	/**
	 * The descriptor values a PDF `/FontDescriptor` needs, in 1/1000 em.
	 *
	 * @return array{bbox:array{0:int,1:int,2:int,3:int},ascent:int,descent:int,cap_height:int,italic_angle:float,fixed_pitch:bool}
	 */
	public function descriptor(): array {
		$upm   = $this->units_per_em;
		$scale = static fn( int $units ): int => (int) round( $units * 1000 / $upm );

		return array(
			'bbox'         => array( $scale( $this->bbox[0] ), $scale( $this->bbox[1] ), $scale( $this->bbox[2] ), $scale( $this->bbox[3] ) ),
			'ascent'       => $scale( $this->ascent ),
			'descent'      => $scale( $this->descent ),
			'cap_height'   => $scale( $this->cap_height ),
			'italic_angle' => $this->italic_angle,
			'fixed_pitch'  => $this->fixed_pitch,
		);
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * A TrueType file holding exactly the listed glyphs, renumbered: the
	 * glyph at `$glyphs[n]` (an ORIGINAL glyph id) becomes glyph `n` of the
	 * subset. Index 0 must be 0 (.notdef). The same original glyph may be
	 * listed more than once (it is copied each time -- the PDF writer gives
	 * one glyph reached from two characters two ids, so each can map back
	 * to its own text). Glyphs that composite glyphs reference are appended
	 * after the listed ones and the references rewritten; the caller's
	 * numbering of the listed glyphs never moves.
	 *
	 * The subset carries its own small `cmap` (format 12, Windows Unicode) for
	 * the code points the caller names: a PDF viewer addresses a CID font's
	 * glyphs directly and does not need it, but some font consumers expect
	 * one, and it lets the subset be read back -- by this reader too -- and
	 * checked character by character.
	 *
	 * @param list<int>       $glyphs      Original glyph ids, in subset order.
	 * @param array<int,int>  $code_points Code point => NEW glyph id, for the subset's cmap.
	 * @throws FontRefused When a glyph's data is malformed.
	 * @throws \InvalidArgumentException When index 0 is not .notdef or a glyph id is out of range.
	 */
	public function subset( array $glyphs, array $code_points = array() ): string {
		if ( array() === $glyphs || 0 !== $glyphs[0] ) {
			throw new \InvalidArgumentException( 'A subset starts with .notdef (glyph 0).' );
		}
		$order = $glyphs;
		$first = array(); // Original id => its FIRST new id: where components point.
		foreach ( $order as $new => $old ) {
			if ( $old < 0 || $old >= $this->num_glyphs ) {
				throw new \InvalidArgumentException( 'Glyph ' . (int) $old . ' is not in the font.' );
			}
			if ( ! isset( $first[ $old ] ) ) {
				$first[ $old ] = $new;
			}
		}

		// Component closure: walk the list as it grows; appended components
		// are walked in turn, so nested composites resolve too.
		$data = array();
		for ( $new = 0; isset( $order[ $new ] ); ++$new ) {
			$bytes        = $this->outline( $order[ $new ] );
			$data[ $new ] = $bytes;
			foreach ( self::components( $bytes ) as $component ) {
				if ( $component[1] >= $this->num_glyphs ) {
					throw new FontRefused( FontRefused::MALFORMED, 'A composite glyph references a glyph outside the font.' );
				}
				if ( ! isset( $first[ $component[1] ] ) ) {
					$first[ $component[1] ] = count( $order );
					$order[]                = $component[1];
				}
			}
			if ( count( $order ) > 65535 ) {
				throw new FontRefused( FontRefused::MALFORMED, 'The subset would exceed 65535 glyphs.' );
			}
		}

		$glyf = '';
		$loca = '';
		$hmtx = '';
		foreach ( $order as $new => $old ) {
			$bytes = $data[ $new ];
			foreach ( self::components( $bytes ) as $component ) {
				$bytes = substr_replace( $bytes, pack( 'n', $first[ $component[1] ] ), $component[0], 2 );
			}
			$loca .= pack( 'N', strlen( $glyf ) );
			$glyf .= $bytes . str_repeat( "\0", ( 4 - strlen( $bytes ) % 4 ) % 4 );
			$hmtx .= pack( 'n', $this->advance( $old ) ) . pack( 'n', $this->lsb( $old ) & 0xFFFF );
		}
		$loca .= pack( 'N', strlen( $glyf ) );
		$count = count( $order );

		$head = $this->table( 'head' );
		$head = substr_replace( $head, "\0\0\0\0", 8, 4 ); // checkSumAdjustment, set below.
		$head = substr_replace( $head, pack( 'n', 1 ), 50, 2 ); // indexToLocFormat: long.
		$hhea = substr_replace( $this->table( 'hhea' ), pack( 'n', $count ), 34, 2 );
		$maxp = substr_replace( $this->table( 'maxp' ), pack( 'n', $count ), 4, 2 );

		$tables = array(
			'cmap' => self::cmap_format12( $code_points, $count ),
			'glyf' => $glyf,
			'head' => $head,
			'hhea' => $hhea,
			'hmtx' => $hmtx,
			'loca' => $loca,
			'maxp' => $maxp,
		);
		if ( isset( $this->tables['post'] ) && $this->tables['post'][1] >= 32 ) {
			$tables['post'] = pack( 'N', 0x00030000 ) . substr( $this->read( $this->tables['post'][0], 32 ), 4 );
		}
		foreach ( self::COPIED as $tag ) {
			if ( isset( $this->tables[ $tag ] ) && $this->tables[ $tag ][1] <= self::MAX_COPIED_TABLE ) {
				$tables[ $tag ] = $this->table( $tag );
			}
		}

		return self::assemble( $tables );
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * The (byte position, glyph id) of every component reference in a glyph's
	 * data; empty for a simple glyph. Bounds-checked: a component record
	 * running past the data is MALFORMED, never an out-of-range read.
	 *
	 * @return list<array{0:int,1:int}>
	 * @throws FontRefused When the composite records are truncated.
	 */
	public static function components( string $bytes ): array {
		if ( strlen( $bytes ) < 10 || self::i16( $bytes, 0 ) >= 0 ) {
			return array();
		}
		$found = array();
		$at    = 10;
		$len   = strlen( $bytes );
		do {
			if ( $at + 4 > $len ) {
				throw new FontRefused( FontRefused::MALFORMED, 'A composite glyph is truncated.' );
			}
			$flags   = self::u16( $bytes, $at );
			$found[] = array( $at + 2, self::u16( $bytes, $at + 2 ) );
			$at     += 4 + ( ( $flags & 0x0001 ) ? 4 : 2 );
			if ( $flags & 0x0008 ) {
				$at += 2;
			} elseif ( $flags & 0x0040 ) {
				$at += 4;
			} elseif ( $flags & 0x0080 ) {
				$at += 8;
			}
			if ( count( $found ) > 256 ) {
				throw new FontRefused( FontRefused::MALFORMED, 'A composite glyph has too many components.' );
			}
		} while ( $flags & 0x0020 );

		return $found;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// --- Reading ------------------------------------------------------------

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	private function read_directory(): void {
		$header  = $this->read( 0, 12 );
		$version = substr( $header, 0, 4 );
		if ( "\x00\x01\x00\x00" !== $version && 'true' !== $version ) {
			throw new FontRefused( FontRefused::NOT_TRUETYPE, 'Not a TrueType-outline font (collections, CFF/.otf and WOFF are not read).' );
		}
		$count = self::u16( $header, 4 );
		if ( $count < 1 || $count > 64 ) {
			throw new FontRefused( FontRefused::MALFORMED, 'Implausible table count.' );
		}
		$directory = $this->read( 12, 16 * $count );
		for ( $i = 0; $i < $count; ++$i ) {
			$tag    = substr( $directory, 16 * $i, 4 );
			$offset = self::u32( $directory, 16 * $i + 8 );
			$length = self::u32( $directory, 16 * $i + 12 );
			if ( $offset + $length > $this->size ) {
				throw new FontRefused( FontRefused::MALFORMED, 'A table points outside the file.' );
			}
			$this->tables[ $tag ] = array( $offset, $length );
		}
		foreach ( self::REQUIRED as $tag ) {
			if ( ! isset( $this->tables[ $tag ] ) ) {
				throw new FontRefused( 'cmap' === $tag ? FontRefused::NO_UNICODE_MAP : FontRefused::MALFORMED, 'The font has no ' . $tag . ' table.' );
			}
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	private function read_metrics(): void {
		$head = $this->table( 'head', 54 );
		$hhea = $this->table( 'hhea', 36 );
		$maxp = $this->table( 'maxp', 6 );

		$this->units_per_em = self::u16( $head, 18 );
		$this->bbox         = array( self::i16( $head, 36 ), self::i16( $head, 38 ), self::i16( $head, 40 ), self::i16( $head, 42 ) );
		$this->loca_long    = self::i16( $head, 50 );
		$this->ascent       = self::i16( $hhea, 4 );
		$this->descent      = self::i16( $hhea, 6 );
		$this->num_hmetrics = self::u16( $hhea, 34 );
		$this->num_glyphs   = self::u16( $maxp, 4 );
		$this->cap_height   = $this->ascent;

		if ( $this->units_per_em < 16 || $this->units_per_em > 16384 || $this->loca_long < 0 || $this->loca_long > 1
			|| $this->num_glyphs < 1 || $this->num_hmetrics < 1 || $this->num_hmetrics > $this->num_glyphs ) {
			throw new FontRefused( FontRefused::MALFORMED, 'Inconsistent head/hhea/maxp values.' );
		}
		$need_hmtx = 4 * $this->num_hmetrics + 2 * ( $this->num_glyphs - $this->num_hmetrics );
		$need_loca = ( $this->num_glyphs + 1 ) * ( $this->loca_long ? 4 : 2 );
		if ( $this->tables['hmtx'][1] < $need_hmtx || $this->tables['loca'][1] < $need_loca ) {
			throw new FontRefused( FontRefused::MALFORMED, 'The hmtx or loca table is too short for the glyph count.' );
		}

		if ( isset( $this->tables['post'] ) && $this->tables['post'][1] >= 16 ) {
			$post               = $this->table( 'post', 16 );
			$this->italic_angle = round( self::i32( $post, 4 ) / 65536, 2 );
			$this->fixed_pitch  = 0 !== self::u32( $post, 12 );
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	private function read_licence_and_names(): void {
		if ( isset( $this->tables['OS/2'] ) && $this->tables['OS/2'][1] >= 10 ) {
			$os2 = $this->table( 'OS/2', min( 96, $this->tables['OS/2'][1] ) );
			if ( strlen( $os2 ) >= 10 ) {
				$this->weight = self::u16( $os2, 4 );
				$fs_type      = self::u16( $os2, 8 );
				// Bit 1: restricted licence embedding. Bit 8: no subsetting.
				// Bit 9: bitmap embedding only. Each forbids what this writer does.
				if ( ( $fs_type & 0x000F ) === 0x0002 || ( $fs_type & 0x0100 ) || ( $fs_type & 0x0200 ) ) {
					throw new FontRefused( FontRefused::RESTRICTED, 'The font\'s licence bits (OS/2 fsType) do not allow embedding a subset of it.' );
				}
			}
			if ( strlen( $os2 ) >= 90 && self::u16( $os2, 0 ) >= 2 && self::i16( $os2, 88 ) > 0 ) {
				$this->cap_height = self::i16( $os2, 88 );
			}
		}

		if ( isset( $this->tables['fvar'] ) ) {
			$this->check_variable_default();
		}

		if ( isset( $this->tables['name'] ) && $this->tables['name'][1] >= 6 && $this->tables['name'][1] <= self::MAX_COPIED_TABLE ) {
			$name                  = $this->table( 'name' );
			$this->postscript_name = self::postscript_from( $name );
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * A variable font's `glyf` outlines are its DEFAULT instance. Accept it
	 * only when that default is the regular weight; otherwise refuse rather
	 * than print every character in Thin.
	 */
	private function check_variable_default(): void {
		$fvar = $this->table( 'fvar' );
		if ( strlen( $fvar ) < 16 ) {
			throw new FontRefused( FontRefused::MALFORMED, 'The fvar table is truncated.' );
		}
		$axes  = self::u16( $fvar, 4 );
		$count = self::u16( $fvar, 8 );
		$size  = self::u16( $fvar, 10 );
		for ( $i = 0; $i < $count; ++$i ) {
			$at = $axes + $i * $size;
			if ( $at + 20 > strlen( $fvar ) ) {
				throw new FontRefused( FontRefused::MALFORMED, 'The fvar table is truncated.' );
			}
			if ( 'wght' === substr( $fvar, $at, 4 ) ) {
				$default = self::i32( $fvar, $at + 8 ) / 65536;
				if ( $default < 350 || $default > 450 ) {
					throw new FontRefused( FontRefused::VARIABLE_DEFAULT, 'A variable font whose default weight is ' . (int) $default . ', not regular; use its static Regular instance.' );
				}
			}
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/** nameID 6 (PostScript name), Windows UTF-16 first, then Mac Roman; filtered to a safe PDF name. */
	private static function postscript_from( string $name ): string {
		$count     = self::u16( $name, 2 );
		$storage   = self::u16( $name, 4 );
		$found     = '';
		$length_of = strlen( $name );
		for ( $i = 0; $i < $count && 6 + 12 * ( $i + 1 ) <= $length_of; ++$i ) {
			$at       = 6 + 12 * $i;
			$platform = self::u16( $name, $at );
			$id       = self::u16( $name, $at + 6 );
			$length   = self::u16( $name, $at + 8 );
			$offset   = $storage + self::u16( $name, $at + 10 );
			if ( 6 !== $id || $offset + $length > strlen( $name ) ) {
				continue;
			}
			$raw = substr( $name, $offset, $length );
			if ( 3 === $platform || 0 === $platform ) {
				$found = (string) mb_convert_encoding( $raw, 'UTF-8', 'UTF-16BE' );
				break;
			}
			if ( 1 === $platform && '' === $found ) {
				$found = $raw;
			}
		}
		$safe = substr( (string) preg_replace( '/[^A-Za-z0-9-]/', '', $found ), 0, 40 );

		return '' === $safe ? 'Embedded' : $safe;
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/** Picks the best Unicode subtable: full-repertoire format 12 first, then BMP format 4. */
	private function read_cmap(): void {
		$base   = $this->tables['cmap'][0];
		$header = $this->read( $base, 4 );
		$count  = self::u16( $header, 2 );
		if ( $count < 1 || $count > 64 ) {
			throw new FontRefused( FontRefused::MALFORMED, 'Implausible cmap subtable count.' );
		}
		$records = $this->read( $base + 4, 8 * $count );
		$ranked  = array();
		for ( $i = 0; $i < $count; ++$i ) {
			$platform = self::u16( $records, 8 * $i );
			$encoding = self::u16( $records, 8 * $i + 2 );
			$offset   = self::u32( $records, 8 * $i + 4 );
			if ( $offset + 8 > $this->tables['cmap'][1] ) {
				continue;
			}
			$format = self::u16( $this->read( $base + $offset, 2 ), 0 );
			if ( 12 === $format && ( ( 3 === $platform && 10 === $encoding ) || 0 === $platform ) ) {
				$ranked[ 3 === $platform ? 0 : 1 ] = array( $offset, 12 );
			} elseif ( 4 === $format && ( ( 3 === $platform && 1 === $encoding ) || 0 === $platform ) ) {
				$ranked[ 3 === $platform ? 2 : 3 ] = array( $offset, 4 );
			}
		}
		if ( array() === $ranked ) {
			throw new FontRefused( FontRefused::NO_UNICODE_MAP, 'The font has no Unicode character map (format 4 or 12).' );
		}
		ksort( $ranked );
		$best   = reset( $ranked );
		$start  = $base + $best[0];
		$length = 12 === $best[1] ? self::u32( $this->read( $start + 4, 4 ), 0 ) : self::u16( $this->read( $start + 2, 2 ), 0 );
		if ( $length < 16 || $length > self::MAX_CMAP_BYTES || $best[0] + $length > $this->tables['cmap'][1] ) {
			throw new FontRefused( FontRefused::MALFORMED, 'The cmap subtable length is out of bounds.' );
		}
		$this->cmap        = $this->read( $start, $length );
		$this->cmap_format = $best[1];

		if ( 12 === $this->cmap_format && 16 + 12 * self::u32( $this->cmap, 12 ) > $length ) {
			throw new FontRefused( FontRefused::MALFORMED, 'The format 12 cmap is truncated.' );
		}
		if ( 4 === $this->cmap_format && 16 + 4 * self::u16( $this->cmap, 6 ) > $length ) {
			throw new FontRefused( FontRefused::MALFORMED, 'The format 4 cmap is truncated.' );
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	private function lookup_format12( int $code_point ): int {
		$low  = 0;
		$high = self::u32( $this->cmap, 12 ) - 1;
		while ( $low <= $high ) {
			$mid   = ( $low + $high ) >> 1;
			$at    = 16 + 12 * $mid;
			$first = self::u32( $this->cmap, $at );
			$last  = self::u32( $this->cmap, $at + 4 );
			if ( $code_point < $first ) {
				$high = $mid - 1;
			} elseif ( $code_point > $last ) {
				$low = $mid + 1;
			} else {
				return self::u32( $this->cmap, $at + 8 ) + $code_point - $first;
			}
		}

		return 0;
	}

	private function lookup_format4( int $code_point ): int {
		if ( $code_point > 0xFFFF ) {
			return 0;
		}
		$segments = self::u16( $this->cmap, 6 ) >> 1;
		$ends     = 14;
		$starts   = 16 + 2 * $segments;
		$deltas   = $starts + 2 * $segments;
		$ranges   = $deltas + 2 * $segments;
		$low      = 0;
		$high     = $segments - 1;
		while ( $low < $high ) {
			$mid = ( $low + $high ) >> 1;
			if ( self::u16( $this->cmap, $ends + 2 * $mid ) < $code_point ) {
				$low = $mid + 1;
			} else {
				$high = $mid;
			}
		}
		$segment = $low;
		if ( self::u16( $this->cmap, $ends + 2 * $segment ) < $code_point || self::u16( $this->cmap, $starts + 2 * $segment ) > $code_point ) {
			return 0;
		}
		$delta = self::u16( $this->cmap, $deltas + 2 * $segment );
		$range = self::u16( $this->cmap, $ranges + 2 * $segment );
		if ( 0 === $range ) {
			return ( $code_point + $delta ) & 0xFFFF;
		}
		$at = $ranges + 2 * $segment + $range + 2 * ( $code_point - self::u16( $this->cmap, $starts + 2 * $segment ) );
		if ( $at + 2 > strlen( $this->cmap ) ) {
			return 0;
		}
		$glyph = self::u16( $this->cmap, $at );

		return 0 === $glyph ? 0 : ( $glyph + $delta ) & 0xFFFF;
	}

	/** Advance width in font units. */
	private function advance( int $glyph ): int {
		$index = min( $glyph, $this->num_hmetrics - 1 );

		return self::u16( $this->read( $this->tables['hmtx'][0] + 4 * $index, 2 ), 0 );
	}

	/** Left side bearing in font units. */
	private function lsb( int $glyph ): int {
		$at = $glyph < $this->num_hmetrics
			? 4 * $glyph + 2
			: 4 * $this->num_hmetrics + 2 * ( $glyph - $this->num_hmetrics );

		return self::i16( $this->read( $this->tables['hmtx'][0] + $at, 2 ), 0 );
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * A glyph's outline bytes as stored in `glyf` (empty for a glyph with no
	 * outline, such as space). Bounds-checked against `loca` and `glyf`.
	 *
	 * @throws FontRefused When the outline range is invalid.
	 */
	public function outline( int $glyph ): string {
		if ( $glyph < 0 || $glyph >= $this->num_glyphs ) {
			throw new \InvalidArgumentException( 'Glyph ' . $glyph . ' is not in the font.' );
		}
		$loca = $this->tables['loca'][0];
		if ( $this->loca_long ) {
			$pair  = $this->read( $loca + 4 * $glyph, 8 );
			$start = self::u32( $pair, 0 );
			$end   = self::u32( $pair, 4 );
		} else {
			$pair  = $this->read( $loca + 2 * $glyph, 4 );
			$start = 2 * self::u16( $pair, 0 );
			$end   = 2 * self::u16( $pair, 2 );
		}
		if ( $end < $start || $end - $start > self::MAX_GLYPH_BYTES || $end > $this->tables['glyf'][1] ) {
			throw new FontRefused( FontRefused::MALFORMED, 'Glyph ' . $glyph . ' has an invalid outline range.' );
		}

		return $end === $start ? '' : $this->read( $this->tables['glyf'][0] + $start, $end - $start );
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/** A whole table (or its first $at_least bytes, which must exist). */
	private function table( string $tag, int $at_least = 0 ): string {
		if ( $this->tables[ $tag ][1] < $at_least ) {
			throw new FontRefused( FontRefused::MALFORMED, 'The ' . $tag . ' table is truncated.' );
		}

		return $this->read( $this->tables[ $tag ][0], $at_least > 0 ? $at_least : $this->tables[ $tag ][1] );
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/** Exactly $length bytes at $offset, or MALFORMED: never a short read taken as data. */
	private function read( int $offset, int $length ): string {
		if ( $length <= 0 ) {
			return '';
		}
		if ( $offset < 0 || $offset + $length > $this->size ) {
			throw new FontRefused( FontRefused::MALFORMED, 'A read runs past the end of the font file.' );
		}
		if ( null !== $this->bytes ) {
			return substr( $this->bytes, $offset, $length );
		}
		if ( null === $this->handle || 0 !== fseek( $this->handle, $offset ) ) {
			throw new FontRefused( FontRefused::MALFORMED, 'A read runs past the end of the font file.' );
		}
		$out  = '';
		$need = $length;
		while ( $need > 0 ) {
			$chunk = fread( $this->handle, $need ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- see fopen() above.
			if ( false === $chunk || '' === $chunk ) {
				throw new FontRefused( FontRefused::MALFORMED, 'The font file ended early.' );
			}
			$out  .= $chunk;
			$need -= strlen( $chunk );
		}

		return $out;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// --- Writing ------------------------------------------------------------

	/**
	 * An sfnt file from its tables: the directory in tag order, each table
	 * 4-byte aligned with its checksum, then head's checkSumAdjustment.
	 *
	 * @param array<string,string> $tables
	 */
	private static function assemble( array $tables ): string {
		ksort( $tables, SORT_STRING );
		$count    = count( $tables );
		$power    = 1;
		$selector = 0;
		while ( $power * 2 <= $count ) {
			$power *= 2;
			++$selector;
		}
		$directory = pack( 'Nnnnn', 0x00010000, $count, 16 * $power, $selector, 16 * $count - 16 * $power );
		$body      = '';
		$offset    = 12 + 16 * $count;
		$head_at   = 0;
		foreach ( $tables as $tag => $data ) {
			if ( 'head' === $tag ) {
				$head_at = $offset + strlen( $body );
			}
			$directory .= $tag . pack( 'NNN', self::checksum( $data ), $offset + strlen( $body ), strlen( $data ) );
			$body      .= $data . str_repeat( "\0", ( 4 - strlen( $data ) % 4 ) % 4 );
		}
		$file       = $directory . $body;
		$adjustment = ( 0xB1B0AFBA - self::checksum( $file ) ) & 0xFFFFFFFF;

		return substr_replace( $file, pack( 'N', $adjustment ), $head_at + 8, 4 );
	}

	/**
	 * A cmap table with one format 12 subtable (platform 3, encoding 10):
	 * sorted code points, consecutive runs of code points AND glyph ids merged
	 * into one group. Entries naming a glyph outside the subset are dropped.
	 *
	 * @param array<int,int> $code_points Code point => glyph id.
	 */
	private static function cmap_format12( array $code_points, int $count ): string {
		ksort( $code_points );
		$groups = array();
		foreach ( $code_points as $code_point => $glyph ) {
			if ( $glyph <= 0 || $glyph >= $count || $code_point < 0 || $code_point > 0x10FFFF ) {
				continue;
			}
			$last = count( $groups ) - 1;
			if ( $last >= 0 && $groups[ $last ][1] + 1 === $code_point && $groups[ $last ][2] + ( $code_point - $groups[ $last ][0] ) === $glyph ) {
				$groups[ $last ][1] = $code_point;
				continue;
			}
			$groups[] = array( $code_point, $code_point, $glyph );
		}
		$body = '';
		foreach ( $groups as $group ) {
			$body .= pack( 'NNN', $group[0], $group[1], $group[2] );
		}
		$subtable = pack( 'nnNNN', 12, 0, 16 + strlen( $body ), 0, count( $groups ) ) . $body;

		return pack( 'nnnnN', 0, 1, 3, 10, 12 ) . $subtable;
	}

	/** The OpenType table checksum: the sum of big-endian uint32 words, zero-padded, mod 2^32. */
	public static function checksum( string $data ): int {
		$data .= str_repeat( "\0", ( 4 - strlen( $data ) % 4 ) % 4 );
		$sum   = 0;
		$words = unpack( 'N*', $data );
		foreach ( is_array( $words ) ? $words : array() as $word ) {
			$sum = ( $sum + $word ) & 0xFFFFFFFF;
		}

		return $sum;
	}

	private static function u16( string $bytes, int $at ): int {
		return ( ord( $bytes[ $at ] ) << 8 ) | ord( $bytes[ $at + 1 ] );
	}

	private static function i16( string $bytes, int $at ): int {
		$value = self::u16( $bytes, $at );

		return $value >= 0x8000 ? $value - 0x10000 : $value;
	}

	private static function u32( string $bytes, int $at ): int {
		return ( ord( $bytes[ $at ] ) << 24 ) | ( ord( $bytes[ $at + 1 ] ) << 16 ) | ( ord( $bytes[ $at + 2 ] ) << 8 ) | ord( $bytes[ $at + 3 ] );
	}

	private static function i32( string $bytes, int $at ): int {
		$value = self::u32( $bytes, $at );

		return $value >= 0x80000000 ? $value - 0x100000000 : $value;
	}
}
