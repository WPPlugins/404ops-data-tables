<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\FormEntries;

defined( 'ABSPATH' ) || exit;

/**
 * The Gravity Forms adapter: reads a GF install's own entries through
 * GFAPI/GFFormsModel and offers them as a `FormEntriesAdapter` source.
 *
 * GUARDED, EVERY CALL: this adapter is only SEEDED while
 * `class_exists( 'GFAPI' )` (see `Registry::core()`), and every method
 * re-probes that same fact before the first GF call it makes. A form plugin
 * can be deactivated while an import screen sits open in another tab; the
 * registry seeding answers for request start, the per-call probe answers for
 * the request itself, and `FormEntriesImporter::refresh()` turns a false
 * probe into a named ImportException -- never a "class not found" fatal.
 * PHPStan verifies both sides of every guard.
 *
 * PUBLIC API ONLY, READ-ONLY, ALWAYS: `GFAPI::get_forms()`,
 * `GFAPI::get_form()`, `GFAPI::get_entries()`, and
 * `GFFormsModel::get_lead_field_value()` -- the functions Gravity Forms'
 * own developer docs publish for READING entries. No GFFormsModel CRUD, no
 * direct queries against `{$wpdb->prefix}gf_entry`, nothing that writes to
 * GF storage of any kind. Reading an installed GF's entries is exactly what
 * that API exists for.
 *
 * FIELD -> COLUMN MAPPING, and where GF needs help:
 *
 * - A GF field's entry value is keyed by its numeric field id (as a string),
 *   so the field's `key` here is `(string) $field->id` and its `label` is
 *   the admin-facing label. `type` passes GF's own type word through
 *   verbatim; `FieldColumnMapper` owns the mapping to column types.
 * - COMPOSITE fields (name, address, checkbox with inputs) store their parts
 *   under sub-keys ("4.2", "4.3", ...) and leave the parent key empty. The
 *   entry-value merge is GF's own job and GF has an API for it:
 *   `GFFormsModel::get_lead_field_value()` returns the display value for any
 *   field type, composites joined -- the same call GF's own entry list and
 *   CSV export build on. This adapter routes every field value through it
 *   (guarded), falling back to the raw parent-key value only if that class
 *   is somehow absent.
 * - PRESENTATIONAL fields -- `section`, `html`, `page`, `captcha` -- carry
 *   no entry value and no admin label a column should carry, so they are
 *   skipped at the source and never become columns.
 *
 * ENTRY SCOPE: only `status = 'active'` entries are offered -- trashed and
 * spam submissions are not "entries" in any sense a table should show, and
 * GF's own entry list defaults the same way. Sorted by entry id ascending so
 * page boundaries are deterministic across refreshes.
 *
 * @since 2.8.0
 */
final class GravityFormsSource implements FormEntriesAdapter {

	public const ID = 'gravityforms';

	/** Bound on how many forms one list_forms() call surfaces -- reported when hit. */
	public const MAX_FORMS = 200;

	/** Entry page size for get_entries() -- one bounded GF query per page. */
	public const PAGE_SIZE = 250;

