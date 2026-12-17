<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Table\CellSpans;
use Ops404DataTables\Table\CellSums;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\PageLength;
use Ops404DataTables\Table\Structure;
use Ops404DataTables\Table\TableDef;
use Ops404DataTables\Table\TypeCaster;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a complete, semantic, accessible table.
 *
 * The output is the PROGRESSIVE-ENHANCEMENT BASELINE: with JavaScript disabled
 * the whole table is readable and indexable. `assets/js/table.js` then enhances
 * it in place, reading each cell's sort key from `data-v` exactly once on init
 * -- which is why there is no second copy of the dataset in the page.
 *
 * `data-v` is emitted ONLY when the sort key conveys information the client
 * cannot already derive by case-folding the visible text. `table.js`'s
 * `sortValue()` lower-cases whatever it reads for every non-numeric column --
 * from `data-v` when present, or from the cell's own text otherwise -- so a
 * sort key that differs from the display text ONLY by letter case (true of
 * every plain text/email cell: `TypeCaster::sort_key()` is defined as the
 * lower-cased display text for those two types) produces an IDENTICAL
 * client-side sort order whether emitted or not. Emitting it anyway would
 * roughly double the page weight of a large free-tier table for zero
 * behavioural gain. A currency/number/date/time key (an entirely different
 * numeric encoding) or a URL/image key (stripped of scheme, query, or
 * directory) still differs after folding case, and still emits -- which is
 * what stops a currency column sorting '$9.99' above '$10.00'. See
 * `same_ignoring_case()` below and this task's report for the full reasoning.
 *
 * THIS CLASS NEVER REFERENCES `Pro\Gate`. Every Pro hook is a filter with an
 * inert default, so with Pro absent the output is byte-identical to a build
 * with no `src/Pro/` directory -- asserted by `RendererProSeamTest`, including
 * a token-level scan of this file's own source (comments exempted, so the
 * `Pro\*` class names named in these docblocks do not themselves trip it).
 *
 * Every read here goes through `RowRepository`'s bounded methods
 * (`page()`/`stream()`, both capped at `RowRepository::MAX_LIMIT`) -- this
 * class never pulls a whole table into memory in one query, no matter how
 * many rows it has.
 *
 * @since 0.1.0
 */
final class Renderer {

	private TableRepository $tables;
	private RowRepository $rows;

	public function __construct( TableRepository $tables, RowRepository $rows ) {
		$this->tables = $tables;
		$this->rows   = $rows;
	}

	public function render( int $table_id ): string {
		$table = $this->tables->find( $table_id );

		return null === $table ? '' : $this->render_table( $table );
	}

