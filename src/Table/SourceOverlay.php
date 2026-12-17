<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * KEY-BASED DIFF OVERLAYS (dt#29, origin #18 P02 / #22 P11): local cell
 * edits on a table whose source this plugin re-reads, kept as an overlay
 * keyed by SOURCE-SIDE ROW IDENTITY and re-applied after every refresh.
 *
 * Before this, `Edit\SourceGate` honestly refused every local edit on a
 * refreshable table, because a refresh mints new row ids and a positional
 * overlay would misapply the moment a source reorders. The admin now names
 * a KEY COLUMN -- a column whose value identifies the row in the source
 * (an SKU, an entry id, an email) -- and each local edit is stored as
 * `(key value, column) -> { base, value }`:
 *
 *  - `b` (base): the SOURCE value the edit was made against;
 *  - `v` (value): the admin's local value.
 *
 * THE RE-APPLY RULE (one row of the incoming source, key K, column C,
 * incoming source value S, after the table's source transformations):
 *
 *  | Incoming S        | Outcome                                         |
 *  |-------------------|-------------------------------------------------|
 *  | S === b           | APPLIED: the local value v lands in the cell     |
 *  | S === v           | RETIRED: the source now says what the edit said; |
 *  |                   | the entry is removed and counted in the report   |
 *  | anything else     | CONFLICT (`source_changed`): S lands -- the      |
 *  |                   | source wins on the page -- and the entry is KEPT |
 *  |                   | with S beside it until an admin resolves it      |
 *  | K absent          | ORPHANED (`key_missing`): kept, never dropped;   |
 *  |                   | if K returns with S === b it applies again       |
 *
 * Nothing is silently dropped and nothing is silently overwritten: every
 * conflict and orphan stays listed, with its base, local and current source
 * values, until the admin chooses "keep my edit" (the edit is rebased onto
 * the current source value and re-applied) or "use the source" (the entry is
 * removed). A conflicted entry whose source later returns to the base
 * re-applies by itself; one whose source later matches the local value
 * retires by itself.
 *
 * WHY THE SOURCE WINS A CONFLICT ON THE PAGE: the edit was a decision about
 * a value that no longer exists. Re-applying it over a changed source would
 * publish a correction to something nobody has looked at; showing the new
 * source and holding the edit for review is the reversible answer.
 *
 * KEYS MUST BE UNIQUE AND NON-BLANK. A key column with a blank or repeated
 * value cannot identify rows; overlay mode refuses to start on one, and a
 * refresh whose source brings a blank or duplicate key REFUSES TO PUBLISH
 * (`Import\OverlayPass` reports it; the importer throws before promotion,
 * so the table is left untouched).
 *
 * STORED IN TABLE SETTINGS (`source_overlay`): `{key: column key, edits:
 * {key value: {column key: {b, v[, st, s]}}}}`, written only through
 * `TableRepository::update_source_pipeline()` and the refresh's own atomic
 * promotion -- an ordinary editor save can neither erase nor forge it.
 * BOUNDED: MAX_EDITS cells, key values up to MAX_KEY characters, values up
 * to MAX_VALUE; a write past a bound is REFUSED (null), never truncated.
 *
 * Pure PHP, no WordPress dependency.
 *
 * @since 3.28.0
 */
final class SourceOverlay {

	/** The table-settings key the overlay is stored under. */
	public const SETTING = 'source_overlay';

	/** Overlaid cells per table. */
	public const MAX_EDITS = 2000;

	/** Longest key value, in characters. */
	public const MAX_KEY = 191;

	/** Longest base/local/source value kept, in characters. */
	public const MAX_VALUE = 4000;

	public const STATE_CONFLICT = 'conflict';
	public const STATE_ORPHAN   = 'orphan';

	private string $key;

	/** @var array<string,array<string,array{b:string,v:string,st?:string,s?:string}>> */
	private array $edits;

	/**
	 * @param array<string,array<string,array{b:string,v:string,st?:string,s?:string}>> $edits Already normalized.
	 */
	private function __construct( string $key, array $edits ) {
		$this->key   = $key;
		$this->edits = $edits;
	}

	public static function off(): self {
		return new self( '', array() );
	}

	/**
	 * Overlay mode keyed on $column, with no edits yet.
	 */
	public static function keyed( string $column ): self {
		return new self( self::column_key( $column ) ?? '', array() );
	}

	/**
	 * Reads the stored value (or anything untrusted). Malformed entries are
	 * dropped; entries past MAX_EDITS are dropped.
	 *
	 * @param mixed $raw
	 */
	public static function from_array( $raw ): self {
		if ( ! is_array( $raw ) ) {
			return self::off();
		}

		$key = self::column_key( $raw['key'] ?? '' );
		if ( null === $key || '' === $key ) {
			return self::off();
		}

		$edits = array();
		$total = 0;
		$list  = is_array( $raw['edits'] ?? null ) ? $raw['edits'] : array();
		foreach ( $list as $row_key => $columns ) {
			$row_key = (string) $row_key;
			if ( '' === trim( $row_key ) || mb_strlen( $row_key ) > self::MAX_KEY || ! is_array( $columns ) ) {
				continue;
			}
			foreach ( $columns as $col => $entry ) {
				if ( $total >= self::MAX_EDITS ) {
					break 2;
				}
				$col   = self::column_key( $col );
				$entry = self::entry( $entry );
				if ( null === $col || '' === $col || null === $entry || $col === $key ) {
					continue;
				}
				$edits[ $row_key ][ $col ] = $entry;
				++$total;
			}
		}

		return new self( $key, $edits );
	}

	/**
	 * @param mixed $raw
	 * @return array{b:string,v:string,st?:string,s?:string}|null
	 */
	private static function entry( $raw ): ?array {
		if ( ! is_array( $raw ) || ! is_string( $raw['b'] ?? null ) || ! is_string( $raw['v'] ?? null ) ) {
			return null;
		}
		if ( mb_strlen( $raw['b'] ) > self::MAX_VALUE || mb_strlen( $raw['v'] ) > self::MAX_VALUE ) {
			return null;
		}

		$entry = array(
			'b' => $raw['b'],
			'v' => $raw['v'],
		);

		$state = $raw['st'] ?? '';
		if ( self::STATE_CONFLICT === $state && is_string( $raw['s'] ?? null ) && mb_strlen( $raw['s'] ) <= self::MAX_VALUE ) {
			$entry['st'] = self::STATE_CONFLICT;
			$entry['s']  = $raw['s'];
		} elseif ( self::STATE_ORPHAN === $state ) {
			$entry['st'] = self::STATE_ORPHAN;
		}

		return $entry;
	}

	/**
	 * @param mixed $raw
	 */
	private static function column_key( $raw ): ?string {
		if ( ! is_string( $raw ) ) {
			return null;
		}
		if ( '' === $raw ) {
			return '';
		}

		return 1 === preg_match( '/^[a-z0-9_-]{1,64}$/D', $raw ) ? $raw : null;
	}

	/** Whether overlay mode is on (a key column is named). */
	public function is_active(): bool {
		return '' !== $this->key;
	}

	public function key_column(): string {
		return $this->key;
	}

	public function count(): int {
		$total = 0;
		foreach ( $this->edits as $columns ) {
			$total += count( $columns );
		}

		return $total;
	}

	/**
	 * Entries awaiting review: conflicts and orphans.
	 *
	 * @return list<array{key:string,col:string,b:string,v:string,st:string,s:string}>
	 */
	public function pending(): array {
		$out = array();
		foreach ( $this->edits as $row_key => $columns ) {
			foreach ( $columns as $col => $entry ) {
				if ( isset( $entry['st'] ) ) {
					$out[] = array(
						'key' => (string) $row_key,
						'col' => (string) $col,
						'b'   => $entry['b'],
						'v'   => $entry['v'],
						'st'  => $entry['st'],
						's'   => $entry['s'] ?? '',
					);
				}
			}
		}

		return $out;
	}

	/**
	 * @return array{b:string,v:string,st?:string,s?:string}|null
	 */
	public function entry_for( string $row_key, string $col ): ?array {
		return $this->edits[ $row_key ][ $col ] ?? null;
	}

	/**
	 * The stored edits map.
	 *
	 * @return array<string,array<string,array{b:string,v:string,st?:string,s?:string}>>
	 */
	public function edits(): array {
		return $this->edits;
	}

	/**
	 * @return array{key:string,edits:array<string,array<string,array{b:string,v:string,st?:string,s?:string}>>}
	 */
	public function to_array(): array {
		return array(
			'key'   => $this->key,
			'edits' => $this->edits,
		);
	}

	/**
	 * Records one local edit of the cell ($row_key, $col) whose CURRENT
	 * live value is $current. The base is the source value the edit is made
	 * against: an entry already applied keeps its original base (the cell
	 * shows the local value, not the source's); a fresh edit -- or an edit
	 * of a conflicted cell, which shows the CURRENT source value -- takes
	 * $current. An edit back to the base removes the entry (the cell agrees
	 * with its source again).
	 *
	 * @return self|null The next overlay, or null when refused: overlay mode
	 *   off, the key column itself, a blank or over-long key, an over-long
	 *   value, or the MAX_EDITS bound.
	 */
	public function record( string $row_key, string $col, string $current, string $value ): ?self {
		if ( ! $this->is_active() || $col === $this->key || null === self::column_key( $col ) || '' === $col ) {
			return null;
		}
		if ( '' === trim( $row_key ) || mb_strlen( $row_key ) > self::MAX_KEY ) {
			return null;
		}
		if ( mb_strlen( $value ) > self::MAX_VALUE || mb_strlen( $current ) > self::MAX_VALUE ) {
			return null;
		}

		$existing = $this->edits[ $row_key ][ $col ] ?? null;
		$base     = null !== $existing && ! isset( $existing['st'] ) ? $existing['b'] : $current;

		$edits = $this->edits;
		if ( $value === $base ) {
			unset( $edits[ $row_key ][ $col ] );
			if ( array() === ( $edits[ $row_key ] ?? array() ) ) {
				unset( $edits[ $row_key ] );
			}

			return new self( $this->key, $edits );
		}

		if ( null === $existing && $this->count() >= self::MAX_EDITS ) {
			return null;
		}

		$edits[ $row_key ][ $col ] = array(
			'b' => $base,
			'v' => $value,
		);

		return new self( $this->key, $edits );
	}

	/**
	 * "Keep my edit" for a conflict: rebases the entry onto the current
	 * source value, so the next refresh applies it again. The caller writes
	 * the local value into the live row in the same operation. Null when
	 * there is no conflicted entry there.
	 */
	public function keep( string $row_key, string $col ): ?self {
		$entry = $this->edits[ $row_key ][ $col ] ?? null;
		if ( null === $entry || self::STATE_CONFLICT !== ( $entry['st'] ?? '' ) ) {
			return null;
		}

		$edits                     = $this->edits;
		$edits[ $row_key ][ $col ] = array(
			'b' => $entry['s'] ?? '',
			'v' => $entry['v'],
		);

		return new self( $this->key, $edits );
	}

	/**
	 * "Use the source" / "discard": removes one entry, any state. Null when
	 * there is none.
	 */
	public function discard( string $row_key, string $col ): ?self {
		if ( ! isset( $this->edits[ $row_key ][ $col ] ) ) {
			return null;
		}

		$edits = $this->edits;
		unset( $edits[ $row_key ][ $col ] );
		if ( array() === $edits[ $row_key ] ) {
			unset( $edits[ $row_key ] );
		}

		return new self( $this->key, $edits );
	}

	/**
	 * The next overlay after a refresh, given the per-entry outcomes the
	 * refresh pass computed. Package-level helper for `Import\OverlayPass`.
	 *
	 * @param array<string,array<string,array{b:string,v:string,st?:string,s?:string}>> $edits
	 */
	public function with_edits( array $edits ): self {
		return new self( $this->key, $edits );
	}
}
