<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\DbConnector;

defined( 'ABSPATH' ) || exit;

/**
 * The contract every external-database driver answers to. dt#19 P03's
 * foundation slice shipped MySQL (`MysqlDriver`); the driver slice after it
 * shipped PostgreSQL (`PgDriver`) to prove THIS interface -- not the MySQL
 * implementation -- is what the importer, the screen and the Pro live
 * serving actually depend on. MSSQL remains the named next driver, and it
 * will implement THIS interface rather than grow a second code path in the
 * importer or the screen.
 *
 * THE SECURITY CONTRACT, common to every driver (enforced by callers, made
 * possible by each implementation):
 *
 * 1. READ-ONLY BY CONSTRUCTION. No driver method accepts SQL from a caller.
 *    The statement vocabulary is fixed inside each driver (probe, list
 *    tables, list columns, count, select rows) and every identifier in it
 *    is whitelist-checked against the values the source itself reported
 *    (what `tables()` / `columns()` listed), then escaped -- both, always.
 *    No DDL or DML can be expressed through this interface at all, and
 *    connectors are read-only BY DESIGN; writable connections are out of
 *    scope permanently, not deferred.
 * 2. NO OUTBOUND CONNECTION except to the host:port the stored record
 *    carries. A driver connects to exactly one endpoint for its lifetime.
 * 3. FAILURES NAME THE CAUSE, NEVER THE CREDENTIALS. Connect failures
 *    classify into `ConnectorException` kinds with messages that carry no
 *    password material.
 * 4. VALUES ARE STRINGS, NULL IS ''. Snapshot rows are positional string[]
 *    (a NULL cell arrives as ''), matching what the CSV import path hands
 *    the standard table model. Cell typing happens in this plugin's own
 *    `Table\TypeCaster` later, from the ColumnType the TypeMap chose.
 *
 * @since 2.6.0
 */
interface Driver {

	/**
	 * Opens the connection (if the driver connects lazily, this forces it)
	 * and proves it usable: a trivial probe plus the visible table count.
	 *
	 * @return array{message:string, tables:int}
	 * @throws ConnectorException Classified per kind.
	 */
	public function test(): array;

	/**
	 * Every table name the configured user can see in the configured
	 * database, in source order. These names are THE whitelist every other
	 * method validates its argument against.
	 *
	 * @return string[]
	 * @throws ConnectorException
	 */
	public function tables(): array;

	/**
	 * The columns of one table, in ordinal order. `$table` must be a value
	 * this driver's own `tables()` listed; anything else is refused before
	 * any statement is built.
	 *
	 * @return array<int, array{name:string, type:string, nullable:bool}>
	 * @throws ConnectorException
	 */
	public function columns( string $table ): array;

	/**
	 * The row count of one whitelisted table, for the screen's listing and
	 * the import summary.
	 *
	 * @throws ConnectorException
	 */
	public function count_rows( string $table ): int;

	/**
	 * Streams every row of one whitelisted table as positional string[]
	 * values (NULL already mapped to ''), in source column order.
	 *
	 * @param string[] $columns Whitelisted column names, in read order.
	 * @return \Generator<int, string[]>
	 * @throws ConnectorException
	 */
	public function rows( string $table, array $columns ): \Generator;

	/**
	 * ONE page of rows of one whitelisted table, read with LIMIT/OFFSET ON
	 * THE SOURCE -- the live query-through primitive (dt#19 P03's live
	 * slice). The statement shape stays inside the fixed vocabulary (`SELECT
	 * <cols> FROM <table> LIMIT n OFFSET m`, integers only), so paging adds
	 * no new way to say anything: it reads a bounded window instead of the
	 * whole table, which is the entire point -- a live table must never
	 * download its source to draw one page.
	 *
	 * @param string[] $columns Whitelisted column names, in read order.
	 * @param int      $limit   Requested page size; the driver clamps it to
	 *                          its own MAX_PAGE_ROWS no matter what the caller asks.
	 * @param int      $offset  Zero-based row offset; negative values clamp to 0.
	 * @return list<string[]> Positional string[] values (NULL already mapped to ''),
	 *                        at most the clamped limit rows.
	 * @throws ConnectorException When the table or a column is not whitelisted,
	 *                            or the source refuses the read.
	 */
	public function page( string $table, array $columns, int $limit, int $offset ): array;

	/**
	 * Releases the connection. Safe to call more than once.
	 */
	public function close(): void;
}
