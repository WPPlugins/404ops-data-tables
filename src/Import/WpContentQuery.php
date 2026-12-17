<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Sync\Sources;

defined( 'ABSPATH' ) || exit;

/**
 * The WordPress-content query descriptor (dt#21, P10): WHICH posts, under
 * WHICH status policy, with WHICH chosen fields.
 *
 * This object is the table's `source_ref`. Exactly like
 * `Sync\JsonSourceConfig` for a JSON source, the descriptor is stored as
 * canonical JSON on the table row, which is what makes the refresh honest:
 * `WpContentSourceService::refresh()` decodes the SAME descriptor and
 * re-runs the SAME query against the CURRENT content -- never a replay of
 * what the import happened to see.
 *
 * Immutable. Every array is re-indexed and every scalar normalized in the
 * constructor, so two descriptors built from the same choices always
 * serialize identically and a refresh can never be surprised by the shape
 * of its own stored source_ref.
 *
 * STATUS POLICY. `include_unpublished` extends the query past `publish` to
 * draft/pending/private/future content. Reading that content is a
 * PERMISSION, not a form option: `WpContentSourceService` gates the flag
 * behind `current_user_can( 'edit_posts' )` at import AND re-checks it at
 * every refresh, so the stored descriptor can never be used to read
 * unpublished content on behalf of someone who may not see it. Refresh
 * re-applies the stored filter unchanged -- it never silently downgrades to
 * published-only, and it never elevates either.
 *
 * @since 2.8.0
 */
final class WpContentQuery {

	/** Hard row cap for any query this descriptor can describe. */
	public const MAX_ROWS = 1000;

	public const DEFAULT_ROWS    = 100;
	public const DEFAULT_EXCERPT = 30;
	public const MIN_EXCERPT     = 5;
	public const MAX_EXCERPT     = 100;

	/** @var array<int,string> */
	private array $post_types;
	/** @var array<int,string> */
	private array $meta_keys;
	/** @var array<int,string> */
	private array $acf_fields;
	private bool $include_unpublished;
	private int $excerpt_words;
	private int $limit;

	/**
	 * @param array<int,string> $post_types          Post type names to query (non-empty).
	 * @param array<int,string> $meta_keys           Named custom-field keys, as chosen at import.
	 * @param array<int,string> $acf_fields          ACF field NAMES, as chosen at import.
	 * @param bool              $include_unpublished Whether the query extends past `publish`.
	 * @param int               $excerpt_words       Bounded excerpt length, in words.
	 * @param int               $limit               Maximum rows the query may return.
	 */
	public function __construct( array $post_types, array $meta_keys, array $acf_fields, bool $include_unpublished, int $excerpt_words, int $limit ) {
		$this->post_types          = self::key_list( $post_types );
		$this->meta_keys           = self::key_list( $meta_keys );
		$this->acf_fields          = self::key_list( $acf_fields );
		$this->include_unpublished = $include_unpublished;
		$this->excerpt_words       = max( self::MIN_EXCERPT, min( self::MAX_EXCERPT, $excerpt_words ) );
		$this->limit               = max( 1, min( self::MAX_ROWS, $limit ) );

		if ( array() === $this->post_types ) {
			throw new ImportException(
				esc_html__( 'Choose at least one content type to import.', '404ops-data-tables' )
			);
		}
	}

	/**
	 * Builds the descriptor from the Add New screen's own POST fields. Every
	 * input is sanitized here, once, so neither the service nor the refresh
	 * path ever re-touches request data.
	 *
	 * @param array<string,mixed> $post The sanitized-then-unslashed POST slice for this form.
	 * @throws ImportException When no post type was chosen.
	 */
	public static function from_request( array $post ): self {
		$types = array();

		if ( isset( $post['wp_content_post_types'] ) && is_array( $post['wp_content_post_types'] ) ) {
			foreach ( $post['wp_content_post_types'] as $type ) {
				$types[] = sanitize_key( (string) $type );
			}
		}

		$meta_keys = array();
		if ( isset( $post['wp_content_meta_keys'] ) ) {
			$parts = preg_split( '/[\s,]+/', (string) $post['wp_content_meta_keys'] );
			$parts = is_array( $parts ) ? $parts : array();

			foreach ( $parts as $key ) {
				if ( '' !== $key ) {
					$meta_keys[] = $key;
				}
			}
		}

		$acf_fields = array();
		if ( isset( $post['wp_content_acf_fields'] ) && is_array( $post['wp_content_acf_fields'] ) ) {
			foreach ( $post['wp_content_acf_fields'] as $name ) {
				$acf_fields[] = sanitize_key( (string) $name );
			}
		}

		return new self(
			$types,
			$meta_keys,
			$acf_fields,
			isset( $post['wp_content_include_unpublished'] ) && '1' === (string) $post['wp_content_include_unpublished'],
			isset( $post['wp_content_excerpt_words'] ) ? absint( $post['wp_content_excerpt_words'] ) : self::DEFAULT_EXCERPT,
			isset( $post['wp_content_limit'] ) ? absint( $post['wp_content_limit'] ) : self::DEFAULT_ROWS
		);
	}

