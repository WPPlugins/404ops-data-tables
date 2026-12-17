<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view of this site's WooCommerce catalog (dt#21, P10) -- the
 * WooCommerce half of the integrations issue, riding the same architecture
 * the WordPress-content source ships.
 *
 * Products become table rows -- name, SKU, the three prices, the stock
 * pair, categories, tags, a bounded short description, and the created
 * date -- queried through `wc_get_products()`, WooCommerce's official read
 * API. Nothing here queries SQL directly, touches a `_`-prefixed meta key,
 * or writes to WooCommerce storage of any kind.
 *
 * CONDITIONAL, HONESTLY. The source exists only while WooCommerce is
 * active: every entry point re-probes `class_exists( 'WooCommerce' ) &&
 * function_exists( 'wc_get_products' )` before the first Woo call it makes
 * -- the same per-call probe discipline `FormEntries\GravityFormsSource`
 * applies to GFAPI, because a plugin can be deactivated while an import
 * screen sits open in another tab. When WooCommerce is absent the section
 * is absent: the import form renders nothing and the service imports
 * nothing -- never a locked stub, never a fatal.
 *
 * SNAPSHOTS, NOT A LIVE PIPE (same semantics as the WordPress-content
 * source, and for the same named reason): a table built from this source
 * holds the catalog as it was when the import (or last refresh) ran.
 * Refreshing re-runs the stored query through
 * `WooProductSourceService::refresh()` -- the same resync path every file
 * source uses -- so the table follows the CURRENT catalog on demand, not
 * automatically.
 *
 * VARIATIONS ARE NOT ROWS (named deferral): the query filters the four
 * PARENT product types (simple, variable, grouped, external), so a
 * variation can never enter the table in this slice. A variable product's
 * parent imports as one row, and its price cell holds what WooCommerce
 * reports for the parent -- the range's MINIMUM, WooCommerce's own stored
 * shape for a variable parent's price. Exploding variations into rows is
 * its own slice, deliberately not this one's side effect.
 *
 * @since 3.3.0
 */
final class WooProductSource {

	/**
	 * Bounds one query to a bounded row count -- the same "no unbounded
	 * query" discipline as `WpContentSource::MAX_ROWS`. The descriptor
	 * clamps its own limit to this too; this is the reader's independent
	 * belt to the descriptor's braces.
	 */
	public const MAX_ROWS = WooProductQuery::MAX_ROWS;

	/** The PARENT product types the query asks for; `variation` is excluded by name (see the class docblock's deferral). */
	private const PARENT_TYPES = array( 'simple', 'variable', 'grouped', 'external' );

	public function __construct() {
	}

	/**
	 * Whether WooCommerce is present and answering. Checked through the
	 * class and function this source actually calls, never a version
	 * constant: if WooCommerce is deactivated mid-life the section
	 * disappears with it, and a stored table's refresh fails with a named
	 * sentence rather than a "class not found" fatal.
	 */
	public function is_available(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_products' );
	}

	/**
	 * Runs the descriptor's query and returns the complete bounded snapshot
	 * with its typed column set. The result is small by construction (<=
	 * MAX_ROWS rows), so one array return keeps the import and its column
	 * detection a single read of the catalog, exactly like
	 * `WpContentSource::snapshot()`'s single-read precedent.
	 *
	 * When WooCommerce is not active the snapshot is empty -- an honest
	 * nothing, which the service's callers render as "no products imported"
	 * rather than a fatal.
	 *
	 * @return array{columns:ColumnSet,rows:array<int,array<int,string>>}
	 */
	public function snapshot( WooProductQuery $query ): array {
		if ( ! $this->is_available() ) {
			return array(
				'columns' => $this->build_columns( $query, array() ),
				'rows'    => array(),
			);
		}

		$products = $this->query_products( $query );

		return array(
			'columns' => $this->build_columns( $query, $products ),
			'rows'    => $this->build_rows( $query, $products ),
		);
	}

