<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): ImageRefused carries a fixed reason code and a fixed English message; it is never rendered -- the admin surface maps the CODE to translated, escaped text.

defined( 'ABSPATH' ) || exit;

/**
 * A report image -- the logo in a Word or PDF report's header (dt#29) --
 * read, validated and prepared from BYTES the caller supplies. Nothing here
 * fetches anything: the Pro add-on reads the file of a Media Library
 * attachment from the uploads directory and hands its bytes over.
 *
 * TWO FORMATS, BOTH READ HERE, NOTHING GUESSED:
 *
 *  - JPEG: the markers are walked to the frame header (SOF0, SOF1 or SOF2:
 *    baseline, extended and progressive Huffman JPEG, 8 bits, 1 or 3
 *    components). A PDF carries such a JPEG as-is (`/DCTDecode`), so the
 *    file's own bytes are the image stream. CMYK (Adobe-inverted in the
 *    wild, and outside a PDF/A sRGB output intent), 12-bit, lossless and
 *    arithmetic-coded JPEGs are REFUSED rather than drawn wrong.
 *  - PNG: every chunk's CRC is checked, IHDR validated (every colour type
 *    and bit depth the specification allows), PLTE/tRNS read, IDAT inflated
 *    to EXACTLY the size the header implies (`gzuncompress` with that bound:
 *    a decompression bomb stops at the bound). The PDF image then takes one
 *    of two honest paths:
 *      - the PLAIN case (no alpha, no tRNS, not interlaced, at most 8 bits):
 *        the IDAT bytes go into the PDF unchanged with `/FlateDecode` and the
 *        PNG predictors (`/DecodeParms << /Predictor 15 ... >>`), which is
 *        exactly how PDF was designed to carry them;
 *      - everything else (an alpha channel, tRNS transparency, Adam7
 *        interlacing, 16-bit samples): the rows are unfiltered and
 *        de-interlaced here, samples reduced to 8 bits, and the colour and
 *        the alpha written as two Flate streams -- the alpha as the image's
 *        `/SMask` (a soft mask: PDF 1.4, and allowed by PDF/A-2). An alpha
 *        that is opaque everywhere writes no mask.
 *
 * BOUNDS: at most MAX_BYTES of file and MAX_PIXELS pixels (MAX_SIDE per
 * side) -- a logo prints a few centimetres wide, and every export decodes
 * it, so the cost per export is bounded by these numbers.
 *
 * Pure and WordPress-free.
 *
 * @since 3.28.0
 */
final class ReportImage {

	public const JPEG = 'jpeg';
	public const PNG  = 'png';

	/** Largest image file read, in bytes. */
	public const MAX_BYTES = 2097152;

	/** Largest side, in pixels. */
	public const MAX_SIDE = 4000;

	/** Most pixels in all (1,000 x 1,000). */
	public const MAX_PIXELS = 1000000;

	private string $type;

	private string $bytes;

	private int $width;

	private int $height;

	/** JPEG components, or PNG colour type. */
	private int $components = 0;

	// PNG state.
	private int $depth = 8;

	private int $color_type = 0;

	private bool $interlaced = false;

	private string $palette = '';

	private ?string $trns = null;

	private string $idat = '';

	/** @var array{0:string,1:string|null}|null Decoded [colour samples, alpha samples] (decode path). */
	private ?array $decoded = null;

