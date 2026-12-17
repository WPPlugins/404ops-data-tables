<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * A table template as a PORTABLE FILE (dt#17 / P01, slice 2): the versioned
 * JSON document "Export" writes and "Import" reads, and the format the
 * built-in starter templates ship in.
 *
 *     {
 *       "format": "404ops-data-tables.template",
 *       "format_version": 1,
 *       "generator": "404ops Data Tables 3.18.0",
 *       "template": { "name": "...", "columns": [ ... ], "settings": { ... } }
 *     }
 *
 * THE FILE IS UNTRUSTED, AND IT GETS NO GRAMMAR OF ITS OWN. `parse()` does
 * only the envelope -- size, depth, the format marker, the version, which
 * keys are known -- and then hands the template body to
 * `Template::from_array()`, the SAME normalizer every read of the stored
 * option runs. So a hostile or hand-edited file can only ever yield a value a
 * template built in the editor could have: an out-of-enum format option, a
 * rule the column's type does not offer, a group over columns that do not
 * exist, a width that is not a plain length -- each is dropped or reset
 * exactly as it would be on an option read. There is no second copy of the
 * rules to drift.
 *
 * UNKNOWN KEYS ARE DROPPED AND NAMED. The whitelist is explicit at each level
 * the file can address: the envelope, the template, `settings`
 * (`Template::SETTING_KEYS`) and each column (`Template::COLUMN_KEYS`). A key
 * outside it -- `hidden_row_ids`, `public_query`, `cell_spans`, a column's
 * `key` or `styles`, anything invented -- never reaches the normalizer, and
 * its path is reported back (`dropped`), so the admin is told what the file
 * tried to carry rather than finding out by its absence. A known key whose
 * value the normalizer changed is reported too (`adjusted`), compared on a
 * canonical form so key order alone is never called a change.
 *
 * REFUSALS, NEVER GUESSES. A file past MAX_BYTES is refused before it is
 * decoded; nesting past MAX_DEPTH is refused by the decoder; a document
 * without the exact format marker, with a version this build does not read,
 * with a `columns` entry that is not an object (dropping it silently would
 * shift every structure ordinal after it onto the wrong column), or with more
 * columns than a template may hold, is refused whole. Nothing is ever
 * "partly imported".
 *
 * Pure PHP, no WordPress dependency -- the same stance as `Template`.
 *
 * @since 3.18.0
 */
final class TemplateDocument {

	public const FORMAT  = '404ops-data-tables.template';
	public const VERSION = 1;

	/**
	 * The largest file read, in bytes. Four times one template's own bound
	 * (`Template::MAX_BYTES`) so a pretty-printed export of the largest
	 * template still fits; the NORMALIZED template must still pass
	 * `Template::MAX_BYTES` after this.
	 */
	public const MAX_BYTES = 262144;

	/**
	 * The decoder's depth bound. A real document nests seven levels
	 * (document > template > settings > column_groups > group > columns >
	 * ordinal); anything past this is not a template.
	 */
	public const MAX_DEPTH = 16;

	/** At most this many dropped / adjusted paths are reported; the count is always exact. */
	public const MAX_REPORTED = 40;

	/** The envelope's keys. `generator` is informational and never read. */
	private const ENVELOPE_KEYS = array( 'format', 'format_version', 'generator', 'template' );

	/** The template body's keys. `id` and `created_at` are this site's to assign. */
	private const TEMPLATE_KEYS = array( 'name', 'columns', 'settings' );

	/** Known keys whose normalized absence means "empty", for the adjusted comparison. */
	private const EMPTY_DEFAULTS = array( 'format', 'rules' );

	/**
	 * The document for one template. `id` and `created_at` are deliberately
	 * not written: both are the RECEIVING site's to assign.
	 *
	 * @return array{format:string,format_version:int,generator:string,template:array{name:string,columns:list<array<string,mixed>>,settings:array<string,mixed>}}
	 */
	public static function export( Template $template, string $generator ): array {
		return array(
			'format'         => self::FORMAT,
			'format_version' => self::VERSION,
			'generator'      => $generator,
			'template'       => array(
				'name'     => $template->name(),
				'columns'  => $template->columns(),
				'settings' => $template->settings(),
			),
		);
	}

	/**
	 * Reads a document. `status` is one of:
	 *
	 *  - `ok`         -- `template` is set (id 0, no created_at);
	 *  - `too_large`  -- the file, the column count, or the normalized template is past its bound;
	 *  - `invalid`    -- not JSON, too deep, not an object, no/foreign format marker, a malformed `columns`;
	 *  - `version`    -- a `format_version` this build does not read (named separately: the answer is "update", not "your file is broken");
	 *  - `empty`      -- no usable name, or no column.
	 *
	 * @return array{status:string,template:?Template,dropped:list<string>,adjusted:list<string>,dropped_count:int,adjusted_count:int}
	 */
	public static function parse( string $bytes ): array {
		if ( strlen( $bytes ) > self::MAX_BYTES ) {
			return self::refused( 'too_large' );
		}

		// A UTF-8 byte-order mark is what several editors prepend; it is not JSON.
		if ( 0 === strncmp( $bytes, "\xEF\xBB\xBF", 3 ) ) {
			$bytes = substr( $bytes, 3 );
		}

		$decoded = json_decode( $bytes, true, self::MAX_DEPTH );

		if ( ! is_array( $decoded ) || self::is_list( $decoded ) ) {
			return self::refused( 'invalid' );
		}

		if ( ( $decoded['format'] ?? null ) !== self::FORMAT ) {
			return self::refused( 'invalid' );
		}

		if ( ! isset( $decoded['format_version'] ) || ! is_int( $decoded['format_version'] ) ) {
			return self::refused( 'invalid' );
		}

		if ( self::VERSION !== $decoded['format_version'] ) {
			return self::refused( 'version' );
		}

		$body = $decoded['template'] ?? null;

		if ( ! is_array( $body ) || ( array() !== $body && self::is_list( $body ) ) ) {
			return self::refused( 'invalid' );
		}

		$dropped = array();
		self::drop_unknown( $decoded, self::ENVELOPE_KEYS, '', $dropped );
		self::drop_unknown( $body, self::TEMPLATE_KEYS, '', $dropped );

		$columns = $body['columns'] ?? null;

		if ( null === $columns ) {
			return self::refused( 'empty', $dropped );
		}

		if ( ! is_array( $columns ) || ! self::is_list( $columns ) ) {
			return self::refused( 'invalid', $dropped );
		}

		if ( count( $columns ) > Template::MAX_COLUMNS ) {
			return self::refused( 'too_large', $dropped );
		}

		$clean_columns = array();
		foreach ( $columns as $index => $column ) {
			if ( ! is_array( $column ) || ( array() !== $column && self::is_list( $column ) ) ) {
				return self::refused( 'invalid', $dropped );
			}
			$clean_columns[] = self::drop_unknown( $column, Template::COLUMN_KEYS, 'columns[' . $index . '].', $dropped );
		}

		$settings = $body['settings'] ?? array();
		$adjusted = array();
		if ( ! is_array( $settings ) || ( array() !== $settings && self::is_list( $settings ) ) ) {
			$adjusted[] = 'settings';
			$settings   = array();
		}
		$clean_settings = self::drop_unknown( $settings, Template::SETTING_KEYS, 'settings.', $dropped );

		if ( array() === $clean_columns ) {
			return self::refused( 'empty', $dropped );
		}

		$template = Template::from_array(
			array(
				'name'     => $body['name'] ?? '',
				'columns'  => $clean_columns,
				'settings' => $clean_settings,
			),
			false
		);

		if ( null === $template ) {
			// Columns are present and within the count bound, so the only
			// refusals left in from_array() are the name and the byte bound.
			$named = Template::from_array(
				array(
					'name'    => $body['name'] ?? '',
					'columns' => array( array( 'label' => 'x' ) ),
				),
				false
			);

			return self::refused( null === $named ? 'empty' : 'too_large', $dropped );
		}

		if ( is_string( $body['name'] ?? null ) && $template->name() !== $body['name'] ) {
			$adjusted[] = 'name';
		}

		foreach ( $template->columns() as $index => $normalized ) {
			foreach ( $clean_columns[ $index ] as $key => $raw ) {
				$default = in_array( $key, self::EMPTY_DEFAULTS, true ) ? array() : null;
				if ( ! self::same( $raw, $normalized[ $key ] ?? $default ) ) {
					$adjusted[] = 'columns[' . $index . '].' . $key;
				}
			}
		}

		$normalized_settings = $template->settings();
		foreach ( $clean_settings as $key => $raw ) {
			if ( ! self::same( $raw, $normalized_settings[ $key ] ?? null ) ) {
				$adjusted[] = 'settings.' . $key;
			}
		}

		return self::answer( 'ok', $template, $dropped, $adjusted );
	}

	/**
	 * $raw restricted to $allowed, with every other key's PATH appended to
	 * $dropped. The path is built from the file's own key, so it is cleaned
	 * to a short, inert token here: it is later shown to the admin (escaped
	 * again at render), and a 100 KB or markup-shaped key must not survive
	 * as either.
	 *
	 * @param array<mixed>  $raw
	 * @param list<string>  $allowed
	 * @param list<string>  $dropped
	 * @return array<string,mixed>
	 */
	private static function drop_unknown( array $raw, array $allowed, string $prefix, array &$dropped ): array {
		$kept = array();

		foreach ( $raw as $key => $value ) {
			if ( is_string( $key ) && in_array( $key, $allowed, true ) ) {
				$kept[ $key ] = $value;
				continue;
			}
			$dropped[] = $prefix . self::path_token( (string) $key );
		}

		return $kept;
	}

	private static function path_token( string $key ): string {
		$token = preg_replace( '/[^A-Za-z0-9_\-]/', '?', substr( $key, 0, 40 ) );
		$token = is_string( $token ) ? $token : '';

		return ( '' === $token ? '?' : $token ) . ( strlen( $key ) > 40 ? '...' : '' );
	}

	/**
	 * Equality on a canonical form: associative arrays are compared with
	 * their keys sorted (recursively), lists in order, scalars by type and
	 * value. Key order in a hand-written file is not a change.
	 *
	 * @param mixed $a
	 * @param mixed $b
	 */
	private static function same( $a, $b ): bool {
		return self::canonical( $a ) === self::canonical( $b );
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private static function canonical( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$out = array();
		foreach ( $value as $key => $item ) {
			$out[ $key ] = self::canonical( $item );
		}

		if ( ! self::is_list( $out ) ) {
			ksort( $out, SORT_STRING );
		}

		return $out;
	}

	/**
	 * `array_is_list()` is PHP 8.1; the floor is 8.0 and this class loads
	 * without WordPress's polyfill.
	 *
	 * @param array<mixed> $value
	 */
	private static function is_list( array $value ): bool {
		return array_keys( $value ) === range( 0, count( $value ) - 1 ) || array() === $value;
	}

	/**
	 * @param list<string> $dropped
	 * @return array{status:string,template:?Template,dropped:list<string>,adjusted:list<string>,dropped_count:int,adjusted_count:int}
	 */
	private static function refused( string $status, array $dropped = array() ): array {
		return self::answer( $status, null, $dropped, array() );
	}

	/**
	 * @param list<string> $dropped
	 * @param list<string> $adjusted
	 * @return array{status:string,template:?Template,dropped:list<string>,adjusted:list<string>,dropped_count:int,adjusted_count:int}
	 */
	private static function answer( string $status, ?Template $template, array $dropped, array $adjusted ): array {
		$dropped  = array_values( array_unique( $dropped ) );
		$adjusted = array_values( array_unique( $adjusted ) );

		return array(
			'status'         => $status,
			'template'       => $template,
			'dropped'        => array_slice( $dropped, 0, self::MAX_REPORTED ),
			'adjusted'       => array_slice( $adjusted, 0, self::MAX_REPORTED ),
			'dropped_count'  => count( $dropped ),
			'adjusted_count' => count( $adjusted ),
		);
	}
}
