<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Row-action nonce helper.
 *
 * The whole point is that the action literal is ID-SCOPED:
 * `ops404_dt_delete_12`, never a page-wide `ops404_dt_delete`. With a page-wide
 * action, a signed delete link the site owner legitimately obtained for table A
 * verifies against table B as well -- a one-parameter replay that deletes
 * something the link was never issued for. This is a standing estate
 * convention, and `TableActionsTest` proves it by cross-replay.
 *
 * @since 0.1.0
 */
final class Nonce {

	private const PREFIX = 'ops404_dt_';

	public static function row_action( string $action, int $id ): string {
		return self::PREFIX . $action . '_' . $id;
	}

	/**
	 * @param array<string,string|int> $extra
	 */
	public static function url( string $base_url, string $action, int $id, array $extra = array() ): string {
		$url = add_query_arg(
			array_merge(
				array(
					'action' => $action,
					'table'  => $id,
				),
				$extra
			),
			$base_url
		);

		return wp_nonce_url( $url, self::row_action( $action, $id ) );
	}

	public static function verify_row_action( string $action, int $id, string $nonce ): bool {
		return false !== wp_verify_nonce( $nonce, self::row_action( $action, $id ) );
	}

	/**
	 * The action literal for an operation that names TWO ids at once -- "apply
	 * template B to table A" -- so the nonce is bound to the PAIR:
	 * `ops404_dt_template_apply_12_3`. `row_action()` is int-id only, and
	 * scoping this to one id would let a link minted for (table 12, template 3)
	 * verify for (table 12, template 4): the one-parameter replay this class
	 * exists to prevent, one level up. The underscore separator keeps
	 * (1, 23) and (12, 3) distinct.
	 */
	public static function pair_action( string $action, int $first, int $second ): string {
		return self::PREFIX . $action . '_' . $first . '_' . $second;
	}

	/**
	 * The action literal for an operation scoped to a NAMED thing rather
	 * than a numeric id -- installing starter template `price-list` is
	 * `ops404_dt_template_starter_price-list`, so a nonce minted for one
	 * starter does not install another. The caller validates $name against
	 * its own closed list BEFORE minting or verifying; this only builds the
	 * literal.
	 *
	 * @since 3.18.0
	 */
	public static function named_action( string $action, string $name ): string {
		return self::PREFIX . $action . '_' . $name;
	}

	public static function verify_named_action( string $action, string $name, string $nonce ): bool {
		return false !== wp_verify_nonce( $nonce, self::named_action( $action, $name ) );
	}

	public static function verify_pair_action( string $action, int $first, int $second, string $nonce ): bool {
		return false !== wp_verify_nonce( $nonce, self::pair_action( $action, $first, $second ) );
	}
}