	/**
	 * The wc_get_products() call. Newest id first: a refresh's positional
	 * diff is only as honest as the query's stability, and the product id
	 * is the catalog's own monotonic clock -- equal-date products always
	 * order the same way, which a `date` orderby alone could not promise.
	 *
	 * @return array<int,mixed> WC_Product objects on a real install. Typed
	 *                          mixed on purpose: WooCommerce is an OPTIONAL
	 *                          plugin and is not present in this repo's
	 *                          analysis environment, so `WC_Product` is
	 *                          unknown to PHPStan; every read below goes
	 *                          through the same guarded-getter discipline
	 *                          `FormEntries\GravityFormsSource` applies to
	 *                          GF's unpinned shapes.
	 */
	private function query_products( WooProductQuery $query ): array {
		$args = array(
			'status'  => $query->statuses(),
			'type'    => self::PARENT_TYPES,
			'limit'   => min( self::MAX_ROWS, $query->limit() ),
			'orderby' => 'id',
			'order'   => 'DESC',
			'return'  => 'objects',
		);

		// WooCommerce is an OPTIONAL third-party plugin and is not present
		// in this repo's analysis environment, so its functions are unknown
		// to PHPStan; this call site (and every read below) is guarded by
		// is_available()'s own probes, and the same guard governs whether
		// the import form ever offers this section.
		// @phpstan-ignore-next-line function.notFound
		$products = wc_get_products( $args );

		return is_array( $products ) ? array_values( $products ) : array();
	}

