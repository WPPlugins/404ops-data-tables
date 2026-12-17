<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view of TablePress's own storage.
 *
 * Deliberately calls no TablePress class -- not `TablePress::load_model()`,
 * not `TablePress_Table_Model`, nothing under their `classes/`/`models/`. Only
 * `get_option()`, `get_post()`, and `get_post_meta()`: core WordPress reads
 * that work identically whether the TablePress plugin is currently active,
 * deactivated with its data left behind, or (because TablePress's own CPT
 * registration only happens while it is loaded) not even registered as a
 * post type on this request. That is what makes this class safe to run while
 * TablePress is active and side by side with it, and what makes the
 * read-only guarantee simple to state: every method here is a plain SELECT
 * by another name, and NOTHING in this file ever calls an add_/update_/
 * delete_*() WordPress function.
 *
 * Mirrors TablePress's own storage exactly (reverse-engineered from
 * `models/model-table.php` and `models/model-post.php` in their source, not
 * guessed):
 *
 * - `tablepress_tables` option: `{last_id:int, table_post:{table_id(string
 *   key): post_id(int)}}`.
 * - Each table is a `tablepress_table` post: `post_title` is the name,
 *   `post_excerpt` is the description, `post_content` is
 *   `json_encode()`d 2-D array of cell strings (rows, then columns; every
 *   cell always a string -- see `sanitize_data()` below).
 * - Post meta `_tablepress_table_options` is a JSON object; the fixed key
 *   set comes from `TablePress_Table_Model::get_table_template()`.
 * - Post meta `_tablepress_table_visibility` is `{rows:int[], columns:int[]}`,
 *   parallel arrays of `0`/`1` the same length as `data`'s row/column counts.
 *
 * @since 0.1.0
 */
final class TablePressSource {

	public const OPTION          = 'tablepress_tables';
	public const POST_TYPE       = 'tablepress_table';
	public const META_OPTIONS    = '_tablepress_table_options';
	public const META_VISIBILITY = '_tablepress_table_visibility';

	/**
	 * Bounds how many tables a single `list_tables()` call will read, matching
	 * this codebase's own "no unbounded query" discipline (see
	 * `Data\TableRepository::MAX_LIMIT`). A site with more TablePress tables
	 * than this is a real edge case, not the common one, and `list_tables()`
	 * reports the truncation rather than silently dropping it.
	 */
	public const MAX_TABLES = 500;

	/**
	 * Whether TablePress has left ANY data behind on this site -- active,
	 * deactivated with data intact, or never truly removed. Reads a single
	 * option; performs no other query.
	 */
	public function is_available(): bool {
		return array() !== $this->table_post_map();
	}

	/**
	 * NOTE for every caller: for a purely numeric table id (the common case
	 * -- TablePress mints "1", "2", "3", ...), PHP silently stores the key
	 * below as a real int, not the string this method casts it to -- that
	 * coercion is applied by the engine itself to ANY array key that is a
	 * canonical decimal integer string, and cannot be defeated by casting
	 * before the assignment. It does NOT break a keyed lookup
	 * (`$map[$id]`/`isset($map[$id])`): PHP applies the identical coercion on
	 * READ, so a string `'3'` and an int `3` address the same slot either
	 * way -- `load()` relies on exactly that. It DOES mean `array_keys()`
	 * over this map hands back a mix of int and string depending on each id's
	 * shape, which is why `table_ids()` re-stringifies every element itself
	 * rather than trusting these keys to already be strings; see that
	 * method's own comment.
	 *
	 * @return array<string,int> table id (string) => post id
	 */
	public function table_post_map(): array {
		$option = get_option( self::OPTION );

		if ( ! is_array( $option ) || ! isset( $option['table_post'] ) || ! is_array( $option['table_post'] ) ) {
			return array();
		}

		$map = array();
		foreach ( $option['table_post'] as $table_id => $post_id ) {
			$map[ (string) $table_id ] = (int) $post_id;
		}

		return $map;
	}

