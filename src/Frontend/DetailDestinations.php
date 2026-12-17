<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Where a parent row's rich detail opens (dt#8 remainder / P08): the curated
 * destination enum, the trigger controls' normalized reads, and the dedicated
 * full-view page's URL and link builder.
 *
 * THE ENUM IS CURATED AND CLOSED. `inline` is today's behaviour and the
 * default for every table that never configured this feature; `modal` moves
 * the disclosure into an accessible dialog (the same content, one overlay);
 * `both` keeps the inline expansion AND appends a link to the dedicated page
 * render (`?ops404_dt_detail={table}:{row}`, served by
 * Frontend\DetailPageController). Anything else a corrupted or hand-edited
 * settings store may hold reads as `inline` -- the pre-feature behaviour --
 * exactly how every other menu on the Display tab treats a value it did not
 * offer. There is no "page" enum member: the dedicated page is not a primary
 * destination an admin can pick on its own, it is the second half of `both`,
 * reachable only when the admin asked for it.
 *
 * THE RENDER CONTEXT FLAG is the one piece of mutable static state here, and
 * it exists because the detail markup travels through the
 * `ops404_data_tables_row_detail` filter (the Pro seam) -- a filter whose
 * signature cannot grow. The inline drawer carries the template heading the
 * filter listener prepends; the dedicated page renders that SAME heading as
 * its own `<h1>`, so during a page render the listener must hold the heading
 * back or the page would say the title twice. `page_render()` scopes the flag
 * to exactly one filter call (and restores it in a `finally`), so a thrown
 * listener cannot leave the site rendering page-shaped detail everywhere.
 * ChildTables::filter_row_detail() is the only reader.
 *
 * @since 2.9.0
 */
final class DetailDestinations {

	public const INLINE = 'inline';
	public const MODAL  = 'modal';
	public const BOTH   = 'both';

	/** The closed destination enum the save handler validates against. */
	public const DESTINATIONS = array( self::INLINE, self::MODAL, self::BOTH );

	/** The toggle shows on every row (the shipped default). */
	public const TRIGGER_ALWAYS = 'always';
	/** The toggle shows only on rows whose detail carries a child section. */
	public const TRIGGER_HAS_CHILDREN = 'has_children';

	/** The closed trigger-mode enum the save handler validates against. */
	public const TRIGGER_MODES = array( self::TRIGGER_ALWAYS, self::TRIGGER_HAS_CHILDREN );

	/**
	 * The hard bound on the custom toggle label. A label is one short
	 * sentence; the bound exists so a crafted submission cannot grow the
	 * stored settings array without limit, the same stance
	 * DetailTitle::MAX_LENGTH takes for the heading template.
	 */
	public const MAX_TRIGGER_LABEL = 100;

	/** @var bool Whether the CURRENT filter call renders for the dedicated page. */
	private static bool $rendering_page = false;

	/**
	 * The normalized destination: one of self::DESTINATIONS, `inline` for
	 * everything else. One array read per call; the front-end render calls
	 * this a handful of times per table, never per row.
	 */
	public static function destination( TableDef $table ): string {
		$detail = self::stored( $table );

		return in_array( $detail['destination'], self::DESTINATIONS, true ) ? $detail['destination'] : self::INLINE;
	}

	/** The normalized trigger mode: `always` for anything unrecognised. */
	public static function trigger_when( TableDef $table ): string {
		$detail = self::stored( $table );

		return in_array( $detail['trigger_when'], self::TRIGGER_MODES, true ) ? $detail['trigger_when'] : self::TRIGGER_ALWAYS;
	}

	/** The custom toggle label, bounded to MAX_TRIGGER_LABEL; '' means the default strings. */
	public static function trigger_label( TableDef $table ): string {
		// stored() has already typed every field; only the bound is left.
		return mb_substr( self::stored( $table )['trigger_label'], 0, self::MAX_TRIGGER_LABEL );
	}

	/**
	 * The URL of the dedicated full-view render for ONE parent row. A plain
	 * query-var URL off the site root: it resolves on every permalink shape
	 * (the var is registered query_vars-wide and answered from
	 * `template_redirect`, ahead of any theme output), and it carries no
	 * credential -- its authority is the same read the inline render already
	 * granted every visitor of the parent table.
	 */
	public static function page_url( TableDef $table, int $row_id ): string {
		return home_url( '/?' . DetailPageController::QUERY_VAR . '=' . $table->id() . ':' . $row_id );
	}

	/**
	 * The "full view" link appended to an inline drawer, ONLY for the `both`
	 * destination -- the one enum member that promises a page render exists.
	 * Rendered into detail markup everywhere the drawer travels (the
	 * client-mode bake AND the server-mode expansion fetch), so the two
	 * transports stay indistinguishable; the dedicated page itself never
	 * calls this (it IS the destination, and must not link to itself).
	 */
	public static function full_view_link( TableDef $table, int $row_id ): string {
		if ( self::BOTH !== self::destination( $table ) ) {
			return '';
		}

		return '<p class="o4dt-child-fullview"><a href="' . esc_url( self::page_url( $table, $row_id ) ) . '">' . esc_html__( 'Open the full view', '404ops-data-tables' ) . '</a></p>';
	}

	/** Whether the running filter call composes the dedicated page's body. */
	public static function rendering_page(): bool {
		return self::$rendering_page;
	}

	/**
	 * Runs $render with the page-render context set -- the scope in which
	 * ChildTables::filter_row_detail() holds back the inline heading (the
	 * page renders the heading itself, as its `<h1>`). The flag restores in
	 * a `finally`, so the context can never outlive the call that asked for
	 * it.
	 *
	 * @template T
	 *
	 * @param callable():T $render The filter call (or any body) to run in context.
	 * @return T
	 */
	public static function page_render( callable $render ) {
		self::$rendering_page = true;
		try {
			return $render();
		} finally {
			self::$rendering_page = false;
		}
	}

	/**
	 * The stored `child_detail` array, defensively typed. A settings store
	 * is normally merged over Settings::table_defaults() (which pins every
	 * key), but an unserialized garbage value must degrade to the defaults,
	 * never to a type error.
	 *
	 * @return array{destination:string,title:string,trigger_label:string,trigger_when:string}
	 */
	private static function stored( TableDef $table ): array {
		$stored   = $table->setting( 'child_detail' );
		$stored   = is_array( $stored ) ? $stored : array();
		$defaults = \Ops404DataTables\Support\Settings::table_defaults()['child_detail'];

		return array(
			'destination'   => is_string( $stored['destination'] ?? null ) ? $stored['destination'] : $defaults['destination'],
			'title'         => is_string( $stored['title'] ?? null ) ? $stored['title'] : $defaults['title'],
			'trigger_label' => is_string( $stored['trigger_label'] ?? null ) ? $stored['trigger_label'] : $defaults['trigger_label'],
			'trigger_when'  => is_string( $stored['trigger_when'] ?? null ) ? $stored['trigger_when'] : $defaults['trigger_when'],
		);
	}
}
