<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * One table's DISPLAY STRUCTURE (the merged-cells slice): column groups with
 * a shared spanning header, a second header line (column subtitles), an
 * optional footer row (free-text label plus optional per-column sums), and
 * the one designated column whose identical adjacent values may merge into
 * body rowspans.
 *
 * Everything here is PRESENTATION-ONLY. Nothing in this class feeds a sort
 * key, an export cell, or a stored value: exports stay the FLAT table by
 * construction (Export\TableExporter reads stored rows, never this config),
 * and the render seam consults it only where markup is emitted. A table
 * whose structure settings are all default must render byte-identically to
 * the pre-feature markup -- `is_default()` and the per-key emptiness of the
 * normalized shape are what make that testable.
 *
 * Validation is the codebase's atomic-silence rule: `sanitize_*()` runs on
 * the admin save path, and anything that does not resolve against the REAL
 * columns -- an unknown column key, two groups claiming one column, a group
 * whose columns are not adjacent in the table's order, an over-long label --
 * is DROPPED, never stored and never an error. A group that was valid when
 * it saved but whose column was later deleted degrades the same way on READ:
 * `from_settings()` re-normalizes against nothing (it is type-defensive
 * only), while the RENDER intersection with the visible columns is what
 * makes a half-broken group quietly render as nothing instead of broken
 * markup.
 *
 * Groups are stored under `column_groups` as a list of
 * `{label, columns[]}`; the subtitles under `subheader` as a
 * `{column key: text}` map; the footer under `footer` as
 * `{label, sums}`; and the merge column under `merge_rows` as one key.
 *
 * Pure PHP, no WordPress dependency -- this whole `Table` namespace is unit
 * tested as bare `PHPUnit\Framework\TestCase`s with no WordPress loaded, so
 * text cleaning is done with plain PHP (strip tags, collapse whitespace)
 * rather than `sanitize_text_field()`, and every string is escaped again at
 * the render seam.
 *
 * @since 3.2.0
 */
final class Structure {

	public const MAX_GROUPS = 4;
	/**
	 * Group header rows (dt#29, origin #17 P01 / #23 P12): a group may sit on
	 * header row 1 (directly above the column headings, the original single
	 * group row) up to MAX_LEVELS rows up, each row holding up to MAX_GROUPS
	 * groups. A higher group NESTS: it may contain whole lower groups (and
	 * ungrouped columns) but never cut one in half.
	 */
	public const MAX_LEVELS          = 3;
	public const MAX_GROUP_COLUMNS   = 16;
	public const MAX_LABEL_CHARS     = 120;
	public const MAX_SUBHEADER_CHARS = 120;

	/** @var list<array{label:string,columns:list<string>,level?:int}> */
	private array $groups;
	/** @var array<string,string> */
	private array $subheader;
	private string $footer_label;
	private bool $footer_sums;
	private string $merge_column;

	/**
	 * @param array<int|string,mixed> $groups
	 * @param array<int|string,mixed> $subheader
	 */
	public function __construct( array $groups = array(), array $subheader = array(), string $footer_label = '', bool $footer_sums = false, string $merge_column = '' ) {
		$this->groups       = $this->valid_groups( $groups );
		$this->subheader    = $this->valid_subheader( $subheader );
		$this->footer_label = self::text( $footer_label, self::MAX_LABEL_CHARS );
		$this->footer_sums  = $footer_sums;
		$this->merge_column = preg_match( '/^[a-z0-9_-]{1,64}$/D', $merge_column ) ? $merge_column : '';
	}

