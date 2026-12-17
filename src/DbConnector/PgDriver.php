<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\DbConnector;

defined( 'ABSPATH' ) || exit;

/**
 * The external-PostgreSQL driver: the second implementation of the `Driver`
 * contract, and the proof that dt#19 P03's security architecture is a
 * property of the ARCHITECTURE, not of mysqli. Everything the MySQL driver
 * enforces, this class re-enforces in PG dialect, in its own file:
 *
 * 1. FIXED VOCABULARY, SIX SHAPES, built internally -- no method accepts SQL
 *    from a caller, there is no query() text parameter a page could reach,
 *    no escape hatch:
 *
 *    | # | shape                                                             | job            |
 *    |---|-------------------------------------------------------------------|----------------|
 *    | 1 | `SELECT 1`                                                        | probe          |
 *    | 2 | `SELECT table_name FROM information_schema.tables WHERE ...`      | table listing  |
 *    | 3 | `SELECT column_name, data_type, is_nullable, ... FROM information_schema.columns WHERE ...` | column listing |
 *    | 4 | `SELECT COUNT(*) FROM <ident>`                                    | count          |
 *    | 5 | `SELECT <idents> FROM <ident>`                                    | snapshot rows  |
 *    | 6 | `SELECT <idents> FROM <ident> LIMIT n OFFSET m`                   | one live page  |
 *
 *    METADATA PATH: MySQL lists through `SHOW TABLES` / `SHOW FULL COLUMNS`;
 *    PostgreSQL has no such SHOW, so the listing reads information_schema
 *    views -- ordinary SELECTs, filtered to the connection's CURRENT SCHEMA
 *    (`current_schema()`, the search_path's first entry, normally `public`)
 *    so "the configured database" keeps exactly one meaning: one database,
 *    one schema, everything the configured user can see in it. LIMIT/OFFSET
 *    is native PG, so the paging shape needs no dialect work at all.
 *
 * 2. THE CHOKEPOINT. All six shapes land in exactly one method, `query()`,
 *    which re-proves the finished text against `is_read_only_statement()`
 *    (pure, unit-tested refusal matrix, PG dialect) before it touches the
 *    wire -- the same second look the MySQL driver gives every statement.
 *
 * 3. THE WHITELIST. Identifiers are never interpolated from caller input:
 *    every `$table` is checked against what the server itself listed, every
 *    column against `columns($table)`, THEN the name is double-quote
 *    escaped ("" doubling) on top. Whitelist first, escaping second, always
 *    both. One dialect note, deliberately fail-closed: the column listing
 *    carries the (already-whitelisted) table name as a string literal, so a
 *    source table whose NAME contains text like `into` or a `;` is refused
 *    by the guard, not sent -- the same fail-closed false-positive class
 *    the MySQL guard has for backtick-quoted names.
 *
 * ENDPOINT DISCIPLINE: the DSN carries exactly the configured host, port
 * and database -- no fallbacks, no discovery, no socket shortcuts (the
 * registry's host validation already forbids slash-shaped hosts). `close()`
 * is the only teardown.
 *
 * FAILURE CLASSIFICATION, THE PG MAP: libpq reports SQLSTATEs, but
 * pdo_pgsql wraps every CONNECT-phase failure in `08006` and keeps the
 * specific condition only in the message text -- so the classifier reads
 * BOTH layers: the SQLSTATE when it is specific (28P01/28000 auth,
 * 3D000 no-database, 08001/08004/08006 connection) and, for the 08006
 * wrapper, the message TEXT -- scanned, never interpolated -- to tell auth
 * refused from database-missing from nothing-listening. The messages minted
 * for the admin carry the configured host, port and the SQLSTATE; never the
 * password, never PG's raw text (its auth failures name the account).
 *
 * TIMEOUTS, HONESTLY ASYMMETRIC: the connect is bounded at 10s
 * (PDO::ATTR_TIMEOUT, which pdo_pgsql maps to libpq's connect_timeout).
 * PG's PHP APIs offer no per-read socket timeout, so a source that ACCEPTS
 * a query and then stalls is bounded only by PHP's own execution limits --
 * a platform boundary this slice names rather than hides (mysqli got a
 * read-timeout option; libpq through PHP did not).
 *
 * MEMORY BOUNDARY: libpq buffers a full result client-side before PHP sees
 * the first row (there is no unbuffered mode), so a snapshot read costs the
 * whole table in PHP memory in the worst case -- the MySQL driver's
 * unbuffered stream was a mysqli privilege. The generator API is unchanged;
 * the memory story is the honest difference, and the MAX_TABLES/MAX_PAGE_ROWS
 * caps keep every OTHER path bounded the same way they do for MySQL.
 *
 * CHARSET: the DSN pins client_encoding=UTF8, so the server converts each
 * column's own encoding on the wire; invalid sequences are replaced by the
 * server per its own rules. No manual transcoding -- the same charset
 * "basics" boundary the MySQL driver documents.
 *
 * @since 3.1.0
 */

