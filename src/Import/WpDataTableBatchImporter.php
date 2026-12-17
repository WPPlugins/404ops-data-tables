<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Data\TableRepository;

defined( 'ABSPATH' ) || exit;

/**
 * "Migrate all eligible": the deferred dt#23 batch half of the wpDataTables
 * migration, on top of the single-table contract `WpDataTableImporter`
 * already proved. One call walks the source's definitions in the preview's
 * own order (id ASC) and imports every table whose readiness says
 * importable, one after another.
 *
 * CONTINUE-ON-ERROR, DELIBERATELY: a table that fails mid-run is recorded
 * with its reason and the batch moves on -- one bad table never hides the
 * rest of a migration from the person running it. Every failure the
 * summary names is a real reason string the single-table flow would have
 * shown for the same table.
 *
 * PER-TABLE RE-EVALUATION: the batch never trusts the readiness verdict the
 * list screen rendered. `run()` previews fresh at POST time, and each
 * attempt goes through `import_one()`, which re-loads the definition and
 * re-runs the same readiness check immediately before writing -- so a
 * source that changed between listing and run is re-judged, refused or
 * failed with the reason, never imported from a stale verdict.
 *
 * ALREADY-IMPORTED TABLES ARE SKIPPED, NOT RE-ATTEMPTED: the single-table
 * flow allows a re-sync because its dry run makes "this will REPLACE the
 * table's content" an explicit, reviewed choice. A batch button has no such
 * per-table review, so silently re-syncing tables the user may already have
 * customised here is out. They are listed in the summary as skipped, with
 * the table they became -- which is also what makes re-running the batch
 * after a cap truncation a clean continuation instead of a re-do.
 *
 * BOUNDED: at most MAX_BATCH tables are attempted per run; anything beyond
 * the cap is reported as left over, never silently dropped, so a
 * pathological source cannot turn one POST into an endless request. Within
 * the cap, per-table cost is exactly the single-table flow's (readiness
 * probe, bounded sample read, streamed rows) -- the batch adds no new
 * unbounded read of the source.
 *
 * READ-ONLY ON wpDataTables, ALWAYS: every read still goes through
 * `WpDataTableSource`; nothing here writes to wpDataTables' storage. The
 * summary travels to the screen through this plugin's own option, written
 * by the screen, not here -- this class returns it and writes nothing.
 *
 * @since 2.5.0
 */
final class WpDataTableBatchImporter {

	/**
	 * Safety cap on tables attempted per run. A batch that hits it says so
	 * and names how many eligible tables remain; running it again continues
	 * (already-imported tables are skipped, see the class docblock).
	 */
	public const MAX_BATCH = 50;

	private WpDataTableImporter $importer;
	private TableRepository $tables;

	public function __construct( WpDataTableImporter $importer, TableRepository $tables ) {
		$this->importer = $importer;
		$this->tables   = $tables;
	}

	/**
	 * Runs one batch over the whole source.
	 *
	 * @return array{
	 *     attempted: array<int,array{wdt_id:string,name:string,status:string,table_id:int,table_name:string,created:bool,rows:int,row_errors:int,elapsed_ms:int,reason:string}>,
	 *     skipped: array<int,array{wdt_id:string,name:string,reason:string}>,
	 *     eligible_total: int,
	 *     truncated: bool
	 * }
	 */
	public function run(): array {
		$rows = $this->importer->preview();

		$pending = array();
		$skipped = array();

		foreach ( $rows as $row ) {
			$name = self::display_name( $row );

			if ( ! $row['readiness']['ok'] ) {
				$skipped[] = array(
					'wdt_id' => (string) $row['id'],
					'name'   => $name,
					// The exact refusal reason the list screen shows for this table.
					'reason' => (string) $row['readiness']['reason'],
				);
				continue;
			}

			if ( $row['already_imported'] ) {
				$skipped[] = array(
					'wdt_id' => (string) $row['id'],
					'name'   => $name,
					'reason' => sprintf(
						/* translators: %s: name of the already-imported table. */
						esc_html__( 'Already migrated as "%s". This batch never replaces an imported table\'s content; use the single-table import again if a re-sync is wanted.', '404ops-data-tables' ),
						(string) $row['target_table_name']
					),
				);
				continue;
			}

			$pending[] = array(
				'id'   => (string) $row['id'],
				'name' => $name,
			);
		}

		$eligible_total = count( $pending );

		$attempted = array();
		foreach ( array_slice( $pending, 0, self::MAX_BATCH ) as $row ) {
			$attempted[] = $this->attempt( $row['id'], $row['name'] );
		}

		return array(
			'attempted'      => $attempted,
			'skipped'        => $skipped,
			'eligible_total' => $eligible_total,
			'truncated'      => $eligible_total > self::MAX_BATCH,
		);
	}

