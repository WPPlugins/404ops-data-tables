<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Row-identity state a SOURCE DECLARES ITSELF, by position (dt#29, origin
 * #23 P12): a workbook's merged ranges, TablePress's merge markers and its
 * hidden-row flags. Positions are honest for these -- the source says "row 3
 * of what I just gave you" -- so a refresh RE-DERIVES this state from the
 * source instead of carrying the old map, exactly as the import did.
 *
 * Handed to `Importer::resync()`, which calls `resolve()` once the new batch
 * is written and BEFORE it is published, with the new rows' ids in source
 * order; the answer is published in the same single write that promotes the
 * batch, so there is no window in which the new rows are live against the
 * old (stale-id) hidden set -- hidden rows can never flash visible.
 *
 * `resolve()` may throw an `ImportException` (e.g. hidden positions that do
 * not line up with the written rows): the batch is then never published and
 * the table is left untouched -- hidden rows fail closed.
 *
 * @since 3.28.0
 */
final class DeclaredRowState {

	/** @var \Closure(list<int>,array<int,string>):array{hidden?:list<int>|null,spans?:array<int,array<string,mixed>>|null,notes?:list<string>} */
	private \Closure $resolver;

	/**
	 * @param \Closure(list<int>,array<int,string>):array{hidden?:list<int>|null,spans?:array<int,array<string,mixed>>|null,notes?:list<string>} $resolver
	 *   Given the written rows' ids (position order, data rows only) and the
	 *   table's column keys, answers the declared hidden ids and/or span map
	 *   (null or absent = "this source declares nothing of that kind") and
	 *   any report notes.
	 */
	public function __construct( \Closure $resolver ) {
		$this->resolver = $resolver;
	}

	/**
	 * @param list<int>         $ids
	 * @param array<int,string> $keys
	 * @return array{hidden:list<int>|null,spans:array<int,array<string,mixed>>|null,notes:list<string>}
	 * @throws ImportException When the declared state cannot be lined up.
	 */
	public function resolve( array $ids, array $keys ): array {
		$out = ( $this->resolver )( $ids, $keys );

		return array(
			'hidden' => $out['hidden'] ?? null,
			'spans'  => $out['spans'] ?? null,
			'notes'  => $out['notes'] ?? array(),
		);
	}
}
