<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Table\ChildAggregate;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The detail BODY template (dt#8 remainder / P08, "rich detail templates"):
 * an admin-authored layout for what a row's detail shows --
 * `<p>Order {c1} for {c2}</p>{children}` -- substituted with the row's own
 * values. It is the body-sized sibling of DetailTitle, and it inherits that
 * class's posture, tightened where a body has more room to go wrong.
 * docs/detail-templates.md is the contract; this docblock is why the code
 * looks the way it does.
 *
 * ONE CLOSED GRAMMAR, PARSED BEFORE ANYTHING IS SUBSTITUTED. The template is
 * split into literal segments and placeholders first (parse()), and the
 * output is built segment by segment -- a substituted value is appended to
 * the output and NEVER handed back to the parser. A cell that contains
 * `{c2}`, `{children}` or `{/?c3}` therefore renders as that text; there is
 * no second pass for it to expand in, and no value can open or close a
 * section. The tokens are exactly:
 *
 *   {c3}                the cell as TYPED HTML (TypeCaster::html(): URL ->
 *                       nofollow link, Image -> img, Email -> antispambot
 *                       link, everything else esc_html() of the display
 *                       string);
 *   {c3|text}           the cell as esc_html( display() ) -- no link, no image;
 *   {c3:label}          the column's LABEL, escaped (the key stays the
 *                       identifier: labels are text, never a lookup);
 *   {children}          the linked child section, once (default: after the
 *                       template);
 *   {children.count}    how many child rows the detail lists;
 *   {children.sum:c4}   sum / avg / min / max of one VISIBLE number or
 *                       currency column of the linked CHILD table over the
 *                       listed rows, exact (Table\ChildAggregate);
 *   {?c3}...{/?c3}      the inner block only when c3 has a value;
 *   {!c3}...{/!c3}      the inner block only when it has none;
 *   {?children}...      the inner block only when the row has linked rows
 *                       ({!children} only when it has none) -- and NEITHER on
 *                       a table with no live child link.
 *
 * There is no raw form, no loop, no filter, no shortcode -- and never
 * do_shortcode(). A token that looks like a placeholder but is not one of
 * these forms (`{c3|raw}`, `{c3:width}`) is refused at save and renders
 * NOTHING at render; the key is never echoed to a visitor.
 *
 * SECTIONS ARE STRUCTURE, CHECKED AT SAVE. Sections must nest properly with
 * each other AND with the template's own tags (`<p>{?c3}x</p>{/?c3}` is
 * refused: a hidden section would otherwise leave half an element behind),
 * every section must close, and nesting is bounded (MAX_DEPTH). A stored
 * body that fails the check -- only reachable by hand-editing the option --
 * renders nothing at all, never a half-structured guess.
 *
 * LITERAL HTML IS STRUCTURAL ONLY. Every literal segment passes through
 * wp_kses() with a PRIVATE allowlist (TAGS below -- no a, img, style, id,
 * data-*, on*, iframe, form or script) that allows a single attribute,
 * `class`, whose tokens are then filtered to the `o4dt-tpl-` layout set
 * (CLASSES). Because each segment is cleaned separately, a placeholder can
 * never sit INSIDE a tag: `<div class="{c1}">` cleans to text, and a cell
 * value can only ever reach markup as element text or through the caster's
 * own esc_url()/esc_attr() paths. Links and images exist in a template only
 * as URL and Image columns. The cleaned string is balanced
 * (force_balance_tags) so an unclosed `<table>` cannot swallow the row's
 * closing markup, and both steps run at SAVE (sanitize()) and again at
 * RENDER (skeleton()) -- a hand-edited option or an import is held to the
 * same allowlist. Privileged administrators get no exemption: unfiltered_html
 * or not, the allowlist is the same.
 *
 * VARIANTS ARE CHOSEN BY VALUE, NEVER BY ROW ID. A table may store up to
 * MAX_VARIANTS alternative bodies, each "when column X is V" (or "when the
 * site language is L"); the first match wins, otherwise the default body.
 * Row ids are re-minted by a source refresh, so a per-ROW override would
 * silently detach on the next sync; a value rule survives every refresh and
 * means the same thing to the next row that arrives with that value. Each
 * variant body is the same grammar through the same sanitize()/render path.
 *
 * SCOPE IS EVERY COLUMN, hidden ones included. Naming `{c3}` in a template is
 * an explicit admin act, and the detail is where hidden columns already
 * surface in this plugin (Pro's drawer). That is a decision recorded for the
 * owner in the contract doc, not an accident. A key that does not exist at
 * SAVE refuses the whole field (sanitize() answers null; the handler stores
 * '' and names the key in a notice). A key deleted AFTER save renders as ''.
 * The CHILD side follows the child table's own visibility: an aggregate may
 * name only a child column the child section itself would show.
 *
 * ROWS ARE ALREADY GATED. render() takes a row that has passed the hidden-row
 * gates of whichever entry point produced it (Renderer's row loop, the
 * child-rows route, the detail page, the preview action). The template
 * widens no reach: it substitutes what the row it was handed contains, and
 * its child aggregates read exactly the rows the child section lists
 * (ChildTables::matches(): the child's live batch, its hidden rows excluded).
 *
 * ONE RENDERER. render()/render_template()/compose() are the only place a
 * value is substituted; the inline drawer, the modal (which borrows the
 * drawer), the server-mode fetch, the full-view page and the editor's
 * preview all call them. There is no client-side copy of the grammar: the
 * editor's no-code builder WRITES template text and the server previews it.
 *
 * @since 3.14.0
 */
final class DetailTemplate {

	/**
	 * The hard bound on a stored template, in BYTES (mb_strcut, so a multibyte
	 * character is never split). A body renders once per expanded row; the
	 * bound keeps that cost constant and keeps a crafted submission from
	 * growing the settings array (DetailTitle::MAX_LENGTH's stance). Applied at
	 * save AND at read -- to the default body and to each variant's.
	 */
	public const MAX_BODY = 4000;

	/** The most variant bodies one table stores (each bounded by MAX_BODY). */
	public const MAX_VARIANTS = 4;

	/** The bound on a variant's match value, in characters. */
	public const MAX_VARIANT_VALUE = 200;

	/** The deepest a section may nest inside other sections. */
	public const MAX_DEPTH = 8;

	/** The variant selector that matches the request's language instead of a column. */
	public const LOCALE = '@locale';

	/** The one section token. */
	public const CHILDREN = 'children';

	/**
	 * The structural tags a literal may use. Deliberately no `a`, `img`,
	 * `style` or `form`: see the class docblock.
	 */
	public const TAGS = array( 'div', 'p', 'span', 'strong', 'em', 'br', 'hr', 'h3', 'h4', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'table', 'tr', 'td', 'th' );

	/** The layout classes a `class` attribute may carry; every other token is dropped. */
	public const CLASSES = array( 'o4dt-tpl-cols-2', 'o4dt-tpl-cols-3', 'o4dt-tpl-card', 'o4dt-tpl-lead', 'o4dt-tpl-muted' );

	/** The wrapper every rendered template sits in (the stylesheet's hook and the tests'). */
	public const WRAPPER_CLASS = 'o4dt-detail-template';

	/** The tags that never close (they take no part in section nesting). */
	private const VOID_TAGS = array( 'br', 'hr' );

	/**
	 * Anything that LOOKS like a placeholder, so an unknown form is a named
	 * thing (a `bad` segment) instead of literal text that would echo the
	 * key: an optional section sigil (`?`, `!`, `/?`, `/!`), a key in
	 * DetailTitle::PLACEHOLDER's alphabet, and optional `.member`, `:arg` and
	 * `|modifier` parts. Braces around anything else (`{}`, `{two words}`)
	 * stay literal text.
	 */
	private const TOKEN = '/(\{(?:[?!]|\/[?!])?[a-zA-Z0-9_\-]+(?:\.[a-zA-Z0-9_\-]*)?(?::[a-zA-Z0-9_\-]*)?(?:\|[a-zA-Z0-9_\-]*)?\})/';

	/** The per-user, per-table flash a refused save leaves for the next editor render. */
	private const FLASH_PREFIX = 'ops404_data_tables_dtpl_flash_';

	/** @var array<string,array{segments:list<array{type:string,value:string,text:bool,raw:string,mode:string,func:string,arg:string}>,structure:array<string,string>}> Cleaned segments by body hash -- one clean per body per request, not per row. */
	private static array $skeletons = array();

	/** @var string|null The per-process children-slot marker. */
	private static ?string $slot = null;

	/** @var string|null The per-process "children named but hidden by a section" marker. */
	private static ?string $skipped = null;

	public function register(): void {
		// Between Pro's hidden-fields drawer (10) and ChildTables (20): the
		// template replaces the drawer's list and the child section then
		// lands in (or after) it.
		add_filter( 'ops404_data_tables_row_detail', array( $this, 'filter_row_detail' ), 15, 3 );
		// After ChildTables: whatever slot marker nothing consumed (no link,
		// server mode, a broken link) is removed.
		add_filter( 'ops404_data_tables_row_detail', array( $this, 'strip_slot' ), 25, 1 );
	}

	/**
	 * The client-mode listener (inline drawer and modal, both of which read
	 * this markup) and the full-view page's. Server-mode tables skip the
	 * baked pass -- their drawer is fetched fresh from
	 * ChildTablesController, which renders the SAME template -- except on the
	 * dedicated page, which composes through the filter for every mode.
	 *
	 * A table with no template pays one array read per row and returns its
	 * input untouched: byte-identical to before this feature existed.
	 *
	 * The `has_children` trigger mode applies to a templated drawer too: a
	 * row with no linked child rows gets NO inline drawer (the template
	 * stands down here exactly as ChildTables' section does at priority 20),
	 * so "Only on rows with linked children" never leaves a drawer behind
	 * that no free control can open. The full-view page is unaffected: it
	 * shows the template for any row it serves.
	 *
	 * @param string                           $html  Detail markup so far.
	 * @param array<string,mixed>              $row   The row (already through the hidden-row gates).
	 * @param TableDef                         $table The table being rendered.
	 */
	public function filter_row_detail( string $html, array $row, TableDef $table ): string {
		if ( '' === self::body( $table ) || ! self::active( $table ) ) {
			return $html;
		}

		if ( 'server' === Renderer::mode( $table ) && ! DetailDestinations::rendering_page() ) {
			return $html;
		}

		if ( ! DetailDestinations::rendering_page() && DetailDestinations::TRIGGER_HAS_CHILDREN === DetailDestinations::trigger_when( $table ) ) {
			$linked = ChildTables::matches( $table, $row );
			if ( null !== $linked && array() === $linked['rows'] ) {
				return $html;
			}
		}

		return self::without_pro_list( $html ) . self::render( $table, $row );
	}

	/** Removes an unconsumed children-slot (or skipped-children) marker. */
	public function strip_slot( string $html ): string {
		if ( false !== strpos( $html, self::children_slot() ) ) {
			$html = str_replace( self::children_slot(), '', $html );
		}

		return false === strpos( $html, self::children_skipped() ) ? $html : str_replace( self::children_skipped(), '', $html );
	}

	/**
	 * The unforgeable placeholder render() leaves where `{children}` sits when
	 * the caller has no section to hand it: ChildTables swaps it for the
	 * section at priority 20. An HTML comment carrying a per-process random
	 * token; every value render() substitutes is escaped (a `<` never
	 * survives), so no cell can contain it, and the token is not guessable
	 * anyway.
	 */
	public static function children_slot(): string {
		if ( null === self::$slot ) {
			self::$slot = '<!--o4dt-children-' . bin2hex( random_bytes( 8 ) ) . '-->';
		}

		return self::$slot;
	}

	/**
	 * The marker render() leaves when the template NAMES `{children}` but
	 * every `{children}` it names sits in a section that did not render
	 * (`{?children}<h4>Orders</h4>{children}{/?children}` on a childless
	 * row): ChildTables then places no section at all -- not after the
	 * template either -- because the admin positioned it and hid it. Same
	 * unforgeable shape as children_slot().
	 */
	public static function children_skipped(): string {
		if ( null === self::$skipped ) {
			self::$skipped = '<!--o4dt-children-hidden-' . bin2hex( random_bytes( 8 ) ) . '-->';
		}

		return self::$skipped;
	}

	/** The stored body, defensively typed and re-bounded. */
	public static function body( TableDef $table ): string {
		$stored = $table->setting( 'child_detail' );
		$body   = is_array( $stored ) && isset( $stored['body'] ) && is_string( $stored['body'] ) ? $stored['body'] : '';

		return self::bound( $body );
	}

	/**
	 * The stored variants, defensively typed and re-bounded: at most
	 * MAX_VARIANTS entries, each a non-empty selector, a bounded value and a
	 * bounded non-empty body. A malformed entry is skipped, never fatal.
	 *
	 * @return list<array{column:string,value:string,body:string}>
	 */
	public static function variants( TableDef $table ): array {
		$stored = $table->setting( 'child_detail' );
		$list   = is_array( $stored ) && isset( $stored['variants'] ) && is_array( $stored['variants'] ) ? $stored['variants'] : array();

		return self::normalize_variants( $list );
	}

	/**
	 * @param array<mixed> $entries Raw variant entries.
	 * @return list<array{column:string,value:string,body:string}>
	 */
	private static function normalize_variants( array $entries ): array {
		$out = array();
		foreach ( $entries as $entry ) {
			if ( count( $out ) >= self::MAX_VARIANTS ) {
				break;
			}
			if ( ! is_array( $entry ) || ! isset( $entry['column'], $entry['value'], $entry['body'] ) || ! is_string( $entry['column'] ) || ! is_scalar( $entry['value'] ) || ! is_string( $entry['body'] ) ) {
				continue;
			}
			$column = $entry['column'];
			$value  = mb_substr( trim( (string) $entry['value'] ), 0, self::MAX_VARIANT_VALUE );
			$body   = self::bound( $entry['body'] );
			if ( '' === $column || '' === $value || '' === trim( $body ) ) {
				continue;
			}
			$out[] = array(
				'column' => $column,
				'value'  => $value,
				'body'   => $body,
			);
		}

		return $out;
	}

	/**
	 * Whether a template will be DELIVERED for this table -- which, since the
	 * template-only slice (dt#8 remainder / P08), is simply "a default body is
	 * stored". Variants refine a template; they never create one, so a table
	 * whose default body is empty shows no template to any row (the editor
	 * says so beside the variants).
	 *
	 * Every mode has a transport for it, with or without a linked child:
	 *
	 * - client mode bakes it into each row's drawer (the priority-15
	 *   listener), and table.js gives the drawer the free disclosure control
	 *   (the wrapper's `data-children` flag, or `data-detail-template` on a
	 *   table with no live link -- see standalone());
	 * - server mode fetches it per expansion from the children route, which
	 *   answers a template-only table too (ChildTablesController::serve());
	 * - the full-view page composes it through the filter in every mode.
	 *
	 * Pro's drawer defers to this answer (DetailRows::filter_row_detail()), so
	 * a stored template replaces the hidden-fields list everywhere -- never
	 * beside it, never in one mode and not another.
	 */
	public static function active( TableDef $table ): bool {
		return '' !== trim( self::body( $table ) );
	}

	/**
	 * A TEMPLATE-ONLY table: a template is delivered and there is no LIVE
	 * child link (none configured, or one that broke). The wrapper flag
	 * table.js keys the free disclosure control on, and the one predicate
	 * every "no link" relaxation reads, so the client flag, the server-mode
	 * fetch and the full-view page agree on which tables are standalone.
	 */
	public static function standalone( TableDef $table, ?TableRepository $tables = null ): bool {
		return self::active( $table ) && null === ChildTables::link( $table, $tables ?? new TableRepository() );
	}

	/**
	 * Which body renders for this row: the first variant whose rule the row
	 * meets, otherwise the default body. `index` is 0 for the default and
	 * N for variant N (1-based, as the editor numbers them) -- the preview
	 * reports it so the admin sees WHICH body applied.
	 *
	 * @param array<string,mixed> $row A row shape.
	 * @return array{index:int,body:string}
	 */
	public static function select( TableDef $table, array $row ): array {
		return self::select_from( self::body( $table ), self::variants( $table ), $table, $row );
	}

	/**
	 * select() over an explicit body and variant list -- the seam the
	 * editor's preview shares with every real destination.
	 *
	 * A variant matches when its column's stored value, trimmed, EQUALS its
	 * value exactly (case and all -- the same comparison the child link's
	 * value join makes), or, for the LOCALE selector, when the request's
	 * language (determine_locale()) is that locale. A calculated cell in a
	 * null or error state has no value and matches nothing; a column deleted
	 * since the variant was saved matches nothing (the default body renders).
	 *
	 * @param string                                                 $body     The default body.
	 * @param list<array{column:string,value:string,body:string}>    $variants The variants, in order.
	 * @param TableDef                                               $table    The table.
	 * @param array<string,mixed>                                    $row      The row.
	 * @return array{index:int,body:string}
	 */
	public static function select_from( string $body, array $variants, TableDef $table, array $row ): array {
		if ( '' === trim( $body ) ) {
			return array(
				'index' => 0,
				'body'  => '',
			);
		}

		foreach ( $variants as $position => $variant ) {
			if ( self::LOCALE === $variant['column'] ) {
				$matched = self::locale_key( determine_locale() ) === self::locale_key( $variant['value'] );
			} else {
				$matched = null !== $table->columns()->get( $variant['column'] ) && self::raw( $variant['column'], $row ) === $variant['value'];
			}
			if ( $matched ) {
				return array(
					'index' => $position + 1,
					'body'  => $variant['body'],
				);
			}
		}

		return array(
			'index' => 0,
			'body'  => $body,
		);
	}

	/**
	 * The template chosen for one row (select()) rendered, or '' when there
	 * is none. Any `{children}` slot is left as the slot marker (see
	 * children_slot()).
	 *
	 * @param TableDef            $table The table.
	 * @param array<string,mixed> $row   A RowRepository row shape (the table's own, already gated).
	 */
	public static function render( TableDef $table, array $row ): string {
		return self::render_template( self::select( $table, $row )['body'], $table, $row );
	}

	/**
	 * Renders ANY template string -- the seam the editor's preview shares with
	 * every real destination, so what the admin previews is what a visitor
	 * gets. $children null leaves the slot marker; a string is the section's
	 * markup, placed verbatim at the FIRST `{children}` that renders (later
	 * ones render nothing: one section per detail).
	 *
	 * Sections are evaluated in the same single pass: an opening token that
	 * does not hold skips everything up to its own closing token, nested
	 * sections included. The child rows the aggregates and `{?children}`
	 * read are fetched at most once per call, and only when the template
	 * uses one (ChildTables::matches(), memoized per snapshot, so the
	 * section at priority 20 reuses the same read).
	 *
	 * @param string              $template A template, cleaned or not (it is cleaned here).
	 * @param TableDef            $table    The table.
	 * @param array<string,mixed> $row      The row.
	 * @param string|null         $children The child section's markup, or null.
	 */
	public static function render_template( string $template, TableDef $table, array $row, ?string $children = null ): string {
		$segments = self::skeleton( $template );
		if ( array() === $segments || array() !== self::structure( $template ) ) {
			// Empty, or (hand-edited past the save gate) structurally broken:
			// nothing, never a half-sectioned guess.
			return '';
		}

		$caster = $table->caster();
		$placed = false;
		$named  = false;
		$skip   = 0;
		$out    = '';
		// The linked child rows, read at most once and only when a token
		// needs them: false = not read yet; null = no live link.
		$linked = false;

		foreach ( $segments as $segment ) {
			if ( 'open' === $segment['type'] ) {
				if ( $skip > 0 ) {
					++$skip;
					continue;
				}
				if ( self::CHILDREN === $segment['value'] && false === $linked ) {
					$linked = ChildTables::matches( $table, $row );
				}
				if ( ! self::shows( $segment, $table, $row, false === $linked ? null : $linked ) ) {
					$skip = 1;
				}
				continue;
			}
			if ( 'close' === $segment['type'] ) {
				if ( $skip > 0 ) {
					--$skip;
				}
				continue;
			}
			if ( 'children' === $segment['type'] ) {
				$named = true;
			}
			if ( $skip > 0 ) {
				continue;
			}

			switch ( $segment['type'] ) {
				case 'lit':
					$out .= $segment['value'];
					break;
				case 'col':
					$out .= self::cell( $table, $segment['value'], $segment['text'], $row, $caster );
					break;
				case 'label':
					$column = $table->columns()->get( $segment['value'] );
					$out   .= null === $column ? '' : esc_html( $column->label() );
					break;
				case 'agg':
					if ( false === $linked ) {
						$linked = ChildTables::matches( $table, $row );
					}
					$out .= self::aggregate( $segment, $linked );
					break;
				case 'children':
					if ( ! $placed ) {
						$placed = true;
						$out   .= $children ?? self::children_slot();
					}
					break;
				default:
					// 'bad': an unknown form renders nothing -- never the key.
					break;
			}
		}

		if ( $named && ! $placed && null === $children ) {
			$out .= self::children_skipped();
		}

		return '<div class="' . self::WRAPPER_CLASS . '">' . $out . '</div>';
	}

	/**
	 * A template rendered WITH its section, wherever the caller has one in
	 * hand (the server-mode fetch, the preview): the section lands at
	 * `{children}`, or after the template when it names none. A template
	 * that names `{children}` only inside a section that did not render
	 * places it nowhere.
	 *
	 * @param string              $template The template.
	 * @param TableDef            $table    The table.
	 * @param array<string,mixed> $row      The row.
	 * @param string              $children The section's markup ('' when none).
	 */
	public static function compose( string $template, TableDef $table, array $row, string $children ): string {
		$out = self::render_template( $template, $table, $row, $children );

		return '' === $out || self::places_children( $template ) ? $out : $out . $children;
	}

	/** Whether the template positions the child section itself. */
	public static function places_children( string $template ): bool {
		foreach ( self::skeleton( $template ) as $segment ) {
			if ( 'children' === $segment['type'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The save-time gate and cleaner. Returns the cleaned, balanced template
	 * ('' for an empty one), or NULL when problems() finds anything -- the
	 * caller stores '' and says why. Never returns text the renderer would
	 * then refuse.
	 *
	 * @param string              $body  The submitted body.
	 * @param TableDef            $table The table it is for.
	 * @param TableDef|false|null $child The linked child table to validate aggregates against: false resolves the table's own live link; null means "no link".
	 */
	public static function sanitize( string $body, TableDef $table, $child = false ): ?string {
		$body = self::bound( $body );
		if ( '' === trim( $body ) ) {
			return '';
		}
		if ( array() !== self::problems( $body, $table, $child ) ) {
			return null;
		}

		return trim( self::join( self::skeleton( $body ) ) );
	}

	/**
	 * What is wrong with a template, by name: each `{key}` that is not a
	 * column of this table (hidden columns count -- see the class docblock),
	 * each token with an unknown form, each aggregate whose child column the
	 * child section would not show (or that has no linked child table to
	 * read), and the FIRST structural fault of its sections (an unclosed,
	 * unopened, mismatched or over-deep section, or one that crosses a tag),
	 * in first-seen order. An empty list means the template is sound.
	 *
	 * @param string              $body  The template.
	 * @param TableDef            $table The table.
	 * @param TableDef|false|null $child See sanitize().
	 * @return array<string,string> Token => reason code (column | form | child_column | no_link | unclosed | unopened | mismatch | crossed | depth).
	 */
	public static function problems( string $body, TableDef $table, $child = false ): array {
		$bad      = array();
		$resolved = false;
		$linked   = null;

		foreach ( self::skeleton( $body ) as $segment ) {
			switch ( $segment['type'] ) {
				case 'bad':
					$bad[ $segment['raw'] ] = $bad[ $segment['raw'] ] ?? 'form';
					break;
				case 'col':
					if ( null === $table->columns()->get( $segment['value'] ) ) {
						$bad[ '{' . $segment['value'] . '}' ] = 'column';
					}
					break;
				case 'label':
				case 'open':
				case 'close':
					if ( self::CHILDREN !== $segment['value'] && null === $table->columns()->get( $segment['value'] ) ) {
						$bad[ $segment['raw'] ] = 'column';
					}
					break;
				case 'agg':
					if ( 'count' === $segment['func'] ) {
						break;
					}
					if ( ! $resolved ) {
						$resolved = true;
						$linked   = false === $child ? self::linked_child( $table ) : $child;
					}
					if ( null === $linked ) {
						$bad[ $segment['raw'] ] = 'no_link';
						break;
					}
					$column = $linked->columns()->get( $segment['arg'] );
					if ( null === $column || ! $column->is_visible() || ! ChildAggregate::accepts( $column ) ) {
						$bad[ $segment['raw'] ] = 'child_column';
					}
					break;
			}
		}

		foreach ( self::structure( $body ) as $token => $reason ) {
			$bad[ $token ] = $bad[ $token ] ?? $reason;
		}

		return $bad;
	}

	/**
	 * The offending tokens alone -- problems()' keys, in first-seen order.
	 * The editor's inline flag and the preview's `invalid` list print this.
	 *
	 * @param TableDef|false|null $child See sanitize().
	 * @return list<string>
	 */
	public static function invalid( string $body, TableDef $table, $child = false ): array {
		return array_map( 'strval', array_keys( self::problems( $body, $table, $child ) ) );
	}

	/**
	 * problems() as sentences, one per token -- "{c9} (not a column of this
	 * table)" -- for the save notice, the editor's flag line and the
	 * preview. Text, never colour alone.
	 *
	 * @param array<string,string> $problems Token => reason code.
	 * @return list<string>
	 */
	public static function describe( array $problems ): array {
		$reasons = array(
			'column'       => __( 'not a column of this table', '404ops-data-tables' ),
			'form'         => __( 'not a form this template allows', '404ops-data-tables' ),
			'child_column' => __( 'not a visible number or currency column of the linked child table', '404ops-data-tables' ),
			'no_link'      => __( 'needs a linked child table', '404ops-data-tables' ),
			'unclosed'     => __( 'opens a section that is never closed', '404ops-data-tables' ),
			'unopened'     => __( 'closes a section that is not open', '404ops-data-tables' ),
			'mismatch'     => __( 'does not close the section opened last', '404ops-data-tables' ),
			'crossed'      => __( 'a section and a tag overlap; close them in the order they opened', '404ops-data-tables' ),
			/* translators: %d: the deepest a section may nest. */
			'depth'        => sprintf( __( 'sections nest deeper than %d levels', '404ops-data-tables' ), self::MAX_DEPTH ),
		);

		$out = array();
		foreach ( $problems as $token => $reason ) {
			$out[] = $token . ' (' . ( $reasons[ $reason ] ?? $reasons['form'] ) . ')';
		}

		return $out;
	}

	/**
	 * The save gate for the variant list. Each submitted slot is one of:
	 * empty (no selector and no body: skipped silently -- the editor always
	 * renders MAX_VARIANTS slots), sound (stored), or refused (NOT stored,
	 * and named in `problems` so the editor's next render says why). The
	 * rest of the list -- and the default body -- are unaffected by one
	 * refused slot.
	 *
	 * @param mixed               $raw   The submitted `variants` value.
	 * @param TableDef            $table The table.
	 * @param TableDef|false|null $child See sanitize().
	 * @return array{variants:list<array{column:string,value:string,body:string}>,problems:list<string>,truncated:bool}
	 */
	public static function sanitize_variants( $raw, TableDef $table, $child = false ): array {
		$out       = array();
		$problems  = array();
		$truncated = false;
		$slots     = is_array( $raw ) ? array_values( $raw ) : array();

		foreach ( array_slice( $slots, 0, self::MAX_VARIANTS ) as $index => $slot ) {
			$slot   = is_array( $slot ) ? $slot : array();
			$column = isset( $slot['column'] ) && is_string( $slot['column'] ) ? trim( $slot['column'] ) : '';
			$value  = isset( $slot['value'] ) && is_string( $slot['value'] ) ? trim( sanitize_text_field( $slot['value'] ) ) : '';
			$body   = isset( $slot['body'] ) && is_string( $slot['body'] ) ? $slot['body'] : '';
			/* translators: %d: the variant's number in the editor (1-4). */
			$name = sprintf( __( 'Variant %d', '404ops-data-tables' ), $index + 1 );

			if ( '' === $column && '' === trim( $body ) ) {
				continue;
			}
			if ( self::exceeds_bound( $body ) ) {
				$truncated = true;
			}

			if ( self::LOCALE === $column ) {
				if ( 1 !== preg_match( '/^[A-Za-z]{2,3}(?:[_-][A-Za-z0-9]{2,8})*$/', $value ) ) {
					$problems[] = $name . ': ' . __( 'a language looks like en_US or fr_FR.', '404ops-data-tables' );
					continue;
				}
			} elseif ( '' === $column || null === $table->columns()->get( $column ) ) {
				$problems[] = $name . ': ' . __( 'choose a column of this table (or the site language) for it to match.', '404ops-data-tables' );
				continue;
			}
			if ( '' === $value ) {
				$problems[] = $name . ': ' . __( 'give it a value to match.', '404ops-data-tables' );
				continue;
			}

			$clean = self::sanitize( $body, $table, $child );
			if ( null === $clean ) {
				$problems[] = $name . ': ' . implode( ', ', self::describe( self::problems( self::bound( $body ), $table, $child ) ) );
				continue;
			}
			if ( '' === $clean ) {
				$problems[] = $name . ': ' . __( 'its body is empty.', '404ops-data-tables' );
				continue;
			}

			$out[] = array(
				'column' => $column,
				'value'  => mb_substr( $value, 0, self::MAX_VARIANT_VALUE ),
				'body'   => $clean,
			);
		}

		return array(
			'variants'  => $out,
			'problems'  => $problems,
			'truncated' => $truncated,
		);
	}

	/** Whether $body is over the byte bound (the save handler says so; the cut itself is silent otherwise). */
	public static function exceeds_bound( string $body ): bool {
		return strlen( $body ) > self::MAX_BODY;
	}

	/**
	 * The pure grammar: a template split into literal and placeholder
	 * segments, in order, BEFORE any substitution. No WordPress dependency --
	 * this is the function the unit tier pins.
	 *
	 * @return list<array{type:string,value:string,text:bool,raw:string,mode:string,func:string,arg:string}> `type` is lit | col | label | children | agg | open | close | bad; `value` is the literal text or the key; `mode` the section sigil (? or !); `func`/`arg` an aggregate's function and child key; `raw` the source text of the segment.
	 */
	public static function parse( string $template ): array {
		$parts = preg_split( self::TOKEN, $template, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			return array();
		}

		$out = array();
		foreach ( $parts as $index => $part ) {
			if ( 0 === $index % 2 ) {
				if ( '' !== $part ) {
					$out[] = self::segment( 'lit', $part, $part );
				}
				continue;
			}

			$out[] = self::token( substr( $part, 1, -1 ), $part );
		}

		return $out;
	}

	/**
	 * One placeholder-shaped token, classified. Every form not listed in the
	 * class docblock is `bad`.
	 *
	 * @return array{type:string,value:string,text:bool,raw:string,mode:string,func:string,arg:string}
	 */
	private static function token( string $inner, string $raw ): array {
		if ( 1 === preg_match( '/^(\/?)([?!])([a-zA-Z0-9_\-]+)$/', $inner, $m ) ) {
			$segment         = self::segment( '' === $m[1] ? 'open' : 'close', $m[3], $raw );
			$segment['mode'] = $m[2];
			return $segment;
		}

		if ( 'children.count' === $inner ) {
			$segment         = self::segment( 'agg', self::CHILDREN, $raw );
			$segment['func'] = 'count';
			return $segment;
		}

		if ( 1 === preg_match( '/^children\.(sum|avg|min|max):([a-zA-Z0-9_\-]+)$/', $inner, $m ) ) {
			$segment         = self::segment( 'agg', self::CHILDREN, $raw );
			$segment['func'] = $m[1];
			$segment['arg']  = $m[2];
			return $segment;
		}

		if ( 1 === preg_match( '/^([a-zA-Z0-9_\-]+):label$/', $inner, $m ) && self::CHILDREN !== $m[1] ) {
			return self::segment( 'label', $m[1], $raw );
		}

		if ( 1 === preg_match( '/^([a-zA-Z0-9_\-]+)(\|([a-zA-Z0-9_\-]*))?$/', $inner, $m ) ) {
			$key  = $m[1];
			$pipe = isset( $m[2] ) && '' !== $m[2];
			if ( ! $pipe && self::CHILDREN === $key ) {
				return self::segment( 'children', $key, $raw );
			}
			if ( ! $pipe || ( 'text' === ( $m[3] ?? '' ) && self::CHILDREN !== $key ) ) {
				$segment         = self::segment( 'col', $key, $raw );
				$segment['text'] = $pipe;
				return $segment;
			}
			return self::segment( 'bad', $key, $raw );
		}

		return self::segment( 'bad', '', $raw );
	}

	/**
	 * @return array{type:string,value:string,text:bool,raw:string,mode:string,func:string,arg:string}
	 */
	private static function segment( string $type, string $value, string $raw ): array {
		return array(
			'type'  => $type,
			'value' => $value,
			'text'  => false,
			'raw'   => $raw,
			'mode'  => '',
			'func'  => '',
			'arg'   => '',
		);
	}

	/**
	 * The stored cell as the template sees it, trimmed: '' for a missing or
	 * non-scalar cell and for a calculated cell in any state but `value`.
	 * The one reading the variant rule and the sections share, so "has a
	 * value" means the same thing everywhere.
	 *
	 * @param array<string,mixed> $row A row shape.
	 */
	private static function raw( string $key, array $row ): string {
		$data = isset( $row['data'] ) && is_array( $row['data'] ) ? $row['data'] : array();
		$raw  = isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? trim( (string) $data[ $key ] ) : '';

		$states = isset( $row['formula_states'] ) && is_array( $row['formula_states'] ) ? $row['formula_states'] : array();
		$state  = $states[ $key ] ?? null;
		if ( is_array( $state ) && ( ! isset( $state['state'] ) || 'value' !== $state['state'] ) ) {
			return '';
		}

		return $raw;
	}

	/**
	 * Whether a section's opening token holds. `{?c3}` holds when c3 has a
	 * value (raw()), `{!c3}` when it has none -- a column deleted since save
	 * has none. `{?children}` holds when the row has linked child rows and
	 * `{!children}` when it has none, but only on a table with a LIVE link:
	 * with no link neither holds ("no linked rows" is a statement about a
	 * link that does not exist here, the same reason `{children}` renders
	 * nothing there).
	 *
	 * @param array{type:string,value:string,text:bool,raw:string,mode:string,func:string,arg:string} $segment The opening token.
	 * @param array<string,mixed>                                                                     $row     The row.
	 * @param array{child:TableDef,rows:list<array<string,mixed>>}|null                               $linked  The linked child rows (read by the caller for a children section only), or null.
	 */
	private static function shows( array $segment, TableDef $table, array $row, ?array $linked ): bool {
		if ( self::CHILDREN === $segment['value'] ) {
			if ( null === $linked ) {
				return false;
			}
			$has = array() !== $linked['rows'];
		} else {
			$has = null !== $table->columns()->get( $segment['value'] ) && '' !== self::raw( $segment['value'], $row );
		}

		return '?' === $segment['mode'] ? $has : ! $has;
	}

	/**
	 * One aggregate over the listed child rows. Nothing on a table with no
	 * live link, and nothing for a child column that is gone, hidden in the
	 * child table, or not a quantity -- the child section would not show it,
	 * so neither does its total.
	 *
	 * @param array{type:string,value:string,text:bool,raw:string,mode:string,func:string,arg:string} $segment The aggregate token.
	 * @param array{child:TableDef,rows:list<array<string,mixed>>}|null                               $linked  The child rows, or null with no live link.
	 */
	private static function aggregate( array $segment, ?array $linked ): string {
		if ( null === $linked ) {
			return '';
		}
		if ( 'count' === $segment['func'] ) {
			return (string) count( $linked['rows'] );
		}

		$column = $linked['child']->columns()->get( $segment['arg'] );
		if ( null === $column || ! $column->is_visible() || ! ChildAggregate::accepts( $column ) ) {
			return '';
		}

		return esc_html( ChildAggregate::compute( $segment['func'], $column, $linked['rows'] ) );
	}

	/**
	 * One placeholder's substitution. The formula rule is Pro DetailRows'
	 * exactly: a calculated cell renders only in state `value` with a
	 * non-empty value, as esc_html() of the engine's bytes -- never through
	 * the currency caster, which would round a four-decimal calculation.
	 *
	 * @param array<string,mixed> $row A row shape.
	 */
	private static function cell( TableDef $table, string $key, bool $text_only, array $row, \Ops404DataTables\Table\TypeCaster $caster ): string {
		$column = $table->columns()->get( $key );
		if ( null === $column ) {
			// Deleted after save: nothing -- never the key.
			return '';
		}

		$data = isset( $row['data'] ) && is_array( $row['data'] ) ? $row['data'] : array();
		$raw  = isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? trim( (string) $data[ $key ] ) : '';

		$states = isset( $row['formula_states'] ) && is_array( $row['formula_states'] ) ? $row['formula_states'] : array();
		$state  = $states[ $key ] ?? null;
		if ( is_array( $state ) ) {
			return isset( $state['state'] ) && 'value' === $state['state'] && '' !== $raw ? esc_html( $raw ) : '';
		}

		if ( '' === $raw ) {
			return '';
		}

		return $text_only ? esc_html( $caster->display( $column, $raw ) ) : $caster->html( $column, $raw );
	}

	/**
	 * The table's own live child table, or null. The settings gate first, so
	 * a table with no link configured (every unit fixture) never constructs
	 * a repository.
	 */
	private static function linked_child( TableDef $table ): ?TableDef {
		if ( ChildTables::setting( $table )['table'] < 1 ) {
			return null;
		}
		$link = ChildTables::link( $table, new TableRepository() );

		return null === $link ? null : $link['child'];
	}

	/** A locale in one comparable spelling: `fr-FR`, `fr_fr` and `fr_FR` are one language. */
	private static function locale_key( string $locale ): string {
		return strtolower( str_replace( '-', '_', trim( $locale ) ) );
	}

	/**
	 * The cleaned segments for a template: bounded, each literal kses'd to the
	 * private allowlist, the whole balanced, then re-parsed (cleaning can
	 * legitimately join text into a placeholder, and the renderer must see
	 * what the save stored). Memoized by body hash so a 5,000-row table
	 * cleans its one template once.
	 *
	 * @return list<array{type:string,value:string,text:bool,raw:string,mode:string,func:string,arg:string}>
	 */
	private static function skeleton( string $template ): array {
		return self::cleaned( $template )['segments'];
	}

	/**
	 * The template's first structural fault, by token (see problems());
	 * empty when its sections and tags nest properly. Table-independent, so
	 * it is memoized with the skeleton.
	 *
	 * @return array<string,string>
	 */
	private static function structure( string $template ): array {
		return self::cleaned( $template )['structure'];
	}

	/**
	 * @return array{segments:list<array{type:string,value:string,text:bool,raw:string,mode:string,func:string,arg:string}>,structure:array<string,string>}
	 */
	private static function cleaned( string $template ): array {
		$template = self::bound( $template );
		$hash     = sha1( $template );
		if ( isset( self::$skeletons[ $hash ] ) ) {
			return self::$skeletons[ $hash ];
		}

		$joined = '';
		foreach ( self::parse( $template ) as $segment ) {
			$joined .= 'lit' === $segment['type'] ? self::clean_literal( $segment['value'] ) : $segment['raw'];
		}
		$segments = '' === trim( $joined ) ? array() : self::parse( force_balance_tags( $joined ) );

		if ( count( self::$skeletons ) >= 16 ) {
			self::$skeletons = array();
		}
		self::$skeletons[ $hash ] = array(
			'segments'  => $segments,
			'structure' => self::nesting( $segments ),
		);

		return self::$skeletons[ $hash ];
	}

	/**
	 * Walks sections and tags on ONE stack: a section must close before the
	 * tag that encloses it does, and a tag opened inside a section must close
	 * inside it. Only the first fault is reported -- after a crossing, every
	 * later token's "fault" is an echo of the first.
	 *
	 * @param list<array{type:string,value:string,text:bool,raw:string,mode:string,func:string,arg:string}> $segments Cleaned, balanced segments.
	 * @return array<string,string>
	 */
	private static function nesting( array $segments ): array {
		/** @var list<array{kind:string,name:string,raw:string}> $stack */
		$stack    = array();
		$sections = 0;

		foreach ( $segments as $segment ) {
			if ( 'lit' === $segment['type'] ) {
				if ( ! preg_match_all( '#<(/?)([a-zA-Z][a-zA-Z0-9]*)\b[^>]*>#', $segment['value'], $tags, PREG_SET_ORDER ) ) {
					continue;
				}
				foreach ( $tags as $tag ) {
					$name = strtolower( $tag[2] );
					if ( in_array( $name, self::VOID_TAGS, true ) || '/>' === substr( $tag[0], -2 ) ) {
						continue;
					}
					if ( '' === $tag[1] ) {
						$stack[] = array(
							'kind' => 'tag',
							'name' => $name,
							'raw'  => $tag[0],
						);
						continue;
					}
					$top = end( $stack );
					if ( false !== $top && 'section' === $top['kind'] ) {
						return array( $top['raw'] => 'crossed' );
					}
					if ( false !== $top ) {
						array_pop( $stack );
					}
				}
				continue;
			}

			if ( 'open' === $segment['type'] ) {
				if ( $sections >= self::MAX_DEPTH ) {
					return array( $segment['raw'] => 'depth' );
				}
				++$sections;
				$stack[] = array(
					'kind' => 'section',
					'name' => $segment['mode'] . $segment['value'],
					'raw'  => $segment['raw'],
				);
				continue;
			}

			if ( 'close' === $segment['type'] ) {
				$top = end( $stack );
				if ( 0 === $sections ) {
					return array( $segment['raw'] => 'unopened' );
				}
				if ( false !== $top && 'tag' === $top['kind'] ) {
					return array( $segment['raw'] => 'crossed' );
				}
				if ( false === $top || $top['name'] !== $segment['mode'] . $segment['value'] ) {
					return array( $segment['raw'] => 'mismatch' );
				}
				array_pop( $stack );
				--$sections;
			}
		}

		foreach ( $stack as $entry ) {
			if ( 'section' === $entry['kind'] ) {
				return array( $entry['raw'] => 'unclosed' );
			}
		}

		return array();
	}

	/**
	 * @param list<array{type:string,value:string,text:bool,raw:string,mode:string,func:string,arg:string}> $segments Cleaned segments.
	 */
	private static function join( array $segments ): string {
		$out = '';
		foreach ( $segments as $segment ) {
			$out .= $segment['raw'];
		}

		return $out;
	}

	/** One literal through the private allowlist, then the class-token filter. */
	private static function clean_literal( string $literal ): string {
		$allowed = array();
		foreach ( self::TAGS as $tag ) {
			$allowed[ $tag ] = array( 'class' => true );
		}

		$clean = wp_kses( $literal, $allowed, array() );

		// Sanitization can decode entities or join text after removing tags.
		// A literal must not become grammar when cleaned() parses the joined
		// result again. Use the parser's exact token grammar, preserving other
		// literal braces (and their byte size) rather than encoding all text.
		$clean = (string) preg_replace_callback(
			self::TOKEN,
			static function ( array $token ): string {
				return strtr(
					$token[0],
					array(
						'{' => '&#123;',
						'}' => '&#125;',
					)
				);
			},
			$clean
		);

		// The only attribute kses lets through is `class`; here its tokens are
		// held to the closed layout set and the attribute is REWRITTEN in one
		// canonical, double-quoted shape -- whichever quote style (or none)
		// the author used, nothing but CLASSES members survives. Found inside
		// tags only: text that merely looks like an attribute is not inside
		// `<...>` and is left alone.
		return (string) preg_replace_callback(
			'/<[^<>]+>/',
			static function ( array $tag ): string {
				return (string) preg_replace_callback(
					'/\s+class\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i',
					static function ( array $attr ): string {
						$value  = '' !== $attr[1] ? $attr[1] : ( '' !== ( $attr[2] ?? '' ) ? $attr[2] : ( $attr[3] ?? '' ) );
						$tokens = preg_split( '/\s+/', trim( $value ) );
						$kept   = array_values( array_intersect( false === $tokens ? array() : $tokens, self::CLASSES ) );

						return array() === $kept ? '' : ' class="' . implode( ' ', $kept ) . '"';
					},
					$tag[0]
				);
			},
			$clean
		);
	}

	/** The byte bound, never splitting a multibyte character. */
	private static function bound( string $body ): string {
		return strlen( $body ) > self::MAX_BODY ? mb_strcut( $body, 0, self::MAX_BODY, 'UTF-8' ) : $body;
	}

	/**
	 * Drops Pro's hidden-fields list (`<dl class="o4dt-detail-list">`) from the
	 * detail so far. Pro's own listener already stands down for a template
	 * (DetailRows::filter_row_detail()); this is the belt for an OLDER Pro
	 * that does not, so a template never renders beside a duplicate list.
	 */
	private static function without_pro_list( string $html ): string {
		return (string) preg_replace( '#<dl class="o4dt-detail-list">.*?</dl>#s', '', $html );
	}

	/**
	 * Leaves the editor a note about a save that refused or shortened the
	 * template or a variant. Held server-side for the ONE next render by the
	 * same user (a transient, not a query arg): Notices deliberately never
	 * paints URL text into an admin screen, and a column key is text.
	 *
	 * @param list<string> $keys      The default body's offending tokens, described (describe()).
	 * @param bool         $truncated Whether a body was over MAX_BODY.
	 * @param list<string> $variants  The refused variants, one sentence each (sanitize_variants()).
	 */
	public static function flash( int $table_id, array $keys, bool $truncated, array $variants = array() ): void {
		if ( array() === $keys && ! $truncated && array() === $variants ) {
			return;
		}

		set_transient(
			self::FLASH_PREFIX . get_current_user_id() . '_' . $table_id,
			array(
				'keys'      => $keys,
				'truncated' => $truncated,
				'variants'  => $variants,
			),
			300
		);
	}

	/**
	 * Reads AND clears the flash for the current user and table.
	 *
	 * @return array{keys:list<string>,truncated:bool,variants:list<string>}|null
	 */
	public static function take_flash( int $table_id ): ?array {
		$key    = self::FLASH_PREFIX . get_current_user_id() . '_' . $table_id;
		$stored = get_transient( $key );
		if ( ! is_array( $stored ) ) {
			return null;
		}
		delete_transient( $key );

		$lists = array(
			'keys'     => array(),
			'variants' => array(),
		);
		foreach ( array_keys( $lists ) as $list ) {
			foreach ( is_array( $stored[ $list ] ?? null ) ? $stored[ $list ] : array() as $entry ) {
				if ( is_string( $entry ) ) {
					$lists[ $list ][] = $entry;
				}
			}
		}

		return array(
			'keys'      => $lists['keys'],
			'truncated' => ! empty( $stored['truncated'] ),
			'variants'  => $lists['variants'],
		);
	}
}
