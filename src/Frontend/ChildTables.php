<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Parent-child linked tables (dt#8 / P08): a table's `child_link` setting
 * names a CHILD table and the column pair that joins them, and every parent
 * row's detail expansion renders the matching child rows INSIDE the existing
 * `.o4dt-detail` drawer.
 *
 * WHERE THIS SITS. Free `Renderer::row()` already appends, per row, whatever
 * the `ops404_data_tables_row_detail` filter returns into a hidden
 * `<tr class="o4dt-detail">` (the seam Pro's Detail drawer answers). This
 * class registers ONE more listener on that SAME filter -- so the child
 * section composes with (rather than competes with) any other detail
 * content, riding the same disclosure control, the same mobile carrying
 * behaviour (table.js re-appends each detail row after its master through
 * every sort, filter and page change) and the same kses pass every detail
 * already goes through. No new markup shape is invented above the row level.
 *
 * THE LINK IS A VALUE JOIN, evaluated at read time. `link()` resolves the
 * stored triple against the tables and columns that exist NOW and answers
 * null for anything broken (deleted child table, a column renamed away out
 * of either side, a child published under a separately managed view, a
 * table linked to itself). The parent row's CURRENT key cell value drives
 * the match -- never the row's position -- so filtering, paging, sorting or
 * refreshing the parent cannot detach a row from its children, and an
 * edited or deleted child row is reflected on the very next expansion (the
 * section is rendered from the child table's live batch; nothing is cached
 * beyond the page it rendered into).
 *
 * PERMISSIONS ARE THE CHILD TABLE'S OWN, with no parent-side override. The
 * mini-table renders exactly the child table's VISIBLE columns through the
 * SAME `Renderer` row/cell path every public table renders through (one
 * escaping and typed-formatting path), in the child table's own default
 * order (`row_index ASC` -- the same order its own front-end render uses,
 * there being no stored per-table sort setting to inherit), bounded to
 * MAX_CHILD_ROWS. A child column the child table hides can never appear
 * because the render never reads it; a child table under a managed view
 * (Pro's separately-published surface) is refused outright -- its data is
 * that surface's to serve, never this drawer's.
 *
 * CHILD EDITING (dt#8's named deferral, this slice): when the viewing
 * actor holds the CHILD table's OWN EditSurface config (Frontend\
 * EditSurface::for_table() on the child -- an editor of the child, or an
 * own-row owner whose ownership column lives on the child), the section
 * carries that config as ONE inert `data-child-edit` attribute and its
 * rows carry the same per-row CAS/ownership markers the child table's own
 * surface bakes -- assets/js/table.js injects every affordance from them,
 * committing through the CHILD table's Frontend\EditController routes. The
 * parent context adds nothing: a viewer who can read the parent but lacks
 * child-edit rights gets a surface of null and a section byte-identical
 * to the pre-editing render (the pinned degradation contract). The
 * SPREADSHEET grid never joins the drawer -- the grid's whole-batch model
 * presumes every visible row is writable and in the DOM, which a
 * disclosure that renders another table's filtered slice never promises;
 * child editing is inline-cell + create/delete only, by the client's own
 * scoping (a child cell's editing scope is its section, never the grid).
 *
 * MODE SPLIT. Client-mode pages bake the section into the initial render
 * (the drawer's contents are in the page and indexable with scripts off,
 * the same contract the Pro drawer keeps). Server-mode pages answer '' here
 * -- their rows are fetched page by page, and baking a child section into
 * every fetched page would freeze children at fetch time -- so the client
 * fetches the section fresh on every expansion from
 * Frontend\ChildTablesController, which renders through the SAME section()
 * this class uses: one markup path, two transports.
 *
 * @since 2.6.0
 */
final class ChildTables {

	/**
	 * The hard cap on child rows rendered for ONE parent row. A join with no
	 * LIMIT is the one way this feature could turn a drawer into an
	 * unbounded query; the cap is deliberately generous (a linked-rows
	 * drawer reading more than this many children of one parent is a
	 * configuration mistake the admin needs to see, not a bigger number)
	 * and deliberately fixed (no setting tunes it, so no setting can
	 * remove it).
	 */
	public const MAX_CHILD_ROWS = 200;

	/** Per-snapshot resolution cache -- see link()'s docblock for why it is a WeakMap. */
	/** @var \WeakMap<TableDef,array{child:TableDef,parent_column:string,child_column:string}|null>|null */
	private static ?\WeakMap $resolved = null;

	/** Matched child rows per parent snapshot and key value -- see matched_rows(). */
	/** @var \WeakMap<TableDef,array<string,list<array{id:int,row_index:int,edit_revision:int,data:array<string,string>}>>>|null */
	private static ?\WeakMap $matched = null;

	public function register(): void {
		add_filter( 'ops404_data_tables_row_detail', array( $this, 'filter_row_detail' ), 20, 3 );
	}

	/**
	 * The stored settings key parts, as TableDef::setting() answers them.
	 *
	 * @param TableDef $table The table whose link to read.
	 * @return array{table:int,parent_column:string,child_column:string}
	 */
	public static function setting( TableDef $table ): array {
		$stored = $table->setting( 'child_link' );
		$stored = is_array( $stored ) ? $stored : array();

		$table_id = isset( $stored['table'] ) ? absint( $stored['table'] ) : 0;

		return array(
			'table'         => $table_id,
			'parent_column' => isset( $stored['parent_column'] ) && is_string( $stored['parent_column'] ) ? $stored['parent_column'] : '',
			'child_column'  => isset( $stored['child_column'] ) && is_string( $stored['child_column'] ) ? $stored['child_column'] : '',
		);
	}

	/**
	 * Whether each of the GIVEN parent rows has at least one matching child
	 * row -- the server-mode half of the `has_children` trigger mode (dt#8
	 * remainder / P08). A fetched page's rows carry no baked drawer, so
	 * which rows may carry a disclosure has to ride the page response as
	 * data ({row id => 0|1}, the additive shape `edit_rows` established);
	 * the client attaches toggles only where the map says 1.
	 *
	 * THE COST IS ONE BOUNDED PASS. The child table's live batch is streamed
	 * ONCE for the whole page -- the identical read one expansion fetch
	 * already pays -- with each distinct parent key satisfied at its first
	 * match and the stream abandoned the moment every key is answered.
	 * Values come from `RowRepository::by_ids()`'s WHOLE row shapes, not
	 * from the page's projected rows: a projection carries only the visible
	 * columns, and a table whose key column is hidden would otherwise
	 * falsely report every row childless (hiding EVERY toggle -- the exact
	 * lie a "has children" switch must never tell). One extra bounded SELECT
	 * per fetch, and only for a table that configured the mode at all.
	 *
	 * @param array{child:TableDef,parent_column:string,child_column:string} $link A LIVE resolved link (ChildTables::link()).
	 * @param TableDef                                                       $parent_table The parent table.
	 * @param array<int,array{id:int,data:array<string,mixed>}>              $rows   The page's rows (any shape carrying `id`).
	 * @return array<int,int> Row id => 1 when the row has a matching child row, 0 otherwise.
	 */
	public static function presence_map( array $link, TableDef $parent_table, array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			$ids[ (int) $row['id'] ] = true;
		}
		if ( array() === $ids ) {
			return array();
		}

		// Whole shapes first (bounded by MAX_LIMIT), then the key per row.
		$whole = array();
		foreach ( ( new RowRepository() )->by_ids( array_keys( $ids ) ) as $whole_row ) {
			$whole[ (int) $whole_row['id'] ] = $whole_row;
		}

		$keys = array();
		foreach ( $ids as $row_id => $unused ) {
			$row = $whole[ $row_id ] ?? null;
			if ( null === $row ) {
				continue;
			}
			$value = isset( $row['data'][ $link['parent_column'] ] ) ? trim( (string) $row['data'][ $link['parent_column'] ] ) : '';
			if ( '' !== $value && ! isset( $keys[ $value ] ) ) {
				$keys[ $value ] = 0;
			}
		}

		$remaining = count( $keys );
		if ( $remaining > 0 ) {
			foreach ( ( new RowRepository() )->stream( $link['child']->id(), $link['child']->active_batch_id(), $link['child']->hidden_rows()->ids() ) as $candidate ) {
				if ( 0 === $remaining ) {
					break;
				}
				$candidate_value = isset( $candidate['data'][ $link['child_column'] ] ) ? trim( (string) $candidate['data'][ $link['child_column'] ] ) : '';
				if ( '' === $candidate_value || ! isset( $keys[ $candidate_value ] ) || 1 === $keys[ $candidate_value ] ) {
					continue;
				}
				$keys[ $candidate_value ] = 1;
				--$remaining;
			}
		}

		$out = array();
		foreach ( $ids as $row_id => $unused ) {
			$row = $whole[ $row_id ] ?? null;
			if ( null === $row ) {
				continue;
			}
			$value          = isset( $row['data'][ $link['parent_column'] ] ) ? trim( (string) $row['data'][ $link['parent_column'] ] ) : '';
			$out[ $row_id ] = ( '' !== $value && 1 === ( $keys[ $value ] ?? 0 ) ) ? 1 : 0;
		}

		return $out;
	}

	/**
	 * Whether $table carries a link that resolves against LIVE data: the
	 * child table exists, is not this table, is not under a separately
	 * managed view, and both named columns exist on their own side.
	 *
	 * Every front-end decision gates on THIS answer -- the wrapper attribute
	 * is only emitted for a live link, and a link that breaks after a page
	 * renders degrades at the NEXT render (the admin screen names the
	 * breakage; the front end simply renders no section).
	 *
	 * Answers are memoized PER TABLEDEF INSTANCE, not per table id: one
	 * render pass hands the SAME TableDef object to wrapper_attributes()
	 * and to every row's detail filter, so one snapshot costs one
	 * resolution no matter how many rows it has -- while every fresh
	 * `find()` (the next render, the next expansion fetch) is a new object
	 * and re-resolves against the data as it stands now. That freshness is
	 * the whole point of resolving at read time; it is also why the cache
	 * is a WeakMap (entries die with their snapshot, so nothing outlives
	 * the request that made it) rather than an id-keyed array, which would
	 * serve a stale answer across renders -- and, in a long-lived test
	 * process, across tests.
	 *
	 * @return array{child:TableDef,parent_column:string,child_column:string}|null
	 */
	public static function link( TableDef $table, TableRepository $tables ): ?array {
		// The PHP 8.0 floor guarantees WeakMap; the lazy init only keeps
		// every request that never renders a linked table from allocating
		// one.
		if ( null === self::$resolved ) {
			self::$resolved = new \WeakMap();
		}

		if ( self::$resolved->offsetExists( $table ) ) {
			/** @var array{child:TableDef,parent_column:string,child_column:string}|null $cached */
			$cached = self::$resolved->offsetGet( $table );
			return $cached;
		}

		$resolved = self::resolve( $table, $tables );

		self::$resolved->offsetSet( $table, $resolved );

		return $resolved;
	}

	/**
	 * The uncached resolution -- link()'s docblock is the contract.
	 *
	 * @return array{child:TableDef,parent_column:string,child_column:string}|null
	 */
	private static function resolve( TableDef $table, TableRepository $tables ): ?array {
		$stored = self::setting( $table );
		if ( $stored['table'] < 1 || '' === $stored['parent_column'] || '' === $stored['child_column'] ) {
			return null;
		}

		// A table is never its own child: every row would match itself, the
		// "tree" would be a self-referencing mirror, and the drawer would
		// pretend a table is two tables.
		if ( $stored['table'] === $table->id() ) {
			return null;
		}

		$child = $tables->find( $stored['table'] );
		if ( null === $child ) {
			return null;
		}

		// A separately published (or private-source) child table is the
		// managed view's to serve. Rendering its rows inside another table's
		// drawer would bypass exactly the publication gate that view exists
		// to enforce -- the same refusal PageController makes for the parent
		// shape of this problem.
		if ( ManagedView::applies( $child ) ) {
			return null;
		}

		if ( null === $table->columns()->get( $stored['parent_column'] ) || null === $child->columns()->get( $stored['child_column'] ) ) {
			return null;
		}

		return array(
			'child'         => $child,
			'parent_column' => $stored['parent_column'],
			'child_column'  => $stored['child_column'],
		);
	}

	/**
	 * The filter listener. Appends the child section to the row's detail
	 * markup -- client-mode renders only. A server-mode table's rows are
	 * fetched (and re-fetched) through PageController's route, which would
	 * otherwise bake a frozen copy of every child set into every fetched
	 * page; there the expansion fetches fresh from ChildTablesController
	 * instead, through the same section() below.
	 *
	 * The detail-destination controls (dt#8 remainder / P08) compose here:
	 * the template heading (DetailTitle::heading()) rides ahead of the
	 * section -- inline drawer AND everything that borrows its markup -- and
	 * the `has_children` trigger mode turns a childless row's drawer into NO
	 * drawer at all: `build()` already knows `found`, so gating costs one
	 * int comparison, not a second query. assets/js/table.js only attaches
	 * a disclosure to drawers that carry a child section, so the toggle
	 * simply never appears on a childless row. Other detail content (Pro's
	 * hidden-fields drawer) is untouched: this gate decides whether THIS
	 * section appears, never whether the drawer exists.
	 *
	 * @param string                                                                                                                  $html Detail markup so far (earlier listeners' content, e.g. Pro's hidden-fields drawer).
	 * @param array{id:int,row_index:int,data:array<string,string|null>,formula_states?:array<string,array{state:string,value:string|null,error_code:string|null}>} $row   The row.
	 * @param TableDef                                                                                                                $table The table being rendered.
	 */
	public function filter_row_detail( string $html, array $row, TableDef $table ): string {
		// Server mode fetches on expansion; nothing is baked. This runs once
		// per row, but `Renderer::mode()` is a filter read, not a query --
		// the same per-row cost the detail filter itself already pays.
		if ( 'server' === Renderer::mode( $table ) ) {
			return $html;
		}

		// The settings gate first: a table with no link configured -- every
		// table that never used this feature -- pays one array read per row
		// and nothing else. No repository is built, no lookup is made.
		if ( self::setting( $table )['table'] < 1 ) {
			// A TEMPLATE-ONLY table (a detail body template, no child link)
			// still gets the inline furniture a linked drawer carries --
			// heading and the `both` full-view link, ahead of the template --
			// because its drawer is a real disclosure now (table.js keys the
			// free control on the wrapper's data-detail-template flag). No
			// template: the pre-feature early return, byte for byte.
			if ( DetailTemplate::active( $table ) && ! DetailDestinations::rendering_page() ) {
				return DetailTitle::heading( $table, $row ) . DetailDestinations::full_view_link( $table, (int) $row['id'] ) . $html;
			}
			return $html;
		}

		$built = $this->build( $table, $row );

		if ( DetailDestinations::TRIGGER_HAS_CHILDREN === DetailDestinations::trigger_when( $table ) && 0 === $built['found'] ) {
			return $html;
		}

		// A detail BODY TEMPLATE (DetailTemplate, priority 15) is already in
		// $html. Only then does the order change -- heading and link lead,
		// the template follows, the section lands where `{children}` sits --
		// so a table with no template keeps its exact pre-feature bytes.
		$templated = DetailTemplate::active( $table );
		$out       = $html;

		// The inline heading and the `both` destination's full-view link are
		// the INLINE transports' furniture: during a dedicated-page render
		// both hold back -- the page displays the heading as its own <h1>
		// (DetailPageController), and a page that IS the full view must not
		// link to itself.
		if ( ! DetailDestinations::rendering_page() ) {
			$furniture = DetailTitle::heading( $table, $row ) . DetailDestinations::full_view_link( $table, (int) $row['id'] );
			$out       = $templated ? $furniture . $out : $out . $furniture;
		}

		if ( $templated ) {
			$slot = DetailTemplate::children_slot();
			$at   = strpos( $out, $slot );
			if ( false !== $at ) {
				return substr( $out, 0, $at ) . $built['html'] . substr( $out, $at + strlen( $slot ) );
			}
			// The template positioned `{children}` inside a section that did
			// not render (`{?children}...{/?children}`): no section at all,
			// not even after the template.
			$skipped = DetailTemplate::children_skipped();
			if ( false !== strpos( $out, $skipped ) ) {
				return str_replace( $skipped, '', $out );
			}
		}

		return $out . $built['html'];
	}

	/**
	 * The complete child section for ONE parent row: the mini-table of
	 * matching child rows, or the honest empty line -- never a blank, and
	 * never markup when the link is broken (a broken link renders no section
	 * at all, which is a different statement from "this parent has no
	 * children" and must not borrow its words).
	 *
	 * Public so Frontend\ChildTablesController can answer the server-mode
	 * expansion fetch with markup built by the SAME builder -- one section
	 * builder, two transports. The REST transport passes $with_edit=false:
	 * a FETCHED section's markup stays byte-identical for every actor (the
	 * PageController discipline for fetched parent rows), so its editing
	 * config and per-row identities travel in the response's additive
	 * child_edit/edit_rows keys instead of the markup. The baked transports
	 * (client mode, the dedicated page) keep the default and carry both in
	 * the markup itself.
	 *
	 * @param TableDef             $parent_table The table the row belongs to.
	 * @param array<string,mixed>  $row    A RowRepository row shape (the parent's).
	 * @param TableRepository|null $tables Table lookup; constructed lazily so the per-row filter path stays allocation-free for unlinked tables.
	 * @param bool                 $with_edit Whether the section may carry the child editing affordances' inert markup for the current actor.
	 */
	public function section( TableDef $parent_table, array $row, ?TableRepository $tables = null, bool $with_edit = true ): string {
		return $this->build( $parent_table, $row, $tables, $with_edit )['html'];
	}

	/**
	 * section() plus the two facts the REST transport cannot derive without
	 * parsing markup: whether any child row was rendered, and WHICH rows
	 * matched (the bounded pass build() already ran -- handed back so the
	 * children route can compute the edit_rows identity map without a
	 * second stream of the child batch).
	 *
	 * @param TableDef             $parent_table The table the row belongs to.
	 * @param array<string,mixed>  $row          A RowRepository row shape (the parent's).
	 * @param TableRepository|null $tables       Table lookup, or null to build one.
	 * @param bool                 $with_edit    Whether the markup may carry the child editing affordances' inert markup for the current actor.
	 *
	 * @return array{html:string,found:int,matches:list<array<string,mixed>>} `found` is 0 for
	 *                                                                        both an empty child set and an empty parent key (both honestly render
	 *                                                                        the empty line) and 1 when a mini-table rode along; `matches` is the
	 *                                                        matched child rows (empty whenever found is 0).
	 */
	public function build( TableDef $parent_table, array $row, ?TableRepository $tables = null, bool $with_edit = true ): array {
		$tables = $tables ?? new TableRepository();

		$link = self::link( $parent_table, $tables );
		if ( null === $link ) {
			return array(
				'html'    => '',
				'found'   => 0,
				'matches' => array(),
			);
		}

		$value = isset( $row['data'][ $link['parent_column'] ] ) ? trim( (string) $row['data'][ $link['parent_column'] ] ) : '';
		if ( '' === $value ) {
			// A parent with no key value links to nothing. Rendering the
			// empty line (rather than nothing) keeps the drawer's promise:
			// where a section CAN appear, an absent child set is SAID, not
			// implied by whitespace.
			return array(
				'html'    => self::empty_line(),
				'found'   => 0,
				'matches' => array(),
			);
		}

		$child   = $link['child'];
		$matches = self::matched_rows( $parent_table, $link, $value );
		$caster  = $child->caster();

		if ( array() === $matches ) {
			return array(
				'html'    => self::empty_line(),
				'found'   => 0,
				'matches' => array(),
			);
		}

		// The child editing surface (dt#8's named deferral, this slice):
		// the CHILD's OWN config for THIS request, computed through the one
		// EditSurface path every table uses. Null for every actor the child
		// table itself refuses (anonymous, editing off, nothing writable, a
		// non-editor on a child with no ownership column) -- and a null
		// surface changes no bytes: child_row() emits exactly the markup it
		// always did, so the pinned degrade paths stay byte-identical.
		$edit = $with_edit ? EditSurface::for_table( $child ) : null;

		$renderer = new Renderer( $tables, new RowRepository() );
		$rows     = '';
		foreach ( $matches as $match ) {
			// Child rows render through the SAME row renderer as every
			// public table -- one escaping, one data-v, one typed-formatting
			// path -- minus the detail tail: a child row's own drawer (or
			// this very child-section listener, should the child table carry
			// a link of its own) would emit a second <tr> INSIDE this
			// section's <td>. Nested parent-child-child is a named
			// non-goal of this slice; the flag is what enforces the boundary.
			// The editing surface, when the actor holds the child's own,
			// rides along: the row then carries the same data-rev /
			// data-own-row markers the child table's own render bakes --
			// the client's cue to inject the inline affordances.
			$rows .= $renderer->child_row( $child, $match, $caster, $edit );
		}

		$out = '<div class="o4dt-child-section" data-child-table="' . esc_attr( (string) $child->id() ) . '"';
		if ( null !== $edit ) {
			// The editing config as ONE inert JSON attribute, exactly the
			// data-edit discipline the wrapper follows: no credential, no
			// control -- the affordances are assets/js/table.js's to inject,
			// and the write boundary is the CHILD table's own EditController
			// routes re-verifying everything per request.
			$out .= ' data-child-edit="' . esc_attr( (string) wp_json_encode( self::child_edit_config( $child, $edit, $link['child_column'], $value ) ) ) . '"';
		}
		$out .= '>';
		$out .= '<table class="o4dt-table o4dt-child-table">';
		$out .= '<caption class="screen-reader-text">' . esc_html( $child->name() ) . '</caption>';
		$out .= '<thead><tr>';
		foreach ( $child->columns()->visible() as $col ) {
			// Plain labels, deliberately NOT Renderer::head(): the head's
			// sort buttons belong to an enhancing table.js instance, and no
			// instance owns this nested table -- dead buttons in a drawer
			// would be a screen-reader trap. The DATA rendering above is the
			// shared path; this shell is the only markup built here.
			$out .= '<th scope="col">' . esc_html( $col->label() ) . '</th>';
		}
		$out .= '</tr></thead>';
		$out .= '<tbody>' . $rows . '</tbody>';
		$out .= '</table></div>';

		return array(
			'html'    => $out,
			'found'   => 1,
			'matches' => $matches,
		);
	}

	/**
	 * The child rows ONE parent row's detail lists -- the exact set build()
	 * renders as the mini-table -- or null when the table has no LIVE link.
	 * The detail body template (DetailTemplate) reads it for its
	 * `{children.count}` / `{children.sum:c4}` aggregates and its
	 * `{?children}` sections, so a number in the template is always a
	 * statement about the rows the visitor sees listed: the child table's
	 * live batch, its hidden rows excluded, bounded to MAX_CHILD_ROWS.
	 *
	 * An empty parent key matches nothing (an empty list, not null: the link
	 * is live, this row simply has no children).
	 *
	 * @param TableDef             $parent_table The table the row belongs to.
	 * @param array<string,mixed>  $row          A RowRepository row shape (the parent's).
	 * @param TableRepository|null $tables       Table lookup, or null to build one.
	 * @return array{child:TableDef,rows:list<array{id:int,row_index:int,edit_revision:int,data:array<string,string>}>}|null
	 */
	public static function matches( TableDef $parent_table, array $row, ?TableRepository $tables = null ): ?array {
		if ( self::setting( $parent_table )['table'] < 1 ) {
			return null;
		}
		$link = self::link( $parent_table, $tables ?? new TableRepository() );
		if ( null === $link ) {
			return null;
		}

		$value = isset( $row['data'][ $link['parent_column'] ] ) && is_scalar( $row['data'][ $link['parent_column'] ] ) ? trim( (string) $row['data'][ $link['parent_column'] ] ) : '';

		return array(
			'child' => $link['child'],
			'rows'  => '' === $value ? array() : self::matched_rows( $parent_table, $link, $value ),
		);
	}

	/**
	 * The bounded read: the child table's live batch, in its own default
	 * order (row_index ASC -- `stream()` pages internally in exactly that
	 * order), stopped the moment the cap is reached. Comparison is the
	 * stored RAW cell values, trimmed -- the same strings the parent's key
	 * cell carries -- so the join cannot drift with display formatting.
	 *
	 * Memoized per parent SNAPSHOT (the TableDef instance, exactly link()'s
	 * WeakMap discipline) and key value, so the template's aggregates at
	 * priority 15 and the section at priority 20 -- or the fetch route's
	 * build() and compose() -- stream the child batch ONCE per row, and a
	 * fresh find() (the next render, the next fetch) reads live data again.
	 *
	 * @param TableDef                                                       $parent_table The parent snapshot (the memo's key).
	 * @param array{child:TableDef,parent_column:string,child_column:string} $link         A live link.
	 * @param string                                                         $value        The parent row's non-empty key value.
	 * @return list<array{id:int,row_index:int,edit_revision:int,data:array<string,string>}>
	 */
	private static function matched_rows( TableDef $parent_table, array $link, string $value ): array {
		if ( null === self::$matched ) {
			self::$matched = new \WeakMap();
		}
		$memo = self::$matched->offsetExists( $parent_table ) ? self::$matched->offsetGet( $parent_table ) : array();
		if ( isset( $memo[ $value ] ) ) {
			return $memo[ $value ];
		}

		$child   = $link['child'];
		$matches = array();
		foreach ( ( new RowRepository() )->stream( $child->id(), $child->active_batch_id(), $child->hidden_rows()->ids() ) as $candidate ) {
			$candidate_value = isset( $candidate['data'][ $link['child_column'] ] ) ? trim( (string) $candidate['data'][ $link['child_column'] ] ) : '';
			if ( '' === $candidate_value || $candidate_value !== $value ) {
				continue;
			}
			$matches[] = $candidate;
			if ( count( $matches ) >= self::MAX_CHILD_ROWS ) {
				break;
			}
		}

		// Bounded like the skeleton memo: a 5,000-row page keeps at most the
		// last 64 parents' sets, never the whole page's.
		if ( count( $memo ) >= 64 ) {
			$memo = array();
		}
		$memo[ $value ] = $matches;
		self::$matched->offsetSet( $parent_table, $memo );

		return $matches;
	}

	/**
	 * The child editing config the section carries for one permitted actor:
	 * the same shape the wrapper's data-edit answers (enabled, actorKind,
	 * writableColumns) extended with what a section needs and a wrapper
	 * does not -- the visible columns' display metadata (the client builds
	 * a created row from them) and, when the linkage can stamp itself, the
	 * `create` pair naming the match column and the parent key VALUE it is
	 * pre-filled with. The visitor never chooses a foreign key: the client
	 * sends exactly this value under exactly this column, and the child's
	 * own boundary re-validates the whole payload anyway.
	 *
	 * `create` exists ONLY when the child's match column is both WRITABLE
	 * (the child's own EditPolicy whitelist -- a payload naming an
	 * unwritable column is refused, so the affordance would be a dead
	 * control) and VISIBLE (a hidden match cell never displays, and the
	 * link value would then be a fact the section itself never shows --
	 * the affordance would disclose it, which nothing else here does). The
	 * value itself is no new disclosure: it is already on screen, it being
	 * every matched child row's match cell.
	 *
	 * Public so Frontend\ChildTablesController can answer the server-mode
	 * expansion fetch with the SAME config its markup transport would have
	 * baked -- one config builder, two transports.
	 *
	 * @return array<string,mixed>
	 */
	public static function child_edit_config( TableDef $child, EditSurface $edit, string $child_column, string $link_value ): array {
		$columns = array();
		foreach ( $child->columns()->visible() as $column ) {
			$columns[] = array(
				'key'      => $column->key(),
				'label'    => $column->label(),
				'type'     => $column->type(),
				'currency' => $column->currency(),
				'writable' => in_array( $column->key(), $edit->columns(), true ),
			);
		}

		$config = array(
			'enabled'         => true,
			'actorKind'       => $edit->actor(),
			'writableColumns' => $edit->columns(),
			'columns'         => $columns,
		);

		$match = $child->columns()->get( $child_column );
		if ( null !== $match && $match->is_visible() && '' !== $link_value && in_array( $child_column, $edit->columns(), true ) ) {
			$config['create'] = array(
				'column' => $child_column,
				'value'  => $link_value,
			);
		}

		return $config;
	}

	private static function empty_line(): string {
		return '<div class="o4dt-child-section"><p class="o4dt-child-empty">' . esc_html__( 'No linked rows.', '404ops-data-tables' ) . '</p></div>';
	}
}
