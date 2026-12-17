<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * The set of saved templates, as ONE value: `{version, next_id, items[]}`,
 * stored by `Data\TemplateRepository` in a single non-autoloaded option.
 *
 * Every operation here is a pure function returning the NEXT catalog (or a
 * named refusal), so the rules -- the count bound, the size bound, the
 * monotonic ids -- are provable without a WordPress request, and the
 * repository is reduced to "read the option, hand it here, write what came
 * back".
 *
 * THE BOUNDS ARE REFUSALS, NEVER TRUNCATIONS. A save that would pass
 * MAX_TEMPLATES or MAX_BYTES is answered `limit` / `too_large` and stores
 * nothing: an admin is never told a template was saved when it was not.
 * (`HiddenRows::with_hidden()` takes the same stance for the same reason.)
 *
 * IDS ARE MONOTONIC. `next_id` only ever grows, and `from_option()` repairs it
 * upward past the highest stored id, so a deleted template's id is never
 * handed to a later one. That is what makes the ID-scoped nonces meaningful: a
 * confirm-delete or apply link minted for template 3 cannot be replayed
 * against a NEW template that happened to inherit the number.
 *
 * A CORRUPT OPTION DEGRADES TO THE EMPTY LIST. Anything that is not an array,
 * an unrecognised version, an entry `Template::from_array()` refuses, a
 * duplicate id, everything past MAX_TEMPLATES -- all dropped on read, so a
 * damaged row can cost an admin their templates but can never reach the editor
 * as a fatal or as an unvalidated value. Named consequence: there is no
 * migration path in slice 1, so a `version` this build does not know is read
 * as EMPTY (and the next save would replace it); the day version 2 exists,
 * this is where its reader goes.
 *
 * Pure PHP, no WordPress dependency.
 *
 * @since 3.14.0
 */
final class TemplateCatalog {

	public const VERSION       = 1;
	public const MAX_TEMPLATES = 25;
	/** The whole catalog's encoded size, in bytes. */
	public const MAX_BYTES = 524288;

	private int $next_id;
	/** @var list<Template> */
	private array $items;

	/**
	 * @param list<Template> $items
	 */
	private function __construct( int $next_id, array $items ) {
		$this->next_id = $next_id;
		$this->items   = $items;
	}

	public static function blank(): self {
		return new self( 1, array() );
	}

	/**
	 * The normalized read of whatever the option holds.
	 *
	 * @param mixed $raw The stored option value.
	 */
	public static function from_option( $raw ): self {
		if ( ! is_array( $raw ) ) {
			return self::blank();
		}

		if ( isset( $raw['version'] ) && ( ! is_int( $raw['version'] ) || self::VERSION !== $raw['version'] ) ) {
			return self::blank();
		}

		$items = array();
		$seen  = array();
		$top   = 0;

		if ( is_array( $raw['items'] ?? null ) ) {
			foreach ( $raw['items'] as $entry ) {
				if ( count( $items ) >= self::MAX_TEMPLATES ) {
					break;
				}
				$template = Template::from_array( $entry );
				if ( null === $template || isset( $seen[ $template->id() ] ) ) {
					continue;
				}
				$seen[ $template->id() ] = true;
				$items[]                 = $template;
				$top                     = max( $top, $template->id() );
			}
		}

		$stored_next = isset( $raw['next_id'] ) && is_int( $raw['next_id'] ) ? $raw['next_id'] : 1;

		return new self( max( 1, $stored_next, $top + 1 ), $items );
	}

	/** @return list<Template> */
	public function items(): array {
		return $this->items;
	}

	public function count(): int {
		return count( $this->items );
	}

	public function next_id(): int {
		return $this->next_id;
	}

	public function find( int $id ): ?Template {
		foreach ( $this->items as $template ) {
			if ( $template->id() === $id ) {
				return $template;
			}
		}

		return null;
	}

