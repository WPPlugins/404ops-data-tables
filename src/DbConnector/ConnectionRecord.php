<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\DbConnector;

defined( 'ABSPATH' ) || exit;

/**
 * One external database connection's configuration, WITHOUT its password.
 *
 * The password is deliberately not a field of this object: every read path
 * that hands a record to a screen, a list table or a log gets an object
 * that structurally CANNOT carry the secret. `Connections` keeps the sealed
 * ciphertext in its own storage shape and exposes it only through
 * `Connections::reveal_password()`, whose only caller is `DriverFactory`.
 * "Credentials are never rendered back" is therefore a property of the type
 * system here, not a discipline every caller has to remember.
 *
 * Immutable; `with_*` returns a copy.
 *
 * @since 2.6.0
 */
final class ConnectionRecord {

	/**
	 * The drivers this build can open. MySQL ships since dt#19 P03's
	 * foundation slice; PostgreSQL since the driver slice that proved the
	 * `Driver` contract generalizes (each connection's `driver` value picks
	 * the implementation in `DriverFactory`). MSSQL remains named deferred
	 * work. Writable connections are out of scope permanently for ALL of
	 * them: read-only is BY DESIGN, not per-driver.
	 */
	public const DRIVER_MYSQL    = 'mysql';
	public const DRIVER_POSTGRES = 'postgres';

	/**
	 * Every driver name a stored record may carry, for validation -- one
	 * list, so the CRUD layer, the factory and the form's select cannot
	 * drift apart.
	 *
	 * @return array<string, string> value => human label.
	 */
	public static function drivers(): array {
		return array(
			self::DRIVER_MYSQL    => __( 'MySQL / MariaDB', '404ops-data-tables' ),
			self::DRIVER_POSTGRES => __( 'PostgreSQL (experimental)', '404ops-data-tables' ),
		);
	}

	private string $id;
	private string $name;
	private string $driver;
	private string $host;
	private int $port;
	private string $database;
	private string $user;
	private string $created_at;
	private string $updated_at;

	public function __construct(
		string $id,
		string $name,
		string $driver,
		string $host,
		int $port,
		string $database,
		string $user,
		string $created_at = '',
		string $updated_at = ''
	) {
		$this->id         = $id;
		$this->name       = $name;
		$this->driver     = $driver;
		$this->host       = $host;
		$this->port       = $port;
		$this->database   = $database;
		$this->user       = $user;
		$this->created_at = $created_at;
		$this->updated_at = $updated_at;
	}

	public function id(): string {
		return $this->id;
	}

	public function name(): string {
		return $this->name;
	}

	public function driver(): string {
		return $this->driver;
	}

	/** The host as configured, verbatim. */
	public function host(): string {
		return $this->host;
	}

	public function port(): int {
		return $this->port;
	}

	public function database(): string {
		return $this->database;
	}

	public function user(): string {
		return $this->user;
	}

	public function created_at(): string {
		return $this->created_at;
	}

	public function updated_at(): string {
		return $this->updated_at;
	}

	/**
	 * A short human label for lists and notices: name (user@host:port/db).
	 * Config values only -- the password is not part of this record and can
	 * never leak into a label built from one.
	 */
	public function label(): string {
		return sprintf(
			'%s (%s@%s:%d/%s)',
			$this->name,
			$this->user,
			$this->host,
			$this->port,
			$this->database
		);
	}

	public function with_name( string $name ): self {
		$copy       = clone $this;
		$copy->name = $name;
		return $copy;
	}

	public function with_driver( string $driver ): self {
		$copy         = clone $this;
		$copy->driver = $driver;
		return $copy;
	}

	public function with_endpoint( string $host, int $port, string $database, string $user ): self {
		$copy           = clone $this;
		$copy->host     = $host;
		$copy->port     = $port;
		$copy->database = $database;
		$copy->user     = $user;
		return $copy;
	}

	public function with_updated_at( string $updated_at ): self {
		$copy             = clone $this;
		$copy->updated_at = $updated_at;
		return $copy;
	}
}