// THE one sanctioned PDO/pgsql usage in the plugin: this class's dedicated
// handle to the EXTERNAL source configured by the admin. This plugin's own
// database always goes through $wpdb and is never touched here; every
// statement through the handle is proven read-only by the guard in
// query() and every identifier is whitelist-escaped. The MySQL driver
// carries the same per-statement annotation for mysqli.
// The restricted-class sniff is switched off only inside the methods below that touch PDO.
final class PgDriver implements Driver {

	/** Connect timeout in seconds: a dead host must fail in seconds, not minutes. */
	public const CONNECT_TIMEOUT = 10;

	/** Metadata listings are capped so a 10,000-table server cannot freeze the admin. */
	public const MAX_TABLES = 200;

	/**
	 * The largest window one `page()` read may return, whatever the caller
	 * asks for. Same contract as the MySQL driver's clamp: the bound lives
	 * in the DRIVER so a misbehaving caller cannot talk the statement into
	 * an unbounded read.
	 */
	public const MAX_PAGE_ROWS = 1000;

	/** @var array{name:string, host:string, port:int, database:string, user:string, password:string} */
	private array $config;

	private ?\PDO $handle = null;

	/**
	 * @param array{name:string, host:string, port:int, database:string, user:string, password:string} $config
	 */
	public function __construct( array $config ) {
		$this->config = $config;
	}

