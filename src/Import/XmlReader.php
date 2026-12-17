<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Import;

use Ops404DataTables\Table\ColumnSet;

defined( 'ABSPATH' ) || exit;

/**
 * Bounded, canonical-safe XML record reader for the native XML source.
 *
 * The guard, in order, and why each step exists:
 *
 * 1. A UTF-8 BOM is stripped, the byte cap is enforced, and the whole input
 *    must be valid UTF-8 -- the same three checks `JsonReader::decode()`
 *    makes, so both keyless file sources fail identically on the same bad
 *    input.
 * 2. Any `<!DOCTYPE` or `<!ENTITY` declaration is rejected BEFORE parsing.
 *    A DTD is the only way to define a custom entity, so rejecting it kills
 *    both XXE (an external entity would want a network or file fetch the
 *    reader must never make) and entity-expansion bombs ("billion laughs")
 *    in one move, without depending on the libxml version's defaults. The
 *    scan is textual and fail-closed: the same bytes inside a CDATA section
 *    would also be rejected, which costs a document nothing but honesty.
 * 3. Parsing runs with LIBXML_NONET and never LIBXML_NOENT, so the parser
 *    itself cannot phone home and predefined entities are left alone.
 *    libxml errors are captured and collapsed into ONE clear failure rather
 *    than warnings leaking into the admin page.
 *
 * Namespaces get BASIC support, deliberately: element and attribute names
 * are matched by LOCAL name, so a document that puts everything in one
 * (default or prefixed) namespace maps exactly like the same document
 * without it. Children of a record living in a DIFFERENT namespace than the
 * record itself are ignored rather than guessed at.
 *
 * Caps mirror the JSON sources: MAX_BYTES on the document (JsonReader),
 * MAX_RECORDS on the row count (PreparedJson), MAX_FIELDS on the column
 * union (JsonMapping) and MAX_CELL_BYTES on a single cell (JsonMapping).
 * Every cap fails the whole import with a clear message -- a partial or
 * silently truncated table is the one outcome this class must not produce.
 *
 * @since 2.6.0
 */
final class XmlReader {

	public const MAX_BYTES      = JsonReader::MAX_BYTES;
	public const MAX_RECORDS    = PreparedJson::MAX_ROWS;
	public const MAX_FIELDS     = JsonMapping::MAX_FIELDS;
	public const MAX_CELL_BYTES = JsonMapping::MAX_CELL_BYTES;

	public const MAX_PATH_BYTES    = 200;
	public const MAX_PATH_SEGMENTS = 8;
	public const MAX_NAME_BYTES    = 128;

	/**
	 * @return array<int,array<string,string>> Records as column-name => cell
	 *                                         text, in document order.
	 */
	public static function records( string $raw, string $record_path = '' ): array {
		$root      = self::parse( $raw );
		$validated = self::validate_path( $record_path );
		$elements  = self::select( $root, $validated );

		if ( array() === $elements ) {
			throw new ImportException(
				esc_html(
					sprintf(
						/* translators: %s: the record element path that was looked for. */
						__( 'No record elements were found for "%s" in the XML file. Check the record element path.', '404ops-data-tables' ),
						'' === $validated ? '(root children)' : $validated
					)
				)
			);
		}

		$records = array();
		foreach ( $elements as $element ) {
			if ( count( $records ) >= self::MAX_RECORDS ) {
				throw new ImportException(
					esc_html(
						sprintf(
						/* translators: %d: maximum number of records. */
							__( 'The XML file contains more than %d records, which is over the import limit. No table was created.', '404ops-data-tables' ),
							self::MAX_RECORDS
						)
					)
				);
			}
			$records[] = self::flatten( $element );
		}

		return $records;
	}

	/**
	 * The union of column names across records, in first-appearance order.
	 *
	 * @param array<int,array<string,string>> $records
	 * @return string[]
	 */
	public static function columns_for( array $records ): array {
		$columns = array();

		foreach ( $records as $record ) {
			foreach ( array_keys( $record ) as $name ) {
				if ( in_array( $name, $columns, true ) ) {
					continue;
				}
				if ( strlen( $name ) > 2 * self::MAX_NAME_BYTES || ! mb_check_encoding( $name, 'UTF-8' ) ) {
					throw new ImportException( esc_html__( 'An XML element or attribute name is too long to use as a column heading.', '404ops-data-tables' ) );
				}
				$columns[] = $name;
				if ( count( $columns ) > self::MAX_FIELDS ) {
					throw new ImportException(
						esc_html(
							sprintf(
							/* translators: %d: maximum number of columns. */
								__( 'The XML records contain more than %d distinct fields, which is over the import limit. Narrow the record element or shorten the file.', '404ops-data-tables' ),
								self::MAX_FIELDS
							)
						)
					);
				}
			}
		}

		return $columns;
	}

