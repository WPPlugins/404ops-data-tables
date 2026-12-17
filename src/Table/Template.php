<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * One saved TABLE TEMPLATE (dt#17 / P01, slice 1): the PRESENTATION and
 * STRUCTURE of a table, detached from the table it was captured from, so it
 * can be applied to another.
 *
 * WHAT A TEMPLATE IS NOT. It is not a table. It holds no row, no source
 * binding, no column KEY, no per-cell style, no hidden-row set, no merged-cell
 * map, no formula configuration and no public-query policy -- every one of
 * those is either data, identity or PUBLICATION STATE, and copying any of them
 * onto a different table would be either meaningless (a row id means nothing
 * on another table) or a quiet publication decision (a hidden-row set or a
 * public query moved by a "style" action). `docs/table-templates.md` names the
 * full OUT list, and `TemplateTest` pins it with a property test that plants a
 * value under every excluded key and proves none survives `capture()`.
 *
 * WHY NOT THE EXISTING `is_template` ROW MODEL. The tables row already has an
 * `is_template` column, but every `TableRepository::all()`/`find()` consumer
 * (the tables list, the REST surface, the shortcode, the embed index) would
 * then have to learn to skip template rows -- and any one that forgot would
 * LEAK a template as a public table. A template here is one entry in one
 * non-autoloaded option (see `TemplateCatalog`), so it cannot appear anywhere
 * a table is read.
 *
 * COLUMNS ARE MATCHED BY LABEL, NOT KEY. Column keys (`c1`, `c2`) are opaque,
 * per-table identity; a template carries none. Each captured column keeps its
 * label (the match key, see `TemplateMapper`), its TYPE (the compatibility
 * gate -- a template never retypes a column) and its presentation. Structure
 * settings that name columns (`column_groups`, `subheader`, `merge_rows`,
 * `group_by`) are stored as template-local ORDINALS -- the index of the column
 * in this template's own list -- and remapped through the match table on
 * apply. The same ordinals become the keys `o0`, `o1`... of a virtual
 * `ColumnSet`, which is what lets `Structure`'s OWN sanitizers validate them
 * here: one grammar for groups, subtitles and the merge column, not a second
 * copy that could drift.
 *
 * EVERY READ RE-NORMALIZES. `from_array()` is the only constructor and it
 * rebuilds each field from an enum, a bound or a column-definition round trip,
 * so a corrupted option row degrades to a smaller (or absent) template, never
 * to a warning and never to a value the render seam has not seen before.
 *
 * Pure PHP, no WordPress dependency -- unit tested as a bare TestCase like the
 * rest of this namespace, which is why text is cleaned with plain PHP.
 *
 * @since 3.14.0
 */
final class Template {

	public const MAX_NAME_CHARS  = 100;
	public const MAX_LABEL_CHARS = 200;
	/** Columns per template. A table with more is refused at capture, never truncated. */
	public const MAX_COLUMNS = 100;
	/** One template's encoded size, in bytes. */
	public const MAX_BYTES     = 65536;
	public const MAX_PAGE_SIZE = 100000;

	/**
	 * The display presets the Display tab offers. A mirror of
	 * `Admin\DisplayTab::PRESETS`, because this namespace must not load
	 * WordPress-tier classes; `TemplateTest` pins the two lists equal.
	 */
	public const PRESETS = array( 'clean', 'minimal', 'striped', 'bordered', 'compact', 'contrast' );

	public const RESPONSIVE = array( 'scroll', 'collapse', 'priority' );

	/** The settings keys a template carries, and the ONLY ones. */
	public const SETTING_KEYS = array(
		'preset',
		'accent',
		'page_size',
		'responsive',
		'global_search',
		'fuzzy_search',
		'filter_builder',
		'exports',
		'footer',
		'subheader',
		'column_groups',
		'merge_rows',
		'group_by',
		// dt#29: the visitor's rows-per-page switch (Table\PageLength), the
		// fixed header / pinned columns (Table\FixedLayout), the date order
		// (an EXPLICIT apply unit -- '' means "leave each table's own"), the
		// opt-in column retyping, and the two named-query lists, stored in
		// the template's ordinal space like every other column reference.
		'page_length_choices',
		'page_length_sizes',
		'fixed_layout',
		'date_order',
		'retype_columns',
		'filter_presets',
		'saved_views',
	);

	/** The date orders a table can hold; '' in a template means "leave the table's own". */
	public const DATE_ORDERS = array( 'mdy', 'dmy', 'ymd' );

	/**
	 * The named-query bounds, mirrors of `Frontend\FilterGrammar` /
	 * `Frontend\SavedViews` (this namespace must not load WordPress-tier
	 * classes); `TemplateTest` pins each mirror equal to its source.
	 */
	public const MAX_PRESETS    = 4;
	public const MAX_VIEWS      = 20;
	public const MAX_QUERY_NAME = 64;
	public const MAX_CONDITIONS = 8;
	public const MAX_SORTS      = 3;
	public const MAX_VALUE      = 191;

	/**
	 * The per-column keys a template carries, and the ONLY ones: exactly
	 * what `normalize_column()` returns. `TemplateDocument` drops (and names)
	 * any other key an imported file puts on a column; `TemplateTest` pins
	 * this list equal to a normalized column's keys.
	 *
	 * @since 3.18.0
	 */
	public const COLUMN_KEYS = array(
		'label',
		'type',
		'currency',
		'visible',
		'sortable',
		'filterable',
		'filter',
		'priority',
		'width',
		'format',
		'rules',
	);

	private int $id;
	private string $name;
	private string $created_at;
	/** @var list<array<string,mixed>> */
	private array $columns;
	/** @var array<string,mixed> */
	private array $settings;

	/**
	 * @param list<array<string,mixed>> $columns
	 * @param array<string,mixed>       $settings
	 */
	private function __construct( int $id, string $name, string $created_at, array $columns, array $settings ) {
		$this->id         = $id;
		$this->name       = $name;
		$this->created_at = $created_at;
		$this->columns    = $columns;
		$this->settings   = $settings;
	}

	/**
	 * Reads a stored (or any untrusted) value back into a Template, or NULL
	 * when nothing usable survives: no name, no column, more columns than the
	 * bound, or an encoded size past MAX_BYTES.
	 *
	 * @param mixed $raw The stored entry.
	 * @param bool  $require_id Stored entries need a positive id; a freshly captured one gets its id from the catalog.
	 */
	public static function from_array( $raw, bool $require_id = true ): ?self {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$id = isset( $raw['id'] ) && is_numeric( $raw['id'] ) ? (int) $raw['id'] : 0;
		if ( $require_id && $id < 1 ) {
			return null;
		}

		$name = self::clean_text( $raw['name'] ?? '', self::MAX_NAME_CHARS );
		if ( '' === $name ) {
			return null;
		}

		$created = isset( $raw['created_at'] ) && is_string( $raw['created_at'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $raw['created_at'] ) ? $raw['created_at'] : '';

		$columns = array();
		if ( is_array( $raw['columns'] ?? null ) ) {
			foreach ( $raw['columns'] as $column ) {
				if ( is_array( $column ) ) {
					$columns[] = self::normalize_column( $column );
				}
			}
		}
		if ( array() === $columns || count( $columns ) > self::MAX_COLUMNS ) {
			return null;
		}

		$template = new self(
			max( 0, $id ),
			$name,
			$created,
			$columns,
			self::normalize_settings( is_array( $raw['settings'] ?? null ) ? $raw['settings'] : array(), count( $columns ) )
		);

		return $template->encoded_size() > self::MAX_BYTES ? null : $template;
	}

	/**
	 * Captures a table's presentation. Everything not on the IN list is never
	 * read: the source values are plucked key by key, so an added table
	 * setting cannot leak into a template by accident -- it has to be added
	 * here on purpose.
	 *
	 * @param ColumnSet           $columns  The table's columns.
	 * @param array<string,mixed> $settings The table's settings map.
	 */
	public static function capture( string $name, string $created_at, ColumnSet $columns, array $settings ): ?self {
		$captured = array();
		$ordinal  = array();

		foreach ( $columns as $index => $col ) {
			$ordinal[ $col->key() ] = $index;
			$row                    = $col->to_array();
			unset( $row['key'], $row['styles'] );
			$captured[] = $row;
		}

		$groups = array();
		if ( is_array( $settings['column_groups'] ?? null ) ) {
			foreach ( $settings['column_groups'] as $group ) {
				if ( ! is_array( $group ) || ! is_array( $group['columns'] ?? null ) ) {
					continue;
				}
				$members = array();
				foreach ( $group['columns'] as $key ) {
					if ( is_string( $key ) && isset( $ordinal[ $key ] ) ) {
						$members[] = $ordinal[ $key ];
					}
				}
				$groups[] = array(
					'label'   => $group['label'] ?? '',
					'columns' => $members,
				);
			}
		}

		$subheader = array();
		if ( is_array( $settings['subheader'] ?? null ) ) {
			foreach ( $settings['subheader'] as $key => $text ) {
				if ( isset( $ordinal[ (string) $key ] ) ) {
					$subheader[ $ordinal[ (string) $key ] ] = $text;
				}
			}
		}

		$merge    = $settings['merge_rows'] ?? '';
		$group_by = $settings['group_by'] ?? '';
		$order    = $settings['date_order'] ?? '';

		return self::from_array(
			array(
				'id'         => 0,
				'name'       => $name,
				'created_at' => $created_at,
				'columns'    => $captured,
				'settings'   => array(
					'preset'              => $settings['preset'] ?? null,
					'accent'              => $settings['accent'] ?? null,
					'page_size'           => $settings['page_size'] ?? null,
					'responsive'          => $settings['responsive'] ?? null,
					'global_search'       => $settings['global_search'] ?? null,
					'fuzzy_search'        => $settings['fuzzy_search'] ?? null,
					'filter_builder'      => $settings['filter_builder'] ?? null,
					'exports'             => $settings['exports'] ?? null,
					'footer'              => $settings['footer'] ?? null,
					'subheader'           => $subheader,
					'column_groups'       => $groups,
					'merge_rows'          => is_string( $merge ) && isset( $ordinal[ $merge ] ) ? $ordinal[ $merge ] : null,
					'group_by'            => is_string( $group_by ) && isset( $ordinal[ $group_by ] ) ? $ordinal[ $group_by ] : null,
					'page_length_choices' => $settings[ PageLength::SETTING ] ?? null,
					'page_length_sizes'   => $settings[ PageLength::SIZES_SETTING ] ?? null,
					'fixed_layout'        => $settings[ FixedLayout::SETTING ] ?? null,
					// The table's date order is captured as what it IS; an
					// admin who wants a template that leaves every table's
					// own order alone sets it to "leave" in the edit view.
					'date_order'          => is_string( $order ) ? $order : '',
					// Retyping is opt-in on the template, never captured on:
					// a table has no "retype others" opinion to capture.
					'retype_columns'      => false,
					'filter_presets'      => self::queries_to_ordinals( $settings['filter_presets'] ?? null, $ordinal, false ),
					'saved_views'         => self::queries_to_ordinals( $settings['saved_views'] ?? null, $ordinal, true ),
				),
			),
			false
		);
	}

	/**
	 * A table's stored named queries (`filter_presets` or `saved_views`),
	 * column KEYS turned into this template's ORDINALS. An entry naming a
	 * column the table does not have is left out whole -- it is already a
	 * broken query there (`SavedViews::broken_views()`), and a template must
	 * not carry a query that means something different from the one saved.
	 *
	 * @param mixed              $raw     The stored list.
	 * @param array<string,int>  $ordinal Column key => template ordinal.
	 * @return list<array<string,mixed>>
	 */
	private static function queries_to_ordinals( $raw, array $ordinal, bool $views ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$to = static function ( $key ) use ( $ordinal ): ?int {
			return is_string( $key ) && isset( $ordinal[ $key ] ) ? $ordinal[ $key ] : null;
		};

		$out = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$whole      = true;
			$conditions = array();
			foreach ( is_array( $entry['conditions'] ?? null ) ? $entry['conditions'] : array() as $condition ) {
				$column = is_array( $condition ) ? $to( $condition['column'] ?? null ) : null;
				if ( null === $column ) {
					$whole = false;
					break;
				}
				$condition['column'] = $column;
				$conditions[]        = $condition;
			}
			$query = array(
				'name'       => $entry['name'] ?? '',
				'combine'    => $entry['combine'] ?? '',
				'conditions' => $conditions,
			);
			if ( $views ) {
				$sorts = array();
				foreach ( is_array( $entry['sorts'] ?? null ) ? $entry['sorts'] : array() as $sort ) {
					$column = is_array( $sort ) ? $to( $sort['column'] ?? null ) : null;
					if ( null === $column ) {
						$whole = false;
						break;
					}
					$sort['column'] = $column;
					$sorts[]        = $sort;
				}
				$columns = array();
				foreach ( is_array( $entry['columns'] ?? null ) ? $entry['columns'] : array() as $key ) {
					$column = $to( $key );
					if ( null === $column ) {
						$whole = false;
						break;
					}
					$columns[] = $column;
				}
				$query['sorts']   = $sorts;
				$query['columns'] = $columns;
			}
			if ( $whole ) {
				$out[] = $query;
			}
		}

		return $out;
	}

	public function id(): int {
		return $this->id;
	}

	public function with_id( int $id ): self {
		return new self( max( 0, $id ), $this->name, $this->created_at, $this->columns, $this->settings );
	}

	public function name(): string {
		return $this->name;
	}

	/**
	 * The same template under another name, or NULL when $name cleans to
	 * nothing. The name goes through the same `from_array()` read as every
	 * other field, so a rename can store nothing a save could not.
	 *
	 * @since 3.18.0
	 */
	public function with_name( string $name ): ?self {
		$raw         = $this->to_array();
		$raw['name'] = $name;

		return self::from_array( $raw, false );
	}

	/**
	 * The same template stamped with $created_at (an import is "created" on
	 * the receiving site when it lands there). A malformed stamp reads as ''.
	 *
	 * @since 3.18.0
	 */
	public function with_created_at( string $created_at ): self {
		$raw               = $this->to_array();
		$raw['created_at'] = $created_at;

		return self::from_array( $raw, false ) ?? $this;
	}

	public function created_at(): string {
		return $this->created_at;
	}

	/** @return list<array<string,mixed>> */
	public function columns(): array {
		return $this->columns;
	}

	public function column_count(): int {
		return count( $this->columns );
	}

	/** @return array<string,mixed> */
	public function settings(): array {
		return $this->settings;
	}

	/**
	 * A template column's type, as the mapper's compatibility gate reads it.
	 */
	public function column_type( int $ordinal ): string {
		$type = $this->columns[ $ordinal ]['type'] ?? ColumnType::TEXT;

		return is_string( $type ) ? $type : ColumnType::TEXT;
	}

	public function column_label( int $ordinal ): string {
		$label = $this->columns[ $ordinal ]['label'] ?? '';

		return is_string( $label ) ? $label : '';
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'id'         => $this->id,
			'name'       => $this->name,
			'created_at' => $this->created_at,
			'columns'    => $this->columns,
			'settings'   => $this->settings,
		);
	}

	public function encoded_size(): int {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- this class is pure PHP by design (see the class docblock); it is unit-tested with no WordPress loaded, so wp_json_encode() is unavailable and would fatal.
		$encoded = json_encode( $this->to_array() );

		return is_string( $encoded ) ? strlen( $encoded ) : PHP_INT_MAX;
	}

	/**
	 * The virtual column set the template-local ordinals live in: keys `o0`,
	 * `o1`... in template order. Handing it to `Structure`'s sanitizers is how
	 * groups, subtitles and the merge column are validated here WITHOUT a
	 * second copy of their grammar.
	 */
	public function virtual_columns(): ColumnSet {
		return self::virtual_set( count( $this->columns ) );
	}

	public static function ordinal_key( int $ordinal ): string {
		return 'o' . $ordinal;
	}

	private static function virtual_set( int $count ): ColumnSet {
		$defs = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$defs[] = new ColumnDef( self::ordinal_key( $i ), 'o' . $i );
		}

		return new ColumnSet( $defs );
	}

	/**
	 * One captured column, rebuilt through `ColumnDef` -- which is what gives
	 * a template column the SAME type scoping and enum validation a table
	 * column has (a format option the type cannot express is dropped; a rule
	 * whose operator the type does not offer is dropped) -- and then stripped
	 * of the two things that are identity or per-cell data: the key and the
	 * hand-painted cell styles.
	 *
	 * Width is stricter than the editor's own field. It ends up in a `<col
	 * style>` on the front end, and a template is a re-applied, persisted
	 * value, so only a plain length survives (`120`, `12.5em`, `30%`); anything
	 * else is stored as "auto" rather than carried into markup.
	 *
	 * @param array<mixed> $raw
	 * @return array<string,mixed>
	 */
	private static function normalize_column( array $raw ): array {
		$width    = isset( $raw['width'] ) && is_string( $raw['width'] ) ? trim( $raw['width'] ) : '';
		$currency = isset( $raw['currency'] ) && is_string( $raw['currency'] ) && 1 === preg_match( '/^[A-Za-z]{3}$/D', $raw['currency'] ) ? $raw['currency'] : 'USD';

		$def = ColumnDef::from_array(
			array(
				'key'        => 'tpl',
				'label'      => self::clean_text( $raw['label'] ?? '', self::MAX_LABEL_CHARS ),
				'type'       => isset( $raw['type'] ) && is_string( $raw['type'] ) ? $raw['type'] : ColumnType::TEXT,
				'currency'   => $currency,
				'visible'    => ! isset( $raw['visible'] ) || (bool) $raw['visible'],
				'sortable'   => ! isset( $raw['sortable'] ) || (bool) $raw['sortable'],
				'filterable' => ! isset( $raw['filterable'] ) || (bool) $raw['filterable'],
				'filter'     => isset( $raw['filter'] ) && is_string( $raw['filter'] ) ? $raw['filter'] : 'auto',
				'priority'   => isset( $raw['priority'] ) && is_numeric( $raw['priority'] ) ? (int) $raw['priority'] : 1,
				'width'      => ColumnDef::sanitize_width( $width ),
				'format'     => isset( $raw['format'] ) && is_array( $raw['format'] ) ? $raw['format'] : array(),
				'rules'      => isset( $raw['rules'] ) && is_array( $raw['rules'] ) ? $raw['rules'] : array(),
			)
		);

		$out = $def->to_array();
		unset( $out['key'], $out['styles'] );

		return $out;
	}

	/**
	 * @param array<mixed> $raw
	 * @return array<string,mixed>
	 */
	private static function normalize_settings( array $raw, int $column_count ): array {
		$preset     = isset( $raw['preset'] ) && is_string( $raw['preset'] ) && in_array( $raw['preset'], self::PRESETS, true ) ? $raw['preset'] : 'clean';
		$responsive = isset( $raw['responsive'] ) && is_string( $raw['responsive'] ) && in_array( $raw['responsive'], self::RESPONSIVE, true ) ? $raw['responsive'] : 'priority';
		$accent     = isset( $raw['accent'] ) && is_string( $raw['accent'] ) && 1 === preg_match( '/^#(?:[0-9a-fA-F]{3}){1,2}$/D', $raw['accent'] ) ? $raw['accent'] : '';
		$page_size  = isset( $raw['page_size'] ) && is_numeric( $raw['page_size'] ) ? max( 0, min( self::MAX_PAGE_SIZE, (int) $raw['page_size'] ) ) : 25;
		$exports    = is_array( $raw['exports'] ?? null ) ? $raw['exports'] : array();

		// The structure block, validated in the template's own ordinal space
		// by Structure's OWN sanitizers (see virtual_columns()).
		$virtual = self::virtual_set( $column_count );

		$groups = array();
		if ( is_array( $raw['column_groups'] ?? null ) ) {
			foreach ( $raw['column_groups'] as $group ) {
				if ( ! is_array( $group ) || ! is_array( $group['columns'] ?? null ) ) {
					continue;
				}
				$members = array();
				foreach ( $group['columns'] as $ordinal ) {
					if ( is_int( $ordinal ) && $ordinal >= 0 && $ordinal < $column_count ) {
						$members[ self::ordinal_key( $ordinal ) ] = '1';
					}
				}
				$groups[] = array(
					'label'   => $group['label'] ?? '',
					'columns' => $members,
				);
			}
		}
		$kept_groups = array();
		foreach ( Structure::sanitize_groups( $groups, $virtual ) as $group ) {
			$kept_groups[] = array(
				'label'   => $group['label'],
				'columns' => array_map(
					static function ( string $key ): int {
						return self::key_ordinal( $key );
					},
					$group['columns']
				),
			);
		}

		$sub = array();
		if ( is_array( $raw['subheader'] ?? null ) ) {
			foreach ( $raw['subheader'] as $ordinal => $text ) {
				if ( is_numeric( $ordinal ) ) {
					$sub[ self::ordinal_key( (int) $ordinal ) ] = $text;
				}
			}
		}
		$kept_sub = array();
		foreach ( Structure::sanitize_subheader( $sub, $virtual ) as $key => $text ) {
			$kept_sub[ self::key_ordinal( $key ) ] = $text;
		}

		$merge = isset( $raw['merge_rows'] ) && is_int( $raw['merge_rows'] ) ? Structure::sanitize_merge( self::ordinal_key( $raw['merge_rows'] ), $virtual ) : '';
		$group = isset( $raw['group_by'] ) && is_int( $raw['group_by'] ) && $raw['group_by'] >= 0 && $raw['group_by'] < $column_count ? $raw['group_by'] : null;
		$order = isset( $raw['date_order'] ) && is_string( $raw['date_order'] ) && in_array( $raw['date_order'], self::DATE_ORDERS, true ) ? $raw['date_order'] : '';

		return array(
			'preset'              => $preset,
			'accent'              => $accent,
			'page_size'           => $page_size,
			'responsive'          => $responsive,
			'global_search'       => ! isset( $raw['global_search'] ) || (bool) $raw['global_search'],
			'fuzzy_search'        => ! empty( $raw['fuzzy_search'] ),
			'filter_builder'      => ! empty( $raw['filter_builder'] ),
			'exports'             => array(
				'csv'   => ! empty( $exports['csv'] ),
				'copy'  => ! empty( $exports['copy'] ),
				'print' => ! empty( $exports['print'] ),
			),
			'footer'              => Structure::sanitize_footer( is_array( $raw['footer'] ?? null ) ? $raw['footer'] : array() ),
			'subheader'           => $kept_sub,
			'column_groups'       => $kept_groups,
			'merge_rows'          => '' === $merge ? null : self::key_ordinal( $merge ),
			'group_by'            => $group,
			'page_length_choices' => PageLength::enabled( $raw['page_length_choices'] ?? null ),
			'page_length_sizes'   => PageLength::sizes( $raw['page_length_sizes'] ?? null ),
			'fixed_layout'        => FixedLayout::from_array( $raw['fixed_layout'] ?? null )->to_array(),
			'date_order'          => $order,
			'retype_columns'      => isset( $raw['retype_columns'] ) && true === $raw['retype_columns'],
			'filter_presets'      => self::normalize_queries( $raw['filter_presets'] ?? null, $column_count, false ),
			'saved_views'         => self::normalize_queries( $raw['saved_views'] ?? null, $column_count, true ),
		);
	}

	/**
	 * The named-query lists in the template's ordinal space, typed and
	 * bounded leaf by leaf. This is SHAPE validation only -- whether an
	 * operator suits a column's type, and the grammar's verdict on the whole
	 * set, depend on the TARGET table, so they are decided at apply time by
	 * the same `FilterGrammar` / `SavedViews` sanitizers the editor's save
	 * runs (`Data\TemplateApplier`).
	 *
	 * Each entry is ATOMIC: one malformed condition, sort or column drops the
	 * whole entry, because a view missing one of its conditions is a
	 * different query under the same name. Names are cleaned, bounded and
	 * unique (case-folded, first wins); an entry must DO something (filter,
	 * sort or narrow), the saved-views rule.
	 *
	 * @param mixed $raw
	 * @return list<array<string,mixed>>
	 */
	private static function normalize_queries( $raw, int $column_count, bool $views ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$in_range = static function ( $ordinal ) use ( $column_count ): bool {
			return is_int( $ordinal ) && $ordinal >= 0 && $ordinal < $column_count;
		};

		$out  = array();
		$seen = array();
		foreach ( $raw as $entry ) {
			if ( count( $out ) >= ( $views ? self::MAX_VIEWS : self::MAX_PRESETS ) || ! is_array( $entry ) ) {
				continue;
			}
			$name = self::clean_text( $entry['name'] ?? '', self::MAX_QUERY_NAME + 1 );
			$fold = mb_strtolower( $name );
			if ( '' === $name || mb_strlen( $name ) > self::MAX_QUERY_NAME || isset( $seen[ $fold ] ) ) {
				continue;
			}

			$whole      = true;
			$conditions = array();
			$rows       = is_array( $entry['conditions'] ?? null ) ? array_values( $entry['conditions'] ) : array();
			if ( count( $rows ) > self::MAX_CONDITIONS ) {
				continue;
			}
			foreach ( $rows as $row ) {
				$op    = is_array( $row ) && is_string( $row['op'] ?? null ) ? $row['op'] : '';
				$value = is_array( $row ) ? self::clean_text( $row['value'] ?? '', self::MAX_VALUE + 1 ) : '';
				if ( ! is_array( $row ) || ! $in_range( $row['column'] ?? null ) || 1 !== preg_match( '/^[A-Za-z]{1,24}$/D', $op ) || '' === $value || mb_strlen( $value ) > self::MAX_VALUE ) {
					$whole = false;
					break;
				}
				$conditions[] = array(
					'column' => $row['column'],
					'op'     => $op,
					'value'  => $value,
				);
			}

			$query = array(
				'name'       => $name,
				'combine'    => 'any' === ( $entry['combine'] ?? null ) ? 'any' : 'all',
				'conditions' => $conditions,
			);

			if ( $views ) {
				$sorts = array();
				$used  = array();
				$list  = is_array( $entry['sorts'] ?? null ) ? array_values( $entry['sorts'] ) : array();
				foreach ( $list as $sort ) {
					if ( count( $sorts ) >= self::MAX_SORTS || ! is_array( $sort ) || ! $in_range( $sort['column'] ?? null ) || isset( $used[ $sort['column'] ] ) ) {
						$whole = false;
						break;
					}
					$used[ $sort['column'] ] = true;
					$sorts[]                 = array(
						'column'    => $sort['column'],
						'direction' => 'desc' === ( $sort['direction'] ?? null ) ? 'desc' : 'asc',
					);
				}
				$columns = array();
				foreach ( is_array( $entry['columns'] ?? null ) ? array_values( $entry['columns'] ) : array() as $ordinal ) {
					if ( ! $in_range( $ordinal ) || in_array( $ordinal, $columns, true ) ) {
						$whole = false;
						break;
					}
					$columns[] = $ordinal;
				}
				$query['sorts']   = $sorts;
				$query['columns'] = $columns;
				if ( array() === $conditions && array() === $sorts && array() === $columns ) {
					$whole = false;
				}
			} elseif ( array() === $conditions ) {
				// A filter preset with no condition filters nothing.
				$whole = false;
			}

			if ( $whole ) {
				$seen[ $fold ] = true;
				$out[]         = $query;
			}
		}

		return $out;
	}

	private static function key_ordinal( string $key ): int {
		return (int) substr( $key, 1 );
	}

	/**
	 * Plain-PHP text cleaning: tags stripped, whitespace runs collapsed to one
	 * space, trimmed, hard-bounded. The render seam escapes again, so this is
	 * hygiene, not the security boundary (`Structure::text()`'s stance).
	 *
	 * @param mixed $raw
	 */
	private static function clean_text( $raw, int $max_chars ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- this class is pure PHP by design (see the class docblock): unit-tested with no WordPress loaded, so wp_strip_all_tags() would fatal. The render seam escapes again.
		$clean = strip_tags( $raw );
		$clean = preg_replace( '/[\r\n\t ]+/', ' ', $clean );
		$clean = is_string( $clean ) ? trim( $clean ) : '';

		return mb_substr( $clean, 0, $max_chars );
	}
}
