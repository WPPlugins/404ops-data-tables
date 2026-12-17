<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\DbConnector;

defined( 'ABSPATH' ) || exit;

/**
 * The connector's one failure type, carrying a STABLE outcome `kind` so
 * callers can branch without parsing message text.
 *
 * Every message built for this exception is credential-free by construction:
 * the classifiers (`MysqlDriver` for MySQL, `PgDriver` for PostgreSQL) either
 * write their own wording or interpolate only the configured host, port and
 * an error NUMBER/SQLSTATE -- never the password, never the raw driver error
 * for authentication failures (MySQL's "Access denied for user 'x'@'h'" and
 * PostgreSQL's "password authentication failed for user ..." both name the
 * account, which this plugin deliberately paraphrases instead). The
 * exception message is what the admin screen shows and what `error_log()`
 * records, so "no credentials in the message" is enforced here, at the
 * single chokepoint where these strings are minted.
 *
 * @since 2.6.0
 */
final class ConnectorException extends \RuntimeException {

	/** A connection could not be established to the configured host:port (DNS, refused, timeout). */
	public const KIND_UNREACHABLE = 'unreachable';

	/** The server was reached but rejected the user name / password. */
	public const KIND_AUTH = 'auth';

	/** The server was reached and the login accepted, but the configured database is not there (or not visible to this user). */
	public const KIND_NO_DATABASE = 'no_database';

	/** The PHP extension a driver needs is missing on this server. */
	public const KIND_EXTENSION = 'extension';

	/** A stored connection definition is invalid (validation failure). */
	public const KIND_CONFIG = 'config';

	/** The referenced connection or source table no longer exists. */
	public const KIND_NOT_FOUND = 'not_found';

	/** A request would exceed a deliberate bound (registry size). */
	public const KIND_LIMITED = 'limited';

	/**
	 * A statement the connector refuses to send: only SELECT/SHOW ever
	 * leaves this plugin, by construction.
	 *
	 * @var string
	 */
	public const KIND_REFUSED = 'refused';

	private string $kind;

	public function __construct( string $message, string $kind ) {
		parent::__construct( $message );
		$this->kind = $kind;
	}

	public function kind(): string {
		return $this->kind;
	}
}
