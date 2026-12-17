<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Table\TemplateDocument;

defined( 'ABSPATH' ) || exit;

/**
 * Reads an uploaded template file into memory -- and does nothing else with it.
 *
 * NEVER STORED, NEVER A PATH. There is no `wp_handle_upload()` here: that
 * would move the file into the PUBLIC uploads tree (the trap `ImportScreen`'s
 * docblock records paying for once). The only path touched is PHP's own
 * temporary file, and only after `is_uploaded_file()` proves PHP created it
 * for THIS request -- so a crafted `tmp_name` naming some other file on disk
 * (`../../wp-config.php`) is refused before a byte is read. PHP deletes the
 * temporary file when the request ends. The client's file NAME is used for
 * one thing, the extension check, and is never joined to any directory.
 *
 * BOUNDED BEFORE IT IS READ. PHP's own reported size is checked first, then
 * at most `TemplateDocument::MAX_BYTES + 1` bytes are read, so a size field
 * that lied still cannot make this read more than the bound.
 *
 * TYPE BY CONTENT, NOT BY LABEL. The browser's MIME type is not consulted
 * (it is whatever the client says). The name must end in `.json`, and the
 * BYTES must look like a JSON object: valid UTF-8, no NUL byte, and `{` as
 * the first character after an optional byte-order mark and whitespace. A
 * renamed spreadsheet or image fails here, with a plain "not a template
 * file" answer, before the decoder ever sees it; the decoder and
 * `TemplateDocument::parse()` then do the real validation.
 *
 * @since 3.18.0
 */
final class TemplateUpload {

	/** The form field's name. */
	public const FIELD = 'template_file';

	/**
	 * @param mixed $file One `$_FILES` entry, as PHP built it.
	 * @return array{status:string,bytes:string} status is `ok`, `missing`
	 *         (no file chosen), `failed` (the upload did not arrive intact,
	 *         or is not PHP's own upload), `too_large`, or `not_json`.
	 */
	public static function read( $file ): array {
		if ( ! is_array( $file ) ) {
			return self::answer( 'missing' );
		}

		// A multi-file (array-shaped) entry is not what this form sends.
		if ( ! isset( $file['error'] ) || ! is_int( $file['error'] ) || ! isset( $file['tmp_name'] ) || ! is_string( $file['tmp_name'] ) ) {
			return self::answer( 'failed' );
		}

		if ( UPLOAD_ERR_NO_FILE === $file['error'] ) {
			return self::answer( 'missing' );
		}

		if ( UPLOAD_ERR_INI_SIZE === $file['error'] || UPLOAD_ERR_FORM_SIZE === $file['error'] ) {
			return self::answer( 'too_large' );
		}

		if ( UPLOAD_ERR_OK !== $file['error'] || '' === $file['tmp_name'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return self::answer( 'failed' );
		}

		if ( isset( $file['size'] ) && is_int( $file['size'] ) && $file['size'] > TemplateDocument::MAX_BYTES ) {
			return self::answer( 'too_large' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- PHP's own verified upload temp file (is_uploaded_file() above), read once into memory and never stored; not a remote URL.
		$bytes = file_get_contents( $file['tmp_name'], false, null, 0, TemplateDocument::MAX_BYTES + 1 );

		if ( ! is_string( $bytes ) ) {
			return self::answer( 'failed' );
		}

		if ( strlen( $bytes ) > TemplateDocument::MAX_BYTES ) {
			return self::answer( 'too_large' );
		}

		$name = isset( $file['name'] ) && is_string( $file['name'] ) ? $file['name'] : '';

		return self::looks_like_json( $bytes, $name ) ? array(
			'status' => 'ok',
			'bytes'  => $bytes,
		) : self::answer( 'not_json' );
	}

	/**
	 * The content sniff, separate so it is provable without an upload.
	 */
	public static function looks_like_json( string $bytes, string $client_name ): bool {
		if ( 1 !== preg_match( '/\.json$/iD', $client_name ) ) {
			return false;
		}

		if ( false !== strpos( $bytes, "\0" ) || ! mb_check_encoding( $bytes, 'UTF-8' ) ) {
			return false;
		}

		if ( 0 === strncmp( $bytes, "\xEF\xBB\xBF", 3 ) ) {
			$bytes = substr( $bytes, 3 );
		}

		return '{' === substr( ltrim( $bytes, " \t\r\n" ), 0, 1 );
	}

	/**
	 * @return array{status:string,bytes:string}
	 */
	private static function answer( string $status ): array {
		return array(
			'status' => $status,
			'bytes'  => '',
		);
	}
}
