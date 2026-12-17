<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\SyncLogRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\CsvReader;
use Ops404DataTables\Import\DeclaredRowState;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\OdsReader;
use Ops404DataTables\Import\PhpArraySource;
use Ops404DataTables\Import\Report;
use Ops404DataTables\Import\SheetLayoutReader;
use Ops404DataTables\Import\SheetMerges;
use Ops404DataTables\Import\XlsReader;
use Ops404DataTables\Import\XlsxReader;
use Ops404DataTables\Import\WooCustomerQuery;
use Ops404DataTables\Import\WooOrderQuery;
use Ops404DataTables\Import\WpContentQuery;
use Ops404DataTables\Import\WooProductQuery;
use Ops404DataTables\Sheets\CredentialsStore;
use Ops404DataTables\Sheets\SheetsException;
use Ops404DataTables\Sheets\SheetsSourceRef;
use Ops404DataTables\Sheets\SheetsSourceService;
use Ops404DataTables\Table\TableDef;

/**
 * Manual refresh for RETAINED file-based sources (CSV, XLSX, XML, JSON file),
 * the registered PHP-array sources, this site's own WordPress-content
 * snapshots, and the private Google Sheets source.
 *
 * THE REPLACEMENT PATH IS THE IMPORT'S PATH. Every kind funnels into
 * `Importer::resync()`, which writes a NEW batch and promotes it in one
 * single-column update: a source that turns out to be missing, garbled or
 * over-cap dies BEFORE publication and leaves the previous batch live. This
 * service adds none of its own atomicity -- it only refuses to start when
 * the source cannot be read, and reports honestly what the replacement did.
 *
 * THE REPORT IS POSITION-WISE, AND SAYS SO. Before the replacement, the old
 * batch's row hashes are spooled to a tmpfile (64 bytes per row, capped --
 * a table over `DIFF_MAX_ROWS` degrades to totals-only rather than growing
 * the spool unboundedly). After the promotion, the new batch is streamed and
 * compared position by position. "3 changed" therefore means "3 positions
 * hold different cells now", not a key-based row diff -- reordering a source
 * reports most rows as changed, which is the honest description of a
 * positional replace.
 *
 * Refresh is deliberately NOT a sync: it never moves `next_sync_at`, never
 * touches a schedule, and never runs from cron in this slice. It records the
 * same last_status/last_error pair a sync would, so the Source tab tells the
 * truth about the last data replacement of any kind.
 *
 * @since 2.6.0
 */
final class FileRefreshService {

	/** Above this old-row count the diff degrades to totals-only (spool stays bounded). */
	public const DIFF_MAX_ROWS = 200000;

	private TableRepository $tables;
	private RowRepository $rows;
	private Importer $importer;
	private SourceFileStore $store;
	private JsonSourceService $json;

	public function __construct( TableRepository $tables, RowRepository $rows, Importer $importer, ?SourceFileStore $store = null, ?JsonSourceService $json = null ) {
		$this->tables   = $tables;
		$this->rows     = $rows;
		$this->importer = $importer;
		$this->store    = $store ?? new SourceFileStore();
		$this->json     = $json ?? new JsonSourceService( $importer, $tables, $this->store );
	}

	/**
	 * Source types this service can refresh. Distinct from
	 * `SyncRunner::syncable_source_types()`: URL-based sources keep "Sync
	 * now", and these keep "Refresh source" -- a link to a re-read of the
	 * RETAINED copy, not a network fetch. The WordPress-content source
	 * (dt#21 P10) is its own kind of retained source: the stored descriptor
	 * IS the source, and refreshing re-runs it against the site's CURRENT
	 * content. The Google Sheets source (dt#20 P02) has the retained-copy
	 * shape too -- its descriptor IS the source -- but its re-read IS a
	 * network fetch (Google's values API), bounded and classified like the
	 * other remote fetches; a schedule for it stays deferred with every
	 * other cron decision.
	 *
	 * @return string[]
	 */
	public static function refreshable_source_types(): array {
		return array( Sources::CSV, Sources::XLSX, Sources::XLS, Sources::ODS, Sources::XML, Sources::JSON, Sources::PHP_ARRAY, Sources::WP_CONTENT, Sources::WOO_PRODUCT, Sources::WOO_ORDER, Sources::WOO_CUSTOMER, Sources::SHEETS, Sources::SITE_QUERY );
	}

