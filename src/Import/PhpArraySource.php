<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * The registered PHP-array source: a DOCUMENTED DEVELOPER SEAM.
 *
 * A developer (theme or plugin code, always server-side) registers named
 * sources through the `ops404_data_tables_php_sources` filter:
 *
 *     add_filter( 'ops404_data_tables_php_sources', function ( array $sources ): array {
 *         $sources['monthly-invoices'] = array(
 *             'label'   => __( 'Monthly invoices', 'my-plugin' ),
 *             // Optional. Without it, columns are derived from the rows'
 *             // keys (first-appearance order) and their types autodetected,
 *             // exactly like a CSV import. With it: label strings, or
 *             // arrays with label/type/currency keys for explicit types.
 *             'columns' => array( 'Number', array( 'label' => 'Total', 'type' => 'currency' ) ),
 *             // Each row maps column label => scalar value. A list-shaped
 *             // row is accepted only when explicit columns give it an
 *             // order and the lengths match.
 *             'rows'    => array(
 *                 array( 'Number' => 'INV-1', 'Total' => '$9.50' ),
 *             ),
 *         );
 *         return $sources;
 *     } );
 *
 * CAPABILITY NOTE: this seam is for developers. It runs in wp-admin only,
 * behind the `manage_options` checks the import and refresh screens already
 * enforce, but the CONTENT registered here is code, not user input -- anyone
 * who can place a filter on this site can already run code on this site. The
 * plugin still validates and bounds everything (row count, column count,
 * cell size, scalar cells only) so a sloppy registration fails loudly and
 * bounded instead of taking the admin screen down.
 *
 * A registration whose shape is wrong is IGNORED from the catalogue with a
 * `_doing_it_wrong()` notice rather than fataling every admin screen: one
 * bad third-party registration must not break the tables list. Importing or
 * refreshing that key then reports it as not registered.
 *
 * This class is pure (no WordPress state beyond the filter itself); the
 * import/refresh orchestration lives in `Sync\PhpArraySourceService`.
 *
 * @since 2.6.0
 */
final class PhpArraySource {

	public const FILTER          = 'ops404_data_tables_php_sources';
	public const MAX_ROWS        = PreparedJson::MAX_ROWS;
	public const MAX_FIELDS      = JsonMapping::MAX_FIELDS;
	public const MAX_CELL_BYTES  = JsonMapping::MAX_CELL_BYTES;
	public const MAX_KEY_BYTES   = 64;
	public const MAX_LABEL_BYTES = 512;

