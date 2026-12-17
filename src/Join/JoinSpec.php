<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

defined( 'ABSPATH' ) || exit;

/**
 * The stored definition of one join table: which two tables, which key
 * columns, inner or left, which columns are copied (and what they are
 * called), what the inputs looked like when the result was built, and the
 * last build's counts. Immutable. Stored under the `join_spec` table setting
 * (the `child_link` precedent: ONE key, valid or absent as a whole).
 *
 * WHAT IT NEVER HOLDS: SQL, an expression, a table or column NAME typed by
 * a person. Every value is a table id or a column KEY, and `from_array()`
 * accepts only exact shapes -- unknown fields, wrong types, oversized arrays
 * and malformed keys are all refusals (null), never coercions. Whether the
 * ids and keys still mean anything is decided against the LIVE tables by
 * `JoinValidator`, on every read.
 *
 * OUTPUT KEYS ARE STABLE: result column N is always stored under `c{N}`,
 * its position in `columns()` -- never a live source key -- so a saved view,
 * a column style or a chart built on the result survives every rebuild.
 *
 * INPUT FINGERPRINTS. `inputs()` holds, per side, a DATA fingerprint (the
 * input's active batch and revision -- differs means the result is merely
 * STALE) and a PRIVACY fingerprint (its hidden rows, the visibility of the
 * columns the join uses, its source type and managed state -- differs means
 * the result may now expose something an input hides, so it goes DARK). See
 * JoinFingerprint and JoinGuard.
 *
 * SINCE 3.28.0 (dt#29) four OPTIONAL fields widen what a join can be; each
 * is written only when it differs from the 3.14.0 default, so a plain join
 * keeps its exact stored shape:
 *
 *  - `extra_keys`: up to MAX_KEYS - 1 more key pairs `{left,right,family}`
 *    (a multi-column key; every pair must match);
 *  - `type`: also `right` and `full` (outer joins);
 *  - `cardinality`: `many` lifts the unique-right contract (1:N, M:N) --
 *    the result is then bounded only by the output-row cap, which aborts;
 *  - `mode`: `virtual` -- the join stores no rows and is computed at view
 *    time by the Pro add-on's live path (VirtualJoin).
 *
 * Pure PHP: unit-tested with no WordPress loaded.
 *
 * @since 3.14.0
 */
final class JoinSpec {

	public const SETTING     = 'join_spec';
	public const VERSION     = 1;
	public const INNER       = 'inner';
	public const LEFT        = 'left';
	public const RIGHT       = 'right';
	public const FULL        = 'full';
	public const TYPES       = array( self::INNER, self::LEFT, self::RIGHT, self::FULL );
	public const ONE         = 'one';
	public const MANY        = 'many';
	public const MATERIAL    = 'materialized';
	public const VIRTUAL     = 'virtual';
	public const MAX_KEYS    = 3;
	public const SIDE_LEFT   = 'left';
	public const SIDE_RIGHT  = 'right';
	public const MAX_COLUMNS = 40;
	public const MAX_LABEL   = 100;

	private int $left_id;
	private int $right_id;
	private string $left_key;
	private string $right_key;
	private string $type;
	private string $family;
	/** @var list<array{side:string,key:string,label:string}> */
	private array $columns;
	/** @var array{left:array{data:string,privacy:string},right:array{data:string,privacy:string}}|null */
	private ?array $inputs;
	private JoinStats $stats;
	/** @var list<array{left:string,right:string,family:string}> */
	private array $extra_keys;
	private string $cardinality;
	private string $mode;

	/**
	 * @param list<array{side:string,key:string,label:string}>                                           $columns
	 * @param array{left:array{data:string,privacy:string},right:array{data:string,privacy:string}}|null $inputs
	 * @param list<array{left:string,right:string,family:string}>                                       $extra_keys Since 3.28.0.
	 */
	public function __construct( int $left_id, string $left_key, int $right_id, string $right_key, string $type, string $family, array $columns, ?array $inputs = null, ?JoinStats $stats = null, array $extra_keys = array(), string $cardinality = self::ONE, string $mode = self::MATERIAL ) {
		$this->left_id     = $left_id;
		$this->left_key    = $left_key;
		$this->right_id    = $right_id;
		$this->right_key   = $right_key;
		$this->type        = $type;
		$this->family      = $family;
		$this->columns     = $columns;
		$this->inputs      = $inputs;
		$this->stats       = $stats ?? new JoinStats();
		$this->extra_keys  = $extra_keys;
		$this->cardinality = $cardinality;
		$this->mode        = $mode;
	}

	/** @return list<array{left:string,right:string,family:string}> */
	public function extra_keys(): array {
		return $this->extra_keys;
	}

	/**
	 * Every key column of one side, in pair order (the first pair's first).
	 *
	 * @return list<string>
	 */
	public function keys( string $side ): array {
		$out = array( $this->key( $side ) );
		foreach ( $this->extra_keys as $pair ) {
			$out[] = self::SIDE_LEFT === $side ? $pair['left'] : $pair['right'];
		}

		return $out;
	}

