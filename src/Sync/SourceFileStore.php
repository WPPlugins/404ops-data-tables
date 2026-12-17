<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Import\ImportException;

defined( 'ABSPATH' ) || exit;

/**
 * Private, plugin-owned storage for RETAINED source files.
 *
 * Retained files live under this site's uploads directory. Each import gets
 * its own random token, so a failed import or a source edit cannot affect a
 * second table. Stored legacy tokens continue to resolve through locate().
 *
 * @since 2.6.0
 */
final class SourceFileStore {

	public const DIR = 'ops404-dt-sources';

	private string $root;

	public function __construct( ?string $root = null ) {
		if ( null !== $root ) {
			$this->root = rtrim( $root, '/' );
		}
	}

	/**
	 * Copies a source file into the store and computes its checksum.
	 *
	 * @return array{rel:string,sha256:string,name:string} The descriptor
	 *                                                    token triple for
	 *                                                    `FileSourceRef`.
	 */
	public function retain( string $path, string $original_name, string $extension ): array {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			throw new ImportException( esc_html__( 'The source file could not be read, so no refreshable copy could be kept.', '404ops-data-tables' ) );
		}
		$extension = strtolower( preg_replace( '/[^a-z0-9]/i', '', $extension ) ?? '' );
		if ( ! in_array( $extension, array( 'csv', 'xlsx', 'xls', 'ods', 'json', 'xml' ), true ) ) {
			throw new ImportException( esc_html__( 'The source file has an unusable extension, so no refreshable copy could be kept.', '404ops-data-tables' ) );
		}

		$root = $this->assert_root();
		$name = sanitize_file_name( $original_name );
		if ( '' === $name || strlen( $name ) > 255 ) {
			throw new ImportException( esc_html__( 'The source file name is unusable, so no refreshable copy could be kept.', '404ops-data-tables' ) );
		}

		$fs    = self::filesystem();
		$token = bin2hex( random_bytes( 32 ) );
		$rel   = substr( $token, 0, 2 ) . '/' . $token . '.' . $extension;
		$dest  = $root . '/' . $rel;
		$dir   = dirname( $dest );
		if ( ! wp_mkdir_p( $dir ) || realpath( $dir ) !== $dir || file_exists( $dest ) || is_link( $dest ) ) {
			throw self::write_error();
		}
		// Nothing can reference this token until the full copy and checksum succeed.
		if ( ! $fs->copy( $path, $dest, false, 0600 ) ) {
			wp_delete_file( $dest );
			throw self::write_error();
		}
		$sha = hash_file( 'sha256', $dest );
		if ( false === $sha ) {
			wp_delete_file( $dest );
			throw self::write_error();
		}

		return array(
			'rel'    => $rel,
			'sha256' => $sha,
			'name'   => $name,
		);
	}

	/**
	 * Resolves a store-relative token to a real, readable path INSIDE the
	 * store. Anything else -- traversal, absolute paths, symlinks escaping
	 * the root -- is the source-missing failure, because for refresh purposes
	 * that is exactly what it is.
	 *
	 * @throws ImportException When the file cannot be trusted to exist.
	 */
	public function locate( string $rel ): string {
		if ( ! FileSourceRef::valid_rel( $rel ) ) {
			throw self::missing();
		}
		$root = $this->assert_root();
		$real = realpath( $root . '/' . $rel );
		if ( false === $real || 0 !== strpos( $real, $root . '/' ) || ! is_file( $real ) || ! is_readable( $real ) ) {
			throw self::missing();
		}

		return $real;
	}

	public function exists( string $rel ): bool {
		try {
			$this->locate( $rel );

			return true;
		} catch ( ImportException $error ) {
			return false;
		}
	}

	/**
	 * Reads a bounded stored file whole. Only for formats that need the whole
	 * document in memory anyway (XML, like JsonReader) and are capped.
	 *
	 * @throws ImportException When the file is missing or over the cap.
	 */
	public function read_bounded( string $rel, int $max_bytes ): string {
		$path = $this->locate( $rel );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_filesize -- A private plugin-owned store file; WP_Filesystem has no size primitive that does not read the file.
		$size = filesize( $path );
		if ( false === $size || $size > $max_bytes ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: %d: maximum file size in bytes. */
						__( 'The stored source file is larger than %d bytes or unreadable, so the refresh was stopped and the table is unchanged.', '404ops-data-tables' ),
						$max_bytes
					)
				)
			);
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents -- Private owned store file, verified local by locate(); never a remote URL.
		$raw = file_get_contents( $path );
		if ( false === $raw ) {
			throw self::missing();
		}

		return $raw;
	}

	/** Best-effort removal; a leftover file wastes disk, never correctness. */
	public function discard( string $rel ): void {
		if ( ! FileSourceRef::valid_rel( $rel ) ) {
			return;
		}
		try {
			$path = $this->locate( $rel );
			wp_delete_file( $path );
		} catch ( ImportException $error ) {
			return;
		}
	}

	/**
	 * Removes the whole store. Uninstall's data-deletion branch only.
	 */
	public function wipe(): void {
		$root = $this->root_path();
		if ( ! is_dir( $root ) || is_link( $root ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Uninstall-time removal of this plugin's own empty store directories only.
				rmdir( (string) $item->getPathname() );
				continue;
			}
			wp_delete_file( (string) $item->getPathname() );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Uninstall-time removal of this plugin's own store root only.
		rmdir( $root );
	}

	private function root_path(): string {
		if ( isset( $this->root ) ) {
			return $this->root;
		}
		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			throw self::write_error();
		}

		return rtrim( (string) $uploads['basedir'], '/' ) . '/' . self::DIR;
	}

	private function assert_root(): string {
		$root = $this->root_path();

		if ( is_link( $root ) || ! wp_mkdir_p( $root ) ) {
			throw new ImportException( esc_html__( 'The private source-file store directory could not be created.', '404ops-data-tables' ) );
		}

		$real = realpath( $root );
		if ( false === $real ) {
			throw new ImportException( esc_html__( 'The private source-file store directory could not be resolved.', '404ops-data-tables' ) );
		}

		$this->write_protection( $real );

		return $real;
	}

	private function write_protection( string $root ): void {
		$htaccess = $root . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules = "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";
			if ( ! self::filesystem()->put_contents( $htaccess, $rules, 0644 ) ) {
				throw self::write_error();
			}
		}
		$index = $root . '/index.html';
		if ( ! file_exists( $index ) && ! self::filesystem()->put_contents( $index, '', 0644 ) ) {
			throw self::write_error();
		}
	}

	/** Import parsers require a local path to the site's uploads directory. */
	private static function filesystem(): \WP_Filesystem_Direct {
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		return new \WP_Filesystem_Direct( null );
	}

	private static function write_error(): ImportException {
		return new ImportException( esc_html__( 'The private source-file store could not be written.', '404ops-data-tables' ) );
	}

	private static function missing(): ImportException {
		return new ImportException(
			esc_html__( 'The stored copy of this table\'s source file is missing or unreadable. The table still shows its previous data. Re-import the file to make it refreshable again.', '404ops-data-tables' )
		);
	}
}
