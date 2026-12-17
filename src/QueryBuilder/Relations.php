<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * SUGGESTED join keys from WordPress's own (and WooCommerce's lookup-table)
 * relations -- the builder offers these first, so posts + postmeta is two
 * clicks, not a guess about which column is `post_id`.
 *
 * Suggestions only: a relation is offered when BOTH tables and BOTH columns
 * are in the live catalog (so a WooCommerce lookup relation appears only
 * where WooCommerce created those tables), and a chosen suggestion is
 * compiled exactly like a hand-picked join -- the Compiler proves it again.
 * WordPress declares no foreign keys, so there is nothing to read these
 * from; they are the documented core schema, written down once.
 *
 * Pure PHP.
 *
 * @since 3.19.0
 */
final class Relations {

	/**
	 * Unprefixed table.column pairs: [from table, from column, to table, to column, label].
	 */
	private const KNOWN = array(
		array( 'posts', 'ID', 'postmeta', 'post_id' ),
		array( 'posts', 'ID', 'term_relationships', 'object_id' ),
		array( 'term_relationships', 'term_taxonomy_id', 'term_taxonomy', 'term_taxonomy_id' ),
		array( 'term_taxonomy', 'term_id', 'terms', 'term_id' ),
		array( 'terms', 'term_id', 'termmeta', 'term_id' ),
		array( 'posts', 'post_author', 'users', 'ID' ),
		array( 'posts', 'post_parent', 'posts', 'ID' ),
		array( 'users', 'ID', 'usermeta', 'user_id' ),
		array( 'comments', 'comment_post_ID', 'posts', 'ID' ),
		array( 'posts', 'ID', 'comments', 'comment_post_ID' ),
		array( 'comments', 'comment_ID', 'commentmeta', 'comment_id' ),
		array( 'comments', 'user_id', 'users', 'ID' ),
		// WooCommerce's lookup tables (present only where WooCommerce made them).
		array( 'posts', 'ID', 'wc_product_meta_lookup', 'product_id' ),
		array( 'wc_product_meta_lookup', 'product_id', 'posts', 'ID' ),
		array( 'wc_order_product_lookup', 'product_id', 'posts', 'ID' ),
		array( 'wc_order_product_lookup', 'order_id', 'wc_order_stats', 'order_id' ),
		array( 'wc_order_stats', 'order_id', 'wc_order_product_lookup', 'order_id' ),
		array( 'wc_order_stats', 'customer_id', 'wc_customer_lookup', 'customer_id' ),
		array( 'wc_customer_lookup', 'user_id', 'users', 'ID' ),
		array( 'wc_category_lookup', 'category_id', 'terms', 'term_id' ),
		array( 'wc_product_meta_lookup', 'product_id', 'wc_order_product_lookup', 'product_id' ),
	);

	/**
	 * The known relations whose two ends are both in the catalog, as full
	 * table names.
	 *
	 * @return list<array{from:string,from_column:string,to:string,to_column:string}>
	 */
	public static function suggested( Catalog $catalog, SchemaPolicy $policy ): array {
		$out = array();
		foreach ( self::KNOWN as $known ) {
			$from = self::resolve( $catalog, $policy, $known[0] );
			$to   = self::resolve( $catalog, $policy, $known[2] );
			if ( null === $from || null === $to || null === $catalog->column( $from, $known[1] ) || null === $catalog->column( $to, $known[3] ) ) {
				continue;
			}
			$out[] = array(
				'from'        => $from,
				'from_column' => $known[1],
				'to'          => $to,
				'to_column'   => $known[3],
			);
		}

		return $out;
	}

	/**
	 * The catalog's name for an unprefixed core table: the site prefix
	 * first, then (for users/usermeta on multisite) any catalog table that
	 * ends in `_{bare}` and unprefixes to it.
	 */
	private static function resolve( Catalog $catalog, SchemaPolicy $policy, string $bare ): ?string {
		$name = $policy->prefix() . $bare;
		if ( $catalog->has_table( $name ) ) {
			return $name;
		}
		foreach ( $catalog->tables() as $table ) {
			if ( $policy->unprefixed( $table ) === $bare ) {
				return $table;
			}
		}

		return null;
	}
}
