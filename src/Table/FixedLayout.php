<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * A table's FIXED LAYOUT (dt#21 / P10): a header row that stays in view while
 * the body scrolls, and up to three leading columns that stay in view while
 * the table scrolls sideways -- the "fixed header / fixed columns" every
 * market-leading table plugin sells (wpDataTables, Ninja Tables and
 * TablePress's DataTables extensions all do it by CLONING the header into a
 * second floating table).
 *
 * THIS PLUGIN DOES NOT CLONE ANYTHING. The cloned-header technique puts a
 * second, duplicate set of column headers and sort buttons in the page: a
 * screen reader reads every heading twice, a keyboard user tabs through every
 * sort control twice, and the clone drifts out of alignment whenever the
 * column widths change. Here the one real `<thead>` is made sticky in place
 * (`position: sticky`, see assets/css/table.css), inside a scroll container
 * the front-end script wraps around the table -- so there is exactly one
 * header, one set of controls, and the browser keeps the columns aligned by
 * construction. The container is a labelled, keyboard-focusable region (a
 * scrollable box a keyboard user cannot focus is a WCAG 2.1.1 failure), and
 * it reserves scroll padding for the pinned header and columns so a focused
 * cell is never hidden behind them (WCAG 2.4.11).
 *
 * STORED UNDER ONE KEY (`fixed_layout`) as exactly three typed fields, so a
 * layout is either valid as a whole or absent -- the `child_link` precedent.
 * Every read re-normalizes type-defensively: a corrupted store is the
 * inactive layout, never a fatal and never a value that can reach a CSS
 * length unvalidated (`max_height` ends up in a custom property, so only
 * plain digits are ever accepted).
 *
 * WHICH columns stick is decided over the VISIBLE columns only, and never
 * all of them: pinning every column would leave nothing to scroll, so at
 * least one column always stays free. The rest of the front end never needs
 * to know -- the renderer marks the pinned cells, the stylesheet pins them,
 * and the script only measures their widths.
 *
 * SINCE dt#29, three more fields on the same closed key:
 *
 * - `page_header` -- the header sticks to the VIEWPORT while the page
 *   scrolls, below the WordPress admin bar plus `page_offset` pixels (a
 *   theme's own sticky header), or wherever a theme's `--o4dt-sticky-top`
 *   custom property says. It is the ALTERNATIVE to the scroll-box header: a
 *   sticky header inside an overflow container cannot also stick to the
 *   page (a CSS fact), so the two are exclusive and the box wins when both
 *   arrive. Still the one real thead: CSS sticky when the table sits in no
 *   scroll container, and a measured transform of the same cells when a
 *   horizontal scroll box exists (assets/js/table.js).
 * - `end_cols` -- up to three TRAILING visible columns stick to the end
 *   edge (the right in a left-to-right page, the left in a right-to-left
 *   one; the stylesheet uses logical `inset-inline-*` properties), after the
 *   leading pins and never all the rest: at least one column stays free.
 * - `footer` -- the footer row (label and sums, when the table has one)
 *   sticks to the bottom of whatever the header sticks to: the scroll box
 *   with a box header, the viewport otherwise.
 *
 * Named deferrals (docs/fixed-header-columns.md): per-column (chosen
 * column) pinning, group-header cells spanning pinned and free columns, and
 * carrying the layout through table templates.
 *
 * Pure PHP, no WordPress dependency -- unit tested as a bare TestCase.
 *
 * @since 3.25.0
 */
final class FixedLayout {

	/** The table-settings key the layout is stored under. */
	public const SETTING = 'fixed_layout';

	/** At most this many leading columns stick. */
	public const MAX_COLS = 3;

	/** The scroll box's height bounds and default, in CSS pixels. */
	public const MIN_HEIGHT     = 160;
	public const MAX_HEIGHT     = 2000;
	public const DEFAULT_HEIGHT = 480;

	/** At most this many trailing columns stick to the end edge. */
	public const MAX_END_COLS = 3;

	/** The page header's extra offset bound, in CSS pixels (a theme's sticky header). */
	public const MAX_PAGE_OFFSET = 400;

	private bool $header;
	private int $cols;
	private int $max_height;
	private bool $page_header;
	private int $page_offset;
	private int $end_cols;
	private bool $footer;

	private function __construct( bool $header, int $cols, int $max_height, bool $page_header = false, int $page_offset = 0, int $end_cols = 0, bool $footer = false ) {
		$this->header      = $header;
		$this->cols        = $cols;
		$this->max_height  = $max_height;
		$this->page_header = $page_header && ! $header;
		$this->page_offset = $page_offset;
		$this->end_cols    = $end_cols;
		$this->footer      = $footer;
	}

	/**
	 * Reads a stored (or submitted) value back into a layout; anything that
	 * is not the closed shape is dropped to its default.
	 *
	 * @param mixed $raw The stored/submitted value.
	 */
	public static function from_array( $raw ): self {
		if ( ! is_array( $raw ) ) {
			return new self( false, 0, self::DEFAULT_HEIGHT );
		}

		$header = self::flag( $raw['header'] ?? null );
		$cols   = self::whole( $raw['cols'] ?? null );
		$height = self::whole( $raw['max_height'] ?? null );
		$offset = self::whole( $raw['page_offset'] ?? null );
		$end    = self::whole( $raw['end_cols'] ?? null );

		return new self(
			$header,
			null === $cols ? 0 : max( 0, min( self::MAX_COLS, $cols ) ),
			null === $height ? self::DEFAULT_HEIGHT : max( self::MIN_HEIGHT, min( self::MAX_HEIGHT, $height ) ),
			self::flag( $raw['page_header'] ?? null ),
			null === $offset ? 0 : max( 0, min( self::MAX_PAGE_OFFSET, $offset ) ),
			null === $end ? 0 : max( 0, min( self::MAX_END_COLS, $end ) ),
			self::flag( $raw['footer'] ?? null )
		);
	}

	/**
	 * The editor form's sanitizer: the closed shape, with the unchecked
	 * checkbox read as absent. Anything not an array is the default layout.
	 *
	 * @param mixed $raw The unslashed `settings[fixed_layout]` value.
	 * @return array{header:bool,cols:int,max_height:int,page_header:bool,page_offset:int,end_cols:int,footer:bool}
	 */
	public static function sanitize_post( $raw ): array {
		return self::from_array( $raw )->to_array();
	}

	/** Whether this layout changes anything about the rendered table. */
	public function is_active(): bool {
		return $this->header || $this->cols > 0 || $this->page_header || $this->end_cols > 0 || $this->footer;
	}

	/** The header sticks to the viewport (never together with the box header). */
	public function page_header(): bool {
		return $this->page_header;
	}

	/** Extra pixels below the admin bar the page-level header and footer keep clear. */
	public function page_offset(): int {
		return $this->page_offset;
	}

	public function end_cols(): int {
		return $this->end_cols;
	}

	/** The footer row sticks to the bottom of the box, or of the viewport without a box header. */
	public function footer(): bool {
		return $this->footer;
	}

	public function header(): bool {
		return $this->header;
	}

	public function cols(): int {
		return $this->cols;
	}

	public function max_height(): int {
		return $this->max_height;
	}

	/**
	 * @return array{header:bool,cols:int,max_height:int,page_header:bool,page_offset:int,end_cols:int,footer:bool}
	 */
	public function to_array(): array {
		return array(
			'header'      => $this->header,
			'cols'        => $this->cols,
			'max_height'  => $this->max_height,
			'page_header' => $this->page_header,
			'page_offset' => $this->page_offset,
			'end_cols'    => $this->end_cols,
			'footer'      => $this->footer,
		);
	}

	/**
	 * The keys of the columns that stick, in display order: the first
	 * `cols` VISIBLE columns, but never every visible column -- at least one
	 * stays free to scroll.
	 *
	 * @return list<string>
	 */
	public function fixed_keys( ColumnSet $columns ): array {
		if ( $this->cols < 1 ) {
			return array();
		}

		$keys = array();
		foreach ( $columns->visible() as $col ) {
			$keys[] = $col->key();
		}

		return array_slice( $keys, 0, min( $this->cols, count( $keys ) - 1 ) );
	}

	/**
	 * The keys of the columns that stick to the END edge, nearest the edge
	 * first: the last `end_cols` visible columns that are not already pinned
	 * to the start, never so many that no column is left free to scroll.
	 *
	 * @return list<string>
	 */
	public function end_keys( ColumnSet $columns ): array {
		if ( $this->end_cols < 1 ) {
			return array();
		}

		$start = array_flip( $this->fixed_keys( $columns ) );
		$keys  = array();
		foreach ( $columns->visible() as $col ) {
			if ( ! isset( $start[ $col->key() ] ) ) {
				$keys[] = $col->key();
			}
		}

		$take = min( $this->end_cols, count( $keys ) - 1 );
		if ( $take < 1 ) {
			return array();
		}

		return array_reverse( array_slice( $keys, -$take ) );
	}

	/**
	 * A checkbox-shaped truth: true, 1 or '1' only.
	 *
	 * @param mixed $value Untrusted.
	 */
	private static function flag( $value ): bool {
		return true === $value || '1' === $value || 1 === $value;
	}

	/**
	 * A whole number from an int or a plain decimal string, else null.
	 * Partial numbers ("2; DROP", "500px", "1e3") are not numbers.
	 *
	 * @param mixed $value Untrusted.
	 */
	private static function whole( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}

		return is_string( $value ) && 1 === preg_match( '/\A-?[0-9]{1,9}\z/', $value ) ? (int) $value : null;
	}
}
