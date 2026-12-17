<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\QueryLock;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\JsonInspection;
use Ops404DataTables\Import\JsonPointer;
use Ops404DataTables\Import\JsonReader;
use Ops404DataTables\Import\PreparedJson;
use Ops404DataTables\Import\Report;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\TableDef;

/** Internal application service. Admin callers own capability/nonce enforcement. */
final class JsonSourceService {
	private Importer $importer;
	private TableRepository $tables;
	private SourceFileStore $store;

	public function __construct( Importer $importer, ?TableRepository $tables = null, ?SourceFileStore $store = null ) {
		$this->importer = $importer;
		$this->tables   = $tables ?? new TableRepository();
		$this->store    = $store ?? new SourceFileStore();
	}

	/** Save only against the source/columns the administrator actually inspected. */
	public function save_config( TableDef $expected, JsonSourceConfig $config, string $schedule = 'manual' ): bool {
		$config->mapping()->columns( $expected->columns() );
		$schedule = 'url' === $config->kind() ? Schedules::sanitize( $schedule ) : Schedules::MANUAL;
		try {
			return QueryLock::run(
				$expected->id(),
				function () use ( $expected, $config, $schedule ): bool {
					$current = $this->tables->find( $expected->id(), true );
					if ( null === $current || $current->fingerprint() !== $expected->fingerprint() || $current->source_type() !== $expected->source_type() || $current->source_ref() !== $expected->source_ref() || $current->active_batch_id() !== $expected->active_batch_id() || $current->settings() !== $expected->settings() || $current->sync_schedule() !== $expected->sync_schedule() || $current->sync_new_cols() !== $expected->sync_new_cols() ) {
						throw new ImportException( esc_html__( 'The table or source changed before these JSON settings were saved. Reload and try again.', '404ops-data-tables' ) );
					}
					return $this->tables->update_source( $current->id(), 'url' === $config->kind() ? Sources::JSON_URL : Sources::JSON, $config->to_json(), $schedule, $current->sync_new_cols() )
					&& $this->tables->schedule_next( $current->id(), Schedules::next_run( $schedule ) );
				}
			);
		} catch ( QueryException $error ) {
			throw new ImportException( esc_html__( 'The table could not be reserved to save JSON settings. Reload and retry.', '404ops-data-tables' ) );
		}
	}

	public function prepare_file( string $path, JsonSourceConfig $config, ?ColumnSet $columns = null, string $date_order = 'mdy' ): PreparedJson {
		if ( 'file' !== $config->kind() ) {
			throw self::wrong_kind();
		}
		return $this->prepare( array( self::read_file( $path ) ), $config, $columns, $date_order );
	}

	public function prepare_url( JsonSourceConfig $config, ?ColumnSet $columns = null, string $date_order = 'mdy' ): PreparedJson {
		if ( 'url' !== $config->kind() ) {
			throw self::wrong_kind();
		}
		return $this->prepare( JsonRemoteSource::pages( $config ), $config, $columns, $date_order );
	}

	/** Trusted adapter seam: pages must already be bounded and authenticated by their source.
	 * @param iterable<mixed> $pages Fully bounded parsed pages.
	 */
	public function prepare( iterable $pages, JsonSourceConfig $config, ?ColumnSet $columns = null, string $date_order = 'mdy' ): PreparedJson {
		$mapping = $config->mapping();
		$columns = $mapping->columns( $columns );
		$pointer = new JsonPointer( $config->records_pointer() );
		$buffer  = new PreparedJson( $config, $columns );
		try {
			foreach ( $pages as $tree ) {
				$records = $pointer->select( $tree );
				if ( ! $records['found'] || ! is_array( $records['value'] ) ) {
					throw new ImportException( esc_html__( 'The JSON records path must select an array of objects.', '404ops-data-tables' ) );
				}
				foreach ( $records['value'] as $record ) {
					if ( ! $record instanceof \stdClass ) {
						throw new ImportException( esc_html__( 'Each JSON record must be an object.', '404ops-data-tables' ) );
					}
					$buffer->append( $mapping->project( $record, $columns, $date_order ) );
				}
			}
			if ( 0 === $buffer->count() && ! $config->allow_empty() ) {
				throw new ImportException( esc_html__( 'The JSON records array is empty. Existing data was retained; explicitly allow empty results to publish an empty table.', '404ops-data-tables' ) );
			}
			return $buffer;
		} catch ( \Throwable $error ) {
			$buffer->close();
			throw $error;
		}
	}

	/** @return array{table_id:int,report:Report} Consumes and closes the prepared buffer. */
	public function create( PreparedJson $prepared, string $name ): array {
		try {
			$config = $prepared->config();
			return $this->importer->create_from_rows( $prepared->rows(), $name, 'url' === $config->kind() ? Sources::JSON_URL : Sources::JSON, $config->to_json(), false, 'mdy', $prepared->columns() );
		} finally {
			$prepared->close();
		}
	}

