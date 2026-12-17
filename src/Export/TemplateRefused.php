<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Why a Word template cannot be used: a fixed reason code the admin
 * surface maps to a translated sentence, and a fixed English message for
 * logs. Never rendered as-is.
 *
 * @since 3.28.0
 */
final class TemplateRefused extends \RuntimeException {

	/** Protected storage could not be written. */
	public const STORAGE = 'storage';

	/** Over `DocxTemplate::MAX_BYTES`. */
	public const TOO_LARGE = 'too_large';

	/** Not a well-formed zip archive. */
	public const NOT_ZIP = 'not_zip';

	/** A zip outside the reader's bounds: encrypted, zip64, multi-disk, too many or too large entries, an extreme compression ratio, or unsafe entry names. */
	public const UNSAFE_ZIP = 'unsafe_zip';

	/** A zip, but not a Word document or template. */
	public const NOT_WORD = 'not_word';

	/** A macro-enabled file (.dotm/.docm) or one that carries macros or ActiveX. */
	public const MACROS = 'macros';

	/** An XML part with a document type declaration or entities, or not well-formed. */
	public const UNSAFE_XML = 'unsafe_xml';

	/** A header or footer that links to something outside the file. */
	public const EXTERNAL = 'external';

	/** A header or footer field other than the page-number and date fields. */
	public const FIELDS = 'fields';

	/** Embedded objects, controls, sub-documents, or an image format other than PNG, JPEG or GIF. */
	public const UNSUPPORTED = 'unsupported';

	private string $reason;

	public function __construct( string $reason, string $message ) {
		parent::__construct( $message );
		$this->reason = $reason;
	}

	public function reason(): string {
		return $this->reason;
	}
}
