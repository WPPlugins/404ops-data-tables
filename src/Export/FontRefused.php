<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * A font file `TrueTypeFont` will not read, with the REASON as a stable code
 * (the class constants) so an admin surface can name what is wrong with the
 * file instead of saying "invalid font". The message is for logs and tests;
 * the code is the contract.
 *
 * @since 3.21.0
 */
final class FontRefused extends \RuntimeException {

	/** The file is missing or unreadable. */
	public const UNREADABLE = 'UNREADABLE';

	/** Larger than `TrueTypeFont::MAX_BYTES`. */
	public const TOO_LARGE = 'TOO_LARGE';

	/** Not a single TrueType-outline font: a collection (.ttc), CFF (.otf), WOFF, or not a font at all. */
	public const NOT_TRUETYPE = 'NOT_TRUETYPE';

	/** The tables are inconsistent, truncated or point outside the file. */
	public const MALFORMED = 'MALFORMED';

	/** No Unicode character map (format 4 or 12) to look characters up in. */
	public const NO_UNICODE_MAP = 'NO_UNICODE_MAP';

	/** The font's licence bits (OS/2 fsType) forbid embedding or subsetting it. */
	public const RESTRICTED = 'RESTRICTED';

	/** A variable font whose default instance is not the regular weight. */
	public const VARIABLE_DEFAULT = 'VARIABLE_DEFAULT';

	private string $reason;

	public function __construct( string $reason, string $message ) {
		parent::__construct( $message );
		$this->reason = $reason;
	}

	/** One of the class constants. */
	public function reason(): string {
		return $this->reason;
	}
}
