<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Sync\Sources;

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce-product query descriptor (dt#21, P10): under WHICH status
 * policy, with WHICH bounds.
 *
 * This object is the table's `source_ref`. Exactly like
 * `Sync\JsonSourceConfig` for a JSON source and `WpContentQuery` for the
 * WordPress-content source, the descriptor is stored as canonical JSON on
 * the table row, which is what makes the refresh honest:
 * `WooProductSourceService::refresh()` decodes the SAME descriptor and
 * re-runs the SAME catalog query against the CURRENT products -- never a
 * replay of what the import happened to see.
 *
 * Immutable. Every scalar is normalized in the constructor, so two
 * descriptors built from the same choices always serialize identically and
 * a refresh can never be surprised by the shape of its own stored
 * source_ref.
 *
 * STATUS POLICY. `include_drafts` extends the query past `publish` to
 * draft/pending/private products. Reading that content is a PERMISSION, not
 * a form option: `WooProductSourceService` gates the flag behind
 * `current_user_can( 'edit_products' )` -- the capability WooCommerce itself
 * grants for editing the catalog -- at import AND re-checks it at every
 * refresh, so the stored descriptor can never be used to read unpublished
 * products on behalf of someone who may not see them. Refresh re-applies
 * the stored filter unchanged -- it never silently downgrades to
 * published-only, and it never elevates either.
 *
 * @since 3.3.0
 */
final class WooProductQuery {

	/** Hard row cap for any query this descriptor can describe -- the WP-content source's bound, the same "no unbounded query" discipline. */
	public const MAX_ROWS = 1000;

	public const DEFAULT_ROWS        = 100;
	public const DEFAULT_DESCRIPTION = 30;
	public const MIN_DESCRIPTION     = 5;
	public const MAX_DESCRIPTION     = 100;

	private bool $include_drafts;
	private int $description_words;
	private int $limit;

	/**
	 * @param bool $include_drafts  Whether the query extends past `publish`.
	 * @param int  $description_words Bounded short-description length, in words.
	 * @param int  $limit            Maximum rows the query may return.
	 */
	public function __construct( bool $include_drafts, int $description_words, int $limit ) {
		$this->include_drafts    = $include_drafts;
		$this->description_words = max( self::MIN_DESCRIPTION, min( self::MAX_DESCRIPTION, $description_words ) );
		$this->limit             = max( 1, min( self::MAX_ROWS, $limit ) );
	}

	/**
	 * Builds the descriptor from the Add New screen's own POST fields. Every
	 * input is sanitized here, once, so neither the service nor the refresh
	 * path ever re-touches request data.
	 *
	 * @param array<string,mixed> $post The sanitized-then-unslashed POST slice for this form.
	 */
	public static function from_request( array $post ): self {
		return new self(
			isset( $post['woo_product_include_drafts'] ) && '1' === (string) $post['woo_product_include_drafts'],
			isset( $post['woo_product_description_words'] ) ? absint( $post['woo_product_description_words'] ) : self::DEFAULT_DESCRIPTION,
			isset( $post['woo_product_limit'] ) ? absint( $post['woo_product_limit'] ) : self::DEFAULT_ROWS
		);
	}

	/**
	 * Decodes a stored source_ref. A ref that does not carry this class's
	 * own JSON shape is refused, never guessed at: a refresh that quietly
	 * imported "something" from a garbled descriptor would be worse than one
	 * that refuses and changes nothing.
	 *
	 * @throws ImportException When the descriptor is missing or garbled.
	 */
	public static function from_json( string $ref ): self {
		$decoded = json_decode( $ref, true );

		if ( ! is_array( $decoded )
			|| ( $decoded['source'] ?? '' ) !== Sources::WOO_PRODUCT
			|| ! isset( $decoded['description_words'], $decoded['limit'] ) ) {
			throw new ImportException(
				esc_html__( 'This table\'s stored product query could not be read, so it cannot be refreshed. Import the products again as a new table.', '404ops-data-tables' )
			);
		}

		return new self(
			true === ( $decoded['include_drafts'] ?? false ),
			(int) $decoded['description_words'],
			(int) $decoded['limit']
		);
	}

	/**
	 * The canonical JSON for a table's source_ref. Tagged with the source
	 * type so a ref from another source shape can never decode into this
	 * class.
	 */
	public function to_json(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The descriptor is the table's own source_ref, exactly per WpContentQuery/JsonSourceConfig precedent: internally encoded, already-validated scalar data.
		return (string) json_encode(
			array(
				'source'            => Sources::WOO_PRODUCT,
				'include_drafts'    => $this->include_drafts,
				'description_words' => $this->description_words,
				'limit'             => $this->limit,
			)
		);
	}

	public function include_drafts(): bool {
		return $this->include_drafts;
	}

	public function description_words(): int {
		return $this->description_words;
	}

	public function limit(): int {
		return $this->limit;
	}

	/**
	 * The status list the query asks for: `publish` alone by default; the
	 * three unpublished statuses a shop admin may read when the descriptor
	 * extends the query. Products do not schedule (`future` is not a
	 * product status), so the WP-content list's `future` has no place here.
	 *
	 * @return array<int,string>
	 */
	public function statuses(): array {
		return $this->include_drafts
			? array( 'publish', 'pending', 'draft', 'private' )
			: array( 'publish' );
	}
}
