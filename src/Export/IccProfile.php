<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * An sRGB ICC colour profile, GENERATED here (dt#29, PDF/A's OutputIntent).
 *
 * A PDF/A file must say what its device colours mean: an OutputIntent with
 * an embedded ICC profile. The usual answer is to bundle a vendor's sRGB
 * profile file -- whose licence then has to be checked and carried. This
 * class needs neither: an ICC version 2 display ("mntr") profile for sRGB is
 * a small, fully specified structure, and every number in it is published
 * colorimetry, not anyone's creative work:
 *
 *  - the PCS illuminant and media white point are D50 (ICC.1 fixed values);
 *  - the red, green and blue colorants are the IEC 61966-2-1 primaries
 *    (with the D65 white) chromatically adapted to D50 by the Bradford
 *    transform, as the ICC specification requires -- the same three columns
 *    every sRGB profile carries, to four decimal places;
 *  - each channel's tone curve is the IEC 61966-2-1 transfer function
 *    sampled at 1024 points (`curv`, the version 2 curve type).
 *
 * The bytes are a pure function of those constants (a fixed creation date,
 * no profile ID -- version 2 has none), so every PDF/A export embeds the
 * same profile. Structure: the 128-byte header, the tag table, and nine
 * tags (`desc`, `cprt`, `wtpt`, `rXYZ`/`gXYZ`/`bXYZ`, `rTRC`/`gTRC`/`bTRC`,
 * the three curves sharing one data block, which ICC.1 allows), each
 * 4-byte aligned. `IccProfileTest` reads it back field by field; the
 * profile was also cross-checked once against LittleCMS (Pillow's
 * ImageCms), which opens it and maps sRGB colours through it unchanged to
 * within a unit. A full PDF/A validator (veraPDF) was not available where
 * this was built -- see docs/pdf-export.md.
 *
 * Pure and WordPress-free.
 *
 * @since 3.28.0
 */
final class IccProfile {

	/** The profile's description, which PDF/A's OutputIntent also names. */
	public const DESCRIPTION = 'sRGB IEC61966-2.1';

	/** Curve samples per channel. */
	private const CURVE_POINTS = 1024;

	/** D50, as ICC.1 fixes it in s15Fixed16 (0.9642, 1.0, 0.8249). */
	private const D50 = array( 0x0000F6D6, 0x00010000, 0x0000D32D );

	/** The sRGB colorants, Bradford-adapted to D50 (columns X, Y, Z per primary). */
	private const COLORANTS = array(
		'rXYZ' => array( 0.4361, 0.2225, 0.0139 ),
		'gXYZ' => array( 0.3851, 0.7169, 0.0971 ),
		'bXYZ' => array( 0.1431, 0.0606, 0.7141 ),
	);

	/** The profile's bytes. */
	public static function srgb(): string {
		$curve = 'curv' . "\0\0\0\0" . pack( 'N', self::CURVE_POINTS );
		for ( $i = 0; $i < self::CURVE_POINTS; ++$i ) {
			$x      = $i / ( self::CURVE_POINTS - 1 );
			$y      = $x <= 0.04045 ? $x / 12.92 : ( ( $x + 0.055 ) / 1.055 ) ** 2.4;
			$curve .= pack( 'n', (int) round( $y * 65535 ) );
		}

		$ascii = self::DESCRIPTION . "\0";
		$desc  = 'desc' . "\0\0\0\0" . pack( 'N', strlen( $ascii ) ) . $ascii
			. pack( 'N', 0 ) . pack( 'N', 0 ) // Unicode language code and count: none.
			. pack( 'n', 0 ) . "\0" . str_repeat( "\0", 67 ); // ScriptCode code, count and its 67-byte field.

		$tags = array(
			'desc' => $desc,
			'cprt' => "text\0\0\0\0No copyright, use freely\0",
			'wtpt' => self::xyz( self::D50 ),
		);
		foreach ( self::COLORANTS as $tag => $xyz ) {
			$tags[ $tag ] = self::xyz( array_map( static fn( float $v ): int => (int) round( $v * 65536 ), $xyz ) );
		}

		// Tag table: the three TRC tags share one block.
		$order   = array( 'desc', 'cprt', 'wtpt', 'rXYZ', 'gXYZ', 'bXYZ', 'rTRC', 'gTRC', 'bTRC' );
		$offset  = 128 + 4 + 12 * count( $order );
		$data    = '';
		$entries = '';
		$placed  = array();
		foreach ( $order as $signature ) {
			$block = str_ends_with( $signature, 'TRC' ) ? 'TRC' : $signature;
			$bytes = 'TRC' === $block ? $curve : ( $tags[ $signature ] ?? '' );
			if ( ! isset( $placed[ $block ] ) ) {
				$placed[ $block ] = $offset + strlen( $data );
				$data            .= $bytes . str_repeat( "\0", ( 4 - strlen( $bytes ) % 4 ) % 4 );
			}
			$entries .= $signature . pack( 'N', $placed[ $block ] ) . pack( 'N', strlen( $bytes ) );
		}
		$body = pack( 'N', count( $order ) ) . $entries . $data;
		$size = 128 + strlen( $body );

		$header = pack( 'N', $size )
			. "\0\0\0\0"                              // Preferred CMM: none.
			. pack( 'N', 0x02100000 )                 // Version 2.1.
			. 'mntrRGB XYZ '                          // Display class, RGB data, XYZ connection space.
			. pack( 'n6', 2026, 1, 1, 0, 0, 0 )       // A FIXED creation date: the bytes never change.
			. 'acsp'
			. pack( 'N2', 0, 0 )                      // Platform, flags.
			. pack( 'N2', 0, 0 )                      // Manufacturer, model.
			. str_repeat( "\0", 8 )                   // Attributes.
			. pack( 'N', 0 )                          // Perceptual intent.
			. self::xyz_values( self::D50 )           // The PCS illuminant.
			. "\0\0\0\0"                              // Creator.
			. str_repeat( "\0", 16 + 28 );            // Profile ID (none in v2) and reserved bytes.

		return $header . $body;
	}

	/** @param array<int,int> $values */
	private static function xyz( array $values ): string {
		return 'XYZ ' . "\0\0\0\0" . self::xyz_values( $values );
	}

	/** @param array<int,int> $values */
	private static function xyz_values( array $values ): string {
		$out = '';
		foreach ( $values as $value ) {
			$out .= pack( 'N', $value & 0xFFFFFFFF );
		}

		return $out;
	}
}
