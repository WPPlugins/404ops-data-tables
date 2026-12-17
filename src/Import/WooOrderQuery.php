<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Sync\Sources;

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce-order query descriptor (dt#21, P10's orders half): WHICH
 * statuses, under WHICH bound.
 *
 * This object is the table's `source_ref`, the exact discipline
 * `WooProductQuery` established: canonical JSON on the table row, decoded
 * unchanged at refresh, refused -- never guessed at -- when the stored
 * shape is not this class's own.
 *
 * STATUS POLICY. Orders have no "published" tail: every order is customer
 * data. The descriptor therefore carries the status SET the import asks
 * for (bounded to WooCommerce's registered order statuses at request
 * time), and the service gates EVERY read of ANY order query behind
 * `manage_woocommerce` -- the capability WooCommerce itself grants for
 * reading the shop's orders. There is no public-knowledge default to
 * relax into.
 *
 * REFUNDS ARE NOT ROWS (named deferral, the variations line's sibling):
 * the query pins `type: shop_order`, so a refund can never enter the
 * table in this slice. Order refunds as rows (or columns against their
 * parent order) is its own slice, deliberately not this one's side
 * effect.
 *
 * @since 3.7.0
 */
final class WooOrderQuery {

	/** Hard row cap for any query this descriptor can describe. */
	public const MAX_ROWS = 5000;

	public const DEFAULT_ROWS = 500;

	/** The statuses a fresh import asks for, when the form did not name any. */
	public const DEFAULT_STATUSES = array( 'wc-completed', 'wc-processing' );

	/** @var array<int,string> */
	private array $statuses;
	private int $limit;

	/**
	 * @param array<int,string> $statuses WooCommerce order-status keys (the `wc-` prefixed form `wc_get_order_statuses()` mints).
	 * @param int               $limit    Maximum rows the query may return.
	 */
	public function __construct( array $statuses, int $limit ) {
		$this->statuses = self::sanitize_statuses( $statuses );
		$this->limit    = max( 1, min( self::MAX_ROWS, $limit ) );
	}

	/**
	 * Unknown or non-string status words are dropped, not fatalled: a form
	 * POST carries nothing that can widen the query past the statuses
	 * WooCommerce itself registers, and an empty selection means the
	 * default paid statuses. The canonical order (the registered order)
	 * makes two descriptors built from the same choices serialize
	 * identically.
	 *
	 * @param array<int,mixed> $statuses
	 * @return array<int,string>
	 */
	private static function sanitize_statuses( array $statuses ): array {
		$registered = function_exists( 'wc_get_order_statuses' ) ? array_keys( (array) wc_get_order_statuses() ) : array();
		$allowed    = array() !== $registered ? $registered : array( 'wc-completed', 'wc-processing', 'wc-on-hold', 'wc-cancelled', 'wc-refunded', 'wc-failed', 'wc-pending' );
		$kept       = array();

		foreach ( $statuses as $status ) {
			if ( is_string( $status ) && in_array( $status, $allowed, true ) ) {
				$kept[ $status ] = true;
			}
		}

		if ( array() === $kept ) {
			$kept = array_fill_keys( self::DEFAULT_STATUSES, true );
		}

		return array_values( array_intersect( $allowed, array_keys( $kept ) ) );
	}

	/**
	 * Builds the descriptor from the Add New screen's own POST fields.
	 * Every input is sanitized here, once.
	 *
	 * @param array<string,mixed> $post The sanitized-then-unslashed POST slice for this form.
	 */
	public static function from_request( array $post ): self {
		$statuses = array();

		if ( isset( $post['woo_order_statuses'] ) && is_array( $post['woo_order_statuses'] ) ) {
			$statuses = array_values( array_filter( $post['woo_order_statuses'], 'is_string' ) );
		}

		return new self(
			$statuses,
			isset( $post['woo_order_limit'] ) ? absint( $post['woo_order_limit'] ) : self::DEFAULT_ROWS
		);
	}

	/**
	 * Decodes a stored source_ref. A ref that does not carry this class's
	 * own JSON shape is refused, never guessed at.
	 *
	 * @throws ImportException When the descriptor is missing or garbled.
	 */
	public static function from_json( string $ref ): self {
		$decoded = json_decode( $ref, true );

		if ( ! is_array( $decoded )
			|| ( $decoded['source'] ?? '' ) !== Sources::WOO_ORDER
			|| ! isset( $decoded['statuses'], $decoded['limit'] )
			|| ! is_array( $decoded['statuses'] ) ) {
			throw new ImportException(
				esc_html__( 'This table\'s stored order query could not be read, so it cannot be refreshed. Import the orders again as a new table.', '404ops-data-tables' )
			);
		}

		return new self(
			array_values( array_filter( $decoded['statuses'], 'is_string' ) ),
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
				'source'   => Sources::WOO_ORDER,
				'statuses' => $this->statuses,
				'limit'    => $this->limit,
			)
		);
	}

	/** @return array<int,string> */
	public function statuses(): array {
		return $this->statuses;
	}

	public function limit(): int {
		return $this->limit;
	}
}
