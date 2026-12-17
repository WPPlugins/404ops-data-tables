<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * PER-USER PRIVATE SAVED VIEWS (dt#29, origin dt#19 P03): a logged-in visitor
 * saves named views of a table -- a filter set, a sort, a shown-column subset
 * and a search term -- that only they see.
 *
 * THE SAME GRAMMAR AS THE ADMIN'S SHARED VIEWS. A private view is validated by
 * `SavedViews::sanitize_one()` -- `SavedViews::sanitize_for()`, the editor's
 * save path, made atomic -- against the table's VISIBLE columns, so its
 * condition set passes `FilterGrammar::conditions_node()`, the page route's
 * own validation, and it can never name a hidden column. It carries no row
 * value and no row id: applying one only programs the builder/sort/search
 * state the visitor could have set by hand, and the rows that state shows are
 * whatever the table's own rules let the visitor see (the client engine over
 * the rows the server rendered, or the page route, which re-validates every
 * request and never serves a hidden row). A private view therefore cannot
 * expose anything the table hides. A view whose column is later removed or
 * hidden stays STORED but is not returned (`SavedViews::broken_reason()`, the
 * selector's own rule), so it comes back if the column does.
 *
 * WHERE IT LIVES. One user meta row per user (`META_KEY`): `{ "<table id>":
 * [view, ...] }`. Never in the rendered HTML -- a table's markup is cacheable
 * and shared, so private views travel only over the cookie-authenticated
 * REST route (`PrivateViewsController`), answered `private, no-store`. User
 * meta goes with the user when the account is deleted (core), and the key is
 * in `Uninstaller::usermeta_keys()` for the delete-data uninstall.
 *
 * BOUNDED, REFUSALS NOT TRUNCATIONS: at most `MAX_PER_TABLE` views per table,
 * `MAX_TABLES` tables per user, `MAX_BYTES` encoded per user. A save past a
 * bound is answered `limit` and stores nothing. Entries for tables that no
 * longer exist are pruned on every write.
 *
 * OPT-IN PER TABLE (`SETTING`, default off), like front-end editing: on an
 * ordinary table the route answers 403 and the page carries nothing new.
 *
 * @since 3.28.0
 */
final class PrivateViews {

	/** The table setting that opts a table in. */
	public const SETTING = 'private_views';

	/** The one user meta key. */
	public const META_KEY = 'ops404_dt_private_views';

	public const MAX_PER_TABLE = 10;
	public const MAX_TABLES    = 50;
	public const MAX_BYTES     = 65536;

	private TableRepository $tables;

	public function __construct( ?TableRepository $tables = null ) {
		$this->tables = $tables ?? new TableRepository();
	}

	/** Whether $table has opted in. Type-defensive: only a real true is on. */
	public static function enabled( TableDef $table ): bool {
		return true === $table->setting( self::SETTING );
	}

	/**
	 * The user's views of $table that still resolve against its CURRENT
	 * visible columns, in saved order.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function for_user( int $user_id, TableDef $table ): array {
		$out = array();
		foreach ( $this->stored( $user_id )[ $table->id() ] ?? array() as $view ) {
			if ( null === SavedViews::broken_reason( $table, $view ) ) {
				$out[] = $view;
			}
		}

		return $out;
	}

	/**
	 * Saves (or replaces, by case-folded name) one view.
	 *
	 * @param array<mixed> $raw The untrusted wire-shape view plus `search`.
	 * @return array{status:string,views:list<array<string,mixed>>} status is
	 *         `saved`, `invalid` (the grammar refused it, or it does nothing),
	 *         `limit` or `write_failed`.
	 */
	public function save( int $user_id, TableDef $table, array $raw ): array {
		$view = self::sanitize( $table, $raw );
		if ( null === $view ) {
			return $this->answer( 'invalid', $user_id, $table );
		}

		$all  = $this->pruned( $this->stored( $user_id ) );
		$key  = $table->id();
		$list = $all[ $key ] ?? array();
		$fold = mb_strtolower( $view['name'] );

		$replaced = false;
		foreach ( $list as $index => $own ) {
			if ( mb_strtolower( (string) $own['name'] ) === $fold ) {
				$list[ $index ] = $view;
				$replaced       = true;
				break;
			}
		}
		if ( ! $replaced ) {
			if ( count( $list ) >= self::MAX_PER_TABLE || ( ! isset( $all[ $key ] ) && count( $all ) >= self::MAX_TABLES ) ) {
				return $this->answer( 'limit', $user_id, $table );
			}
			$list[] = $view;
		}
		$all[ $key ] = $list;

		if ( strlen( (string) wp_json_encode( $all ) ) > self::MAX_BYTES ) {
			return $this->answer( 'limit', $user_id, $table );
		}

		return $this->answer( $this->write( $user_id, $all ) ? 'saved' : 'write_failed', $user_id, $table );
	}

	/**
	 * Deletes the user's view named $name (case-folded) on $table.
	 *
	 * @return array{status:string,views:list<array<string,mixed>>} status is
	 *         `deleted`, `missing` or `write_failed`.
	 */
	public function delete( int $user_id, TableDef $table, string $name ): array {
		$all  = $this->stored( $user_id );
		$key  = $table->id();
		$list = $all[ $key ] ?? array();
		$fold = mb_strtolower( trim( $name ) );
		$kept = array_values(
			array_filter(
				$list,
				static function ( array $view ) use ( $fold ): bool {
					return mb_strtolower( (string) $view['name'] ) !== $fold;
				}
			)
		);

		if ( count( $kept ) === count( $list ) ) {
			return $this->answer( 'missing', $user_id, $table );
		}

		if ( array() === $kept ) {
			unset( $all[ $key ] );
		} else {
			$all[ $key ] = $kept;
		}

		return $this->answer( $this->write( $user_id, $this->pruned( $all ) ) ? 'deleted' : 'write_failed', $user_id, $table );
	}

	/**
	 * One view through the shared views' grammar, plus the search term. A
	 * view that filters, sorts and narrows nothing is still a view when it
	 * carries a search; a view that carries nothing at all is not.
	 *
	 * @param array<mixed> $raw
	 * @return array<string,mixed>|null
	 */
	public static function sanitize( TableDef $table, array $raw ): ?array {
		$search = isset( $raw['search'] ) && is_string( $raw['search'] ) ? sanitize_text_field( $raw['search'] ) : '';
		if ( strlen( $search ) > FilterGrammar::MAX_SEARCH_CHARS ) {
			return null;
		}

		$wire = array(
			'name'       => is_string( $raw['name'] ?? null ) ? $raw['name'] : '',
			'combine'    => $raw['combine'] ?? 'all',
			'conditions' => is_array( $raw['conditions'] ?? null ) ? array_values( $raw['conditions'] ) : array(),
			'sorts'      => is_array( $raw['sorts'] ?? null ) ? array_values( $raw['sorts'] ) : array(),
			'columns'    => is_array( $raw['columns'] ?? null ) ? array_values( $raw['columns'] ) : array(),
		);

		$does_something = array() !== $wire['conditions'] || array() !== $wire['sorts'] || array() !== $wire['columns'];
		if ( $does_something ) {
			$view = SavedViews::sanitize_one( $table, $wire );
		} else {
			// Search only: the shared grammar has no search term and drops a
			// view that filters, sorts and narrows nothing, so this shape is
			// checked here -- the shared name rule, and a non-empty search
			// within the page route's own search bound (checked above).
			$name = sanitize_text_field( $wire['name'] );
			$view = ( '' === $search || '' === $name || strlen( $name ) > SavedViews::MAX_NAME ) ? null : array(
				'name'       => $name,
				'combine'    => FilterGrammar::COMBINE_ALL,
				'conditions' => array(),
				'sorts'      => array(),
				'columns'    => array(),
			);
		}

		if ( null === $view ) {
			return null;
		}
		$view['search'] = $search;

		return $view;
	}

	/**
	 * The stored map, defensively typed: whatever the meta row holds, only
	 * `table id => list of view arrays` comes back, bounded.
	 *
	 * @return array<int,list<array<string,mixed>>>
	 */
	private function stored( int $user_id ): array {
		$raw = get_user_meta( $user_id, self::META_KEY, true );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( $raw as $table_id => $views ) {
			if ( count( $out ) >= self::MAX_TABLES || ! is_numeric( $table_id ) || (int) $table_id < 1 || ! is_array( $views ) ) {
				continue;
			}
			$list = array();
			foreach ( $views as $view ) {
				if ( count( $list ) >= self::MAX_PER_TABLE || ! is_array( $view ) || ! is_string( $view['name'] ?? null ) || '' === $view['name'] ) {
					continue;
				}
				$list[] = array(
					'name'       => $view['name'],
					'combine'    => FilterGrammar::COMBINE_ANY === ( $view['combine'] ?? null ) ? FilterGrammar::COMBINE_ANY : FilterGrammar::COMBINE_ALL,
					'conditions' => is_array( $view['conditions'] ?? null ) ? array_values( $view['conditions'] ) : array(),
					'sorts'      => is_array( $view['sorts'] ?? null ) ? array_values( $view['sorts'] ) : array(),
					'columns'    => is_array( $view['columns'] ?? null ) ? array_values( $view['columns'] ) : array(),
					'search'     => is_string( $view['search'] ?? null ) ? $view['search'] : '',
				);
			}
			if ( array() !== $list ) {
				$out[ (int) $table_id ] = $list;
			}
		}

		return $out;
	}

	/**
	 * $all without entries for tables that no longer exist.
	 *
	 * @param array<int,list<array<string,mixed>>> $all
	 * @return array<int,list<array<string,mixed>>>
	 */
	private function pruned( array $all ): array {
		foreach ( array_keys( $all ) as $table_id ) {
			if ( null === $this->tables->find( (int) $table_id ) ) {
				unset( $all[ $table_id ] );
			}
		}

		return $all;
	}

	/**
	 * @param array<int,list<array<string,mixed>>> $all
	 */
	private function write( int $user_id, array $all ): bool {
		if ( array() === $all ) {
			return delete_user_meta( $user_id, self::META_KEY ) || '' === get_user_meta( $user_id, self::META_KEY, true );
		}

		// `update_user_meta()` answers false for an unchanged value; that is
		// not a failed write.
		$current = get_user_meta( $user_id, self::META_KEY, true );
		if ( $current === $all ) {
			return true;
		}

		return false !== update_user_meta( $user_id, self::META_KEY, $all );
	}

	/**
	 * @return array{status:string,views:list<array<string,mixed>>}
	 */
	private function answer( string $status, int $user_id, TableDef $table ): array {
		return array(
			'status' => $status,
			'views'  => $this->for_user( $user_id, $table ),
		);
	}
}