	/**
	 * Decodes a stored source_ref. A ref that does not carry this class's
	 * own JSON shape is refused, never guessed at: a refresh that quietly
	 * imported "something" from a garbled descriptor would be worse than one
	 * that refuses and changes nothing.
	 *
	 * @throws ImportException When the descriptor is missing, garbled or shape-wrong.
	 */
	public static function from_json( string $ref ): self {
		$decoded = json_decode( $ref, true );

		if ( ! is_array( $decoded )
			|| ( $decoded['source'] ?? '' ) !== Sources::WP_CONTENT
			|| ! isset( $decoded['post_types'], $decoded['meta_keys'], $decoded['acf_fields'], $decoded['excerpt_words'], $decoded['limit'] )
			|| ! is_array( $decoded['post_types'] ) ) {
			throw new ImportException(
				esc_html__( 'This table\'s stored content query could not be read, so it cannot be refreshed. Import the content again as a new table.', '404ops-data-tables' )
			);
		}

		return new self(
			array_map( 'strval', array_values( $decoded['post_types'] ) ),
			is_array( $decoded['meta_keys'] ) ? array_map( 'strval', array_values( $decoded['meta_keys'] ) ) : array(),
			is_array( $decoded['acf_fields'] ) ? array_map( 'strval', array_values( $decoded['acf_fields'] ) ) : array(),
			true === ( $decoded['include_unpublished'] ?? false ),
			(int) $decoded['excerpt_words'],
			(int) $decoded['limit']
		);
	}

	/**
	 * The canonical JSON for a table's source_ref. Tagged with the source
	 * type so a ref from another source shape can never decode into this
	 * class.
	 */
	public function to_json(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The descriptor is the table's own source_ref, exactly per JsonSourceConfig/FileSourceRef precedent: internally encoded, already-validated scalar data.
		return (string) json_encode(
			array(
				'source'              => Sources::WP_CONTENT,
				'post_types'          => $this->post_types,
				'meta_keys'           => $this->meta_keys,
				'acf_fields'          => $this->acf_fields,
				'include_unpublished' => $this->include_unpublished,
				'excerpt_words'       => $this->excerpt_words,
				'limit'               => $this->limit,
			)
		);
	}

	/** @return array<int,string> */
	public function post_types(): array {
		return $this->post_types;
	}

	/** @return array<int,string> */
	public function meta_keys(): array {
		return $this->meta_keys;
	}

	/** @return array<int,string> */
	public function acf_fields(): array {
		return $this->acf_fields;
	}

	public function include_unpublished(): bool {
		return $this->include_unpublished;
	}

	public function excerpt_words(): int {
		return $this->excerpt_words;
	}

	public function limit(): int {
		return $this->limit;
	}

	/**
	 * The column plan's field choices in one list, in the exact order rows
	 * are generated: the four built-in fields first, then the named custom
	 * fields, then the ACF fields. The refresh path relies on this order
	 * being a pure function of the descriptor -- rows are replaced
	 * positionally, like every other file-source refresh.
	 *
	 * @return array<int,array{kind:string,key:string,label:string}>
	 */
	public function column_plan(): array {
		$plan   = array();
		$plan[] = array(
			'kind'  => 'title',
			'key'   => 'title',
			'label' => __( 'Title', '404ops-data-tables' ),
		);
		$plan[] = array(
			'kind'  => 'date',
			'key'   => 'date',
			'label' => __( 'Date', '404ops-data-tables' ),
		);
		$plan[] = array(
			'kind'  => 'author',
			'key'   => 'author',
			'label' => __( 'Author', '404ops-data-tables' ),
		);
		$plan[] = array(
			'kind'  => 'excerpt',
			'key'   => 'excerpt',
			'label' => __( 'Excerpt', '404ops-data-tables' ),
		);

		foreach ( $this->meta_keys as $key ) {
			$plan[] = array(
				'kind'  => 'meta',
				'key'   => $key,
				'label' => $key,
			);
		}

		foreach ( $this->acf_fields as $name ) {
			// An ACF field name chosen as a column is presented under its
			// field name; the human label is read per-field-group at render
			// time and may legitimately differ, so the table stays stable
			// even if the group's label is edited later.
			$plan[] = array(
				'kind'  => 'acf',
				'key'   => $name,
				'label' => $name,
			);
		}

		return $plan;
	}

	/**
	 * Trims, lowercases-nothing, dedupes and re-indexes a list of
	 * identifier-ish strings. Keys are used verbatim as stored (meta keys
	 * are case-sensitive in WordPress), but stripped of anything a form
	 * could smuggle in.
	 *
	 * @param array<int,mixed> $values
	 * @return array<int,string>
	 */
	private static function key_list( array $values ): array {
		$out = array();

		foreach ( $values as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$key = trim( sanitize_text_field( (string) $value ) );

			if ( '' !== $key && ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
		}

		return $out;
	}
}