	/**
	 * Whether the list should offer the refresh link at all. Offered only
	 * where it can work, exactly like the "Sync now" link: a pre-retention
	 * CSV table, a JSON file source whose upload was never kept, or a PHP
	 * array source whose registration is gone all render no link rather than
	 * a button that can only fail.
	 *
	 * Static so the list table can ask it per row without wiring; $store
	 * exists for tests that run against an isolated store root -- production
	 * callers omit it and get the canonical uploads-rooted store.
	 */
	public static function can_refresh( TableDef $table, ?SourceFileStore $store = null ): bool {
		if ( ! in_array( $table->source_type(), self::refreshable_source_types(), true ) ) {
			return false;
		}

		$store = $store ?? new SourceFileStore();

		return self::can_refresh_from_store( $table, $store );
	}

	/**
	 * The instance form, for a service that was BUILT with its store: the
	 * answer is about the SAME store `refresh()` will read, so a caller
	 * running an isolated root (tests, a second wired instance) can never
	 * be told "refreshable" by one store and failed by another.
	 */
	public function can_refresh_via_own_store( TableDef $table ): bool {
		if ( ! in_array( $table->source_type(), self::refreshable_source_types(), true ) ) {
			return false;
		}

		return self::can_refresh_from_store( $table, $this->store );
	}

	/**
	 * The shared per-source checks, on a KNOWN store.
	 */
	private static function can_refresh_from_store( TableDef $table, SourceFileStore $store ): bool {
		try {
			switch ( $table->source_type() ) {
				case Sources::CSV:
				case Sources::XLSX:
				case Sources::XLS:
				case Sources::ODS:
				case Sources::XML:
					$ref = FileSourceRef::from_json( $table->source_ref() );

					return $store->exists( $ref->rel() );
				case Sources::JSON:
					$config = JsonSourceConfig::from_json( $table->source_ref() );
					$file   = $config->file();

					return null !== $file && $store->exists( $file['rel'] );
				case Sources::PHP_ARRAY:
					return PhpArraySource::has( $table->source_ref() );
				case Sources::WP_CONTENT:
					// The retained source IS the stored descriptor: a
					// well-formed query is refreshable. Whether the query is
					// still PERMITTED (an extended-status query needs a user
					// who may read unpublished content) is checked again at
					// refresh time, in the service.
					try {
						WpContentQuery::from_json( $table->source_ref() );

						return true;
					} catch ( ImportException $query_error ) {
						return false;
					}
				case Sources::WOO_PRODUCT:
					// The same shape, one catalog later: the retained source
					// IS the stored product query, and a well-formed one is
					// refreshable. Whether WooCommerce is still active, and
					// whether the query is still PERMITTED (a drafts-
					// included query needs a user who may edit products),
					// is checked again at refresh time, in the service.
					try {
						WooProductQuery::from_json( $table->source_ref() );

						return true;
					} catch ( ImportException $product_query_error ) {
						return false;
					}
				case Sources::WOO_ORDER:
					// The same shape, one store later: the retained source
					// IS the stored order query, and a well-formed one is
					// refreshable. Whether WooCommerce is still active,
					// and whether the reader still holds the shop's order
					// capability, is checked again at refresh time, in the
					// service -- a scheduled run without a user records the
					// honest failure, exactly as the products source's
					// extended queries do.
					try {
						WooOrderQuery::from_json( $table->source_ref() );

						return true;
					} catch ( ImportException $order_query_error ) {
						return false;
					}
				case Sources::WOO_CUSTOMER:
					// Same shape, one more store: the retained source IS the
					// stored customer query. WooCommerce still being active
					// and the reader holding manage_woocommerce are checked
					// again at refresh time, in the service.
					try {
						WooCustomerQuery::from_json( $table->source_ref() );

						return true;
					} catch ( ImportException $customer_query_error ) {
						return false;
					}
				case Sources::SHEETS:
					// Same shape: the retained source IS the stored
					// descriptor, and a well-formed one is refreshable.
					// Whether credentials exist, and whether Google still
					// honours them, is checked at refresh time in
					// `Sheets\SheetsSourceService`, which fails with the
					// sentence that names the fix rather than hiding the
					// link.
					try {
						SheetsSourceRef::from_json( $table->source_ref() );

						return true;
					} catch ( ImportException $ref_error ) {
						return false;
					}
				case Sources::SITE_QUERY:
					// The stored definition IS the source: a parseable one is
					// refreshable. Whether it still compiles against the
					// current schema and policy is decided at refresh time,
					// where a refusal names its reason and keeps the rows.
					return SiteQuerySourceService::is_refreshable( $table );
			}
		} catch ( ImportException $error ) {
			return false;
		}

		return false;
	}

