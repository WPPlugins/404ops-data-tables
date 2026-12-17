<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\FormEntries;

defined( 'ABSPATH' ) || exit;

/**
 * The form-entries source registry -- THE extension seam of dt#22 (P11).
 *
 * `Registry::core()` seeds the adapters this plugin ships (the built-in
 * entries store always; the Gravity Forms adapter only while
 * `class_exists( 'GFAPI' )`; the Formidable and Forminator adapters only
 * while the model classes they call are loaded -- seeding behind the class
 * check is what keeps an install free of dead sections, and it happens at
 * SEED time so the check runs on every request, not once at install) and
 * then hands the list to the one filter third parties plug into:
 *
 *     add_action( 'plugins_loaded', function () {
 *         add_filter( 'ops404_dt_form_entry_sources', function ( $sources ) {
 *             $sources[] = new My_Estate_Sibling_Adapter(); // FormEntriesAdapter
 *             return $sources;
 *         } );
 *     } );
 *
 * The filter fires on EVERY `core()` call -- it is not cached, so a source
 * plugin that boots after this one still gets its adapter in:
 * plugins_loaded ordering between siblings is not guaranteed, and a cached
 * registry would silently drop whichever sibling boots last.
 *
 * SEAM CONTRACT (what this class promises every producer and consumer):
 *
 * - Anything on the incoming list that is not a `FormEntriesAdapter`
 *   instance, or whose `id()` is empty, is DROPPED, not fataled: one broken
 *   third-party adapter must not take the import screen down.
 * - A DUPLICATE `id()` keeps the FIRST registration and drops the later
 *   ones: first-come is the built-in/GF seeding, so a third party cannot
 *   silently hijack the identity of a shipped source -- and a table's
 *   `source_ref` always resolves to the adapter that minted it.
 * - The sanitized list is what `all()` returns; the raw filter value is
 *   never trusted further. A filter returning a non-array falls back to the
 *   unfiltered seeding rather than poisoning the request.
 *
 * @since 2.8.0
 */
final class Registry {

	/**
	 * The filter adapters register through. Frozen name: estate siblings and
	 * third-party glue snippets already target it.
	 */
	public const FILTER = 'ops404_dt_form_entry_sources';

	/** @var array<int,FormEntriesAdapter> */
	private array $adapters;

	/**
	 * @param array<int,mixed> $adapters Raw candidate list -- sanitized, never
	 *   trusted (see the class docblock's seam contract).
	 */
	public function __construct( array $adapters ) {
		$this->adapters = self::sanitize( $adapters );
	}

	/**
	 * The registry this plugin ships, after the filter seam has had its say.
	 */
	public static function core(): self {
		$adapters = array( new BuiltinFormEntriesSource() );

		// class_exists is the whole GF conditional: without Gravity Forms'
		// loaded API class the adapter has nothing to call, so it is never
		// seeded -- and with it, `GravityFormsSource`'s own methods re-probe
		// the same fact before every GFAPI call, because a plugin can be
		// deactivated mid-request-sequence (import screen open in one tab,
		// deactivate in another) and PHPStan's guarantee ends at the check.
		if ( class_exists( 'GFAPI' ) ) {
			$adapters[] = new GravityFormsSource();
		}

		// Formidable's probe is a set of model classes rather than one
		// facade (it has no GFAPI), so the condition lives on the source
		// itself: `is_present()` answers "every class this adapter calls is
		// loaded right now" -- the same on-every-request discipline, and the
		// source's methods re-probe it before each read.
		if ( FormidableFormsSource::is_present() ) {
			$adapters[] = new FormidableFormsSource();
		}

		// Forminator has a facade, but its entry read is not on it -- the
		// probe is the pair of classes the adapter calls through, and the
		// same re-probe-per-read discipline applies (see the source).
		if ( ForminatorFormsSource::is_present() ) {
			$adapters[] = new ForminatorFormsSource();
		}

		// IvyForms reads through its repository layer (no facade, and the
		// repositories construct cheap from table-name strings), so the
		// probe is the class set the adapter calls -- same discipline.
		if ( IvyFormsSource::is_present() ) {
			$adapters[] = new IvyFormsSource();
		}

		/**
		 * Registers additional form-entries sources (and, deliberately,
		 * allows removing a shipped one by filtering it out).
		 *
		 * @param array<int,mixed> $adapters Shipped adapters: the built-in
		 *   entries store first, then any source whose plugin class is
		 *   currently loaded. Append `FormEntriesAdapter` implementations;
		 *   non-conforming entries and duplicate ids are dropped by the
		 *   registry (first registration wins).
		 */
		/**
		 * @var mixed $filtered A filter's return value is whatever its
		 * callbacks made of it -- the type system cannot vouch for it, and
		 * the fallback below exists precisely because one broken callback
		 * must degrade to the shipped seeding, not poison the request.
		 */
		if ( 'yes' === get_option( \Ops404DataTables\Database\Schema::LEGACY_NAMES ) && has_filter( 'csv_tables_form_entry_sources' ) ) {
			$legacy = apply_filters_deprecated( 'csv_tables_form_entry_sources', array( $adapters ), '3.30.10', self::FILTER );
			if ( is_array( $legacy ) ) {
				$adapters = $legacy;
			}
		}
		$filtered = apply_filters( self::FILTER, $adapters ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::FILTER is the literal, properly-prefixed constant 'ops404_dt_form_entry_sources' declared above; phpcs cannot resolve a class-constant hook name statically.

		return new self( is_array( $filtered ) ? $filtered : $adapters );
	}

	/**
	 * @return array<int,FormEntriesAdapter>
	 */
	public function all(): array {
		return $this->adapters;
	}

	public function find( string $id ): ?FormEntriesAdapter {
		foreach ( $this->adapters as $adapter ) {
			if ( $adapter->id() === $id ) {
				return $adapter;
			}
		}

		return null;
	}

	/**
	 * @param array<int,mixed> $adapters
	 * @return array<int,FormEntriesAdapter>
	 */
	private static function sanitize( array $adapters ): array {
		$out     = array();
		$claimed = array();

		foreach ( $adapters as $adapter ) {
			if ( ! $adapter instanceof FormEntriesAdapter ) {
				continue;
			}

			$id = $adapter->id();

			if ( '' === $id || isset( $claimed[ $id ] ) ) {
				continue;
			}

			$claimed[ $id ] = true;
			$out[]          = $adapter;
		}

		return $out;
	}
}
