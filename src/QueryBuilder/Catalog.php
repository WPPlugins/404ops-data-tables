<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * The live schema the builder may use: every ALLOWED table of the site's own
 * database with its columns, as `information_schema` reports them NOW.
 *
 * This is the whitelist every identifier in a definition is proved against
 * (the Compiler refuses any table or column not listed here), and the list
 * the builder UI draws from. It is re-read per request -- never cached
 * across requests -- so a dropped column refuses a refresh instead of being
 * quoted blindly.
 *
 * `from_rows()` is pure (the unit tests build catalogs by hand);
 * `load()` is the one WordPress-side reader. Both apply the SchemaPolicy:
 * a refused table never enters the catalog at all, so it cannot be listed,
 * suggested, joined or quoted.
 *
 * @since 3.19.0
 */
final class Catalog {

	/** A bound on what the builder lists; a site with more allowed tables sees the first MAX_TABLES by name. */
	public const MAX_TABLES = 300;

	/** @var array<string,array<string,array{type:string,column_type:string}>> table => column => types, in ordinal order */
	private array $tables;

	/**
	 * @param array<string,array<string,array{type:string,column_type:string}>> $tables
	 */
	private function __construct( array $tables ) {
		$this->tables = $tables;
	}

	/**
	 * @param string[]                                                                   $table_names Every BASE TABLE in the database.
	 * @param list<array{table:string,column:string,data_type:string,column_type:string}> $columns   Columns, in ordinal order.
	 */
	public static function from_rows( array $table_names, array $columns, SchemaPolicy $policy ): self {
		$allowed = array();
		sort( $table_names, SORT_STRING );
		foreach ( $table_names as $name ) {
			if ( null === $policy->table_refusal( $name ) ) {
				$allowed[ $name ] = array();
				if ( count( $allowed ) >= self::MAX_TABLES ) {
					break;
				}
			}
		}

		foreach ( $columns as $row ) {
			$table  = $row['table'];
			$column = $row['column'];
			if ( ! isset( $allowed[ $table ] ) || ! SchemaPolicy::is_identifier( $column ) ) {
				continue;
			}
			$allowed[ $table ][ $column ] = array(
				'type'        => strtolower( $row['data_type'] ),
				'column_type' => strtolower( $row['column_type'] ),
			);
		}

		// A table whose every column is unlisted has nothing to offer.
		return new self(
			array_filter(
				$allowed,
				static function ( array $cols ): bool {
					return array() !== $cols;
				}
			)
		);
	}

	/**
	 * Reads the allowed tables and their columns from information_schema,
	 * for `DATABASE()` only -- the site's own database, never another schema
	 * on the same server.
	 */
	public static function load( SchemaPolicy $policy ): self {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a metadata read of the live schema; caching it would let a dropped column be quoted after it is gone.
			$names = $wpdb->get_col( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'" );
			$names = is_array( $names ) ? array_map( 'strval', $names ) : array();

			$allowed = array();
			foreach ( $names as $name ) {
				if ( null === $policy->table_refusal( $name ) ) {
					$allowed[] = $name;
				}
			}
			$allowed = array_slice( $allowed, 0, self::MAX_TABLES );

			$columns = array();
			if ( array() !== $allowed ) {
				$placeholders = implode( ', ', array_fill( 0, count( $allowed ), '%s' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- metadata read, uncached for the reason above; $placeholders is a run of literal %s, one per allowed table name, each passed as a prepared value.
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders}) ORDER BY TABLE_NAME, ORDINAL_POSITION", $allowed ), ARRAY_N );
				foreach ( is_array( $rows ) ? $rows : array() as $row ) {
					$columns[] = array(
						'table'       => (string) $row[0],
						'column'      => (string) $row[1],
						'data_type'   => (string) $row[2],
						'column_type' => (string) $row[3],
					);
				}
			}
		} finally {
			$wpdb->suppress_errors( $suppress );
		}

		return self::from_rows( $names, $columns, $policy );
	}

	public function has_table( string $table ): bool {
		return isset( $this->tables[ $table ] );
	}

	/**
	 * @return array{type:string,column_type:string}|null
	 */
	public function column( string $table, string $column ): ?array {
		return $this->tables[ $table ][ $column ] ?? null;
	}

	/**
	 * @return string[] Column names of one table, in ordinal order.
	 */
	public function columns( string $table ): array {
		return array_keys( $this->tables[ $table ] ?? array() );
	}

	/**
	 * @return string[] Allowed table names, sorted.
	 */
	public function tables(): array {
		return array_keys( $this->tables );
	}

	/**
	 * The comparison family of a column's DATA_TYPE: integer, decimal, date,
	 * time or text. Decides the operators it offers and how a value is
	 * typed into its placeholder.
	 */
	public static function comparison_kind( string $data_type ): string {
		$type = strtolower( $data_type );
		if ( in_array( $type, array( 'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'year', 'bit' ), true ) ) {
			return 'integer';
		}
		if ( in_array( $type, array( 'decimal', 'numeric', 'float', 'double', 'real' ), true ) ) {
			return 'decimal';
		}
		if ( in_array( $type, array( 'date', 'datetime', 'timestamp' ), true ) ) {
			return 'date';
		}
		if ( 'time' === $type ) {
			return 'time';
		}

		return 'text';
	}

	/**
	 * The operators a column family offers. The builder UI draws exactly
	 * these; the Compiler refuses any other pairing.
	 *
	 * @return list<string>
	 */
	public static function operators_for( string $family ): array {
		if ( 'text' === $family ) {
			return array( 'eq', 'ne', 'contains', 'not_contains', 'starts', 'ends', 'in', 'is_empty', 'not_empty' );
		}
		if ( 'date' === $family || 'time' === $family ) {
			return array( 'eq', 'ne', 'lt', 'lte', 'gt', 'gte', 'is_empty', 'not_empty' );
		}

		return array( 'eq', 'ne', 'lt', 'lte', 'gt', 'gte', 'in', 'is_empty', 'not_empty' );
	}
}
