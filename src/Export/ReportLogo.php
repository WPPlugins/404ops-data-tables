<?php
/** @package Ops404DataTables */

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): ImageRefused carries a fixed reason code and a fixed English message; it is never rendered -- the admin surface maps the CODE to translated, escaped text.

namespace Ops404DataTables\Export;

use Ops404DataTables\Export\ImageRefused;
use Ops404DataTables\Export\ReportImage;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The report's logo (dt#29): a Media Library image an admin chose on the
 * Export tab, read from the SERVER'S OWN uploads directory and handed to the
 * writers as bytes (`ReportImage`).
 *
 * NO REMOTE FETCH, EVER: the attachment's file path comes from
 * `get_attached_file()`, must resolve (symlinks included) INSIDE the uploads
 * base directory and be a regular file of at most `ReportImage::MAX_BYTES`;
 * nothing is downloaded, and a URL is never read. A site whose media live
 * elsewhere (an offload plugin that removes local copies) gets no logo, and
 * the Export tab says the image cannot be used.
 *
 * ONLY JPEG AND PNG, CHECKED TWICE: the attachment's MIME type must be one
 * of the two (the save refuses anything else, `accepts()`), and the bytes
 * must pass `ReportImage`'s own reader at every export. A file that fails
 * at export time (replaced, damaged, too large) is left out of that
 * document rather than failing it; `state()` reports why on the tab.
 *
 * @since 3.28.0
 */
final class ReportLogo {

	/** The MIME types a logo may have. */
	public const TYPES = array( 'image/jpeg', 'image/png' );

	/**
	 * The attachment id to store for a submitted one: the id when it is a
	 * JPEG or PNG Media Library image, 0 (no logo) otherwise.
	 */
	public static function accepts( int $id ): int {
		if ( $id < 1 ) {
			return 0;
		}
		$post = get_post( $id );

		return null !== $post && 'attachment' === $post->post_type && in_array( (string) get_post_mime_type( $post ), self::TYPES, true ) ? $id : 0;
	}

	/**
	 * The table's logo, read and validated, with its alternate text; null
	 * when the table has none or it cannot be used.
	 *
	 * @return array{image:ReportImage,alt:string}|null
	 */
	public static function for_table( TableDef $table ): ?array {
		$id = Report::from_table( $table )['logo'];

		return 0 === $id ? null : self::load( $id );
	}

	/**
	 * Why a stored logo cannot be used (`ImageRefused` reason codes, plus
	 * `missing` and `not_local`), or null when it can.
	 */
	public static function state( int $id ): ?string {
		try {
			self::read( $id );
		} catch ( ImageRefused $refused ) {
			return $refused->reason();
		}

		return null;
	}

	/** @return array{image:ReportImage,alt:string}|null */
	public static function load( int $id ): ?array {
		try {
			return self::read( $id );
		} catch ( ImageRefused $refused ) {
			return null;
		}
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @return array{image:ReportImage,alt:string}
	 * @throws ImageRefused When the attachment cannot be used.
	 */
	private static function read( int $id ): array {
		if ( 0 === self::accepts( $id ) ) {
			throw new ImageRefused( 'missing', 'The logo is not a JPEG or PNG Media Library image.' );
		}
		$file    = (string) get_attached_file( $id );
		$uploads = wp_upload_dir( null, false );
		$base    = realpath( (string) $uploads['basedir'] );
		$path    = '' === $file ? false : realpath( $file );
		if ( false === $base || false === $path || ! str_starts_with( $path, trailingslashit( $base ) ) || ! is_file( $path ) ) {
			throw new ImageRefused( 'not_local', 'The logo file is not in the uploads directory.' );
		}
		$size = filesize( $path );
		if ( false === $size || $size > ReportImage::MAX_BYTES ) {
			throw new ImageRefused( ImageRefused::TOO_LARGE, 'The logo file is too large.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a bounded local file inside the uploads directory, verified above; never a URL.
		$bytes = file_get_contents( $path );
		if ( ! is_string( $bytes ) ) {
			throw new ImageRefused( 'not_local', 'The logo file could not be read.' );
		}
		$alt = get_post_meta( $id, '_wp_attachment_image_alt', true );
		$alt = is_string( $alt ) && '' !== trim( $alt ) ? $alt : get_the_title( $id );

		return array(
			'image' => ReportImage::from_bytes( $bytes ),
			'alt'   => wp_strip_all_tags( (string) $alt ),
		);
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
}
