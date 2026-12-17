<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Data\TemplateApplier;
use Ops404DataTables\Data\TemplateRepository;

defined( 'ABSPATH' ) || exit;

/**
 * "Start from a template" for EVERY Add New source form that creates a table
 * (dt#29, origin dt#17 P01's named deferral): the CSV file and link forms
 * had it; XML, registered PHP array, WordPress content, the three
 * WooCommerce sources, Google Sheets, native JSON and the Pro add-on's
 * private JSON API get the same select and the same after-import step
 * through this one object.
 *
 * ONE APPLY, NOT ONE PER SOURCE. After the source's own service returns the
 * new table's id, `args_after_import()` runs the SAME
 * `Data\TemplateApplier::apply()` the editor's "Apply template" runs and
 * merges its integer-only outcome into the redirect -- so no source form
 * has a create-from-template path of its own that could drift.
 *
 * THE HONEST MAPPING RULE FOR SOURCE-DERIVED COLUMNS. On every one of these
 * forms the SOURCE decides the columns (a CSV header, an XML element's
 * children, a JSON field mapping, the fixed WooCommerce/content column set).
 * A template never adds, removes, renames, reorders or (unless the template
 * itself opts in to retyping) retypes a column the source produced: it
 * matches by LABEL first and by POSITION only across compatible types
 * (`Table\TemplateMapper`, unchanged), styles what it matched, and the
 * editor's one-shot receipt lists every template column that found no
 * partner. A template saved from an earlier import of the same source
 * therefore matches every column by name; a template from a different
 * source styles the columns whose names agree and says which did not.
 *
 * THE IMPORT IS NEVER UNDONE by a template that will not apply: the table
 * exists, and the redirect says what the template did (`template_applied`,
 * `template_apply_partial`, `template_missing`), with the source's own
 * graver notice (`imported_with_issues`) still winning the one notice slot.
 *
 * Not offered where it does not fit, by decision (`docs/table-templates.md`):
 * the migration screens (TablePress, wpDataTables, Ninja Tables, Visualizer)
 * import the source plugin's OWN presentation, which a template would
 * overwrite; the form-entries and database-snapshot screens are per-row
 * one-click buttons that also RE-SYNC an already-imported table, where an
 * apply would restyle an existing table as a side effect of a refresh.
 * Every one of those tables takes a template from its editor afterwards.
 *
 * @since 3.28.0
 */
final class StartFromTemplate {

	/** The POST field every form's select submits (one name; only the submitted form's is read). */
	public const FIELD = 'ops404_dt_template';

	private ?TemplateApplier $applier;

	public function __construct( ?TemplateApplier $applier ) {
		$this->applier = $applier;
	}

	/**
	 * The step built on the plugin's own repositories -- for a source form
	 * that is not constructed in `Plugin::boot()`'s admin block (the Pro
	 * add-on's private JSON form) and so cannot be handed the shared one.
	 */
	public static function standard(): self {
		$tables = new TableRepository();

		return new self( new TemplateApplier( $tables, new TemplateRepository() ) );
	}

	/**
	 * The optional select, or nothing without an applier or while no
	 * template exists (`TemplatePanel::render_start_from()`'s honest
	 * absence). `$field_id` keeps each form's label target distinct on the
	 * one screen.
	 */
	public function render( string $field_id, string $testid ): void {
		if ( null === $this->applier ) {
			return;
		}

		( new TemplatePanel( $this->applier->templates() ) )->render_start_from( $field_id, $testid );
	}

	/**
	 * The template id the submitted form chose, 0 for none. The caller has
	 * already proven its own capability and nonce.
	 *
	 * @param array<mixed>|null $post The unslashed POST (defaults to $_POST).
	 */
	public static function chosen( ?array $post = null ): int {
		if ( null === $post ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- every caller has run its own check_admin_referer() (or AJAX nonce) before asking.
			return isset( $_POST[ self::FIELD ] ) ? absint( wp_unslash( $_POST[ self::FIELD ] ) ) : 0;
		}

		return isset( $post[ self::FIELD ] ) && is_scalar( $post[ self::FIELD ] ) ? absint( $post[ self::FIELD ] ) : 0;
	}

	/**
	 * The redirect args for a finished create, with the chosen template
	 * applied by the editor's own apply. With no template chosen (or no
	 * applier) this is exactly `ImportScreen::redirect_args_for()`.
	 *
	 * @param array{table_id:int,report:\Ops404DataTables\Import\Report} $result
	 * @param array<mixed>|null                                           $post The unslashed POST (defaults to $_POST).
	 * @return array<string,int|string>
	 */
	public function args_after_import( array $result, ?array $post = null ): array {
		$args = ImportScreen::redirect_args_for( $result );

		return $this->with_template( $args, (int) $result['table_id'], self::chosen( $post ) );
	}

	/**
	 * $args with template $template_id applied to $table_id merged in (the
	 * caller's own notice, when it has one, outranks the template's).
	 *
	 * @param array<string,int|string> $args
	 * @return array<string,int|string>
	 */
	public function with_template( array $args, int $table_id, int $template_id ): array {
		if ( $template_id < 1 || $table_id < 1 || null === $this->applier ) {
			return $args;
		}

		$applied = TemplateActions::apply_args( $table_id, $this->applier->apply( $table_id, $template_id ) );

		if ( isset( $args[ Notices::ARG ] ) ) {
			unset( $applied[ Notices::ARG ] );
		}

		return array_merge( $applied, $args );
	}
}
