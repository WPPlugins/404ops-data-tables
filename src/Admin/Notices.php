<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Table\Folder;

defined( 'ABSPATH' ) || exit;

/**
 * The reader for the `ops404_notice` query arg every mutation handler in this
 * plugin already redirects back with.
 *
 * Three write sites shipped without one: `TableEditorSaveHandler::redirect()`
 * appends `ops404_notice=saved`, `TableActions::handle_delete()` appends
 * `deleted`, and `handle_duplicate()` appends `duplicated`. Nothing anywhere
 * in the plugin READ that arg, so every one of those redirects landed the user
 * back on a screen that looked exactly as it had before they pressed the
 * button. On the editor that is the worst case of the three: the Columns and
 * Display tabs re-render from the freshly saved row, so a save that silently
 * did nothing and a save that worked perfectly are pixel-identical, and the
 * only way to tell them apart is to reload and compare from memory.
 *
 * A PRG redirect that carries a status code nobody renders is not a smaller
 * bug than one that carries nothing -- it is the same bug with the fix already
 * half written, which is why this reads the codes that were already being
 * written rather than inventing a parallel channel.
 *
 * Deliberately a fixed CODE => message map and not a message-in-the-URL like
 * `ImportScreen`'s `ops404_error`: that one carries an exception's own text
 * (which cannot be enumerated in advance), whereas these are a closed set the
 * plugin itself emits. A closed set stays translatable, cannot be used to
 * paint arbitrary text into an admin screen from a crafted link, and fails
 * safe -- an unrecognised code renders nothing at all rather than an empty
 * notice box.
 *
 * @since 1.0.0
 */
final class Notices {

	/**
	 * The query arg every redirect in this plugin signs its outcome with.
	 */
	public const ARG = 'ops404_notice';

