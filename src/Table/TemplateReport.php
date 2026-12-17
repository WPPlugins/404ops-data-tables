<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * What applying a template did, unit by unit: the "N applied, M skipped, and
 * why" the admin is owed.
 *
 * A unit is one thing a template can do to a table: the display settings (one
 * unit), each matched column, each column group, the subtitle row, the merge
 * column, the row-grouping column. Every unit is EITHER applied or skipped --
 * never silently dropped -- and a skip carries a CLOSED reason code, so the
 * text shown for it is translatable, cannot be forged from a URL, and cannot
 * drift from the rule that produced it.
 *
 * The same object is the PREVIEW (what an apply WOULD do) and the RECEIPT
 * (what it did): `TemplatePlanner` builds it once and both screens read it.
 *
 * REASON CODES (the closed set; `Admin\TemplatesScreen::reason_text()` is
 * their one renderer)
 *
 *  - no_matching_column     a template column found no partner (ignored, listed)
 *  - format_type_mismatch   display format not applied: the column types differ
 *  - rules_type_mismatch    conditional-format rules not applied: the types differ
 *  - filter_type_mismatch   filter style not applied: incompatible types
 *  - group_member_unmatched a column group was dropped whole: a member has no partner
 *  - group_refused          a column group was dropped whole: the table's columns cannot hold it
 *  - structure_refused      NO column group survived, so the table's own groups were kept
 *  - subheader_unmatched    a column subtitle was dropped: its column has no partner
 *  - merge_unmatched        the merge column was kept as it was: its column has no partner
 *  - group_by_unmatched     the row-grouping column was kept as it was: its column has no partner
 *  - preset_unmatched       a filter preset was not applied: a column it names has no partner
 *  - view_unmatched         a saved view was not applied: a column it names has no partner
 *  - preset_refused         a filter preset was not applied: the table's filter rules refuse it
 *  - view_refused           a saved view was not applied: the table's filter rules refuse it
 *  - preset_limit           a filter preset was not applied: the table already holds the most it can
 *  - view_limit             a saved view was not applied: the table already holds the most it can
 *  - queries_unvalidated    a named query was not applied: no grammar check was available (pure planner only)
 *
 * APPLIED-ONLY CODES (dt#29): `column_retyped` (a column took the template's
 * type), `date_order` (the subject is the order set), `preset` / `view` (the
 * subject is the query's name), alongside slice 1's `settings`, `column`,
 * `group`, `subheader`, `merge_rows`, `group_by`.
 *
 * Pure PHP, no WordPress dependency.
 *
 * @since 3.14.0
 */
final class TemplateReport {

	public const APPLIED = 'applied';
	public const SKIPPED = 'skipped';

	/** @var list<array{status:string,code:string,subject:string,ordinal:int}> */
	private array $entries = array();

	/**
	 * @param int $ordinal The template column this unit concerns, or -1 when it concerns none.
	 */
	public function applied( string $code, string $subject = '', int $ordinal = -1 ): void {
		$this->entries[] = array(
			'status'  => self::APPLIED,
			'code'    => $code,
			'subject' => $subject,
			'ordinal' => $ordinal,
		);
	}

	/**
	 * @param int $ordinal The template column this unit concerns, or -1 when it concerns none.
	 */
	public function skipped( string $code, string $subject = '', int $ordinal = -1 ): void {
		$this->entries[] = array(
			'status'  => self::SKIPPED,
			'code'    => $code,
			'subject' => $subject,
			'ordinal' => $ordinal,
		);
	}

	/** @return list<array{status:string,code:string,subject:string,ordinal:int}> */
	public function entries(): array {
		return $this->entries;
	}

	public function applied_count(): int {
		return $this->count( self::APPLIED );
	}

	public function skipped_count(): int {
		return $this->count( self::SKIPPED );
	}

	/** @return list<array{status:string,code:string,subject:string,ordinal:int}> */
	public function skipped_entries(): array {
		return array_values(
			array_filter(
				$this->entries,
				static function ( array $entry ): bool {
					return self::SKIPPED === $entry['status'];
				}
			)
		);
	}

	/**
	 * The skip entries that concern one template column, for the preview's
	 * per-column notes.
	 *
	 * @return list<string> Reason codes.
	 */
	public function skip_codes_for( int $ordinal ): array {
		$codes = array();
		foreach ( $this->skipped_entries() as $entry ) {
			if ( $entry['ordinal'] === $ordinal ) {
				$codes[] = $entry['code'];
			}
		}

		return $codes;
	}

	private function count( string $status ): int {
		$n = 0;
		foreach ( $this->entries as $entry ) {
			if ( $status === $entry['status'] ) {
				++$n;
			}
		}

		return $n;
	}
}
