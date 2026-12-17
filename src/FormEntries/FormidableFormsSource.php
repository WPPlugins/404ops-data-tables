<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\FormEntries;

defined( 'ABSPATH' ) || exit;

/**
 * The Formidable Forms adapter: reads a Formidable install's own entries
 * through its model classes and offers them as a `FormEntriesAdapter`
 * source.
 *
 * GUARDED, EVERY CALL: Formidable has no single facade like `GFAPI`, so the
 * probe is the exact set of model classes this adapter calls --
 * `FrmForm`, `FrmField`, `FrmEntry`, `FrmEntryMeta`, `FrmFieldFactory`
 * (verified present, by those names, in the free plugin's autoloader on a
 * current install). `is_present()` is the whole Formidable conditional: the
 * registry seeds this adapter only while it answers true, and every method
 * re-probes it before its first Formidable call. A form plugin can be
 * deactivated while an import screen sits open in another tab; the registry
 * seeding answers for request start, the per-call probe answers for the
 * request itself, and `FormEntriesImporter::refresh()` turns a false probe
 * into a named ImportException -- never a "class not found" fatal. PHPStan
 * verifies both sides of every guard.
 *
 * PUBLIC API ONLY, READ-ONLY, ALWAYS -- every call below is a read the free
 * plugin's own entry list and meta readers are built on (surveyed against
 * the current free source, where each signature comes from):
 *
 * - `FrmForm::get_published_forms( array(), $limit, 'exclude' )` -- the
 *   published, non-template, top-level form lister Formidable's own forms
 *   screen uses; the `'exclude'` child handling keeps repeating-field child
 *   forms out of the list.
 * - `FrmForm::getOne( $id )` for a form's existence and title.
 * - `FrmField::get_all_for_form( $form_id, '', 'exclude', 'include' )` --
 *   the form's fields in builder order (defaults: embedded forms excluded).
 * - `FrmEntry::getAll( $where, $order_by, $limit, true )` with
 *   `array( 'it.form_id' => $id, 'it.is_draft' => 0 )`, `' ORDER BY it.id ASC'`
 *   and an `'offset, size'` limit string -- the exact call shape of
 *   `FrmEntriesListHelper`'s own entry listing, with `$meta = true` so each
 *   entry object arrives carrying its decoded `->metas` keyed by field id.
 * - `FrmEntryMeta::get_meta_value( $entry, $field_id )` -- the official
 *   per-field value reader (metas-backed, no extra query once `getAll()`
 *   has loaded them).
 * - `FrmEntry::getRecordCount( array( 'it.form_id' => $id, 'it.is_draft' => 0 ) )`
 *   for the per-form counts -- Formidable's own forms list counts entries
 *   per form the same way, refined here to completed entries so the screen's
 *   count matches what `entries()` actually yields.
 *
 * No CRUD, no `FrmEntry::create/update/destroy`, no direct queries against
 * `frm_items`/`frm_item_metas` from this file -- nothing that writes to
 * Formidable storage of any kind. There is no entry write-back, by design.
 *
 * FIELD -> COLUMN MAPPING, and where Formidable needs help:
 *
 * - A Formidable field's `key` here is the field's LABEL -- the interface's
 *   documented "Formidable-style" keying, the same shape the built-in
 *   capture store stores (labels are what a `ops404_dt_form_entry` capture
 *   and a Formidable form both present to a human). Labels can duplicate, so
 *   keys are made injective with a plain ordinal ("Email", "Email 2", ...),
 *   re-derived until free -- and a blank label falls back to its positional
 *   "Field N", the built-in store's own convention. A later label rename is
 *   exactly the changed-fields refusal the importer already names.
 * - `label` passes Formidable's own field name through; `type` passes
 *   Formidable's own type word verbatim (`text`, `number`, `name`, ...) for
 *   `FieldColumnMapper` to translate. Formidable's URL field is typed `url`
 *   (GF's word is `website`), so the mapper carries both.
 * - COMBO fields -- `name`, `address`, `credit-card` -- store ONE meta per
 *   entry: a decoded array keyed by sub-field name ("first", "last", ...).
 *   The merge is Formidable's own job and it has an API for it:
 *   `FrmFieldFactory::get_field_object( $field )->get_display_value()`
 *   renders the display value for any field type -- names joined with
 *   spaces, multi-selects joined with ", " -- the same call Formidable's
 *   entry list builds on. This adapter routes every field value through it
 *   (guarded, then flattened to a scalar), falling back to its own flatten-
 *   and-join only if that class is somehow absent.
 * - PRESENTATIONAL types -- `divider`/`end_divider` (section headings),
 *   `break` (page breaks), `html`, `form` (embedded forms), `captcha`,
 *   `submit` -- carry no entry meta and no column a table should carry, so
 *   they are skipped at the source and never become columns. A repeating
 *   section's CHILD fields are real value fields and do become columns
 *   (`get_all_for_form()` includes them by default); the child ENTRIES that
 *   hold their submitted values live in Formidable's repeating-entry store
 *   and are out of this adapter's scope by design -- expanding them is
 *   named in the dt#22 plan as later work.
 *
 * ENTRY SCOPE: only completed entries are offered -- `it.is_draft = 0`.
 * Drafts are in-progress saves, not entries a table should show (and the
 * source's own meta readers exclude them the same way); free Formidable
 * keeps no trash, so a deleted entry is simply gone. Sorted by entry id
 * ascending so page boundaries are deterministic across refreshes.
 *
 * @since 2.9.0
 */