	/** GF field types that never carry an entry value; skipped at the source. */
	private const NON_VALUE_TYPES = array( 'section', 'html', 'page', 'captcha' );

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Gravity Forms', '404ops-data-tables' );
	}

	public function is_available(): bool {
		return class_exists( 'GFAPI' );
	}

	/**
	 * @return array{forms: array<int,array{id:string,title:string,entries:int}>, truncated: bool}
	 */
	public function list_forms(): array {
		if ( ! class_exists( 'GFAPI' ) ) {
			return array(
				'forms'     => array(),
				'truncated' => false,
			);
		}

		/**
		 * Defined as mixed, not a pretended array shape: GFAPI exists only on
		 * a GF install and this repo cannot pin its signature, so the guard
		 * below is a real check, not a redundant one.
		 *
		 * @var mixed $forms
		 */
		$forms = \GFAPI::get_forms();
		$forms = is_array( $forms ) ? array_values( $forms ) : array();

		$truncated = count( $forms ) > self::MAX_FORMS;
		$forms     = array_slice( $forms, 0, self::MAX_FORMS );

		$out = array();
		foreach ( $forms as $form ) {
			$out[] = array(
				'id'      => self::form_id_of( $form ),
				'title'   => self::form_title_of( $form ),
				// GFFormsModel rows do not carry a cheap entry count; -1 is the
				// interface's documented "unknown", rendered as "--" by the
				// import screen rather than invented into a zero.
				'entries' => self::intish( is_array( $form ) ? ( $form['entry_count'] ?? null ) : null, -1 ),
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

		if ( null === $numeric || ! class_exists( 'GFAPI' ) ) {
			return null;
		}

		$form = \GFAPI::get_form( $numeric );

		if ( ! is_array( $form ) ) {
			return null;
		}

		$fields = array();

		foreach ( self::usable_fields( self::raw_fields( $form ) ) as $field ) {
			$key = self::field_key( $field );

			$fields[] = array(
				'key'   => $key,
				'label' => self::field_label( $field, $key ),
				'type'  => self::field_prop( $field, 'type' ),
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

		if ( null === $numeric || ! class_exists( 'GFAPI' ) ) {
			return;
		}

		$form = \GFAPI::get_form( $numeric );

		if ( ! is_array( $form ) ) {
			return;
		}

		// The RAW GF_Field objects, not the normalized interface shape:
		// `GFFormsModel::get_lead_field_value()` reads id/type/inputs methods
		// off the field object itself, so value extraction runs against what
		// GF handed us, in the same order `form()` reports.
		$fields = self::usable_fields( self::raw_fields( $form ) );

		$offset = 0;

		for ( ;; ) {
			$entries = \GFAPI::get_entries(
				$numeric,
				array( 'status' => 'active' ),
				array(
					'key'        => 'id',
					'direction'  => 'ASC',
					'is_numeric' => true,
				),
				array(
					'offset'    => $offset,
					'page_size' => self::PAGE_SIZE,
				)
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
	 * @param array<int,mixed> $fields Raw GF_Field objects / fixture arrays.
	 * @param mixed            $entry
	 * @return array<string,string>
	 */
	private function entry_row( array $fields, $entry ): array {
		if ( ! is_array( $entry ) ) {
			return array();
		}

		$row = array();

		foreach ( $fields as $field ) {
			$key = self::field_key( $field );

			$row[ $key ] = $this->entry_value( $entry, $field, $key );
		}

		return $row;
	}

	/**
	 * @param array<int,mixed> $entry
	 * @param mixed            $field
	 */
	private function entry_value( array $entry, $field, string $key ): string {
		if ( class_exists( 'GFFormsModel' ) ) {
			// GF's own merger: names joined, addresses joined, checkbox
			// selections flattened -- the exact value GF's own entry list
			// renders. A non-scalar merge result (never in practice) stores
			// as blank rather than an "Array" string.
			$value = \GFFormsModel::get_lead_field_value( $entry, $field );

			return is_scalar( $value ) ? (string) $value : '';
		}

		$value = $entry[ $key ] ?? '';

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * GF form ids are positive integers; anything else is foreign to this
	 * source (another adapter's form id shape), which is "not found", not an
	 * error -- the importer's named-failure path takes it from there.
	 */
	private static function numeric_form_id( string $form_id ): ?int {
		if ( '' === $form_id || ! ctype_digit( $form_id ) ) {
			return null;
		}

		$numeric = (int) $form_id;

		return $numeric >= 1 ? $numeric : null;
	}

	/**
	 * @param array<int,mixed> $raw_fields
	 * @return array<int,mixed>
	 */
	private static function usable_fields( array $raw_fields ): array {
		$out = array();

		foreach ( $raw_fields as $field ) {
			$key = self::field_key( $field );

			if ( '' === $key ) {
				continue;
			}

			$type = self::field_prop( $field, 'type' );

			if ( '' !== $type && in_array( $type, self::NON_VALUE_TYPES, true ) ) {
				continue;
			}

			$out[] = $field;
		}

		return $out;
	}

	/**
	 * @param array<int|string,mixed> $form A GF form array: string-keyed meta
	 *   plus the integer-indexed `fields` list. Keyed loosely on purpose --
	 *   the shape is GF's, not ours to pin.
	 * @return array<int,mixed>
	 */
	private static function raw_fields( array $form ): array {
		$fields = isset( $form['fields'] ) && is_array( $form['fields'] ) ? $form['fields'] : array();

		return array_values( $fields );
	}

	/**
	 * @param mixed $field A GF_Field object (real GF) or an equivalent array
	 *   (fixture). Both shapes carry the same public properties.
	 */
	private static function field_key( $field ): string {
		$id  = is_object( $field ) ? ( $field->id ?? null ) : ( is_array( $field ) ? ( $field['id'] ?? null ) : null );
		$int = self::intish( $id, 0 );

		return $int > 0 ? (string) $int : '';
	}

	/**
	 * @param mixed $field
	 */
	private static function field_label( $field, string $fallback ): string {
		$label = is_object( $field ) ? ( $field->label ?? '' ) : ( is_array( $field ) ? ( $field['label'] ?? '' ) : '' );
		$label = is_scalar( $label ) ? trim( (string) $label ) : '';

		return '' !== $label ? $label : sprintf( 'Field %s', $fallback );
	}

	/**
	 * @param mixed $field
	 */
	private static function field_prop( $field, string $name ): string {
		$value = is_object( $field ) ? ( $field->{$name} ?? '' ) : ( is_array( $field ) ? ( $field[ $name ] ?? '' ) : '' );

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * @param array<int,mixed>|mixed $form
	 */
	private static function form_id_of( $form ): string {
		$id = is_array( $form ) ? ( $form['id'] ?? null ) : null;

		return (string) self::intish( $id, 0 );
	}

	/**
	 * @param array<int,mixed>|mixed $form
	 */
	private static function form_title_of( $form ): string {
		$title = is_array( $form ) ? ( $form['title'] ?? '' ) : '';
		$title = is_scalar( $title ) ? trim( (string) $title ) : '';

		if ( '' !== $title ) {
			return $title;
		}

		$id = self::form_id_of( $form );

		return '' !== $id ? sprintf( 'Form %s', $id ) : __( 'Untitled form', '404ops-data-tables' );
	}

	/**
	 * @param mixed $value
	 */
	private static function intish( $value, int $fallback ): int {
		return is_numeric( $value ) ? (int) $value : $fallback;
	}
}