	public function render_table( TableDef $table ): string {
		// A caller may hold a definition from before publication, including
		// inside a long REPEATABLE READ transaction. Select the branch from
		// current stored policy, never from that stale snapshot.
		try {
			$current = $this->tables->find( $table->id(), true );
		} catch ( QueryException $error ) {
			return ManagedView::unavailable();
		}
		if ( null === $current ) {
			return '';
		}
		$table = $current;
		if ( ManagedView::applies( $table ) ) {
			// A missing add-on or a revoked policy must never fall back to
			// rendering every stored column through the legacy client path.
			/** @var mixed $managed The extension supplies only its managed view. */
			$managed = apply_filters( 'ops404_data_tables_managed_view', null, $table );
			return is_string( $managed ) ? $managed : ManagedView::unavailable();
		}
		Assets::enqueue_table();

		$mode  = self::mode( $table );
		$limit = 'server' === $mode ? PageLength::initial( (int) $table->setting( 'page_size' ), true ) : 0;
		// The P01 editing surface: computed HERE, once per render, through
		// EditPolicy -- the wrapper config and the per-row markers below
		// are the only markup this feature adds, and only for actors the
		// policy permits (see EditSurface's own docblock for why every
		// other render answers null and stays byte-identical to pre-P01).
		$edit = EditSurface::for_table( $table );

		$html  = '<div ' . $this->wrapper_attributes( $table, $edit ) . '>';
		$html .= '<table class="o4dt-table">';
		$html .= '<caption class="screen-reader-text">' . esc_html( $table->name() ) . '</caption>';
		$html .= $this->colgroup( $table );
		$html .= $this->head( $table );
		$html .= $this->body( $table, $limit, 0, $edit );
		$html .= $this->foot( $table );
		$html .= '</table></div>';

		/**
		 * Markup appended after the rendered table (dt#29: the visitor "Ask
		 * about this table" form, `VisitorAskWidget`). Empty by default, so
		 * a table nothing hooks renders byte-identical.
		 *
		 * @param string   $after The markup to append.
		 * @param TableDef $table The rendered table.
		 */
		$html .= (string) apply_filters( VisitorAskWidget::AFTER_TABLE_FILTER, '', $table ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- VisitorAskWidget::AFTER_TABLE_FILTER is the constant 'ops404_data_tables_after_table' (prefixed); the sniff cannot resolve class constants.

		// Discard buffered legacy output if a concurrent publication or a
		// reentrant rendering hook changed the branch before output is sent.
		try {
			$after = $this->tables->find( $table->id(), true );
		} catch ( QueryException $error ) {
			return ManagedView::unavailable();
		}
		if ( null === $after ) {
			return '';
		}
		return ManagedView::applies( $after ) ? $this->render_table( $after ) : $html;
	}

	/**
	 * Render a supplied, already authorized page without reading stored rows.
	 *
	 * The page's rows arrive as one bounded list, which is exactly what the
	 * merge-column rowspans (the merged-cells slice) need: runs are computed
	 * over THIS page, in THIS page's order, by the same `merge_spans()` the
	 * whole-table render uses -- so a fetched or projected page renders
	 * through the identical cell loop, spans included.
	 *
	 * No `<tfoot>` here: a footer's sums are a statement about a WHOLE
	 * result set, and this method's caller owns which rows a page carries
	 * -- the server-mode page route ships footer sums as the response's
	 * additive `footer` key instead (see PageController::query()).
	 *
	 * @param array<int,array{id:int,data:array<string,string|null>,formula_states?:array<string,array{state:string,value:string|null,error_code:string|null}>}> $rows Projected rows.
	 */
	public function render_page( TableDef $table, array $rows ): string {
		$caster = $table->caster();
		$html   = '<table class="o4dt-table"><caption class="screen-reader-text">' . esc_html( $table->name() ) . '</caption>';
		$html  .= $this->colgroup( $table ) . $this->head( $table ) . '<tbody>';
		foreach ( $this->render_rows( $table, $rows, $caster ) as $markup ) {
			$html .= $markup;
		}
		return $html . '</tbody></table>';
	}

	/**
	 * Tables use client paging until the owner enables the public endpoint or an extension selects server mode.
	 */
	public static function mode( TableDef $table ): string {
		/**
		 * Filters how a table is rendered and paged.
		 *
		 * @param string   $mode  'client' or 'server'.
		 * @param TableDef $table The table being rendered.
		 */
		$default = true === $table->setting( 'public_server_paging' ) ? 'server' : 'client';
		$mode    = apply_filters( 'ops404_data_tables_render_mode', $default, $table );

		return 'server' === $mode ? 'server' : 'client';
	}

	/**
	 * `Plugin::boot()` constructs exactly ONE `Renderer` and hands it to both
	 * `Shortcode` and `Block`, so the SAME table rendered twice on one page
	 * -- the shortcode used twice, the block inserted twice, or one of each
	 * pointing at the same table id -- calls this method twice with two
	 * `TableDef`s carrying the identical `id()`. A bare `'o4dt-' . $table->id()`
	 * therefore minted the literal same wrapper `id` twice: invalid HTML,
	 * and any anchor link or `getElementById()`/`#id` CSS targeting one
	 * instance would silently resolve to whichever copy the browser saw
	 * first. `wp_unique_id()` (core since 5.0.3, well under this plugin's
	 * 5.9 floor) is its own documented fix for exactly this shape of bug --
	 * "a static variable ... incremented with each call" -- so the table id
	 * stays in the string for readability/traceability, and the counter
	 * suffix is what actually guarantees uniqueness per render.
	 */
	public static function wrapper_id( TableDef $table ): string {
		return wp_unique_id( 'o4dt-' . $table->id() . '-' );
	}

	public function wrapper_attributes( TableDef $table, ?EditSurface $edit = null ): string {
		$exports = array();
		foreach ( array( 'csv', 'copy', 'print' ) as $key ) {
			if ( ! empty( $table->settings()['exports'][ $key ] ) ) {
				$exports[] = $key;
			}
		}

		$attrs = array(
			'id'                  => self::wrapper_id( $table ),
			'class'               => 'o4dt-wrap',
			'data-table-id'       => (string) $table->id(),
			'data-mode'           => self::mode( $table ),
			'data-page-size'      => (string) (int) $table->setting( 'page_size' ),
			'data-search'         => $table->setting( 'global_search' ) ? '1' : '0',
			// The two visitor-facing search enhancements (issue dt#7), both
			// default OFF (Settings::table_defaults()). Same 1/0 shape as
			// data-search directly above, read by assets/js/table.js at init:
			// data-fuzzy gates the typo-tolerant fallback on the search box,
			// data-filter-builder gates the client-side conditions panel. The
			// PANEL ITSELF IS NEVER SERVER-RENDERED -- these two attributes are
			// the entire server-side surface of both features, so a no-JS
			// visitor sees exactly the pre-feature markup plus these flags.
			'data-fuzzy'          => $table->setting( 'fuzzy_search' ) ? '1' : '0',
			'data-filter-builder' => $table->setting( 'filter_builder' ) ? '1' : '0',
			'data-responsive'     => (string) $table->setting( 'responsive' ),
			'data-group-by'       => (string) $table->setting( 'group_by' ),
			'data-exports'        => implode( ',', $exports ),
			'data-preset'         => (string) $table->setting( 'preset' ),
		);

		// The usage-beacon nonce below is now the only nonce this wrapper can
		// carry. assets/js/table.js reads it into Instance.usageNonce and
		// signs its OWN ops404_dt_usage AJAX call with it; UsageTracker::handle()
		// verifies check_ajax_referer( UsageTracker::NONCE ).
		//
		// Emitted ONLY when the beacon is switched on -- which it is not in
		// 1.0.0, because nothing in 1.0.0 reads what it collects. See
		// UsageTracker::enabled() for the whole reasoning. With the attribute
		// absent, beacon() returns early on the empty nonce and no request is
		// ever sent, matching UsageTracker::register() declining to register
		// the endpoint at all.
		if ( UsageTracker::enabled() ) {
			$attrs['data-usage-nonce'] = wp_create_nonce( UsageTracker::NONCE );
		}

		$out = '';
		foreach ( $attrs as $name => $value ) {
			$out .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}

		/*
		 * The fixed header / fixed columns layout (dt#21 / P10), CONDITIONAL
		 * like everything below: a table without it carries none of these
		 * attributes. They are inert DATA -- assets/js/table.js wraps the
		 * table in its scroll box and measures the pinned widths; the
		 * stylesheet does the sticking. `data-max-height` rides only with a
		 * fixed header (without one there is no vertical box), and every
		 * number is a normalized PHP integer (Table\FixedLayout).
		 */
		/*
		 * The visitor rows-per-page chooser (dt#3), CONDITIONAL like the
		 * layout below: a table with the switch off carries no attribute at
		 * all, so its wrapper is byte-identical to the pre-feature markup.
		 * The value is the CLOSED menu Table\PageLength derived from the
		 * admin's page size for THIS mode (server mode capped at the page
		 * route's limit, never "every row") -- inert integers, not a
		 * control: assets/js/table.js draws the select, so a no-JS visitor
		 * sees no dead control.
		 */
		if ( PageLength::enabled( $table->setting( PageLength::SETTING ) ) ) {
			$lengths = PageLength::choices( (int) $table->setting( 'page_size' ), 'server' === self::mode( $table ), $table->setting( PageLength::SIZES_SETTING ) );
			$out    .= ' data-page-lengths="' . esc_attr( implode( ',', $lengths ) ) . '"';
		}

		$layout = $table->fixed_layout();
		if ( $layout->header() ) {
			$out .= ' data-fixed-header="1" data-max-height="' . esc_attr( (string) $layout->max_height() ) . '"';
		}
		if ( array() !== $table->fixed_positions() ) {
			$out .= ' data-fixed-cols="' . esc_attr( (string) count( $table->fixed_positions() ) ) . '"';
		}
		// dt#29's three, each CONDITIONAL like the two above: the
		// page-level header (and its extra offset only when non-zero),
		// the end-edge pins, the pinned footer row.
		if ( $layout->page_header() ) {
			$out .= ' data-page-header="1"';
		}
		if ( ( $layout->page_header() || $layout->footer() ) && $layout->page_offset() > 0 ) {
			$out .= ' data-page-offset="' . esc_attr( (string) $layout->page_offset() ) . '"';
		}
		if ( array() !== $table->fixed_end_positions() ) {
			$out .= ' data-fixed-end="' . esc_attr( (string) count( $table->fixed_end_positions() ) ) . '"';
		}
		if ( $layout->footer() ) {
			$out .= ' data-fixed-foot="1"';
		}

		/*
		 * Server-mode plumbing (dt#7 completion), both attributes CONDITIONAL
		 * so a client-mode table's wrapper stays byte-identical to the
		 * pre-feature markup:
		 *
		 * data-page-url -- emitted ONLY in server mode, where the markup is
		 * already the truncated first page. It names Frontend\PageController's
		 * route, the endpoint assets/js/table.js fetches the remaining pages
		 * from (and sends the visitor's search/builder conditions through, so
		 * they reach the typed server query instead of filtering one loaded
		 * page). No credential rides along: the route's authority is the
		 * render-mode filter itself (see its docblock).
		 *
		 * data-filter-presets -- the admin's saved filter sets as inert JSON
		 * DATA, not controls: the builder UI stays JS-injected end to end, so
		 * table.js reads this and builds the one-click chips itself. Emitted
		 * only when both the builder is on and at least one preset survived
		 * the editor's grammar-validated save, so every table without saved
		 * presets (all of them, until an admin acts) sees no change at all.
		 */
		if ( 'server' === self::mode( $table ) ) {
			$out .= ' data-page-url="' . esc_url( PageController::url( $table->id() ) ) . '"';
			// The pre-filter row count the first page belongs to, so the
			// client's pager is honest before its first fetch.
			// Hidden rows are not part of the visitor's total (dt#23 / P12).
			$hidden_ids = $table->hidden_rows()->ids();
			$visible    = array() === $hidden_ids ? $table->row_count() : $this->rows->count( $table->id(), $table->active_batch_id(), $hidden_ids );
			$out       .= ' data-total="' . esc_attr( (string) $visible ) . '"';
		}
		$presets = is_array( $table->settings()['filter_presets'] ?? null ) ? $table->settings()['filter_presets'] : array();
		if ( $table->setting( 'filter_builder' ) && array() !== $presets ) {
			$out .= ' data-filter-presets="' . esc_attr( (string) wp_json_encode( $presets ) ) . '"';
		}

		/*
		 * Saved views (dt#19's boundary), CONDITIONAL like every attribute
		 * above: emitted ONLY when at least one stored view still resolves
		 * against the table's CURRENT columns (SavedViews::selector_views()
		 * -- a view whose column was later removed is skipped, named in the
		 * editor instead). The JSON is inert DATA, not controls: the selector
		 * is JS-injected by assets/js/table.js, so a table with no views --
		 * every table until an admin saves one, and a no-JS visitor always --
		 * sees no change at all. No credential and no unvalidated query rides
		 * along: applying a view only programs the same builder/sort state a
		 * visitor could have built by hand, and the page route re-validates
		 * every request through the shared FilterGrammar.
		 */
		$views = SavedViews::selector_views( $table );
		if ( array() !== $views ) {
			$out .= ' data-saved-views="' . esc_attr( (string) wp_json_encode( $views ) ) . '"';
		}

		/*
		 * Per-user private views (dt#29): ONE inert flag, the same for every
		 * visitor, so the markup stays cacheable. The views themselves are
		 * never rendered here -- table.js asks the cookie-authenticated
		 * my-views route for them, only for a logged-in visitor.
		 */
		if ( PrivateViews::enabled( $table ) ) {
			$out .= ' data-private-views="1"';
		}

		/*
		 * The parent-child link flag (dt#8 / P08), CONDITIONAL like every
		 * attribute above it: emitted ONLY when the table's child_link
		 * setting resolves against live data (Frontend\ChildTables::link() --
		 * child table exists, is not this table, is not under a separately
		 * managed view, both named columns exist), so a table without a
		 * link, and a table whose link broke, render the pre-feature markup
		 * byte for byte. assets/js/table.js reads the flag to attach the
		 * disclosure affordance: in client mode it reveals the section this
		 * render already baked into the row's detail drawer; in server mode
		 * it fetches the section fresh on every expansion from
		 * Frontend\ChildTablesController. No credential rides along -- the
		 * route's authority is the render-mode seam, PageController's own
		 * gate.
		 */
		if ( null !== ChildTables::link( $table, $this->tables ) ) {
			$out .= ' data-children="1"';

			/*
			 * The detail destination + trigger controls (dt#8 remainder /
			 * P08), CONDITIONAL TWICE: only for a table with a live link
			 * (inside this branch), and only when the table's answer differs
			 * from the shipped default -- so a linked table that never
			 * touched the new controls renders exactly the markup the 2.6.0
			 * P08 foundation emitted. table.js reads the attributes at init:
			 * data-detail-destination moves the disclosure into the modal
			 * (or adds the full-view link under `both`, which ALSO rides the
			 * drawer markup itself, server-rendered); data-detail-trigger-
			 * label renames the disclosure's accessible label;
			 * data-detail-trigger-when=has_children tells the client the
			 * server decides which fetched rows may carry a toggle (the
			 * page response's additive `child_presence` map).
			 */
			$out .= self::detail_attributes( $table );
			if ( DetailDestinations::TRIGGER_HAS_CHILDREN === DetailDestinations::trigger_when( $table ) ) {
				$out .= ' data-detail-trigger-when="has_children"';
			}
		} elseif ( DetailTemplate::active( $table ) ) {
			/*
			 * A TEMPLATE-ONLY table (dt#8 remainder / P08): a detail body
			 * template and no live child link. The drawer carries the
			 * template (client mode bakes it; server mode fetches it from
			 * the children route, which answers template-only tables), and
			 * this flag is table.js's cue to give it the SAME free
			 * disclosure control -- trigger, aria-expanded, the modal and
			 * the full-view link -- that the data-children path gets. The
			 * destination and label ride along; the has_children trigger
			 * mode does not (with no link there are no children to gate
			 * on, so every row's detail opens). CONDITIONAL like every
			 * attribute above: a table with no template renders none of it.
			 */
			$out .= ' data-detail-template="1"' . self::detail_attributes( $table );
		}

		/*
		 * The P01 editing config: ONE inert JSON attribute, CONDITIONAL on
		 * EditSurface having found a permitted actor, exactly like the two
		 * conditional server-mode attributes above. No credential rides
		 * along (identity was verified by EditPolicy, and the REST boundary
		 * re-verifies on every write); no editing CONTROL is ever
		 * server-rendered -- assets/js/table.js injects every affordance,
		 * so a no-JS visitor with full edit permission sees the plain
		 * pre-P01 table plus this one attribute.
		 */
		if ( null !== $edit ) {
			$out .= $edit->wrapper_attribute();
		}

		$accent = Assets::accent_style( $table );
		if ( '' !== $accent ) {
			$out .= ' style="' . esc_attr( $accent ) . '"';
		}

		return trim( $out );
	}

	/**
	 * The destination + custom label attributes a detail disclosure carries
	 * (dt#8 remainder / P08), each ONLY when it differs from the shipped
	 * default -- shared by the linked-child branch and the template-only
	 * branch of wrapper_attributes(), so both disclosures read one shape.
	 */
	private static function detail_attributes( TableDef $table ): string {
		$out           = '';
		$destination   = DetailDestinations::destination( $table );
		$trigger_label = DetailDestinations::trigger_label( $table );

		if ( DetailDestinations::INLINE !== $destination ) {
			$out .= ' data-detail-destination="' . esc_attr( $destination ) . '"';
		}
		if ( '' !== $trigger_label ) {
			$out .= ' data-detail-trigger-label="' . esc_attr( $trigger_label ) . '"';
		}

		return $out;
	}

	private function colgroup( TableDef $table ): string {
		$html = '<colgroup>';

		foreach ( $table->columns()->visible() as $col ) {
			$html .= '' === $col->width()
				? '<col />'
				: '<col style="width:' . esc_attr( $col->width() ) . '" />';
		}

		return $html . '</colgroup>';
	}

	/**
	 * The `<thead>`, up to THREE rows deep (the merged-cells slice):
	 *
	 * 1. the GROUP row (`o4dt-head-groups`) -- one spanning `<th colspan>`
	 *    per configured column group, only when the admin configured any;
	 * 2. the MASTER header row -- the only one `assets/js/table.js` builds
	 *    its column model from (its scan skips both extra rows by class);
	 * 3. the SUBTITLE row (`o4dt-head-sub`) -- the configurable second
	 *    header line, per-column short texts, only when any are stored.
	 *
	 * Rows 1 and 3 are each all-or-nothing: with no groups and no subtitles
	 * the thead is byte-identical to the pre-feature markup, which is the
	 * settings-off contract every conditional block here obeys.
	 */
	public function head( TableDef $table ): string {
		$caster    = $table->caster();
		$structure = Structure::from_settings( $table->settings() );
		$html      = '<thead>';
		// dt#29: deeper than one group row, each master heading names every
		// group above it (`headers`), so the nesting survives into the
		// accessibility tree; with one group row (or none) nothing changes.
		$above = array();
		$html .= $structure->group_levels() > 1 ? $this->head_group_levels( $table, $structure, $above ) : $this->head_groups( $table, $structure );
		$html .= '<tr>';

		foreach ( $table->columns()->visible() as $col ) {
			$attrs = ' data-c="' . esc_attr( $col->key() ) . '"'
				. ' data-priority="' . esc_attr( (string) $col->priority() ) . '"'
				// A fact about the column itself, unconditional like data-c/
				// data-priority above -- NOT gated on is_filterable(), unlike
				// data-filter below. assets/js/table.js's filterControl() reads
				// this to pick the right client-side conversion (and native
				// input type) for a 'range' filter's min/max: a currency
				// column's sort key is integer cents, a date column's is
				// YYYYMMDD, a time column's is seconds-since-midnight -- see
				// that function's own docblock for the defect this closes.
				. ' data-type="' . esc_attr( $col->type() ) . '"';

			if ( ColumnType::CURRENCY === $col->type() ) {
				// ONLY on currency columns, same "no consumer, no attribute"
				// rule data-filter below already follows. table.js's
				// currencyRangeValue() needs the ISO code to pick the right
				// minor-unit multiplier -- Support\Money::to_cents() is the
				// source of truth for that decision (JPY has none; USD has 2)
				// and this is what lets the client mirror it instead of
				// guessing ×100.
				$attrs .= ' data-currency="' . esc_attr( $col->currency() ) . '"';
			}

			if ( $col->is_filterable() ) {
				$attrs .= ' data-filter="' . esc_attr( $col->filter_style() ) . '"';
			}

			if ( $col->is_sortable() ) {
				$attrs .= ' data-sortable="1" aria-sort="none"';

				if ( $caster->is_numeric_sort( $col ) ) {
					$attrs .= ' data-sortable-numeric="1"';
				}
			}

			// The per-column alignment class (dt#17 / P01), ONLY when the
			// admin picked an explicit alignment -- '' (the default) emits
			// nothing, keeping every untouched header byte-identical. The
			// class NAME comes from CellFormat's own whitelist map, never
			// from a submitted string.
			$align_class = $col->format()->align_class();
			if ( '' !== $align_class ) {
				$attrs .= ' class="' . esc_attr( $align_class ) . '"';
			}

			// A pinned column's header carries its pin position (dt#21 /
			// P10), the same attribute its body cells carry -- the one the
			// stylesheet's sticky rule and the script's width measurement
			// both read.
			$fix = $table->fixed_positions()[ $col->key() ] ?? 0;
			if ( $fix > 0 ) {
				$attrs .= ' data-fix="' . esc_attr( (string) $fix ) . '"';
			}
			$attrs .= self::end_pin( $table, $col->key() );

			$label = $col->is_sortable()
				? '<button type="button" class="o4dt-sort">' . esc_html( $col->label() ) . '</button>'
				: esc_html( $col->label() );

			if ( isset( $above[ $col->key() ] ) ) {
				$attrs .= ' headers="' . esc_attr( implode( ' ', $above[ $col->key() ] ) ) . '"';
			}

			$html .= '<th scope="col"' . $attrs . '>' . $label . '</th>';
		}

		$html .= '</tr>';
		$html .= $this->head_sub( $table, $structure );

		return $html . '</thead>';
	}

	/**
	 * The group row: one `<th colspan="N">` per column group, walked in the
	 * table's VISIBLE column order. `colspan` counts the group's visible
	 * columns (a group member hidden later simply stops occupying a slot);
	 * the N itself is always a PHP integer rendered through esc_attr, never
	 * a submitted string. Columns outside every group get an empty
	 * placeholder th, so the row's cell count matches the master row's
	 * however the groups are arranged.
	 *
	 * The carried `data-priority` is the MINIMUM of the group's members'
	 * priorities: the priority responsive tier hides by attribute, and a
	 * group label must stay visible exactly as long as any column under it
	 * does.
	 */
	private function head_groups( TableDef $table, Structure $structure ): string {
		if ( ! $structure->has_groups() ) {
			return '';
		}

		$visible = $table->columns()->visible();
		$cols    = iterator_to_array( $visible );
		if ( array() === $cols ) {
			return '';
		}

		// Each visible column's group index, and each group's minimum
		// member priority + label.
		$of       = array();
		$priority = array();
		$labels   = array();
		foreach ( $structure->groups() as $index => $group ) {
			$labels[ $index ] = $group['label'];
			foreach ( $group['columns'] as $key ) {
				$col = $visible->get( $key );
				if ( null === $col ) {
					continue;
				}
				$of[ $key ]         = $index;
				$priority[ $index ] = isset( $priority[ $index ] ) ? min( $priority[ $index ], $col->priority() ) : $col->priority();
			}
		}
		if ( array() === $of ) {
			return '';
		}

		$html   = '<tr class="o4dt-head-groups">';
		$count  = count( $cols );
		$cursor = 0;
		while ( $cursor < $count ) {
			$col   = $cols[ $cursor ];
			$group = $of[ $col->key() ] ?? null;

			if ( null === $group ) {
				$html .= '<th class="o4dt-group-none"></th>';
				++$cursor;
				continue;
			}

			$span = 0;
			while ( $cursor < $count && ( $of[ $cols[ $cursor ]->key() ] ?? null ) === $group ) {
				++$span;
				++$cursor;
			}

			$html .= '<th class="o4dt-group-span" scope="colgroup"'
				. ' colspan="' . esc_attr( (string) $span ) . '"'
				. ' data-priority="' . esc_attr( (string) $priority[ $group ] ) . '"'
				. '>' . esc_html( $labels[ $group ] ) . '</th>';
		}

		return $html . '</tr>';
	}

	/**
	 * The group rows when there is MORE THAN ONE (dt#29, origin #17 P01 /
	 * #23 P12): one `<tr class="o4dt-head-groups o4dt-head-groups-N">` per
	 * level, the TOP level first, each built exactly like the single group
	 * row (`head_groups()`): one `<th scope="colgroup" colspan>` per run of
	 * a group's visible columns, an empty placeholder `<th>` for every
	 * visible column the level does not group, so every row spans the same
	 * visible columns as the master row. Every class list still carries
	 * `o4dt-head-groups`, which is what `assets/js/table.js`'s column scan
	 * skips -- the master row stays the one column model for sort, filter,
	 * search and the responsive tiers.
	 *
	 * NESTED TABLE SEMANTICS: each group cell carries an `id`, and each
	 * master heading's `headers` attribute (filled into $above, column key =>
	 * ids, top first) names every group that spans it, so assistive
	 * technology announces "H1, Q1, January" for a cell under two group
	 * rows. Ids are unique per render (`wp_unique_id()`), so two embeds of
	 * one table on a page never collide.
	 *
	 * @param array<string,list<string>> $above Filled: column key => the ids of the groups above it.
	 */
	private function head_group_levels( TableDef $table, Structure $structure, array &$above ): string {
		$visible = $table->columns()->visible();
		$cols    = iterator_to_array( $visible );
		if ( array() === $cols ) {
			return '';
		}

		$prefix = wp_unique_id( 'o4dt-' . $table->id() . '-g' );
		$levels = $structure->group_levels();
		$rows   = array();

		for ( $level = $levels; $level >= 1; $level-- ) {
			$of       = array();
			$priority = array();
			$labels   = array();
			foreach ( $structure->groups() as $index => $group ) {
				if ( ( $group['level'] ?? 1 ) !== $level ) {
					continue;
				}
				$labels[ $index ] = $group['label'];
				foreach ( $group['columns'] as $key ) {
					$col = $visible->get( $key );
					if ( null === $col ) {
						continue;
					}
					$of[ $key ]         = $index;
					$priority[ $index ] = isset( $priority[ $index ] ) ? min( $priority[ $index ], $col->priority() ) : $col->priority();
				}
			}

			$html   = '<tr class="o4dt-head-groups o4dt-head-groups-' . esc_attr( (string) $level ) . '">';
			$count  = count( $cols );
			$cursor = 0;
			while ( $cursor < $count ) {
				$group = $of[ $cols[ $cursor ]->key() ] ?? null;
				if ( null === $group ) {
					$html .= '<th class="o4dt-group-none"></th>';
					++$cursor;
					continue;
				}

				$id   = $prefix . '-' . $level . '-' . $group;
				$span = 0;
				while ( $cursor < $count && ( $of[ $cols[ $cursor ]->key() ] ?? null ) === $group ) {
					$above[ $cols[ $cursor ]->key() ][] = $id;
					++$span;
					++$cursor;
				}

				$html .= '<th class="o4dt-group-span" scope="colgroup" id="' . esc_attr( $id ) . '"'
					. ' colspan="' . esc_attr( (string) $span ) . '"'
					. ' data-priority="' . esc_attr( (string) $priority[ $group ] ) . '"'
					. '>' . esc_html( $labels[ $group ] ) . '</th>';
			}
			$rows[] = $html . '</tr>';
		}

		return implode( '', $rows );
	}

	/**
	 * The subtitle row: one `<th>` per visible column carrying the stored
	 * short text ('' for columns without one), with the column's key and
	 * priority so the responsive tiers treat it exactly like the master
	 * header above it. The row is emitted ONLY when at least one subtitle
	 * is stored.
	 */
	private function head_sub( TableDef $table, Structure $structure ): string {
		$subheader = $structure->subheader();
		if ( array() === $subheader ) {
			return '';
		}

		$html = '<tr class="o4dt-head-sub">';
		foreach ( $table->columns()->visible() as $col ) {
			$fix   = $table->fixed_positions()[ $col->key() ] ?? 0;
			$html .= '<th scope="col" data-c="' . esc_attr( $col->key() ) . '"'
				. ' data-priority="' . esc_attr( (string) $col->priority() ) . '"'
				. ( $fix > 0 ? ' data-fix="' . esc_attr( (string) $fix ) . '"' : '' )
				. self::end_pin( $table, $col->key() )
				. '>' . esc_html( $subheader[ $col->key() ] ?? '' ) . '</th>';
		}
		return $html . '</tr>';
	}

	/**
	 * How many rows one merge window may buffer. Rowspans need lookahead --
	 * a run's rowspan count is only known when the run ENDS -- so the merge
	 * render buffers rows in bounded windows and computes exact spans per
	 * window. A run longer than the window renders as consecutive stacked
	 * spans (visually one merged block under the theme's collapsed borders)
	 * instead of growing memory with the run; 500 is RowRepository's own
	 * internal page size, so a window never holds more than one of its
	 * reads.
	 */
	private const MERGE_WINDOW = 500;

	/**
	 * The run machine's pending-rowspan marker: the run's LEAD cell emits
	 * this token as its rowspan while the run is open, and flush_run()
	 * stamps the real count the moment the run ends. Replaced before any
	 * markup leaves this class; the token can never reach a page.
	 */
	private const RUN_PLACEHOLDER = 'o4dt-run-7c31';

	public function body( TableDef $table, int $limit = 0, int $offset = 0, ?EditSurface $edit = null ): string {
		$caster = $table->caster();
		$html   = '<tbody>';

		$merge_key = $this->merge_column( $table );
		// A visitor render never reads a hidden row (dt#23 / P12): omitted from
		// the markup, so view-source has nothing to leak.
		$hidden = $table->hidden_rows()->ids();

		$render = function ( iterable $rows ) use ( $table, $caster, $edit ): string {
			$html = '';
			foreach ( $this->render_rows( $table, is_array( $rows ) ? $rows : iterator_to_array( $rows ), $caster, $edit ) as $markup ) {
				$html .= $markup;
			}
			return $html;
		};

		if ( $limit > 0 ) {
			$html .= $render( $this->rows->page( $table->id(), $table->active_batch_id(), $limit, $offset, $hidden ) );

			return $html . '</tbody>';
		}

		// Client mode: the WHOLE table renders, but rows->stream() is a
		// generator that pages internally (500 at a time) rather than one
		// unbounded SELECT -- see this class's own docblock. The merge run
		// machine renders through the same generator, so the merge never
		// turns the stream back into one unbounded read: its windows buffer
		// at most MERGE_WINDOW rows, and with the merge off there is no
		// buffering at all.
		if ( '' === $merge_key ) {
			$tracker = new RowspanTracker( $table->cell_spans() );
			foreach ( $this->rows->stream( $table->id(), $table->active_batch_id(), $hidden ) as $row ) {
				$markup = $this->row( $table, $row, $caster, $edit, null, $tracker->active() ? $tracker->next( (int) $row['id'] ) : null );
				if ( $tracker->active() && false !== strpos( $markup, '<tr class="o4dt-detail"' ) ) {
					$tracker->end_runs();
				}
				$html .= $markup;
			}

			return $tracker->resolve( $html ) . '</tbody>';
		}

		$buffer = array();
		foreach ( $this->rows->stream( $table->id(), $table->active_batch_id(), $hidden ) as $row ) {
			$buffer[] = $row;
			if ( count( $buffer ) >= self::MERGE_WINDOW ) {
				$html  .= $render( $buffer );
				$buffer = array();
			}
		}
		if ( array() !== $buffer ) {
			$html .= $render( $buffer );
		}

		return $html . '</tbody>';
	}

	/**
	 * The table's ACTIVE merge column -- the one designated key whose
	 * identical adjacent values may render as rowspans -- or '' when the
	 * feature is off: unset, or not a REAL visible column any more (a
	 * since-hidden or deleted column stops merging without a re-save).
	 */
	private function merge_column( TableDef $table ): string {
		// EXPLICIT merged rows win (dt#23 / P12 slice 3): a table carrying
		// TablePress rowspans draws exactly those merges, and the automatic
		// identical-adjacent-values merge is off for it -- two rowspan
		// authorities in one grid would fight over the same cells. (Named
		// limit; the setting is kept and applies again if the merges go.)
		if ( $table->cell_spans()->has_rowspans() ) {
			return '';
		}

		$structure = Structure::from_settings( $table->settings() );
		$key       = $structure->merge_column();
		if ( '' === $key ) {
			return '';
		}
		if ( null === $table->columns()->visible()->get( $key ) ) {
			return '';
		}
		return $key;
	}

	/**
	 * The merge RUN MACHINE: renders an ordered list of rows, turning runs
	 * of IDENTICAL adjacent values in the merge column into one rowspan --
	 * and staying correct even when a row carries a per-row detail drawer.
	 *
	 * Why sequential: a rowspan counts <tr>s, not data rows, and a detail
	 * drawer IS a second <tr> between data rows. A run pre-computed over
	 * the data alone could stretch its span across a drawer. So the
	 * machine renders row by row, holds the open run's markup PENDING (the
	 * lead cell carrying a rowspan placeholder, covered rows emitting no
	 * cell for the merge column), and flushes the run -- stamping the
	 * placeholder with the count it really covered -- the moment the run
	 * ends: a different value, an empty one, the list's end, or the
	 * rendered row itself carrying a drawer (`<tr class="o4dt-detail"` is
	 * this plugin's own drawer contract, the exact markup row_markup()
	 * emits). A drawer ends the run FIRST and spans never cross it; the
	 * merge simply pauses for that row, and the next identical value
	 * starts a fresh run.
	 *
	 * Runs of EMPTY values never merge (nothing to group under), and
	 * values compare after trim() -- the same normalization the display
	 * path applies -- so `$9.99 ` and `$9.99` are one run.
	 *
	 * @param array<int,array<string,mixed>> $rows The rows, in render order.
	 * @return list<string> One `<tr>` (plus any detail `<tr>`) per input row, in order.
	 */
	public function render_rows( TableDef $table, array $rows, TypeCaster $caster, ?EditSurface $edit = null ): array {
		$merge_key   = $this->merge_column( $table );
		$out         = array();
		$run_open    = false;
		$run_value   = '';
		$run_pending = array();
		$tracker     = new RowspanTracker( $table->cell_spans() );

		foreach ( $rows as $row ) {
			$data  = is_array( $row['data'] ?? null ) ? $row['data'] : array();
			$value = trim( (string) ( $data[ $merge_key ] ?? '' ) );

			if ( $run_open && ( '' === $value || $value !== $run_value ) ) {
				$out         = array_merge( $out, self::flush_run( $run_pending ) );
				$run_open    = false;
				$run_pending = array();
			}

			$merge = null;
			if ( '' !== $merge_key ) {
				if ( $run_open && $value === $run_value ) {
					$merge = array(
						'key'     => $merge_key,
						'covered' => true,
					);
				} elseif ( '' !== $value ) {
					$merge = array(
						'key'  => $merge_key,
						'span' => 0, // 0 = the run machine's pending placeholder.
					);
				}
			}

			// $row IS the exact shape page()/stream() yielded -- the wider
			// array<string,mixed> union is the only thing complaining here.
			// @phpstan-ignore-next-line argument.type
			$markup = $this->row( $table, $row, $caster, $edit, $merge, $tracker->active() ? $tracker->next( (int) $row['id'] ) : null );

			if ( $tracker->active() && false !== strpos( $markup, '<tr class="o4dt-detail"' ) ) {
				// A rowspan must never cross a drawer's own <tr>.
				$tracker->end_runs();
			}

			if ( null === $merge ) {
				$out[] = $markup;
				continue;
			}

			if ( isset( $merge['span'] ) ) {
				$run_open    = true;
				$run_value   = $value;
				$run_pending = array( $markup );
			} else {
				$run_pending[] = $markup;
			}

			// A drawer baked into this row ends the run HERE, whatever the
			// data says -- the span must never cross the drawer's <tr>.
			if ( false !== strpos( $markup, '<tr class="o4dt-detail"' ) ) {
				$out         = array_merge( $out, self::flush_run( $run_pending ) );
				$run_open    = false;
				$run_pending = array();
			}
		}

		if ( $run_open ) {
			$out = array_merge( $out, self::flush_run( $run_pending ) );
		}

		if ( $tracker->active() ) {
			$out = array_map( array( $tracker, 'resolve' ), $out );
		}

		return $out;
	}

	/**
	 * Stamps the pending run's lead rowspan with the count it really
	 * covers and hands the run's markup to the output. A single-row run
	 * emits no span attribute at all.
	 *
	 * @param list<string> $pending The run's rendered rows; the first carries the placeholder.
	 * @return list<string>
	 */
	private static function flush_run( array $pending ): array {
		$count = count( $pending );
		$lead  = $pending[0];
		if ( $count > 1 ) {
			$pending[0] = str_replace(
				'rowspan="' . self::RUN_PLACEHOLDER . '"',
				'rowspan="' . (string) $count . '"',
				$lead
			);
			return $pending;
		}
		$pending[0] = str_replace( ' rowspan="' . self::RUN_PLACEHOLDER . '"', '', $lead );
		return $pending;
	}



	/**
	 * @param array{id:int,row_index:int,data:array<string,string|null>,formula_states?:array<string,array{state:string,value:?string,error_code:?string}>} $row
	 * @param TypeCaster $caster
	 * @param EditSurface|null $edit The P01 editing surface for this render, when the actor may edit at all.
	 * @param array{key:string,span?:int,covered?:bool}|null $merge The row's merge-cell role (merged-cells slice), when the render computed spans.
	 * @param array{lead:array<string,string>,omit:array<string,true>}|null $rowspans This row's merged-ROW layout from `RowspanTracker::next()` (dt#23 / P12 slice 3), or null when the table has none.
	 */
	public function row( TableDef $table, array $row, TypeCaster $caster, ?EditSurface $edit = null, ?array $merge = null, ?array $rowspans = null ): string {
		return $this->row_markup( $table, $row, $caster, $edit, true, $merge, $rowspans );
	}

	/**
	 * ONE child row of a parent-child linked table (dt#8 / P08), rendered
	 * through the exact same cell loop as row() -- same escaping, same
	 * data-v sort keys, same typed formatting -- with exactly two possible
	 * differences, both required by where the markup lands:
	 *
	 * - The detail tail NEVER renders. row()'s closing
	 *   `ops404_data_tables_row_detail` pass would append a second `<tr>`
	 *   (the child table's own drawer, or a nested child section should the
	 *   child table carry a link of its own) INSIDE the `<td>` this row
	 *   already sits in. Nested parent-child-child is a named non-goal;
	 *   this flag is the boundary, not an omission.
	 *
	 * - The editing surface is the CALLER's to hand. A child row lives
	 *   inside ANOTHER table's wrapper, so its markers never come from this
	 *   render's own config: Frontend\ChildTables passes the CHILD table's
	 *   own EditSurface when the viewing actor holds it (dt#8's named
	 *   deferral, this slice) and the row then carries the same data-rev /
	 *   data-own-row markers any permitted row carries. With null -- every
	 *   actor the child table itself refuses -- the row is byte-identical
	 *   to the pre-editing render. Whether a write LANDS is still the
	 *   child's own boundary; the markers are affordance, not authority.
	 *
	 * @param array{id:int,row_index:int,data:array<string,string|null>} $row
	 */
	public function child_row( TableDef $table, array $row, TypeCaster $caster, ?EditSurface $edit = null ): string {
		return $this->row_markup( $table, $row, $caster, $edit, false );
	}

	/**
	 * The one row body row() and child_row() share. $with_detail=false must
	 * change NOTHING else: the cell loop, the class filters, the per-cell
	 * attributes are byte-identical, which is what makes a child row
	 * indistinguishable from any other rendered row.
	 *
	 * @param array{id:int,row_index:int,data:array<string,string|null>,formula_states?:array<string,array{state:string,value:?string,error_code:?string}>} $row
	 * @param array{key:string,span?:int,covered?:bool}|null $merge The row's merge-cell role, when the render computed spans.
	 * @param array{lead:array<string,string>,omit:array<string,true>}|null $rowspans This row's merged-ROW layout (dt#23 / P12 slice 3): the tokens its lead cells carry as `rowspan`, and the columns whose cell a lead above already covers.
	 */
	private function row_markup( TableDef $table, array $row, TypeCaster $caster, ?EditSurface $edit, bool $with_detail, ?array $merge = null, ?array $rowspans = null ): string {
		/**
		 * Filters the CSS classes on a rendered row. `Pro\Formatting` answers.
		 *
		 * @param string[] $classes Row classes.
		 * @param array    $row     The row.
		 * @param TableDef $table   The table.
		 */
		$classes = apply_filters( 'ops404_data_tables_row_classes', array(), $row, $table );

		// phpstan-wordpress infers apply_filters()'s return type from array()
		// (its own second argument) and so considers the is_array() check
		// always true -- but that inference trusts every registered callback
		// to behave, which a third-party filter on this plugin's OWN hook is
		// not obliged to do (see TableEditorScreen::tabs() for the identical,
		// already-established precedent). The fallback is real defensive
		// code, not dead code; only the static type is certain, not the
		// runtime value.
		// @phpstan-ignore-next-line ternary.elseUnreachable (see comment above)
		$classes = is_array( $classes ) ? array_map( 'sanitize_html_class', $classes ) : array();

		$attrs = ' data-row="' . esc_attr( (string) $row['id'] ) . '"';
		if ( array() !== $classes ) {
			$attrs .= ' class="' . esc_attr( implode( ' ', $classes ) ) . '"';
		}
		// P01 per-row editing markers (data-rev / data-own-row), ONLY on
		// rows the actor may touch and only when the render carried an
		// EditSurface at all. Every other render emits nothing here.
		if ( null !== $edit ) {
			$attrs .= $edit->row_attributes( $table, $row );
		}

		$html = '<tr' . $attrs . '>';

		// Calculated columns ride in as a per-row `formula_states` map
		// (QueryService merges the verified payload into `data` and the
		// state of every formula cell alongside it). Free tables never
		// carry one: only the Pro engine materializes formula rows, and
		// the free render paths feed rows without the key. Presence of a
		// key in this map is what marks a cell as calculated -- the column
		// definitions themselves carry no formula flag.
		$states = isset( $row['formula_states'] ) ? $row['formula_states'] : array();

		// Merged columns (dt#23 / P12 slice 2): the row's lead cells and the
		// visible cells they cover. Empty -- and free -- for every row of
		// every table that has none.
		$layout = $table->cell_spans()->is_empty() ? array() : self::span_layout( $table, $table->cell_spans()->for_row( (int) $row['id'] ) );

		foreach ( $table->columns()->visible() as $col ) {
			// A covered merge row emits NO cell for the merge column: the
			// run's rowspan owns the slot. Everything else about the row --
			// data, search text, sort key, editing markers -- stays
			// per-row; assets/js/table.js resolves the covered value
			// through the span so search/sort/filter keep working.
			if ( null !== $merge && ! empty( $merge['covered'] ) && $col->key() === $merge['key'] ) {
				continue;
			}
			// A cell a rowspan lead directly above already covers: the lead's
			// rowspan owns the slot (RowspanTracker decided that is safe).
			if ( null !== $rowspans && isset( $rowspans['omit'][ $col->key() ] ) ) {
				continue;
			}
			$rowspan = null !== $merge && isset( $merge['span'] ) && $col->key() === $merge['key']
				? (int) $merge['span']
				: null;
			$state   = $states[ $col->key() ] ?? null;
			$html   .= $this->cell( $table, $col, $row['data'][ $col->key() ] ?? '', $caster, $state, $rowspan, (int) $row['id'], $layout['lead'][ $col->key() ] ?? null, isset( $layout['covered'][ $col->key() ] ), $rowspans['lead'][ $col->key() ] ?? null );
		}

		/**
		 * Filters a row's master-detail panel. `Pro\MasterDetail` answers --
		 * and Frontend\ChildTables appends a parent-child linked table's
		 * section here (dt#8 / P08), behind the same disclosure. A child
		 * row (child_row() above) never reaches this pass: a drawer inside
		 * a drawer's <td> would be broken markup, and nesting is a named
		 * non-goal.
		 *
		 * @param string   $html  Detail markup.
		 * @param array    $row   The row.
		 * @param TableDef $table The table.
		 */
		/** @var mixed $detail Any plugin may return anything from a filter. */
		$detail = $with_detail ? apply_filters( 'ops404_data_tables_row_detail', '', $row, $table ) : '';

		if ( is_string( $detail ) && '' !== $detail ) {
			$html .= '</tr><tr class="o4dt-detail" hidden><td colspan="' . esc_attr( (string) $table->columns()->visible()->count() ) . '">' . wp_kses_post( $detail ) . '</td>';
		}

		return $html . '</tr>';
	}

	/**
	 * One row's merged-column layout (dt#23 / P12 slice 2): which VISIBLE
	 * cells are leads, with the width they really render at, and which
	 * visible cells they cover.
	 *
	 * A span counts columns in the table's FULL column order, but only the
	 * visible ones occupy a slot, so a lead's rendered `colspan` is 1 plus its
	 * visible covered columns: hiding a covered column shrinks the span
	 * instead of leaving a gap. A span whose LEAD column is hidden is not
	 * honored at all -- its covered cells render as the ordinary (empty)
	 * cells they are, since the value that should stretch over them is not
	 * on screen. Spans never overlap: a span stops before the next lead in
	 * the same row.
	 *
	 * A merged BLOCK's row (dt#23 / P12 slice 4) lays out exactly like a
	 * colspan: its lead-column entry -- the block lead, or a covered cell in
	 * the lead's column -- carries the block's width `c`, so every row of the
	 * block stretches its own cell across the block's columns and keeps the
	 * cells beside it hidden. Whether that stretched cell is drawn at all, or
	 * a lead above already covers it, is `RowspanTracker`'s decision; this
	 * layout is the same either way, which is what lets a broken run split
	 * into per-row stretched cells with no gap.
	 *
	 * @param array<string,int|array{r?:int,of?:int,c?:int}> $row_spans Column key => entry, from `CellSpans::for_row()`; entries one column wide (a plain rowspan lead or covered cell) take no part here.
	 * @return array{lead?:array<string,int>,covered?:array<string,true>}
	 */
	private static function span_layout( TableDef $table, array $row_spans ): array {
		if ( array() === $row_spans ) {
			return array();
		}

		$keys    = $table->columns()->keys();
		$visible = array_flip( $table->columns()->visible()->keys() );
		$lead    = array();
		$covered = array();

		foreach ( $row_spans as $lead_key => $entry ) {
			// Only entries wider than one column lay out here: colspan leads
			// and block entries. A plain rowspan entry is RowspanTracker's.
			$span = CellSpans::columns_of( $entry );
			if ( $span < 2 ) {
				continue;
			}

			$found = array_search( $lead_key, $keys, true );

			if ( false === $found || ! isset( $visible[ $lead_key ] ) ) {
				continue;
			}

			$start = (int) $found;

			$width = 1;
			$last  = min( count( $keys ) - 1, $start + $span - 1 );

			for ( $at = $start + 1; $at <= $last; $at++ ) {
				if ( isset( $row_spans[ $keys[ $at ] ] ) ) {
					break;
				}

				if ( isset( $visible[ $keys[ $at ] ] ) ) {
					$covered[ $keys[ $at ] ] = true;
					++$width;
				}
			}

			if ( $width > 1 ) {
				$lead[ $lead_key ] = $width;
			}
		}

		return array(
			'lead'    => $lead,
			'covered' => $covered,
		);
	}

	/**
	 * @param array{state:string,value:?string,error_code:?string}|null $state The calculated cell's state, when the column is a materialized formula output.
	 * @param int|null $rowspan The merged run's row count, when this cell OPENS a merge run (merged-cells slice). Always a PHP integer -- computed by merge_spans(), never parsed from input -- and emitted only when it can change the grid (2+).
	 * @param int $row_id The cell's row id (P01 per-cell slice), the per-cell style override map's key. Defaults to 0 -- "no row in hand", a synthetic caller -- which can never match an override (row ids start at 1), so such a caller renders exactly what it always has.
	 * @param int|null $colspan The rendered width of a merged-column LEAD cell (dt#23 / P12 slice 2), emitted only at 2+.
	 * @param string|null $rowspan_token The placeholder a merged-ROW lead (dt#23 / P12 slice 3) carries as its `rowspan` until `RowspanTracker::resolve()` swaps in the run's real length, or removes it for a run of one.
	 * @param bool $covered Whether a merged-column lead to the left covers this cell: it stays in the row -- empty, `data-c` intact, so the client index and sort see the cells they always did -- but hidden.
	 */
	public function cell( TableDef $table, ColumnDef $col, string $raw, TypeCaster $caster, ?array $state = null, ?int $rowspan = null, int $row_id = 0, ?int $colspan = null, bool $covered = false, ?string $rowspan_token = null ): string {
		/*
		 * `data-priority` belongs on the CELL as well as the header.
		 *
		 * `head()` emits it on the `<th>`, and table.css hides by attribute:
		 *
		 *   .o4dt-wrap[data-responsive="priority"] [data-priority="2"] { display: none; }
		 *
		 * With the attribute on headers only, that rule hid the HEADER ROW and
		 * left every data cell in place -- so on a narrow viewport the table
		 * lost its column headings and got no narrower. That is the SHIPPED
		 * DEFAULT: `responsive = priority`, every column at priority 2, so a
		 * three-column table embedded with no configuration at all becomes an
		 * unlabelled grid of values on any phone under 600px.
		 *
		 * Nothing filled the gap client-side either: table.js copies only the
		 * label onto each cell, and applyResponsive() handles only the
		 * `scroll` mode's wrapper.
		 */
		$attrs = ' data-c="' . esc_attr( $col->key() ) . '"';

		// A covered cell shows -- and CARRIES -- nothing (dt#23 / P12 slice 2):
		// whatever text is stored under a merge is neither displayed nor
		// emitted, so it cannot leak through view-source, and the client
		// index (which reads this cell) agrees with what the visitor sees.
		// Imports leave covered cells empty anyway; this rule is what keeps
		// a cell typed into later, in the admin grid, from doing otherwise.
		if ( $covered ) {
			$raw = '';
		}

		/*
		 * Only when it can actually change what the browser does.
		 *
		 * Priority 1 is never hidden -- it is the default, and no stylesheet
		 * rule targets it -- so emitting it on every cell of every default
		 * table buys nothing and costs real bytes. Measured: it took the
		 * marginal cost of a six-column row from 210 to 319, a 52% increase,
		 * which is exactly the drift `RenderWeightTest` was written to catch
		 * ("one more per-cell data attribute, say") and which would have made
		 * readme.txt's page-weight guidance -- 200 KB per 1,000 rows, 2 MB per
		 * 10,000 -- wrong for every table on the shipped default.
		 *
		 * A deprioritised column still carries it, which is what makes the
		 * responsive tier work: the CSS hides by attribute, so the cells need
		 * it wherever a rule can match. Headers keep it unconditionally --
		 * there is one header row, its weight is irrelevant, and e2e asserts
		 * against it.
		 */
		if ( 1 !== $col->priority() ) {
			$attrs .= ' data-priority="' . esc_attr( (string) $col->priority() ) . '"';
		}

		// The pin position of a fixed column (dt#21 / P10): ONLY on a pinned
		// column's cells, so a table without the layout pays no per-cell
		// bytes (RenderWeightTest's contract).
		$fix = $table->fixed_positions()[ $col->key() ] ?? 0;
		if ( $fix > 0 ) {
			$attrs .= ' data-fix="' . esc_attr( (string) $fix ) . '"';
		}
		$attrs .= self::end_pin( $table, $col->key() );

		// The merge span's own attribute: the run machine's pending
		// placeholder while a run is open (replaced by flush_run() before
		// anything is returned), and the final count can never be the dead
		// rowspan="1" -- a single-row run emits no attribute at all.
		if ( null !== $rowspan && 0 === $rowspan ) {
			$attrs .= ' rowspan="' . self::RUN_PLACEHOLDER . '"';
		} elseif ( null !== $rowspan && $rowspan > 1 ) {
			$attrs .= ' rowspan="' . esc_attr( (string) $rowspan ) . '"';
		}

		if ( null !== $colspan && $colspan > 1 ) {
			$attrs .= ' colspan="' . esc_attr( (string) $colspan ) . '"';
		}

		if ( null !== $rowspan_token ) {
			$attrs .= ' rowspan="' . esc_attr( $rowspan_token ) . '"';
		}

		if ( null !== $state ) {
			/*
			 * A calculated cell arrives already normalized by the formula
			 * engine at its column's own precision (0-12 decimals). Sending
			 * it through TypeCaster would reinterpret it under the
			 * PRESENTATION type's rules: a currency cell, formatted from
			 * integer cents at the currency's minor units, would silently
			 * round a four-decimal calculation back to two -- so the
			 * materialized bytes ARE the display, escaped, and no derived
			 * sort key is offered (public calculated tables sort server
			 * side).
			 *
			 * `null` and `error` cells render empty but keep their state on
			 * the element (`data-fs`). An empty calculated cell and an empty
			 * physical one are indistinguishable in text, and the state is
			 * the one fact separating a computed "no value" from a closed
			 * error; a `value` cell carries no attribute, keeping the
			 * per-cell weight of the happy path unchanged.
			 */
			$cell_state = $state['state'];
			if ( 'value' !== $cell_state ) {
				$attrs .= ' data-fs="' . esc_attr( $cell_state ) . '"';
			}
		} else {
			$display  = $caster->display( $col, $raw );
			$sort_key = $caster->sort_key( $col, $raw );

			// The whole point: only carry the sort key when it conveys
			// information the client cannot already derive by case-folding the
			// visible text. See this class's own docblock and same_ignoring_case()
			// below for why this is a case-INSENSITIVE comparison, not a raw
			// string inequality (task-8-brief.md's known finding 1).
			//
			// A star-rated number column (CellFormat's `rating`) always
			// carries it: its value text sits inside the rating span, and
			// table.js's inline/grid editors seed a number input from data-v
			// (editSeedValue()), never from a nested element's text. Only
			// rated columns change; every other cell keeps this exact rule.
			if ( $col->format()->rating_max() > 0 || ! self::same_ignoring_case( $sort_key, $display ) ) {
				$attrs .= ' data-v="' . esc_attr( $sort_key ) . '"';
			}
		}

		/**
		 * Filters the CSS classes on a rendered cell. `Pro\Formatting` answers.
		 *
		 * @param string[]  $classes Cell classes.
		 * @param ColumnDef $col     The column.
		 * @param string    $raw     The raw cell value.
		 * @param TableDef  $table   The table.
		 */
		$classes = apply_filters( 'ops404_data_tables_cell_classes', array(), $col, $raw, $table );

		// Same phpstan-wordpress false positive as row() above, same fix.
		// @phpstan-ignore-next-line ternary.elseUnreachable (see row()'s comment above)
		$classes = is_array( $classes ) ? array_map( 'sanitize_html_class', $classes ) : array();

		// The per-column alignment class (dt#17 / P01), the same whitelist
		// name the header above carries, merged AFTER the cell-classes
		// filter (whose contract this feature does not touch). Emitted ONLY
		// for an explicitly configured column, so an unformatted table's
		// cells stay byte-identical.
		$align_class = $col->format()->align_class();
		if ( '' !== $align_class ) {
			$classes[] = $align_class;
		}

		// The conditional-formatting class (P01), the same closed-map naming
		// discipline as the alignment class directly above. Evaluated HERE
		// at the display seam -- on the typed value, through the column's
		// own caster, server-side, in BOTH render modes (this cell loop is
		// the one the client-mode render and the server-mode page route
		// share; the client never evaluates a rule). Classes are ADDITIVE:
		// a rule matches or it does not, and a table without rules takes
		// exactly the pre-feature branch. Calculated cells are excluded --
		// rules on formula columns are a named non-goal of this slice -- so
		// the materialized-value contract stays untouched.
		//
		// Since the per-cell slice, the evaluation goes through
		// cell_style_class(), the full precedence resolver: a hand-painted
		// override for THIS row id replaces the rules' paint for this one
		// cell, and a cell with no override answers exactly what the rule
		// path always answered (byte-identical when no override exists).
		if ( null === $state ) {
			$conditional_class = $caster->cell_style_class( $col, $row_id, $raw );
			if ( '' !== $conditional_class ) {
				$classes[] = $conditional_class;
			}
		}

		if ( $covered ) {
			// A covered cell is not a different cell, just an unseen one: the
			// `hidden` attribute for assistive tech and the UA, the class for
			// table.css, whose collapse mode would otherwise turn every td
			// back into a visible block.
			$classes[] = 'o4dt-covered';
			$attrs    .= ' hidden';
		}

		if ( array() !== $classes ) {
			$attrs .= ' class="' . esc_attr( implode( ' ', $classes ) ) . '"';
		}

		/**
		 * Filters which columns are editable on the front end.
		 * `Pro\FrontEndEditing` answers.
		 *
		 * @param string[] $columns Editable column keys.
		 * @param TableDef $table   The table.
		 */
		/** @var mixed $editable Any plugin may return anything from a filter. */
		$editable = apply_filters( 'ops404_data_tables_editable_columns', array(), $table );

		if ( is_array( $editable ) && in_array( $col->key(), $editable, true ) ) {
			$attrs .= ' data-editable="1"';
		}

		// Calculated cells: the materialized bytes for a value, nothing for
		// null/error -- the `data-fs` attribute carries their state.
		$content = null !== $state
			? ( 'value' === $state['state'] ? esc_html( $raw ) : '' )
			: $caster->html( $col, $raw );

		return '<td' . $attrs . '>' . $content . '</td>';
	}

	/**
	 * An end-pinned column's mark (dt#29): ` data-fix-end="N"`, N = 1 at
	 * the end edge, ONLY on a pinned column's cells -- so a table without
	 * end pins pays no per-cell bytes (RenderWeightTest's contract).
	 */
	private static function end_pin( TableDef $table, string $key ): string {
		$end = $table->fixed_end_positions()[ $key ] ?? 0;

		return $end > 0 ? ' data-fix-end="' . esc_attr( (string) $end ) . '"' : '';
	}

	/**
	 * Both pin marks for a footer cell (dt#29), so the footer row keeps its
	 * label and sums in line with pinned columns while the table scrolls
	 * sideways. Empty for an unpinned column.
	 */
	private static function foot_pins( TableDef $table, string $key ): string {
		$fix = $table->fixed_positions()[ $key ] ?? 0;

		return ( $fix > 0 ? ' data-fix="' . esc_attr( (string) $fix ) . '"' : '' ) . self::end_pin( $table, $key );
	}

	/**
	 * The footer row (the merged-cells slice): an optional free-text label
	 * in the first visible column and optional per-column sums for the
	 * table's number/currency columns -- the quantity family only
	 * (`Structure::is_sumable()`; date and time sort numerically but are
	 * not amounts).
	 *
	 * SUMS ARE SCOPED, AND THE ROW SAYS WHICH. In client mode (and the
	 * server-mode FIRST render, where no visitor filter exists yet) the sum
	 * covers the WHOLE table, computed here through one extra bounded
	 * streaming pass -- an extra read only for tables that switched the
	 * sums switch on. Once a server-mode visitor filters or searches, every
	 * fetched page response carries recomputed sums over the CURRENT
	 * filtered set (PageController's additive `footer` key) and
	 * assets/js/table.js updates the cells in place. The scope note in the
	 * label cell names which of the two a visitor is looking at, so a
	 * footer can never silently misstate what it sums.
	 *
	 * Display-only, like every structure setting: the export writers never
	 * call this, so a footer can never leak into a file or a clipboard.
	 *
	 * @param array<string,string>|null $sums Precomputed sums keyed by column key; null computes them from the stored rows (whole table).
	 */
	public function foot( TableDef $table, ?array $sums = null ): string {
		$structure = Structure::from_settings( $table->settings() );
		if ( '' === $structure->footer_label() && ! $structure->footer_sums() ) {
			return '';
		}

		$visible  = $table->columns()->visible();
		$columns  = iterator_to_array( $visible );
		$sum_keys = $structure->sum_keys( $columns );
		if ( '' === $structure->footer_label() && array() === $sum_keys ) {
			return '';
		}

		if ( null === $sums && array() !== $sum_keys ) {
			$accumulator = new CellSums(
				array_values(
					array_filter(
						$columns,
						static function ( ColumnDef $col ) use ( $sum_keys ): bool {
							return in_array( $col->key(), $sum_keys, true );
						}
					)
				)
			);
			// A footer total adds up only what the visitor can see (dt#23 / P12).
			$hidden = $table->hidden_rows()->ids();
			foreach ( $this->rows->stream( $table->id(), $table->active_batch_id(), $hidden ) as $row ) {
				// The accumulator re-checks is_array internally; the static
				// shape says the key always exists, the runtime guard costs
				// nothing and keeps a corrupted generator honest.
				// @phpstan-ignore-next-line function.alreadyNarrowedType, nullCoalesce.offset (RowRepository's stream shape is trusted; the accumulator defends anyway)
				$accumulator->add_row( is_array( $row['data'] ?? null ) ? $row['data'] : array() );
			}
			$sums = $accumulator->display();
		}

		/*
		 * The scope note: what the numbers next to it are a statement about.
		 * In server mode the FIRST render already says "matching rows" --
		 * from that point on every fetched page recomputes the sums over
		 * the visitor's filtered set, so the label never lies.
		 */
		$scope = 'server' === self::mode( $table )
			? __( 'sums cover the matching rows', '404ops-data-tables' )
			: __( 'sums cover the whole table', '404ops-data-tables' );

		$html = '<tfoot><tr class="o4dt-foot">';
		$open = true;
		foreach ( $columns as $col ) {
			if ( $open ) {
				$open  = false;
				$label = esc_html( $structure->footer_label() );
				if ( array() !== $sum_keys ) {
					$label .= ( '' !== $label ? ' ' : '' ) . '<span class="o4dt-foot-scope">(' . esc_html( $scope ) . ')</span>';
				}
				$html .= '<td scope="row" class="o4dt-foot-label"' . self::foot_pins( $table, $col->key() ) . '>' . $label . '</td>';
				continue;
			}
			if ( in_array( $col->key(), $sum_keys, true ) ) {
				$html .= '<td data-c="' . esc_attr( $col->key() ) . '" class="o4dt-foot-sum"' . self::foot_pins( $table, $col->key() ) . '>' . esc_html( $sums[ $col->key() ] ?? '' ) . '</td>';
				continue;
			}
			$html .= '<td' . self::foot_pins( $table, $col->key() ) . '></td>';
		}

		return $html . '</tr></tfoot>';
	}

	/**
	 * Unicode-aware case fold. Matches `TypeCaster::lower()`'s own
	 * `function_exists()` guard for consistency, even though `ext-mbstring`
	 * is a required extension for this plugin (see `composer.json`).
	 */
	private static function same_ignoring_case( string $a, string $b ): bool {
		return self::fold( $a ) === self::fold( $b );
	}

	private static function fold( string $value ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}
}
