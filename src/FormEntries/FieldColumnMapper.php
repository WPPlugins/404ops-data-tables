<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\FormEntries;

use Ops404DataTables\Import\TypeDetector;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * Pure translation from an adapter's FIELD list (and, where a field's type
 * is not declaratively mappable, a bounded sample of its stored values) into
 * the `Table\ColumnSet` an import imports with.
 *
 * No WordPress I/O -- `__()` is the one WordPress-shaped call it makes, for
 * nothing so far (every message this class could emit is the importer's
 * business) -- so every decision below is unit-assertable against a literal,
 * the same rule `Import\TablePressMapper` documents for itself.
 *
 * THE SPLIT the adapter contract promises ("typed by the form's field type
 * where mappable"):
 *
 * - MAPPABLE: a source field type with an unambiguous column-type equivalent
 *   -- GF's `number` is a NUMBER column, its `email` an EMAIL column, its
 *   `date` a DATE column -- is used verbatim. The form author declared the
 *   field's type in the form builder; second-guessing it from a few values
 *   would get it wrong exactly when the form has too few entries for
 *   confident inference.
 * - INFERRED: everything else -- the built-in store's label-only captures,
 *   GF's free-text types, any third-party type word this file has never
 *   heard of -- falls back to `Import\TypeDetector` over a bounded sample of
 *   the stored values, the same detector a CSV import runs. An unknown type
 *   word must degrade to inference, never to a crash and never silently to
 *   TEXT.
 *
 * @since 2.8.0
 */
final class FieldColumnMapper {

	/**
	 * Sampled-entry bound for inference: the same size TypeDetector itself
	 * caps at, applied to ROWS so a 60-column form does not multiply the
	 * read by 60.
	 */
	public const SAMPLE_ROWS = 500;

	/**
	 * Source field type => `Table\ColumnType`, for the words this plugin
	 * understands. Keys are matched LOWERCASED and exact -- source types are
	 * lowercase words by convention (GF's are; the built-in store emits
	 * 'text'), and an unmapped word means "infer", never "guess roughly".
	 *
 * Deliberately absent: GF composite types ('name', 'address' -- merged
 * prose, TEXT by inference), 'phone' (format varies too widely),
 * 'fileupload'/'post_image' (URL-ish, but inference over the actual
 * values is strictly better than assuming), everything post_/quiz_/poll_
 * (free text or site-specific), Forminator's 'currency' (its stored value
 * carries the field's own separators/precision, and inference over the
 * actual strings beats assuming every site formats alike).
	 *
	 * @return array<string,string>
	 */
	public static function type_map(): array {
		return array(
			'text'        => ColumnType::TEXT,
			'hidden'      => ColumnType::TEXT,
			'textarea'    => ColumnType::TEXT,
			'select'      => ColumnType::TEXT,
			'radio'       => ColumnType::TEXT,
			'checkbox'    => ColumnType::TEXT,
			'multiselect' => ColumnType::TEXT,
			'list'        => ColumnType::TEXT,
			'name'        => ColumnType::TEXT,
			'address'     => ColumnType::TEXT,
			'phone'       => ColumnType::TEXT,
			'number'      => ColumnType::NUMBER,
			'quantity'    => ColumnType::NUMBER,
			'total'       => ColumnType::NUMBER,
			// Forminator's rating field is a declared 1..N numeric answer
			// (its star picker stores the chosen number), the same declared
			// meaning the quantity field carries in Gravity Forms.
			'rating'      => ColumnType::NUMBER,
			'email'       => ColumnType::EMAIL,
			'website'     => ColumnType::URL,
			// Formidable's URL field is typed `url` (Gravity Forms' word is
			// `website`) -- same declared meaning, both carried.
			'url'         => ColumnType::URL,
			'date'        => ColumnType::DATE,
			'time'        => ColumnType::TIME,
		);
	}

	/**
	 * Builds the import's ColumnSet: one column per field, in field order,
	 * keys `c1..cN` -- the same key convention `Importer::build_columns()`
	 * and `PhpArraySource::explicit_columns()` mint, so a form-imported
	 * table's columns are indistinguishable in storage from any other
	 * import's.
	 *
	 * @param array<int,array{key:string,label:string,type:string}> $fields
	 * @param array<int,array<string,string>>                       $sample_rows Bounded sample keyed by
	 *   field KEY (the `entries()` shape), consumed only for fields whose
	 *   type needs inference. May be empty (a form with zero entries can
	 *   still be imported as an empty table); such fields land as TEXT.
	 * @return ColumnSet|null null only when the form declares no fields at
	 *   all -- the importer's named "nothing to import" case.
	 */
	public static function columns( array $fields, array $sample_rows = array() ): ?ColumnSet {
		if ( array() === $fields ) {
			return null;
		}

		$map         = self::type_map();
		$defs        = array();
		$seq         = 1;
		$seen_labels = array();

		foreach ( $fields as $field ) {
			$label   = '' !== trim( $field['label'] ) ? trim( $field['label'] ) : sprintf( 'Field %s', $field['key'] );
			$seq_key = 'c' . $seq;
			++$seq;

			// Duplicate labels are legal in a form and fatal in a ColumnSet's
			// header semantics; the later twin is kept, with an ordinal, so
			// neither column is lost and both stay distinguishable.
			if ( isset( $seen_labels[ $label ] ) ) {
				$seen_labels[ $label ] += 1;
				$label                  = sprintf( '%s (%d)', $label, $seen_labels[ $label ] );
			} else {
				$seen_labels[ $label ] = 1;
			}

			$type = $map[ strtolower( trim( $field['type'] ) ) ] ?? null;

			if ( null === $type ) {
				$type = self::infer( $field['key'], $sample_rows );
			}

			$defs[] = new ColumnDef( $seq_key, $label, $type );
		}

		return new ColumnSet( $defs );
	}

	/**
	 * TypeDetector over one field's sampled values -- the CSV import's own
	 * detector, so "which type wins" never differs between a file import and
	 * a form import.
	 *
	 * @param array<int,array<string,string>> $sample_rows
	 */
	private static function infer( string $key, array $sample_rows ): string {
		$values = array();

		foreach ( array_slice( $sample_rows, 0, self::SAMPLE_ROWS ) as $row ) {
			$values[] = $row[ $key ] ?? '';
		}

		return TypeDetector::detect( $values )['type'];
	}
}