	/**
	 * Captures a table into a new template and appends it.
	 *
	 * @param array<string,mixed> $settings The table's settings map.
	 * @return array{status:string,catalog:?self,id:int} status is one of `ok`,
	 *         `name_empty`, `limit`, `too_large`.
	 */
	public function with_captured( string $name, string $created_at, ColumnSet $columns, array $settings ): array {
		$refused = static function ( string $status ): array {
			return array(
				'status'  => $status,
				'catalog' => null,
				'id'      => 0,
			);
		};

		if ( count( $this->items ) >= self::MAX_TEMPLATES ) {
			return $refused( 'limit' );
		}

		// A name that cleans to nothing is the one refusal `capture()` cannot
		// tell apart from "too big", so it is checked on its own first.
		$named = Template::from_array(
			array(
				'name'    => $name,
				'columns' => array( array( 'label' => 'x' ) ),
			),
			false
		);
		if ( null === $named ) {
			return $refused( 'name_empty' );
		}

		$captured = Template::capture( $name, $created_at, $columns, $settings );
		if ( null === $captured ) {
			return $refused( 'too_large' );
		}

		$appended = $this->appended( $captured );
		if ( null === $appended ) {
			return $refused( 'too_large' );
		}

		return array(
			'status'  => 'ok',
			'catalog' => $appended,
			'id'      => $appended->next_id - 1,
		);
	}

	/**
	 * Adds an already-normalized template from OUTSIDE the catalog -- an
	 * imported file or a built-in starter (slice 2), both of which arrive
	 * through `TemplateDocument::parse()` -- under the same count and size
	 * bounds a save meets.
	 *
	 * A NAME ALREADY IN USE IS SUFFIXED, not refused: importing the same file
	 * twice, or a starter an admin already added, yields "Price list (2)"
	 * rather than a second entry nobody can tell apart in a select. The
	 * answer says when that happened (`renamed`), because the admin should
	 * not have to spot it in the list. (A save from the editor keeps slice
	 * 1's behaviour and does not suffix -- a named difference, see
	 * docs/table-templates.md.)
	 *
	 * @since 3.18.0
	 * @return array{status:string,catalog:?self,id:int,name:string,renamed:bool}
	 *         status is one of `ok`, `limit`, `too_large`.
	 */
	public function with_template( Template $template, string $created_at ): array {
		$refused = static function ( string $status ): array {
			return array(
				'status'  => $status,
				'catalog' => null,
				'id'      => 0,
				'name'    => '',
				'renamed' => false,
			);
		};

		if ( count( $this->items ) >= self::MAX_TEMPLATES ) {
			return $refused( 'limit' );
		}

		$name    = $this->unique_name( $template->name() );
		$renamed = $name !== $template->name() ? $template->with_name( $name ) : $template;
		if ( null === $renamed ) {
			return $refused( 'too_large' );
		}

		$appended = $this->appended( $renamed->with_created_at( $created_at ) );
		if ( null === $appended ) {
			return $refused( 'too_large' );
		}

		return array(
			'status'  => 'ok',
			'catalog' => $appended,
			'id'      => $appended->next_id - 1,
			'name'    => $name,
			'renamed' => $name !== $template->name(),
		);
	}

	/**
	 * The catalog with template $id renamed. A name another template already
	 * uses (compared trimmed and case-folded, the mapper's own rule for
	 * labels) is REFUSED here, not suffixed: the admin typed this name on
	 * purpose, and quietly storing a different one would be the surprise.
	 *
	 * @since 3.18.0
	 * @return array{status:string,catalog:?self} status is one of `ok`,
	 *         `missing`, `name_empty`, `name_taken`, `too_large`.
	 */
	public function renamed( int $id, string $name ): array {
		$current = $this->find( $id );
		if ( null === $current ) {
			return array(
				'status'  => 'missing',
				'catalog' => null,
			);
		}

		$next = $current->with_name( $name );
		if ( null === $next ) {
			return array(
				'status'  => 'name_empty',
				'catalog' => null,
			);
		}

		if ( $this->name_in_use( $next->name(), $id ) ) {
			return array(
				'status'  => 'name_taken',
				'catalog' => null,
			);
		}

		$items = array();
		foreach ( $this->items as $template ) {
			$items[] = $template->id() === $id ? $next : $template;
		}
		$catalog = new self( $this->next_id, $items );

		return array(
			'status'  => $catalog->encoded_size() > self::MAX_BYTES ? 'too_large' : 'ok',
			'catalog' => $catalog->encoded_size() > self::MAX_BYTES ? null : $catalog,
		);
	}