	/**
	 * Projects one record onto a fixed column list; unknown names become
	 * blank cells, never errors -- a later record may simply lack the field.
	 *
	 * @param array<string,string> $record
	 * @param string[]             $columns
	 * @return string[]
	 */
	public static function project( array $record, array $columns ): array {
		$row = array();
		foreach ( $columns as $column ) {
			$row[] = isset( $record[ $column ] ) ? (string) $record[ $column ] : '';
		}

		return $row;
	}

	/**
	 * Refresh projection: the table's CURRENT columns drive the order, and
	 * each column finds its value by the XML name stored against its column
	 * KEY at import time -- so an admin renaming a column heading later does
	 * not silently blank the refresh out.
	 *
	 * @param array<string,string> $record  Column name => cell text.
	 * @param array<string,string> $mapping Column key => XML column name.
	 * @param ColumnSet            $columns The table's current columns.
	 * @return string[]
	 */
	public static function project_mapped( array $record, array $mapping, ColumnSet $columns ): array {
		$row = array();
		foreach ( $columns as $column ) {
			$name  = isset( $mapping[ $column->key() ] ) ? (string) $mapping[ $column->key() ] : '';
			$row[] = '' !== $name && isset( $record[ $name ] ) ? (string) $record[ $name ] : '';
		}

		return $row;
	}

	/**
	 * Validates a record element path: slash-separated element local names.
	 * Empty means "auto-detect the repeating element under the root".
	 */
	public static function validate_path( string $path ): string {
		if ( '' === $path ) {
			return '';
		}
		if ( strlen( $path ) > self::MAX_PATH_BYTES ) {
			throw self::bad_path();
		}
		$segments = explode( '/', $path );
		if ( count( $segments ) > self::MAX_PATH_SEGMENTS ) {
			throw self::bad_path();
		}
		foreach ( $segments as $segment ) {
			if ( 1 !== preg_match( '/^[A-Za-z_][A-Za-z0-9_.-]*$/D', $segment ) ) {
				throw self::bad_path();
			}
		}

		return $path;
	}

	/**
	 * The canonical-safe parse every caller shares. See the class docblock
	 * for the guard's steps; any other XML code in this plugin must come
	 * through here rather than calling simplexml_load_string() itself.
	 *
	 * @throws ImportException On any guard violation or malformed document.
	 */
	public static function parse( string $raw ): \SimpleXMLElement {
		if ( 0 === strncmp( $raw, "\xEF\xBB\xBF", 3 ) ) {
			$raw = substr( $raw, 3 );
		}
		if ( '' === $raw || strlen( $raw ) > self::MAX_BYTES || ! mb_check_encoding( $raw, 'UTF-8' ) ) {
			throw self::garbled();
		}
		if ( 1 === preg_match( '/<!DOCTYPE/i', $raw ) || 1 === preg_match( '/<!ENTITY/i', $raw ) ) {
			throw new ImportException(
				esc_html__( 'The XML file declares a DOCTYPE or entity definitions, which this import does not accept. Export plain XML without a DTD and try again.', '404ops-data-tables' )
			);
		}

		$previous = libxml_use_internal_errors( true );
		try {
			$root = simplexml_load_string( $raw, \SimpleXMLElement::class, LIBXML_NONET );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}

		if ( false === $root ) {
			throw self::garbled();
		}

		return $root;
	}

	/**
	 * Child ELEMENTS of $element in the namespace that matters: its own.
	 * SimpleXML's quirk is that `children()` with no argument answers for a
	 * default-namespace element but returns NOTHING for a prefixed one
	 * (verified empirically), so when the plain call comes back empty and
	 * the element carries a namespace URI, that URI is passed explicitly.
	 *
	 * @return \SimpleXMLElement[]
	 */
	private static function child_elements( \SimpleXMLElement $element ): array {
		$children = iterator_to_array( $element->children(), false );
		if ( array() !== $children ) {
			return $children;
		}
		// dom_import_simplexml() always returns a DOMElement for a valid
		// SimpleXMLElement, so the property read is direct.
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- native DOM property name.
		$ns = (string) dom_import_simplexml( $element )->namespaceURI;
		if ( '' !== $ns ) {
			return iterator_to_array( $element->children( $ns ), false );
		}

		return array();
	}

	/**
	 * The record's attributes: unprefixed ones (the overwhelming common
	 * case) plus, for an element in its own namespace, attributes in that
	 * same namespace -- deduplicated by local name, first wins.
	 *
	 * @return \SimpleXMLElement[]
	 */
	private static function own_attributes( \SimpleXMLElement $element ): array {
		$all = iterator_to_array( $element->attributes(), false );

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- native DOM property name.
		$ns = (string) dom_import_simplexml( $element )->namespaceURI;
		if ( '' === $ns ) {
			return $all;
		}

		foreach ( $element->attributes( $ns ) as $attribute ) {
			$name = (string) $attribute->getName();
			foreach ( $all as $existing ) {
				if ( (string) $existing->getName() === $name ) {
					continue 2;
				}
			}
			$all[] = $attribute;
		}

		return $all;
	}

