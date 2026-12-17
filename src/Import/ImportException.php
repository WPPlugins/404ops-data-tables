<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * A user-facing import failure. Its message is rendered in-screen, so it is
 * always translated and always escaped at the throw site.
 *
 * @since 0.1.0
 */
final class ImportException extends \RuntimeException {
	public const REFRESH_BUSY = 1;
	public const REFRESH_LOST = 2;
}