	/**
	 * Every pair's key family, in pair order.
	 *
	 * @return list<string>
	 */
	public function families(): array {
		$out = array( $this->family );
		foreach ( $this->extra_keys as $pair ) {
			$out[] = $pair['family'];
		}

		return $out;
	}

	public function cardinality(): string {
		return $this->cardinality;
	}

	public function mode(): string {
		return $this->mode;
	}

	public function is_virtual(): bool {
		return self::VIRTUAL === $this->mode;
	}

	public function left_id(): int {
		return $this->left_id;
	}

	public function right_id(): int {
		return $this->right_id;
	}

	public function left_key(): string {
		return $this->left_key;
	}

	public function right_key(): string {
		return $this->right_key;
	}

	public function type(): string {
		return $this->type;
	}

	public function family(): string {
		return $this->family;
	}

	/** @return list<array{side:string,key:string,label:string}> */
	public function columns(): array {
		return $this->columns;
	}

	/** @return array{left:array{data:string,privacy:string},right:array{data:string,privacy:string}}|null */
	public function inputs(): ?array {
		return $this->inputs;
	}

	public function stats(): JoinStats {
		return $this->stats;
	}

	public function table_id( string $side ): int {
		return self::SIDE_LEFT === $side ? $this->left_id : $this->right_id;
	}

	public function key( string $side ): string {
		return self::SIDE_LEFT === $side ? $this->left_key : $this->right_key;
	}

	/**
	 * The stable output key of result column $index (0-based position).
	 */
	public static function output_key( int $index ): string {
		return 'c' . ( $index + 1 );
	}

	/**
	 * Every source column key this side reads: its key column plus each
	 * copied column, unique and sorted -- exactly the set the privacy
	 * fingerprint covers, so a column the join does not use can change
	 * visibility without darkening it.
	 *
	 * @return list<string>
	 */
	public function used_keys( string $side ): array {
		$keys = array();
		foreach ( $this->keys( $side ) as $key ) {
			$keys[ $key ] = true;
		}
		foreach ( $this->columns as $column ) {
			if ( $column['side'] === $side ) {
				$keys[ $column['key'] ] = true;
			}
		}
		$out = array_map( 'strval', array_keys( $keys ) );
		sort( $out );

		return $out;
	}

	/**
	 * @param array{left:array{data:string,privacy:string},right:array{data:string,privacy:string}} $inputs
	 */
	public function with_inputs( array $inputs ): self {
		return new self( $this->left_id, $this->left_key, $this->right_id, $this->right_key, $this->type, $this->family, $this->columns, $inputs, $this->stats, $this->extra_keys, $this->cardinality, $this->mode );
	}

	public function with_stats( JoinStats $stats ): self {
		return new self( $this->left_id, $this->left_key, $this->right_id, $this->right_key, $this->type, $this->family, $this->columns, $this->inputs, $stats, $this->extra_keys, $this->cardinality, $this->mode );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		$out = array(
			'version' => self::VERSION,
			'left'    => array(
				'table' => $this->left_id,
				'key'   => $this->left_key,
			),
			'right'   => array(
				'table' => $this->right_id,
				'key'   => $this->right_key,
			),
			'type'    => $this->type,
			'family'  => $this->family,
			'columns' => $this->columns,
			'stats'   => $this->stats->to_array(),
		);
		if ( null !== $this->inputs ) {
			$out['inputs'] = $this->inputs;
		}
		if ( array() !== $this->extra_keys ) {
			$out['extra_keys'] = $this->extra_keys;
		}
		if ( self::ONE !== $this->cardinality ) {
			$out['cardinality'] = $this->cardinality;
		}
		if ( self::MATERIAL !== $this->mode ) {
			$out['mode'] = $this->mode;
		}

		return $out;
	}

	/**
	 * Reads a STORED spec. Null for anything that is not exactly a complete,
	 * well-typed spec WITH input fingerprints (a spec without them is a
	 * half-built join, which is dark by definition).
	 *
	 * @param mixed $raw The stored value (untrusted: a forged or corrupted settings blob).
	 */
	public static function from_array( $raw ): ?self {
		if ( ! is_array( $raw ) || self::VERSION !== ( $raw['version'] ?? null ) ) {
			return null;
		}
		if ( array() !== array_diff( array_keys( $raw ), array( 'version', 'left', 'right', 'type', 'family', 'columns', 'inputs', 'stats', 'extra_keys', 'cardinality', 'mode' ) ) ) {
			return null;
		}

		$left  = self::side( $raw['left'] ?? null );
		$right = self::side( $raw['right'] ?? null );
		if ( null === $left || null === $right || $left['table'] === $right['table'] ) {
			return null;
		}

		$type   = $raw['type'] ?? null;
		$family = $raw['family'] ?? null;
		if ( ! is_string( $type ) || ! in_array( $type, self::TYPES, true ) || ! self::is_family( $family ) ) {
			return null;
		}

		$extra = self::extra_keys_from( $raw['extra_keys'] ?? array() );
		if ( null === $extra ) {
			return null;
		}
		$cardinality = $raw['cardinality'] ?? self::ONE;
		$mode        = $raw['mode'] ?? self::MATERIAL;
		if ( ! in_array( $cardinality, array( self::ONE, self::MANY ), true ) || ! in_array( $mode, array( self::MATERIAL, self::VIRTUAL ), true ) ) {
			return null;
		}

		$columns = self::columns_from( $raw['columns'] ?? null );
		if ( null === $columns ) {
			return null;
		}

		$inputs = self::inputs_from( $raw['inputs'] ?? null );
		if ( null === $inputs ) {
			return null;
		}

		return new self( $left['table'], $left['key'], $right['table'], $right['key'], $type, $family, $columns, $inputs, JoinStats::from_array( $raw['stats'] ?? null ), $extra, $cardinality, $mode );
	}

