<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Tracks which posts embed which table, so the overview report can answer
 * "where is this used?" before someone deletes it.
 *
 * `scan()` matches TEXT, not rendering context, so a shortcode inside a code
 * block still counts as an embed. That is a deliberate simplification --
 * parsing contexts would mean running the block parser and the shortcode
 * regex against every save -- and it is disclosed in `readme.txt` rather than
 * left to be discovered.
 *
 * Indexed as post meta, one row per referenced table, so the lookup is a plain
 * meta query rather than a LIKE across every post's content.
 *
 * `register()` hooks `save_post` only. An earlier draft of this task's own
 * brief also pinned `delete_post:10` in its interface contract, but never
 * registered it in the reference body -- task-10-report.md resolves that
 * mismatch by fixing the CONTRACT to match the code, not the other way
 * around: a hard delete (`wp_delete_post()`) needs no help here, because
 * WordPress core deletes every postmeta row for the post as part of that
 * same call (`wp-includes/post.php`), and a row under `self::META_KEY` gets
 * no special treatment -- it is ordinary postmeta. A TRASH does not fire
 * `delete_post` at all (only a later, permanent delete does), and
 * `posts_embedding()`'s own `post_status` list already excludes `trash`, so
 * a trashed-but-not-yet-purged post's stale meta row cannot change any
 * answer this class gives in the meantime. There is no state `delete_post`
 * would need to clean up that either core or `posts_embedding()` does not
 * already handle.
 *
 * @since 0.1.0
 */
final class EmbedIndex {

	public const META_KEY = '_ops404_data_tables_embedded';

	public function register(): void {
		add_action( 'save_post', array( $this, 'reindex' ), 10 );
	}

	/**
	 * Guards against autosaves and revisions -- neither is the "real" post,
	 * and reindexing on every autosave tick would mean this table scanning
	 * far more often than the content actually changes -- and against a
	 * $post_id that save_post fired for but that no longer resolves to a
	 * real post (defensive; core does not normally do this).
	 */
	public function reindex( int $post_id ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return;
		}

		delete_post_meta( $post_id, self::META_KEY );

		foreach ( self::scan( $post->post_content ) as $table_id ) {
			add_post_meta( $post_id, self::META_KEY, $table_id );
		}
	}

	/**
	 * @return int[] table ids referenced by $content (shortcode AND block)
	 */
	public static function scan( string $content ): array {
		$ids = array();

		$tags = preg_quote( Shortcode::TAG, '/' );
		if ( 'yes' === get_option( \Ops404DataTables\Database\Schema::LEGACY_NAMES ) ) {
			$tags .= '|' . preg_quote( Shortcode::LEGACY_TAG, '/' );
		}
		if ( preg_match_all( '/\[(?:' . $tags . ')(?=[\s\]\/])[^\]]*\bid\s*=\s*["\']?(\d+)/', $content, $m ) ) {
			foreach ( $m[1] as $id ) {
				$ids[] = (int) $id;
			}
		}

		// 'wp:ops404/data-table', matching Block::NAME -- NOT the '404ops/'
		// form task-10-brief.md originally pinned here. See Frontend\Block's
		// own docblock: the block was renamed to a letter-first namespace
		// because the '404ops/' form cannot be registered by the block
		// editor's client-side JS at all, so a saved post can never contain
		// a genuine 'wp:404ops/data-table' comment to match in the first
		// place -- matching it here would be dead code for an impossible
		// input.
		if ( preg_match_all( '/wp:ops404\/data-table[^\/]*"tableId"\s*:\s*(\d+)/', $content, $m ) ) {
			foreach ( $m[1] as $id ) {
				$ids[] = (int) $id;
			}
		}

		$ids = array_values( array_unique( array_filter( $ids ) ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * @return array<int,array{id:int,title:string,url:string}>
	 */
	public function posts_embedding( int $table_id, int $limit = 20 ): array {
		$query = new WP_Query(
			array(
				'post_type'              => 'any',
				'post_status'            => array( 'publish', 'draft', 'pending', 'private' ),
				'posts_per_page'         => max( 1, min( 100, $limit ) ),
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the index IS post meta by design (class docblock: one row per embedded table, instead of a LIKE across every post's content); this is the cheap lookup, bounded by posts_per_page <= 100 and no_found_rows, and it only serves the admin 'where is this used?' report.
				'meta_query'             => array(
					array(
						'key'     => self::META_KEY,
						'value'   => $table_id,
						'compare' => '=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);

		$out = array();

		foreach ( $query->posts as $post ) {
			// WP_Query::$posts is typed WP_Post[]|int[] (it depends on the
			// 'fields' query arg, not set here) -- this query never sets
			// 'fields', so it is always WP_Post[] at runtime, but a static
			// analyser cannot know that from the query args alone. Narrowing
			// explicitly, rather than a blind ignore-comment suppression,
			// also makes this loop degrade safely instead of fataling on
			// ->ID if a future edit ever adds 'fields' => 'ids' here.
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			// Title and URL are returned RAW, like every other repository
			// read in this codebase (TableRepository::all(), etc.) --
			// escaping is the caller's job at the point of output, not this
			// method's. No caller renders these yet (Task 10 ships no
			// consumer of posts_embedding()); the next one that does must
			// esc_html()/esc_url() them, the same as any other domain value.
			$out[] = array(
				'id'    => $post->ID,
				'title' => get_the_title( $post ),
				'url'   => (string) get_permalink( $post ),
			);
		}

		return $out;
	}
}
