<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\FormEntries;

defined( 'ABSPATH' ) || exit;

/**
 * The first `FormEntriesAdapter`: the entries store this plugin OWNS, fed by
 * the `ops404_dt_form_entry` capture hook (see `EntryStore`).
 *
 * It is always registered, on every site, free or Pro, with no other plugin
 * present -- that is the point of the built-in source: forms -> entries ->
 * table works without a commercial form plugin, and third-party glue feeds
 * it with one line. There is no availability probe to run and nothing to
 * guard: the storage is this plugin's own table, created by `Database\Schema`
 * at activation and upgraded at the schema version bump, so the source is as
 * present as this plugin is. An empty store is not "unavailable" -- the
 * import screen renders its own "no forms captured yet" guidance over this
 * source's (empty) section, which is more useful than a vanished nav entry.
 *
 * FORM TITLES: the capture hook carries `$form_id` and `$fields_array` and
 * nothing else (that shape is pinned -- glue snippets already call it), so
 * this source derives a human title from the id: `contact_form` becomes
 * "Contact Form". A richer title registry (a filter naming forms) is a
 * named deferred item, not an accident; ids chosen by the glue author are
 * already human-meaningful.
 *
 * @since 2.8.0
 */
final class BuiltinFormEntriesSource implements FormEntriesAdapter, RepeatingGroups {

	public const ID = 'builtin';

	private EntryStore $store;

	public function __construct( ?EntryStore $store = null ) {
		$this->store = $store ?? new EntryStore();
	}

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Built-in form entries', '404ops-data-tables' );
	}

	public function is_available(): bool {
		return true;
	}

	/**
	 * @return array{forms: array<int,array{id:string,title:string,entries:int}>, truncated: bool}
	 */
	public function list_forms(): array {
		$stored = $this->store->forms();
		$out    = array();

		foreach ( $stored['forms'] as $form ) {
			$out[] = array(
				'id'      => $form['form_id'],
				'title'   => self::title_for( $form['form_id'] ),
				'entries' => $form['entries'],
			);
		}

		return array(
			'forms'     => $out,
			'truncated' => $stored['truncated'],
		);
	}

	/**
	 * @return array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>}|null
	 */
	public function form( string $form_id ): ?array {
		$labels = $this->store->form_labels( $form_id );

		if ( null === $labels ) {
			return null;
		}

		$fields = array();
		foreach ( $labels as $label ) {
			// The built-in store keeps LABELS only -- the capture hook carries
			// values, never the form's own field types -- so the honest type
			// word here is the EMPTY one: "no declaration available". (A
			// declared 'text' would be a mappable type and would WIN over
			// inference in FieldColumnMapper, pinning every column to TEXT
			// and never looking at the values.) The mapper infers each
			// column's type from the stored values -- numbers, dates,
			// emails -- which is exactly the "typed where mappable, inferred
			// where not" split the adapter contract describes.
			$fields[] = array(
				'key'   => $label,
				'label' => $label,
				'type'  => '',
			);
		}

		return array(
			'id'     => $form_id,
			'title'  => self::title_for( $form_id ),
			'fields' => $fields,
		);
	}

	/**
	 * @return \Generator<int,array<string,string>>
	 */
	public function entries( string $form_id ): \Generator {
		return $this->store->entries( $form_id, true );
	}

	/**
	 * The form's repeating groups (dt#29): a field captured as a LIST of
	 * label => value maps. Keyed, like every built-in field, by label; the
	 * sub-fields carry no declared type (the mapper infers it from values).
	 *
	 * @return list<array{key:string,label:string,fields:list<array{key:string,label:string,type:string}>}>
	 */
	public function repeaters( string $form_id ): array {
		$out = array();
		foreach ( $this->store->repeater_layout( $form_id ) as $group ) {
			$fields = array();
			foreach ( $group['fields'] as $label ) {
				$fields[] = array(
					'key'   => $label,
					'label' => $label,
					'type'  => '',
				);
			}
			$out[] = array(
				'key'    => $group['label'],
				'label'  => $group['label'],
				'fields' => $fields,
			);
		}

		return $out;
	}

	/**
	 * @return \Generator<int,array<string,string>>
	 */
	public function repeater_rows( string $form_id, string $repeater_key ): \Generator {
		return $this->store->repeater_rows( $form_id, $repeater_key );
	}

	/**
	 * `contact_form` -> "Contact Form"; a numeric id stays itself. Pure, so
	 * the mapping is unit-assertable.
	 */
	public static function title_for( string $form_id ): string {
		$human = ucwords( trim( str_replace( array( '_', '-', '.' ), ' ', $form_id ) ) );

		return '' !== $human ? $human : $form_id;
	}
}