	/**
	 * The valid registrations, keyed by sanitized key. Invalid registrations
	 * are dropped (with a `_doing_it_wrong()`), never fatal.
	 *
	 * @return array<string,array{label:string,columns:?array<mixed>,rows:array<int,array<mixed>>}>
	 */
	public static function registered(): array {
		$raw = apply_filters( self::FILTER, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::FILTER is the literal, properly-prefixed constant 'ops404_data_tables_php_sources' declared above; phpcs cannot resolve a class-constant hook name statically.
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$sources = array();
		foreach ( $raw as $key => $entry ) {
			$sanitized = sanitize_key( is_string( $key ) ? $key : '' );
			if ( '' === $sanitized || strlen( $sanitized ) > self::MAX_KEY_BYTES || isset( $sources[ $sanitized ] ) || ! is_array( $entry ) ) {
				self::doing_it_wrong( $key );
				continue;
			}
			try {
				$sources[ $sanitized ] = self::validated_entry( $entry );
			} catch ( ImportException $error ) {
				self::doing_it_wrong( $key );
			}
		}

		return $sources;
	}

	public static function has( string $key ): bool {
		return '' !== $key && strlen( $key ) <= self::MAX_KEY_BYTES && array_key_exists( sanitize_key( $key ), self::registered() );
	}

	/**
	 * @return array{label:string,columns:?array<mixed>,rows:array<int,array<mixed>>}
	 */
	public static function resolve( string $key ): array {
		if ( '' === $key || strlen( $key ) > self::MAX_KEY_BYTES ) {
			throw self::not_registered();
		}
		$sanitized = sanitize_key( $key );
		$sources   = self::registered();
		if ( ! isset( $sources[ $sanitized ] ) ) {
			throw self::not_registered();
		}

		return $sources[ $sanitized ];
	}

	/**
	 * Materializes a registration into columns plus projected string rows.
	 * Without explicit columns, types ride the same `TypeDetector` pass a
	 * CSV import uses, over the same bounded sample.
	 *
	 * @param array{label:string,columns:?array<mixed>,rows:array<int,array<mixed>>} $source
	 * @return array{columns:ColumnSet,rows:array<int,string[]>}
	 */
	public static function materialize( array $source ): array {
		$labels = self::labels( $source );

		$rows = array();
		foreach ( $source['rows'] as $row ) {
			if ( count( $rows ) >= self::MAX_ROWS ) {
				throw new ImportException(
					esc_html(
						sprintf(
						/* translators: %d: maximum number of rows. */
							__( 'The registered PHP source exposes more than %d rows, which is over the import limit.', '404ops-data-tables' ),
							self::MAX_ROWS
						)
					)
				);
			}
			$rows[] = self::project_row( $row, $labels, null !== $source['columns'] );
		}

		$columns = null !== $source['columns']
			? self::explicit_columns( $source['columns'] )
			: Importer::build_columns( $labels, array_slice( $rows, 0, TypeDetector::SAMPLE_ROWS ), 1, 'mdy' );

		return array(
			'columns' => $columns,
			'rows'    => $rows,
		);
	}

	/**
	 * The column labels, explicit or derived from the rows' keys in
	 * first-appearance order.
	 *
	 * @param array{label:string,columns:?array<mixed>,rows:array<int,array<mixed>>} $source
	 * @return string[]
	 */
	private static function labels( array $source ): array {
		if ( null !== $source['columns'] ) {
			$labels = array();
			foreach ( $source['columns'] as $column ) {
				$raw_label = is_array( $column ) ? ( $column['label'] ?? '' ) : $column;
				$labels[]  = self::label( is_string( $raw_label ) ? $raw_label : '' );
			}

			return $labels;
		}

		$labels = array();
		foreach ( $source['rows'] as $row ) {
			if ( self::is_positional( $row ) ) {
				throw new ImportException( esc_html__( 'The registered PHP source declares no columns, so every row must map a column label to a value.', '404ops-data-tables' ) );
			}
			foreach ( array_keys( $row ) as $key ) {
				if ( ! is_string( $key ) ) {
					throw new ImportException( esc_html__( 'The registered PHP source declares no columns, so every row must map a column label to a value.', '404ops-data-tables' ) );
				}
				if ( in_array( $key, $labels, true ) ) {
					continue;
				}
				$labels[] = self::label( $key );
				if ( count( $labels ) > self::MAX_FIELDS ) {
					throw new ImportException(
						esc_html(
							sprintf(
							/* translators: %d: maximum number of columns. */
								__( 'The registered PHP source exposes more than %d columns, which is over the import limit.', '404ops-data-tables' ),
								self::MAX_FIELDS
							)
						)
					);
				}
			}
		}

		return $labels;
	}

	/**
	 * @param array<mixed>         $row
	 * @param array<string,string> $labels
	 * @return string[]
	 */
	private static function project_row( array $row, array $labels, bool $explicit ): array {
		$values = array();

		if ( self::is_positional( $row ) ) {
			if ( ! $explicit || count( $row ) !== count( $labels ) ) {
				throw new ImportException( esc_html__( 'A registered PHP row is a plain list, which only works when explicit columns give it an order and the lengths match.', '404ops-data-tables' ) );
			}
			foreach ( array_values( $row ) as $value ) {
				$values[] = self::cell( $value );
			}

			return $values;
		}

		foreach ( $labels as $label ) {
			$values[] = self::cell( array_key_exists( $label, $row ) ? $row[ $label ] : null );
		}

		// Undeclared keys fail loudly for explicit columns: a developer typo
		// silently dropping a field is worse than a clear error.
		if ( $explicit ) {
			foreach ( array_keys( $row ) as $key ) {
				if ( is_string( $key ) && ! in_array( $key, $labels, true ) ) {
					throw new ImportException(
						esc_html(
							sprintf(
							/* translators: %s: the undeclared column label. */
								__( 'The registered PHP source has a row value for "%s", which is not a declared column. Declare it or remove the value.', '404ops-data-tables' ),
								$key
							)
						)
					);
				}
			}
		}

		return $values;
	}

	/**
	 * PHP 8.0 floor: `array_is_list()` exists only from 8.1, so this is the
	 * two-line equivalent. An empty row counts as positional (it has no
	 * labels to read).
	 *
	 * @param array<mixed> $row
	 */
	private static function is_positional( array $row ): bool {
		if ( array() === $row ) {
			return true;
		}

		return array_keys( $row ) === range( 0, count( $row ) - 1 );
	}

	/**
	 * @param array<mixed> $columns
	 */
	private static function explicit_columns( array $columns ): ColumnSet {
		if ( array() === $columns || count( $columns ) > self::MAX_FIELDS || ! self::is_list( $columns ) ) {
			throw new ImportException( esc_html__( 'The registered PHP source declares an invalid column list.', '404ops-data-tables' ) );
		}

		$defs = array();
		$seq  = 1;
		$seen = array();
		foreach ( $columns as $column ) {
			$raw_label = is_array( $column ) ? ( $column['label'] ?? '' ) : $column;
			$type      = is_array( $column ) && isset( $column['type'] ) ? $column['type'] : ColumnType::TEXT;
			$currency  = is_array( $column ) && isset( $column['currency'] ) ? $column['currency'] : 'USD';
			$label     = self::label( is_string( $raw_label ) ? $raw_label : '' );
			if ( ! is_string( $type ) || ! ColumnType::is_valid( $type ) || ! is_string( $currency ) || 1 !== preg_match( '/^[A-Z]{3}$/D', $currency ) || isset( $seen[ $label ] ) ) {
				throw new ImportException( esc_html__( 'The registered PHP source declares an invalid column list.', '404ops-data-tables' ) );
			}
			$seen[ $label ] = true;
			$defs[]         = new ColumnDef( 'c' . $seq, $label, $type, $currency );
			++$seq;
		}

		return new ColumnSet( $defs );
	}

	/**
	 * PHP 8.0 floor: `array_is_list()` equivalent, shared by the two callers
	 * above (see is_positional()'s note).
	 *
	 * @param array<mixed> $values
	 */
	private static function is_list( array $values ): bool {
		if ( array() === $values ) {
			return true;
		}

		return array_keys( $values ) === range( 0, count( $values ) - 1 );
	}

	/**
	 * @param array<mixed> $entry
	 * @return array{label:string,columns:?array<mixed>,rows:array<int,array<mixed>>}
	 */
	private static function validated_entry( array $entry ): array {
		$raw_label = $entry['label'] ?? '';
		$label     = is_string( $raw_label ) ? trim( $raw_label ) : '';
		if ( '' === $label || strlen( $label ) > self::MAX_LABEL_BYTES || ! mb_check_encoding( $label, 'UTF-8' ) ) {
			throw new ImportException( esc_html__( 'A PHP source registration needs a usable label.', '404ops-data-tables' ) );
		}

		$columns = array_key_exists( 'columns', $entry ) ? $entry['columns'] : null;
		if ( null !== $columns && ( ! is_array( $columns ) || ! self::is_list( $columns ) ) ) {
			throw new ImportException( esc_html__( 'A PHP source registration\'s "columns" must be a list.', '404ops-data-tables' ) );
		}

		$rows = $entry['rows'] ?? null;
		if ( ! is_array( $rows ) || count( $rows ) > self::MAX_ROWS ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: %d: maximum number of rows. */
						__( 'A PHP source registration needs a "rows" list of at most %d rows.', '404ops-data-tables' ),
						self::MAX_ROWS
					)
				)
			);
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				throw new ImportException( esc_html__( 'A PHP source registration\'s rows must each be an array.', '404ops-data-tables' ) );
			}
		}

		return array(
			'label'   => $label,
			'columns' => $columns,
			'rows'    => array_values( $rows ),
		);
	}

	private static function label( string $label ): string {
		$label = trim( $label );
		if ( '' === $label || strlen( $label ) > self::MAX_LABEL_BYTES || ! mb_check_encoding( $label, 'UTF-8' ) ) {
			throw new ImportException( esc_html__( 'A registered PHP source has an empty or unusable column label.', '404ops-data-tables' ) );
		}

		return $label;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private static function cell( $value ) {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}
		if ( is_string( $value ) ) {
			if ( strlen( $value ) > self::MAX_CELL_BYTES || ! mb_check_encoding( $value, 'UTF-8' ) ) {
				throw new ImportException(
					esc_html(
						sprintf(
						/* translators: %d: maximum cell size in bytes. */
							__( 'A registered PHP source cell is over the %d-byte limit or is not valid UTF-8.', '404ops-data-tables' ),
							self::MAX_CELL_BYTES
						)
					)
				);
			}

			return $value;
		}

		throw new ImportException( esc_html__( 'A registered PHP source cell is an array or object; only scalar values can be imported.', '404ops-data-tables' ) );
	}

	/**
	 * @param mixed $key The registration key as the developer wrote it.
	 */
	private static function doing_it_wrong( $key ): void {
		_doing_it_wrong(
			'ops404_data_tables_php_sources',
			sprintf(
				/* translators: %s: the invalid registration key. */
				esc_html__( 'The registration "%s" under the ops404_data_tables_php_sources filter is invalid and was ignored. Each source needs a non-empty key, a "label", and a "rows" list of column-label => scalar-value maps (or explicit "columns" with list-shaped rows).', '404ops-data-tables' ),
				esc_html( is_string( $key ) ? $key : '' )
			),
			'2.6.0'
		);
	}

	private static function not_registered(): ImportException {
		return new ImportException(
			esc_html__( 'No PHP array source is registered under that key any more. The table still shows its previous data; ask the developer who registered the source, or re-import the data as a file.', '404ops-data-tables' )
		);
	}
}
