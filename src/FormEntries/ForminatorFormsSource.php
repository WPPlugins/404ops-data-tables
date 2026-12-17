<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\FormEntries;

defined( 'ABSPATH' ) || exit;

/**
 * The Forminator Forms adapter: reads a Forminator install's own form
 * entries through its documented facade and entry model and offers them as
 * a `FormEntriesAdapter` source.
 *
 * GUARDED, EVERY CALL: Forminator ships a single facade class
 * (`Forminator_API`), but the entry read this adapter's contract needs is
 * not on it (see below), so the probe is the pair of classes the adapter
 * makes static calls through -- `Forminator_API` and
 * `Forminator_Form_Entry_Model` (both verified present, by those names, in
 * the free plugin's current source, v1.57.x). `is_present()` is the whole
 * Forminator conditional: the registry seeds this adapter only while it
 * answers true, and every method re-probes it before its first Forminator
 * call. A form plugin can be deactivated while an import screen sits open
 * in another tab; the registry seeding answers for request start, the
 * per-call probe answers for the request itself, and
 * `FormEntriesImporter::refresh()` turns a false probe into a named
 * ImportException -- never a "class not found" fatal. PHPStan verifies
 *
 * PUBLIC API ONLY, READ-ONLY, ALWAYS -- every call below is a read the free
 * plugin's own admin surfaces are built on (surveyed against the current
 * free source, where each signature comes from):
 *
 * - `Forminator_API::get_forms( null, $page, $per_page, 'publish' )` -- the
 *   published-forms lister (chained into the form model's `get_all_paged()`,
 *   the same call Forminator's own forms screen builds on; the 'publish'
 *   status is the API's own default when an id list is passed, made
 *   explicit here).
 * - `Forminator_API::get_form( $id )` -- one form's model (or WP_Error;
 *   the error is "not found", never fatal).
 * - `Forminator_API::get_form_fields( $id )` -- the form's fields in
 *   builder order, exactly what `Forminator_Base_Form_Model::get_fields()`
 *   hands its own entry screens.
 * - `Forminator_API::count_entries( $form_id )` -- the per-form counter,
 *   whose own where-clause is `status = 'active'`: completed entries only,
 *   so the screen's count matches what `entries()` streams (the same
 *   count the entries screen's "completed" filter link shows).
 * - `Forminator_Form_Entry_Model::query_entries( $args )` for the entries
 *   themselves -- NOT the facade's `Forminator_API::get_entries()`, which
 *   cannot express this contract: it filters spam only (draft and
 *   abandoned entries leak through) and hard-codes id DESC. `query_entries()`
 *   is the entries screen's own lister
 *   (`admin/abstracts/class-admin-view-page.php::prepare_results()`), and
 *   its args carry what the facade's cannot: `entry_status => 'completed'`
 *   (the screen's own completed filter, i.e. `status = 'active'`),
 *   `order_by => 'entries.entry_id'`, `order => 'ASC'`, `per_page` and
 *   `offset` -- one bounded query per page.
 * - `$entry->get_meta( $slug, '' )` for one field's stored value -- entry
 *   data is a meta-style array keyed by the field's slug, and `get_meta()`
 *   is the entry model's official reader.
 * - `Forminator_Form_Entry_Model::meta_value_to_string( $type, $value,
 *   false, PHP_INT_MAX, $field )` for the display value -- the same
 *   stringifier Forminator's own entries screen and CSV export build on.
 *
 * No CRUD (`add_form_entry`/`delete_entry`/`save`/...), no direct queries
 * against the `{forminator_form_entry...}` tables from this file --
 * nothing that writes to Forminator storage of any kind. There is no entry
 * write-back, by design.
 *
 * FIELD -> COLUMN MAPPING, and where Forminator needs help:
 *
 * - A Forminator field's `key` here is its SLUG ("email-1", "text-2"):
 *   entry metas are keyed by slug, so the slug is the only key that reads
 *   back what was submitted (the GF-style source-keyed keying, against the
 *   Formidable-style label keying). Slugs are unique per the field model's
 *   own contract; a form that nevertheless repeats one has values the
 *   source's meta store itself cannot tell apart, so the later twin is
 *   skipped rather than minted a phantom key that always reads blank. A
 *   blank slug is likewise skipped -- no meta can exist for it.
 * - `label` is the field model's own `get_label_for_entry()` chain
 *   (field_label, then title, then ucfirst(type)); `type` passes
 *   Forminator's own type word verbatim (`text`, `email`, `number`,
 *   `date`, `url`, `select`, `name`, ...) for `FieldColumnMapper` to
 *   translate.
 * - COMPOSITE values -- a multiple-part `name`, a `time` picker, an
 *   `upload` -- are stored as one meta array per entry, and the merge is
 *   Forminator's own job: `meta_value_to_string()` joins name parts with
 *   spaces, checkbox selections with ", ", upload URLs with ", ", masks
 *   passwords. For array shapes its switch has NO case for (an `address`,
 *   a multi `select`) the official stringifier falls through to a
 *   JSON-encoded dump -- the adapter detects exactly that (its output
 *   equals `wp_json_encode()` of the raw value) and flattens recursively
 *   with ", " instead, the join Forminator's own checkbox case uses. A
 *   stringifier that is somehow absent degrades to the same flatten.
 * - PRESENTATIONAL fields never become columns: the source's own
 *   `ignored_fields()` list (`section`, `html`, `page-break`, `captcha`)
 *   plus the `submit` button; the computation and payment fields
 *   (`calculation`, `stripe`, `stripe-ocs`, `paypal`), whose values are
 *   transactional state, not form answers; and repeating GROUPS -- the
 *   `group` container and every field carrying a `parent_group`, because
 *   Forminator stores one meta per group COPY (`{slug}`, `{slug}-{copy}`),
 *   so a slug-keyed column would silently show only the first copy's
 *   value. Expanding group depth is named in the dt#22 plan as later work.
 *
 * ENTRY SCOPE: only completed, non-spam entries are offered --
 * `entry_status => 'completed'` (status 'active'), with `is_spam => 0`.
 * Forminator's entries table distinguishes `active`/`spam`/`draft`/
 * `abandoned`; drafts (saved-and-resumed) and abandoned (started,
 * never submitted) are not entries a table should show, and the source's
 * own completed filter excludes them the same way. Sorted by entry id
 * ascending so page boundaries are deterministic across refreshes.
 *
 * @since 3.1.0
 */
