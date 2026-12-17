<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * One column's definition. Immutable; `with_*` returns a copy.
 *
 * `key` is STABLE and opaque -- `c1`, `c2`, ... from
 * `Data\TableRepository::next_column_key()`. It is never derived from the
 * label, because renaming a header must not orphan its cells and two source
 * columns both called "Price" must not collide.
 *
 * @since 0.1.0
 */
final class ColumnDef {

	private string $key;
	private string $label;
	private string $type;
	private string $currency;
	private bool $visible;
	private bool $sortable;
	private bool $filterable;
	private string $filter;
	private int $priority;
	private string $width;
	/** Per-column display options (dt#17 / P01). Never part of the value. */
	private CellFormat $format;
	/** Per-column conditional-formatting rules (P01). Presentation only. */
	private CellRules $rules;
	/** Per-cell style overrides keyed by row id (P01 per-cell slice). Presentation only. */
	private CellStyles $styles;

	public function __construct(
		string $key,
		string $label,
		string $type = ColumnType::TEXT,
		string $currency = 'USD',
		bool $visible = true,
		bool $sortable = true,
		bool $filterable = true,
		string $filter = 'auto',
		int $priority = 1,
		string $width = '',
		?CellFormat $format = null,
		?CellRules $rules = null,
		?CellStyles $styles = null
	) {
		$this->key        = $key;
		$this->label      = $label;
		$this->type       = ColumnType::is_valid( $type ) ? $type : ColumnType::TEXT;
		$this->currency   = '' === $currency ? 'USD' : strtoupper( $currency );
		$this->visible    = $visible;
		$this->sortable   = $sortable;
		$this->filterable = $filterable;
		$this->filter     = in_array( $filter, array( 'auto', 'text', 'range', 'select' ), true ) ? $filter : 'auto';
		$this->priority   = max( 1, min( 3, $priority ) );
		$this->width      = self::sanitize_width( $width );
		// Scoped to the (already normalized) type: options the type cannot
		// express are dropped here, so a definition can never carry one.
		$this->format = CellFormat::from_array( null === $format ? array() : $format->to_array(), $this->type );
		// Scoped the same way: a rule whose operator the column's (possibly
		// just-retyped) type no longer offers is dropped on read, so a stale
		// rule stops applying without anyone re-saving the form. The column's
		// own currency rides along -- a currency operand may carry its
		// display prefix -- and the date order is left '' (either-order
		// acceptance): the strict per-table check happens at save.
		$this->rules = CellRules::from_array( null === $rules ? array() : $rules->to_array(), $this->type, $this->currency );
		// The per-cell style map round-trips through its own whitelist (a
		// palette preset per positive row id, at most CellStyles' bound) --
		// unlike the rules it is NOT type-scoped: a preset paints whatever
		// cell it was painted on, whatever the column's type says, and a
		// retype must not silently strip an admin's hand-painted cells.
		$this->styles = CellStyles::from_array( null === $styles ? array() : $styles->to_array() );
	}

	public function key(): string {
		return $this->key;
	}

	public function label(): string {
		return $this->label;
	}

	public function type(): string {
		return $this->type;
	}

	public function currency(): string {
		return $this->currency;
	}

	public function is_visible(): bool {
		return $this->visible;
	}

	public function is_sortable(): bool {
		return $this->sortable;
	}

	public function is_filterable(): bool {
		return $this->filterable;
	}

	public function filter_style(): string {
		return 'auto' === $this->filter ? ColumnType::default_filter( $this->type ) : $this->filter;
	}

	public function priority(): int {
		return $this->priority;
	}

	/** Accept one column width when loading editor, import or previously saved values. */
	public static function sanitize_width( string $value ): string {
		$value = trim( $value );
		return 1 === preg_match( '/^\d{1,4}(\.\d{1,2})?(px|%|em|rem|ch)?$/D', $value ) ? $value : '';
	}

	public function width(): string {
		return $this->width;
	}

	/**
	 * This column's display options. Presentation only: nothing here feeds
	 * the sort key, the export cell, or any stored value.
	 */
	public function format(): CellFormat {
		return $this->format;
	}

	/**
	 * This column's conditional-formatting rule list (P01). Presentation
	 * only, like format(): evaluated at the display seam on the typed value,
	 * never consulted by the sort key, the export cell, or any stored value.
	 */
	public function rules(): CellRules {
		return $this->rules;
	}

	public function with_rules( CellRules $rules ): self {
		return new self( $this->key, $this->label, $this->type, $this->currency, $this->visible, $this->sortable, $this->filterable, $this->filter, $this->priority, $this->width, $this->format, $rules, $this->styles );
	}

	public function with_format( CellFormat $format ): self {
		return new self( $this->key, $this->label, $this->type, $this->currency, $this->visible, $this->sortable, $this->filterable, $this->filter, $this->priority, $this->width, $format, $this->rules, $this->styles );
	}