	/**
	 * The catalog with template $next stored IN PLACE of the entry carrying
	 * its id (dt#29's in-place edit, `TemplateEdit`). The id and the
	 * creation stamp are the stored entry's, never the edit's; a name another
	 * template uses is refused (`name_taken`), the rename rule, because the
	 * admin typed it on purpose; the catalog's byte bound still holds.
	 *
	 * @since 3.28.0
	 * @return array{status:string,catalog:?self} status is one of `ok`,
	 *         `missing`, `name_taken`, `too_large`.
	 */
	public function replaced( Template $next ): array {
		$current = $this->find( $next->id() );
		if ( null === $current ) {
			return array(
				'status'  => 'missing',
				'catalog' => null,
			);
		}

		if ( $this->name_in_use( $next->name(), $current->id() ) ) {
			return array(
				'status'  => 'name_taken',
				'catalog' => null,
			);
		}

		$stored = $next->with_created_at( $current->created_at() )->with_id( $current->id() );
		$items  = array();
		foreach ( $this->items as $template ) {
			$items[] = $template->id() === $current->id() ? $stored : $template;
		}
		$catalog = new self( $this->next_id, $items );

		return array(
			'status'  => $catalog->encoded_size() > self::MAX_BYTES ? 'too_large' : 'ok',
			'catalog' => $catalog->encoded_size() > self::MAX_BYTES ? null : $catalog,
		);
	}

	/**
	 * $name, or "$name (2)", "$name (3)"... -- the first not in use. The base
	 * is shortened when the suffix would push it past the name bound, so the
	 * suffix is never the part that gets cut.
	 *
	 * @since 3.18.0
	 */
	public function unique_name( string $name ): string {
		if ( ! $this->name_in_use( $name, 0 ) ) {
			return $name;
		}

		for ( $n = 2; $n <= self::MAX_TEMPLATES + 1; $n++ ) {
			$suffix    = ' (' . $n . ')';
			$candidate = rtrim( mb_substr( $name, 0, Template::MAX_NAME_CHARS - mb_strlen( $suffix ) ) ) . $suffix;
			if ( ! $this->name_in_use( $candidate, 0 ) ) {
				return $candidate;
			}
		}

		// Unreachable: at most MAX_TEMPLATES names exist, so one of the
		// MAX_TEMPLATES candidates above is always free.
		return $name;
	}

	private function name_in_use( string $name, int $except_id ): bool {
		$want = self::fold( $name );
		foreach ( $this->items as $template ) {
			if ( $template->id() !== $except_id && self::fold( $template->name() ) === $want ) {
				return true;
			}
		}

		return false;
	}

	private static function fold( string $name ): string {
		return mb_strtolower( trim( $name ) );
	}

	/**
	 * The catalog with $template appended under the next id, or NULL when
	 * the whole catalog would pass MAX_BYTES.
	 */
	private function appended( Template $template ): ?self {
		$next = new self( $this->next_id + 1, array_merge( $this->items, array( $template->with_id( $this->next_id ) ) ) );

		return $next->encoded_size() > self::MAX_BYTES ? null : $next;
	}

	/**
	 * The catalog without template $id, or NULL when there is no such
	 * template. `next_id` is deliberately untouched: ids are never reused.
	 */
	public function without( int $id ): ?self {
		if ( null === $this->find( $id ) ) {
			return null;
		}

		return new self(
			$this->next_id,
			array_values(
				array_filter(
					$this->items,
					static function ( Template $template ) use ( $id ): bool {
						return $template->id() !== $id;
					}
				)
			)
		);
	}

	/**
	 * @return array{version:int,next_id:int,items:list<array<string,mixed>>}
	 */
	public function to_array(): array {
		return array(
			'version' => self::VERSION,
			'next_id' => $this->next_id,
			'items'   => array_map(
				static function ( Template $template ): array {
					return $template->to_array();
				},
				$this->items
			),
		);
	}

	public function encoded_size(): int {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- this class is pure PHP by design (see the class docblock); it is unit-tested with no WordPress loaded, so wp_json_encode() is unavailable and would fatal.
		$encoded = json_encode( $this->to_array() );

		return is_string( $encoded ) ? strlen( $encoded ) : PHP_INT_MAX;
	}
}