final class FormidableFormsSource implements FormEntriesAdapter {

	public const ID = 'formidable';

	/** Bound on how many forms one list_forms() call surfaces -- reported when hit. */
	public const MAX_FORMS = 200;

	/** Entry page size for FrmEntry::getAll() -- one bounded Formidable query per page. */
	public const PAGE_SIZE = 250;

	/**
	 * The exact model classes this adapter calls, all by their free-plugin
	 * names, probed with literal `class_exists()` checks (the shape
	 * `GravityFormsSource`'s `GFAPI` probe uses): the availability probe is
	 * "all of these exist" -- one missing class is a half-loaded Formidable
	 * and is treated as absent, never as something to half-read.
	 */
	public static function is_present(): bool {
		return class_exists( 'FrmForm' )
			&& class_exists( 'FrmField' )
			&& class_exists( 'FrmEntry' )
			&& class_exists( 'FrmEntryMeta' )
			&& class_exists( 'FrmFieldFactory' );
	}

	/** Formidable field types that never carry an entry meta; skipped at the source. */
	private const NON_VALUE_TYPES = array( 'divider', 'end_divider', 'break', 'html', 'form', 'captcha', 'submit' );

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Formidable Forms', '404ops-data-tables' );
	}

	public function is_available(): bool {
		return self::is_present();
	}

	/**
	 * @return array{forms: array<int,array{id:string,title:string,entries:int}>, truncated: bool}
	 */
	public function list_forms(): array {
		// The classes this method itself calls. The probe is repeated
		// literally at every read site (not hoisted into `is_present()`)
		// because a half-deactivation between two calls must degrade THIS
		// read, and because it is what lets the analyser vouch for the
		// guarded calls -- exactly the discipline of the GFAPI guards.
		if ( ! class_exists( 'FrmForm' ) || ! class_exists( 'FrmEntry' ) ) {
			return array(
				'forms'     => array(),
				'truncated' => false,
			);
		}

		/**
		 * Defined as mixed, not a pretended array shape: FrmForm exists only
		 * on a Formidable install and this repo cannot pin its signature, so
		 * the guard above is a real check, not a redundant one.
		 *
		 * @var mixed $forms
		 */
		$forms = \FrmForm::get_published_forms( array(), self::MAX_FORMS + 1, 'exclude' );
		$forms = is_array( $forms ) ? array_values( $forms ) : array();

		$truncated = count( $forms ) > self::MAX_FORMS;
		$forms     = array_slice( $forms, 0, self::MAX_FORMS );

		$out = array();
		foreach ( $forms as $form ) {
			$id = self::form_id_of( $form );

			$out[] = array(
				'id'      => $id,
				'title'   => self::form_title_of( $form ),
				'entries' => self::entry_count( $id ),
			);
		}

		return array(
			'forms'     => $out,
			'truncated' => $truncated,
		);
	}

	/**
	 * @return array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>}|null
	 */
	public function form( string $form_id ): ?array {
		$numeric = self::numeric_form_id( $form_id );

		if ( null === $numeric || ! class_exists( 'FrmForm' ) || ! class_exists( 'FrmField' ) ) {
			return null;
		}

		/**
		 * @var mixed $form
		 */
		$form = \FrmForm::getOne( $numeric );

		if ( ! is_object( $form ) ) {
			return null;
		}

		$fields = array();

		foreach ( self::mapped_fields( self::raw_fields( $numeric ) ) as $mapped ) {
			$fields[] = array(
				'key'   => $mapped['key'],
				'label' => $mapped['label'],
				'type'  => self::field_prop( $mapped['field'], 'type' ),
			);
		}

		return array(
			'id'     => (string) $numeric,
			'title'  => self::form_title_of( $form ),
			'fields' => $fields,
		);
	}

	/**
	 * @return \Generator<int,array<string,string>>
	 */
	public function entries( string $form_id ): \Generator {
		$numeric = self::numeric_form_id( $form_id );

		if ( null === $numeric || ! class_exists( 'FrmForm' ) || ! class_exists( 'FrmField' ) || ! class_exists( 'FrmEntry' ) ) {
			return;
		}

		/**
		 * @var mixed $form
		 */
		$form = \FrmForm::getOne( $numeric );

		if ( ! is_object( $form ) ) {
			return;
		}

		// Field order and keys exactly as `form()` reported them: `FrmEntry::
		// getAll( ..., true )` pre-loads each entry's decoded `->metas`, so
		// value extraction reads what Formidable handed us, in the same
		// order the form snapshot lists.
		$fields = self::mapped_fields( self::raw_fields( $numeric ) );

		if ( array() === $fields ) {
			return;
		}

		$offset = 0;

		for ( ;; ) {
			/**
			 * The list helper's own read shape: completed entries of this
			 * form, oldest first, `'offset, size'` limit (sanitized inside
			 * `getAll()` by `FrmDb::esc_limit()`), metas loaded and decoded.
			 *
			 * @var mixed $entries
			 */
			$entries = \FrmEntry::getAll(
				array(
					'it.form_id'  => $numeric,
					'it.is_draft' => 0,
				),
				' ORDER BY it.id ASC',
				sprintf( '%1$d, %2$d', $offset, self::PAGE_SIZE ),
				true
			);
			$entries = is_array( $entries ) ? array_values( $entries ) : array();

			if ( array() === $entries ) {
				return;
			}

			foreach ( $entries as $entry ) {
				$row = $this->entry_row( $fields, $entry );

				if ( array() !== $row ) {
					yield $row;
				}
			}

			$offset += count( $entries );

			if ( count( $entries ) < self::PAGE_SIZE ) {
				return;
			}
		}
	}

	/**
	 * One stored entry -> one row keyed by field key. Unreadable entry
	 * shapes yield nothing (the interface's skip-don't-garbage rule).
	 *
	 * @param array<int,array{field:mixed,key:string,label:string}> $fields
	 * @param mixed                                                 $entry
	 * @return array<string,string>
	 */
	private function entry_row( array $fields, $entry ): array {
		if ( ! is_object( $entry ) ) {
			return array();
		}

		$row = array();

		foreach ( $fields as $mapped ) {
			$row[ $mapped['key'] ] = $this->entry_value( $entry, $mapped['field'] );
		}

		return $row;
	}

	/**
	 * One field's display value for one entry, through Formidable's own
	 * merger (names joined, multi-selects flattened -- the exact value its
	 * entry list renders), flattened to the string the importer requires. A
	 * non-scalar merge result stores as blank rather than an "Array" string.
	 *
	 * @param object $entry  A Formidable entry row (metas pre-loaded).
	 * @param mixed  $field  A Formidable field row (real install) or an
	 *   equivalent array (fixture).
	 */
	private function entry_value( $entry, $field ): string {
		$field_id = self::field_id( $field );
		$value    = false;

		if ( $field_id > 0 && class_exists( 'FrmEntryMeta' ) ) {
			// The official per-field reader: metas-backed -- `getAll()`
			// already loaded and decoded them -- so on a normal read this is
			// a lookup, not a query. Its documented `false` means "no value
			// for this field" (a field the entry never answered), and
			// stringifies to blank like every other absent value.
			$value = \FrmEntryMeta::get_meta_value( $entry, $field_id );
		}

		if ( class_exists( 'FrmFieldFactory' ) ) {
			/**
			 * @var mixed $field_object
			 */
			$field_object = \FrmFieldFactory::get_field_object( $field );

			if ( is_object( $field_object ) && method_exists( $field_object, 'get_display_value' ) ) {
				$value = $field_object->get_display_value( $value, array() );
			}
		}

		return self::stringify( $value );
	}

	/**
	 * Formidable form ids are positive integers; anything else is foreign to
	 * this source (another adapter's form id shape), which is "not found",
	 * not an error -- the importer's named-failure path takes it from there.
	 */
	private static function numeric_form_id( string $form_id ): ?int {
		if ( '' === $form_id || ! ctype_digit( $form_id ) ) {
			return null;
		}

		$numeric = (int) $form_id;

		return $numeric >= 1 ? $numeric : null;
	}

	/**
	 * One form's field rows, in builder order -- the real plugin's stdClass
	 * rows, or equivalent fixture arrays. Both shapes carry the same public
	 * properties (`id`, `name`, `type`), so every accessor below is
	 * object-or-array tolerant, exactly like `GravityFormsSource`'s.
	 *
	 * @return array<int,mixed>
	 */
	private static function raw_fields( int $form_id ): array {
		if ( ! class_exists( 'FrmField' ) ) {
			return array();
		}

		/**
		 * Embedded forms excluded (their fields belong to the embedded
		 * form's own import), repeating sections' child fields included
		 * -- Formidable's own defaults for the entry list.
		 *
		 * @var mixed $fields
		 */
		$fields = \FrmField::get_all_for_form( $form_id, '', 'exclude', 'include' );

		return is_array( $fields ) ? array_values( $fields ) : array();
	}

	/**
	 * The adapter's whole key/label/type derivation for one form's usable
	 * fields -- shared by `form()` and `entries()` so the snapshot a user
	 * imported against and the rows a refresh streams can never diverge.
	 *
	 * @param array<int,mixed> $raw_fields
	 * @return array<int,array{field:mixed,key:string,label:string}>
	 */
	private static function mapped_fields( array $raw_fields ): array {
		$out  = array();
		$seen = array();

		foreach ( $raw_fields as $position => $field ) {
			$type = self::field_prop( $field, 'type' );

			if ( '' !== $type && in_array( $type, self::NON_VALUE_TYPES, true ) ) {
				continue;
			}

			$label = self::field_label( $field, $position + 1 );
			$key   = self::field_key( $label, $seen );

			$out[] = array(
				'field' => $field,
				'key'   => $key,
				'label' => $label,
			);
		}

		return $out;
	}

	/**
	 * The label -> row-key derivation: the label itself when unique, a
	 * re-derived ordinal when not (labels may duplicate; two columns must
	 * never read the same slot), so the map stays injective for any input.
	 *
	 * @param array<string,bool> $seen Keyed by every key already minted for
	 *   this form; extended in place.
	 */
	private static function field_key( string $label, array &$seen ): string {
		$candidate = $label;
		$ordinal   = 1;

		while ( isset( $seen[ $candidate ] ) ) {
			++$ordinal;
			$candidate = sprintf( '%1$s %2$d', $label, $ordinal );
		}

		$seen[ $candidate ] = true;

		return $candidate;
	}

	/**
	 * @param mixed $field A Formidable field row (stdClass) or an
	 *   equivalent array (fixture). The field's human label is its `name`
	 *   property; a blank one falls back to its positional "Field N", the
	 *   built-in capture store's own convention for unnamed fields.
	 */
	private static function field_label( $field, int $position ): string {
		$label = is_object( $field ) ? ( $field->name ?? '' ) : ( is_array( $field ) ? ( $field['name'] ?? '' ) : '' );
		$label = is_scalar( $label ) ? trim( (string) $label ) : '';

		return '' !== $label ? $label : sprintf( 'Field %d', $position );
	}

	/**
	 * @param mixed $field
	 */
	private static function field_prop( $field, string $name ): string {
		$value = is_object( $field ) ? ( $field->{$name} ?? '' ) : ( is_array( $field ) ? ( $field[ $name ] ?? '' ) : '' );

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * @param mixed $field
	 */
	private static function field_id( $field ): int {
		$id = is_object( $field ) ? ( $field->id ?? 0 ) : ( is_array( $field ) ? ( $field['id'] ?? 0 ) : 0 );

		return self::intish( $id, 0 );
	}

	/**
	 * The stored entry count for one form -- completed entries only, so the
	 * screen's count is exactly what `entries()` will stream. Formidable's
	 * own forms list counts per form the same way.
	 */
	private static function entry_count( string $form_id ): int {
		$numeric = self::numeric_form_id( $form_id );

		if ( null === $numeric || ! class_exists( 'FrmEntry' ) ) {
			return -1;
		}

		/**
		 * @var mixed $count
		 */
		$count = \FrmEntry::getRecordCount(
			array(
				'it.form_id'  => $numeric,
				'it.is_draft' => 0,
			)
		);

		return is_numeric( $count ) ? (int) $count : -1;
	}

	/**
	 * @param mixed $form A Formidable form row: the real plugin hands
	 *   stdClass rows, fixtures may hand arrays. Typed mixed on purpose --
	 *   the shape is Formidable's, not ours to pin.
	 */
	private static function form_id_of( $form ): string {
		$id = is_object( $form ) ? ( $form->id ?? 0 ) : ( is_array( $form ) ? ( $form['id'] ?? 0 ) : 0 );

		return (string) self::intish( $id, 0 );
	}

	/**
	 * @param mixed $form
	 */
	private static function form_title_of( $form ): string {
		$title = is_object( $form ) ? ( $form->name ?? '' ) : ( is_array( $form ) ? ( $form['name'] ?? '' ) : '' );
		$title = is_scalar( $title ) ? trim( (string) $title ) : '';

		if ( '' !== $title ) {
			return $title;
		}

		$id = self::form_id_of( $form );

		return '' !== $id && '0' !== $id ? sprintf( 'Form %s', $id ) : __( 'Untitled form', '404ops-data-tables' );
	}

	/**
	 * The adapter's scalar guarantee -- the importer never sees a
	 * source-shaped value. Arrays (multi-selects, combo fields) flatten
	 * recursively and join with ", ", the same convention the free plugin's
	 * own `FrmEntriesHelper::entry_array_to_string()` and
	 * `FrmAppHelper::safe_implode()` apply; anything else non-scalar is
	 * blank rather than an "Array" string.
	 *
	 * @param mixed $value
	 */
	private static function stringify( $value ): string {
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}

		if ( ! is_array( $value ) ) {
			return '';
		}

		$flat = array();
		array_walk_recursive(
			$value,
			static function ( $item ) use ( &$flat ): void {
				if ( is_scalar( $item ) ) {
					$flat[] = (string) $item;
				}
			}
		);

		return implode( ', ', $flat );
	}

	/**
	 * @param mixed $value
	 */
	private static function intish( $value, int $fallback ): int {
		return is_numeric( $value ) ? (int) $value : $fallback;
	}
}