	/**
	 * The normalized read: any corrupted settings JSON degrades to the
	 * default, never to a warning and never to broken markup.
	 *
	 * @param array<string,mixed> $settings The table's settings map.
	 */
	public static function from_settings( array $settings ): self {
		$groups    = array();
		$raw_group = $settings['column_groups'] ?? array();
		if ( is_array( $raw_group ) ) {
			foreach ( $raw_group as $group ) {
				if ( ! is_array( $group ) ) {
					continue;
				}
				$columns = array();
				if ( is_array( $group['columns'] ?? null ) ) {
					foreach ( $group['columns'] as $key ) {
						if ( is_string( $key ) ) {
							$columns[] = $key;
						}
					}
				}
				$read = array(
					'label'   => is_string( $group['label'] ?? null ) ? $group['label'] : '',
					'columns' => $columns,
				);
				if ( isset( $group['level'] ) && is_int( $group['level'] ) ) {
					$read['level'] = $group['level'];
				}
				$groups[] = $read;
			}
		}

		$subheader = array();
		$raw_sub   = $settings['subheader'] ?? array();
		if ( is_array( $raw_sub ) ) {
			foreach ( $raw_sub as $key => $text ) {
				if ( is_string( $key ) && is_string( $text ) ) {
					$subheader[ $key ] = $text;
				}
			}
		}

		$footer = is_array( $settings['footer'] ?? null ) ? $settings['footer'] : array();

		return new self(
			$groups,
			$subheader,
			is_string( $footer['label'] ?? null ) ? (string) $footer['label'] : '',
			! empty( $footer['sums'] ),
			is_string( $settings['merge_rows'] ?? null ) ? (string) $settings['merge_rows'] : ''
		);
	}

	/**
	 * The groups; a group on header row 1 carries no `level` key (the
	 * original shape, byte-for-byte), a higher one carries its row.
	 *
	 * @return list<array{label:string,columns:list<string>,level?:int}>
	 */
	public function groups(): array {
		return $this->groups;
	}

	/** The number of group header rows (0 when there are no groups). */
	public function group_levels(): int {
		$levels = 0;
		foreach ( $this->groups as $group ) {
			$levels = max( $levels, $group['level'] ?? 1 );
		}

		return $levels;
	}

	public function has_groups(): bool {
		return array() !== $this->groups;
	}

	/** @return array<string,string> */
	public function subheader(): array {
		return $this->subheader;
	}

	public function footer_label(): string {
		return $this->footer_label;
	}

	public function footer_sums(): bool {
		return $this->footer_sums;
	}

	public function merge_column(): string {
		return $this->merge_column;
	}

	/**
	 * Whether EVERY structural setting is at its default. A default
	 * Structure must change NOTHING: the render seam never consults it, so
	 * a table that never opened the new controls renders the pre-feature
	 * markup byte for byte.
	 */
	public function is_default(): bool {
		return array() === $this->groups
			&& array() === $this->subheader
			&& '' === $this->footer_label
			&& ! $this->footer_sums
			&& '' === $this->merge_column;
	}

