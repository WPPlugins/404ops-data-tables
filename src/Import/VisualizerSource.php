<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view of Visualizer's own storage (Visualizer: Tables and Charts
 * Manager for WordPress, by Themeisle).
 *
 * The fifth migration-source class in this plugin's set, under the rule every
 * one before it documents: it never calls a Visualizer class or function --
 * not `Visualizer_Module::get_chart_data()`, nothing named `Visualizer_*` --
 * and no add_/update_/delete_* WordPress function. Every read is a `$wpdb`
 * SELECT on core's posts/postmeta tables, so it works with Visualizer active,
 * deactivated with its charts left behind, or never loaded on this request
 * (its `visualizer` post type is only registered while it runs).
 *
 * NOTHING HERE GOES THROUGH get_post_meta(): that is `maybe_unserialize()`,
 * i.e. `unserialize()` with objects allowed, on foreign data. Meta values
 * come back as the RAW strings the database holds and are decoded by the
 * strict `SerializedValue` reader in `VisualizerMapper`; `post_content` is
 * read raw for the same reason.
 *
 * Mirrors Visualizer's storage as its PUBLIC GPL source defines it (wp.org
 * `visualizer` 4.0.9, read file by file -- see docs/visualizer-migration.md
 * for the list), not guessed:
 *
 * - Each chart is a post of type `visualizer` (`Visualizer_Plugin::
 *   CPT_VISUALIZER`); `post_title` is the admin's name for it ("Visualization"
 *   until renamed).
 * - `post_content` is `serialize( $rows )` -- a LIST of row lists, one value
 *   per series, already normalized by `Visualizer_Source::_normalizeData()`
 *   (numbers as floats, booleans as the strings 'true'/'false', time of day
 *   as `array( h, i, s, 0 )`, strings stripslashed).
 * - Post meta (`Visualizer_Plugin::CF_*`): `visualizer-series` (list of
 *   `array( 'label' => …, 'type' => … )`, type one of string/number/boolean/
 *   date/datetime/timeofday), `visualizer-settings` (the library options
 *   array), `visualizer-chart-type`, `visualizer-chart-library`
 *   (`GoogleCharts`, `ChartJS`, `DataTable`, `d3`, or empty on old charts),
 *   `visualizer-source` (the PHP class that last filled the data:
 *   `Visualizer_Source_Csv`, `…_Csv_Remote`, `…_Xlsx`, `…_Xlsx_Remote`,
 *   `…_Json`, `…_Query`, `…_Query_Params`), `visualizer-default-data`
 *   (1 while the chart still holds Visualizer's sample data), and the remote
 *   source markers `visualizer-chart-url`, `visualizer-json-url`,
 *   `visualizer-db-query`, `visualizer-is-woocommerce-source`.
 *
 * `visualizer-remote-db-params` -- an external database's connection
 * details, password included -- is NEVER read: the query below excludes it
 * by key, so its value cannot reach this plugin's memory, logs or screen.
 *
 * @since 3.22.0
 */
final class VisualizerSource {

	public const POST_TYPE = 'visualizer';

	public const META_SERIES       = 'visualizer-series';
	public const META_SETTINGS     = 'visualizer-settings';
	public const META_TYPE         = 'visualizer-chart-type';
	public const META_LIBRARY      = 'visualizer-chart-library';
	public const META_SOURCE       = 'visualizer-source';
	public const META_DEFAULT_DATA = 'visualizer-default-data';
	public const META_CHART_URL    = 'visualizer-chart-url';
	public const META_JSON_URL     = 'visualizer-json-url';
	public const META_DB_QUERY     = 'visualizer-db-query';
	public const META_WOO_SOURCE   = 'visualizer-is-woocommerce-source';

	/** Never read; see the class docblock. */
	public const META_REMOTE_DB_PARAMS = 'visualizer-remote-db-params';

	/**
	 * The meta keys this class reads, in one place. Everything else under
	 * Visualizer's prefix (filters, schedules, cached images, editor state)
	 * is not needed to migrate and is not loaded.
	 */
	private const READ_KEYS = array(
		self::META_SERIES,
		self::META_SETTINGS,
		self::META_TYPE,
		self::META_LIBRARY,
		self::META_SOURCE,
		self::META_DEFAULT_DATA,
		self::META_CHART_URL,
		self::META_JSON_URL,
		self::META_DB_QUERY,
		self::META_WOO_SOURCE,
	);

	/**
	 * Bounds how many charts one listing surfaces -- this codebase's "no
	 * unbounded query" discipline. Truncation is reported, never silent.
	 */
	public const MAX_CHARTS = 500;

	/**
	 * Bytes of one chart's stored data this screen will read. A named
	 * bound: a larger chart is refused with the reason, never truncated.
	 */
	public const MAX_CONTENT_BYTES = 8388608;

	/** Bytes of one meta value this class will hand to the decoder. */
	public const MAX_META_BYTES = 1048576;

	/** Post statuses a migration offers: what Visualizer lists, minus trash and auto-drafts. */
	private const LIVE_STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/**
	 * Whether Visualizer left any chart behind on this site -- active, or
	 * deactivated with its data intact.
	 */
	public function is_available(): bool {
		return array() !== $this->chart_ids()['ids'];
	}

	/**
	 * Every live `visualizer` post id, oldest first, bounded at MAX_CHARTS.
	 *
	 * @return array{ids: int[], truncated: bool}
	 */
	public function chart_ids(): array {
		global $wpdb;

		[ $publish, $draft, $pending, $private, $future ] = self::LIVE_STATUSES;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a bounded, fully prepared read of core's posts table.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ( %s, %s, %s, %s, %s ) ORDER BY ID ASC LIMIT %d", self::POST_TYPE, $publish, $draft, $pending, $private, $future, self::MAX_CHARTS + 1 ) );
		$ids = array_map( 'intval', is_array( $ids ) ? $ids : array() );

		return array(
			'ids'       => array_slice( $ids, 0, self::MAX_CHARTS ),
			'truncated' => count( $ids ) > self::MAX_CHARTS,
		);
	}

	/**
	 * One chart, raw: its post fields, its stored data (or the fact that it
	 * is over the byte bound), its RAW meta strings, and its revision count.
	 * Null when the id is not a live `visualizer` post.
	 *
	 * @return array{
	 *     id: int,
	 *     title: string,
	 *     status: string,
	 *     content: string,
	 *     content_bytes: int,
	 *     meta: array<string,string>,
	 *     oversized_meta: string[],
	 *     revisions: int
	 * }|null
	 */
	public function load( int $post_id ): ?array {
		global $wpdb;

		if ( $post_id < 1 ) {
			return null;
		}

		// The length first, so an oversized chart is named without its
		// bytes ever being loaded into this request.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a prepared single-row read of core's posts table; get_post() would cache foreign data in the object cache for nothing.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_title, post_status, post_type, LENGTH( post_content ) AS content_bytes FROM {$wpdb->posts} WHERE ID = %d", $post_id ), ARRAY_A );

		if ( ! is_array( $row ) || self::POST_TYPE !== $row['post_type'] || ! in_array( $row['post_status'], self::LIVE_STATUSES, true ) ) {
			return null;
		}

		$bytes   = (int) $row['content_bytes'];
		$content = '';
		if ( $bytes <= self::MAX_CONTENT_BYTES ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a prepared single-value read of core's posts table.
			$content = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
		}

		$meta = $this->meta( $post_id );

		return array(
			'id'             => $post_id,
			'title'          => (string) $row['post_title'],
			'status'         => (string) $row['post_status'],
			'content'        => $content,
			'content_bytes'  => $bytes,
			'meta'           => $meta['values'],
			'oversized_meta' => $meta['oversized'],
			'revisions'      => $this->revision_count( $post_id ),
		);
	}

	/**
	 * The raw meta strings this class reads (READ_KEYS), first row per key
	 * by meta_id -- exactly what `get_post_meta( $id, $key, true )` would
	 * hand Visualizer, before its unserialize. A value over MAX_META_BYTES is
	 * not returned; its key is listed in `oversized` so the caller names it.
	 *
	 * The remote database credentials key is excluded IN THE QUERY, so its
	 * value is never fetched at all.
	 *
	 * @return array{values: array<string,string>, oversized: string[]}
	 */
	private function meta( int $post_id ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a bounded, fully prepared read of core's postmeta table for one post; raw on purpose (see the class docblock).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_key, LENGTH( meta_value ) AS bytes, CASE WHEN LENGTH( meta_value ) <= %d THEN meta_value ELSE '' END AS meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s AND meta_key <> %s ORDER BY meta_id ASC LIMIT 200",
				self::MAX_META_BYTES,
				$post_id,
				$wpdb->esc_like( 'visualizer-' ) . '%',
				self::META_REMOTE_DB_PARAMS
			),
			ARRAY_A
		);
		// phpcs:enable

		$values    = array();
		$oversized = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$key = (string) $row['meta_key'];
			if ( ! in_array( $key, self::READ_KEYS, true ) || array_key_exists( $key, $values ) || in_array( $key, $oversized, true ) ) {
				continue;
			}
			if ( (int) $row['bytes'] > self::MAX_META_BYTES ) {
				$oversized[] = $key;
				continue;
			}
			$values[ $key ] = null === $row['meta_value'] ? '' : (string) $row['meta_value'];
		}

		return array(
			'values'    => $values,
			'oversized' => $oversized,
		);
	}

	/**
	 * Stored revisions of one chart. Visualizer keeps a chart's pending edit
	 * as revisions and, on the next front-end render, restores the OLDEST one
	 * whenever more than one exists (`Visualizer_Module::undoRevisions()`), so
	 * the count decides whether `post_content` is what visitors see.
	 */
	private function revision_count( int $post_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a prepared COUNT over core's posts table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s", $post_id, 'revision' ) );
	}
}
