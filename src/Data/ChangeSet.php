<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Data;

defined( 'ABSPATH' ) || exit;

/**
 * A proposed or applied set of changes to one table's rows and columns.
 *
 * This is the same object the AI preview diff renders from AND the thing stored
 * (INVERTED) as an undo snapshot. A literal snapshot of a million-row table is
 * not viable; the inverse of a bounded changeset is.
 *
 * `MAX_CELLS` is a REFUSAL, not a truncation: `exceeds_cap()` is checked at
 * PREVIEW time and the user is told plainly. Silently applying the first 50,000
 * changes of a 60,000-change transform would be data loss wearing a success
 * message.
 *
 * @since 0.1.0
 */
final class ChangeSet {

	public const MAX_CELLS = 50000;

	/** @var array<int,array<string,string>> */
	private array $cell_updates;
	/** @var array<int,array<string,string>> */
	private array $cell_before;
	/** @var array<int,array<string,string>> */
	private array $rows_added;
	/** @var array<int,array<string,string>> */
	private array $rows_removed;
	/** @var array<string,array<string,mixed>> */
	private array $columns_added;
	/** @var array<string,array<string,mixed>> */
	private array $columns_removed;

	/**
	 * @param array<int,array<string,string>>   $cell_updates
	 * @param array<int,array<string,string>>   $cell_before
	 * @param array<int,array<string,string>>   $rows_added
	 * @param array<int,array<string,string>>   $rows_removed
	 * @param array<string,array<string,mixed>> $columns_added
	 * @param array<string,array<string,mixed>> $columns_removed
	 */
	public function __construct(
		array $cell_updates = array(),
		array $cell_before = array(),
		array $rows_added = array(),
		array $rows_removed = array(),
		array $columns_added = array(),
		array $columns_removed = array()
	) {
		$this->cell_updates    = $cell_updates;
		$this->cell_before     = $cell_before;
		$this->rows_added      = $rows_added;
		$this->rows_removed    = $rows_removed;
		$this->columns_added   = $columns_added;
		$this->columns_removed = $columns_removed;
	}

	public function cell_count(): int {
		$total = 0;
		foreach ( $this->cell_updates as $cells ) {
			$total += count( $cells );
		}

		return $total;
	}

	public function is_empty(): bool {
		return array() === $this->cell_updates
			&& array() === $this->rows_added
			&& array() === $this->rows_removed
			&& array() === $this->columns_added
			&& array() === $this->columns_removed;
	}

	public function exceeds_cap(): bool {
		return $this->cell_count() > self::MAX_CELLS;
	}

	public function invert(): self {
		return new self(
			$this->cell_before,
			$this->cell_updates,
			$this->rows_removed,
			$this->rows_added,
			$this->columns_removed,
			$this->columns_added
		);
	}

	public function to_json(): string {
		$encoded = wp_json_encode(
			array(
				'cell_updates'    => $this->cell_updates,
				'cell_before'     => $this->cell_before,
				'rows_added'      => $this->rows_added,
				'rows_removed'    => $this->rows_removed,
				'columns_added'   => $this->columns_added,
				'columns_removed' => $this->columns_removed,
			)
		);

		return is_string( $encoded ) ? $encoded : '{}';
	}

	public static function from_json( string $json ): self {
		$d = json_decode( $json, true );

		if ( ! is_array( $d ) ) {
			return new self();
		}

		return new self(
			isset( $d['cell_updates'] ) && is_array( $d['cell_updates'] ) ? $d['cell_updates'] : array(),
			isset( $d['cell_before'] ) && is_array( $d['cell_before'] ) ? $d['cell_before'] : array(),
			isset( $d['rows_added'] ) && is_array( $d['rows_added'] ) ? $d['rows_added'] : array(),
			isset( $d['rows_removed'] ) && is_array( $d['rows_removed'] ) ? $d['rows_removed'] : array(),
			isset( $d['columns_added'] ) && is_array( $d['columns_added'] ) ? $d['columns_added'] : array(),
			isset( $d['columns_removed'] ) && is_array( $d['columns_removed'] ) ? $d['columns_removed'] : array()
		);
	}

	public function summary(): string {
		$parts = array();

		foreach ( $this->columns_added as $col ) {
			$label   = isset( $col['label'] ) ? (string) $col['label'] : '';
			$parts[] = sprintf(
				/* translators: %s: column name. */
				__( "Adds column '%s'", '404ops-data-tables' ),
				$label
			);
		}

		foreach ( $this->columns_removed as $col ) {
			$label   = isset( $col['label'] ) ? (string) $col['label'] : '';
			$parts[] = sprintf(
				/* translators: %s: column name. */
				__( "Removes column '%s'", '404ops-data-tables' ),
				$label
			);
		}

		$cells = $this->cell_count();
		if ( $cells > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of cells. */
				_n( 'changes %d cell', 'changes %d cells', $cells, '404ops-data-tables' ),
				$cells
			);
		}

		if ( array() !== $this->rows_added ) {
			$parts[] = sprintf(
				/* translators: %d: number of rows. */
				_n( 'adds %d row', 'adds %d rows', count( $this->rows_added ), '404ops-data-tables' ),
				count( $this->rows_added )
			);
		}

		if ( array() !== $this->rows_removed ) {
			$parts[] = sprintf(
				/* translators: %d: number of rows. */
				_n( 'removes %d row', 'removes %d rows', count( $this->rows_removed ), '404ops-data-tables' ),
				count( $this->rows_removed )
			);
		}

		return array() === $parts ? __( 'No changes.', '404ops-data-tables' ) : implode( ', ', $parts ) . '.';
	}

	/** @return array<int,array<string,string>> */
	public function cell_updates(): array {
		return $this->cell_updates;
	}

	/** @return array<int,array<string,string>> */
	public function cell_before(): array {
		return $this->cell_before;
	}

	/** @return array<int,array<string,string>> */
	public function rows_added(): array {
		return $this->rows_added;
	}

	/** @return array<int,array<string,string>> */
	public function rows_removed(): array {
		return $this->rows_removed;
	}

	/** @return array<string,array<string,mixed>> */
	public function columns_added(): array {
		return $this->columns_added;
	}

	/** @return array<string,array<string,mixed>> */
	public function columns_removed(): array {
		return $this->columns_removed;
	}
}
