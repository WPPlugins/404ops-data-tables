<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Export;

use Ops404DataTables\Export\FontRefused;
use Ops404DataTables\Export\PdfFontStack;
use Ops404DataTables\Export\TrueTypeFont;

defined( 'ABSPATH' ) || exit;

/**
 * Which fonts the PDF export embeds (dt#20, Unicode PDF): the BUNDLED Noto
 * families, and at most ONE font the site's admin installed for the scripts
 * those do not cover.
 *
 * BUNDLED (in the standalone plugin, `assets/fonts/noto/`, SIL Open Font License 1.1 --
 * `OFL.txt` beside the files, credited in the readme): Noto Sans (Latin incl.
 * Vietnamese, Greek, Cyrillic), Noto Sans Hebrew and Noto Sans Arabic, each
 * regular and bold, pre-subset to those scripts with the OpenType layout
 * tables dropped (`bin/subset-pdf-fonts.sh` re-derives them from pinned,
 * checksummed upstream files). 445 KB on disk, 247 KB inside the zip. Nothing is downloaded at run time and nothing calls out.
 *
 * NOT BUNDLED: CJK. A Chinese, Japanese or Korean font is 10-20 MB per
 * weight -- more than the rest of the Pro zip together -- and only some sites
 * need one. So an admin INSTALLS one (`Admin\PdfFontSection`): a TrueType
 * file they upload, validated by `TrueTypeFont` before it is kept, stored
 * under uploads as `404ops-data-tables-pdf-fonts/<sha256>.ttf`, and recorded with
 * that checksum. Every export RE-VERIFIES the checksum before using the file:
 * a file replaced or damaged after the upload is not embedded (its characters
 * print as the counted `?` again) rather than trusted. A download-on-demand
 * from a pinned source was considered and DEFERRED: the OFL CJK fonts with
 * TrueType outlines that a pinned URL could serve (Google's Noto Sans
 * SC/TC/JP/KR) are variable fonts whose default instance is Thin, and
 * instancing them to Regular needs `gvar` delta application the reader does
 * not have. The static Regular instances Google Fonts' own download offers
 * are exactly what the upload accepts.
 *
 * FALLBACK ORDER (`PdfFontStack`): core fonts for Windows-1252, then Noto
 * Sans, Noto Sans Hebrew, Noto Sans Arabic, then the installed font.
 *
 * NEVER FATAL: a bundled font that fails to open (a damaged install) is
 * skipped, so the export degrades to counted `?` for those characters instead
 * of failing -- the substitution header still tells the truth.
 *
 * @since 3.21.0
 */
final class PdfFonts {

	/** The installed font's record: file, sha256, name, glyphs, bytes. Site-wide, not autoloaded. */
	public const OPTION = 'ops404_dt_pdf_font';

	/** The directory under uploads that holds the installed font. */
	public const DIR = '404ops-data-tables-pdf-fonts';

	/** The bundled faces, in fallback order: [regular, bold]. */
	public const BUNDLED = array(
		array( 'NotoSans-Regular.ttf', 'NotoSans-Bold.ttf' ),
		array( 'NotoSansHebrew-Regular.ttf', 'NotoSansHebrew-Bold.ttf' ),
		array( 'NotoSansArabic-Regular.ttf', 'NotoSansArabic-Bold.ttf' ),
	);

	/** The bundled fonts' directory (with a trailing slash). */
	public static function bundled_dir(): string {
		$file = defined( 'OPS404_DATA_TABLES_FILE' ) ? (string) constant( 'OPS404_DATA_TABLES_FILE' ) : dirname( __DIR__, 2 ) . '/404ops-data-tables.php';

		return trailingslashit( dirname( $file ) ) . 'assets/fonts/noto/';
	}

	/** The stack every PDF export draws with: bundled faces, then the installed font if it verifies. */
	public static function stack(): PdfFontStack {
		$faces = array();
		foreach ( self::BUNDLED as $pair ) {
			try {
				$faces[] = array( new TrueTypeFont( self::bundled_dir() . $pair[0] ), new TrueTypeFont( self::bundled_dir() . $pair[1] ) );
			} catch ( FontRefused $refused ) {
				continue;
			}
		}
		$installed = self::verified_font();
		if ( null !== $installed ) {
			$faces[] = array( $installed, null );
		}

		return new PdfFontStack( $faces );
	}

	/**
	 * The installed font's record, or null when none is installed.
	 *
	 * @return array{file:string,sha256:string,name:string,glyphs:int,bytes:int}|null
	 */
	public static function installed(): ?array {
		$record = get_option( self::OPTION, null );
		if ( ! is_array( $record ) || ! isset( $record['file'], $record['sha256'] ) || ! is_string( $record['file'] ) || ! is_string( $record['sha256'] )
			|| 1 !== preg_match( '/\A[0-9a-f]{64}\.ttf\z/', $record['file'] ) || $record['file'] !== $record['sha256'] . '.ttf' ) {
			return null;
		}

		return array(
			'file'   => $record['file'],
			'sha256' => $record['sha256'],
			'name'   => isset( $record['name'] ) && is_string( $record['name'] ) ? $record['name'] : '',
			'glyphs' => isset( $record['glyphs'] ) ? (int) $record['glyphs'] : 0,
			'bytes'  => isset( $record['bytes'] ) ? (int) $record['bytes'] : 0,
		);
	}