	/**
	 * Renders the notice for the current request's `ops404_notice`, if any.
	 *
	 * Safe to call on any screen: with the arg absent or unrecognised it
	 * emits nothing.
	 *
	 * The `refreshed` notice composes the refresh report (dt#18) into its
	 * text from FOUR dedicated integer-only query args. They are read with
	 * absint() and nothing else, so the closed-set rule holds: numbers from
	 * the URL can reshape the sentence, never paint text into it.
	 */
	public static function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this plugin's own PRG outcome code, not a state-changing request; the code is looked up in the closed map below and never echoed.
		$code = isset( $_GET[ self::ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::ARG ] ) ) : '';

		$notice = self::notice_for( $code );

		if ( null === $notice ) {
			return;
		}

		if ( 'refreshed' === $code ) {
			$notice = self::refreshed_notice( $notice );
		}

		if ( 'folder_moved' === $code ) {
			$notice = self::folder_moved_notice();
		}

		if ( in_array( $code, array( 'template_applied', 'template_apply_partial', 'template_table_created' ), true ) ) {
			$notice = self::template_receipt_notice( $notice );
		}

		\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
			$notice['type'],
			'<p>' . esc_html( $notice['text'] ) . '</p>',
			'csv-tables-notice'
		);
	}

	/**
	 * The refreshed-table sentence with its honest counts: totals always,
	 * position-wise added/removed/changed only when the diff actually ran
	 * (`refresh_diffed=1`) -- a report of zeros that meant "not computed"
	 * would read as "nothing changed".
	 *
	 * @param array{type:string,text:string} $notice
	 * @return array{type:string,text:string}
	 */
	private static function refreshed_notice( array $notice ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only composition of this plugin's own PRG outcome numbers; absint() is the only reader.
		$rows   = isset( $_GET['refresh_rows'] ) ? absint( $_GET['refresh_rows'] ) : 0;
		$diffed = isset( $_GET['refresh_diffed'] ) && '1' === sanitize_key( wp_unslash( (string) $_GET['refresh_diffed'] ) );

		if ( ! $diffed ) {
			return array(
				'type' => $notice['type'],
				'text' => sprintf(
					/* translators: %s: number of rows, already formatted for the site's locale. */
					_n(
						'Table refreshed from its source: %s row now.',
						'Table refreshed from its source: %s rows now.',
						$rows,
						'404ops-data-tables'
					),
					number_format_i18n( $rows )
				),
			);
		}

		$added   = isset( $_GET['refresh_added'] ) ? absint( $_GET['refresh_added'] ) : 0;
		$removed = isset( $_GET['refresh_removed'] ) ? absint( $_GET['refresh_removed'] ) : 0;
		$changed = isset( $_GET['refresh_changed'] ) ? absint( $_GET['refresh_changed'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return array(
			'type' => $notice['type'],
			'text' => sprintf(
				/* translators: 1: total rows, 2: rows added, 3: rows removed, 4: rows changed; all already formatted for the site's locale. */
				__( 'Table refreshed from its source: %1$s rows now — %2$s added, %3$s removed, %4$s changed (compared row by position).', '404ops-data-tables' ),
				number_format_i18n( $rows ),
				number_format_i18n( $added ),
				number_format_i18n( $removed ),
				number_format_i18n( $changed )
			),
		);
	}

	/**
	 * The bulk "Move to folder" receipt (dt#21), from two integer-only args
	 * (`moved`, `moved_failed`) -- the folder's NAME never travels in the
	 * URL, so the closed-set rule holds. Any failure makes it a warning.
	 *
	 * @return array{type:string,text:string}
	 */
	private static function folder_moved_notice(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only composition of this plugin's own PRG outcome numbers; absint() is the only reader.
		$moved  = isset( $_GET['moved'] ) ? absint( $_GET['moved'] ) : 0;
		$failed = isset( $_GET['moved_failed'] ) ? absint( $_GET['moved_failed'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$text = sprintf(
			/* translators: %s: number of tables, already formatted for the site's locale. */
			_n( '%s table moved.', '%s tables moved.', $moved, '404ops-data-tables' ),
			number_format_i18n( $moved )
		);
		if ( 0 === $failed ) {
			return array(
				'type' => 'success',
				'text' => $text,
			);
		}

		return array(
			'type' => 'warning',
			'text' => $text . ' ' . sprintf(
				/* translators: %s: number of tables, already formatted for the site's locale. */
				_n( '%s table could not be moved; try again.', '%s tables could not be moved; try again.', $failed, '404ops-data-tables' ),
				number_format_i18n( $failed )
			),
		);
	}

	/**
	 * The apply receipt's headline: "N applied, M skipped", from two
	 * integer-only query args (`tpl_applied`, `tpl_skipped`). Read with
	 * absint() and nothing else, so the closed-set rule holds -- numbers from
	 * the URL reshape the sentence, never paint text into it. The REASONS a
	 * unit was skipped never travel in the URL; the editor's receipt panel
	 * reads them from a per-user transient (`Data\TemplateApplier::
	 * take_receipt()`).
	 *
	 * @param array{type:string,text:string} $notice
	 * @return array{type:string,text:string}
	 */
	private static function template_receipt_notice( array $notice ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only composition of this plugin's own PRG outcome numbers; absint() is the only reader.
		$applied = isset( $_GET['tpl_applied'] ) ? absint( $_GET['tpl_applied'] ) : 0;
		$skipped = isset( $_GET['tpl_skipped'] ) ? absint( $_GET['tpl_skipped'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return array(
			'type' => $notice['type'],
			'text' => sprintf(
				/* translators: 1: text of the base notice sentence, 2: number of template parts applied, 3: number skipped; the numbers are already formatted for the site's locale. */
				__( '%1$s %2$s applied, %3$s skipped.', '404ops-data-tables' ),
				$notice['text'],
				number_format_i18n( $applied ),
				number_format_i18n( $skipped )
			),
		);
	}

	/**
	 * The code => notice map, resolved.
	 *
	 * Split out from `render()` so the mapping is provable without a
	 * WordPress request: the thing worth pinning is that each code a
	 * redirect actually writes resolves to a notice, and that an unknown one
	 * resolves to nothing.
	 *
	 * Every `type` here is a token `Ops404\DataTables\Vendor\Ops404\Ui\Render::notice()` accepts
	 * (info|success|warning|error|nudge). Passing one it does not raises a
	 * `_doing_it_wrong()` under WP_DEBUG and silently downgrades the
	 * severity the user sees, so this map is the one place to check when
	 * adding a code.
	 *
	 * @return array{type:string,text:string}|null
	 */
	public static function notice_for( string $code ): ?array {
		switch ( $code ) {
			case 'saved':
				return array(
					'type' => 'success',
					'text' => __( 'Changes saved.', '404ops-data-tables' ),
				);
			case 'deleted':
				return array(
					'type' => 'success',
					'text' => __( 'Table deleted.', '404ops-data-tables' ),
				);
			case 'duplicated':
				return array(
					'type' => 'success',
					'text' => __( 'Table duplicated.', '404ops-data-tables' ),
				);
			case 'imported_with_issues':
				// Warning, not error: the table WAS created and most rows
				// did land -- see ImportScreen::handle() and
				// Importer::report_write_failures(). This only fires when
				// Report::error_count() is non-zero, so it is never shown
				// on a clean import.
				return array(
					'type' => 'warning',
					'text' => __( 'The table was imported, but some rows could not be added exactly as uploaded. Check the row count against your source file.', '404ops-data-tables' ),
				);
			case 'name_empty':
				// Warning, not success: the rest of the submission WAS
				// stored, so calling this an error would misdescribe it,
				// but the one field the user most likely came to change is
				// not what they typed. A chip and a notice describing the
				// same fact must not disagree about its severity, and
				// neither must a notice and the screen under it.
				return array(
					'type' => 'warning',
					'text' => __( 'Your other changes were saved, but a table needs a name — the previous one was kept.', '404ops-data-tables' ),
				);
			case 'folder_moved':
				// The base sentence; render() composes the counts in.
				return array(
					'type' => 'success',
					'text' => __( 'Tables moved.', '404ops-data-tables' ),
				);
			case 'folder_move_none':
				return array(
					'type' => 'warning',
					'text' => __( 'No tables were moved: select at least one table first.', '404ops-data-tables' ),
				);
			case 'folder_move_invalid':
				return array(
					'type' => 'error',
					'text' => sprintf(
						/* translators: %d: maximum number of characters in a folder name. */
						__( 'No tables were moved: a folder name can be at most %d characters.', '404ops-data-tables' ),
						Folder::MAX_CHARS
					),
				);
			case 'folder_move_limit':
				return array(
					'type' => 'error',
					'text' => sprintf(
						/* translators: %d: maximum number of folders. */
						__( 'No tables were moved: this site already has %d folders. Pick an existing folder, or empty one you no longer need.', '404ops-data-tables' ),
						Folder::MAX_FOLDERS
					),
				);
			case 'folder_invalid':
				// Warning, like name_empty: the rest of the save landed.
				return array(
					'type' => 'warning',
					'text' => sprintf(
						/* translators: %d: maximum number of characters in a folder name. */
						__( 'Your other changes were saved, but a folder name can be at most %d characters — the previous folder was kept.', '404ops-data-tables' ),
						Folder::MAX_CHARS
					),
				);
			case 'folder_limit':
				return array(
					'type' => 'warning',
					'text' => sprintf(
						/* translators: %d: maximum number of folders. */
						__( 'Your other changes were saved, but this site already has %d folders — the previous folder was kept. Pick an existing folder, or empty one you no longer need.', '404ops-data-tables' ),
						Folder::MAX_FOLDERS
					),
				);
			case 'synced':
				return array(
					'type' => 'success',
					'text' => __( 'Table synced from its source.', '404ops-data-tables' ),
				);
			case 'sync_failed':
				// Error, and it points at where the reason IS. Every failure
				// SyncRunner records is a full sentence -- "the source
				// answered 404", "it returned a web page rather than data" --
				// stored on the table and shown on its Source tab. Repeating
				// it here would mean two places to keep in step; sending the
				// admin to the one that also carries the run history does not.
				return array(
					'type' => 'error',
					'text' => __( 'The sync did not complete. The table still shows its previous data — open its Source tab for what went wrong.', '404ops-data-tables' ),
				);
			case 'refreshed':
				// The base sentence; Notices::render() composes the refresh
				// report into this text from the integer-only args the
				// redirect carries (see refreshed_notice()).
				return array(
					'type' => 'success',
					'text' => __( 'Table refreshed from its source.', '404ops-data-tables' ),
				);
			case 'refresh_failed':
				// Error. When the redirect also carries an `ops404_error`
				// (the reason -- "source file is missing", "the stored copy
				// changed"), the list screen renders it as its own notice
				// right beside this one; without it this still says what is
				// true: nothing was replaced.
				return array(
					'type' => 'error',
					'text' => __( 'The refresh did not complete. The table still shows its previous data.', '404ops-data-tables' ),
				);
			case 'join_rebuilt':
				return array(
					'type' => 'success',
					'text' => __( 'Join rebuilt from its source tables. Row ids are new, so hidden rows and per-cell styles set on the join table itself no longer apply.', '404ops-data-tables' ),
				);
			case 'join_rebuild_failed':
				// Error, like refresh_failed: the reason (a non-unique key, a
				// cap, a changed source) rides `ops404_error` beside it, and
				// this still says what is true without it -- the previous
				// result was kept.
				return array(
					'type' => 'error',
					'text' => __( 'The join was not rebuilt. The previous result was kept.', '404ops-data-tables' ),
				);
			case 'delete_failed':
				// Error, and worth its own code rather than a generic one:
				// the screen behind this notice still lists the table, so a
				// vague failure reads as a UI glitch. Naming what did not
				// happen is what stops the admin from assuming the data is
				// gone when it is not.
				return array(
					'type' => 'error',
					'text' => __( 'The table could not be deleted. It is still listed below — try again, and check your database if it keeps failing.', '404ops-data-tables' ),
				);
			case 'duplicate_failed':
				return array(
					'type' => 'error',
					'text' => __( 'The table could not be duplicated. Nothing was changed — the original is untouched.', '404ops-data-tables' ),
				);
			case 'save_failed':
				// The one code that must never be a warning. Everything the
				// user typed is gone the moment this screen reloads, and the
				// form redraws from the database looking exactly as if it had
				// saved. If they read this as cosmetic they will navigate
				// away and lose the edit.
				return array(
					'type' => 'error',
					'text' => __( 'Your changes could not be saved and the table is unchanged. Nothing was lost from the table itself, but you will need to make the edit again.', '404ops-data-tables' ),
				);
			case 'template_saved':
				return array(
					'type' => 'success',
					'text' => __( 'Template saved. Apply it from any table\'s editor, or pick it when you add a table.', '404ops-data-tables' ),
				);
			case 'template_name_empty':
				// Error, not the `name_empty` warning: there the rest of the
				// submission WAS stored. Here the name is the whole submission
				// and nothing was.
				return array(
					'type' => 'error',
					'text' => __( 'Give the template a name. Nothing was saved.', '404ops-data-tables' ),
				);
			case 'template_limit':
				return array(
					'type' => 'error',
					'text' => sprintf(
						/* translators: %d: the most templates that can be saved. */
						__( 'You already have the most templates that can be saved (%d). Delete one first. Nothing was saved.', '404ops-data-tables' ),
						\Ops404DataTables\Table\TemplateCatalog::MAX_TEMPLATES
					),
				);
			case 'template_too_large':
				return array(
					'type' => 'error',
					'text' => __( 'This table\'s layout is too large to keep as a template (too many columns or too much formatting). Nothing was saved.', '404ops-data-tables' ),
				);
			case 'template_save_failed':
				return array(
					'type' => 'error',
					'text' => __( 'The template could not be saved. The table is unchanged — try again.', '404ops-data-tables' ),
				);
			case 'template_applied':
				// The base sentence; Notices::render() composes the receipt's
				// counts into it (see template_receipt_notice()).
				return array(
					'type' => 'success',
					'text' => __( 'Template applied.', '404ops-data-tables' ),
				);
			case 'template_apply_partial':
				// Warning, and it says which half is missing: the columns were
				// written, the display settings were not.
				return array(
					'type' => 'warning',
					'text' => __( 'The template\'s column settings were applied, but its display settings could not be saved. Check the Display tab.', '404ops-data-tables' ),
				);
			case 'template_apply_failed':
				return array(
					'type' => 'error',
					'text' => __( 'The template could not be applied. The table is unchanged.', '404ops-data-tables' ),
				);
			case 'template_missing':
				return array(
					'type' => 'error',
					'text' => __( 'That template or table no longer exists. Nothing was changed.', '404ops-data-tables' ),
				);
			case 'template_deleted':
				return array(
					'type' => 'success',
					'text' => __( 'Template deleted. Tables it was applied to are unchanged.', '404ops-data-tables' ),
				);
			case 'template_delete_failed':
				return array(
					'type' => 'error',
					'text' => __( 'The template could not be deleted. It is still listed — try again.', '404ops-data-tables' ),
				);
			case 'template_renamed':
				return array(
					'type' => 'success',
					'text' => __( 'Template renamed.', '404ops-data-tables' ),
				);
			case 'template_name_taken':
				// Refused rather than suffixed: the admin typed this name on
				// purpose (see TemplateCatalog::renamed()).
				return array(
					'type' => 'error',
					'text' => __( 'Another template already has that name. Choose a different one. Nothing was changed.', '404ops-data-tables' ),
				);
			case 'template_rename_failed':
				return array(
					'type' => 'error',
					'text' => __( 'The template could not be renamed. It keeps its old name — try again.', '404ops-data-tables' ),
				);
			case 'template_updated':
				// dt#29: an in-place edit (TemplatesScreen view=edit). Tables
				// the template was applied to keep what they got.
				return array(
					'type' => 'success',
					'text' => __( 'Template saved. Tables it was applied to before keep the settings they got; apply it again to update them.', '404ops-data-tables' ),
				);
			case 'template_no_columns':
				return array(
					'type' => 'error',
					'text' => __( 'A template needs at least one column. Nothing was changed.', '404ops-data-tables' ),
				);
			case 'template_update_failed':
				return array(
					'type' => 'error',
					'text' => __( 'The template could not be saved. It is unchanged — try again.', '404ops-data-tables' ),
				);
			case 'template_table_created':
				// The base sentence; Notices::render() composes the apply
				// counts into it, as for template_applied.
				return array(
					'type' => 'success',
					'text' => __( 'Table created from the template, with no rows yet. Add rows on the Data tab.', '404ops-data-tables' ),
				);
			case 'template_table_create_failed':
				return array(
					'type' => 'error',
					'text' => __( 'The table could not be created from the template. Nothing was created.', '404ops-data-tables' ),
				);
			case 'template_imported':
				return array(
					'type' => 'success',
					'text' => __( 'Template imported. Everything in it was checked the same way a template saved here is.', '404ops-data-tables' ),
				);
			case 'template_starter_added':
				return array(
					'type' => 'success',
					'text' => __( 'Starter template added to your templates.', '404ops-data-tables' ),
				);
			case 'template_import_file':
				return array(
					'type' => 'error',
					'text' => __( 'Choose a template file exported from 404ops Data Tables (a .json file). That upload could not be read as one. Nothing was imported.', '404ops-data-tables' ),
				);
			case 'template_import_too_large':
				return array(
					'type' => 'error',
					'text' => sprintf(
						/* translators: %d: the largest template file accepted, in kilobytes. */
						__( 'That template is too large (a file over %d KB, too many columns, or too much formatting). Nothing was imported.', '404ops-data-tables' ),
						(int) ( \Ops404DataTables\Table\TemplateDocument::MAX_BYTES / 1024 )
					),
				);
			case 'template_import_invalid':
				return array(
					'type' => 'error',
					'text' => __( 'That file is not a 404ops Data Tables template, or it is damaged. Nothing was imported.', '404ops-data-tables' ),
				);
			case 'template_import_version':
				// Named apart from "invalid": the answer here is to update the
				// plugin, not to distrust the file.
				return array(
					'type' => 'error',
					'text' => __( 'That template was exported by a newer version of 404ops Data Tables. Update the plugin, then import it again. Nothing was imported.', '404ops-data-tables' ),
				);
			case 'template_import_empty':
				return array(
					'type' => 'error',
					'text' => __( 'That template file has no usable name or no columns. Nothing was imported.', '404ops-data-tables' ),
				);
			case 'template_import_failed':
				return array(
					'type' => 'error',
					'text' => __( 'The template could not be saved. Nothing was imported — try again.', '404ops-data-tables' ),
				);
			default:
				return null;
		}
	}
}
