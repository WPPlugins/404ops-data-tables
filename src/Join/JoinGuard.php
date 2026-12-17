<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\QueryBuilder\QueryGuard;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * STALENESS FAILS CLOSED -- the reason a join is safe to publish.
 *
 * A join table stores COPIES of two tables' cells. If an administrator later
 * hides a row or a column in an input, or turns it into a managed or private
 * table, the copies would keep serving what the input no longer shows. The
 * guard closes that: `is_dark()` answers true for a join table whose stored
 * privacy fingerprints no longer match a LIVE re-read of its two inputs (or
 * whose spec is missing, forged or unreadable, or whose input is gone). A
 * dark join is served like any table under a separately managed view that
 * nobody has published: the bounded "temporarily unavailable" state, on
 * every visitor surface, until an administrator rebuilds it (which recomputes
 * the fingerprints from the inputs as they stand NOW).
 *
 * THE ONE CHOKE POINT. `Frontend\ManagedView::applies()` consults this class,
 * and every visitor read already asks `ManagedView::applies()` -- the
 * renderer (shortcode and block), the server-mode page route, the child-table
 * drawer and its route, the dedicated detail page, the public write surface,
 * and (through the Pro `Policy::read()` seam, which also asks this class
 * directly) the public-table shell, its query, facet, export and view routes
 * and public charts. See docs/table-joins.md for the audited list and the
 * test pinned to each.
 *
 * COST. One `TableRepository::find` per input, once per TableDef SNAPSHOT: the
 * answer is memoized per TableDef instance (a WeakMap), exactly like
 * ChildTables::link(), so one render pass costs two reads however many times
 * it asks, while every fresh `find()` -- the next render, the next REST
 * request, Renderer's own post-render re-read -- re-evaluates against the
 * inputs as they stand now.
 *
 * SITE QUERIES TOO. Since 3.19.0 `is_dark()` also answers for the visual
 * query builder's `site_query` tables, by delegating to
 * `QueryBuilder\QueryGuard` (the same fingerprint approach: a stored
 * privacy fingerprint re-derived at read time, plus "no visible personal
 * column"). Reusing this entry point is what puts every audited surface
 * behind that guard with no per-surface wiring.
 *
 * CHAINS AND VIRTUAL JOINS (since 3.28.0). A materialized join may be an
 * input of another join: the outer join is dark whenever an input join is
 * dark or broken (re-asked on every read, recursively, at most
 * MAX_CHAIN_DEPTH deep -- a deeper or cyclic chain, which the builder cannot
 * write, is dark). A VIRTUAL join holds no copy, so it has nothing to go
 * stale and its stored fingerprints are not compared: instead its definition
 * is RE-VALIDATED against the live inputs on every read (eligibility, key and
 * copied columns still visible), and it is dark when that fails. Its rows are
 * read with each input's hidden rows excluded at the stream, at view time.
 *
 * WHAT IT DOES NOT DO. It does not darken a merely STALE join (an input was
 * refreshed or edited but hides nothing new): such a result exposes only what
 * its inputs exposed when it was built, and `status()` reports it for the
 * Stale badge. The authenticated admin surfaces (data grid, admin export,
 * authenticated REST) still read a dark join, the same rule hidden rows
 * follow: they belong to `manage_options`, who can read the inputs anyway.
 *
 * @since 3.14.0
 */
final class JoinGuard {

	public const STATE_OK     = 'ok';
	public const STATE_STALE  = 'stale';
	public const STATE_DARK   = 'dark';
	public const STATE_BROKEN = 'broken';

	/** Joins nested inside joins, at most (a join of plain tables is depth 1). */
	public const MAX_CHAIN_DEPTH = 3;

	/** @var \WeakMap<TableDef,bool>|null */
	private static ?\WeakMap $memo = null;

	/**
	 * Whether $table is a join table that must not be served.
	 */
	public static function is_dark( TableDef $table, ?TableRepository $tables = null ): bool {
		// The query builder's tables (dt#19 P03 second slice) ride this same
		// choke point: ManagedView::applies() and Pro's Policy::read() both
		// already ask here, so one line covers every visitor surface.
		if ( Sources::SITE_QUERY === $table->source_type() ) {
			return QueryGuard::is_dark( $table );
		}
		if ( Sources::JOIN !== $table->source_type() ) {
			return false;
		}

		if ( null === self::$memo ) {
			self::$memo = new \WeakMap();
		}
		if ( self::$memo->offsetExists( $table ) ) {
			return (bool) self::$memo->offsetGet( $table );
		}

		$repository = $tables ?? new TableRepository();
		$dark       = self::evaluate(
			$table,
			static function ( int $id ) use ( $repository ): ?TableDef {
				return $repository->find( $id );
			}
		);
		self::$memo->offsetSet( $table, $dark );

		return $dark;
	}

	/**
	 * The uncached decision. $find resolves a table id (null when it does
	 * not exist).
	 *
	 * @param callable(int):?TableDef $find
	 */
	public static function evaluate( TableDef $table, callable $find ): bool {
		$state = self::state( $table, $find );

		return self::STATE_DARK === $state || self::STATE_BROKEN === $state;
	}

	/**
	 * The join's condition, for the admin list and editor.
	 *
	 * @param callable(int):?TableDef $find
	 * @param int                     $depth How deep inside an outer join's chain this table is (0 = the table asked about).
	 * @return string One of the STATE_* constants.
	 */
	public static function state( TableDef $table, callable $find, int $depth = 0 ): string {
		if ( Sources::JOIN !== $table->source_type() ) {
			return self::STATE_OK;
		}

		$spec = JoinSpec::from_array( $table->setting( JoinSpec::SETTING ) );
		if ( null === $spec || null === $spec->inputs() || $spec->left_id() === $table->id() || $spec->right_id() === $table->id() ) {
			return self::STATE_BROKEN;
		}
		if ( $depth >= self::MAX_CHAIN_DEPTH ) {
			return self::STATE_DARK; // A chain deeper than the builder can write, or a cycle.
		}

		$left  = $find( $spec->left_id() );
		$right = $find( $spec->right_id() );
		if ( null === $left || null === $right ) {
			return self::STATE_DARK;
		}

		// An input that is itself a join: never a virtual one (no rows to
		// read), and never one that is dark or broken right now.
		foreach ( array( $left, $right ) as $input ) {
			if ( Sources::JOIN !== $input->source_type() ) {
				continue;
			}
			if ( VirtualJoin::applies_any( $input ) ) {
				return self::STATE_DARK;
			}
			$inner = self::state( $input, $find, $depth + 1 );
			if ( self::STATE_DARK === $inner || self::STATE_BROKEN === $inner ) {
				return self::STATE_DARK;
			}
		}

		if ( $spec->is_virtual() ) {
			// Nothing copied, nothing stale: re-prove the definition against
			// the inputs as they stand NOW. The rows themselves are read
			// with hidden rows excluded, at view time.
			try {
				JoinValidator::revalidate( $spec, $find );
			} catch ( JoinException $error ) {
				return self::STATE_DARK;
			}

			return self::STATE_OK;
		}

		$stored = $spec->inputs();
		$live   = JoinFingerprint::inputs( $spec, $left, $right );

		foreach ( array( 'left', 'right' ) as $side ) {
			if ( ! hash_equals( $stored[ $side ]['privacy'], $live[ $side ]['privacy'] ) ) {
				return self::STATE_DARK;
			}
		}
		foreach ( array( 'left', 'right' ) as $side ) {
			if ( ! hash_equals( $stored[ $side ]['data'], $live[ $side ]['data'] ) ) {
				return self::STATE_STALE;
			}
		}

		return self::STATE_OK;
	}

	/**
	 * How many joins deep a table is: 0 for a plain table, 1 for a join of
	 * plain tables, 1 + the deeper input for a join of joins. Bounded: past
	 * MAX_CHAIN_DEPTH it stops looking and answers MAX_CHAIN_DEPTH + 1.
	 *
	 * @param callable(int):?TableDef $find
	 */
	public static function chain_depth( TableDef $table, callable $find, int $seen = 0 ): int {
		if ( Sources::JOIN !== $table->source_type() ) {
			return 0;
		}
		if ( $seen >= self::MAX_CHAIN_DEPTH ) {
			return self::MAX_CHAIN_DEPTH + 1;
		}
		$spec = JoinSpec::from_array( $table->setting( JoinSpec::SETTING ) );
		if ( null === $spec ) {
			return 1;
		}

		$deepest = 0;
		foreach ( array( $spec->left_id(), $spec->right_id() ) as $id ) {
			$input = $id === $table->id() ? null : $find( $id );
			if ( null !== $input ) {
				$deepest = max( $deepest, self::chain_depth( $input, $find, $seen + 1 ) );
			}
		}

		return min( self::MAX_CHAIN_DEPTH + 1, 1 + $deepest );
	}
}
