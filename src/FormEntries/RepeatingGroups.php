<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\FormEntries;

defined( 'ABSPATH' ) || exit;

/**
 * The OPTIONAL second half of a form-entries adapter (dt#29, origin #22
 * P11): a source whose forms have REPEATING GROUPS -- a repeater / list
 * field whose every submission carries zero or more items of the same
 * sub-fields ("guests", "line items", "children") -- exposes them here, and
 * `FormEntriesImporter` turns each group into a LINKED CHILD TABLE (one row
 * per item, keyed back to its entry) instead of one flattened cell.
 *
 * The link is the existing parent/child model (`Frontend\ChildTables`): the
 * parent table gains an "Entry ID" column, every child row carries the same
 * entry id, and the parent's `child_link` joins the two -- so each entry's
 * detail drawer lists its own items, filtered, sorted and refreshed exactly
 * like any linked child table.
 *
 * CONTRACT, on top of `FormEntriesAdapter`'s (read-only, bounded, no fatal
 * without the source plugin):
 *
 * - A repeating group is listed by `repeaters()`, NEVER in `form()`'s
 *   `fields` -- its values are rows of their own, not a cell.
 * - Every row `entries()` yields carries the entry's id under `ENTRY_KEY`
 *   (a reserved key no real field may use), and every item
 *   `repeater_rows()` yields carries the SAME id under the same key. That
 *   shared value is the whole link.
 * - Sub-field shapes are the field shape `FormEntriesAdapter` documents
 *   (`key`, `label`, `type`); item values are strings, keyed by sub-field
 *   key.
 *
 * Shipped by `BuiltinFormEntriesSource` (the capture hook accepts a list of
 * label => value maps as one field's value). Other adapters opt in by
 * implementing this interface; the importer treats an adapter that does not
 * as having no repeating groups, exactly as before.
 *
 * @since 3.28.0
 */
interface RepeatingGroups {

	/** The reserved key carrying an entry's id in entry rows and item rows. */
	public const ENTRY_KEY = '_entry_id';

	/** The label of the id column on the parent and every child table (fixed, so a site language change never reads as a changed form layout). */
	public const ENTRY_LABEL = 'Entry ID';

	/**
	 * The form's repeating groups, in form order.
	 *
	 * @return list<array{key:string,label:string,fields:list<array{key:string,label:string,type:string}>}>
	 */
	public function repeaters( string $form_id ): array;

	/**
	 * Every item of one repeating group across the form's entries, oldest
	 * entry first, items in submission order, streamed in bounded pages.
	 * Each item is keyed by sub-field key, plus `ENTRY_KEY`.
	 *
	 * @return \Generator<int,array<string,string>>
	 */
	public function repeater_rows( string $form_id, string $repeater_key ): \Generator;
}
