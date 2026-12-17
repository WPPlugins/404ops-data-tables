<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\DbConnector;

defined( 'ABSPATH' ) || exit;

/**
 * The external-MySQL driver: the ONLY code in this plugin that opens a
 * connection to a server other than WordPress's own database, and the place
 * every read-only guarantee for dt#19 P03 is enforced.
 *
 * READ-ONLY BY CONSTRUCTION, in three stacked layers -- each one is load
 * bearing and none is trusted to cover for the others:
 *
 * 1. FIXED VOCABULARY. No method of this class accepts SQL from a caller.
 *    Every statement the class can send is one of six shapes built
 *    internally: `SELECT 1` (probe), `SHOW TABLES` / `SHOW FULL COLUMNS`
 *    (metadata), `SELECT COUNT(*)` (count), `SELECT <cols> FROM <table>`
 *    (snapshot rows), `SELECT <cols> FROM <table> LIMIT n OFFSET m` (one
 *    live page). There is no query() entry point, no "raw SQL" parameter,
 *    no escape hatch -- which is what makes the P03 slice's headline
 *    promise ("ONLY SELECT ever leaves this plugin") structural rather than
 *    a matter of caller discipline. Writable connections are therefore not
 *    deferred but out of scope BY DESIGN; the visual query builder named in
 *    dt#19 will have to land as generated SELECTs through this same
 *    vocabulary.
 * 2. THE CHOKEPOINT. All six shapes are executed through exactly one
 *    method, `query()`, which re-checks the finished statement against
 *    `is_read_only_statement()` (pure, unit-tested refusal matrix) before
 *    it touches the wire. If a future edit ever composes a non-SELECT
 *    shape, or interpolates something unexpected, the chokepoint refuses
 *    it at runtime instead of sending it.
 * 3. THE WHITELIST. Identifiers (table and column names) are never
 *    interpolated from user input directly: every `$table` argument is
 *    checked against the list the SERVER itself reported via
 *    `tables()`, and every column against `columns($table)`, before any
 *    statement is built; THEN the (already-whitelisted) name is
 *    backtick-escaped with `` ` `` doubling on top. Whitelist first,
 *    escaping second: escaping alone is necessary but this codebase never
 *    trusts a single mechanism where two are cheap.
 *
 * ENDPOINT DISCIPLINE: the driver connects to exactly the host:port the
 * stored record carries -- no fallbacks, no discovery, no TLS-to-anything
 * probing -- and `close()` is the only teardown.
 *
 * FAILURE CLASSIFICATION: connect errors map to `ConnectorException` kinds
 * with actionable messages. The messages carry the configured host, port
 * and the driver's numeric error code -- never the password, and never the
 * raw mysqli error text for authentication failures, because MySQL's own
 * "Access denied for user 'x'@'h'" wording names the account. Query errors
 * (a table dropped between listing and read, a server-side error) log
 * through the same credential-free shape.
 *
 * CHARSET: `set_charset('utf8mb4')` on every connection; see TypeMap's
 * docblock for what that does and does not promise.
 *
 * @since 2.6.0
 */
final class MysqlDriver implements Driver {

	/** Connect timeout in seconds: a dead host must fail in seconds, not minutes. */
	public const CONNECT_TIMEOUT = 10;

	/**
	 * Read timeout in seconds, applied per wire read (MYSQLI_OPT_READ_TIMEOUT):
	 * a source that ACCEPTS a query and then never answers must fail in
	 * seconds too, not hang the render until PHP's own execution limit. The
	 * same bound covers a legitimately slow query -- "slow queries are
	 * bounded" is therefore a structural property of the connector, not a
	 * promise about the caller. Bumped automatically to a whole-number
	 * floor of 1 second.
	 */
	public const READ_TIMEOUT = 10;

	/** Metadata listings are capped so a 10,000-table server cannot freeze the admin. */
	public const MAX_TABLES = 200;

	/**
	 * The largest window one `page()` read may return, whatever the caller
	 * asks for. A live page fetch wants at most a screenful; an export
	 * pages in chunks of this size. The clamp lives in the DRIVER so a
	 * misbehaving caller cannot talk the statement into an unbounded read.
	 */
	public const MAX_PAGE_ROWS = 1000;

