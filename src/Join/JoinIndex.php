<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

defined( 'ABSPATH' ) || exit;

/**
 * The right ("lookup") side of a join, in memory: each visible right row's
 * copied cells (an ENTRY, in right-row order), and the normalized key ->
 * entries map that probes it.
 *
 * Built only by `JoinEngine::build_index()`; read only by
 * `JoinEngine::stream()`. A UNIQUE index (the 3.14.0 lookup contract, still
 * the default) holds exactly one entry per key; a MANY index (since 3.28.0,
 * 1:N and M:N) may hold several. For right and full outer joins the index
 * also keeps the right rows whose key is blank or unusable (they match
 * nothing, but a right/full join still returns them), and remembers which
 * entries matched so the unmatched ones can be emitted after the left side.
 *
 * Countable: the number of distinct usable keys.
 *
 * Pure PHP.
 *
 * @since 3.28.0
 */
final class JoinIndex implements \Countable {

	/** @var array<int|string,list<int>> normalized key => entry ids */
	private array $map = array();

	/** @var list<list<string>> entry id => copied cells */
	private array $entries = array();

	/** @var array<int,true> entry ids that matched a left row */
	private array $matched = array();

	/**
	 * Adds one entry, keyed (null = a blank/unusable key kept for a
	 * right/full join), and returns its id.
	 *
	 * @param list<string> $payload
	 */
	public function add( ?string $key, array $payload ): int {
		$id              = count( $this->entries );
		$this->entries[] = $payload;
		if ( null !== $key ) {
			$this->map[ $key ][] = $id;
		}

		return $id;
	}

	public function has( string $key ): bool {
		return isset( $this->map[ $key ] );
	}

	/**
	 * The entry ids for a key (empty when none).
	 *
	 * @return list<int>
	 */
	public function ids( string $key ): array {
		return $this->map[ $key ] ?? array();
	}

	/**
	 * @return list<string>
	 */
	public function payload( int $id ): array {
		return $this->entries[ $id ] ?? array();
	}

	public function mark( int $id ): void {
		$this->matched[ $id ] = true;
	}

	/**
	 * The ids of entries no left row matched, in right-row order.
	 *
	 * @return list<int>
	 */
	public function unmatched(): array {
		$out = array();
		foreach ( array_keys( $this->entries ) as $id ) {
			if ( ! isset( $this->matched[ $id ] ) ) {
				$out[] = $id;
			}
		}

		return $out;
	}

	/**
	 * Forgets which entries matched, so the same index can stream the join
	 * again (the builder's dry run, then the write).
	 */
	public function reset(): void {
		$this->matched = array();
	}

	public function count(): int {
		return count( $this->map );
	}
}
