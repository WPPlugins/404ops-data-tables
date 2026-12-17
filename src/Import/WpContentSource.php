<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view of this site's own WordPress content (dt#21, P10).
 *
 * The query-WordPress half of the integrations issue: posts, pages and
 * public custom post types become table rows -- title, date, author
 * (display name), a bounded excerpt, and the named custom fields (plus ACF
 * fields when ACF is active) the importing admin chose at import time.
 *
 * READS THROUGH NORMAL WordPress VISIBILITY, ALWAYS. The query runs through
 * `WP_Query` with `perm => readable`, so WordPress core's own visibility
 * rules decide what the query may see: a published-only query reads what
 * any visitor could read, and an extended query reads exactly what the
 * running user may read (drafts they may edit, private posts they may
 * read). Nothing here queries SQL directly, bypasses `WP_Query`, or reads
 * a post this user could not open in wp-admin. Nothing in this file ever
 * calls an add_/update_/delete_*() WordPress function.
 *
 * SNAPSHOTS, NOT A LIVE PIPE (same semantics as the MySQL connector, and
 * for the same named reason): a table built from this source holds the
 * content as it was when the import (or last refresh) ran. Refreshing
 * re-runs the stored query through `WpContentSourceService::refresh()` --
 * the same resync path every file source uses -- so the table follows
 * CURRENT content on demand, not automatically.
 *
 * ACF HONESTY: when Advanced Custom Fields is active, its field groups'
 * single-value fields are offered as selectable columns and read through
 * `get_field()`; when it is not, the whole section is absent -- the import
 * form renders no ACF controls and the service accepts no ACF column
 * choices, rather than silently importing empty columns named after fields
 * nothing defines. ACF field values that are not scalar (repeaters,
 * galleries, flexible content) import as empty cells: importing a
 * serialized PHP array into a text cell would only fake a value the table
 * cannot sort or search honestly.
 *
 * @since 2.8.0
 */
final class WpContentSource {

	/**
	 * Bounds one query to a bounded row count -- the same "no unbounded
	 * query" discipline as `Data\TableRepository::MAX_LIMIT`. The descriptor
	 * clamps its own limit to this too; this is the reader's independent
	 * belt to the descriptor's braces.
	 */
	public const MAX_ROWS = WpContentQuery::MAX_ROWS;

	public function __construct() {
	}