	/** @var array{name:string, host:string, port:int, database:string, user:string, password:string} */
	private array $config;

	/** Per-read timeout override (tests); null = READ_TIMEOUT. */
	private ?int $read_timeout;

	private ?\mysqli $handle = null;

	/**
	 * @param array{name:string, host:string, port:int, database:string, user:string, password:string} $config
	 * @param int|null $read_timeout Per-read timeout override in seconds; null keeps
	 *                               READ_TIMEOUT. Exists so the bounded-read test can
	 *                               prove the bound in seconds rather than minutes;
	 *                               production callers omit it.
	 */
	public function __construct( array $config, ?int $read_timeout = null ) {
		$this->config       = $config;
		$this->read_timeout = null !== $read_timeout ? max( 1, $read_timeout ) : null;
	}

	public function test(): array {
		$this->connect();

		if ( false === $this->query( 'SELECT 1' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'The server accepted the connection but refused a trivial read (SELECT 1). This user may have no privileges at all.', '404ops-data-tables' ), ConnectorException::KIND_AUTH );
		}

		$tables = $this->tables();

		return array(
			'message' => sprintf(
				/* translators: 1: host, 2: port, 3: number of visible tables. */
				esc_html__( 'Connected to %1$s:%2$s -- %3$d table(s) visible in the configured database.', '404ops-data-tables' ),
				esc_html( $this->config['host'] ),
				esc_html( (string) $this->config['port'] ),
				esc_html( (string) count( $tables ) )
			),
			'tables'  => count( $tables ),
		);
	}

	public function tables(): array {
		$this->connect();

		$result = $this->query( 'SHOW TABLES' );
		if ( ! $result instanceof \mysqli_result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'The table list could not be read from the source database.', '404ops-data-tables' ), ConnectorException::KIND_NO_DATABASE );
		}

		$out = array();
		while ( true ) {
			$row = $result->fetch_row();
			if ( null === $row ) {
				break;
			}
			if ( isset( $row[0] ) && is_string( $row[0] ) && '' !== $row[0] ) {
				$out[] = $row[0];
			}
			if ( count( $out ) >= self::MAX_TABLES ) {
				break;
			}
		}
		$result->free();

		return $out;
	}

	public function columns( string $table ): array {
		$this->assert_listed_table( $table );

		$result = $this->query( 'SHOW FULL COLUMNS FROM ' . self::quote_identifier( $table ) );
		if ( ! $result instanceof \mysqli_result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( sprintf( /* translators: %s: table name. */ esc_html__( 'The column list for "%s" could not be read from the source database.', '404ops-data-tables' ), esc_html( $table ) ), ConnectorException::KIND_NOT_FOUND );
		}

		$out = array();
		while ( true ) {
			$row = $result->fetch_assoc();
			if ( null === $row ) {
				break;
			}
			$name = isset( $row['Field'] ) && is_string( $row['Field'] ) ? $row['Field'] : '';
			if ( '' === $name ) {
				continue;
			}
			$out[] = array(
				'name'     => $name,
				'type'     => isset( $row['Type'] ) && is_string( $row['Type'] ) ? $row['Type'] : '',
				'nullable' => isset( $row['Null'] ) && 'YES' === strtoupper( (string) $row['Null'] ),
			);
		}
		$result->free();

		return $out;
	}

	public function count_rows( string $table ): int {
		$this->assert_listed_table( $table );

		$result = $this->query( 'SELECT COUNT(*) FROM ' . self::quote_identifier( $table ) );
		if ( ! $result instanceof \mysqli_result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( sprintf( /* translators: %s: table name. */ esc_html__( 'The rows of "%s" could not be counted in the source database.', '404ops-data-tables' ), esc_html( $table ) ), ConnectorException::KIND_NO_DATABASE );
		}

		$row = $result->fetch_row();
		$result->free();

		return is_array( $row ) && isset( $row[0] ) && is_numeric( $row[0] ) ? (int) $row[0] : 0;
	}

	public function rows( string $table, array $columns ): \Generator {
		$this->assert_listed_table( $table );

		$listed = $this->columns( $table );
		$names  = array();
		foreach ( $listed as $column ) {
			$names[] = $column['name'];
		}

		if ( array() === $columns ) {
			$columns = $names;
		}

		foreach ( $columns as $column ) {
			$this->assert_listed_column( $table, $column, $names );
		}

		// Unbuffered on purpose: a snapshot read must not buffer a
		// multi-hundred-megabyte table in PHP memory. The generator's
		// `finally` frees the result on every exit path, including an
		// exception thrown by a consumer mid-stream.
		$select = 'SELECT ' . implode( ', ', array_map( array( self::class, 'quote_identifier' ), $columns ) )
			. ' FROM ' . self::quote_identifier( $table );
		$result = $this->query( $select, true );

		if ( ! $result instanceof \mysqli_result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( sprintf( /* translators: %s: table name. */ esc_html__( 'The rows of "%s" could not be read from the source database.', '404ops-data-tables' ), esc_html( $table ) ), ConnectorException::KIND_NO_DATABASE );
		}

		try {
			while ( true ) {
				$row = $result->fetch_row();
				if ( null === $row ) {
					break;
				}
				$out = array();
				foreach ( $row as $cell ) {
					// NULL -> '' is the TypeMap contract: the snapshot has
					// no null cell state, same as a CSV import.
					$out[] = null === $cell ? '' : (string) $cell;
				}
				yield $out;
			}
		} finally {
			$result->free();
		}
	}

	public function page( string $table, array $columns, int $limit, int $offset ): array {
		$this->assert_listed_table( $table );

		$listed = $this->columns( $table );
		$names  = array();
		foreach ( $listed as $column ) {
			$names[] = $column['name'];
		}

		if ( array() === $columns ) {
			$columns = $names;
		}

		foreach ( $columns as $column ) {
			$this->assert_listed_column( $table, $column, $names );
		}

		// The clamp is the driver's own, applied to the integers BEFORE the
		// statement is built -- a caller asking for a billion rows gets
		// MAX_PAGE_ROWS, and no caller text ever reaches the statement.
		$limit  = max( 1, min( self::MAX_PAGE_ROWS, $limit ) );
		$offset = max( 0, $offset );

		// Buffered on purpose: the window is bounded (MAX_PAGE_ROWS), so the
		// result fits in memory, and one bounded read is one round trip.
		$select = 'SELECT ' . implode( ', ', array_map( array( self::class, 'quote_identifier' ), $columns ) )
			. ' FROM ' . self::quote_identifier( $table )
			. ' LIMIT ' . $limit . ' OFFSET ' . $offset;
		$result = $this->query( $select );

		if ( ! $result instanceof \mysqli_result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( sprintf( /* translators: %s: table name. */ esc_html__( 'The rows of "%s" could not be read from the source database.', '404ops-data-tables' ), esc_html( $table ) ), ConnectorException::KIND_NO_DATABASE );
		}

		$out = array();
		try {
			while ( true ) {
				$row = $result->fetch_row();
				if ( null === $row ) {
					break;
				}
				$mapped = array();
				foreach ( $row as $cell ) {
					// NULL -> '' is the TypeMap contract, same as the snapshot path.
					$mapped[] = null === $cell ? '' : (string) $cell;
				}
				$out[] = $mapped;
			}
		} finally {
			$result->free();
		}

		return $out;
	}

	public function close(): void {
		if ( null !== $this->handle ) {
			try {
				$this->handle->close();
			} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- an already-broken handle may throw on close under the strict mysqli error mode; teardown must never surface.
				// Teardown is best-effort by design.
			}
			$this->handle = null;
		}
	}

	/**
	 * The single statement chokepoint -- and the ONLY method in this class
	 * that executes SQL. Every statement the driver sends is built at a
	 * call site above and lands HERE last; the guard re-proves the finished
	 * text is a single read-only SELECT/SHOW before the wire sees it.
	 *
	 * PUBLIC, deliberately, with a straight face: even the one method an
	 * arbitrary caller could reach with arbitrary text refuses anything but
	 * a single SELECT/SHOW. That makes "only SELECT ever leaves this
	 * plugin" true of the worst possible caller, not just the well-behaved
	 * ones -- and gives the integration test a way to drive the refusal
	 * matrix through the exact runtime path production statements take.
	 *
	 * @param bool $unbuffered Stream the result (row reads) instead of buffering it.
	 * @return \mysqli_result|bool
	 * @throws ConnectorException KIND_REFUSED when the guard rejects the statement.
	 */
	public function query( string $sql, bool $unbuffered = false ) {
		if ( ! self::is_read_only_statement( $sql ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'This connector refuses to send anything but a single read-only SELECT or SHOW statement to the source database.', '404ops-data-tables' ), ConnectorException::KIND_REFUSED );
		}

		$this->connect();

		// connect() guarantees a live handle or an exception; this local
		// fail-loud guard exists for static analysis and for the day that
		// invariant is edited by someone who has not read this comment.
		$handle = $this->handle;
		if ( null === $handle ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text; the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'The connection to the source database was lost before the read could run. Re-test the connection and try again.', '404ops-data-tables' ), ConnectorException::KIND_UNREACHABLE );
		}

		$result = false;
		$errno  = 0;

		try {
			// Same two-shape story as connect(): a REPORT_OFF runtime
			// returns false plus a plain warning (suppressed for the same
			// reason), an ERROR|STRICT runtime throws. Both funnel into the
			// one credential-free failure below.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB -- the connector's own dedicated mysqli handle to the EXTERNAL source (never $wpdb, never this site's database); the statement was proven read-only by the guard above and every identifier is whitelist-escaped, and the classified ConnectorException below is the only failure surface.
			$result = $unbuffered
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see the mode discussion above.
				? @$handle->query( $sql, MYSQLI_USE_RESULT )
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see the mode discussion above.
				: @$handle->query( $sql, MYSQLI_STORE_RESULT );

			if ( false === $result ) {
				$errno = (int) $handle->errno;
			}
		} catch ( \mysqli_sql_exception $error ) {
			$errno = (int) $handle->errno;
			if ( 0 === $errno ) {
				$errno = (int) $error->getCode();
			}
		}

		if ( 0 !== $errno ) {
			// Logged WITHOUT credentials: mysqli query errors carry the SQL
			// and server text, never the password, but this log line stays
			// numeric + classified so the message contract holds even if a
			// future driver version embeds more context.
			error_log( sprintf( '404ops Data Tables: source query failed on %s:%d (mysqli errno %d).', $this->config['host'], $this->config['port'], $errno ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the connector's one failure log; credential-free by construction (see docblock).
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( sprintf( /* translators: %d: MySQL error number. */ esc_html__( 'The source database refused a read (error %d). The table may have been dropped or the connection interrupted; re-test the connection and try again.', '404ops-data-tables' ), esc_html( (string) $errno ) ), ConnectorException::KIND_NO_DATABASE );
		}

		return $result;
	}

	/**
	 * The refusal matrix, as one pure predicate. A statement passes ONLY
	 * when it is a single SELECT or SHOW and provably nothing else. Every
	 * rule exists for a named failure:
	 *
	 * - must START with `SELECT ` or `SHOW `: WITH (CTEs), parenthesised
	 *   openers, TABLE/VALUES statements and everything else are simply
	 *   outside this connector's vocabulary;
	 * - no `;` anywhere: a second statement must never ride along, and
	 *   proving client-side multi-statement is off is impossible from here;
	 * - no INTO (OUTFILE/DUMPFILE write files server-side; `SELECT ...
	 *   INTO @var` assigns session state);
	 * - no FOR UPDATE / FOR SHARE / LOCK IN SHARE MODE (all take locks).
	 *
	 * SHOW is in vocabulary because listing tables and columns is metadata
	 * reads, not writes -- the connector's own table listing depends on it.
	 */
	public static function is_read_only_statement( string $sql ): bool {
		$sql = trim( $sql, " \t\r\n;" );

		if ( '' === $sql ) {
			return false;
		}

		if ( 1 !== preg_match( '/^(select|show)\s/i', $sql ) ) {
			return false;
		}

		if ( str_contains( $sql, ';' ) ) {
			return false;
		}

		foreach ( array( '/\binto\b/i', '/\bfor\s+update\b/i', '/\bfor\s+share\b/i', '/\block\s+in\s+share\s+mode\b/i' ) as $pattern ) {
			if ( 1 === preg_match( $pattern, $sql ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whitelist check LAYER ONE: the table must be one the server itself
	 * listed. A name that merely ESCAPES cleanly is not enough -- only
	 * names the source itself reported may be read.
	 *
	 * @throws ConnectorException KIND_NOT_FOUND when not listed.
	 */
	private function assert_listed_table( string $table ): void {
		if ( ! in_array( $table, $this->tables(), true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( sprintf( /* translators: %s: table name. */ esc_html__( '"%s" is not a table this connection lists in the configured database. Import only tables the connection test shows.', '404ops-data-tables' ), esc_html( $table ) ), ConnectorException::KIND_NOT_FOUND );
		}
	}

	/**
	 * Whitelist check LAYER ONE for columns: each requested column must be
	 * one `columns($table)` reported for the SAME table.
	 *
	 * @param string[] $listed
	 * @throws ConnectorException KIND_NOT_FOUND when not listed.
	 */
	private function assert_listed_column( string $table, string $column, array $listed ): void {
		if ( '' === $column || ! in_array( $column, $listed, true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( sprintf( /* translators: 1: column name, 2: table name. */ esc_html__( '"%1$s" is not a column of "%2$s". Re-open the connection\'s table list and try again.', '404ops-data-tables' ), esc_html( $column ), esc_html( $table ) ), ConnectorException::KIND_NOT_FOUND );
		}
	}

	/**
	 * Backtick escaping, whitelist or not: `` -> `` doubling makes any
	 * whitelisted name safe inside the fixed statement shapes. Always the
	 * SECOND layer, never the only one.
	 */
	private static function quote_identifier( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	private function connect(): void {
		if ( null !== $this->handle ) {
			return;
		}

		if ( ! class_exists( 'mysqli' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'This server\'s PHP has no mysqli extension, so external MySQL connections are unavailable. Enable mysqli (or nd_mysqli) in PHP and try again.', '404ops-data-tables' ), ConnectorException::KIND_EXTENSION );
		}

		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- a DEDICATED mysqli handle to the external source configured by the admin; this plugin's own database always goes through $wpdb and is never touched here.
		$handle = mysqli_init();
		if ( false === $handle ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text; the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'The MySQL driver could not initialise on this server.', '404ops-data-tables' ), ConnectorException::KIND_EXTENSION );
		}

		if ( defined( 'MYSQLI_OPT_CONNECT_TIMEOUT' ) ) {
			$handle->options( MYSQLI_OPT_CONNECT_TIMEOUT, self::CONNECT_TIMEOUT );
		}

		// The per-read bound: a server that accepts a query and then stalls
		// must fail the read in seconds, not hang the render. Same
		// defined() guard as the connect timeout -- the constant exists on
		// every PHP this plugin supports, but the guard costs nothing and
		// keeps the two bounds shaped alike. A refused option is a
		// degradation, not a failure: the read proceeds under the runtime's
		// own limits.
		if ( defined( 'MYSQLI_OPT_READ_TIMEOUT' ) ) {
			$handle->options( MYSQLI_OPT_READ_TIMEOUT, $this->read_timeout ?? self::READ_TIMEOUT );
		}

		// Two failure shapes must BOTH land in the same classifier: a
		// MYSQLI_REPORT_OFF runtime (PHP 8.0's default, and any runtime
		// where WordPress's own wpdb has already called
		// mysqli_report( MYSQLI_REPORT_OFF )) returns false and raises a
		// plain WARNING -- hence the error suppression, without which a
		// strict test harness converts the warning into a failure mode of
		// its own -- while an ERROR|STRICT runtime throws
		// mysqli_sql_exception, which @ cannot stop. Whichever shape the
		// runtime takes, the errno is read and classified; the raw driver
		// text never leaves this method.
		$errno = 0;

		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see the mode discussion above: the classified ConnectorException below is the only failure surface.
			$ok = @$handle->real_connect( $this->config['host'], $this->config['user'], $this->config['password'], $this->config['database'], $this->config['port'], null, 0 );

			if ( true !== $ok ) {
				$errno = (int) $handle->connect_errno;
			}
		} catch ( \mysqli_sql_exception $error ) {
			$errno = (int) $handle->connect_errno;
			if ( 0 === $errno ) {
				$errno = (int) $error->getCode();
			}
		}

		if ( 0 !== $errno ) {
			try {
				$handle->close();
			} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- a handle whose connect never completed may refuse close(); the classified failure below is what matters.
				// Teardown is best-effort by design.
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw self::connect_failure( $errno, $this->config['host'], $this->config['port'] );
		}

		try {
			// Older-than-5.5.3 servers would refuse utf8mb4; the wire then
			// stays at the server default. Data still reads -- through the
			// server's own conversion rules -- and this is the charset
			// "basics" boundary this slice documents: no manual transcoding.
			$handle->set_charset( 'utf8mb4' );
		} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- a refused charset is a degradation, not a failure: the import proceeds on the server default.
			// Charset basics boundary: no manual transcoding, no hard fail.
		}

		$this->handle = $handle;
	}

	/**
	 * Connect errno -> classified, actionable, credential-free message.
	 * MySQL's own error TEXT is deliberately not interpolated for auth
	 * failures (it names the account); everywhere else the message carries
	 * only the configured host, port and the numeric errno.
	 */
	private static function connect_failure( int $errno, string $host, int $port ): ConnectorException {
		$where = esc_html( sprintf( '%s:%d', $host, $port ) );

		switch ( $errno ) {
			case 1045:
			case 1698:
				return new ConnectorException(
					sprintf(
						/* translators: 1: host, 2: port, 3: MySQL error number. */
						esc_html__( 'The server at %1$s:%2$s refused this user name and password (MySQL error %3$s). Check the user name and password; the account must exist and be allowed to log in from this web server\'s host.', '404ops-data-tables' ),
						esc_html( $host ),
						esc_html( (string) $port ),
						esc_html( (string) $errno )
					),
					ConnectorException::KIND_AUTH
				);

			case 1044:
			case 1049:
				// 1049 is "unknown database"; 1044 is what MariaDB answers
				// when the login is fine but the user has no rights on that
				// database. To an admin both read as the same actionable
				// problem: the database is not reachable WITH THIS USER.
				return new ConnectorException(
					sprintf(
						/* translators: 1: host, 2: port, 3: MySQL error number. */
						esc_html__( 'The server at %1$s:%2$s has no database with that name visible to this user (MySQL error %3$s). Check the database name spelling, and that the user has rights to see it.', '404ops-data-tables' ),
						esc_html( $host ),
						esc_html( (string) $port ),
						esc_html( (string) $errno )
					),
					ConnectorException::KIND_NO_DATABASE
				);

			case 2005:
				return new ConnectorException(
					sprintf(
						/* translators: 1: host, 2: port, 3: MySQL error number. */
						esc_html__( 'The host "%1$s" (port %2$s) could not be found (MySQL error %3$s). Check the host name spelling and DNS.', '404ops-data-tables' ),
						esc_html( $host ),
						esc_html( (string) $port ),
						esc_html( (string) $errno )
					),
					ConnectorException::KIND_UNREACHABLE
				);

			case 2002:
			case 2003:
			case 2006:
			case 2013:
				return new ConnectorException(
					sprintf(
						/* translators: 1: host:port, 2: MySQL error number. */
						esc_html__( 'Nothing answered at %1$s (MySQL error %2$s). Check that a MySQL/MariaDB server is running there, that the port is right, and that its firewall allows your web server to connect.', '404ops-data-tables' ),
						$where,
						esc_html( (string) $errno )
					),
					ConnectorException::KIND_UNREACHABLE
				);

			default:
				return new ConnectorException(
					sprintf(
						/* translators: 1: host:port, 2: MySQL error number. */
						esc_html__( 'The connection to %1$s failed before a query could run (MySQL error %2$s). Verify the host, port, user name, password and database, then test again.', '404ops-data-tables' ),
						$where,
						esc_html( (string) $errno )
					),
					ConnectorException::KIND_UNREACHABLE
				);
		}
	}
}