	/**
	 * This column's per-cell style override map (P01 per-cell slice),
	 * keyed by row id. Presentation only, like format() and rules():
	 * evaluated at the display seam, never consulted by the sort key, the
	 * export cell, or any stored value.
	 */
	public function styles(): CellStyles {
		return $this->styles;
	}

	public function with_styles( CellStyles $styles ): self {
		return new self( $this->key, $this->label, $this->type, $this->currency, $this->visible, $this->sortable, $this->filterable, $this->filter, $this->priority, $this->width, $this->format, $this->rules, $styles );
	}

	public function with_type( string $type ): self {
		return new self( $this->key, $this->label, $type, $this->currency, $this->visible, $this->sortable, $this->filterable, $this->filter, $this->priority, $this->width, $this->format, $this->rules, $this->styles );
	}

	public function with_label( string $label ): self {
		return new self( $this->key, $label, $this->type, $this->currency, $this->visible, $this->sortable, $this->filterable, $this->filter, $this->priority, $this->width, $this->format, $this->rules, $this->styles );
	}

	public function with_visible( bool $visible ): self {
		return new self( $this->key, $this->label, $this->type, $this->currency, $visible, $this->sortable, $this->filterable, $this->filter, $this->priority, $this->width, $this->format, $this->rules, $this->styles );
	}

	public function with_sortable( bool $sortable ): self {
		return new self( $this->key, $this->label, $this->type, $this->currency, $this->visible, $sortable, $this->filterable, $this->filter, $this->priority, $this->width, $this->format, $this->rules, $this->styles );
	}

	/**
	 * @param array<string,mixed> $raw
	 */
	public static function from_array( array $raw ): self {
		$type     = isset( $raw['type'] ) ? (string) $raw['type'] : ColumnType::TEXT;
		$type     = ColumnType::is_valid( $type ) ? $type : ColumnType::TEXT;
		$currency = isset( $raw['currency'] ) ? (string) $raw['currency'] : 'USD';
		$currency = '' === $currency ? 'USD' : strtoupper( $currency );

		return new self(
			isset( $raw['key'] ) ? (string) $raw['key'] : '',
			isset( $raw['label'] ) ? (string) $raw['label'] : '',
			$type,
			$currency,
			! isset( $raw['visible'] ) || (bool) $raw['visible'],
			! isset( $raw['sortable'] ) || (bool) $raw['sortable'],
			! isset( $raw['filterable'] ) || (bool) $raw['filterable'],
			isset( $raw['filter'] ) ? (string) $raw['filter'] : 'auto',
			isset( $raw['priority'] ) ? (int) $raw['priority'] : 1,
			isset( $raw['width'] ) && is_scalar( $raw['width'] ) ? (string) $raw['width'] : '',
			isset( $raw['format'] ) && is_array( $raw['format'] ) ? CellFormat::from_array( $raw['format'] ) : null,
			// Scoped to THIS column's type and currency up front (not the
			// constructor's TEXT/USD defaults): the constructor re-scopes
			// against the same values, so the round trip is idempotent.
			isset( $raw['rules'] ) && is_array( $raw['rules'] ) ? CellRules::from_array( $raw['rules'], $type, $currency ) : null,
			// The per-cell override map (P01 per-cell slice) round-trips
			// through its own pure whitelist; the constructor re-validates
			// the same shape, so this read is idempotent too.
			isset( $raw['styles'] ) && is_array( $raw['styles'] ) ? CellStyles::from_array( $raw['styles'] ) : null
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		$out = array(
			'key'        => $this->key,
			'label'      => $this->label,
			'type'       => $this->type,
			'currency'   => $this->currency,
			'visible'    => $this->visible,
			'sortable'   => $this->sortable,
			'filterable' => $this->filterable,
			'filter'     => $this->filter,
			'priority'   => $this->priority,
			'width'      => $this->width,
		);

		// Only when the column actually carries a non-default option, so a
		// re-saved untouched column's stored JSON stays byte-identical to
		// the pre-feature shape (and ColumnDefTest's pinned literal holds).
		if ( ! $this->format->is_default() ) {
			$out['format'] = $this->format->to_array();
		}

		// Same rule for the conditional-formatting rules (P01): a column
		// without any stores no rules object at all.
		if ( ! $this->rules->is_empty() ) {
			$out['rules'] = $this->rules->to_array();
		}

		// And for the per-cell style overrides (P01 per-cell slice): a
		// column an admin never hand-painted stores no styles object at
		// all, which is what keeps every settings-off table's stored JSON
		// byte-identical to the pre-feature shape.
		if ( ! $this->styles->is_empty() ) {
			$out['styles'] = $this->styles->to_array();
		}

		return $out;
	}
}