	/**
	 * @param mixed $value
	 * @phpstan-assert-if-true string $value
	 */
	private static function is_family( $value ): bool {
		return is_string( $value ) && in_array( $value, array( JoinKey::FAMILY_TEXT, JoinKey::FAMILY_NUMBER ), true );
	}

	/**
	 * @param mixed $raw
	 * @return list<array{left:string,right:string,family:string}>|null
	 */
	private static function extra_keys_from( $raw ): ?array {
		if ( ! is_array( $raw ) || count( $raw ) > self::MAX_KEYS - 1 || array_values( $raw ) !== $raw ) {
			return null;
		}
		$out = array();
		foreach ( $raw as $pair ) {
			if ( ! is_array( $pair ) || array( 'family', 'left', 'right' ) !== self::sorted_keys( $pair ) || ! self::is_column_key( $pair['left'] ) || ! self::is_column_key( $pair['right'] ) || ! self::is_family( $pair['family'] ) ) {
				return null;
			}
			$out[] = array(
				'left'   => $pair['left'],
				'right'  => $pair['right'],
				'family' => $pair['family'],
			);
		}

		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return array{table:int,key:string}|null
	 */
	private static function side( $raw ): ?array {
		if ( ! is_array( $raw ) || array( 'key', 'table' ) !== self::sorted_keys( $raw ) ) {
			return null;
		}
		if ( ! is_int( $raw['table'] ) || $raw['table'] < 1 || ! self::is_column_key( $raw['key'] ) ) {
			return null;
		}

		return array(
			'table' => $raw['table'],
			'key'   => $raw['key'],
		);
	}

	/**
	 * @param mixed $raw
	 * @return list<array{side:string,key:string,label:string}>|null
	 */
	private static function columns_from( $raw ): ?array {
		// The size check comes BEFORE any iteration: an oversized array is
		// refused on its count alone.
		if ( ! is_array( $raw ) || array() === $raw || count( $raw ) > self::MAX_COLUMNS || array_values( $raw ) !== $raw ) {
			return null;
		}

		$out  = array();
		$seen = array();
		foreach ( $raw as $column ) {
			if ( ! is_array( $column ) || array( 'key', 'label', 'side' ) !== self::sorted_keys( $column ) ) {
				return null;
			}
			$side  = $column['side'];
			$key   = $column['key'];
			$label = $column['label'];
			if ( ! is_string( $side ) || ! in_array( $side, array( self::SIDE_LEFT, self::SIDE_RIGHT ), true ) || ! self::is_column_key( $key ) || ! is_string( $label ) || '' === $label || mb_strlen( $label, 'UTF-8' ) > self::MAX_LABEL ) {
				return null;
			}
			if ( isset( $seen[ $side . ':' . $key ] ) ) {
				return null;
			}
			$seen[ $side . ':' . $key ] = true;
			$out[]                      = array(
				'side'  => $side,
				'key'   => $key,
				'label' => $label,
			);
		}

		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return array{left:array{data:string,privacy:string},right:array{data:string,privacy:string}}|null
	 */
	private static function inputs_from( $raw ): ?array {
		if ( ! is_array( $raw ) || array( 'left', 'right' ) !== self::sorted_keys( $raw ) ) {
			return null;
		}

		$out = array();
		foreach ( array( 'left', 'right' ) as $side ) {
			$pair = $raw[ $side ];
			if ( ! is_array( $pair ) || array( 'data', 'privacy' ) !== self::sorted_keys( $pair ) || ! self::is_hash( $pair['data'] ) || ! self::is_hash( $pair['privacy'] ) ) {
				return null;
			}
			$out[ $side ] = array(
				'data'    => $pair['data'],
				'privacy' => $pair['privacy'],
			);
		}

		return array(
			'left'  => $out['left'],
			'right' => $out['right'],
		);
	}

	/**
	 * A column KEY as this plugin mints them (c1, c2, ...) -- and as Pro's
	 * opaque keys look. Anything else (spaces, quotes, SQL) is not a key.
	 *
	 * @param mixed $value
	 * @phpstan-assert-if-true string $value
	 */
	public static function is_column_key( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $value );
	}

	/**
	 * @param mixed $value
	 * @phpstan-assert-if-true string $value
	 */
	private static function is_hash( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $value );
	}

	/**
	 * @param array<mixed> $value
	 * @return list<int|string>
	 */
	private static function sorted_keys( array $value ): array {
		$keys = array_keys( $value );
		sort( $keys );

		return $keys;
	}
}