	/**
	 * Whether a footer row renders at all: a label, or sums with at least
	 * one sum-able column. Sums cover number and currency columns only --
	 * the types whose values ARE quantities. Date and time are
	 * `ColumnType::is_numeric()` for SORTING, but summing moments is
	 * meaningless, so they are excluded here by the same reasoning.
	 *
	 * @param array<int,ColumnDef> $visible The table's visible columns.
	 */
	public function has_footer( array $visible ): bool {
		if ( '' !== $this->footer_label ) {
			return true;
		}
		if ( ! $this->footer_sums ) {
			return false;
		}
		foreach ( $visible as $col ) {
			if ( self::is_sumable( $col ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The column types a footer sum covers: the quantity family only.
	 */
	public static function is_sumable( ColumnDef $col ): bool {
		return in_array( $col->type(), array( ColumnType::NUMBER, ColumnType::CURRENCY ), true );
	}

	/**
	 * The keys of the visible columns a footer sum covers, in render order.
	 *
	 * @param array<int,ColumnDef> $visible The table's visible columns.
	 * @return list<string>
	 */
	public function sum_keys( array $visible ): array {
		$keys = array();
		if ( ! $this->footer_sums ) {
			return $keys;
		}
		foreach ( $visible as $col ) {
			if ( self::is_sumable( $col ) ) {
				$keys[] = $col->key();
			}
		}
		return $keys;
	}

	/* ------------------------------------------------------------------ *
	 * Save-side sanitizers. Every one validates against the table's REAL  *
	 * column set and stores only what survives; nothing invalid is an     *
	 * error, it is simply never stored.                                   *
	 * ------------------------------------------------------------------ */

	/**
	 * The admin's submitted groups, validated as a whole:
	 *
	 * - every column key must be a REAL column of this table;
	 * - a group's columns are RE-ORDERED into the table's own column order
	 *   (render spans walk the table left to right; a group is its position
	 *   in that order, never the checkbox order it was submitted in);
	 * - a group's columns must be ADJACENT in that order -- colspan spans
	 *   the columns between its first and last member, so a gap would claim
	 *   columns the admin never picked;
	 * - two groups may not claim one column: the LATER submission loses,
	 *   first-wins, so the rendered spans can never overlap;
	 * - a group needs both a label and at least two columns to be worth a
	 *   spanning cell;
	 * - bounded at MAX_GROUPS groups of MAX_GROUP_COLUMNS columns.
	 *
	 * @param array<int|string,mixed> $raw     The submitted
	 *                                         settings[column_groups] array.
	 * @param ColumnSet               $columns The table's real columns.
	 * @return list<array{label:string,columns:list<string>,level?:int}>
	 */
	public static function sanitize_groups( array $raw, ColumnSet $columns ): array {
		$order = $columns->keys();
		$at    = array_flip( $order );

		// Parse every block once, then validate level by level (row 1
		// first), first-wins within a level, so a higher group is always
		// checked against the lower groups that were actually kept.
		$blocks = array();
		foreach ( array_values( $raw ) as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$label = self::text( is_string( $block['label'] ?? null ) ? (string) $block['label'] : '', self::MAX_LABEL_CHARS );
			if ( '' === $label ) {
				continue;
			}
			$level = isset( $block['level'] ) && is_scalar( $block['level'] ) && ctype_digit( (string) $block['level'] ) ? (int) $block['level'] : 1;
			if ( $level < 1 || $level > self::MAX_LEVELS ) {
				continue;
			}

			$picked      = array();
			$raw_columns = is_array( $block['columns'] ?? null ) ? $block['columns'] : array();
			foreach ( array_keys( $raw_columns ) as $key ) {
				$key = (string) $key;
				if ( null === $columns->get( $key ) || isset( $picked[ $key ] ) ) {
					continue;
				}
				$picked[ $key ] = true;
			}
			$picked = array_values(
				array_filter(
					$order,
					static function ( string $key ) use ( $picked ): bool {
						return isset( $picked[ $key ] );
					}
				)
			);

			if ( count( $picked ) < 2 || count( $picked ) > self::MAX_GROUP_COLUMNS ) {
				continue;
			}

			// Adjacent in the table's order.
			$positions = array_map(
				static function ( string $key ) use ( $at ): int {
					return $at[ $key ];
				},
				$picked
			);
			if ( count( $positions ) !== max( $positions ) - min( $positions ) + 1 ) {
				continue;
			}

			$blocks[ $level ][] = array(
				'label'   => $label,
				'columns' => $picked,
			);
		}

		ksort( $blocks );
		$kept   = array();
		$levels = 0;
		foreach ( $blocks as $level_groups ) {
			$used = array();
			$row  = array();
			foreach ( $level_groups as $group ) {
				if ( count( $row ) >= self::MAX_GROUPS ) {
					break;
				}
				$overlap = false;
				foreach ( $group['columns'] as $key ) {
					if ( isset( $used[ $key ] ) ) {
						$overlap = true;
						break;
					}
				}
				// Nesting: never cut a kept lower group in half.
				foreach ( $kept as $lower ) {
					$inside = count( array_intersect( $lower['columns'], $group['columns'] ) );
					if ( 0 !== $inside && count( $lower['columns'] ) !== $inside ) {
						$overlap = true;
						break;
					}
				}
				if ( $overlap ) {
					continue;
				}
				foreach ( $group['columns'] as $key ) {
					$used[ $key ] = true;
				}
				$row[] = $group;
			}
			if ( array() === $row ) {
				continue;
			}

			// Levels are compacted: a row with no surviving group below it
			// moves down, so the header never draws an empty band.
			++$levels;
			foreach ( $row as $group ) {
				if ( $levels > 1 ) {
					$group['level'] = $levels;
				}
				$kept[] = $group;
			}
		}

		return $kept;
	}

	/**
	 * The submitted per-column subtitle texts: unknown keys dropped, text
	 * cleaned and bounded, empties dropped. Visible-column filtering is the
	 * render's job (a column hidden later stops showing its subtitle
	 * without the form needing a re-save).
	 *
	 * @param array<int|string,mixed> $raw     The submitted
	 *                                         settings[subheader] array.
	 * @param ColumnSet               $columns The table's real columns.
	 * @return array<string,string>
	 */
	public static function sanitize_subheader( array $raw, ColumnSet $columns ): array {
		$out = array();
		foreach ( $raw as $key => $text ) {
			$key = (string) $key;
			if ( ! is_string( $text ) || null === $columns->get( $key ) ) {
				continue;
			}
			$clean = self::text( $text, self::MAX_SUBHEADER_CHARS );
			if ( '' !== $clean ) {
				$out[ $key ] = $clean;
			}
		}
		return $out;
	}

	/**
	 * The submitted footer row: a free-text label and the sums switch.
	 *
	 * @param array<int|string,mixed> $raw The submitted settings[footer] array.
	 * @return array{label:string,sums:bool}
	 */
	public static function sanitize_footer( array $raw ): array {
		return array(
			'label' => self::text( is_string( $raw['label'] ?? null ) ? (string) $raw['label'] : '', self::MAX_LABEL_CHARS ),
			'sums'  => ! empty( $raw['sums'] ),
		);
	}

	/**
	 * The submitted merge column: one real column key, or '' (off).
	 *
	 * @param ColumnSet $columns The table's real columns.
	 */
	public static function sanitize_merge( string $raw, ColumnSet $columns ): string {
		return null === $columns->get( $raw ) ? '' : $raw;
	}

	/**
	 * How many of $groups sit on header row $level.
	 *
	 * @param list<array{label:string,columns:list<string>,level?:int}> $groups
	 */
	private static function on_row( array $groups, int $level ): int {
		$count = 0;
		foreach ( $groups as $group ) {
			if ( ( $group['level'] ?? 1 ) === $level ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Constructor-time normalization of ANY untrusted groups array: the
	 * runtime checks below are deliberately redundant with the save-side
	 * sanitizers, because from_settings() also reads a stored JSON blob no
	 * one re-validated since the last write.
	 *
	 * @param array<int|string,mixed> $groups
	 * @return list<array{label:string,columns:list<string>,level?:int}>
	 */
	private function valid_groups( array $groups ): array {
		$out = array();
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			$level = $group['level'] ?? 1;
			if ( ! is_int( $level ) || $level < 1 || $level > self::MAX_LEVELS ) {
				continue;
			}
			if ( self::on_row( $out, $level ) >= self::MAX_GROUPS ) {
				continue;
			}
			$label    = self::text( is_string( $group['label'] ?? null ) ? $group['label'] : '', self::MAX_LABEL_CHARS );
			$columns  = array();
			$raw_keys = is_array( $group['columns'] ?? null ) ? $group['columns'] : array();
			foreach ( $raw_keys as $key ) {
				if ( is_string( $key ) && 1 === preg_match( '/^[a-z0-9_-]{1,64}$/D', $key ) ) {
					$columns[] = $key;
				}
			}
			if ( '' === $label || count( $columns ) < 2 ) {
				continue;
			}
			$entry = array(
				'label'   => $label,
				'columns' => array_slice( $columns, 0, self::MAX_GROUP_COLUMNS ),
			);
			if ( $level > 1 ) {
				$entry['level'] = $level;
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * Constructor-time normalization of ANY untrusted subtitle map.
	 *
	 * @param array<int|string,mixed> $subheader
	 * @return array<string,string>
	 */
	private function valid_subheader( array $subheader ): array {
		$out = array();
		foreach ( $subheader as $key => $text ) {
			if ( is_string( $key ) && is_string( $text ) && 1 === preg_match( '/^[a-z0-9_-]{1,64}$/D', $key ) ) {
				$clean = self::text( $text, self::MAX_SUBHEADER_CHARS );
				if ( '' !== $clean ) {
					$out[ $key ] = $clean;
				}
			}
		}
		return $out;
	}

	/**
	 * Plain-PHP text cleaning for stored free text: tags stripped, runs of
	 * whitespace (including newlines, which a pasted label would carry)
	 * collapsed to single spaces, hard-bounded. The render seam escapes
	 * again, so this is hygiene, not the security boundary.
	 */
	private static function text( string $raw, int $max_chars ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- this class is pure PHP by design (see the class docblock): the Table namespace is unit-tested with no WordPress loaded, so wp_strip_all_tags() would fatal. The render seam escapes again, so this is hygiene, not the security boundary.
		$clean = strip_tags( $raw );
		$clean = preg_replace( '/[\r\n\t ]+/', ' ', $clean );
		$clean = is_string( $clean ) ? trim( $clean ) : '';
		return mb_substr( $clean, 0, $max_chars );
	}
}
