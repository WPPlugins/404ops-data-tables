<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Sync\Sources;

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce-customer query descriptor (dt#21, P10's customers half):
 * WHO is read (roles, registration range, guests), WHICH rows survive
 * (country, minimum orders, minimum spend), WHICH extra user-meta columns
 * ride along, under WHICH bound.
 *
 * This object is the table's `source_ref`, the exact discipline
 * `WooOrderQuery` and `WooProductQuery` established: canonical JSON on the
 * table row, decoded unchanged at refresh, refused -- never guessed at --
 * when the stored shape is not this class's own. A 3.8.0 descriptor (source
 * + limit only) still decodes, to exactly the query it always described.
 *
 * WHO IS A CUSTOMER. WooCommerce has no customer table and no
 * `wc_get_customers()` (there is no such function; `wc-user-functions.php`
 * carries only the `wc_get_customer_*` per-customer helpers). A customer is
 * a WordPress USER, read through WooCommerce's own `WC_Customer` object. The
 * role list defaults to `customer` and can only ever name CUSTOMER-LIKE
 * roles (`is_customer_like_role()`): a role granting any staff capability
 * (editing posts, listing or editing users, managing options or the shop)
 * is dropped at request time AND again at every decode -- so no form POST,
 * and no role later promoted to staff, widens the query into the site's
 * staff list. The drop narrows, never widens (the orders source's status
 * rule).
 *
 * GUESTS (since 3.20.0, opt-in): a guest checkout leaves an order with a
 * billing email and no account. With `guests` on, the reader folds the
 * most recent `WooCustomerSource::GUEST_ORDER_CAP` paid guest orders into
 * one row per billing email. Registration range and roles describe
 * ACCOUNTS -- a guest has neither, so those two never remove a guest row;
 * country, minimum orders and minimum spend apply to both.
 *
 * ORDER DATES (dt#29, opt-in): First order / Last order columns for every
 * row -- an account's from two per-customer order queries, a guest's from the
 * guest scan. The two columns already exist whenever guests are on; this
 * switch adds them without guests.
 *
 * MERGING GUESTS INTO ACCOUNTS (dt#29, opt-in, because it changes what an
 * account row's figures mean): paid guest orders whose billing email equals
 * an account's own login email (`user_email`, compared lowercased) count
 * toward that account -- orders, total spent, order dates -- and a "Guest
 * orders merged" column says how many each account absorbed. The rule and
 * its privacy consequence are in docs/woocommerce-customers-source.md.
 *
 * META KEYS are syntactically sanitised and policy-refused HERE (a secret
 * or internal key is an ImportException naming it, at request and at
 * decode); whether a key is still ADMITTED (registered or allow-listed) is
 * site state, checked by the service at import and every refresh.
 *
 * @since 3.8.0
 */
final class WooCustomerQuery {

	/** Hard row cap for any query this descriptor can describe. */
	public const MAX_ROWS = 5000;

	public const DEFAULT_ROWS = 500;

	/** The role list a fresh import (and every 3.8.0 descriptor) reads. */
	public const DEFAULT_ROLES = array( 'customer' );

	/** Bounds on the filter inputs, so a POST cannot smuggle a huge list. */
	public const MAX_COUNTRIES  = 50;
	public const MAX_ROLES      = 10;
	public const MAX_MIN_ORDERS = 1000000;

	/** Capabilities that make a role STAFF, never a customer list. */
	private const STAFF_CAPS = array( 'edit_posts', 'upload_files', 'list_users', 'edit_users', 'promote_users', 'create_users', 'manage_options', 'moderate_comments', 'manage_woocommerce', 'view_woocommerce_reports', 'edit_shop_orders', 'edit_products' );

	private int $limit;
	private bool $guests;
	/** @var array<int,string> */
	private array $roles;
	private string $registered_from;
	private string $registered_to;
	/** @var array<int,string> */
	private array $countries;
	private int $min_orders;
	private string $min_spent;
	/** @var array<int,string> */
	private array $meta_keys;
	private bool $order_dates;
	private bool $merge_guests;

	/**
	 * @param int                $limit           Maximum account rows (and, separately, guest rows).
	 * @param bool               $guests          Whether guest buyers are rows.
	 * @param array<int,mixed>   $roles           Role keys; non-customer-like ones are dropped.
	 * @param string             $registered_from `Y-m-d` or '' (inclusive, GMT, as core stores it).
	 * @param string             $registered_to   `Y-m-d` or '' (inclusive).
	 * @param array<int,mixed>   $countries       ISO 3166-1 alpha-2 billing countries; '' entries dropped.
	 * @param int                $min_orders      0 = off.
	 * @param string             $min_spent       Decimal string; '' or 0 = off.
	 * @param array<int,mixed>   $meta_keys       User-meta keys for extra columns.
	 * @param bool               $order_dates     Whether every row carries First order / Last order.
	 * @param bool               $merge_guests    Whether guest orders by an account's own email count toward that account.
	 * @throws ImportException When the registration range is inverted or a meta key is refused / over the cap.
	 */
	public function __construct( int $limit, bool $guests = false, array $roles = self::DEFAULT_ROLES, string $registered_from = '', string $registered_to = '', array $countries = array(), int $min_orders = 0, string $min_spent = '', array $meta_keys = array(), bool $order_dates = false, bool $merge_guests = false ) {
		$this->limit           = max( 1, min( self::MAX_ROWS, $limit ) );
		$this->guests          = $guests;
		$this->roles           = self::sanitize_roles( $roles );
		$this->registered_from = self::sanitize_date( $registered_from );
		$this->registered_to   = self::sanitize_date( $registered_to );
		$this->countries       = self::sanitize_countries( $countries );
		$this->min_orders      = max( 0, min( self::MAX_MIN_ORDERS, $min_orders ) );
		$this->min_spent       = self::sanitize_amount( $min_spent );
		$this->meta_keys       = self::sanitize_meta_keys( $meta_keys );
		$this->order_dates     = $order_dates;
		$this->merge_guests    = $merge_guests;

		if ( '' !== $this->registered_from && '' !== $this->registered_to && $this->registered_from > $this->registered_to ) {
			throw new ImportException(
				esc_html__( 'The registration date range ends before it starts. Nothing was imported or changed.', '404ops-data-tables' )
			);
		}
	}

	/**
	 * Builds the descriptor from the Add New screen's own POST fields.
	 *
	 * @param array<string,mixed> $post The unslashed POST slice for this form.
	 * @throws ImportException When a field is refused (see the constructor).
	 */
	public static function from_request( array $post ): self {
		$countries = array();
		if ( isset( $post['woo_customer_countries'] ) && is_string( $post['woo_customer_countries'] ) ) {
			$split     = preg_split( '/[\s,]+/', $post['woo_customer_countries'] );
			$countries = is_array( $split ) ? $split : array();
		}

		$meta = array();
		if ( isset( $post['woo_customer_meta_keys'] ) && is_array( $post['woo_customer_meta_keys'] ) ) {
			$meta = array_values( $post['woo_customer_meta_keys'] );
		}

		$roles = self::DEFAULT_ROLES;
		if ( isset( $post['woo_customer_roles'] ) && is_array( $post['woo_customer_roles'] ) ) {
			$roles = array_values( $post['woo_customer_roles'] );
		}

		return new self(
			isset( $post['woo_customer_limit'] ) ? absint( $post['woo_customer_limit'] ) : self::DEFAULT_ROWS,
			! empty( $post['woo_customer_guests'] ),
			$roles,
			self::scalar( $post, 'woo_customer_registered_from' ),
			self::scalar( $post, 'woo_customer_registered_to' ),
			$countries,
			isset( $post['woo_customer_min_orders'] ) ? absint( $post['woo_customer_min_orders'] ) : 0,
			self::scalar( $post, 'woo_customer_min_spent' ),
			$meta,
			! empty( $post['woo_customer_order_dates'] ),
			! empty( $post['woo_customer_merge_guests'] )
		);
	}

	/**
	 * Decodes a stored source_ref. A ref that does not carry this class's
	 * own JSON shape is refused, never guessed at; fields a 3.8.0
	 * descriptor lacks take the defaults that ARE the 3.8.0 query.
	 *
	 * @throws ImportException When the descriptor is missing, garbled, or names a refused meta key.
	 */
	public static function from_json( string $ref ): self {
		$decoded = json_decode( $ref, true );

		if ( ! is_array( $decoded )
			|| ( $decoded['source'] ?? '' ) !== Sources::WOO_CUSTOMER
			|| ! isset( $decoded['limit'] )
			|| ( isset( $decoded['roles'] ) && ! is_array( $decoded['roles'] ) )
			|| ( isset( $decoded['countries'] ) && ! is_array( $decoded['countries'] ) )
			|| ( isset( $decoded['meta_keys'] ) && ! is_array( $decoded['meta_keys'] ) ) ) {
			throw new ImportException(
				esc_html__( 'This table\'s stored customer query could not be read, so it cannot be refreshed. Import the customers again as a new table.', '404ops-data-tables' )
			);
		}

		return new self(
			(int) $decoded['limit'],
			isset( $decoded['guests'] ) && true === $decoded['guests'],
			isset( $decoded['roles'] ) ? array_values( $decoded['roles'] ) : self::DEFAULT_ROLES,
			is_string( $decoded['registered_from'] ?? null ) ? $decoded['registered_from'] : '',
			is_string( $decoded['registered_to'] ?? null ) ? $decoded['registered_to'] : '',
			isset( $decoded['countries'] ) ? array_values( $decoded['countries'] ) : array(),
			(int) ( $decoded['min_orders'] ?? 0 ),
			is_string( $decoded['min_spent'] ?? null ) ? $decoded['min_spent'] : '',
			isset( $decoded['meta_keys'] ) ? array_values( $decoded['meta_keys'] ) : array(),
			isset( $decoded['order_dates'] ) && true === $decoded['order_dates'],
			isset( $decoded['merge_guests'] ) && true === $decoded['merge_guests']
		);
	}

	/**
	 * The canonical JSON for a table's source_ref, tagged with the source
	 * type so a ref from another source shape can never decode into this
	 * class. Every field, always: two descriptors built from the same
	 * choices serialize identically.
	 */
	public function to_json(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The descriptor is the table's own source_ref, exactly per WooOrderQuery precedent: internally encoded, already-validated scalar data.
		return (string) json_encode(
			array(
				'source'          => Sources::WOO_CUSTOMER,
				'limit'           => $this->limit,
				'guests'          => $this->guests,
				'roles'           => $this->roles,
				'registered_from' => $this->registered_from,
				'registered_to'   => $this->registered_to,
				'countries'       => $this->countries,
				'min_orders'      => $this->min_orders,
				'min_spent'       => $this->min_spent,
				'meta_keys'       => $this->meta_keys,
				'order_dates'     => $this->order_dates,
				'merge_guests'    => $this->merge_guests,
			)
		);
	}

	public function limit(): int {
		return $this->limit;
	}

	public function guests(): bool {
		return $this->guests;
	}

	/** Whether every row carries First order / Last order (guests on implies it). */
	public function order_dates(): bool {
		return $this->order_dates || $this->guests;
	}

	/** Whether guest orders by an account's own email count toward that account. */
	public function merge_guests(): bool {
		return $this->merge_guests;
	}

	/** @return array<int,string> */
	public function roles(): array {
		return $this->roles;
	}

	public function registered_from(): string {
		return $this->registered_from;
	}

	public function registered_to(): string {
		return $this->registered_to;
	}

	/** @return array<int,string> */
	public function countries(): array {
		return $this->countries;
	}

	public function min_orders(): int {
		return $this->min_orders;
	}

	/** Canonical decimal string, or '' when off. */
	public function min_spent(): string {
		return $this->min_spent;
	}

	/** @return array<int,string> */
	public function meta_keys(): array {
		return $this->meta_keys;
	}

	/**
	 * Whether any filter must be applied AFTER reading each customer (the
	 * ones WooCommerce's documented API cannot express in the user query):
	 * billing country, order count and total spent all come from
	 * `WC_Customer`, the figures WooCommerce maintains.
	 */
	public function has_post_filters(): bool {
		return array() !== $this->countries || $this->min_orders > 0 || '' !== $this->min_spent;
	}

	/**
	 * Whether one row's billing country, order count and spend pass the
	 * post-filters. Shared by account and guest rows.
	 */
	public function passes( string $country, int $orders, float $spent ): bool {
		if ( array() !== $this->countries && ! in_array( strtoupper( $country ), $this->countries, true ) ) {
			return false;
		}

		if ( $orders < $this->min_orders ) {
			return false;
		}

		return '' === $this->min_spent || $spent >= (float) $this->min_spent;
	}

	/**
	 * A role may be read as customers when it exists and grants none of the
	 * staff capabilities. `administrator` is refused by name as a belt.
	 */
	public static function is_customer_like_role( string $role ): bool {
		if ( 'administrator' === $role || ! function_exists( 'wp_roles' ) ) {
			return false;
		}

		$object = wp_roles()->get_role( $role );
		if ( null === $object ) {
			return false;
		}

		foreach ( self::STAFF_CAPS as $cap ) {
			if ( ! empty( $object->capabilities[ $cap ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The customer-like roles on this site, for the form's picker.
	 *
	 * @return array<string,string> role key => translated display name.
	 */
	public static function customer_like_roles(): array {
		$out = array();
		if ( ! function_exists( 'wp_roles' ) ) {
			return $out;
		}

		foreach ( wp_roles()->get_names() as $role => $name ) {
			if ( self::is_customer_like_role( (string) $role ) ) {
				$out[ (string) $role ] = translate_user_role( (string) $name );
			}
		}

		return $out;
	}

	/**
	 * @param array<int,mixed> $roles
	 * @return array<int,string>
	 */
	private static function sanitize_roles( array $roles ): array {
		$kept = array();

		foreach ( $roles as $role ) {
			if ( ! is_string( $role ) ) {
				continue;
			}

			$role = sanitize_key( $role );
			if ( '' !== $role && ! in_array( $role, $kept, true ) && self::is_customer_like_role( $role ) ) {
				$kept[] = $role;
			}

			if ( count( $kept ) >= self::MAX_ROLES ) {
				break;
			}
		}

		if ( array() === $kept ) {
			$kept = self::DEFAULT_ROLES;
		}

		sort( $kept, SORT_STRING );

		return $kept;
	}

	/**
	 * A real calendar date in `Y-m-d`, or '' (the filter is off). A
	 * malformed date is off, not a guess.
	 */
	private static function sanitize_date( string $value ): string {
		$value = trim( $value );
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts ) ) {
			return '';
		}

		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ? $value : '';
	}

	/**
	 * @param array<int,mixed> $countries
	 * @return array<int,string>
	 */
	private static function sanitize_countries( array $countries ): array {
		$kept = array();

		foreach ( $countries as $country ) {
			if ( ! is_string( $country ) ) {
				continue;
			}

			$code = strtoupper( trim( $country ) );
			if ( 1 === preg_match( '/^[A-Z]{2}$/D', $code ) && ! in_array( $code, $kept, true ) ) {
				$kept[] = $code;
			}

			if ( count( $kept ) >= self::MAX_COUNTRIES ) {
				break;
			}
		}

		sort( $kept, SORT_STRING );

		return $kept;
	}

	/**
	 * A non-negative amount as a canonical two-decimal string; '' when off
	 * (blank, zero, negative or not a number).
	 */
	private static function sanitize_amount( string $value ): string {
		$value = trim( $value );
		if ( '' === $value || ! is_numeric( $value ) ) {
			return '';
		}

		$amount = (float) $value;
		if ( $amount <= 0 || $amount > 1.0e12 ) {
			return '';
		}

		return number_format( $amount, 2, '.', '' );
	}

	/**
	 * Syntax and the always-refused names; the ADMISSION (registered or
	 * allow-listed) is site state and belongs to the service.
	 *
	 * @param array<int,mixed> $keys
	 * @return array<int,string>
	 * @throws ImportException When a key is refused or there are too many.
	 */
	private static function sanitize_meta_keys( array $keys ): array {
		$kept = array();

		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) ) {
				continue;
			}

			$key = trim( $key );
			if ( '' === $key || in_array( $key, $kept, true ) ) {
				continue;
			}

			if ( null !== CustomerMetaPolicy::refusal( $key ) ) {
				throw new ImportException(
					sprintf(
						/* translators: %s: the refused user-meta key, as typed. */
						esc_html__( 'The custom field "%s" cannot be a column: it is named like a secret or is a WordPress/WooCommerce internal. Nothing was imported or changed.', '404ops-data-tables' ),
						esc_html( substr( $key, 0, 64 ) )
					)
				);
			}

			$kept[] = $key;
		}

		if ( count( $kept ) > CustomerMetaPolicy::MAX_KEYS ) {
			throw new ImportException(
				sprintf(
					/* translators: %d: the most custom-field columns one customers table may carry. */
					esc_html__( 'A customers table can carry at most %d custom-field columns. Nothing was imported or changed.', '404ops-data-tables' ),
					(int) CustomerMetaPolicy::MAX_KEYS
				)
			);
		}

		return $kept;
	}

	/**
	 * @param array<string,mixed> $post
	 */
	private static function scalar( array $post, string $field ): string {
		return isset( $post[ $field ] ) && is_scalar( $post[ $field ] ) ? sanitize_text_field( (string) $post[ $field ] ) : '';
	}
}