	public function test(): array {
		$this->connect();

		try {
			$this->query( 'SELECT 1' );
		} catch ( ConnectorException $error ) {
			// The login opened but a trivial read was refused: the account
			// can do nothing, which the MySQL driver classifies as auth.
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

	// phpcs:disable WordPress.DB.RestrictedClasses.mysql__PDO -- the connector's dedicated PDO handle to the admin-configured EXTERNAL PostgreSQL source, never this site's database (see the note above the class).
	public function tables(): array {
		$this->connect();

		// Metadata reads are ordinary SELECTs in PG: information_schema,
		// filtered to the connection's current schema (see the class
		// docblock's "one database, one schema" note), base tables only.
		// A failed read throws classified from the chokepoint.
		$stmt = $this->query(
			"SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' ORDER BY table_name"
		);

		$out = array();
		while ( true ) {
			$row = $stmt->fetch( \PDO::FETCH_NUM );
			if ( false === $row ) {
				break;
			}
			if ( isset( $row[0] ) && is_string( $row[0] ) && '' !== $row[0] ) {
				$out[] = $row[0];
			}
			if ( count( $out ) >= self::MAX_TABLES ) {
				break;
			}
		}
		$stmt->closeCursor();

		return $out;
	}
	// phpcs:enable WordPress.DB.RestrictedClasses.mysql__PDO

	// phpcs:disable WordPress.DB.RestrictedClasses.mysql__PDO -- the connector's dedicated PDO handle to the admin-configured EXTERNAL PostgreSQL source, never this site's database (see the note above the class).
	public function columns( string $table ): array {
		$this->assert_listed_table( $table );

		// The (whitelist-proven) table name rides as a string literal here;
		// PG has no SHOW COLUMNS to hang it on an identifier. Ordinal order
		// is the source's own column order.
		$stmt = $this->query(
			'SELECT column_name, data_type, is_nullable FROM information_schema.columns'
			. " WHERE table_schema = current_schema() AND table_name = '" . self::quote_literal( $table ) . "'"
			. ' ORDER BY ordinal_position'
		);

		$out = array();
		while ( true ) {
			$row = $stmt->fetch( \PDO::FETCH_NUM );
			if ( false === $row ) {
				break;
			}

			$name = isset( $row[0] ) && is_string( $row[0] ) ? $row[0] : '';
			if ( '' === $name ) {
				continue;
			}

			$out[] = array(
				'name'     => $name,
				'type'     => isset( $row[1] ) && is_string( $row[1] ) ? $row[1] : '',
				'nullable' => isset( $row[2] ) && 'YES' === strtoupper( (string) $row[2] ),
			);
		}
		$stmt->closeCursor();

		return $out;
	}
	// phpcs:enable WordPress.DB.RestrictedClasses.mysql__PDO

	// phpcs:disable WordPress.DB.RestrictedClasses.mysql__PDO -- the connector's dedicated PDO handle to the admin-configured EXTERNAL PostgreSQL source, never this site's database (see the note above the class).
	public function count_rows( string $table ): int {
		$this->assert_listed_table( $table );

		$stmt = $this->query( 'SELECT COUNT(*) FROM ' . self::quote_identifier( $table ) );

		$row = $stmt->fetch( \PDO::FETCH_NUM );
		$stmt->closeCursor();

		return is_array( $row ) && isset( $row[0] ) && is_numeric( $row[0] ) ? (int) $row[0] : 0;
	}
	// phpcs:enable WordPress.DB.RestrictedClasses.mysql__PDO

	// phpcs:disable WordPress.DB.RestrictedClasses.mysql__PDO -- the connector's dedicated PDO handle to the admin-configured EXTERNAL PostgreSQL source, never this site's database (see the note above the class).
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

		// Buffered client-side no matter what (see the class docblock's
		// memory boundary); the generator API is the contract, and the
		// `finally` still releases the result on every exit path. A failed
		// read throws classified from the chokepoint before the generator
		// yields at all.
		$select = 'SELECT ' . implode( ', ', array_map( array( self::class, 'quote_identifier' ), $columns ) )
			. ' FROM ' . self::quote_identifier( $table );
		$stmt   = $this->query( $select );

		try {
			while ( true ) {
				$row = $stmt->fetch( \PDO::FETCH_NUM );
				if ( false === $row ) {
					break;
				}
				$out = array();
				foreach ( $row as $cell ) {
					// NULL -> '' is the TypeMap contract: the snapshot has
					// no null cell state, same as a CSV import. The driver
					// stringify option guarantees the rest arrives as
					// strings (bytea as its raw bytes).
					$out[] = null === $cell ? '' : (string) $cell;
				}
				yield $out;
			}
		} finally {
			$stmt->closeCursor();
		}
	}
	// phpcs:enable WordPress.DB.RestrictedClasses.mysql__PDO

	// phpcs:disable WordPress.DB.RestrictedClasses.mysql__PDO -- the connector's dedicated PDO handle to the admin-configured EXTERNAL PostgreSQL source, never this site's database (see the note above the class).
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

		// LIMIT/OFFSET is native PG: the sixth vocabulary shape reads
		// verbatim like the MySQL one. A failed read throws classified
		// from the chokepoint.
		$select = 'SELECT ' . implode( ', ', array_map( array( self::class, 'quote_identifier' ), $columns ) )
			. ' FROM ' . self::quote_identifier( $table )
			. ' LIMIT ' . $limit . ' OFFSET ' . $offset;
		$stmt   = $this->query( $select );

		$out = array();
		try {
			while ( true ) {
				$row = $stmt->fetch( \PDO::FETCH_NUM );
				if ( false === $row ) {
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
			$stmt->closeCursor();
		}

		return $out;
	}
	// phpcs:enable WordPress.DB.RestrictedClasses.mysql__PDO

	public function close(): void {
		$this->handle = null;
	}

	/**
	 * The single statement chokepoint -- and the ONLY method in this class
	 * that executes SQL. Every statement the driver sends is built at a
	 * call site above and lands HERE last; the guard re-proves the finished
	 * text is a single read-only SELECT before the wire sees it.
	 *
	 * PUBLIC, deliberately, with the same straight face as the MySQL
	 * driver's: even the one method an arbitrary caller could reach with
	 * arbitrary text refuses anything but a single read-only SELECT. That
	 * makes "only SELECT ever leaves this plugin" true of the worst
	 * possible caller, not just the well-behaved ones -- and gives the
	 * integration test a way to drive the PG refusal matrix through the
	 * exact runtime path production statements take.
	 *
	/**
	 * @return \PDOStatement Under ERRMODE_EXCEPTION a failed query throws
	 *                          (classified, credential-free); a statement
	 *                          comes back or no statement goes out.
	 * @throws ConnectorException KIND_REFUSED when the guard rejects the statement.
	 */
	public function query( string $sql ): \PDOStatement {
		if ( ! self::is_read_only_statement( $sql ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'This connector refuses to send anything but a single read-only SELECT statement to the source database.', '404ops-data-tables' ), ConnectorException::KIND_REFUSED );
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

		try {
			// ERRMODE_EXCEPTION is pinned at connect, so a failed query
			// always throws into the one classified catch below: a report
			// mode cannot be downgraded by the embedder, and no warning
			// path exists to leak PG's raw text.
			// phpcs:ignore PluginCheck.Security.DirectDB -- the connector's own dedicated PDO handle to the EXTERNAL source (never $wpdb, never this site's database); the statement was proven read-only by the guard above and every identifier is whitelist-escaped, and the classified ConnectorException below is the only failure surface.
			$result = $handle->query( $sql );
		} catch ( \PDOException $error ) {
			$sqlstate = is_string( $error->getCode() ) ? $error->getCode() : '';
			$failure  = self::query_failure( $sqlstate, $this->config['host'], $this->config['port'] );
			throw $failure;
		}

		if ( ! $result instanceof \PDOStatement ) {
			// Defensive only: ERRMODE_EXCEPTION should have made this
			// unreachable. A driver build that resumes returning `false`
			// lands in the same classified failure instead of leaking.
			$sqlstate = (string) ( $handle->errorInfo()[0] ?? '' );
			$failure  = self::query_failure( $sqlstate, $this->config['host'], $this->config['port'] );
			throw $failure;
		}

		return $result;
	}

	/**
	 * The one query-failure outcome, from a bare SQLSTATE: logged WITHOUT
	 * credentials (PG query errors carry the SQL and server text, never the
	 * password, but this log line stays SQLSTATE + classified so the
	 * message contract holds even if a future driver version embeds more
	 * context) and thrown credential-free.
	 */
	private static function query_failure( string $sqlstate, string $host, int $port ): ConnectorException {
		error_log( sprintf( '404ops Data Tables: source query failed on %s:%d (SQLSTATE %s).', $host, $port, $sqlstate ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the connector's one failure log; credential-free by construction (see docblock).
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
		return new ConnectorException( sprintf( /* translators: %s: PostgreSQL SQLSTATE code. */ esc_html__( 'The source database refused a read (SQLSTATE %s). The table may have been dropped or the connection interrupted; re-test the connection and try again.', '404ops-data-tables' ), esc_html( '' !== $sqlstate ? $sqlstate : 'unknown' ) ), ConnectorException::KIND_NO_DATABASE );
	}

	/**
	 * The refusal matrix, PG dialect, as one pure predicate. A statement
	 * passes ONLY when it is a single read-only SELECT and provably nothing
	 * else. Every rule exists for a named failure:
	 *
	 * - must START with `SELECT `: PG has no SHOW-for-tables this driver
	 *   needs (metadata is information_schema SELECTs), so the MySQL
	 *   vocabulary's SHOW branch narrows away -- and WITH (CTEs),
	 *   parenthesised openers, TABLE/VALUES statements, DECLARE/EXPLAIN/
	 *   COPY/VACUUM and everything else are simply outside this
	 *   connector's vocabulary;
	 * - no `;` anywhere: a second statement must never ride along. For PG
	 *   this rule is MORE load-bearing than for MySQL -- libpq's simple
	 *   protocol happily accepts multi-statement strings -- so the
	 *   chokepoint refuses any semicolon before the server could;
	 * - no INTO at all: PG's `SELECT ... INTO` CREATES A TABLE server-side,
	 *   which is a write wearing a SELECT's clothes;
	 * - no locking clause in any PG spelling: FOR UPDATE, FOR SHARE,
	 *   FOR NO KEY UPDATE, FOR KEY SHARE all take row locks;
	 * - no call-shaped access to the write-capable function families:
	 *   `pg_*()` (admin, file, backend-kill, advisory-lock, replication
	 *   slots -- and pg_sleep's stall), `lo_*()` (large-object import/
	 *   export writes files), `dblink_*()` (opens OTHER connections,
	 *   breaking endpoint pinning), and the sequence mutators
	 *   `setval()`/`set_config()`/`nextval()` (server-side state writes).
	 *   The fixed six shapes never call any function but COUNT(*) and
	 *   current_schema(), none of which match -- so this rule can only ever
	 *   refuse, never allow, something new.
	 *
	 * @since 3.1.0
	 */
	public static function is_read_only_statement( string $sql ): bool {
		$sql = trim( $sql, " \t\r\n;" );

		if ( '' === $sql ) {
			return false;
		}

		if ( 1 !== preg_match( '/^select\s/i', $sql ) ) {
			return false;
		}

		if ( str_contains( $sql, ';' ) ) {
			return false;
		}

		foreach ( array( '/\binto\b/i', '/\bfor\s+(?:update|share|no\s+key\s+update|key\s+share)\b/i' ) as $pattern ) {
			if ( 1 === preg_match( $pattern, $sql ) ) {
				return false;
			}
		}

		return ! self::calls_write_capable_function( $sql );
	}

	/**
	 * The write-capable-function rule of the guard, split out so the matrix
	 * test can pin each family. Call-shaped only: `pg_` in a (whitelisted)
	 * identifier with no call paren after it passes.
	 */
	private static function calls_write_capable_function( string $sql ): bool {
		$call = '\s*\(';

		return 1 === preg_match( '/\b(?:pg_[a-z0-9_]+|lo_[a-z0-9_]+|dblink_[a-z0-9_]+)' . $call . '/i', $sql )
			|| 1 === preg_match( '/\b(?:setval|set_config|nextval)' . $call . '/i', $sql );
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
	 * Double-quote escaping, whitelist or not: "" doubling makes any
	 * whitelisted name safe inside the fixed statement shapes, and keeps
	 * mixed-case or keyword-shaped names exactly as the server reported
	 * them (PG would lowercase unquoted identifiers). Always the SECOND
	 * layer, never the only one.
	 */
	private static function quote_identifier( string $name ): string {
		return '"' . str_replace( '"', '""', $name ) . '"';
	}

	/**
	 * Single-quote escaping for the one string literal the vocabulary
	 * carries (the column listing's table name): '' doubling. The name is
	 * already whitelist-proven; this is the second layer on it.
	 */
	private static function quote_literal( string $value ): string {
		return str_replace( "'", "''", $value );
	}

	// phpcs:disable WordPress.DB.RestrictedClasses.mysql__PDO -- the connector's dedicated PDO handle to the admin-configured EXTERNAL PostgreSQL source, never this site's database (see the note above the class).
	private function connect(): void {
		if ( null !== $this->handle ) {
			return;
		}

		if ( ! class_exists( 'PDO' ) || ! in_array( 'pgsql', \PDO::getAvailableDrivers(), true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'This server\'s PHP has no pdo_pgsql extension, so external PostgreSQL connections are unavailable. Enable pdo_pgsql in PHP and try again.', '404ops-data-tables' ), ConnectorException::KIND_EXTENSION );
		}

		// The DSN is exactly the stored endpoint -- the endpoint-pin rule,
		// in PG's grammar. client_encoding=UTF8 rides in the DSN itself, so
		// no session statement is ever needed to set it.
		$dsn = sprintf(
			'pgsql:host=%s;port=%d;dbname=%s;client_encoding=UTF8',
			$this->config['host'],
			$this->config['port'],
			$this->config['database']
		);

		// A failed PDO/pgsql connect ALWAYS throws PDOException (the
		// constructor does not have a silent shape), so one catch owns the
		// whole connect-failure surface: the raw driver text stops here and
		// the classified, credential-free exception below is all a caller
		// can see.
		try {
			// phpcs:ignore WordPress.DB.RestrictedFunctions -- pdo_pgsql is the one sanctioned external-source API for the PostgreSQL driver; the connector's own dedicated handle, never $wpdb, never this site's database.
			$this->handle = new \PDO(
				$dsn,
				$this->config['user'],
				$this->config['password'],
				array(
					// pdo_pgsql maps ATTR_TIMEOUT to libpq's connect_timeout:
					// the 10s bound on a dead host.
					\PDO::ATTR_TIMEOUT           => self::CONNECT_TIMEOUT,
					\PDO::ATTR_ERRMODE           => \PDO::ERRMODE_EXCEPTION,
					// THE VALUE CONTRACT: every fetched value arrives as a
					// string (PG's text wire format), NULL stays PHP null --
					// exactly the shape the Driver interface promises, with
					// no per-column cast surprises (boolean -> '1'/'0',
					// bytea -> raw bytes, all other types as PG renders them).
					\PDO::ATTR_STRINGIFY_FETCHES => true,
				)
			);
		} catch ( \PDOException $error ) {
			$sqlstate = is_string( $error->getCode() ) ? $error->getCode() : '';
			// The exception is minted by connect_failure() from esc_html__()-
			// escaped translated text and the configured host/port only; the
			// raw PDOException (and anything the wire put in it) stops here.
			$failure = self::connect_failure( $sqlstate, $error->getMessage(), $this->config['host'], $this->config['port'] );
			throw $failure;
		}
	}
	// phpcs:enable WordPress.DB.RestrictedClasses.mysql__PDO

	/**
	 * Connect failure -> classified, actionable, credential-free message.
	 *
	 * TWO LAYERS, because libpq does not cooperate: pdo_pgsql wraps every
	 * connect-phase failure in SQLSTATE 08006 and keeps the specific
	 * condition ONLY in the message text. So the classifier reads the
	 * SQLSTATE first (28P01/28000 auth, 3D000 no-database -- the states a
	 * future PDO build may surface directly), then falls back to scanning
	 * the raw text for the named conditions. The scan only ever CHOSES a
	 * kind: the raw text itself is never interpolated into anything. PG's
	 * auth failures name the account ("password authentication failed for
	 * user ..."), which is exactly why the messages below paraphrase.
	 *
	 * Public static (with the pure `connect_failure_kind()`) so the unit
	 * suite pins the whole map without a server.
	 */
	public static function connect_failure( string $sqlstate, string $raw_message, string $host, int $port ): ConnectorException {
		$kind  = self::connect_failure_kind( $sqlstate, $raw_message );
		$where = esc_html( sprintf( '%s:%d', $host, $port ) );
		// pdo_pgsql's connect wrapper does not always surface a state code
		// (the condition lives in the message); an empty code renders as
		// "unknown" rather than as a bare, confusing parenthetical.
		$shown = esc_html( '' !== $sqlstate ? $sqlstate : 'unknown' );

		switch ( $kind ) {
			case ConnectorException::KIND_AUTH:
				return new ConnectorException(
					sprintf(
						/* translators: 1: host, 2: port, 3: PostgreSQL SQLSTATE code. */
						esc_html__( 'The server at %1$s:%2$s refused this user name and password (SQLSTATE %3$s). Check the user name and password; the account must exist, have a password login, and be allowed by the server\'s pg_hba.conf to log in from this web server\'s host.', '404ops-data-tables' ),
						esc_html( $host ),
						esc_html( (string) $port ),
						$shown
					),
					ConnectorException::KIND_AUTH
				);

			case ConnectorException::KIND_NO_DATABASE:
				return new ConnectorException(
					sprintf(
						/* translators: 1: host, 2: port, 3: PostgreSQL SQLSTATE code. */
						esc_html__( 'The server at %1$s:%2$s has no database with that name (SQLSTATE %3$s). Check the database name spelling; unlike MySQL, a PostgreSQL login always lands in one specific database.', '404ops-data-tables' ),
						esc_html( $host ),
						esc_html( (string) $port ),
						$shown
					),
					ConnectorException::KIND_NO_DATABASE
				);

			default:
				return new ConnectorException(
					sprintf(
						/* translators: 1: host:port, 2: PostgreSQL SQLSTATE code. */
						esc_html__( 'Nothing answered at %1$s (SQLSTATE %2$s). Check that a PostgreSQL server is running there, that the port is right, and that its firewall allows your web server to connect.', '404ops-data-tables' ),
						$where,
						$shown
					),
					ConnectorException::KIND_UNREACHABLE
				);
		}
	}

	/**
	 * The pure half of the connect classifier: SQLSTATE + raw driver text
	 * -> a ConnectorException kind. Unit-pinned; never sees or returns
	 * credential material.
	 *
	 * @return string A ConnectorException::KIND_* value.
	 */
	public static function connect_failure_kind( string $sqlstate, string $raw_message ): string {
		// Layer one: the specific SQLSTATEs, when a runtime surfaces them.
		if ( '28P01' === $sqlstate || '28000' === $sqlstate ) {
			return ConnectorException::KIND_AUTH;
		}
		if ( '3D000' === $sqlstate ) {
			return ConnectorException::KIND_NO_DATABASE;
		}

		// Layer two: pdo_pgsql's 08006 wrapper -- the condition is only in
		// the message text, so scan for the named conditions. Scanning
		// chooses the kind; the text never travels further.
		$text = strtolower( $raw_message );

		if ( str_contains( $text, 'password authentication failed' )
			|| str_contains( $text, 'authentication failed' )
			|| str_contains( $text, 'pg_hba.conf' ) ) {
			return ConnectorException::KIND_AUTH;
		}

		if ( str_contains( $text, 'database "' ) && str_contains( $text, 'does not exist' ) ) {
			return ConnectorException::KIND_NO_DATABASE;
		}

		// Everything else -- connection refused, could not translate host
		// name, timeout expired, "Is the server running..." -- is a
		// reachability failure.
		return ConnectorException::KIND_UNREACHABLE;
	}
}
