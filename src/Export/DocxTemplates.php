<?php
/**
 * Private storage for report templates.
 *
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

use Ops404DataTables\Support\SecretStore;

defined( 'ABSPATH' ) || exit;

/**
 * One validated Word template per site. Only encrypted bytes are written to
 * uploads, using a random filename and a directory-level HTTP deny rule.
 * The option holds the metadata and the checksum of the original template.
 *
 * @since 3.28.0
 */
final class DocxTemplates {

	public const OPTION = 'ops404_dt_docx_template';
	public const DIR    = '404ops-data-tables-docx-templates';

	/**
	 * Read metadata for the installed template.
	 *
	 * @return array{file:string,sha256:string,bytes:int,summary:string}|null
	 */
	public static function installed(): ?array {
		$record = get_option( self::OPTION, null );
		if ( ! is_array( $record ) || ! is_string( $record['file'] ?? null ) || ! is_string( $record['sha256'] ?? null )
			|| 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $record['sha256'] )
			|| ( $record['file'] !== $record['sha256'] . '.dotx' && 1 !== preg_match( '/\A[0-9a-f]{64}\.enc\z/', $record['file'] ) ) ) {
			return null;
		}

		return array(
			'file'    => $record['file'],
			'sha256'  => $record['sha256'],
			'bytes'   => isset( $record['bytes'] ) ? (int) $record['bytes'] : 0,
			'summary' => isset( $record['summary'] ) && is_string( $record['summary'] ) ? $record['summary'] : '',
		);
	}

	/** Migrate the known legacy file after an upgrade, preserving opted-in reports. */
	public static function migrate(): void {
		$record = self::installed();
		if ( null === $record || ! str_ends_with( $record['file'], '.dotx' ) ) {
			return;
		}

		self::with_store(
			static function ( string $dir, \WP_Filesystem_Direct $fs ): array {
				$record = self::installed();
				if ( null === $record || ! str_ends_with( $record['file'], '.dotx' ) ) {
					return array();
				}

				try {
					$bytes = self::read_file( $dir . $record['file'], DocxTemplate::MAX_BYTES );
					if ( hash( 'sha256', $bytes ) === $record['sha256'] ) {
						return self::store( $dir, $fs, $bytes, DocxTemplate::from_bytes( $bytes ) );
					}
				} catch ( TemplateRefused $refused ) {
					return array();
				}
				return array();
			}
		);
	}

	/** The installed template, only if its ciphertext and original checksum are valid. */
	public static function verified_template(): ?DocxTemplate {
		$record = self::installed();
		$dir    = self::directory();
		if ( null === $record || '' === $dir || is_link( untrailingslashit( $dir ) ) || ! str_ends_with( $record['file'], '.enc' ) ) {
			return null;
		}
		try {
			// Allow for the nonce, authentication tag, base64 encoding and envelope prefix.
			$limit  = 4 * intdiv( DocxTemplate::MAX_BYTES + 64, 3 ) + 7;
			$sealed = self::read_file( $dir . $record['file'], $limit );
			$bytes  = SecretStore::decrypt( $sealed );
			if ( hash( 'sha256', $bytes ) === $record['sha256'] ) {
				return DocxTemplate::from_bytes( $bytes );
			}
		} catch ( TemplateRefused $refused ) {
			return null;
		}
		return null;
	}

	/** `none`, `ok`, or `changed` (missing, altered, or no longer valid). */
	public static function state(): string {
		if ( null === self::installed() ) {
			return 'none';
		}

		return null === self::verified_template() ? 'changed' : 'ok';
	}

	/**
	 * Validates the PHP temporary upload and stores only its encrypted contents.
	 *
	 * @param string $path Local PHP upload temporary path.
	 * @return array{record?:array{file:string,sha256:string,bytes:int,summary:string},error?:string}
	 */
	public static function install( string $path ): array {
		try {
			$bytes    = self::read_file( $path, DocxTemplate::MAX_BYTES );
			$template = DocxTemplate::from_bytes( $bytes );
		} catch ( TemplateRefused $refused ) {
			return array( 'error' => $refused->reason() );
		}

		return self::with_store( static fn( string $dir, \WP_Filesystem_Direct $fs ): array => self::store( $dir, $fs, $bytes, $template ) );
	}

	/**
	 * Read a local file with a hard byte limit.
	 *
	 * @param string $path  Local template file.
	 * @param int    $limit Maximum bytes to read.
	 * @throws TemplateRefused If the file is missing, unreadable or too large.
	 */
	private static function read_file( string $path, int $limit ): string {
		if ( is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static diagnostic; callers use the reason, never the exception text.
			throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'Template is unreadable.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- Bounded local read; a concurrent removal is handled as an unreadable template.
		$bytes = @file_get_contents( $path, false, null, 0, $limit + 1 );
		if ( false === $bytes ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static diagnostic; callers use the reason, never the exception text.
			throw new TemplateRefused( TemplateRefused::NOT_ZIP, 'Template is unreadable.' );
		}
		if ( strlen( $bytes ) > $limit ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static diagnostic; callers use the reason, never the exception text.
			throw new TemplateRefused( TemplateRefused::TOO_LARGE, 'Template is too large.' );
		}
		return $bytes;
	}

	/**
	 * Publish a new template after writing all encrypted bytes.
	 *
	 * @param string                $dir      Protected directory.
	 * @param \WP_Filesystem_Direct $fs       Local filesystem.
	 * @param string                $bytes    Original template bytes.
	 * @param DocxTemplate          $template Validated template.
	 * @return array{record?:array{file:string,sha256:string,bytes:int,summary:string},error?:string}
	 */
	private static function store( string $dir, \WP_Filesystem_Direct $fs, string $bytes, DocxTemplate $template ): array {
		$sealed = SecretStore::encrypt( $bytes );
		$file   = bin2hex( random_bytes( 32 ) ) . '.enc';
		if ( '' === $sealed || ! $fs->put_contents( $dir . $file, $sealed, 0600 ) ) {
			wp_delete_file( $dir . $file );
			return array( 'error' => TemplateRefused::STORAGE );
		}

		$previous = self::installed();
		$record   = array(
			'file'    => $file,
			'sha256'  => hash( 'sha256', $bytes ),
			'bytes'   => strlen( $bytes ),
			'summary' => $template->summary(),
		);
		if ( ! update_option( self::OPTION, $record, false ) ) {
			wp_delete_file( $dir . $file );
			return array( 'error' => TemplateRefused::STORAGE );
		}

		if ( null !== $previous ) {
			wp_delete_file( $dir . $previous['file'] );
		}
		return array( 'record' => $record );
	}

	/**
	 * Serialize changes and require HTTP guards before writing.
	 *
	 * @param callable $operation Store operation run under the lock.
	 * @return array
	 */
	private static function with_store( callable $operation ): array {
		$dir = self::directory();
		if ( '' === $dir || is_link( untrailingslashit( $dir ) ) || ! wp_mkdir_p( $dir ) || is_link( $dir . '.lock' ) ) {
			return array( 'error' => TemplateRefused::STORAGE );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- A local file handle is required for flock(); an unwritable store returns a translated error.
		$lock = @fopen( $dir . '.lock', 'c' );
		if ( false === $lock ) {
			return array( 'error' => TemplateRefused::STORAGE );
		}
		try {
			if ( ! flock( $lock, LOCK_EX ) ) {
				return array( 'error' => TemplateRefused::STORAGE );
			}
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$fs     = new \WP_Filesystem_Direct( null );
			$guards = array(
				'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
				'index.html' => '',
			);
			foreach ( $guards as $name => $contents ) {
				$path = $dir . $name;
				if ( is_link( $path ) || ( ( ! is_file( $path ) || $fs->get_contents( $path ) !== $contents ) && ! $fs->put_contents( $path, $contents, 0644 ) ) ) {
					return array( 'error' => TemplateRefused::STORAGE );
				}
			}

			// A reader may have primed this non-autoloaded option before the lock.
			wp_cache_delete( self::OPTION, 'options' );
			return $operation( $dir, $fs );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the handle releases its lock.
			fclose( $lock );
		}
	}

	/** Removes the installed template and its record. */
	public static function remove(): bool {
		if ( null === self::installed() ) {
			return true;
		}
		$result = self::with_store(
			static function ( string $dir ): array {
				$record = self::installed();
				if ( null === $record ) {
					return array();
				}
				if ( ! delete_option( self::OPTION ) ) {
					return array( 'error' => TemplateRefused::STORAGE );
				}
				wp_delete_file( $dir . $record['file'] );
				return array();
			}
		);
		return ! isset( $result['error'] );
	}

	/** Remove the dedicated store, its guard files and the record on data deletion. */
	public static function uninstall(): void {
		$dir = self::directory();
		if ( '' !== $dir && is_dir( $dir ) && ! is_link( untrailingslashit( $dir ) ) ) {
			$paths = glob( $dir . '{*,.htaccess,.lock}', GLOB_BRACE );
			foreach ( is_array( $paths ) ? $paths : array() as $path ) {
				if ( is_file( $path ) || is_link( $path ) ) {
					wp_delete_file( $path );
				}
			}
			@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Directory is removed only if empty.
		}
		delete_option( self::OPTION );
	}

	/** The dedicated, site-specific uploads directory, with a trailing slash. */
	public static function directory(): string {
		$uploads = wp_get_upload_dir();
		return empty( $uploads['basedir'] ) ? '' : trailingslashit( $uploads['basedir'] ) . self::DIR . '/';
	}
}
