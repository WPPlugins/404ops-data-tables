<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * THE ONE PLACE a compiled builder query meets the database.
 *
 * `$wpdb->prepare()` binds every value into the Compiler's template; the
 * statement is wrapped with a server-side execution cap where the server has
 * one (ExecutionTimeout); rows come back positional, NULL as '' (the same
 * contract the database connector's Driver keeps, so a site query and an
 * external snapshot type and store alike). The row count is bounded by the
 * compiled LIMIT.
 *
 * Failures are classified -- a timeout says so, anything else is a
 * database refusal -- and the server's own error text is never shown (it
 * can quote the statement, which quotes values).
 *
 * @since 3.19.0
 */
final class Runner {

	/** Per-statement cap, matching the database connector's per-read 10 s. */
	public const TIMEOUT_MS = 10000;

	private int $timeout_ms;

	public function __construct( int $timeout_ms = self::TIMEOUT_MS ) {
		$this->timeout_ms = $timeout_ms;
	}

	/**
	 * The statement exactly as it will run, for the builder's "SQL" panel
	 * (administrators only). Placeholder escapes are removed so it reads as
	 * SQL; values appear quoted and escaped, as the server receives them.
	 */
	public function statement( CompiledQuery $query ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the Compiler's template: validated, catalog-proven, backtick-quoted identifiers and fixed keywords only; every value is a placeholder bound right here.
		$prepared = (string) $wpdb->prepare( $query->sql(), $query->args() );

		// nosemgrep: php.lang.security.exec-use.exec-use -- ExecutionTimeout::wrap() is not a process or shell call: it only prefixes the already-prepared SQL string with a MySQL/MariaDB statement-timeout hint; nothing is executed here. The rule fires on the call shape alone.
		return ExecutionTimeout::wrap( $wpdb->remove_placeholder_escape( $prepared ), (string) $wpdb->db_server_info(), $this->timeout_ms );
	}

	/**
	 * @return list<list<string>>
	 * @throws QueryBuilderException TIMEOUT or DATABASE.
	 */
	public function rows( CompiledQuery $query ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the Compiler's template, as in statement(); values are bound by prepare() here.
		$prepared = (string) $wpdb->prepare( $query->sql(), $query->args() );
		// The placeholder escapes prepare() puts on literal `%` (the LIKE
		// wildcards) are removed before the statement runs -- idempotent if
		// the query layer also removes them.
		// nosemgrep: php.lang.security.exec-use.exec-use -- ExecutionTimeout::wrap() is not a process or shell call: it only prefixes the already-prepared SQL string with a MySQL/MariaDB statement-timeout hint; nothing is executed here. The rule fires on the call shape alone.
		$sql = ExecutionTimeout::wrap( $wpdb->remove_placeholder_escape( $prepared ), (string) $wpdb->db_server_info(), $this->timeout_ms );

		$suppress = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared above from the read-only Compiler template; the execution cap wrapper adds integers only, so $sql is never request text. A builder read is a deliberate, uncached snapshot of the site's own data.
			$result = $wpdb->get_results( $sql, ARRAY_N );
			$error  = (string) $wpdb->last_error;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}

		if ( '' !== $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- QueryBuilderException carries a fixed reason code and an integer context, never request text; it is rendered through QueryMessages and escaped at output.
			throw new QueryBuilderException( self::is_timeout( $error ) ? QueryBuilderException::TIMEOUT : QueryBuilderException::DATABASE, array( 'seconds' => (int) ceil( $this->timeout_ms / 1000 ) ) );
		}

		$rows = array();
		foreach ( is_array( $result ) ? $result : array() as $row ) {
			$out = array();
			foreach ( (array) $row as $cell ) {
				$out[] = null === $cell ? '' : (string) $cell;
			}
			$rows[] = $out;
		}

		return $rows;
	}

	/**
	 * MySQL 3024 "maximum statement execution time exceeded", MariaDB 1969
	 * "max_statement_time exceeded" and the generic interruption text.
	 */
	public static function is_timeout( string $error ): bool {
		$error = strtolower( $error );

		return str_contains( $error, 'max_statement_time' ) || str_contains( $error, 'maximum statement execution time' ) || str_contains( $error, 'execution was interrupted' );
	}
}