	/**
	 * Walks the record path. The path may be ABSOLUTE from the root
	 * ("channel/item" against <channel><item>...) or RELATIVE to the root's
	 * children ("item" against the same document): if the first segment
	 * names the root element it is consumed as the root, otherwise every
	 * segment is matched against child element local names. Anything else
	 * selects nothing, which `records()` reports as a clear failure rather
	 * than an empty table.
	 *
	 * @return \SimpleXMLElement[]
	 */
	private static function select( \SimpleXMLElement $root, string $record_path ): array {
		if ( '' === $record_path ) {
			return self::autodetect( $root );
		}

		$segments = explode( '/', $record_path );
		$current  = array( $root );

		foreach ( $segments as $index => $segment ) {
			if ( 0 === $index && (string) $root->getName() === $segment ) {
				continue;
			}
			$next = array();
			foreach ( $current as $element ) {
				foreach ( self::child_elements( $element ) as $child ) {
					if ( (string) $child->getName() === $segment ) {
						$next[] = $child;
					}
				}
			}
			if ( array() === $next ) {
				return array();
			}
			$current = $next;
		}

		if ( array( $root ) === $current ) {
			// The whole path named only the root: the root itself is the one
			// record, which autodetect would have found anyway -- keep it.
			return array( $root );
		}

		return $current;
	}

	/**
	 * With no explicit path, the repeating element under the root is the
	 * records list ONLY when the root's children all share one name. Mixed
	 * children are genuinely ambiguous -- RSS has <title>, <item>, ... -- and
	 * guessing one would import the wrong things silently, so this fails and
	 * asks for the path instead.
	 *
	 * @return \SimpleXMLElement[]
	 */
	private static function autodetect( \SimpleXMLElement $root ): array {
		$children = self::child_elements( $root );
		$names    = array();
		foreach ( $children as $child ) {
			$name = (string) $child->getName();
			if ( ! in_array( $name, $names, true ) ) {
				$names[] = $name;
			}
		}

		if ( count( $names ) > 1 ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: %s: comma-separated distinct element names under the root. */
						__( 'The XML root contains mixed elements (%s). Name the repeating record element, e.g. "item".', '404ops-data-tables' ),
						implode( ', ', array_slice( $names, 0, 6 ) )
					)
				)
			);
		}

		return $children;
	}

	/**
	 * One record element becomes a column-name => text map. Attributes come
	 * first, prefixed with "@" (the XPath convention) so an attribute and a
	 * child element can never collide; child elements follow in document
	 * order. A repeated child name and any child in a different namespace
	 * than the record itself are ignored -- the FIRST occurrence of a name
	 * wins, and this is stated in the import form rather than discovered.
	 *
	 * @return array<string,string>
	 */
	private static function flatten( \SimpleXMLElement $record ): array {
		$values = array();

		foreach ( self::own_attributes( $record ) as $attribute ) {
			$name = '@' . (string) $attribute->getName();
			if ( ! isset( $values[ $name ] ) ) {
				$values[ $name ] = self::cell( (string) $attribute );
			}
		}

		foreach ( self::child_elements( $record ) as $child ) {
			$name = (string) $child->getName();
			if ( isset( $values[ $name ] ) ) {
				continue;
			}
			// The XPath-like string value: the element's own text PLUS any
			// descendants'. A plain `(string) $child` cast is NOT that -- it
			// concatenates only the DIRECT text nodes (and yields '' for an
			// element whose children are all elements), so this goes through
			// the DOM, whose textContent is the real string value. Trimmed of
			// the pretty-printing whitespace that surrounds it.
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- native DOM property name.
			$values[ $name ] = self::cell( dom_import_simplexml( $child )->textContent );
		}

		return $values;
	}

	private static function cell( string $value ): string {
		$value = trim( $value );
		if ( strlen( $value ) > self::MAX_CELL_BYTES ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: %d: maximum cell size in bytes. */
						__( 'An XML value exceeds the %d-byte cell limit. No table was created.', '404ops-data-tables' ),
						self::MAX_CELL_BYTES
					)
				)
			);
		}

		return $value;
	}

	private static function bad_path(): ImportException {
		return new ImportException(
			esc_html__(
				'The record element path must be plain element names separated by "/" (e.g. "item" or "channel/item"), at most 8 levels deep.',
				'404ops-data-tables'
			)
		);
	}

	private static function garbled(): ImportException {
		return new ImportException(
			esc_html__( 'The file is empty, too large, or not a well-formed XML document. The existing table data was left untouched.', '404ops-data-tables' )
		);
	}
}
