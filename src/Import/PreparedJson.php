<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Import;

use Ops404DataTables\Sync\JsonSourceConfig;
use Ops404DataTables\Table\ColumnSet;

/**
 * Owned private row spool. Close explicitly before redirect/exit; destruction
 * is a fallback. It never owns or deletes a caller's uploaded file.
 */
final class PreparedJson {
	public const MAX_ROWS        = 50000;
	public const MAX_SPOOL_BYTES = 20971520;
	public const MAX_ROW_BYTES   = 524288;

	/** @var resource|null */
	private $stream;
	private int $count = 0;
	private int $bytes = 0;
	private JsonSourceConfig $config;
	private ColumnSet $columns;

	public function __construct( JsonSourceConfig $config, ColumnSet $columns ) {
		// tmpfile creates an exclusively owned OS temporary file, not public uploads.
		$this->stream  = tmpfile();
		$this->config  = $config;
		$this->columns = $columns;
		if ( ! is_resource( $this->stream ) ) {
			$this->stream = null;
			throw self::failed();
		}
		$stat = fstat( $this->stream );
		if ( false === $stat || 0 !== ( $stat['mode'] & 0077 ) ) {
			$this->close();
			throw self::failed();
		}
	}

	/** @param string[] $row */
	public function append( array $row ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Strict encoding; do not repair or change source cells.
		$encoded = json_encode( $row );
		if ( ! is_string( $encoded ) || strlen( $encoded ) + 1 > self::MAX_ROW_BYTES || $this->count >= self::MAX_ROWS || $this->bytes + strlen( $encoded ) + 1 > self::MAX_SPOOL_BYTES || count( $row ) !== $this->columns->count() ) {
			throw new ImportException( esc_html__( 'The projected JSON rows exceed the import limits. No partial replacement was published.', '404ops-data-tables' ) );
		}
		$line = $encoded . "\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Private owned stream; never a WordPress content file.
		if ( ! is_resource( $this->stream ) || fwrite( $this->stream, $line ) !== strlen( $line ) ) {
			throw self::failed();
		}
		++$this->count;
		$this->bytes += strlen( $line );
	}

	/** @return \Generator<int,string[]> */
	public function rows(): \Generator {
		if ( ! is_resource( $this->stream ) || ! rewind( $this->stream ) ) {
			throw self::failed();
		}
		$read = 0;
		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Stream EOF is checked after reading every complete line.
		while ( false !== ( $line = fgets( $this->stream, self::MAX_ROW_BYTES + 1 ) ) ) {
			$row = json_decode( $line, true );
			if ( ! is_array( $row ) || count( $row ) !== $this->columns->count() || array_values( $row ) !== $row ) {
				throw self::failed();
			}
			foreach ( $row as $cell ) {
				if ( ! is_string( $cell ) ) {
					throw self::failed();
				}
			}
			++$read;
			yield $row;
		}
		if ( $read !== $this->count || ! feof( $this->stream ) ) {
			throw self::failed();
		}
	}

	/** @return array<int,string[]> */
	public function preview( int $limit = 10 ): array {
		$limit = max( 1, min( 50, $limit ) );
		$rows  = array();
		foreach ( $this->rows() as $row ) {
			$rows[] = $row;
			if ( count( $rows ) >= $limit ) {
				break;
			}
		}
		return $rows;
	}

	public function count(): int {
		return $this->count; }
	public function config(): JsonSourceConfig {
		return $this->config; }
	public function columns(): ColumnSet {
		return $this->columns; }

	/** Hash all projected rows, not just the displayed sample. */
	public function fingerprint(): string {
		if ( ! is_resource( $this->stream ) || ! rewind( $this->stream ) ) {
			throw self::failed();
		}
		$hash = hash_init( 'sha256' );
		if ( hash_update_stream( $hash, $this->stream ) !== $this->bytes || ! rewind( $this->stream ) ) {
			throw self::failed();
		}
		return hash_final( $hash );
	}

	public function close(): void {
		if ( is_resource( $this->stream ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases and deletes only tmpfile's owned spool.
			fclose( $this->stream );
		}
		$this->stream = null;
	}

	public function __destruct() {
		$this->close(); }

	private static function failed(): ImportException {
		return new ImportException( esc_html__( 'The private JSON import buffer could not be read or written. Existing data was retained.', '404ops-data-tables' ) );
	}
}