	/**
	 * Runs one refresh and reports what it did.
	 *
	 * @return array{report:Report,rows:int,added:int,removed:int,changed:int,diffed:bool}
	 * @throws ImportException When the source is missing or garbled (the
	 *                         table is untouched), or ownership was lost.
	 */
	public function refresh( TableDef $table ) {
		$old_count = $table->row_count();
		$spool     = $this->spool_old_hashes( $table->id(), $table->active_batch_id(), $old_count );

		try {
			try {
				$report = $this->replace( $table );
			} catch ( ImportException $error ) {
				$this->record( $table->id(), $table->sync_schedule(), SyncLogRepository::STATUS_FAILED, $error->getMessage() );
				throw $error;
			}

			$fresh = $this->tables->find( $table->id() );
			if ( null === $fresh ) {
				throw new ImportException( esc_html__( 'The table disappeared during the refresh. Reload the tables list to check its state.', '404ops-data-tables' ) );
			}

			$counts = $this->diff( $spool, $old_count, $fresh );
			$this->record( $table->id(), $table->sync_schedule(), SyncLogRepository::STATUS_OK, '' );

			// dt#9 saved cleaning recipes: rows arrived or changed (or the
			// diff could not tell -- never-diffed or over the spool cap), so
			// the table's recipes are MARKED for review. A mark only: no
			// provider call happens here, scheduled or manual -- a recipe is
			// re-proposed when an admin runs it, never re-applied unattended.
			if ( $counts['added'] > 0 || $counts['changed'] > 0 || ( ! $counts['diffed'] && $fresh->row_count() > 0 ) ) {
				\Ops404DataTables\Ai\RecipeBook::after_refresh( $this->tables, $fresh );
			}

			return array(
				'report'  => $report,
				'rows'    => $fresh->row_count(),
				'added'   => $counts['added'],
				'removed' => $counts['removed'],
				'changed' => $counts['changed'],
				'diffed'  => $counts['diffed'],
			);
		} finally {
			if ( null !== $spool ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Private owned tmpfile spool, per PreparedJson's precedent.
				fclose( $spool );
			}
		}
	}

	/**
	 * The first rows of a RETAINED SPREADSHEET OR CSV source as the source
	 * holds them now, keyed by the table's column keys -- the "before" side
	 * of the source-transformations preview (dt#29). Null for every other
	 * source kind (the preview then reads the stored rows and says so), and
	 * for a source that cannot be read right now. Read-only: nothing is
	 * written, and a read failure is an answer, never an exception.
	 *
	 * @return list<array<string,string>>|null
	 */
	public function sample( TableDef $table, int $limit = 10 ): ?array {
		if ( ! in_array( $table->source_type(), array( Sources::CSV, Sources::XLSX, Sources::XLS, Sources::ODS ), true ) || ! $this->can_refresh_via_own_store( $table ) ) {
			return null;
		}

		try {
			$ref = FileSourceRef::from_json( $table->source_ref() );
			switch ( $table->source_type() ) {
				case Sources::CSV:
					$rows = $this->csv_rows( $ref );
					break;
				case Sources::XLSX:
					$rows = $this->xlsx_rows( $ref );
					break;
				case Sources::XLS:
					$rows = $this->xls_rows( $ref );
					break;
				default:
					$rows = $this->ods_rows( $ref );
			}

			$keys   = $table->columns()->keys();
			$out    = array();
			$header = $ref->header();
			foreach ( $rows as $row ) {
				if ( $header ) {
					$header = false;
					continue;
				}
				$data = array();
				foreach ( $keys as $index => $key ) {
					$data[ $key ] = isset( $row[ $index ] ) ? (string) $row[ $index ] : '';
				}
				$out[] = $data;
				if ( count( $out ) >= $limit ) {
					break;
				}
			}

			return $out;
		} catch ( ImportException $error ) {
			return null;
		}
	}