	/**
	 * Every TablePress table id known to this site, in the order TablePress
	 * itself stores them (its own `uksort( ..., 'strnatcasecmp' )` on write --
	 * see `model-table.php::_update_post_id()`), truncated at
	 * `MAX_TABLES`.
	 *
	 * @return array{ids: string[], truncated: bool}
	 */
	public function table_ids(): array {
		// array_map( 'strval', ... ) over the VALUES, deliberately, not a
		// (string) cast on the keys of table_post_map() itself: PHP silently
		// coerces any array key that is a canonical decimal integer string
		// (TablePress table ids very often are -- "3", "12", ...) to a real
		// int key, REGARDLESS of how that key was written or cast. That
		// coercion happens on write, so array_keys() below hands back ints
		// for every purely-numeric table id no matter what
		// table_post_map() assigned. Casting each element to a string HERE,
		// as a plain list value rather than an array key, is what actually
		// keeps this method's own string[] contract.
		$ids = array_map( 'strval', array_keys( $this->table_post_map() ) );

		return array(
			'ids'       => array_slice( $ids, 0, self::MAX_TABLES ),
			'truncated' => count( $ids ) > self::MAX_TABLES,
		);
	}

	/**
	 * A cheap summary -- name, description, and row/column counts -- for
	 * every table, for the preview screen. Loads each post (and so decodes
	 * its full JSON body once) because TablePress does not store row/column
	 * counts separately from the data itself; there is no cheaper read.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function list_tables(): array {
		$out = array();

		foreach ( $this->table_ids()['ids'] as $table_id ) {
			$loaded = $this->load( $table_id );

			if ( null === $loaded ) {
				continue;
			}

			$out[] = $loaded;
		}

		return $out;
	}

	/**
	 * Loads one table's complete snapshot: name, description, cell data,
	 * options, and visibility. Returns null only when the table id is not in
	 * the `table_post` map or its post cannot be loaded at all -- a JSON
	 * decode failure is NOT one of those cases; it is reported via
	 * `is_corrupted` instead, matching how TablePress's own
	 * `_post_to_table()` treats the identical failure, so a corrupted table
	 * shows up in the preview as corrupted rather than silently vanishing
	 * from the list.
	 *
	 * @return array{
	 *     id: string,
	 *     post_id: int,
	 *     name: string,
	 *     description: string,
	 *     data: array<int,array<int,string>>,
	 *     rows: int,
	 *     columns: int,
	 *     options: array<string,mixed>,
	 *     visibility: array{rows: array<int,int>, columns: array<int,int>},
	 *     is_corrupted: bool
	 * }|null
	 */
	public function load( string $table_id ): ?array {
		$post_id = $this->table_post_map()[ $table_id ] ?? 0;

		if ( 0 === $post_id ) {
			return null;
		}

		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		$decoded      = json_decode( (string) $post->post_content, true );
		$is_corrupted = ! is_array( $decoded ) || array() === $decoded;
		$data         = $is_corrupted ? array( array( '' ) ) : self::sanitize_data( $decoded );

		$options = json_decode( (string) get_post_meta( $post_id, self::META_OPTIONS, true ), true );
		$options = is_array( $options ) ? $options : array();

		$visibility = json_decode( (string) get_post_meta( $post_id, self::META_VISIBILITY, true ), true );
		$visibility = array(
			'rows'    => self::int_list( is_array( $visibility ) ? ( $visibility['rows'] ?? array() ) : array() ),
			'columns' => self::int_list( is_array( $visibility ) ? ( $visibility['columns'] ?? array() ) : array() ),
		);

		return array(
			'id'           => $table_id,
			'post_id'      => $post_id,
			'name'         => (string) $post->post_title,
			'description'  => (string) $post->post_excerpt,
			'data'         => $data,
			'rows'         => count( $data ),
			'columns'      => array() !== $data ? count( $data[0] ) : 0,
			'options'      => $options,
			'visibility'   => $visibility,
			'is_corrupted' => $is_corrupted,
		);
	}

	/**
	 * `json_decode( ..., true )` gives every cell whatever PHP type the JSON
	 * literal implied (a bare `12` decodes to an int, `true` to a bool);
	 * TablePress's own writer always stores strings (`prepare_table()`'s
	 * `array_walk_recursive()` casts every cell to string before it is ever
	 * saved), so this only ever has real work to do against a table saved by
	 * something other than TablePress's own UI -- a hand-edited row, a
	 * direct DB import -- but this class promises string[][] regardless of
	 * how the source got that way.
	 *
	 * @param mixed $decoded
	 * @return array<int,array<int,string>>
	 */
	private static function sanitize_data( $decoded ): array {
		$rows = array();

		foreach ( (array) $decoded as $row ) {
			$cells = array();
			foreach ( (array) $row as $cell ) {
				$cells[] = is_scalar( $cell ) ? (string) $cell : '';
			}
			$rows[] = $cells;
		}

		return array() !== $rows ? $rows : array( array( '' ) );
	}

	/**
	 * @param mixed $value
	 * @return array<int,int>
	 */
	private static function int_list( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		return array_map( 'intval', array_values( $value ) );
	}
}
