<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Why a report image (the logo) cannot be used: a fixed reason code the
 * admin surface maps to a translated sentence, and a fixed English message
 * for logs. Never rendered as-is.
 *
 * @since 3.28.0
 */
final class ImageRefused extends \RuntimeException {

	/** Over `ReportImage::MAX_BYTES`. */
	public const TOO_LARGE = 'too_large';

	/** Over `ReportImage::MAX_SIDE` on a side or `ReportImage::MAX_PIXELS` in all. */
	public const TOO_MANY_PIXELS = 'too_many_pixels';

	/** Neither a JPEG nor a PNG. */
	public const NOT_IMAGE = 'not_image';

	/** A JPEG or PNG variant a PDF cannot carry faithfully (CMYK, 12-bit, arithmetic or lossless JPEG). */
	public const UNSUPPORTED = 'unsupported';

	/** Damaged or truncated. */
	public const MALFORMED = 'malformed';

	private string $reason;

	public function __construct( string $reason, string $message ) {
		parent::__construct( $message );
		$this->reason = $reason;
	}

	public function reason(): string {
		return $this->reason;
	}
}