	/**
	 * Re-reads a JSON source through its saved config: a URL source is
	 * fetched again; a FILE source re-reads the copy `SourceFileStore`
	 * retained at import (dt#18) -- its CURRENT bytes, exactly like the URL
	 * path re-fetches whatever the endpoint now serves (the recorded sha256
	 * is import-time provenance, not a freshness lock). The replacement
	 * itself is `Importer::resync()`'s chunked replace path, which leaves
	 * the previous batch live on any failure.
	 */
	public function refresh( TableDef $table ): Report {
		if ( Sources::JSON_URL === $table->source_type() ) {
			$prepared = $this->prepare_url( JsonSourceConfig::from_json( $table->source_ref() ), $table->columns(), (string) $table->setting( 'date_order' ) );

			return $this->apply_prepared( $table, $prepared );
		}
		if ( Sources::JSON !== $table->source_type() ) {
			throw self::wrong_kind();
		}
		$config = JsonSourceConfig::from_json( $table->source_ref() );
		$file   = $config->file();
		if ( null === $file ) {
			throw new ImportException( esc_html__( 'This table was imported without keeping a copy of its JSON file, so there is nothing to re-read. Re-run the JSON import to make it refreshable.', '404ops-data-tables' ) );
		}
		$path     = $this->store->locate( $file['rel'] );
		$prepared = $this->prepare_file( $path, $config, $table->columns(), (string) $table->setting( 'date_order' ) );

		return $this->apply_prepared( $table, $prepared );
	}

	/** Consume a reviewed file replacement or URL refresh without refetching it. */
	public function apply_prepared( TableDef $table, PreparedJson $prepared ): Report {
		try {
			$type = 'url' === $prepared->config()->kind() ? Sources::JSON_URL : Sources::JSON;
			if ( $table->source_type() !== $type || ! self::same_config( $table->source_ref(), $prepared->config() ) ) {
				throw new ImportException( esc_html__( 'Save these JSON source settings before replacing the table data.', '404ops-data-tables' ) );
			}
			return $this->importer->resync( $table, $prepared->rows(), false, $prepared->columns() );
		} finally {
			$prepared->close();
		}
	}

	/**
	 * Whether a STORED source_ref is the same saved settings as a request's
	 * config, IGNORING the retained-file token. Since dt#18 a create/replace
	 * of a file-kind source records the private copy's token on the stored
	 * descriptor AFTER the reviewed settings are proven -- the request's own
	 * config never carries it -- so byte equality would reject every replace
	 * that follows a create (the browser flow replays byte-identical settings
	 * and hung on the rejected redirect). The token is bookkeeping; the
	 * CONTENT is the contract.
	 */
	private static function same_config( string $stored, JsonSourceConfig $config ): bool {
		if ( $stored === $config->to_json() ) {
			return true;
		}
		try {
			$current = JsonSourceConfig::from_json( $stored );
		} catch ( ImportException $error ) {
			return false;
		}
		return $current->content_json() === $config->content_json();
	}

	/** @return array{paths:array<int,array{path:string,kinds:string[],samples:string[]}>,rows_inspected:int,truncated:bool} */
	public static function inspect_file( string $path, string $records_pointer = '' ): array {
		return JsonInspection::inspect( self::read_file( $path ), $records_pointer );
	}

	/**
	 * First page only: discovery does not certify that the entire source imports.
	 * @return array{paths:array<int,array{path:string,kinds:string[],samples:string[]}>,rows_inspected:int,truncated:bool}
	 */
	public static function inspect_url( string $url, string $records_pointer = '' ): array {
		return JsonInspection::inspect( JsonRemoteSource::fetch_page( $url, microtime( true ) + JsonRemoteSource::BUDGET_SECONDS ), $records_pointer );
	}

	/** @return mixed */
	private static function read_file( string $path ) {
		if ( false !== strpos( $path, '://' ) || ! is_file( $path ) || is_link( $path ) ) {
			throw self::wrong_kind();
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Caller-owned local upload temporary file, never a remote URL.
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			throw self::wrong_kind();
		}
		try {
			$body = stream_get_contents( $handle, JsonReader::MAX_BYTES + 1 );
			if ( false === $body ) {
				throw self::wrong_kind();
			}
			return JsonReader::decode( $body );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Does not delete the caller's file.
			fclose( $handle );
		}
	}

	private static function wrong_kind(): ImportException {
		return new ImportException( esc_html__( 'The JSON source kind or local upload is invalid.', '404ops-data-tables' ) );
	}
}
