<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * The ONE typed-cell to display-text conversion the document formats share
 * (dt#20: the Word writer, dt#20 P09: the PDF writer).
 *
 * A .docx table cell and a PDF table cell have the same problem: no cell
 * type system, only text. The rules for what text a typed cell becomes are
 * the export contract ("numbers verbatim, dates canonical, null empty"), so
 * they live in exactly one place -- extracted from `DocxWriter`, where they
 * were private, the moment a second consumer needed them, so the two
 * documents cannot drift apart on what `2480.0000` or a stored second count
 * looks like.
 *
 *  - null -- the empty string (an empty CELL; the caller keeps the grid).
 *  - time -- the canonical `HH:MM:SS` built from the stored second count.
 *  - num  -- the stored decimal VERBATIM.
 *  - date -- the canonical `Y-m-d` the typed conversion already produced.
 *  - str  -- the text as stored.
 *
 * Pure and WordPress-free.
 *
 * @since 3.14.0
 */
final class CellText {

	/**
	 * The display text for one typed cell (`TypeCaster::export_cell()`'s
	 * shape, or null).
	 *
	 * @param array{t:string,v:string|int}|null $cell
	 */
	public static function of( ?array $cell ): string {
		if ( null === $cell ) {
			return '';
		}
		if ( 'time' === $cell['t'] ) {
			$seconds = (int) $cell['v'];
			return sprintf(
				'%02d:%02d:%02d',
				intdiv( $seconds, 3600 ),
				intdiv( $seconds % 3600, 60 ),
				$seconds % 60
			);
		}
		// num (verbatim stored decimal), date (already canonical Y-m-d) and
		// str all render their value text as-is.
		return (string) $cell['v'];
	}
}
