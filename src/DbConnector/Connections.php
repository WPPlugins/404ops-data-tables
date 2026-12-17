<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\DbConnector;

use Ops404DataTables\Support\SecretStore;

defined( 'ABSPATH' ) || exit;

/**
 * The external-connection registry: create / list / update / delete, plus
 * the ONLY decrypt site in the plugin for connection passwords.
 *
 * STORAGE: one non-autoloaded option, `self::OPTION`, holding
 * `id => row-array` entries. Plain arrays, never serialized objects -- the
 * option table must stay readable (and safely discardable) without this
 * plugin's classes, the same discipline every other option in this plugin
 * follows. Each row keeps its sealed password under `password_sealed`, but
 * no read path returns the row: `find()`/`all()` hydrate
 * `ConnectionRecord`s, a type with no password field at all, and
 * `reveal_password()` is the single method that decrypts -- its only
 * production caller is `DriverFactory`, feeding the driver's connect call.
 *
 * WRITE-ONLY CREDENTIALS: `create()`/`update()` seal on the way in and
 * nothing ever hands a ciphertext or plaintext back to a caller that
 * renders anything. An edit form that received an empty password keeps the
 * stored one (the `$password === null` branch of `update()`); there is no
 * "show password" path anywhere.
 *
 * VALIDATION is fail-loud here rather than at the screen: the screen
 * collects strings, this class rejects any field that could not safely take
 * part in a connection later (empty host, whitespace in the user name, a
 * port outside 1-65535, oversized values). Length bounds exist so a crafted
 * form post cannot grow the stored option without limit.
 *
 * @since 2.6.0
 */
final class Connections {

	/**
	 * The registry option. Non-autoloaded: it holds sealed passwords and is
	 * read only on connector screens, never on ordinary page loads.
	 *
	 * @var string
	 */
	public const OPTION = 'ops404_data_tables_db_connections';

	/** A connection display name cannot exceed this. */
	public const MAX_NAME = 120;

	/** A host cannot exceed this (longest legitimate form is a FQDN). */
	public const MAX_HOST = 253;

	/** A database or user name cannot exceed this (MySQL allows 64). */
	public const MAX_IDENT = 64;

	/** The registry holds at most this many connections. */
	public const MAX_CONNECTIONS = 50;

	/**
	 * @return ConnectionRecord[] All connections, in stored order.
	 */
	public function all(): array {
		$out = array();

		foreach ( $this->raw_rows() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$record = self::hydrate( $row );
			if ( null !== $record ) {
				$out[] = $record;
			}
		}

		return $out;
	}

	public function find( string $id ): ?ConnectionRecord {
		foreach ( $this->raw_rows() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$record = self::hydrate( $row );
			if ( null !== $record && $record->id() === $id ) {
				return $record;
			}
		}

		return null;
	}

	public function count(): int {
		return count( $this->raw_rows() );
	}