	/**
	 * Validates and re-normalizes a stored batch summary -- the option value
	 * the screen persists after `run()` -- against the exact shape `run()`
	 * returns. Null when the blob is not a summary this class wrote, or any
	 * row fails its shape check: the summary is display state read back
	 * across requests, and the render must never trust an unvalidated
	 * option -- nor half of one.
	 *
	 * @param mixed $value Raw get_option() value.
	 * @return array{
	 *     attempted: array<int,array{wdt_id:string,name:string,status:string,table_id:int,table_name:string,created:bool,rows:int,row_errors:int,elapsed_ms:int,reason:string}>,
	 *     skipped: array<int,array{wdt_id:string,name:string,reason:string}>,
	 *     eligible_total: int,
	 *     truncated: bool
	 * }|null
	 */
	public static function summary_from_option( $value ): ?array {
		if ( ! is_array( $value ) || ! isset( $value['attempted'], $value['skipped'], $value['eligible_total'], $value['truncated'] ) ) {
			return null;
		}

		$attempted = array();

		foreach ( (array) $value['attempted'] as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['status'] ) || ! in_array( $entry['status'], array( 'imported', 'failed' ), true ) ) {
				return null;
			}

			$attempted[] = array(
				'wdt_id'     => isset( $entry['wdt_id'] ) ? (string) $entry['wdt_id'] : '',
				'name'       => isset( $entry['name'] ) ? (string) $entry['name'] : '',
				'status'     => 'imported' === $entry['status'] ? 'imported' : 'failed',
				'table_id'   => isset( $entry['table_id'] ) ? (int) $entry['table_id'] : 0,
				'table_name' => isset( $entry['table_name'] ) ? (string) $entry['table_name'] : '',
				'created'    => ! empty( $entry['created'] ),
				'rows'       => isset( $entry['rows'] ) ? (int) $entry['rows'] : 0,
				'row_errors' => isset( $entry['row_errors'] ) ? (int) $entry['row_errors'] : 0,
				'elapsed_ms' => isset( $entry['elapsed_ms'] ) ? (int) $entry['elapsed_ms'] : 0,
				'reason'     => isset( $entry['reason'] ) ? (string) $entry['reason'] : '',
			);
		}

		$skipped = array();

		foreach ( (array) $value['skipped'] as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['wdt_id'], $entry['name'], $entry['reason'] ) ) {
				return null;
			}

			$skipped[] = array(
				'wdt_id' => (string) $entry['wdt_id'],
				'name'   => (string) $entry['name'],
				'reason' => (string) $entry['reason'],
			);
		}

		return array(
			'attempted'      => $attempted,
			'skipped'        => $skipped,
			'eligible_total' => (int) $value['eligible_total'],
			'truncated'      => (bool) $value['truncated'],
		);
	}

	/**
	 * One table's attempt: import through the single-table path -- which
	 * re-runs readiness on the freshly loaded definition first -- and turn
	 * every outcome, including a thrown refusal, into a summary row.
	 *
	 * @param string $wdt_id
	 * @param string $name
	 * @return array{wdt_id:string,name:string,status:string,table_id:int,table_name:string,created:bool,rows:int,row_errors:int,elapsed_ms:int,reason:string}
	 */
	private function attempt( string $wdt_id, string $name ): array {
		$entry = array(
			'wdt_id'     => $wdt_id,
			'name'       => $name,
			'status'     => 'failed',
			'table_id'   => 0,
			'table_name' => '',
			'created'    => false,
			'rows'       => 0,
			'row_errors' => 0,
			'elapsed_ms' => 0,
			'reason'     => '',
		);

		$started = microtime( true );

		try {
			$result = $this->importer->import_one( $wdt_id );
		} catch ( \Throwable $e ) {
			// A refusal (or any failure) is one summary row, never a dead
			// batch: the remaining tables still get their own attempt.
			$entry['elapsed_ms'] = self::elapsed_since( $started );
			$entry['reason']     = $e->getMessage();

			return $entry;
		}

		$created = $this->tables->find( (int) $result['table_id'] );

		$entry['status']     = 'imported';
		$entry['table_id']   = (int) $result['table_id'];
		$entry['table_name'] = null !== $created ? $created->name() : '';
		$entry['created']    = (bool) $result['created'];
		$entry['rows']       = (int) $result['report']->rows();
		$entry['row_errors'] = (int) $result['report']->error_count();
		$entry['elapsed_ms'] = self::elapsed_since( $started );

		return $entry;
	}

	/**
	 * The source's title, or the same id fallback the dry run shows.
	 *
	 * @param array<string,mixed> $row One preview() row.
	 */
	private static function display_name( array $row ): string {
		$name = trim( (string) $row['name'] );

		return '' !== $name ? $name : sprintf( 'wpDataTables #%d', (int) $row['id'] );
	}

	/**
	 * Wall-clock milliseconds an attempt took -- honest elapsed time for the
	 * summary, measured around the attempt alone (never the whole run).
	 *
	 * @param float $started A microtime(true) stamp.
	 */
	private static function elapsed_since( float $started ): int {
		return (int) round( ( microtime( true ) - $started ) * 1000 );
	}
}
