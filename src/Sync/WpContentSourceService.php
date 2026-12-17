<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\Report;
use Ops404DataTables\Import\WpContentQuery;
use Ops404DataTables\Import\WpContentSource;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Import orchestration for the WordPress-content source (dt#21, P10).
 * Creates tables from a stored `WpContentQuery` and re-runs that query on
 * refresh; the refresh itself lives in `FileRefreshService`, exactly as the
 * PHP-array source's does.
 *
 * PERMISSION DISCIPLINE, IN ONE PLACE. Reading published content needs no
 * capability at all -- it is what the site publishes to everyone. Reading
 * UNPUBLISHED content is a permission: `assert_may_read()` demands
 * `edit_posts` from whoever runs an extended query, at import time AND at
 * every refresh. The stored descriptor therefore cannot smuggle draft
 * content past a user who may not see it, and a refresh refuses rather
 * than silently downgrading the stored filter or silently elevating the
 * reader.
 *
 * SNAPSHOT SEMANTICS (named, like the MySQL connector's): create and
 * refresh both copy content in; nothing queries posts at render time.
 *
 * @since 2.8.0
 */
final class WpContentSourceService {

	private Importer $importer;
	private WpContentSource $source;

	public function __construct( Importer $importer, ?WpContentSource $source = null ) {
		$this->importer = $importer;
		$this->source   = $source ?? new WpContentSource();
	}

	/**
	 * The underlying reader, for the screens that render its catalogue
	 * (public post types, ACF field choices).
	 */
	public function source(): WpContentSource {
		return $this->source;
	}

	/**
	 * Whether the CURRENT user may run this query at all. Published-only
	 * queries are public knowledge; extended queries are not.
	 */
	public static function may_read( WpContentQuery $query ): bool {
		if ( ! $query->include_unpublished() ) {
			return true;
		}

		return current_user_can( 'edit_posts' );
	}

	/**
	 * @throws ImportException When an extended query runs without the
	 *                         capability that governs reading unpublished content.
	 */
	private static function assert_may_read( WpContentQuery $query ): void {
		if ( ! self::may_read( $query ) ) {
			throw new ImportException(
				esc_html__( 'This table\'s query includes unpublished content, which only users who may edit posts can read or refresh. Existing data was retained.', '404ops-data-tables' )
			);
		}
	}

	/**
	 * Creates the table: runs the query once, types its columns, and stores
	 * the descriptor as the table's source_ref so a refresh re-runs the SAME
	 * query.
	 *
	 * @return array{table_id:int,report:\Ops404DataTables\Import\Report}
	 * @throws ImportException When the query is not permitted or the import is refused.
	 */
	public function create( WpContentQuery $query, string $name ): array {
		self::assert_may_read( $query );

		$snapshot = $this->source->snapshot( $query );

		return $this->importer->create_from_rows(
			$this->generator( $snapshot['rows'] ),
			'' !== trim( $name ) ? $name : __( 'WordPress content', '404ops-data-tables' ),
			Sources::WP_CONTENT,
			$query->to_json(),
			false,
			'ymd',
			$snapshot['columns']
		);
	}

	/**
	 * Re-runs the stored query and replaces the table's content through the
	 * import's own resync path -- the same mapped replace the MySQL
	 * connector's re-snapshot uses. The query is re-applied UNCHANGED from
	 * the stored descriptor, under the same status filter and the same
	 * permission check the import ran: refresh re-reads the CURRENT
	 * content, never elevates what the query may see, and never downgrades
	 * the filter to pretend a narrower one was stored.
	 *
	 * Rows are keyed to the table's OWN column order, not the descriptor's:
	 * the `c1..cN` keys were minted in the descriptor's field order at
	 * import, so a column the admin has since reordered or renamed still
	 * receives its own values -- the stored column definitions are never a
	 * reason to refuse a refresh of content that only grew.
	 *
	 * @return Report The import's own report for the replacement batch.
	 * @throws ImportException When the descriptor is unreadable, the query is
	 *                         no longer permitted, or the stored columns no longer match the
	 *                         descriptor (the table is untouched in every case).
	 */
	public function refresh( TableDef $table ): Report {
		$query = WpContentQuery::from_json( $table->source_ref() );
		self::assert_may_read( $query );

		$columns = $table->columns();
		$plan    = $query->column_plan();

		$order = array();
		foreach ( $columns->keys() as $key ) {
			$index = absint( (string) substr( $key, 1 ) ) - 1;

			if ( $index < 0 || $index >= count( $plan ) ) {
				throw new ImportException(
					esc_html__( 'This table\'s columns no longer match its stored content query, so it cannot be refreshed. Import the content again as a new table.', '404ops-data-tables' )
				);
			}

			$order[] = $index;
		}

		$snapshot = $this->source->snapshot( $query );

		$rows = array();
		foreach ( $snapshot['rows'] as $snapshot_row ) {
			$row = array();
			foreach ( $order as $index ) {
				$row[] = $snapshot_row[ $index ] ?? '';
			}
			$rows[] = $row;
		}

		return $this->importer->resync( $table, $this->generator( $rows ), false, $columns );
	}

	/**
	 * The ACF field names this source offers right now, for the import
	 * form. Empty whenever ACF is absent -- the honest absence the form's
	 * section keys off.
	 *
	 * @param array<int,string>|null $post_types
	 * @return array<int,array{name:string,label:string,post_type:string}>
	 */
	public function offered_acf_fields( ?array $post_types = null ): array {
		return $this->source->acf_fields_for( $post_types ?? array_keys( $this->source->public_post_types() ) );
	}

	/**
	 * @param array<int,array<int,string>> $rows
	 * @return \Generator<int,array<int,string>>
	 */
	private function generator( array $rows ): \Generator {
		foreach ( $rows as $row ) {
			yield $row;
		}
	}
}