	private function __construct( string $type, string $bytes ) {
		$this->type  = $type;
		$this->bytes = $bytes;
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * Reads and validates an image.
	 *
	 * @throws ImageRefused With the reason it cannot be used.
	 */
	public static function from_bytes( string $bytes ): self {
		if ( strlen( $bytes ) > self::MAX_BYTES ) {
			throw new ImageRefused( ImageRefused::TOO_LARGE, 'The image file is larger than the report reads.' );
		}
		if ( str_starts_with( $bytes, "\xFF\xD8\xFF" ) ) {
			$image = new self( self::JPEG, $bytes );
			$image->read_jpeg();
		} elseif ( str_starts_with( $bytes, "\x89PNG\r\n\x1A\n" ) ) {
			$image = new self( self::PNG, $bytes );
			$image->read_png();
		} else {
			throw new ImageRefused( ImageRefused::NOT_IMAGE, 'The file is neither a JPEG nor a PNG image.' );
		}
		if ( $image->width < 1 || $image->height < 1 ) {
			throw new ImageRefused( ImageRefused::MALFORMED, 'The image has no size.' );
		}
		if ( $image->width > self::MAX_SIDE || $image->height > self::MAX_SIDE || $image->width * $image->height > self::MAX_PIXELS ) {
			throw new ImageRefused( ImageRefused::TOO_MANY_PIXELS, 'The image has more pixels than the report reads.' );
		}
		if ( self::PNG === $image->type ) {
			$image->check_png_data();
		}

		return $image;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	public function type(): string {
		return $this->type;
	}

	/** The file's own bytes (what a Word document stores as its media part). */
	public function bytes(): string {
		return $this->bytes;
	}

	public function width(): int {
		return $this->width;
	}

	public function height(): int {
		return $this->height;
	}

	/** The file extension a package part needs (`jpeg` or `png`). */
	public function extension(): string {
		return $this->type;
	}

	/** The media type (`image/jpeg` or `image/png`). */
	public function mime(): string {
		return 'image/' . $this->type;
	}

	/** Whether the PDF image needs a soft mask (a PNG with real transparency). */
	public function has_alpha(): bool {
		return null !== $this->pdf_decoded()[1];
	}

	/**
	 * The PDF image XObject: its dictionary entries (without /Length, which
	 * the writer measures, and without /Filter, named separately) and its
	 * stream data, plus the soft mask's when there is one. Streams are
	 * already encoded; the writer does not compress them again.
	 *
	 * @return array{dict:string,filter:string,data:string,smask:array{dict:string,filter:string,data:string}|null}
	 */
	public function pdf_xobject(): array {
		$head = '/Type /XObject /Subtype /Image /Width ' . $this->width . ' /Height ' . $this->height;
		if ( self::JPEG === $this->type ) {
			return array(
				'dict'   => $head . ' /ColorSpace /' . ( 1 === $this->components ? 'DeviceGray' : 'DeviceRGB' ) . ' /BitsPerComponent 8',
				'filter' => 'DCTDecode',
				'data'   => $this->bytes,
				'smask'  => null,
			);
		}
		if ( $this->plain_png() ) {
			$colors = 2 === $this->color_type ? 3 : 1;
			return array(
				'dict'   => $head . ' /ColorSpace ' . $this->pdf_color_space() . ' /BitsPerComponent ' . $this->depth
					. ' /DecodeParms << /Predictor 15 /Colors ' . $colors . ' /BitsPerComponent ' . $this->depth . ' /Columns ' . $this->width . ' >>',
				'filter' => 'FlateDecode',
				'data'   => $this->idat,
				'smask'  => null,
			);
		}
		list( $color, $alpha ) = $this->pdf_decoded();
		$smask                 = null;
		if ( null !== $alpha ) {
			$smask = array(
				'dict'   => '/Type /XObject /Subtype /Image /Width ' . $this->width . ' /Height ' . $this->height . ' /ColorSpace /DeviceGray /BitsPerComponent 8',
				'filter' => 'FlateDecode',
				'data'   => self::deflate( $alpha ),
			);
		}

		return array(
			'dict'   => $head . ' /ColorSpace ' . $this->pdf_color_space() . ' /BitsPerComponent 8',
			'filter' => 'FlateDecode',
			'data'   => self::deflate( $color ),
			'smask'  => $smask,
		);
	}

	/**
	 * The size the image is drawn at, in points, inside a box: its aspect
	 * ratio kept, as large as the box allows and never past it.
	 *
	 * @return array{0:float,1:float} Width and height in points.
	 */
	public function fit( float $max_width, float $max_height ): array {
		$scale = min( $max_width / $this->width, $max_height / $this->height );

		return array( round( $this->width * $scale, 2 ), round( $this->height * $scale, 2 ) );
	}

	// --- JPEG ---------------------------------------------------------------

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	private function read_jpeg(): void {
		$bytes  = $this->bytes;
		$length = strlen( $bytes );
		$at     = 2;
		while ( $at + 4 <= $length ) {
			if ( "\xFF" !== $bytes[ $at ] ) {
				throw new ImageRefused( ImageRefused::MALFORMED, 'A JPEG marker was expected.' );
			}
			$marker = ord( $bytes[ $at + 1 ] );
			if ( 0xFF === $marker ) {
				++$at; // Fill byte.
				continue;
			}
			if ( 0xD8 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) || 0x01 === $marker ) {
				$at += 2;
				continue;
			}
			if ( 0xD9 === $marker || 0xDA === $marker ) {
				break; // End of image or start of scan before any frame header.
			}
			$segment = self::u16( $bytes, $at + 2 );
			if ( $segment < 2 || $at + 2 + $segment > $length ) {
				throw new ImageRefused( ImageRefused::MALFORMED, 'A JPEG segment runs past the end of the file.' );
			}
			if ( $marker >= 0xC0 && $marker <= 0xCF && ! in_array( $marker, array( 0xC4, 0xC8, 0xCC ), true ) ) {
				if ( ! in_array( $marker, array( 0xC0, 0xC1, 0xC2 ), true ) ) {
					throw new ImageRefused( ImageRefused::UNSUPPORTED, 'Lossless and arithmetic-coded JPEGs are not supported.' );
				}
				if ( $segment < 8 ) {
					throw new ImageRefused( ImageRefused::MALFORMED, 'The JPEG frame header is truncated.' );
				}
				$precision        = ord( $bytes[ $at + 4 ] );
				$this->height     = self::u16( $bytes, $at + 5 );
				$this->width      = self::u16( $bytes, $at + 7 );
				$this->components = ord( $bytes[ $at + 9 ] );
				if ( 8 !== $precision ) {
					throw new ImageRefused( ImageRefused::UNSUPPORTED, 'Only 8-bit JPEGs are supported.' );
				}
				if ( 1 !== $this->components && 3 !== $this->components ) {
					throw new ImageRefused( ImageRefused::UNSUPPORTED, 'Only greyscale and RGB JPEGs are supported (not CMYK).' );
				}
				return;
			}
			$at += 2 + $segment;
		}

		throw new ImageRefused( ImageRefused::MALFORMED, 'The JPEG has no frame header.' );
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// --- PNG ----------------------------------------------------------------

	/** Valid bit depths per colour type (PNG specification, table 11.1). */
	private const PNG_DEPTHS = array(
		0 => array( 1, 2, 4, 8, 16 ),
		2 => array( 8, 16 ),
		3 => array( 1, 2, 4, 8 ),
		4 => array( 8, 16 ),
		6 => array( 8, 16 ),
	);

	/** Samples per pixel per colour type. */
	private const PNG_CHANNELS = array(
		0 => 1,
		2 => 3,
		3 => 1,
		4 => 2,
		6 => 4,
	);

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	private function read_png(): void {
		$bytes  = $this->bytes;
		$length = strlen( $bytes );
		$at     = 8;
		$header = false;
		$ended  = false;
		while ( $at + 12 <= $length ) {
			$size = self::u32( $bytes, $at );
			$type = substr( $bytes, $at + 4, 4 );
			if ( $size > $length - $at - 12 ) {
				throw new ImageRefused( ImageRefused::MALFORMED, 'A PNG chunk runs past the end of the file.' );
			}
			$data = (string) substr( $bytes, $at + 8, $size );
			if ( crc32( $type . $data ) !== self::u32( $bytes, $at + 8 + $size ) ) {
				throw new ImageRefused( ImageRefused::MALFORMED, 'A PNG chunk fails its checksum.' );
			}
			$at += 12 + $size;
			if ( ! $header && 'IHDR' !== $type ) {
				throw new ImageRefused( ImageRefused::MALFORMED, 'The PNG does not start with its header.' );
			}
			switch ( $type ) {
				case 'IHDR':
					if ( 13 !== $size || $header ) {
						throw new ImageRefused( ImageRefused::MALFORMED, 'The PNG header is malformed.' );
					}
					$header           = true;
					$this->width      = self::u32( $data, 0 );
					$this->height     = self::u32( $data, 4 );
					$this->depth      = ord( $data[8] );
					$this->color_type = ord( $data[9] );
					if ( ! in_array( $this->depth, self::PNG_DEPTHS[ $this->color_type ] ?? array(), true ) || "\0\0" !== substr( $data, 10, 2 ) || ord( $data[12] ) > 1 ) {
						throw new ImageRefused( ImageRefused::MALFORMED, 'The PNG header names an invalid format.' );
					}
					$this->interlaced = 1 === ord( $data[12] );
					break;
				case 'PLTE':
					if ( 0 === $size || 0 !== $size % 3 || $size > 768 ) {
						throw new ImageRefused( ImageRefused::MALFORMED, 'The PNG palette is malformed.' );
					}
					$this->palette = $data;
					break;
				case 'tRNS':
					$this->trns = $data;
					break;
				case 'IDAT':
					$this->idat .= $data;
					break;
				case 'IEND':
					$ended = true;
					break 2;
				default:
					if ( 0 === ( ord( $type[0] ) & 0x20 ) ) {
						throw new ImageRefused( ImageRefused::UNSUPPORTED, 'The PNG has a critical chunk this reader does not know.' );
					}
			}
		}
		if ( ! $header || ! $ended || '' === $this->idat ) {
			throw new ImageRefused( ImageRefused::MALFORMED, 'The PNG is truncated.' );
		}
		if ( 3 === $this->color_type && '' === $this->palette ) {
			throw new ImageRefused( ImageRefused::MALFORMED, 'A palette PNG has no palette.' );
		}
		$this->components = $this->color_type;
		if ( null !== $this->trns ) {
			$valid = ( 0 === $this->color_type && 2 === strlen( $this->trns ) )
				|| ( 2 === $this->color_type && 6 === strlen( $this->trns ) )
				|| ( 3 === $this->color_type && strlen( $this->trns ) <= strlen( $this->palette ) / 3 );
			if ( ! $valid ) {
				throw new ImageRefused( ImageRefused::MALFORMED, 'The PNG transparency chunk is malformed.' );
			}
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/** Inflates once to prove the data is the exact size the header implies. */
	private function check_png_data(): void {
		$this->inflate();
		if ( $this->plain_png() ) {
			return;
		}
		$this->pdf_decoded();
	}

	/** The PNG case whose IDAT a PDF can carry unchanged with PNG predictors. */
	private function plain_png(): bool {
		return self::PNG === $this->type && ! $this->interlaced && $this->depth <= 8 && null === $this->trns && in_array( $this->color_type, array( 0, 2, 3 ), true );
	}

	private function pdf_color_space(): string {
		if ( 3 === $this->color_type ) {
			return '[/Indexed /DeviceRGB ' . ( strlen( $this->palette ) / 3 - 1 ) . ' <' . strtoupper( bin2hex( $this->palette ) ) . '>]';
		}

		return in_array( $this->color_type, array( 2, 6 ), true ) ? '/DeviceRGB' : '/DeviceGray';
	}

	/** Bytes per pixel for filtering (at least 1), and bytes per row of a given width. */
	private function bpp(): int {
		return max( 1, intdiv( self::PNG_CHANNELS[ $this->color_type ] * $this->depth, 8 ) );
	}

	private function row_bytes( int $width ): int {
		return intdiv( $width * self::PNG_CHANNELS[ $this->color_type ] * $this->depth + 7, 8 );
	}

	/**
	 * The Adam7 passes: [x start, y start, x step, y step], or the one
	 * whole-image "pass" when the PNG is not interlaced.
	 *
	 * @return list<array{0:int,1:int,2:int,3:int}>
	 */
	private function passes(): array {
		if ( ! $this->interlaced ) {
			return array( array( 0, 0, 1, 1 ) );
		}

		return array( array( 0, 0, 8, 8 ), array( 4, 0, 8, 8 ), array( 0, 4, 4, 8 ), array( 2, 0, 4, 4 ), array( 0, 2, 2, 4 ), array( 1, 0, 2, 2 ), array( 0, 1, 1, 2 ) );
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/** The inflated (still filtered) data, exactly the size the header implies. */
	private function inflate(): string {
		$expected = 0;
		foreach ( $this->passes() as $pass ) {
			$columns = intdiv( $this->width - $pass[0] + $pass[2] - 1, $pass[2] );
			$rows    = intdiv( $this->height - $pass[1] + $pass[3] - 1, $pass[3] );
			if ( $columns > 0 && $rows > 0 ) {
				$expected += $rows * ( 1 + $this->row_bytes( $columns ) );
			}
		}
		// The bound stops a decompression bomb at the size the header implies.
		$raw = @gzuncompress( $this->idat, $expected + 1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a damaged or oversized stream is refused below.
		if ( ! is_string( $raw ) || strlen( $raw ) !== $expected ) {
			throw new ImageRefused( ImageRefused::MALFORMED, 'The PNG image data is damaged or not the size its header states.' );
		}

		return $raw;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * The decode path: colour samples (8 bits each; palette indices for a
	 * palette image) and alpha samples (null when every pixel is opaque).
	 *
	 * @return array{0:string,1:string|null}
	 */
	private function pdf_decoded(): array {
		if ( null !== $this->decoded ) {
			return $this->decoded;
		}
		if ( self::PNG !== $this->type || $this->plain_png() ) {
			$this->decoded = array( '', null );
			return $this->decoded;
		}
		$raw      = $this->inflate();
		$channels = self::PNG_CHANNELS[ $this->color_type ];
		$out_ch   = in_array( $this->color_type, array( 2, 6 ), true ) ? 3 : 1;
		$pixels   = $this->width * $this->height;
		$color    = str_repeat( "\0", $pixels * $out_ch );
		$alpha    = str_repeat( "\xFF", $pixels );
		$opaque   = true;
		$max      = ( 1 << $this->depth ) - 1;
		$key      = null;
		if ( null !== $this->trns && 3 !== $this->color_type ) {
			$key   = array();
			$bytes = strlen( $this->trns );
			for ( $i = 0; $i < $bytes; $i += 2 ) {
				$key[] = self::u16( $this->trns, $i );
			}
		}
		$offset = 0;
		foreach ( $this->passes() as $pass ) {
			$columns = intdiv( $this->width - $pass[0] + $pass[2] - 1, $pass[2] );
			$rows    = intdiv( $this->height - $pass[1] + $pass[3] - 1, $pass[3] );
			if ( $columns < 1 || $rows < 1 ) {
				continue;
			}
			$stride  = $this->row_bytes( $columns );
			$data    = self::unfilter( $raw, $offset, $rows, $stride, $this->bpp() );
			$offset += $rows * ( 1 + $stride );
			for ( $row = 0; $row < $rows; ++$row ) {
				$line = substr( $data, $row * $stride, $stride );
				$y    = $pass[1] + $row * $pass[3];
				for ( $column = 0; $column < $columns; ++$column ) {
					$x       = $pass[0] + $column * $pass[2];
					$samples = array();
					for ( $c = 0; $c < $channels; ++$c ) {
						$samples[] = self::sample( $line, $column * $channels + $c, $this->depth );
					}
					$at = $y * $this->width + $x;
					if ( 3 === $this->color_type ) {
						$color[ $at ] = chr( $samples[0] );
						$a            = null !== $this->trns && $samples[0] < strlen( $this->trns ) ? ord( $this->trns[ $samples[0] ] ) : 255;
					} else {
						$a = 255;
						if ( null !== $key && array_slice( $key, 0, $out_ch ) === $samples ) {
							$a = 0;
						}
						if ( 4 === $this->color_type || 6 === $this->color_type ) {
							$a = self::to8( $samples[ $channels - 1 ], $this->depth, $max );
						}
						for ( $c = 0; $c < $out_ch; ++$c ) {
							$color[ $at * $out_ch + $c ] = chr( self::to8( $samples[ $c ], $this->depth, $max ) );
						}
					}
					if ( 255 !== $a ) {
						$alpha[ $at ] = chr( $a );
						$opaque       = false;
					}
				}
			}
		}
		$this->decoded = array( $color, $opaque ? null : $alpha );

		return $this->decoded;
	}

	/** A sample scaled to 8 bits: 16-bit keeps its high byte, low depths stretch to 0..255. */
	private static function to8( int $sample, int $depth, int $max ): int {
		if ( 16 === $depth ) {
			return $sample >> 8;
		}

		return 8 === $depth ? $sample : intdiv( $sample * 255, $max );
	}

	/** Sample number $index of an unfiltered row at a bit depth. */
	private static function sample( string $line, int $index, int $depth ): int {
		if ( 8 === $depth ) {
			return ord( $line[ $index ] );
		}
		if ( 16 === $depth ) {
			return ( ord( $line[ 2 * $index ] ) << 8 ) | ord( $line[ 2 * $index + 1 ] );
		}
		$bit   = $index * $depth;
		$byte  = ord( $line[ $bit >> 3 ] );
		$shift = 8 - $depth - ( $bit & 7 );

		return ( $byte >> $shift ) & ( ( 1 << $depth ) - 1 );
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * Undoes the PNG row filters (None, Sub, Up, Average, Paeth) for one
	 * pass: $rows rows of $stride bytes, each preceded by its filter byte.
	 */
	private static function unfilter( string $raw, int $offset, int $rows, int $stride, int $bpp ): string {
		$out   = '';
		$prior = str_repeat( "\0", $stride );
		for ( $row = 0; $row < $rows; ++$row ) {
			$filter  = ord( $raw[ $offset ] );
			$line    = substr( $raw, $offset + 1, $stride );
			$offset += 1 + $stride;
			if ( $filter > 4 ) {
				throw new ImageRefused( ImageRefused::MALFORMED, 'The PNG uses an unknown row filter.' );
			}
			if ( 0 !== $filter ) {
				for ( $i = 0; $i < $stride; ++$i ) {
					$left = $i >= $bpp ? ord( $line[ $i - $bpp ] ) : 0;
					$up   = ord( $prior[ $i ] );
					switch ( $filter ) {
						case 1:
							$add = $left;
							break;
						case 2:
							$add = $up;
							break;
						case 3:
							$add = ( $left + $up ) >> 1;
							break;
						default:
							$corner = $i >= $bpp ? ord( $prior[ $i - $bpp ] ) : 0;
							$p      = $left + $up - $corner;
							$pa     = abs( $p - $left );
							$pb     = abs( $p - $up );
							$pc     = abs( $p - $corner );
							$add    = ( $pa <= $pb && $pa <= $pc ) ? $left : ( $pb <= $pc ? $up : $corner );
					}
					$line[ $i ] = chr( ( ord( $line[ $i ] ) + $add ) & 0xFF );
				}
			}
			$out  .= $line;
			$prior = $line;
		}

		return $out;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	private static function deflate( string $data ): string {
		$deflated = gzcompress( $data, 6 );
		if ( false === $deflated ) {
			throw new \RuntimeException( 'Image compression failed.' );
		}

		return $deflated;
	}

	private static function u16( string $bytes, int $at ): int {
		return ( ord( $bytes[ $at ] ) << 8 ) | ord( $bytes[ $at + 1 ] );
	}

	private static function u32( string $bytes, int $at ): int {
		return ( ord( $bytes[ $at ] ) << 24 ) | ( ord( $bytes[ $at + 1 ] ) << 16 ) | ( ord( $bytes[ $at + 2 ] ) << 8 ) | ord( $bytes[ $at + 3 ] );
	}
}
