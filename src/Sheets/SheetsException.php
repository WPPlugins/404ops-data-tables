<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sheets;

defined( 'ABSPATH' ) || exit;

/**
 * The Google Sheets source's one failure type, carrying a STABLE outcome
 * `kind` so callers can branch without parsing message text -- the same
 * shape `DbConnector\ConnectorException` established.
 *
 * Every message built for this exception is credential-free by
 * construction: the service account's private key and the pasted JSON are
 * never interpolated into any of them, and the service account EMAIL is
 * interpolated only where naming it is the actionable answer (it is the
 * address the admin must share the spreadsheet with, and it is already
 * rendered on the screen that shows the error). The exception message is
 * what the admin screen shows and what `error_log()` records.
 *
 * @since 2.9.0
 */
final class SheetsException extends \RuntimeException {

	/** The pasted credentials JSON is malformed or missing required fields. */
	public const KIND_CONFIG = 'config';

	/** The private key could not be used to sign (unparseable, wrong type). */
	public const KIND_KEY = 'key';

	/** No service account is stored for this site (or it no longer decrypts). */
	public const KIND_NO_CREDENTIALS = 'no_credentials';

	/** Google's token endpoint or the Sheets API could not be reached. */
	public const KIND_UNREACHABLE = 'unreachable';

	/** Google refused the credentials or denied access to the spreadsheet. */
	public const KIND_AUTH = 'auth';

	/** The spreadsheet id does not resolve (deleted, or the id is wrong). */
	public const KIND_NOT_FOUND = 'not_found';

	/** A deliberate bound (download size, row count, column count) was hit. */
	public const KIND_LIMITED = 'limited';

	/** Any other refusal from Google's API, named by its response code. */
	public const KIND_REMOTE = 'remote';

	private string $kind;

	public function __construct( string $message, string $kind ) {
		parent::__construct( $message );
		$this->kind = $kind;
	}

	public function kind(): string {
		return $this->kind;
	}
}