	/**
	 * The retained copy is the LIVE source file: whatever its bytes are at
	 * refresh time is what gets imported (the sha256 in the descriptor
	 * records what the import saw, not a freshness lock -- a source file
	 * that changed is the entire point of a refresh).
	 *
	 * @return \Generator<int,string[]>
	 */
	private function csv_rows( FileSourceRef $ref ): \Generator {
		$path = $this->store->locate( $ref->rel() );

		yield from ( new CsvReader( $ref->delimiter() ) )->rows( $path );
	}

	/** @return \Generator<int,string[]> */
	private function xlsx_rows( FileSourceRef $ref ): \Generator {
		if ( ! XlsxReader::is_supported() ) {
			throw new ImportException( esc_html__( 'Excel refresh needs the PHP zip and xml extensions, which are not enabled on this server. The table is unchanged.', '404ops-data-tables' ) );
		}
		$path = $this->store->locate( $ref->rel() );

		yield from ( new XlsxReader() )->rows( $path );
	}

	/** @return \Generator<int,string[]> */
	private function xls_rows( FileSourceRef $ref ): \Generator {
		$path = $this->store->locate( $ref->rel() );

		yield from ( new XlsReader() )->rows( $path );
	}

	/** @return \Generator<int,string[]> */
	private function ods_rows( FileSourceRef $ref ): \Generator {
		if ( ! OdsReader::is_supported() ) {
			throw new ImportException( esc_html__( 'OpenDocument refresh needs the PHP zip and xml extensions, which are not enabled on this server. The table is unchanged.', '404ops-data-tables' ) );
		}
		$path = $this->store->locate( $ref->rel() );

		yield from ( new OdsReader() )->rows( $path );
	}

	private function replace( TableDef $table ): Report {
		switch ( $table->source_type() ) {
			case Sources::CSV:
				$ref = FileSourceRef::from_json( $table->source_ref() );

				return $this->importer->resync( $table, $this->csv_rows( $ref ), $ref->header() );
			case Sources::XLSX:
				$ref = FileSourceRef::from_json( $table->source_ref() );
				if ( ! XlsxReader::is_supported() ) {
					throw new ImportException( esc_html__( 'Excel refresh needs the PHP zip and xml extensions, which are not enabled on this server. The table is unchanged.', '404ops-data-tables' ) );
				}

				return $this->replace_sheet( $table, new XlsxReader(), $ref );
			case Sources::XLS:
				$ref = FileSourceRef::from_json( $table->source_ref() );

				return $this->replace_sheet( $table, new XlsReader(), $ref );
			case Sources::ODS:
				$ref = FileSourceRef::from_json( $table->source_ref() );
				if ( ! OdsReader::is_supported() ) {
					throw new ImportException( esc_html__( 'OpenDocument refresh needs the PHP zip and xml extensions, which are not enabled on this server. The table is unchanged.', '404ops-data-tables' ) );
				}

				return $this->replace_sheet( $table, new OdsReader(), $ref );
			case Sources::XML:
				return $this->replace_xml( $table );
			case Sources::JSON:
				return $this->json->refresh( $table );
			case Sources::PHP_ARRAY:
				return $this->replace_php_array( $table );
			case Sources::WP_CONTENT:
				return $this->replace_wp_content( $table );
			case Sources::WOO_PRODUCT:
				return $this->replace_woo_product( $table );
			case Sources::WOO_ORDER:
				return $this->replace_woo_order( $table );
			case Sources::WOO_CUSTOMER:
				return $this->replace_woo_customer( $table );
			case Sources::SHEETS:
				return $this->replace_sheets( $table );
			case Sources::SITE_QUERY:
				// The query builder's source (dt#19 P03 second slice): the
				// stored definition IS the source; the service re-validates
				// it against the current schema and policy and re-runs it.
				return ( new SiteQuerySourceService( $this->importer, $this->tables ) )->refresh( $table );
		}

		throw new ImportException( esc_html__( 'This table\'s source type cannot be refreshed.', '404ops-data-tables' ) );
	}

