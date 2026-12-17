<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * WHAT THE QUERY BUILDER MAY READ -- the allow-list and the column
 * classifier, as one pure object (dt#19 P03, visual query builder slice).
 *
 * TABLES. A table is readable when it is THIS site's: its name starts with
 * the site's table prefix, or it is the site's user table pair
 * (`$wpdb->users` / `$wpdb->usermeta`, which multisite keeps under the base
 * prefix), or a site owner named it explicitly through the
 * `ops404_data_tables_query_builder_tables` filter. The catalog is read from
 * `information_schema` for `DATABASE()` only (`Catalog::load()`), so nothing
 * outside the site's own database is ever listed, allowed or not. Refused
 * even when the prefix matches, each for a named reason:
 *
 *  - `plugin_store`: this plugin's own storage (`{prefix}ops404_dt_*`). Those
 *    tables hold hidden rows, private-API rows and managed views; reading
 *    them raw would bypass every privacy rule the rest of the plugin keeps.
 *  - `options`: `{prefix}options` (and multisite's `sitemeta`) hold API keys,
 *    salts and other plugins' credentials under ordinary column names -- no
 *    column-name rule can find them, so the table is out.
 *  - `secret_table`: a table NAMED like a secret store (sessions, tokens,
 *    API keys, passwords, secrets), e.g. `woocommerce_sessions`,
 *    `woocommerce_api_keys`.
 *  - `network` / `other_site`: on multisite, the network tables and every
 *    OTHER site's tables (`{base}{n}_*`), which the main site's prefix would
 *    otherwise match.
 *  - `identifier`: a name that is not plain `[A-Za-z0-9_]{1,64}` is never
 *    listed or quoted -- fail closed on exotic names, even real ones.
 *
 * COLUMNS. Each column is `secret`, `personal` or `plain`, by NAME (the only
 * signal a schema gives) plus one structural rule:
 *
 *  - SECRET columns are refused everywhere -- selected, joined on, filtered
 *    or sorted: `user_pass`, `user_activation_key`, `post_password`, anything
 *    named like a password, token, secret, salt, nonce, session, credential
 *    or key. The builder lists them locked so the admin sees why.
 *  - PERSONAL columns (emails, IPs, phone, address, names, user agents, the
 *    `usermeta.meta_value` blob) may be selected, but are flagged in the UI,
 *    imported HIDDEN, and keep the table dark on every visitor surface while
 *    one is visible (QueryGuard).
 *
 * META ROWS. A table with a `meta_key` column (postmeta, usermeta,
 * commentmeta, termmeta, Woo's order item meta...) carries a FORCED row
 * exclusion the compiler adds to every query that reads it: keys named like a
 * secret (`session_tokens`, `_application_passwords`, ...) never match, and
 * outside usermeta keys named like personal data (`_billing_email`,
 * `_customer_ip_address`, ...) never match either -- usermeta instead flags
 * its whole value column personal. A key that stores a secret under an
 * innocent name cannot be found by any rule; that is a named limit
 * (docs/query-builder.md), not a promise.
 *
 * ESCALATION ONLY. `$escalate` (the `ops404_data_tables_query_builder_column_class`
 * filter at the WordPress edge) may mark a column MORE sensitive, never less:
 * a filter answering `plain` for `user_pass` is ignored.
 *
 * Pure PHP -- unit-tested with no WordPress loaded.
 *
 * @since 3.19.0
 */
final class SchemaPolicy {

	public const CLASS_PLAIN    = 'plain';
	public const CLASS_PERSONAL = 'personal';
	public const CLASS_SECRET   = 'secret';

	/** The ONLY identifier shape the builder lists, validates or quotes. */
	private const IDENTIFIER = '/^[A-Za-z0-9_]{1,64}$/D';

	private const SECRET_COLUMN = '/(pass|pwd|secret|token|salt|nonce|session|credential|private_?key|api_?key|activation_key|consumer_key|order_key|auth_?key|hash)/';

	private const PERSONAL_COLUMN = '/(e_?mail|(^|_)ip($|_)|ip_?address|phone|mobile|(^|_)address|postcode|post_code|zip_?code|(^|_)zip($|_)|first_?name|last_?name|full_?name|user_login|user_url|author_url|comment_author|agent|birth|username|(^|_)city($|_)|billing|shipping)/';

	private const SECRET_TABLE = '/(session|token|secret|api_?key|password)/';

	/** Multisite's network tables, under the BASE prefix. users/usermeta are handled separately. */
	private const NETWORK_TABLES = array( 'blogs', 'blogmeta', 'site', 'sitemeta', 'signups', 'registration_log', 'blog_versions' );

	/**
	 * `meta_key` LIKE patterns that are refused in every meta table. `_` is a
	 * LIKE wildcard, which only makes a pattern match MORE keys -- the safe
	 * direction.
	 */
	private const SECRET_META_KEYS = array( '%pass%', '%pwd%', '%secret%', '%token%', '%salt%', '%nonce%', '%session%', '%credential%', '%private%key%', '%api%key%', '%activation%key%', '%auth%key%', '%hash%' );

	/** `meta_key` LIKE patterns refused outside usermeta (whose value column is personal instead). */
	private const PERSONAL_META_KEYS = array( '%mail%', '%phone%', '%address%', '%billing%', '%shipping%', '%first%name%', '%last%name%', '%agent%', '%birth%', '%postcode%', '%\\_ip%' );

	private string $prefix;
	private string $base_prefix;
	private bool $multisite;
	private string $users_table;
	private string $usermeta_table;

	/** @var array<string,true> */
	private array $explicit;

	/** @var callable(string,string,string):string|null */
	private $escalate;

	/**
	 * @param array<mixed>                          $explicit Tables a site owner allowed by name (same database only); non-strings are ignored.
	 * @param callable(string,string,string):string $escalate (class, table, column) => class; may only raise sensitivity.
	 */
	public function __construct( string $prefix, string $base_prefix, bool $multisite, string $users_table, string $usermeta_table, array $explicit = array(), ?callable $escalate = null ) {
		$this->prefix         = $prefix;
		$this->base_prefix    = '' === $base_prefix ? $prefix : $base_prefix;
		$this->multisite      = $multisite;
		$this->users_table    = $users_table;
		$this->usermeta_table = $usermeta_table;
		$this->explicit       = array();
		foreach ( $explicit as $name ) {
			if ( is_string( $name ) && self::is_identifier( $name ) ) {
				$this->explicit[ $name ] = true;
			}
		}
		$this->escalate = $escalate;
	}

	public static function is_identifier( string $name ): bool {
		return 1 === preg_match( self::IDENTIFIER, $name );
	}

	/**
	 * The one quoting function. Callers pass ONLY names that already passed
	 * `is_identifier()` AND were found in the live catalog; the backtick
	 * doubling is the second layer, never the only one.
	 */
	public static function quote( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	public function prefix(): string {
		return $this->prefix;
	}

	/**
	 * Why a table may not be read, or null when it may.
	 *
	 * @return string|null One of: identifier, plugin_store, options, secret_table, network, other_site, foreign.
	 */
	public function table_refusal( string $table ): ?string {
		if ( ! self::is_identifier( $table ) ) {
			return 'identifier';
		}

		$lower = strtolower( $table );
		foreach ( array_unique( array( $this->prefix, $this->base_prefix ) ) as $prefix ) {
			if ( str_starts_with( $lower, strtolower( $prefix ) . 'ops404_dt_' ) ) {
				return 'plugin_store';
			}
		}
		if ( strtolower( $this->prefix . 'options' ) === $lower || strtolower( $this->base_prefix . 'options' ) === $lower || strtolower( $this->base_prefix . 'sitemeta' ) === $lower ) {
			return 'options';
		}

		$bare = $this->unprefixed( $table );
		if ( 1 === preg_match( self::SECRET_TABLE, strtolower( $bare ) ) ) {
			return 'secret_table';
		}

		if ( $this->multisite ) {
			foreach ( self::NETWORK_TABLES as $network ) {
				if ( strtolower( $this->base_prefix . $network ) === $lower ) {
					return 'network';
				}
			}
			$own = str_starts_with( $lower, strtolower( $this->prefix ) ) && $this->prefix !== $this->base_prefix;
			if ( ! $own && 1 === preg_match( '/^' . preg_quote( strtolower( $this->base_prefix ), '/' ) . '[0-9]+_/', $lower ) ) {
				return 'other_site';
			}
		}

		if ( $table === $this->users_table || $table === $this->usermeta_table ) {
			return null;
		}
		if ( str_starts_with( $table, $this->prefix ) ) {
			return null;
		}
		if ( isset( $this->explicit[ $table ] ) ) {
			return null;
		}

		return 'foreign';
	}

	/**
	 * `secret`, `personal` or `plain` for one column of one table.
	 */
	public function column_class( string $table, string $column ): string {
		$name  = strtolower( $column );
		$class = self::CLASS_PLAIN;

		if ( ! self::is_identifier( $column ) || 1 === preg_match( self::SECRET_COLUMN, $name ) ) {
			$class = self::CLASS_SECRET;
		} elseif ( 1 === preg_match( self::PERSONAL_COLUMN, $name ) || ( $table === $this->usermeta_table && 'meta_value' === $name ) ) {
			$class = self::CLASS_PERSONAL;
		}

		if ( null !== $this->escalate && self::CLASS_SECRET !== $class ) {
			$asked = ( $this->escalate )( $class, $table, $column );
			if ( self::rank( $asked ) > self::rank( $class ) ) {
				$class = $asked;
			}
		}

		return $class;
	}

	/**
	 * The LIKE patterns a table's `meta_key` must NOT match, or an empty list
	 * when the table has no meta_key column (the caller says which).
	 *
	 * @return list<string>
	 */
	public function meta_key_exclusions( string $table ): array {
		if ( $table === $this->usermeta_table ) {
			return self::SECRET_META_KEYS;
		}

		return array_merge( self::SECRET_META_KEYS, self::PERSONAL_META_KEYS );
	}

	/**
	 * The table name without the site prefix, for labels.
	 */
	public function unprefixed( string $table ): string {
		foreach ( array( $this->prefix, $this->base_prefix ) as $prefix ) {
			if ( '' !== $prefix && str_starts_with( $table, $prefix ) && strlen( $table ) > strlen( $prefix ) ) {
				return substr( $table, strlen( $prefix ) );
			}
		}

		return $table;
	}

	private static function rank( string $sensitivity ): int {
		if ( self::CLASS_SECRET === $sensitivity ) {
			return 2;
		}

		return self::CLASS_PERSONAL === $sensitivity ? 1 : 0;
	}
}
