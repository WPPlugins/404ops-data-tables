<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * The rules for a table's FOLDER (dt#21 / P10): one short admin-only label
 * per table, used to organise the tables list. Empty means Unfiled.
 *
 * WHAT A FOLDER IS. Organisation, never content. It lives in its own
 * `folder` column on `ops404_dt_tables` (not in `settings_json`) so the list
 * can filter, page and count it in SQL, and it is written by its own narrow
 * repository method (`TableRepository::move_to_folder()`), which bumps no
 * revision: moving a table between folders changes nothing a visitor, an
 * embed, a cache key or a join fingerprint can observe. It is never
 * rendered on the front end, never captured by a table template (it is not
 * in `Template::SETTING_KEYS`, and `TemplateTest`'s OUT list pins it), and
 * it travels with a duplicate.
 *
 * A FOLDER EXISTS WHILE A TABLE USES IT. There is no folder registry: the
 * set of folders is `SELECT DISTINCT folder`, so a folder nobody uses any
 * more simply stops existing, and a rename is a bulk move of its tables
 * (see `docs/table-folders.md`).
 *
 * LABELS ARE EXACT. On the default MySQL adapter the column is
 * `utf8mb4_bin`, so "Finance" and "finance" are two folders; the editor's
 * suggestion list and the bulk-move field both offer the existing spellings.
 *
 * Pure PHP, no WordPress dependency -- unit tested as a bare TestCase. The
 * admin boundary runs `sanitize_text_field()` first (tags, line breaks,
 * stray octets); this class owns the bounds.
 *
 * @since 3.27.0
 */
final class Folder {

	/** Characters in one label. The column holds 100, so this can grow without a schema bump. */
	public const MAX_CHARS = 60;

	/** Distinct folders per site. A new folder past this is refused, never silently merged. */
	public const MAX_FOLDERS = 100;

	/** The list filter's value for "tables in no folder". */
	public const FILTER_UNFILED = 'unfiled';

	/**
	 * The list filter's prefix for a named folder. A prefix rather than the
	 * bare label so no label -- including one spelled "unfiled" -- can
	 * collide with the Unfiled value.
	 */
	public const FILTER_PREFIX = 'f:';

	/**
	 * The stored form of a typed label: whitespace collapsed and trimmed,
	 * control characters removed. '' is Unfiled. NULL is a refusal -- not
	 * UTF-8, or longer than MAX_CHARS -- and the caller must say so rather
	 * than store a shortened label the admin never typed.
	 */
	public static function normalize( string $raw ): ?string {
		if ( 1 !== preg_match( '//u', $raw ) ) {
			return null;
		}

		$clean = (string) preg_replace( '/[\p{Cc}\p{Cf}]+/u', ' ', $raw );
		$clean = trim( (string) preg_replace( '/[\s\p{Z}]+/u', ' ', $clean ) );

		return mb_strlen( $clean, 'UTF-8' ) > self::MAX_CHARS ? null : $clean;
	}

	/**
	 * Whether `$folder` may be assigned, given the folders already in use.
	 * Unfiled and an existing folder are always admitted; a NEW folder only
	 * while fewer than MAX_FOLDERS exist.
	 *
	 * @param list<string> $existing Non-empty labels currently in use.
	 */
	public static function admits( string $folder, array $existing ): bool {
		if ( '' === $folder || in_array( $folder, $existing, true ) ) {
			return true;
		}

		return count( array_filter( $existing, static fn( string $label ): bool => '' !== $label ) ) < self::MAX_FOLDERS;
	}

	/** The list filter's value for a folder ('' = Unfiled). */
	public static function filter_value( string $folder ): string {
		return '' === $folder ? self::FILTER_UNFILED : self::FILTER_PREFIX . $folder;
	}

	/**
	 * Reads the list filter back: NULL = every table, '' = Unfiled, else the
	 * folder label. Anything unrecognised or unnormalizable is "every
	 * table": a filter is a view, and a broken one shows everything rather
	 * than an empty list that looks like lost tables.
	 */
	public static function parse_filter( string $raw ): ?string {
		if ( self::FILTER_UNFILED === $raw ) {
			return '';
		}
		if ( 0 !== strpos( $raw, self::FILTER_PREFIX ) ) {
			return null;
		}

		$label = self::normalize( substr( $raw, strlen( self::FILTER_PREFIX ) ) );

		return null === $label || '' === $label ? null : $label;
	}

	/**
	 * Folder => table count, named folders in natural, case-insensitive
	 * order (the binary column's own order puts "Zebra" before "apple").
	 * Unfiled is not included; read it from the '' key of the input.
	 *
	 * @param array<string,int> $counts Label => count, '' for Unfiled.
	 * @return array<string,int>
	 */
	public static function sorted( array $counts ): array {
		$named = array();
		foreach ( $counts as $label => $count ) {
			if ( '' !== (string) $label ) {
				$named[ (string) $label ] = (int) $count;
			}
		}
		uksort( $named, static fn( $left, $right ): int => strnatcasecmp( (string) $left, (string) $right ) );

		return $named;
	}
}