	/**
	 * Whether ACF is present and answering. Checked through the functions
	 * this source actually calls, never a version constant: if ACF is
	 * deactivated mid-life the section disappears with it, and a stored
	 * table's ACF columns simply read empty on refresh -- the descriptor is
	 * re-applied, not re-decided.
	 */
	public function has_acf(): bool {
		return function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ) && function_exists( 'get_field' );
	}

	/**
	 * The public, non-attachment post types this source can query, in
	 * registration order, with their plural labels for the form.
	 *
	 * @return array<string,string> name => label
	 */
	public function public_post_types(): array {
		$out = array();

		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' === $type->name ) {
				continue;
			}

			$out[ $type->name ] = (string) $type->labels->name;
		}

		return $out;
	}

	/**
	 * ACF field names defined for ANY of the given post types, bounded per
	 * group. Field NAMES (the meta-key half), not labels: the descriptor
	 * stores names because that is what `get_field()` reads.
	 *
	 * Only single-value fields are offered. A group whose fields this
	 * source cannot read (a group scoped to no listed post type) contributes
	 * nothing, honestly.
	 *
	 * @param array<int,string> $post_types
	 * @return array<int,array{name:string,label:string,post_type:string}>
	 */
	public function acf_fields_for( array $post_types ): array {
		if ( ! $this->has_acf() ) {
			return array();
		}

		$out  = array();
		$seen = array();

		foreach ( $post_types as $post_type ) {
			// ACF is an OPTIONAL third-party plugin and is not present in
			// this repo's analysis environment, so its functions are unknown
			// to PHPStan; every call site in this method (and field_value())
			// is guarded by has_acf()'s own function_exists() checks, and the
			// same guard governs whether the form ever offers these fields.
			// @phpstan-ignore-next-line function.notFound
			$groups = acf_get_field_groups( array( 'post_type' => $post_type ) );

			if ( ! is_array( $groups ) ) {
				continue;
			}

			foreach ( $groups as $group ) {
				$group_key = is_array( $group ) ? (string) ( $group['key'] ?? '' ) : (string) ( $group->key ?? '' );

				if ( '' === $group_key ) {
					continue;
				}

				// @phpstan-ignore-next-line function.notFound (guarded by has_acf(), see above)
				$fields = acf_get_fields( $group_key );

				if ( ! is_array( $fields ) ) {
					continue;
				}

				foreach ( $fields as $field ) {
					$name  = is_array( $field ) ? (string) ( $field['name'] ?? '' ) : (string) ( $field->name ?? '' );
					$label = is_array( $field ) ? (string) ( $field['label'] ?? $name ) : (string) ( $field->label ?? $name );

					if ( '' === $name || isset( $seen[ $name ] ) ) {
						continue;
					}

					$seen[ $name ] = true;
					$out[]         = array(
						'name'      => $name,
						'label'     => $label,
						'post_type' => $post_type,
					);
				}
			}
		}

		return $out;
	}

	/**
	 * Runs the descriptor's query and returns the complete bounded snapshot
	 * with its typed column set. The result is small by construction (<=
	 * MAX_ROWS rows), so one array return keeps the import and its column
	 * detection a single read of the content, exactly like
	 * `WpDataTableSource::sql_rows()`'s single-fetch precedent.
	 *
	 * @return array{columns:ColumnSet,rows:array<int,array<int,string>>}
	 */
	public function snapshot( WpContentQuery $query ): array {
		$posts = $this->query_posts( $query );

		return array(
			'columns' => $this->build_columns( $query, $posts ),
			'rows'    => $this->build_rows( $query, $posts ),
		);
	}

	/**
	 * The WP_Query. Newest first, with the ID as the deterministic
	 * tie-breaker: a refresh's positional diff is only as honest as the
	 * query's stability, so equal dates must always order the same way.
	 *
	 * @return array<int,WP_Post>
	 */
	private function query_posts( WpContentQuery $query ): array {
		$args = array(
			'post_type'              => $query->post_types(),
			'post_status'            => $query->include_unpublished()
				? array( 'publish', 'pending', 'draft', 'private', 'future' )
				: array( 'publish' ),
			'perm'                   => 'readable',
			'posts_per_page'         => min( self::MAX_ROWS, $query->limit() ),
			'no_found_rows'          => true,
			'ignore_sticky_posts'    => true,
			'orderby'                => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
		);

		$result = new \WP_Query( $args );

		// The posts array can carry raw ids on some internal paths; only real
		// post objects can answer the mapping below.
		return array_values(
			array_filter(
				$result->posts,
				static function ( $post ): bool {
					return $post instanceof WP_Post;
				}
			)
		);
	}

	/**
	 * The typed column set for this query, in `column_plan()` order.
	 *
	 * Types: the four built-in fields have types by construction (date is a
	 * date, the rest are text); every custom field -- named meta and ACF
	 * alike -- is NUMBER only when TypeDetector, run over the column's
	 * sampled values, says number AND every sampled value really is numeric.
	 * Everything else is text. A custom field's content is imported
	 * verbatim, so its type must never rest on a 90%-confident guess about
	 * values the table will sort numerically.
	 *
	 * @param array<int,WP_Post> $posts
	 */
	private function build_columns( WpContentQuery $query, array $posts ): ColumnSet {
		$columns = array();
		$seq     = 1;

		foreach ( $query->column_plan() as $index => $field ) {
			$values = array();

			if ( 'meta' === $field['kind'] || 'acf' === $field['kind'] ) {
				foreach ( $posts as $post ) {
					$values[] = $this->field_value( $post, $field );
				}
			}

			$columns[] = new ColumnDef(
				'c' . $seq,
				(string) $field['label'],
				$this->field_type( $index, $values )
			);
			++$seq;
		}

		return new ColumnSet( $columns );
	}

	/**
	 * @param string[] $values The column's values over the whole snapshot.
	 */
	private function field_type( int $plan_index, array $values ): string {
		if ( 1 === $plan_index ) {
			return ColumnType::DATE;
		}

		if ( array() === $values || ! $this->all_numeric( $values ) ) {
			return ColumnType::TEXT;
		}

		// The TypeDetector path, as the type map requires: the detector is
		// the one shared definition of "these values are numbers", run here
		// over the same values the table will store.
		return ColumnType::NUMBER === TypeDetector::detect( $values )['type'] ? ColumnType::NUMBER : ColumnType::TEXT;
	}

	/**
	 * @param string[] $values
	 */
	private static function all_numeric( array $values ): bool {
		foreach ( $values as $value ) {
			if ( '' === trim( $value ) ) {
				// An empty cell is a missing value, not a disqualifying one
				// -- the same non-empty scoring rule TypeDetector itself
				// applies.
				continue;
			}

			if ( ! is_numeric( trim( $value ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<int,WP_Post> $posts
	 * @return array<int,array<int,string>>
	 */
	private function build_rows( WpContentQuery $query, array $posts ): array {
		$rows = array();

		foreach ( $posts as $post ) {
			$row = array();

			foreach ( $query->column_plan() as $field ) {
				$row[] = $this->cell_for( $post, $field, $query );
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * @param array{kind:string,key:string,label:string} $field
	 */
	private function cell_for( WP_Post $post, array $field, WpContentQuery $query ): string {
		switch ( $field['kind'] ) {
			case 'title':
				return (string) $post->post_title;
			case 'date':
				// post_date is site-local, the same clock wp-admin shows the
				// author; Y-m-d H:i:s is the ymd shape the column's type
				// declares and the MySQL connector's snapshots already use.
				return (string) $post->post_date;
			case 'author':
				return get_the_author_meta( 'display_name', (int) $post->post_author );
			case 'excerpt':
				return $this->excerpt( $post, $query->excerpt_words() );
			case 'meta':
				return $this->field_value( $post, $field );
			case 'acf':
				return $this->field_value( $post, $field );
		}

		return '';
	}

	/**
	 * One custom field's value, verbatim. Scalars only: an array or object
	 * value (a serialized option, an ACF repeater) imports as an empty cell
	 * rather than a stringified PHP structure, per this class's ACF-honesty
	 * docblock.
	 *
	 * ACF reads go through `get_field()` when ACF is active so a field's own
	 * value formatting applies; the raw `get_post_meta()` fallback is what
	 * makes the source work identically when ACF is absent but a field's
	 * stored meta key is still chosen. When ACF IS active but reports nothing
	 * for a field name, the plain meta read answers instead -- a field's
	 * underlying meta key never stops being readable.
	 *
	 * @param array{kind:string,key:string,label:string} $field
	 */
	private function field_value( WP_Post $post, array $field ): string {
		$key = (string) $field['key'];

		if ( '' === $key ) {
			return '';
		}

		$value = null;

		if ( 'acf' === $field['kind'] && function_exists( 'get_field' ) ) {
			$value = get_field( $key, $post->ID );
		}

		if ( null === $value || '' === $value ) {
			$value = get_post_meta( $post->ID, $key, true );
		}

		if ( is_scalar( $value ) ) {
			return (string) $value;
		}

		return '';
	}

	/**
	 * The bounded excerpt. The post's own excerpt when it has one, else
	 * derived from the content -- the same rule wp-admin's own list screen
	 * applies -- stripped of markup and shortcodes, then trimmed to the
	 * descriptor's word bound with a trailing ellipsis.
	 */
	private function excerpt( WP_Post $post, int $words ): string {
		$text = trim( (string) $post->post_excerpt );

		if ( '' === $text ) {
			$text = (string) $post->post_content;
		}

		$text = wp_strip_all_tags( strip_shortcodes( $text ) );

		return (string) wp_trim_words( $text, $words, '…' );
	}
}
