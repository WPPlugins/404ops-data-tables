<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * ONE cell's style override (P01, per-cell slice): an ADMIN's hand-painted
 * answer for one individual cell, keyed by that cell's row id inside its
 * column -- "this one cell is `bad`, whatever its value does".
 *
 * The shape is the conditional-formatting rule's PAYLOAD and nothing more:
 * the style comes from the same fixed palette (`CellRule::STYLES`), bold is
 * a flag, and the painted classes come from the same closed maps. There is
 * no free colour, no free text, no value change -- an override can never
 * carry markup or data, only point at class names this namespace's own maps
 * declare. A bold-only override (no preset) is legal: an authoring act of
 * "just make this one cell bold" paints exactly `o4dt-cf-bold`. An override
 * that would paint NOTHING (no preset, no bold) is refused -- the same
 * "a rule that paints nothing must not store" rule `CellRule` applies.
 *
 * PRECEDENCE is decided once, in `CellStyles::resolve_class()`: an override
 * REPLACES the conditional-formatting rules for its cell (override > rule >
 * column default), because the admin who painted a cell by hand has said
 * what it looks like -- a value-driven rule silently out-shouting a manual
 * decision would make the grid lie about what was saved.
 *
 * Pure PHP, no WordPress dependency -- this whole `Table` namespace is unit
 * tested as bare `PHPUnit\Framework\TestCase`s with no WordPress loaded.
 *
 * @since 3.4.0
 */
final class CellStyle {

	private string $style;
	private bool $bold;

	private function __construct( string $style, bool $bold ) {
		$this->style = $style;
		$this->bold  = $bold;
	}

	/**
	 * Builds one override from a stored/submitted array, or returns null when
	 * the array cannot describe a legal override. NULL RATHER THAN A REPAIRED
	 * OVERRIDE, matching `CellFormat`'s and `CellRule`'s stance: a style
	 * outside the palette is stale or crafted, and the only safe answer is
	 * that the override never existed. Nothing is normalized into validity.
	 *
	 * @param array<string,mixed> $raw The submitted/stored fields.
	 */
	public static function from_array( array $raw ): ?self {
		$style = isset( $raw['style'] ) && is_string( $raw['style'] ) ? $raw['style'] : '';
		$bold  = ! empty( $raw['bold'] );

		// The palette is the conditional-formatting palette, verbatim: the
		// two systems share one closed map, so a preset name can never be
		// legal on one surface and not the other.
		if ( '' !== $style && ! in_array( $style, CellRule::STYLES, true ) ) {
			return null;
		}

		if ( '' === $style && ! $bold ) {
			// Paints nothing: not an override, and it must not store as one.
			return null;
		}

		return new self( $style, $bold );
	}

	/**
	 * The save-side shape worth storing, or null for "nothing to store"
	 * (a cleared cell). Mirrors `CellFormat::sanitize_for()`'s contract:
	 * an invalid override is refused in the only sense that matters -- it
	 * is never stored, so it can never reach the render seam.
	 */
	public static function sanitize( string $style, bool $bold ): ?self {
		return self::from_array(
			array(
				'style' => $style,
				'bold'  => $bold,
			)
		);
	}

	/**
	 * @return array{style:string,bold?:bool}
	 */
	public function to_array(): array {
		$out = array( 'style' => $this->style );

		// The flag stores only when it is ON, so an unbolded override's
		// stored JSON is the minimal shape (and the round trip is exact:
		// from_array() reads an absent flag as false).
		if ( $this->bold ) {
			$out['bold'] = true;
		}

		return $out;
	}

	/** The palette preset ('' on a bold-only override). */
	public function style(): string {
		return $this->style;
	}

	public function is_bold(): bool {
		return $this->bold;
	}

	/**
	 * The class attribute fragment this override paints with: the preset's
	 * class from CellRule's own map plus, when asked for, the bold class.
	 * Names from the closed maps only -- never the stored style string
	 * itself. A bold-only override answers just the bold class.
	 */
	public function css_class(): string {
		$preset = CellRule::preset_class( $this->style );

		if ( '' === $preset ) {
			return $this->bold ? CellRule::BOLD_CLASS : '';
		}

		return $this->bold ? $preset . ' ' . CellRule::BOLD_CLASS : $preset;
	}
}