	/**
	 * Creates a connection, sealing the password before it touches storage.
	 *
	 * The `driver` discriminator rides the SAME options map as every other
	 * field (`dehydrate()` stores it as a plain row key) -- adding a driver
	 * needed no new table and no schema migration, and rows stored before
	 * the field existed hydrate as MySQL (see `hydrate()`).
	 *
	 * @return ConnectionRecord The stored record (no password field).
	 * @throws ConnectorException With kind KIND_CONFIG when a field fails validation,
	 *                            or KIND_LIMITED when the registry is full.
	 */
	public function create( string $name, string $host, int $port, string $database, string $user, string $password, string $driver = ConnectionRecord::DRIVER_MYSQL ): ConnectionRecord {
		if ( $this->count() >= self::MAX_CONNECTIONS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( sprintf( /* translators: %d: maximum number of stored connections. */ esc_html__( 'This site already stores %d connection(s). Delete one before adding another.', '404ops-data-tables' ), self::MAX_CONNECTIONS ), ConnectorException::KIND_LIMITED );
		}

		$now_gmt = gmdate( 'Y-m-d H:i:s' );
		$record  = new ConnectionRecord( self::new_id(), $name, $driver, $host, $port, $database, $user, $now_gmt, $now_gmt );

		self::validate( $record );

		$sealed = SecretStore::encrypt( $password );
		// SecretStore fails CLOSED to '' -- which for a NON-empty password
		// would otherwise look exactly like "account with no password" and
		// store the wrong credentials silently. A genuinely passwordless
		// account stays representable ('' seals as ''), but a sealing
		// failure must fail LOUD.
		if ( '' !== $password && '' === $sealed ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'The password could not be stored securely (encryption unavailable on this server). Nothing was saved; no password was written anywhere.', '404ops-data-tables' ), ConnectorException::KIND_CONFIG );
		}

		$rows                  = $this->raw_rows();
		$rows[ $record->id() ] = self::dehydrate( $record, $sealed );
		$this->save( $rows );

		return $record;
	}

	/**
	 * Updates a connection. `$password === null` (not `''`) keeps the stored
	 * password -- the edit form posts '' both for "cleared the field" and
	 * "did not touch it", and both mean keep: a connection password is never
	 * blank once set, so an empty POST field can only ever mean "unchanged".
	 *
	 * @throws ConnectorException KIND_CONFIG on invalid fields, KIND_NOT_FOUND when the id does not resolve.
	 */
	public function update( string $id, string $name, string $host, int $port, string $database, string $user, ?string $password, string $driver = ConnectionRecord::DRIVER_MYSQL ): ConnectionRecord {
		$rows    = $this->raw_rows();
		$stored  = $this->existing_id( $rows, $id );
		$current = null === $stored ? null : self::hydrate( $rows[ $stored ] );

		if ( null === $stored || null === $current ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'That connection no longer exists. Reload the page and try again.', '404ops-data-tables' ), ConnectorException::KIND_NOT_FOUND );
		}

		$record = $current
			->with_name( $name )
			->with_driver( $driver )
			->with_endpoint( $host, $port, $database, $user )
			->with_updated_at( gmdate( 'Y-m-d H:i:s' ) );

		self::validate( $record );

		$sealed = null === $password
			? (string) ( $rows[ $stored ]['password_sealed'] ?? '' )
			: SecretStore::encrypt( $password );

		if ( null !== $password && '' !== $password && '' === $sealed ) {
			// Same fail-loud rule as create(): a non-empty password that
			// seals to '' is a storage failure, not a passwordless account.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'The password could not be stored securely (encryption unavailable on this server). Nothing was saved; the stored password is unchanged.', '404ops-data-tables' ), ConnectorException::KIND_CONFIG );
		}

		$rows[ $stored ] = self::dehydrate( $record, $sealed );
		$this->save( $rows );

		return $record;
	}

	public function delete( string $id ): bool {
		$rows = $this->raw_rows();

		if ( null === $this->existing_id( $rows, $id ) ) {
			return false;
		}

		unset( $rows[ $id ] );
		$this->save( $rows );

		return true;
	}

	/**
	 * The one decrypt site for connection passwords. NEVER call this from a
	 * render path, a log call, or anything that string-interpolates: the
	 * result exists to be handed to the driver's connect() and nothing else.
	 *
	 * @throws ConnectorException KIND_NOT_FOUND when the id does not resolve.
	 */
	public function reveal_password( string $id ): string {
		$rows   = $this->raw_rows();
		$stored = $this->existing_id( $rows, $id );

		if ( null === $stored ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'That connection no longer exists. Reload the page and try again.', '404ops-data-tables' ), ConnectorException::KIND_NOT_FOUND );
		}

		return SecretStore::decrypt( (string) ( $rows[ $stored ]['password_sealed'] ?? '' ) );
	}

	/**
	 * Validates every field that will take part in a connection later.
	 * Static because the rules are pure; the screen can pre-check a draft
	 * without a registry round-trip.
	 *
	 * @throws ConnectorException KIND_CONFIG naming the first bad field.
	 */
	public static function validate( ConnectionRecord $record ): void {
		if ( ! array_key_exists( $record->driver(), ConnectionRecord::drivers() ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( sprintf( /* translators: %s: driver name. */ esc_html__( '"%s" is not a database driver this version of the plugin can open.', '404ops-data-tables' ), esc_html( $record->driver() ) ), ConnectorException::KIND_CONFIG );
		}

		$name = trim( $record->name() );
		if ( '' === $name ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'Give the connection a name.', '404ops-data-tables' ), ConnectorException::KIND_CONFIG );
		}
		if ( strlen( $name ) > self::MAX_NAME ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( sprintf( /* translators: %d: maximum name length. */ esc_html__( 'The connection name is too long (%d characters maximum).', '404ops-data-tables' ), self::MAX_NAME ), ConnectorException::KIND_CONFIG );
		}

		$host = trim( $record->host() );
		if ( '' === $host ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'Enter the database server host.', '404ops-data-tables' ), ConnectorException::KIND_CONFIG );
		}
		if ( strlen( $host ) > self::MAX_HOST || 1 !== preg_match( '/^[^\s\/:]+$/', $host ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'The host must be a plain host name or IP address, with no spaces, slashes or port suffix (put the port in its own field).', '404ops-data-tables' ), ConnectorException::KIND_CONFIG );
		}

		if ( $record->port() < 1 || $record->port() > 65535 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'The port must be between 1 and 65535.', '404ops-data-tables' ), ConnectorException::KIND_CONFIG );
		}

		$database = trim( $record->database() );
		if ( '' === $database ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'Enter the database name to read tables from.', '404ops-data-tables' ), ConnectorException::KIND_CONFIG );
		}
		if ( strlen( $database ) > self::MAX_IDENT || str_contains( $database, "\0" ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( sprintf( /* translators: %d: maximum database name length. */ esc_html__( 'The database name is too long or invalid (%d characters maximum, no control characters).', '404ops-data-tables' ), self::MAX_IDENT ), ConnectorException::KIND_CONFIG );
		}

		$user = trim( $record->user() );
		if ( '' === $user ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'Enter the database user name.', '404ops-data-tables' ), ConnectorException::KIND_CONFIG );
		}
		if ( strlen( $user ) > self::MAX_IDENT || 1 !== preg_match( '/^[^\s\\\\]+$/', $user ) || str_contains( $user, "\0" ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( sprintf( /* translators: %d: maximum user name length. */ esc_html__( 'The user name must be %1$d characters or fewer, with no spaces or control characters.', '404ops-data-tables' ), self::MAX_IDENT ), ConnectorException::KIND_CONFIG );
		}
	}

	/**
	 * A fresh, collision-resistant, opaque connection id. Colons never
	 * appear in one, which is what makes a table's `source_ref`
	 * (`{id}:{table}`, split on the FIRST colon) unambiguous even for a
	 * source table whose own name contains a colon.
	 */
	private static function new_id(): string {
		return 'conn_' . bin2hex( random_bytes( 8 ) );
	}

	/**
	 * Resolves a caller-supplied id to the exact stored array key, or null.
	 *
	 * @param array<string, mixed> $rows
	 */
	private function existing_id( array $rows, string $id ): ?string {
		foreach ( array_keys( $rows ) as $stored_id ) {
			if ( $stored_id === $id && isset( $rows[ $stored_id ] ) && is_array( $rows[ $stored_id ] ) ) {
				return $stored_id;
			}
		}

		return null;
	}

	/**
	 * Row array -> ConnectionRecord. Corrupt rows (a hand-edited option, an
	 * interrupted write) hydrate to null and are skipped by the readers --
	 * one bad row never takes the whole screen down.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function hydrate( array $row ): ?ConnectionRecord {
		$id     = isset( $row['id'] ) && is_string( $row['id'] ) ? $row['id'] : '';
		$name   = isset( $row['name'] ) && is_string( $row['name'] ) ? $row['name'] : '';
		$driver = isset( $row['driver'] ) && is_string( $row['driver'] ) ? $row['driver'] : '';
		$host   = isset( $row['host'] ) && is_string( $row['host'] ) ? $row['host'] : '';
		$port   = isset( $row['port'] ) && is_numeric( $row['port'] ) ? (int) $row['port'] : 0;
		$db     = isset( $row['database'] ) && is_string( $row['database'] ) ? $row['database'] : '';
		$user   = isset( $row['user'] ) && is_string( $row['user'] ) ? $row['user'] : '';

		if ( '' === $id || '' === $name || '' === $host ) {
			return null;
		}

		return new ConnectionRecord(
			$id,
			$name,
			'' !== $driver ? $driver : ConnectionRecord::DRIVER_MYSQL,
			$host,
			$port,
			$db,
			$user,
			isset( $row['created_at'] ) && is_string( $row['created_at'] ) ? $row['created_at'] : '',
			isset( $row['updated_at'] ) && is_string( $row['updated_at'] ) ? $row['updated_at'] : ''
		);
	}

	/**
	 * ConnectionRecord + sealed password -> plain storage row. Plain arrays,
	 * never objects: the option table must stay readable without this
	 * plugin's classes (see the class docblock).
	 *
	 * @return array<string, mixed>
	 */
	private static function dehydrate( ConnectionRecord $record, string $password_sealed ): array {
		return array(
			'id'              => $record->id(),
			'name'            => $record->name(),
			'driver'          => $record->driver(),
			'host'            => $record->host(),
			'port'            => $record->port(),
			'database'        => $record->database(),
			'user'            => $record->user(),
			'created_at'      => $record->created_at(),
			'updated_at'      => $record->updated_at(),
			'password_sealed' => $password_sealed,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function raw_rows(): array {
		$stored = get_option( self::OPTION );

		if ( ! is_array( $stored ) ) {
			return array();
		}

		return $stored;
	}

	/**
	 * @param array<string, mixed> $rows
	 */
	private function save( array $rows ): void {
		update_option( self::OPTION, $rows, false );
	}
}
