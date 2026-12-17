<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Edit;

use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * THE authorization model for public-safe row writing (dt#5 foundation).
 *
 * Every column of a table falls into exactly one of four CLASSES for the
 * public write surface, and the class decides everything -- no route-level
 * column logic exists anywhere else:
 *
 *  1. SERVER-ASSIGNED -- row id, table/batch/row_index, the row's
 *     `edit_revision`, and `updated_at`. Never read from a payload; assigned
 *     by the write path itself.
 *  2. OWNERSHIP -- the column named by the `edit_own_column` setting, when
 *     one is configured. EXCLUDED FROM EVERY PUBLIC WRITE PAYLOAD, exactly
 *     like class 1: trusted ownership NEVER derives from a visitor-editable
 *     cell. The only writer is the create path, which stamps the ACTOR'S
 *     VERIFIED IDENTITY into it (a user id for cookie-authenticated actors,
 *     the verified email otherwise). An editor's create leaves it empty --
 *     reassigning ownership is an admin-grid operation, not a public one.
 *  3. WRITABLE -- keys in `edit_columns` that the table really has, minus
 *     the ownership column. The whitelist a create/update payload may name.
 *  4. EVERYTHING ELSE -- readable (per column visibility) but never
 *     writable through this surface.
 *
 * ACTORS resolve in one place, `visitor_identity()`, and every answer the
 * policy gives is a function of (table, row, identity):
 *
 *  - ANONYMOUS (no identity at all) is refused everywhere. Front-end
 *    editing never accepts an anonymous request, not even a rejected one.
 *  - EDITORS are logged-in users who pass the three checks the plan pins
 *    for this feature: the table's `edit_enabled` is on, the user's roles
 *    intersect the table's `edit_roles`, and the user holds the capability
 *    named by the `ops404_data_tables_frontend_edit_capability` filter
 *    (default 'read'). Editors may create, update and delete ANY row.
 *  - OWN-ROW ACTORS hold a verified identity (a cookie-authenticated user
 *    id, or an email a verifier has already vouched for) that EQUALS the
 *    row's ownership cell. They may update and delete the rows they own
 *    and create new rows -- which are stamped with their identity, so
 *    "the rows they own" is a set that grows only through their own
 *    writes or an editor's. A table with NO ownership column has no
 *    own-row actors: its editor roles are the only writers, which is
 *    what the Display tab's "None" option promises.
 *
 * The verified-email seam: the free plugin never registers a listener for
 * `ops404_data_tables_verified_email`; it answers the email address already
 * verified FOR THIS REQUEST, or ''. This is the same seam shape
 * `ops404_data_tables_render_mode` uses for server mode -- the licensed
 * add-on (or a later slice) is the one who can vouch. The MATCHING rules
 * here are complete and tested regardless: user ids compare as trimmed
 * decimal strings, emails compare case-insensitively.
 *
 * `edit_enabled` defaults OFF and gates the whole surface: a table that has
 * never been configured for editing refuses every write before a single
 * request parameter is parsed (see Frontend\EditController's boundary).
 *
 * @since 1.10.0
 */
final class EditPolicy {

	/**
	 * The capability filter the plan documents as this feature's one
	 * capability exception. Default 'read': a logged-in member of an
	 * allowed role.
	 */
	public const CAP_FILTER = 'ops404_data_tables_frontend_edit_capability';

	/** Per-table setting key naming the ownership column ('' = none). */
	public const OWN_COLUMN_SETTING = 'edit_own_column';

	/**
	 * The verified-email seam. The free plugin registers no listener; a
	 * verifier that has confirmed an address for the current request
	 * answers it here (see visitor_identity()'s docblock).
	 */
	public const VERIFIED_EMAIL_FILTER = 'ops404_data_tables_verified_email';

	/** A public payload cell value may never exceed this length. */
	public const MAX_CELL_CHARS = 8192;

	/** A public payload may never name more cells than this. */
	public const MAX_CELLS = 64;

	/** Verified emails are bounded like every other public string here. */
	public const MAX_EMAIL_CHARS = 191;

	/**
	 * Whether this table's public write surface exists AT ALL. Everything
	 * else in this class presumes a true answer; the controller enforces
	 * this FIRST, before parsing any parameter.
	 */
	public static function enabled( TableDef $table ): bool {
		// STRICT identity, not a truthiness cast: settings cross the wire as
		// JSON, and anything that is not JSON `true` (1, 'on', '1') must not
		// flip a default-OFF surface on.
		return true === $table->setting( 'edit_enabled' );
	}

	/**
	 * The WRITABLE columns (class 3 above): `edit_columns` intersected with
	 * the table's real keys, minus the ownership column. A stale key left
	 * over from a deleted column can never be writable -- the same rule the
	 * plan pins for the editable-column allowlist.
	 *
	 * @return array<string,ColumnDef> Writable columns keyed by column key.
	 */
	public static function writable_columns( TableDef $table ): array {
		$configured = $table->setting( 'edit_columns' );
		$keys       = is_array( $configured ) ? array_map( 'strval', $configured ) : array();

		$own  = self::ownership_column_key( $table );
		$out  = array();
		$cols = $table->columns();
		foreach ( $keys as $key ) {
			$column = $cols->get( $key );
			if ( null !== $column && $key !== $own ) {
				$out[ $key ] = $column;
			}
		}
		return $out;
	}

	/**
	 * The OWNERSHIP column key, or '' when the table designates none. Only
	 * a key the table really has counts: a configured key whose column was
	 * deleted is not an ownership column any more, and `owns_row()` below
	 * will answer false for every row rather than trust a phantom column.
	 */
	public static function ownership_column_key( TableDef $table ): string {
		$key = $table->setting( self::OWN_COLUMN_SETTING );
		if ( ! is_string( $key ) || '' === $key ) {
			return '';
		}
		return null === $table->columns()->get( $key ) ? '' : $key;
	}

	/**
	 * The current request's VERIFIED identity, or null when the visitor has
	 * none. A logged-in user (cookie authentication -- the same mechanism
	 * `WP_REST_Server` cookie auth already validated) always wins; the
	 * verified-email seam answers only for visitors core did not
	 * authenticate.
	 *
	 * @return array{kind:string,value:string}|null {kind:'user'|'email'}.
	 */
	public static function visitor_identity(): ?array {
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			return array(
				'kind'  => 'user',
				'value' => (string) $user_id,
			);
		}

		/**
		 * The already-verified email address for this request, or ''. This
		 * plugin's own answer is empty (no listener registered); a verifier
		 * that HAS vouched must answer a bounded, already-confirmed address.
		 *
		 * @param string $email Verified email or ''.
		 */
		$email = apply_filters( self::VERIFIED_EMAIL_FILTER, '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::VERIFIED_EMAIL_FILTER is the literal, properly-prefixed constant 'ops404_data_tables_verified_email' declared above; phpcs cannot resolve a class-constant hook name statically.
		// @phpstan-ignore-next-line function.alreadyNarrowedType (the stubs type apply_filters() by its second argument; a rogue listener answering a non-string is real defence, same stance PageController takes on get_json_params())
		if ( ! is_string( $email ) ) {
			return null;
		}
		$email = trim( substr( $email, 0, self::MAX_EMAIL_CHARS ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return null;
		}
		return array(
			'kind'  => 'email',
			'value' => strtolower( $email ),
		);
	}

	/**
	 * Whether $identity is an EDITOR for $table: the plan's pinned
	 * three-check sequence (enabled, role intersection, capability filter).
	 * Email identities are never editors.
	 *
	 * @param array{kind:string,value:string}|null $identity From visitor_identity().
	 */
	public static function is_editor( TableDef $table, ?array $identity ): bool {
		if ( null === $identity || 'user' !== $identity['kind'] || ! self::enabled( $table ) ) {
			return false;
		}

		$user = get_userdata( (int) $identity['value'] );
		// Shape, not instanceof: this method reads exactly ->roles, and
		// get_userdata()'s real answers are WP_User|false -- so an object
		// with a roles array is a real user, and everything else (false,
		// null, a deleted user) is not. Keeping it a shape check also keeps
		// the policy provable at the unit tier, where WP_User is not loaded
		// and the test double is a plain object.
		// @phpstan-ignore-next-line booleanNot.alwaysFalse, isset.property (the WordPress stubs type get_userdata() as WP_User|false with a non-nullable $roles; the runtime answers -- and this plugin's own unit-tier doubles are -- broader than the stubs promise)
		if ( ! is_object( $user ) || ! isset( $user->roles ) || ! is_array( $user->roles ) ) {
			return false;
		}

		$allowed_roles = $table->setting( 'edit_roles' );
		$allowed_roles = is_array( $allowed_roles ) ? array_map( 'strval', $allowed_roles ) : array();
		if ( array() === array_intersect( $allowed_roles, (array) $user->roles ) ) {
			return false;
		}

		/** @var string $required_cap */
		$required_cap = apply_filters( self::CAP_FILTER, 'read', $table->id() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::CAP_FILTER is the literal, properly-prefixed constant 'ops404_data_tables_frontend_edit_capability' declared above; phpcs cannot resolve a class-constant hook name statically.

		return user_can( $user, $required_cap );
	}

	/**
	 * Whether $identity OWNS $row: the row's ownership cell equals the
	 * identity. User ids compare as trimmed decimal strings; emails compare
	 * case-insensitively after trimming. No ownership column configured, or
	 * a row without the cell, owns nobody.
	 *
	 * @param array{kind:string,value:string}|null $identity From visitor_identity().
	 * @param array<string,mixed>|null              $row     A RowRepository row shape (data keyed by column key).
	 */
	public static function owns_row( TableDef $table, ?array $row, ?array $identity ): bool {
		if ( null === $identity || null === $row || ! isset( $row['data'] ) || ! is_array( $row['data'] ) ) {
			return false;
		}

		$key = self::ownership_column_key( $table );
		if ( '' === $key || ! array_key_exists( $key, $row['data'] ) ) {
			return false;
		}

		$stored = is_scalar( $row['data'][ $key ] ) ? trim( (string) $row['data'][ $key ] ) : '';
		if ( '' === $stored ) {
			return false;
		}

		if ( 'user' === $identity['kind'] ) {
			return $stored === $identity['value'];
		}
		if ( 'email' === $identity['kind'] ) {
			return strtolower( $stored ) === $identity['value'];
		}
		return false;
	}

	/**
	 * The one row-level answer: may $identity perform $op on $row? Editors
	 * may do anything; anyone else must OWN the row. Create has no row and
	 * is authorized for every non-anonymous identity (the ownership column,
	 * when configured, is stamped server-side by the write path).
	 *
	 * @param array{kind:string,value:string}|null $identity From visitor_identity().
	 * @param array<string,mixed>|null              $row     Target row, when the op has one.
	 */
	public static function may_write( TableDef $table, ?array $row, ?array $identity ): bool {
		if ( null === $identity || ! self::enabled( $table ) ) {
			return false;
		}
		if ( self::is_editor( $table, $identity ) ) {
			return true;
		}
		// CREATE has no row yet. An own-row actor may create only when the
		// table has an ownership column to stamp -- the row they create is
		// then theirs by construction. Without one, own-row semantics do
		// not exist and the editor roles are the only writers, which is
		// exactly what the Display tab's "None (only allowed roles can
		// edit)" option promises.
		if ( null === $row ) {
			return '' !== self::ownership_column_key( $table );
		}
		return self::owns_row( $table, $row, $identity );
	}

	/**
	 * Sanitizes a public write payload against the WRITABLE whitelist:
	 * unknown keys, the ownership column, over-count and over-length values
	 * are all refused (a refusal, not a skip -- a payload naming a column
	 * the actor may not write is a malformed or forged request, and the
	 * sender must hear so). This is the SAME normalization the admin grid
	 * applies to its cell values (`sanitize_textarea_field`), so both
	 * surfaces store identically-shaped strings.
	 *
	 * @param TableDef              $table   The table being written.
	 * @param mixed                 $raw     Untrusted `cells` subtree from the request body.
	 * @param array<string,ColumnDef> $writable From writable_columns().
	 * @return array<string,string> Column key => sanitized raw value.
	 * @throws QueryException 400 `edit_cells` on any violation.
	 */
	public static function sanitize_cells( TableDef $table, $raw, array $writable ): array {
		if ( ! is_array( $raw ) || array() === $raw ) {
			throw self::invalid_cells();
		}
		if ( count( $raw ) > self::MAX_CELLS ) {
			throw self::invalid_cells();
		}

		$cells = array();
		foreach ( $raw as $key => $value ) {
			$key = is_string( $key ) ? $key : (string) $key;
			if ( ! isset( $writable[ $key ] ) ) {
				// Covers unknown keys, server-assigned fields, and the
				// ownership column in one rule: none of them is writable.
				throw self::invalid_cells();
			}
			if ( ! is_string( $value ) ) {
				throw self::invalid_cells();
			}
			$value = sanitize_textarea_field( $value );
			if ( strlen( $value ) > self::MAX_CELL_CHARS ) {
				throw self::invalid_cells();
			}
			$cells[ $key ] = $value;
		}

		return $cells;
	}

	/**
	 * The identity value the create path stamps into the ownership column:
	 * the actor's own verified identity, or '' for editors (an editor's
	 * create does not silently bind the row to the editor -- handing a row
	 * to a visitor is not this surface's operation).
	 *
	 * @param array{kind:string,value:string}|null $identity From visitor_identity().
	 */
	public static function ownership_stamp( TableDef $table, ?array $identity ): string {
		if ( '' === self::ownership_column_key( $table ) || null === $identity ) {
			return '';
		}
		return self::is_editor( $table, $identity ) ? '' : $identity['value'];
	}

	private static function invalid_cells(): QueryException {
		return new QueryException( 'edit_cells', __( 'Use only the columns this table accepts, with bounded values.', '404ops-data-tables' ) );
	}
}
