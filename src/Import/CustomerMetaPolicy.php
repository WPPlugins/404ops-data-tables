<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Which user-meta keys the WooCommerce-customers source may turn into
 * columns (dt#21, the customers source's custom-field remainder).
 *
 * A customer table is personal data already; a user-meta column can make it
 * a credential leak. So the rule is two locks, and both must open:
 *
 *  1. THE REFUSAL (pure, no site state -- `refusal()`): a key NAMED like a
 *     secret (`session_tokens`, anything containing `pass`, `pwd`, `token`,
 *     `key`, `secret`, `salt`, `nonce`, `hash`, `credential`, `session`) or
 *     a WordPress/WooCommerce internal (`_`-prefixed hidden meta, the
 *     table-prefixed `*capabilities` / `*user_level` / `*user-settings`
 *     family, core's per-user preferences, WooCommerce's `billing_*` /
 *     `shipping_*` address and phone fields, its persistent cart and
 *     activity stamps) is refused ALWAYS -- whatever is registered, whatever
 *     an admin typed into the allow-list. Nothing unlocks a refused key.
 *     The secret family is the query builder's `SchemaPolicy` family plus
 *     `key` (the brief's `*key*`), deliberately broad: a false refusal costs
 *     a column, a false admission costs a credential.
 *  2. THE ADMISSION (`is_permitted()`): the key is REGISTERED user meta
 *     (`register_meta( 'user', ... )` -- a plugin declared it as data) or it
 *     is on this site's admin-entered allow-list (`ALLOWLIST_OPTION`, which
 *     only a `manage_options` user can write, and which refuses what (1)
 *     refuses at save time too). ACF user fields are not registered meta,
 *     so the allow-list is how an admin opts them in by name.
 *
 * The admission is checked at import AND again at every refresh: a key an
 * admin later removes from the allow-list stops being read, and the refresh
 * says so with the table untouched rather than silently blanking a column.
 *
 * Address lines and phone numbers stay out for the reason the fixed column
 * plan leaves them out: the customer table is the minimum a customer list
 * is for (who, how to reach them, how much they buy).
 *
 * @since 3.20.0
 */
final class CustomerMetaPolicy {

	/** The most extra user-meta columns one customers table may carry. */
	public const MAX_KEYS = 5;

	/** The most keys the admin allow-list may hold. */
	public const MAX_ALLOWLIST = 50;

	/** The site's admin-entered allow-list (a list of meta keys). */
	public const ALLOWLIST_OPTION = 'ops404_data_tables_customer_meta_allowlist';

	/** The only key shape considered at all; anything else is refused as `shape`. */
	private const SHAPE = '/^[A-Za-z0-9_\-]{1,64}$/D';

	/** Named like a secret: refused everywhere, case-insensitively. */
	private const SECRET = '/(pass|pwd|token|key|secret|salt|nonce|hash|credential|session)/i';

	/** WordPress and WooCommerce internals by prefix (after lowercasing). */
	private const INTERNAL_PREFIXES = array( '_', 'billing_', 'shipping_', 'wc_', 'woocommerce_', 'wp_', 'metaboxhidden_', 'closedpostboxes_', 'meta-box-order_' );

	/** WordPress and WooCommerce internals by suffix, catching any table prefix. */
	private const INTERNAL_SUFFIXES = array( 'capabilities', 'user_level', 'user-settings', 'user-settings-time', 'dashboard_quick_press_last_post_id', 'persistent_cart', 'columnshidden' );

	/** WordPress and WooCommerce internals by exact name. */
	private const INTERNAL_KEYS = array(
		'rich_editing',
		'syntax_highlighting',
		'comment_shortcuts',
		'admin_color',
		'use_ssl',
		'show_admin_bar_front',
		'locale',
		'dismissed_wp_pointers',
		'default_password_nag',
		'show_welcome_panel',
		'primary_blog',
		'source_domain',
		'community-events-location',
		'nav_menu_recently_edited',
		'paying_customer',
		'last_update',
		'first_name',
		'last_name',
		'nickname',
		'description',
	);

	/**
	 * Why a key is refused outright, or null when the refusal lock is open.
	 * Pure: no site state, so the answer is the same at import, at refresh
	 * and at allow-list save.
	 *
	 * @return string|null One of `shape`, `secret`, `internal`; null when not refused.
	 */
	public static function refusal( string $key ): ?string {
		if ( 1 !== preg_match( self::SHAPE, $key ) ) {
			return 'shape';
		}

		$lower = strtolower( $key );

		if ( 1 === preg_match( self::SECRET, $lower ) ) {
			return 'secret';
		}

		foreach ( self::INTERNAL_PREFIXES as $prefix ) {
			if ( 0 === strncmp( $lower, $prefix, strlen( $prefix ) ) ) {
				return 'internal';
			}
		}

		foreach ( self::INTERNAL_SUFFIXES as $suffix ) {
			if ( strlen( $lower ) >= strlen( $suffix ) && substr( $lower, -strlen( $suffix ) ) === $suffix ) {
				return 'internal';
			}
		}

		return in_array( $lower, self::INTERNAL_KEYS, true ) ? 'internal' : null;
	}

	/**
	 * The admission: not refused, AND registered user meta or allow-listed.
	 */
	public static function is_permitted( string $key ): bool {
		if ( null !== self::refusal( $key ) ) {
			return false;
		}

		return in_array( $key, self::registered_keys(), true ) || in_array( $key, self::allowlist(), true );
	}

	/**
	 * Every key a customers table may use right now, for the form's picker:
	 * registered user meta and the allow-list, minus the refusals, sorted.
	 *
	 * @return array<int,string>
	 */
	public static function available_keys(): array {
		$keys = array_unique( array_merge( self::registered_keys(), self::allowlist() ) );
		$keys = array_values(
			array_filter(
				$keys,
				static function ( string $key ): bool {
					return null === self::refusal( $key );
				}
			)
		);
		sort( $keys, SORT_STRING );

		return $keys;
	}

	/**
	 * User meta registered through `register_meta()` (object type `user`,
	 * no subtype -- users have none), refusals NOT yet applied -- `is_permitted()` applies
	 * them.
	 *
	 * @return array<int,string>
	 */
	public static function registered_keys(): array {
		if ( ! function_exists( 'get_registered_meta_keys' ) ) {
			return array();
		}

		return array_map( 'strval', array_keys( (array) get_registered_meta_keys( 'user', '' ) ) );
	}

	/**
	 * The stored allow-list, re-validated on every read: a key that became
	 * refused (or a hand-edited option) never admits anything.
	 *
	 * @return array<int,string>
	 */
	public static function allowlist(): array {
		$stored = get_option( self::ALLOWLIST_OPTION, array() );

		return self::split( is_array( $stored ) ? $stored : array() )['kept'];
	}

	/**
	 * Splits candidate keys into the ones the allow-list may hold and the
	 * ones it refuses (with the reason), deduplicated, bounded.
	 *
	 * @param array<int|string,mixed> $candidates
	 * @return array{kept:array<int,string>,refused:array<string,string>}
	 */
	public static function split( array $candidates ): array {
		$kept    = array();
		$refused = array();

		foreach ( $candidates as $candidate ) {
			if ( ! is_scalar( $candidate ) ) {
				continue;
			}

			$key = trim( (string) $candidate );
			if ( '' === $key || in_array( $key, $kept, true ) ) {
				continue;
			}

			$reason = self::refusal( $key );
			if ( null !== $reason ) {
				$refused[ substr( $key, 0, 64 ) ] = $reason;
				continue;
			}

			if ( count( $kept ) < self::MAX_ALLOWLIST ) {
				$kept[] = $key;
			}
		}

		return array(
			'kept'    => $kept,
			'refused' => $refused,
		);
	}

	/**
	 * Saves the allow-list from free text (commas, spaces or newlines).
	 * The CALLER proves `manage_options` and the nonce; this refuses what
	 * the policy refuses and reports it, never storing a refused key.
	 *
	 * @return array{kept:array<int,string>,refused:array<string,string>}
	 */
	public static function save_allowlist( string $text ): array {
		$parts  = preg_split( '/[\s,]+/', $text );
		$result = self::split( is_array( $parts ) ? $parts : array() );

		update_option( self::ALLOWLIST_OPTION, $result['kept'], false );

		return $result;
	}
}