	/**
	 * A retained workbook's refresh WITH its merged ranges (dt#29, closing
	 * xlsx-merged-cells.md's "Refresh" deferral): the same plan / fill the
	 * upload ran (`FileSourceService::merge_plan()`, `SheetMerges::fill()`),
	 * and the spans re-derived from the workbook against the NEW rows' ids --
	 * the workbook declares its merges, so its merges are the map, published
	 * in the same write as the batch (`DeclaredRowState`). Positions line up
	 * only if every streamed row was written; when they do not, no merge is
	 * kept and the report says so, exactly like the upload.
	 */
	private function replace_sheet( TableDef $table, SheetLayoutReader $reader, FileSourceRef $ref ): Report {
		$path   = $this->store->locate( $ref->rel() );
		$header = $ref->header();
		$plan   = FileSourceService::merge_plan( $reader, $path, $header );

		$declared = new DeclaredRowState(
			static function ( array $ids, array $keys ) use ( $plan, $header ): array {
				$notes = array();
				if ( $plan['unreadable'] ?? false ) {
					$notes[] = __( 'The workbook\'s merged ranges could not be read, so none were kept as merges. The table is otherwise complete: each merged cell shows its value in its top-left cell and the cells it covered are blank.', '404ops-data-tables' );
				}

				$spans = array();
				if ( array() !== $plan['merges'] ) {
					if ( count( $ids ) === ( $plan['streamed'] ?? 0 ) - ( $header ? 1 : 0 ) ) {
						$spans   = SheetMerges::spans( $plan['merges'], $header, $ids, $keys );
						$notes[] = sprintf(
							/* translators: %d: number of merged ranges. */
							_n( '%d merged range from the workbook was re-applied after the refresh.', '%d merged ranges from the workbook were re-applied after the refresh.', count( $plan['merges'] ), '404ops-data-tables' ),
							count( $plan['merges'] )
						);
					} else {
						$notes[] = __( 'The workbook had merged ranges, but the refreshed rows could not be lined up with the worksheet exactly, so the merges were not kept.', '404ops-data-tables' );
					}
				}

				if ( $plan['refused'] > 0 ) {
					$notes[] = sprintf(
						/* translators: %d: number of merged ranges not kept. */
						__( '%d merged range(s) in the workbook were not kept as merges: a range in or across the header row, past the table\'s columns, overlapping another, spanning a blank row, or past the size limits. Each one imported as before: its top-left cell keeps its value and the cells it covered are blank.', '404ops-data-tables' ),
						$plan['refused']
					);
				}

				return array(
					'spans' => $spans,
					'notes' => $notes,
				);
			}
		);

		return $this->importer->resync( $table, SheetMerges::fill( $reader->rows( $path ), $plan['merges'] ), $header, null, null, null, $declared );
	}

	private function replace_xml( TableDef $table ): Report {
		$ref = FileSourceRef::from_json( $table->source_ref() );
		$this->store->locate( $ref->rel() );

		$service = new XmlSourceService( $this->importer, $this->store );
		$reload  = $service->reload( $ref->rel(), $ref->record(), $table->columns(), $ref->mapping() );

		return $this->importer->resync( $table, $this->generator( $reload['rows'] ), false );
	}

	private function replace_php_array( TableDef $table ): Report {
		$source   = PhpArraySource::resolve( $table->source_ref() );
		$material = PhpArraySource::materialize( $source );

		if ( $material['columns']->fingerprint() !== $table->columns()->fingerprint() ) {
			throw new ImportException(
				esc_html__( 'The registered PHP source\'s columns changed since this table was imported. The table is unchanged; import the source again as a new table.', '404ops-data-tables' )
			);
		}

		return $this->importer->resync( $table, $this->generator( $material['rows'] ), false, $table->columns() );
	}

	/**
	 * Re-runs the table's stored WordPress-content query. All content and
	 * permission rules live in `WpContentSourceService` -- one definition
	 * of what the query may read, for both the import and the refresh.
	 */
	private function replace_wp_content( TableDef $table ): Report {
		return ( new WpContentSourceService( $this->importer ) )->refresh( $table );
	}