	/**
	 * The typed column set, in `column_plan()` order.
	 *
	 * Types: name, SKU, stock status, the managed flag and the term joins
	 * are text by construction; Created is a date by construction; the
	 * three prices and the stock quantity are NUMBER only when
	 * TypeDetector, run over the column's sampled values, says number AND
	 * every sampled value really is numeric -- the exact rule the
	 * WordPress-content source applies to custom-field values, because
	 * WooCommerce's API hands these values back as STRINGS and a price
	 * column's type must never rest on a 90%-confident guess about values
	 * the table will sort numerically.
	 *
	 * @param array<int,mixed> $products
	 */
	private function build_columns( WooProductQuery $query, array $products ): ColumnSet {
		$columns = array();
		$seq     = 1;

		foreach ( $this->column_plan() as $index => $field ) {
			$values = array();

			if ( 'sampled' === $field['kind'] ) {
				foreach ( $products as $product ) {
					$values[] = $this->sampled_value( $product, (string) $field['getter'] );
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
	 * The fixed column plan, in the exact order rows are generated: the
	 * refresh path relies on this order being a pure function of the
	 * descriptor -- rows are replaced positionally, like every other file
	 * source refresh.
	 *
	 * `kind` is 'sampled' for the columns whose type TypeDetector decides
	 * (their values are read once per product for detection and again for
	 * the row), 'getter' for plain-text reads, 'terms' for the id-list
	 * getters, 'description' for the bounded short description, and 'date'
	 * for the created stamp.
	 *
	 * Public so the refresh path can learn the plan's width without a
	 * second copy of it living in the service.
	 *
	 * @return array<int,array{kind:string,getter:string,label:string}>
	 */
	public function column_plan(): array {
		return array(
			array(
				'kind'   => 'getter',
				'getter' => 'get_name',
				'label'  => __( 'Name', '404ops-data-tables' ),
			),
			array(
				'kind'   => 'getter',
				'getter' => 'get_sku',
				'label'  => __( 'SKU', '404ops-data-tables' ),
			),
			array(
				'kind'   => 'sampled',
				'getter' => 'get_price',
				'label'  => __( 'Price', '404ops-data-tables' ),
			),
			array(
				'kind'   => 'sampled',
				'getter' => 'get_regular_price',
				'label'  => __( 'Regular price', '404ops-data-tables' ),
			),
			array(
				'kind'   => 'sampled',
				'getter' => 'get_sale_price',
				'label'  => __( 'Sale price', '404ops-data-tables' ),
			),
			array(
				'kind'   => 'getter',
				'getter' => 'get_stock_status',
				'label'  => __( 'Stock status', '404ops-data-tables' ),
			),
			array(
				'kind'   => 'sampled',
				'getter' => 'get_stock_quantity',
				'label'  => __( 'Stock quantity', '404ops-data-tables' ),
			),
			array(
				'kind'   => 'managed',
				'getter' => 'get_manage_stock',
				'label'  => __( 'Stock managed', '404ops-data-tables' ),
			),
			array(
				'kind'   => 'terms',
				'getter' => 'get_category_ids',
				'label'  => __( 'Categories', '404ops-data-tables' ),
			),
			array(
				'kind'   => 'terms',
				'getter' => 'get_tag_ids',
				'label'  => __( 'Tags', '404ops-data-tables' ),
			),
			array(
				'kind'   => 'description',
				'getter' => 'get_short_description',
				'label'  => __( 'Short description', '404ops-data-tables' ),
			),
			array(
				'kind'   => 'date',
				'getter' => 'get_date_created',
				'label'  => __( 'Created', '404ops-data-tables' ),
			),
		);
	}

	/**
	 * @param string[] $values The column's values over the whole snapshot.
	 */
	private function field_type( int $plan_index, array $values ): string {
		if ( 11 === $plan_index ) {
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
	 * @param array<int,mixed> $products
	 * @return array<int,array<int,string>>
	 */
	private function build_rows( WooProductQuery $query, array $products ): array {
		$rows = array();

		foreach ( $products as $product ) {
			$row = array();

			foreach ( $this->column_plan() as $field ) {
				$row[] = $this->cell_for( $product, $field, $query );
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * @param mixed                                         $product WC_Product objects on a real install; typed mixed for the reason query_products() documents.
	 * @param array{kind:string,getter:string,label:string} $field
	 */
	private function cell_for( $product, array $field, WooProductQuery $query ): string {
		switch ( $field['kind'] ) {
			case 'sampled':
				return $this->sampled_value( $product, (string) $field['getter'] );
			case 'getter':
				return $this->scalar_value( $product, (string) $field['getter'] );
			case 'managed':
				// A boolean through the official getter, presented as the
				// two words an admin can read and filter -- never '1'/''
				// whose meaning has to be remembered.
				return true === $this->raw_value( $product, (string) $field['getter'] ) ? __( 'Yes', '404ops-data-tables' ) : __( 'No', '404ops-data-tables' );
			case 'terms':
				return $this->term_names( $product, (string) $field['getter'] );
			case 'description':
				return $this->bounded_text( $this->scalar_value( $product, (string) $field['getter'] ), $query->description_words() );
			case 'date':
				return $this->created( $product );
		}

		return '';
	}

	/**
	 * One getter's raw answer, or null when the object cannot answer.
	 *
	 * @param mixed $product
	 * @return mixed
	 */
	private function raw_value( $product, string $getter ) {
		if ( ! is_object( $product ) || ! method_exists( $product, $getter ) ) {
			return null;
		}

		return $product->{$getter}();
	}

	/**
	 * One getter's scalar answer as a string; nulls and structures (an
	 * unmanaged stock's null quantity) import as empty cells rather than
	 * stringified PHP, per the WordPress-content source's honesty rule.
	 *
	 * @param mixed $product
	 */
	private function scalar_value( $product, string $getter ): string {
		$value = $this->raw_value( $product, $getter );

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * The sampled columns' string form -- the same value the row carries,
	 * read once here and once per row: the type detector and the table
	 * must never disagree about what a column holds.
	 *
	 * @param mixed $product
	 */
	private function sampled_value( $product, string $getter ): string {
		return $this->scalar_value( $product, $getter );
	}

	/**
	 * Category/tag ids -> comma-joined names, resolved through core's own
	 * term API. A term that no longer resolves (deleted after the product
	 * was last saved) contributes nothing rather than an empty name.
	 *
	 * @param mixed $product
	 */
	private function term_names( $product, string $getter ): string {
		$ids = $this->raw_value( $product, $getter );

		if ( ! is_array( $ids ) ) {
			return '';
		}

		$names = array();

		foreach ( $ids as $id ) {
			$term = get_term( (int) $id );

			if ( $term instanceof WP_Term && '' !== $term->name ) {
				$names[] = $term->name;
			}
		}

		return implode( ', ', $names );
	}

	/**
	 * The bounded short description: markup and shortcodes stripped, then
	 * trimmed to the descriptor's word bound with a trailing ellipsis --
	 * the same rule the WordPress-content source's excerpt applies.
	 */
	private function bounded_text( string $text, int $words ): string {
		$text = wp_strip_all_tags( strip_shortcodes( $text ) );

		return (string) wp_trim_words( $text, $words, '…' );
	}

	/**
	 * The created stamp, site-local, in the ymd shape the column's type
	 * declares and the MySQL connector's snapshots already use. WooCommerce
	 * answers a WC_DateTime (a DateTime subclass), so the format call is
	 * core API; anything that cannot answer as a date imports empty rather
	 * than stringified.
	 *
	 * @param mixed $product
	 */
	private function created( $product ): string {
		$value = $this->raw_value( $product, 'get_date_created' );

		if ( $value instanceof \DateTimeInterface ) {
			return $value->format( 'Y-m-d H:i:s' );
		}

		return '';
	}
}