final class ForminatorFormsSource implements FormEntriesAdapter {

	public const ID = 'forminator';

	/** Bound on how many forms one list_forms() call surfaces -- reported when hit. */
	public const MAX_FORMS = 200;

	/** Entry page size for query_entries() -- one bounded Forminator query per page. */
	public const PAGE_SIZE = 250;

	/**
	 * The exact classes this adapter makes static calls through, probed
	 * with literal `class_exists()` checks (the shape `GravityFormsSource`'s
	 * `GFAPI` probe uses): the availability probe is "all of these exist" --
	 * one missing class is a half-loaded Forminator and is treated as
	 * absent, never as something to half-read.
	 */
	public static function is_present(): bool {
		return class_exists( 'Forminator_API' )
			&& class_exists( 'Forminator_Form_Entry_Model' );
	}

	/**
	 * Field types that never carry a form answer: the source's own
	 * `ignored_fields()` list, the submit button, and the computation and
	 * payment fields whose stored meta is transactional state.
	 */
	private const NON_VALUE_TYPES = array( 'section', 'html', 'page-break', 'captcha', 'submit', 'calculation', 'stripe', 'stripe-ocs', 'paypal', 'group' );

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Forminator Forms', '404ops-data-tables' );
	}

	public function is_available(): bool {
		return self::is_present();
	}

	/**
	 * @return array{forms: array<int,array{id:string,title:string,entries:int}>, truncated: bool}
	 */
	public function list_forms(): array {
		// The class this method itself calls. The probe is repeated
		// literally at every read site (not hoisted into `is_present()`)
		// because a half-deactivation between two calls must degrade THIS
		// read, and because it is what lets the analyser vouch for the
		// guarded calls -- exactly the discipline of the GFAPI guards.
		if ( ! class_exists( 'Forminator_API' ) ) {
			return array(
				'forms'     => array(),
				'truncated' => false,
			);
		}

		/**
		 * Defined as mixed, not a pretended array shape: Forminator_API
		 * exists only on a Forminator install and this repo cannot pin its
		 * signature, so the guard above is a real check, not a redundant
		 * one.
		 *
		 * @var mixed $forms
		 */
		$forms = \Forminator_API::get_forms( null, 1, self::MAX_FORMS + 1, 'publish' );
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

		if ( null === $numeric || ! class_exists( 'Forminator_API' ) ) {
			return null;
		}

		/**
		 * The facade answers a missing form with WP_Error, not null.
		 *
		 * @var mixed $form
		 */
		$form = \Forminator_API::get_form( $numeric );

		if ( ! is_object( $form ) || is_wp_error( $form ) ) {
			return null;
		}

		$fields = array();

		foreach ( self::mapped_fields( self::raw_fields( $numeric ) ) as $mapped ) {
			$fields[] = array(
				'key'   => $mapped['key'],
				'label' => self::field_label( $mapped['field'] ),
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

		if ( null === $numeric || ! class_exists( 'Forminator_API' ) || ! class_exists( 'Forminator_Form_Entry_Model' ) ) {
			return;
		}

		/**
		 * @var mixed $form
		 */
		$form = \Forminator_API::get_form( $numeric );

		if ( ! is_object( $form ) || is_wp_error( $form ) ) {
			return;
		}

		// Field order and keys exactly as `form()` reported them: rows are
		// keyed by slug and read through `get_meta()`, in the same order
		// the form snapshot lists.
		$fields = self::mapped_fields( self::raw_fields( $numeric ) );

		if ( array() === $fields ) {
			return;
		}

		$offset = 0;

		for ( ;; ) {
			// The entries screen's own read shape: completed, non-spam
			// entries of this form, oldest first, one bounded query per
			// page.
			$args = array(
				'form_id'      => $numeric,
				'is_spam'      => 0,
				'entry_status' => 'completed',
				'per_page'     => self::PAGE_SIZE,
				'offset'       => $offset,
				'order_by'     => 'entries.entry_id',
				'order'        => 'ASC',
			);

			/**
			 * @var mixed $entries
			 */
			$entries = \Forminator_Form_Entry_Model::query_entries( $args );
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
	 * One stored entry -> one row keyed by field slug. Unreadable entry
	 * shapes yield nothing (the interface's skip-don't-garbage rule).
	 *
	 * @param array<int,array{field:mixed,key:string}> $fields
	 * @param mixed                                    $entry
	 * @return array<string,string>
	 */
	private function entry_row( array $fields, $entry ): array {
		if ( ! is_object( $entry ) || ! method_exists( $entry, 'get_meta' ) ) {
			return array();
		}

		$row = array();

		foreach ( $fields as $mapped ) {
			$row[ $mapped['key'] ] = $this->entry_value( $entry, $mapped['field'] );
		}

		return $row;
	}

	/**
	 * One field's display value for one entry: the stored meta through
	 * Forminator's own display stringifier (names joined, checkboxes and
	 * uploads joined with ", ", passwords masked -- the exact value its
	 * entries screen and CSV export render), flattened to the string the
	 * importer requires.
	 *
	 * @param object $entry A Forminator entry model.
	 * @param mixed  $field A Forminator field model (real install) or an
	 *   equivalent fixture object.
	 */
	private function entry_value( $entry, $field ): string {
		if ( ! method_exists( $entry, 'get_meta' ) ) {
			return '';
		}

		$raw = $entry->get_meta( self::field_prop( $field, 'slug' ), '' );

		if ( ! class_exists( 'Forminator_Form_Entry_Model' ) ) {
			// The stringifier is part of the same entry model the probe
			// covers; its absence is a half-loaded Forminator, which the
			// adapter's own flatten handles rather than half-reads.
			return self::stringify( $raw );
		}

		/**
		 * Defined as mixed, not a pretended string: the stringifier is
		 * Forminator's, not ours to pin.
		 *
		 * @var mixed $string
		 */
		$string = \Forminator_Form_Entry_Model::meta_value_to_string(
			self::field_prop( $field, 'type' ),
			$raw,
			false,
			PHP_INT_MAX,
			self::field_array( $field )
		);

		// The official stringifier's default case JSON-dumps array shapes
		// its switch has no merge for; the source's own ", " join (its
		// checkbox case) is the honest rendering instead.
		if ( is_array( $raw ) && wp_json_encode( $raw ) === $string ) {
			return self::stringify( $raw );
		}

		return is_scalar( $string ) ? (string) $string : '';
	}

	/**
	 * Forminator form ids are positive integers; anything else is foreign
	 * to this source (another adapter's form id shape), which is "not
	 * found", not an error -- the importer's named-failure path takes it
	 * from there.
	 */
	private static function numeric_form_id( string $form_id ): ?int {
		if ( '' === $form_id || ! ctype_digit( $form_id ) ) {
			return null;
		}

		$numeric = (int) $form_id;

		return $numeric >= 1 ? $numeric : null;
	}

	/**
	 * One form's field models, in builder order -- the real plugin's
	 * `Forminator_Form_Field_Model` rows (magic `__get()` access), or
	 * equivalent fixture objects. Typed mixed on purpose: the shape is
	 * Forminator's, not ours to pin.
	 *
	 * @return array<int,mixed>
	 */
	private static function raw_fields( int $form_id ): array {
		if ( ! class_exists( 'Forminator_API' ) ) {
			return array();
		}

		/**
		 * The facade answers a fieldless form (and a bad id) with
		 * WP_Error; both are "no fields", never fatal.
		 *
		 * @var mixed $fields
		 */
		$fields = \Forminator_API::get_form_fields( $form_id );

		return is_array( $fields ) ? array_values( $fields ) : array();
	}

	/**
	 * The adapter's whole key selection for one form's usable fields --
	 * shared by `form()` and `entries()` so the snapshot a user imported
	 * against and the rows a refresh streams can never diverge.
	 *
	 * @param array<int,mixed> $raw_fields
	 * @return array<int,array{field:mixed,key:string}>
	 */
	private static function mapped_fields( array $raw_fields ): array {
		$out  = array();
		$seen = array();

		foreach ( $raw_fields as $field ) {
			$type = self::field_prop( $field, 'type' );

			if ( '' !== $type && in_array( $type, self::NON_VALUE_TYPES, true ) ) {
				continue;
			}

			// Repeating-group children are deferred with their container:
			// one meta per copy means a slug-keyed column would silently
			// show only the first copy's value.
			if ( '' !== self::field_prop( $field, 'parent_group' ) ) {
				continue;
			}

			$key = self::field_prop( $field, 'slug' );

			if ( '' === $key || isset( $seen[ $key ] ) ) {
				// A blank slug cannot have metas; a repeated slug has
				// values the source's own meta store cannot tell apart.
				continue;
			}

			$seen[ $key ] = true;

			$out[] = array(
				'field' => $field,
				'key'   => $key,
			);
		}

		return $out;
	}

	/**
	 * The field's human label through the field model's own chain
	 * (`get_label_for_entry()`: field_label, then title, then
	 * ucfirst(type)); a fixture without the method degrades to the same
	 * chain read directly. The slug backs the whole thing up, so a label
	 * is never blank.
	 *
	 * @param mixed $field
	 */
	private static function field_label( $field ): string {
		if ( is_object( $field ) && method_exists( $field, 'get_label_for_entry' ) ) {
			$label = $field->get_label_for_entry();

			if ( is_scalar( $label ) ) {
				$label = trim( (string) $label );

				if ( '' !== $label ) {
					return $label;
				}
			}
		}

		$label = self::field_prop( $field, 'field_label' );

		if ( '' === $label ) {
			$label = self::field_prop( $field, 'title' );
		}

		if ( '' === $label ) {
			$type = self::field_prop( $field, 'type' );

			$label = '' !== $type ? ucfirst( $type ) : '';
		}

		if ( '' !== $label ) {
			return $label;
		}

		return sprintf( 'Field %s', self::field_prop( $field, 'slug' ) );
	}

	/**
	 * One property off a field, tolerating every shape the real plugin and
	 * the fixtures produce. Declared public properties are read directly
	 * first -- the real model keeps `slug` and `parent_group` there,
	 * outside its magic raw bag, and `??` sees them because they are real.
	 * Everything else (`type`, `field_label`, `title`, ...) lives in the
	 * magic raw bag and is answered through the model's explicit `__get()`
	 * -- read through the METHOD, never via `$field->type ?? ''`, because
	 * PHP's `isset()` never fires for a magic `__get()`. A plain array
	 * (fixture) answers by key.
	 *
	 * @param mixed  $field
	 * @param string $name
	 */
	private static function field_prop( $field, string $name ): string {
		$value = null;

		if ( is_object( $field ) ) {
			$value = $field->{$name} ?? null;

			if ( null === $value && method_exists( $field, '__get' ) ) {
				$value = $field->__get( $name );
			}
		} elseif ( is_array( $field ) ) {
			$value = $field[ $name ] ?? null;
		}

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * The field's own array shape -- what the real model hands its entry
	 * renderer (`to_array()`), passed on to the display stringifier so
	 * number/currency formatting behaves as the entries screen's does.
	 *
	 * @param mixed $field
	 * @return array<mixed>
	 */
	private static function field_array( $field ): array {
		if ( is_object( $field ) && method_exists( $field, 'to_array' ) ) {
			$array = $field->to_array();

			return is_array( $array ) ? $array : array();
		}

		return array();
	}

	/**
	 * The stored entry count for one form -- completed entries only, so
	 * the screen's count is exactly what `entries()` will stream. The real
	 * counter's own where-clause is `status = 'active'`; a WP_Error
	 * (missing id) degrades to the interface's documented -1 "unknown".
	 *
	 * @return int
	 */
	private static function entry_count( string $form_id ): int {
		$numeric = self::numeric_form_id( $form_id );

		if ( null === $numeric || ! class_exists( 'Forminator_API' ) ) {
			return -1;
		}

		/**
		 * @var mixed $count
		 */
		$count = \Forminator_API::count_entries( $numeric );

		return is_numeric( $count ) ? (int) $count : -1;
	}

	/**
	 * @param mixed $form A Forminator form model: public `id`/`name`/
	 *   `status` properties. Typed mixed on purpose -- the shape is
	 *   Forminator's, not ours to pin.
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
	 * source-shaped value. Arrays flatten recursively and join with ", "
	 * (the convention Forminator's own checkbox case applies); anything
	 * else non-scalar is blank rather than an "Array" string.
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
