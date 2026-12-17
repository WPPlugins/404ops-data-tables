<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\FormEntries;

defined( 'ABSPATH' ) || exit;

/**
 * One read-only bridge from a form plugin's stored entries into this plugin's
 * import framework (dt#22, P11).
 *
 * Implementations are registered through `FormEntriesRegistry` and its
 * `ops404_dt_form_entry_sources` filter (see that class for the seam
 * contract). This plugin ships three: `BuiltinFormEntriesSource`, over the
 * entries store this plugin owns (fed by the `ops404_dt_form_entry` capture
 * hook), `GravityFormsSource`, which registers only while
 * `class_exists( 'GFAPI' )`, `FormidableFormsSource`, which registers only
 * while Formidable's model classes are loaded (it has no single facade, so
 * its probe is the set of classes it calls), and `ForminatorFormsSource`,
 * which registers only while the pair of Forminator classes its reads go
 * through is loaded (its facade lacks the completed-entries read the
 * contract needs). Anything else -- an estate sibling -- registers its own
 * adapter through the filter without touching this code.
 *
 * THE CONTRACT, and the two rules every implementation must keep:
 *
 * 1. READ-ONLY ON THE SOURCE, ALWAYS. Mirroring `Import\TablePressSource`'s
 *    and `Import\WpDataTableSource`'s own docblocks: no method here ever
 *    calls an add_/update_/delete_*() WordPress function against the source
 *    plugin's storage, and nothing here writes to the form plugin's own
 *    tables. Writes happen only through `Import\Importer`, against tables
 *    this plugin owns. There is no entry write-back, by design: a refresh
 *    may re-read a form, it may never push rows back into one.
 *
 * 2. NO UNBOUNDED QUERY, AND NO FATAL WITHOUT THE SOURCE PLUGIN. Every read
 *    is bounded (`list_forms()` reports truncation; `entries()` streams in
 *    fixed-size pages, the same discipline as `Data\TableRepository::MAX_LIMIT`
 *    and `WpDataTableSource::manual_table_rows()`), and every reference to
 *    the source plugin's classes sits behind the same availability probe the
 *    implementation answers for -- a form plugin deactivated between an
 *    import and a refresh must produce a named `ImportException`, never a
 *    "class not found" fatal. `FormEntriesImporter::refresh()` is the
 *    failure translator; an implementation reports absence through
 *    `is_available()` / a null `form()` and lets it do so.
 *
 * Shapes (kept as plain arrays, matching the TablePress/wpDataTables
 * sources' precedent, so adapters stay serialisable and test-fixture
 * friendly):
 *
 * - `list_forms()` and `form()`'s fields: a FIELD is
 *   `array{key: string, label: string, type: string}`. `key` is what the
 *   source's own entry rows are keyed by (for the built-in store and
 *   Formidable-style sources it is the label itself; for Gravity Forms it is
 *   the field's numeric id as a string). `label` is the human column header.
 *   `type` is the SOURCE'S OWN field type word ('text', 'number', 'email',
 *   'date', 'name', 'section', ...), passed through verbatim -- or the EMPTY
 *   string when the source genuinely has no field-type information (the
 *   built-in capture store keeps labels only). `FieldColumnMapper` is the
 *   single place that decides what maps onto a `Table\ColumnType` and what
 *   falls back to value inference, so never "help" it by pretending a type
 *   the source did not declare: a declared word WINS over inference.
 *
 * - `entries()` yields one array per entry, keyed by FIELD KEY, every value
 *   already a string (composite values joined, arrays flattened), so the
 *   importer never sees a source-shaped value.
 *
 * @since 2.8.0
 */
interface FormEntriesAdapter {

	/**
	 * Stable machine id, unique across adapters -- half of the imported
	 * table's `source_ref` ("{adapter}:{form}") and the key
	 * `FormEntriesRegistry::find()` answers. Must survive renames of the
	 * adapter's class: a table imported yesterday must still find its source
	 * today.
	 */
	public function id(): string;

	/**
	 * Human source name for screens and messages ("Gravity Forms", not
	 * "gravityforms").
	 */
	public function label(): string;

	/**
	 * Whether this source can serve an import RIGHT NOW -- its plugin present
	 * and its storage reachable. Registration (the registry seeding) answers
	 * "is the plugin's code loaded"; this answers "does it have anything to
	 * offer", so a source registered but drained (or half-deactivated) is
	 * reported here rather than vanishing from the screen silently.
	 */
	public function is_available(): bool;

	/**
	 * Every form this source offers, most relevant first, bounded.
	 *
	 * @return array{forms: array<int,array{id:string,title:string,entries:int}>, truncated: bool}
	 *     `entries` is the stored entry count when the source offers it
	 *     cheaply, -1 when it does not (the screen renders that as "--", it
	 *     never invents a zero). `truncated` is reported, never silent.
	 */
	public function list_forms(): array;

	/**
	 * One form's snapshot: its fields in display order. Null when the form
	 * does not exist (deleted, or the id is foreign to this source) -- the
	 * importer turns that into a named failure, so null must never be
	 * returned for a form that DOES exist.
	 *
	 * @return array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>}|null
	 */
	public function form( string $form_id ): ?array;

	/**
	 * Streams the form's entries, oldest first, in bounded pages -- the full
	 * set, so a refresh reflects every entry, one query per page. Rows are
	 * keyed by field KEY (see the class docblock); keys missing from a given
	 * entry are legitimately absent -- the importer blanks them. Rows that
	 * cannot be decoded at all are skipped rather than yielded as garbage:
	 * a half-readable entry must not become a corrupt table row.
	 *
	 * @return \Generator<int,array<string,string>>
	 */
	public function entries( string $form_id ): \Generator;
}