	/**
	 * Re-runs the table's stored WooCommerce-product query. All catalog and
	 * permission rules live in `WooProductSourceService` -- one definition
	 * of what the query may read, for both the import and the refresh.
	 */
	private function replace_woo_product( TableDef $table ): Report {
		return ( new WooProductSourceService( $this->importer ) )->refresh( $table );
	}

	private function replace_woo_order( TableDef $table ): Report {
		return ( new WooOrderSourceService( $this->importer ) )->refresh( $table );
	}

	private function replace_woo_customer( TableDef $table ): Report {
		return ( new WooCustomerSourceService( $this->importer ) )->refresh( $table );
	}

	/**
	 * Re-fetches the table's stored spreadsheet id/range. All Google
	 * rules -- credentials, JWT signing, the values fetch, the failure
	 * sentences -- live in `Sheets\SheetsSourceService`, one definition of
	 * what a sheet read means, for both the import and the refresh.
	 */
	private function replace_sheets( TableDef $table ): Report {
		$service = new SheetsSourceService( $this->importer, new CredentialsStore() );

		try {
			return $service->refresh( $table );
		} catch ( SheetsException $error ) {
			// Sheets failures carry their own admin-ready sentences; the
			// refresh contract only ever branches on ImportException.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is re-thrown verbatim from the sheets service, whose messages are esc_html__()-escaped translated text at their mint; the other arguments are an int code and the previous exception.
			throw new ImportException( $error->getMessage(), 0, $error );
		}
	}

	/**
	 * @param array<int,string[]> $rows
	 * @return \Generator<int,string[]>
	 */
	private function generator( array $rows ): \Generator {
		foreach ( $rows as $row ) {
			yield $row;
		}
	}

	/**
	 * Position-wise hashes of the OLD batch, spooled to an owned tmpfile so
	 * the comparison survives the batch being purged by the promotion.
	 *
	 * @return resource|null null when the old state is not diffable (never
	 *                      published, or over the cap): the caller then
	 *                      reports totals only.
	 */
	private function spool_old_hashes( int $table_id, int $old_batch, int $old_count ) {
		if ( 0 === $old_batch || 0 === $old_count || $old_count > self::DIFF_MAX_ROWS ) {
			return null;
		}

		$handle = tmpfile();
		if ( false === $handle ) {
			return null;
		}

		foreach ( $this->rows->stream( $table_id, $old_batch ) as $row ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Private owned tmpfile spool, per PreparedJson's precedent.
			fwrite( $handle, $this->row_hash( $row['data'] ) . "\n" );
		}

		return $handle;
	}

	/**
	 * @param resource|null $spool
	 * @return array{added:int,removed:int,changed:int,diffed:bool}
	 */
	private function diff( $spool, int $old_count, TableDef $fresh ): array {
		if ( null === $spool ) {
			return array(
				'added'   => 0,
				'removed' => 0,
				'changed' => 0,
				'diffed'  => false,
			);
		}

		$new_count = $fresh->row_count();
		$prefix    = min( $old_count, $new_count );
		$changed   = 0;
		$compared  = 0;

		rewind( $spool );
		foreach ( $this->rows->stream( $fresh->id(), $fresh->active_batch_id() ) as $row ) {
			if ( $compared >= $prefix ) {
				break;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets -- Private owned tmpfile spool, per PreparedJson's precedent.
			$old = fgets( $spool );
			++$compared;
			if ( false === $old || trim( $old ) !== $this->row_hash( $row['data'] ) ) {
				++$changed;
			}
		}

		return array(
			'added'   => max( 0, $new_count - $old_count ),
			'removed' => max( 0, $old_count - $new_count ),
			'changed' => $changed,
			'diffed'  => true,
		);
	}

	/**
	 * @param array<string,string> $data
	 */
	private function row_hash( array $data ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Internal deterministic encoding of already-validated string cells.
		return hash( 'sha256', (string) json_encode( $data ) );
	}

	private function record( int $table_id, string $schedule, string $status, string $message ): void {
		$this->tables->record_sync(
			$table_id,
			$status,
			'refresh',
			SyncLogRepository::STATUS_OK === $status ? '' : $message,
			Schedules::next_run( $schedule )
		);
	}
}