	/**
	 * The installed font, opened, ONLY if its file still has the checksum it
	 * was installed with; null otherwise (none installed, missing, changed,
	 * or no longer readable).
	 */
	public static function verified_font(): ?TrueTypeFont {
		$record = self::installed();
		if ( null === $record ) {
			return null;
		}
		$path = self::directory() . $record['file'];
		if ( ! is_file( $path ) || hash_file( 'sha256', $path ) !== $record['sha256'] ) {
			return null;
		}
		try {
			return new TrueTypeFont( $path );
		} catch ( FontRefused $refused ) {
			return null;
		}
	}

	/**
	 * The installed font's state for the admin surface: `none`, `ok`, or
	 * `changed` (the file is missing or no longer matches its checksum).
	 */
	public static function state(): string {
		if ( null === self::installed() ) {
			return 'none';
		}

		return null === self::verified_font() ? 'changed' : 'ok';
	}

	/**
	 * Validates a font file without keeping it: the reason code of a refusal,
	 * or null when the file would be accepted. The upload handler calls this
	 * on PHP's temporary file BEFORE moving anything.
	 */
	public static function refusal( string $path ): ?string {
		try {
			$font = new TrueTypeFont( $path );
		} catch ( FontRefused $refused ) {
			return $refused->reason();
		}

		return $font->glyph_count() < 2 ? FontRefused::MALFORMED : null;
	}

	/**
	 * Adopts a font file that already sits in the fonts directory under its
	 * checksum name as THE installed font: re-validates it, re-hashes it,
	 * records it, and deletes the previously installed file. Returns the
	 * record, or a refusal reason (and the file is deleted: a refused file is
	 * never left behind).
	 *
	 * @return array{record?:array{file:string,sha256:string,name:string,glyphs:int,bytes:int},error?:string}
	 */
	public static function adopt( string $path ): array {
		$sha256 = (string) hash_file( 'sha256', $path );
		if ( realpath( dirname( $path ) ) !== realpath( self::directory() ) || basename( $path ) !== $sha256 . '.ttf' ) {
			wp_delete_file( $path );
			return array( 'error' => FontRefused::MALFORMED );
		}
		try {
			$font = new TrueTypeFont( $path );
		} catch ( FontRefused $refused ) {
			wp_delete_file( $path );
			return array( 'error' => $refused->reason() );
		}

		$previous = self::installed();
		$record   = array(
			'file'   => $sha256 . '.ttf',
			'sha256' => $sha256,
			'name'   => $font->postscript_name(),
			'glyphs' => $font->glyph_count(),
			'bytes'  => (int) filesize( $path ),
		);
		update_option( self::OPTION, $record, false );
		if ( null !== $previous && $previous['file'] !== $record['file'] ) {
			wp_delete_file( self::directory() . $previous['file'] );
		}

		return array( 'record' => $record );
	}

	/** Removes the installed font: its file and its record. */
	public static function remove(): void {
		$record = self::installed();
		if ( null !== $record ) {
			wp_delete_file( self::directory() . $record['file'] );
		}
		delete_option( self::OPTION );
	}

	/**
	 * Pro uninstall: the installed font, every file in the fonts directory
	 * (only this class ever writes there), the directory and the record.
	 */
	public static function uninstall(): void {
		$uploads = wp_upload_dir( null, false );
		$dir     = trailingslashit( (string) $uploads['basedir'] ) . self::DIR . '/';
		if ( is_dir( $dir ) ) {
			$paths = glob( $dir . '*' );
			foreach ( is_array( $paths ) ? $paths : array() as $path ) {
				if ( is_file( $path ) ) {
					wp_delete_file( $path );
				}
			}
			// A directory something else wrote into is left (rmdir fails quietly), never an error at uninstall.
			@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- removing this class's own, now empty, directory at uninstall.
		}
		delete_option( self::OPTION );
	}

	/**
	 * The fonts directory under uploads (trailing slash), created on demand
	 * with an empty index.php so the server never lists it.
	 */
	public static function directory(): string {
		$uploads = wp_upload_dir( null, false );
		$dir     = trailingslashit( (string) $uploads['basedir'] ) . self::DIR . '/';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( is_dir( $dir ) && ! is_file( $dir . 'index.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a fixed, empty directory-listing guard in a directory this class owns.
			file_put_contents( $dir . 'index.php', "<?php\n// Silence is golden.\n" );
		}

		return $dir;
	}
}
