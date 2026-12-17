<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Data;

use Ops404DataTables\Table\Template;
use Ops404DataTables\Table\TemplateDocument;

defined( 'ABSPATH' ) || exit;

/**
 * The built-in STARTER templates (dt#17 / P01, slice 2): a handful of
 * ready-made looks shipped as template documents in `assets/templates/`.
 *
 * NEVER AUTO-WRITTEN. Nothing here touches the catalog option. A starter
 * reaches the admin's templates only when they press "Add to my templates",
 * and it gets there through `TemplateRepository::import_document()` -- the
 * SAME parse, the same bounds, the same name suffix an uploaded file meets.
 * A starter is not trusted because it ships with the plugin: it is validated
 * like any file, and `StarterTemplatesTest` proves each one parses with
 * nothing dropped and nothing adjusted (so a starter edited into an invalid
 * shape fails the build rather than quietly installing less than it shows).
 *
 * A CLOSED MAP, NEVER A PATH FROM A REQUEST. The request names a SLUG; the
 * slug is looked up in `FILES`, and only the map's own literal file name is
 * ever joined to the directory. A slug not in the map is simply unknown --
 * there is no string a request can send that becomes a path.
 *
 * The names and descriptions shown are translated here (a JSON file cannot
 * carry a translatable string), and the translated name is the one the
 * installed template gets. Column labels stay as shipped: they are the MATCH
 * key an apply uses against your own columns, and they are yours to rename.
 *
 * @since 3.18.0
 */
final class StarterTemplates {

	/** slug => file name under `assets/templates/`. */
	public const FILES = array(
		'price-list'         => 'price-list.json',
		'team-directory'     => 'team-directory.json',
		'product-comparison' => 'product-comparison.json',
		'event-schedule'     => 'event-schedule.json',
		'budget-tracker'     => 'budget-tracker.json',
	);

	private string $dir;

	public function __construct( ?string $dir = null ) {
		// plugin_dir_path( OPS404_DATA_TABLES_FILE ), as Block does: PHPStan resolves the FILE constant (its value is __FILE__) but not DIR's.
		$this->dir = null === $dir ? plugin_dir_path( OPS404_DATA_TABLES_FILE ) . 'assets/templates/' : trailingslashit( $dir );
	}

	public static function is_known( string $slug ): bool {
		return isset( self::FILES[ $slug ] );
	}

	/**
	 * The starter's document bytes, or NULL for an unknown slug or an
	 * unreadable file.
	 */
	public function bytes( string $slug ): ?string {
		if ( ! self::is_known( $slug ) ) {
			return null;
		}

		$path = $this->dir . self::FILES[ $slug ];
		if ( ! is_readable( $path ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a fixed file inside this plugin's own directory, named by the closed FILES map; not a remote URL.
		$bytes = file_get_contents( $path, false, null, 0, TemplateDocument::MAX_BYTES + 1 );

		return is_string( $bytes ) ? $bytes : null;
	}

	/**
	 * Every starter that parses, in the map's order, with its translated
	 * name and description. A starter that does not parse is left out of
	 * the list rather than offered as a button that can only fail.
	 *
	 * @return list<array{slug:string,name:string,description:string,template:Template}>
	 */
	public function all(): array {
		$out = array();

		foreach ( array_keys( self::FILES ) as $slug ) {
			$bytes = $this->bytes( $slug );
			if ( null === $bytes ) {
				continue;
			}

			$parsed = TemplateDocument::parse( $bytes );
			if ( 'ok' !== $parsed['status'] || null === $parsed['template'] ) {
				continue;
			}

			$out[] = array(
				'slug'        => $slug,
				'name'        => self::name( $slug ),
				'description' => self::description( $slug ),
				'template'    => $parsed['template'],
			);
		}

		return $out;
	}

	public static function name( string $slug ): string {
		$names = array(
			'price-list'         => __( 'Price list', '404ops-data-tables' ),
			'team-directory'     => __( 'Team directory', '404ops-data-tables' ),
			'product-comparison' => __( 'Product comparison', '404ops-data-tables' ),
			'event-schedule'     => __( 'Event schedule', '404ops-data-tables' ),
			'budget-tracker'     => __( 'Budget tracker', '404ops-data-tables' ),
		);

		return $names[ $slug ] ?? '';
	}

	public static function description( string $slug ): string {
		$descriptions = array(
			'price-list'         => __( 'Items with a right-aligned price column, a price-range filter, and availability coloured in stock, limited or sold out.', '404ops-data-tables' ),
			'team-directory'     => __( 'People with role, team and location filters, typo-tolerant search, and phone and email kept out of sorting.', '404ops-data-tables' ),
			'product-comparison' => __( 'Features against three plans under one "Plans" heading, "Yes" highlighted, every row shown in a fixed order.', '404ops-data-tables' ),
			'event-schedule'     => __( 'Sessions by date and time, with repeated dates merged into one cell and room and track filters.', '404ops-data-tables' ),
			'budget-tracker'     => __( 'Budget against actual spend with a totals row, and anything over budget shown in red.', '404ops-data-tables' ),
		);

		return $descriptions[ $slug ] ?? '';
	}
}
