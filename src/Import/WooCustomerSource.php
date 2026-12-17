<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view of this site's WooCommerce customers (dt#21, P10's
 * customers half) -- the third WooCommerce adapter, riding the architecture
 * `WooOrderSource` ships, with one honest difference in HOW it reads.
 *
 * READS: WooCommerce has no customer query function. The customers are the
 * users holding the descriptor's customer-like roles (default `customer`),
 * so this source enumerates their ids through core's `get_users()` (roles
 * and the registration range IN the query, id-descending, bounded) and
 * reads each one through WooCommerce's own `WC_Customer` object -- the
 * class the shop itself uses for a customer's name, billing country, order
 * count and lifetime spend. Nothing here queries SQL, reads a `_`-prefixed
 * meta key, or writes to WooCommerce storage; the aggregate columns come
 * from WooCommerce's own maintained figures, never a recount.
 *
 * FILTERS, WHERE THEY RUN: roles and the registration range are
 * `WP_User_Query` arguments (`role__in`, `date_query` on `user_registered`)
 * -- in the query. Billing country, minimum orders and minimum spend are
 * figures only `WC_Customer` answers (no documented query argument
 * expresses them), so they are POST-FILTERS over a bounded scan: at most
 * `ACCOUNT_SCAN_CAP` newest matching accounts are examined, and the first
 * `limit` that pass are rows. A shop with more accounts than the scan cap
 * gets the newest passing ones, and the docs say so.
 *
 * GUESTS (opt-in, since 3.20.0): the most recent `GUEST_ORDER_CAP` PAID
 * guest orders (`wc_get_orders()` with `customer_id => 0`, `type =>
 * shop_order`, WooCommerce's own `wc_get_is_paid_statuses()`), folded into
 * one row per lowercased billing email: name and country from the newest
 * order, order count and total over the scanned orders, first/last order
 * date. A billing email that belongs to any account on the site is NOT a
 * guest row (that person has an account; their account row, if the query
 * reads it, is theirs). A guest whose orders straddle the cap is counted
 * over the scanned ones only -- `snapshot()` reports `guest_capped` so the
 * service can say so. Guest rows are labelled "Guest" in the Account
 * column and carry no customer id or registration date.
 *
 * ORDER DATES FOR ACCOUNTS (dt#29): WooCommerce keeps no first-order date
 * for an account, but its documented order query can PROVE one: per account
 * row, `wc_get_orders()` with that `customer_id`, the paid statuses,
 * `orderby => date`, `limit => 1`, once ascending (first) and once
 * descending (last). Exact, indexed, two queries per account row -- bounded
 * by the row limit -- and only when the descriptor has the date columns.
 *
 * MERGING GUESTS INTO ACCOUNTS (dt#29, opt-in): the guest scan's buckets
 * whose email equals an account row's login email (`WC_Customer::get_email()`,
 * the user's `user_email`, lowercased) are folded into that row: its orders
 * and total spent become WooCommerce's own figures PLUS the merged paid guest
 * orders, its order dates span both, and "Guest orders merged" counts what
 * was added. Post-filters judge the merged figures. Only the account's login
 * email matches -- never a billing email typed at some checkout, which anyone
 * can type -- and the scan is the same capped guest scan.
 *
 * CUSTOMERS ARE PERSONAL DATA, AND THE GATE SAYS SO: `is_available()` is
 * the section gate and `WooCustomerSourceService::may_read()` demands
 * `manage_woocommerce` on EVERY read. No password hash, address line,
 * phone or payment token is a column, and a user-meta column can only be a
 * key `CustomerMetaPolicy` admits.
 *
 * SNAPSHOTS, NOT A LIVE PIPE (the shared semantics): the table holds the
 * customers as they were at import or last refresh.
 *
 * COLUMNS, a pure function of the descriptor (rows are replaced
 * positionally on refresh): the fixed seven (id, name, email, country,
 * orders, total spent, registered); with guests on, Account / First order /
 * Last order; then one column per admitted meta key, typed by sampling.
 *
 * @since 3.8.0
 */
final class WooCustomerSource {

	/** Bound on one query -- the reader's independent belt to the descriptor's braces. */
	public const MAX_ROWS = WooCustomerQuery::MAX_ROWS;

	/** The most accounts one post-filtered read examines. */
	public const ACCOUNT_SCAN_CAP = 5000;

	/** The most recent paid guest orders one read folds into guest rows (the documented guest cap). */
	public const GUEST_ORDER_CAP = 2000;

	/** @var bool Whether the last guest scan filled its cap (older guest orders unseen). */
	private bool $guest_capped = false;

	/**
	 * Whether WooCommerce is present and answering, through the class this
	 * source actually calls.
	 */
	public function is_available(): bool {
		return class_exists( 'WooCommerce' ) && class_exists( 'WC_Customer' );
	}

	/**
	 * Whether guest rows can be read: the order query is the guest source.
	 */
	public function guests_available(): bool {
		return $this->is_available() && function_exists( 'wc_get_orders' );
	}

	/**
	 * Runs the descriptor's query and returns the complete bounded snapshot
	 * with its typed column set. Empty (an honest nothing the service
	 * refuses to import) when WooCommerce is not active.
	 *
	 * @return array{columns:ColumnSet,rows:array<int,array<int,string>>,guest_capped:bool}
	 */
	public function snapshot( WooCustomerQuery $query ): array {
		$this->guest_capped = false;

		if ( ! $this->is_available() ) {
			return array(
				'columns'      => $this->build_columns( $query, array() ),
				'rows'         => array(),
				'guest_capped' => false,
			);
		}

		// One guest scan serves both guest rows and the merge.
		$buckets = ( $query->guests() || $query->merge_guests() ) && $this->guests_available() ? $this->guest_buckets() : array();

		$rows = $this->account_rows( $query, $query->merge_guests() ? $buckets : array() );

		if ( $query->guests() && $this->guests_available() ) {
			$rows = array_merge( $rows, $this->guest_rows( $query, $buckets ) );
		}

		return array(
			'columns'      => $this->build_columns( $query, $rows ),
			'rows'         => $rows,
			'guest_capped' => $this->guest_capped,
		);
	}

	/**
	 * The enumeration. Newest user id first: the id is the users table's
	 * own monotonic clock, so a refresh's positional replacement is only as
	 * honest as the query's stability.
	 *
	 * @return array<int,int>
	 */
	private function customer_ids( WooCustomerQuery $query ): array {
		$args = array(
			'role__in' => $query->roles(),
			'fields'   => 'ID',
			'orderby'  => 'ID',
			'order'    => 'DESC',
			'number'   => $query->has_post_filters() ? self::ACCOUNT_SCAN_CAP : min( self::MAX_ROWS, $query->limit() ),
		);

		$range = array( 'inclusive' => true );
		if ( '' !== $query->registered_from() ) {
			$range['after'] = self::date_parts( $query->registered_from() );
		}
		if ( '' !== $query->registered_to() ) {
			$range['before'] = self::date_parts( $query->registered_to() );
		}
		if ( count( $range ) > 1 ) {
			$args['date_query'] = array( $range );
		}

		return array_map( 'intval', get_users( $args ) );
	}

	/**
	 * @return array{year:int,month:int,day:int}
	 */
	private static function date_parts( string $ymd ): array {
		$parts = array_map( 'intval', explode( '-', $ymd ) );

		return array(
			'year'  => $parts[0],
			'month' => $parts[1] ?? 1,
			'day'   => $parts[2] ?? 1,
		);
	}

	/**
	 * The typed column set, in `column_plan()` order. Meta columns are
	 * typed by sampling the snapshot's own values (`meta_type()`).
	 *
	 * @param array<int,array<int,string>> $rows
	 */
	private function build_columns( WooCustomerQuery $query, array $rows ): ColumnSet {
		$columns = array();
		$seq     = 1;

		foreach ( $this->column_plan( $query ) as $index => $field ) {
			$type = (string) $field['type'];

			if ( 'meta' === $field['kind'] ) {
				$type = self::meta_type( array_column( $rows, $index ) );
			}

			$columns[] = new ColumnDef( 'c' . $seq, (string) $field['label'], $type );
			++$seq;
		}

		return new ColumnSet( $columns );
	}

	/**
	 * The column plan for one descriptor, in the exact order rows are
	 * generated. Public so the service can learn the plan's width without a
	 * second copy.
	 *
	 * Kinds: 'const' and 'getter' read a WC_Customer method as a string;
	 * 'date' reads a WC_DateTime and formats `Y-m-d` in the site's zone;
	 * 'account' exists only with guests on, 'first_order' / 'last_order'
	 * with guests or order dates on, 'merged' with the guest merge on;
	 * 'meta' reads one admitted user-meta key (its `getter` is the key).
	 *
	 * @return array<int,array{kind:string,getter:string,label:string,type:string}>
	 */
	public function column_plan( WooCustomerQuery $query ): array {
		$plan = array(
			array(
				'kind'   => 'const',
				'getter' => 'get_id',
				'label'  => __( 'Customer', '404ops-data-tables' ),
				'type'   => ColumnType::NUMBER,
			),
			array(
				'kind'   => 'name',
				'getter' => 'get_first_name',
				'label'  => __( 'Name', '404ops-data-tables' ),
				'type'   => ColumnType::TEXT,
			),
			array(
				'kind'   => 'getter',
				'getter' => 'get_email',
				'label'  => __( 'Email', '404ops-data-tables' ),
				'type'   => ColumnType::EMAIL,
			),
			array(
				'kind'   => 'getter',
				'getter' => 'get_billing_country',
				'label'  => __( 'Country', '404ops-data-tables' ),
				'type'   => ColumnType::TEXT,
			),
			array(
				'kind'   => 'const',
				'getter' => 'get_order_count',
				'label'  => __( 'Orders', '404ops-data-tables' ),
				'type'   => ColumnType::NUMBER,
			),
			array(
				'kind'   => 'getter',
				'getter' => 'get_total_spent',
				'label'  => __( 'Total spent', '404ops-data-tables' ),
				'type'   => ColumnType::TEXT,
			),
			array(
				'kind'   => 'date',
				'getter' => 'get_date_created',
				'label'  => __( 'Registered', '404ops-data-tables' ),
				'type'   => ColumnType::DATE,
			),
		);

		if ( $query->guests() ) {
			$plan[] = array(
				'kind'   => 'account',
				'getter' => '',
				'label'  => __( 'Account', '404ops-data-tables' ),
				'type'   => ColumnType::TEXT,
			);
		}

		if ( $query->order_dates() ) {
			$plan[] = array(
				'kind'   => 'first_order',
				'getter' => '',
				'label'  => __( 'First order', '404ops-data-tables' ),
				'type'   => ColumnType::DATE,
			);
			$plan[] = array(
				'kind'   => 'last_order',
				'getter' => '',
				'label'  => __( 'Last order', '404ops-data-tables' ),
				'type'   => ColumnType::DATE,
			);
		}

		if ( $query->merge_guests() ) {
			$plan[] = array(
				'kind'   => 'merged',
				'getter' => '',
				'label'  => __( 'Guest orders merged', '404ops-data-tables' ),
				'type'   => ColumnType::NUMBER,
			);
		}

		foreach ( $query->meta_keys() as $key ) {
			$plan[] = array(
				'kind'   => 'meta',
				'getter' => $key,
				'label'  => $key,
				'type'   => ColumnType::TEXT,
			);
		}

		return $plan;
	}

	/**
	 * Account rows: enumerate, read each through WC_Customer, fold in its
	 * merged guest orders, post-filter, stop at the limit. A user WooCommerce
	 * refuses to load as a customer (its constructor throws) is skipped,
	 * never turned into a corrupt row.
	 *
	 * @param array<string,array{name:string,country:string,orders:int,spent:float,first:string,last:string}> $buckets Guest buckets to merge, by lowercased email ('' = no merge).
	 * @return array<int,array<int,string>>
	 */
	private function account_rows( WooCustomerQuery $query, array $buckets ): array {
		$rows     = array();
		$plan     = $this->column_plan( $query );
		$limit    = min( self::MAX_ROWS, $query->limit() );
		$decimals = function_exists( 'wc_get_price_decimals' ) ? max( 0, (int) wc_get_price_decimals() ) : 2;

		foreach ( $this->customer_ids( $query ) as $id ) {
			if ( count( $rows ) >= $limit ) {
				break;
			}

			$customer = $this->load( $id );
			if ( null === $customer ) {
				continue;
			}

			$email  = strtolower( $this->text( $customer, 'get_email' ) );
			$merged = '' !== $email && isset( $buckets[ $email ] ) ? $buckets[ $email ] : null;
			$orders = (int) $this->text( $customer, 'get_order_count' ) + ( null !== $merged ? $merged['orders'] : 0 );
			$spent  = (float) $this->text( $customer, 'get_total_spent' ) + ( null !== $merged ? $merged['spent'] : 0.0 );

			if ( $query->has_post_filters() && ! $query->passes( $this->text( $customer, 'get_billing_country' ), $orders, $spent ) ) {
				continue;
			}

			$dates = $query->order_dates() ? $this->account_order_dates( $id, $merged ) : array(
				'first' => '',
				'last'  => '',
			);

			$row = array();
			foreach ( $plan as $field ) {
				$row[] = $this->account_value( $customer, $id, $field, $merged, $orders, $spent, $decimals, $dates );
			}
			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * One account cell: the merge-aware figures where a merge happened,
	 * WooCommerce's own maintained ones otherwise (an unmerged row is
	 * byte-identical to the pre-merge plan's).
	 *
	 * @param array{kind:string,getter:string,label:string,type:string}                               $field
	 * @param array{name:string,country:string,orders:int,spent:float,first:string,last:string}|null $merged
	 * @param array{first:string,last:string}                                                        $dates
	 */
	private function account_value( object $customer, int $id, array $field, ?array $merged, int $orders, float $spent, int $decimals, array $dates ): string {
		switch ( $field['kind'] ) {
			case 'first_order':
				return $dates['first'];
			case 'last_order':
				return $dates['last'];
			case 'merged':
				return (string) ( null !== $merged ? $merged['orders'] : 0 );
		}

		if ( null !== $merged && 'get_order_count' === $field['getter'] ) {
			return (string) $orders;
		}
		if ( null !== $merged && 'get_total_spent' === $field['getter'] ) {
			return number_format( $spent, $decimals, '.', '' );
		}

		return $this->field_value( $customer, $id, $field['kind'], (string) $field['getter'] );
	}

	/**
	 * An account's first and last PAID order dates, proven by WooCommerce's
	 * own order query (see the class docblock), widened by any merged guest
	 * orders. '' when the account has none, or the order query is absent.
	 *
	 * @param array{name:string,country:string,orders:int,spent:float,first:string,last:string}|null $merged
	 * @return array{first:string,last:string}
	 */
	private function account_order_dates( int $id, ?array $merged ): array {
		$first = '';
		$last  = '';

		if ( function_exists( 'wc_get_orders' ) && $id > 0 ) {
			foreach ( array( 'ASC', 'DESC' ) as $direction ) {
				$found = wc_get_orders(
					array(
						'type'        => 'shop_order',
						'status'      => $this->paid_statuses(),
						'customer_id' => $id,
						'limit'       => 1,
						'orderby'     => 'date',
						'order'       => $direction,
						'return'      => 'objects',
					)
				);
				$order = is_array( $found ) ? reset( $found ) : false;
				$date  = is_object( $order ) ? $this->date_value( $this->call( $order, 'get_date_created' ) ) : '';

				if ( 'ASC' === $direction ) {
					$first = $date;
				} else {
					$last = $date;
				}
			}
		}

		if ( null !== $merged ) {
			if ( '' !== $merged['first'] && ( '' === $first || $merged['first'] < $first ) ) {
				$first = $merged['first'];
			}
			if ( '' !== $merged['last'] && $merged['last'] > $last ) {
				$last = $merged['last'];
			}
		}

		return array(
			'first' => $first,
			'last'  => $last,
		);
	}

	/**
	 * WooCommerce's paid statuses in the order query's registered `wc-`
	 * form. WooCommerce answers the unprefixed words; a prefix strip, never
	 * ltrim(): ltrim's character list would eat the "c" of "completed".
	 *
	 * @return array<int,string>
	 */
	private function paid_statuses(): array {
		$paid     = function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' );
		$statuses = array();
		foreach ( $paid as $status ) {
			$status     = (string) $status;
			$statuses[] = 'wc-' . ( 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status );
		}

		return $statuses;
	}

	/**
	 * The guest scan: the most recent paid guest orders, folded by
	 * lowercased billing email (name and country from the newest order,
	 * order count and total over the scanned ones, first/last order date).
	 * Sets `guest_capped` when the scan filled its cap.
	 *
	 * @return array<string,array{name:string,country:string,orders:int,spent:float,first:string,last:string}>
	 */
	private function guest_buckets(): array {
		// @phpstan-ignore-next-line function.notFound
		$orders = wc_get_orders(
			array(
				'type'        => 'shop_order',
				'status'      => $this->paid_statuses(),
				'customer_id' => 0,
				'limit'       => self::GUEST_ORDER_CAP,
				'orderby'     => 'id',
				'order'       => 'DESC',
				'return'      => 'objects',
			)
		);
		$orders = is_array( $orders ) ? array_values( $orders ) : array();

		$this->guest_capped = count( $orders ) >= self::GUEST_ORDER_CAP;

		$buckets = array();
		foreach ( $orders as $order ) {
			if ( ! is_object( $order ) ) {
				continue;
			}

			// The belt to the query's braces: an order with an account is
			// never a guest, whatever the store answered.
			if ( 0 !== (int) $this->call( $order, 'get_customer_id' ) ) {
				continue;
			}

			$email = strtolower( $this->text( $order, 'get_billing_email' ) );
			if ( '' === $email || ! is_email( $email ) ) {
				continue;
			}

			$date = $this->date_value( $this->call( $order, 'get_date_created' ) );

			if ( ! isset( $buckets[ $email ] ) ) {
				// Orders arrive newest first: the first one seen names the
				// guest and dates the last order.
				$buckets[ $email ] = array(
					'name'    => trim( $this->text( $order, 'get_billing_first_name' ) . ' ' . $this->text( $order, 'get_billing_last_name' ) ),
					'country' => strtoupper( $this->text( $order, 'get_billing_country' ) ),
					'orders'  => 0,
					'spent'   => 0.0,
					'first'   => $date,
					'last'    => $date,
				);
			}

			++$buckets[ $email ]['orders'];
			$buckets[ $email ]['spent'] += (float) $this->text( $order, 'get_total' );
			if ( '' !== $date ) {
				$buckets[ $email ]['first'] = $date;
			}
		}

		return $buckets;
	}

	/**
	 * Guest rows from the scan's buckets.
	 *
	 * @param array<string,array{name:string,country:string,orders:int,spent:float,first:string,last:string}> $buckets
	 * @return array<int,array<int,string>>
	 */
	private function guest_rows( WooCustomerQuery $query, array $buckets ): array {
		$plan     = $this->column_plan( $query );
		$decimals = function_exists( 'wc_get_price_decimals' ) ? max( 0, (int) wc_get_price_decimals() ) : 2;
		$limit    = min( self::MAX_ROWS, $query->limit() );
		$rows     = array();

		foreach ( $buckets as $email => $bucket ) {
			if ( count( $rows ) >= $limit ) {
				break;
			}

			if ( ! $query->passes( $bucket['country'], $bucket['orders'], $bucket['spent'] ) ) {
				continue;
			}

			// A guest email that belongs to an account is that account's
			// person, not a guest.
			if ( false !== email_exists( (string) $email ) ) {
				continue;
			}

			$row = array();
			foreach ( $plan as $field ) {
				$row[] = $this->guest_value( $field, (string) $email, $bucket, $decimals );
			}
			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * One guest cell. The customer id, the registered date and every meta
	 * column are '' -- a guest has no account to carry them.
	 *
	 * @param array{kind:string,getter:string,label:string,type:string}                          $field
	 * @param array{name:string,country:string,orders:int,spent:float,first:string,last:string} $bucket
	 */
	private function guest_value( array $field, string $email, array $bucket, int $decimals ): string {
		switch ( $field['kind'] ) {
			case 'name':
				return $bucket['name'];
			case 'account':
				return __( 'Guest', '404ops-data-tables' );
			case 'first_order':
				return $bucket['first'];
			case 'last_order':
				return $bucket['last'];
			case 'meta':
			case 'date':
			case 'merged':
				return '';
		}

		switch ( $field['getter'] ) {
			case 'get_email':
				return $email;
			case 'get_billing_country':
				return $bucket['country'];
			case 'get_order_count':
				return (string) $bucket['orders'];
			case 'get_total_spent':
				return number_format( $bucket['spent'], $decimals, '.', '' );
		}

		return '';
	}

	/**
	 * @return object|null A WC_Customer on a real install.
	 */
	private function load( int $id ): ?object {
		try {
			// @phpstan-ignore-next-line class.notFound
			$customer = new \WC_Customer( $id );
		} catch ( \Exception $e ) {
			return null;
		}

		return $customer;
	}

	private function field_value( object $customer, int $id, string $kind, string $getter ): string {
		switch ( $kind ) {
			case 'name':
				return trim( $this->text( $customer, 'get_first_name' ) . ' ' . $this->text( $customer, 'get_last_name' ) );
			case 'date':
				return $this->date_value( $this->call( $customer, $getter ) );
			case 'account':
				return __( 'Customer', '404ops-data-tables' );
			case 'meta':
				return $this->meta_value( $id, $getter );
			default:
				return $this->text( $customer, $getter );
		}
	}

	/**
	 * One admitted user-meta value: scalars verbatim, a flat list of
	 * scalars (an ACF checkbox) joined with ", ", anything else '' -- never
	 * a PHP serialization in a cell.
	 */
	private function meta_value( int $id, string $key ): string {
		$value = get_user_meta( $id, $key, true );

		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $item ) {
				if ( ! is_scalar( $item ) ) {
					return '';
				}
				$parts[] = trim( (string) $item );
			}

			return implode( ', ', $parts );
		}

		return $this->stringify( $value );
	}

	/**
	 * The sampler's verdict for one meta column: NUMBER, EMAIL, URL or DATE
	 * only when EVERY non-empty sampled value individually earns that type
	 * from `TypeDetector` (a date only in unambiguous ISO `Y-m-d`); TEXT
	 * otherwise. A custom field's content is imported verbatim, so its type
	 * must never rest on a 90%-confident guess.
	 *
	 * @param array<int,string> $values
	 */
	private static function meta_type( array $values ): string {
		$values = array_values(
			array_filter(
				array_map( 'trim', array_slice( $values, 0, TypeDetector::SAMPLE_ROWS ) ),
				static function ( string $value ): bool {
					return '' !== $value;
				}
			)
		);

		if ( array() === $values ) {
			return ColumnType::TEXT;
		}

		$type = TypeDetector::detect( $values )['type'];
		if ( ! in_array( $type, array( ColumnType::NUMBER, ColumnType::EMAIL, ColumnType::URL, ColumnType::DATE ), true ) ) {
			return ColumnType::TEXT;
		}

		foreach ( $values as $value ) {
			if ( ColumnType::NUMBER === $type && ! is_numeric( $value ) ) {
				return ColumnType::TEXT;
			}
			if ( ColumnType::DATE === $type && 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value ) ) {
				return ColumnType::TEXT;
			}
			if ( TypeDetector::detect( array( $value ) )['type'] !== $type ) {
				return ColumnType::TEXT;
			}
		}

		return $type;
	}

	private function text( object $subject, string $getter ): string {
		return $this->stringify( $this->call( $subject, $getter ) );
	}

	/**
	 * The guarded call: method_exists() is the runtime proof against a
	 * WooCommerce build that lacks a getter; a missing one is null.
	 *
	 * @return mixed
	 */
	private function call( object $subject, string $getter ) {
		return method_exists( $subject, $getter ) ? $subject->{$getter}() : null;
	}

	/**
	 * @param mixed $value WC_DateTime on a real install; anything else degrades to ''.
	 */
	private function date_value( $value ): string {
		if ( is_object( $value ) && method_exists( $value, 'date_i18n' ) ) {
			$formatted = $value->date_i18n( 'Y-m-d' );

			return is_string( $formatted ) ? $formatted : '';
		}

		return '';
	}

	/**
	 * Scalars verbatim (trimmed), everything else '' -- never a PHP
	 * serialization of an array or object into a cell.
	 *
	 * @param mixed $value
	 */
	private function stringify( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}
