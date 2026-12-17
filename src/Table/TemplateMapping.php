<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * The answer `TemplateMapper::map()` gives: which template column lands on
 * which of the target table's columns, and what is left over on each side.
 *
 * Template columns are named by ORDINAL (their index in the template's own
 * list -- the same ordinal the structure settings use), target columns by
 * KEY. `by` records HOW a pair matched (`label` or `position`), because the
 * preview shows it: a position match is a guess the admin should be able to
 * see and reject before anything is overwritten.
 *
 * Immutable; pure PHP.
 *
 * @since 3.14.0
 */
final class TemplateMapping {

	public const BY_LABEL    = 'label';
	public const BY_POSITION = 'position';

	/** @var list<array{template:int,key:string,by:string}> */
	private array $matches;
	/** @var list<int> */
	private array $unmatched_template;
	/** @var list<string> */
	private array $unmatched_target;

	/**
	 * @param list<array{template:int,key:string,by:string}> $matches
	 * @param list<int>                                      $unmatched_template
	 * @param list<string>                                   $unmatched_target
	 */
	public function __construct( array $matches, array $unmatched_template, array $unmatched_target ) {
		$this->matches            = $matches;
		$this->unmatched_template = $unmatched_template;
		$this->unmatched_target   = $unmatched_target;
	}

	/** @return list<array{template:int,key:string,by:string}> */
	public function matches(): array {
		return $this->matches;
	}

	/**
	 * Template columns with no partner: ignored on apply, and LISTED.
	 *
	 * @return list<int>
	 */
	public function unmatched_template(): array {
		return $this->unmatched_template;
	}

	/**
	 * Target columns no template column landed on: left untouched.
	 *
	 * @return list<string>
	 */
	public function unmatched_target(): array {
		return $this->unmatched_target;
	}

	/**
	 * The target key a template ordinal landed on, or NULL when it is
	 * unmatched -- the lookup the structure remap runs every ordinal through.
	 */
	public function key_for( int $ordinal ): ?string {
		foreach ( $this->matches as $match ) {
			if ( $match['template'] === $ordinal ) {
				return $match['key'];
			}
		}

		return null;
	}

	/**
	 * How a template ordinal matched (`label` / `position`), or NULL.
	 */
	public function by_for( int $ordinal ): ?string {
		foreach ( $this->matches as $match ) {
			if ( $match['template'] === $ordinal ) {
				return $match['by'];
			}
		}

		return null;
	}
}
