<?php
/** @package Ops404\Ui */
namespace Ops404\DataTables\Vendor\Ops404\Ui;

defined( 'ABSPATH' ) || exit;

/**
 * The cross-copy contract: every name and rule the copies of this kit share
 * (docs/MENU-CONTRACT.md is normative; this class is its executable form and
 * tests/Unit/ContractGoldenTest.php pins it with golden fixtures).
 *
 * Decision of record: ui-kit #1 (owner, 2 October 2026) -- every 404ops
 * plugin bundles its OWN namespace-prefixed copy of this kit, and the copies
 * share the one 404ops admin menu through a small, versioned contract.
 *
 * Until prefixing, "one menu, one landing page" was free: every plugin's
 * `Menu::parent()` resolved to the SAME class (PHP's class table is global,
 * so the first-loaded copy won for the whole request), and its static
 * properties were the one registry. With a prefixed copy per plugin there
 * are N `Menu` classes, N registries and -- left alone -- N identical
 * top-level "404ops" entries, each landing page listing only its own
 * plugin. What the copies must therefore agree on is not code but WordPress
 * level state, and that state has to be spelled in names a prefixer never
 * rewrites: plain string literals (no backslash, so Strauss and php-scoper
 * leave them alone) holding only scalars and callables.
 *
 * Three request-scoped globals, all plain literals. They are deliberately NOT
 * prefixed with the consuming plugin's own prefix (that is what Plugin Check's
 * PrefixAllGlobals sniff asks of a plugin's globals): the whole point is that
 * every copy, in every plugin, reads and writes the SAME key, so the names
 * are part of the contract and each write below carries a `phpcs:ignore`
 * saying so.
 *
 *
 * - `PLUGINS_KEY` -- the registry, keyed by plugin slug. Each copy's
 *   `Menu::register_plugin()` writes one entry; the landing page renders the
 *   merged result.
 * - `COPIES_KEY` -- candidacy, keyed by each copy's own `Menu` class name
 *   (unique per copy because the namespace is). The copy that ranks first
 *   adds the ONE top-level menu and renders the landing page.
 * - `STYLES_KEY` -- which kit version's stylesheet is already on this
 *   request, so two copies at one version load it once (see `Ui`).
 *
 * Request-scoped on purpose, never persisted: which copies exist is a
 * property of which plugins are active in THIS request, so storing the
 * answer would only create a stale one to invalidate (a deactivated owner
 * would keep the menu). Same reasoning as ai-client's `ScreenOwnership`.
 *
 * Election: highest contract `schema`, then highest kit version, then lowest
 * class name -- a total order, so every copy computes the same winner
 * whatever order plugins loaded in. Entry merge for one slug written by two
 * copies uses the same order, for the same reason.
 *
 * Reading is total: a malformed claim or entry (another plugin scribbling on
 * the globals) is ignored, never trusted and never fatal.
 */
final class Contract {

	/**
	 * The contract version this copy implements. Bumped only for an additive
	 * change a reader must KNOW about to act correctly; see the doc, section
	 * "Evolving the contract". Never lowered, never reused.
	 */
	public const SCHEMA = 1;

	/** Registry global (plugin slug => entry). Part of the contract: never rename. */
	public const PLUGINS_KEY = 'ops404_ui_menu_plugins';

	/** Candidacy global (copy class name => claim). Part of the contract: never rename. */
	public const COPIES_KEY = 'ops404_ui_menu_copies';

	/** Stylesheet global (kit version => handle already enqueued). Part of the contract: never rename. */
	public const STYLES_KEY = 'ops404_ui_styles';

	/** The capability a registry entry gets when its writer names none. */
	public const DEFAULT_CAPABILITY = 'manage_options';

	/** The dashicon a registry entry gets when its writer names none. */
	public const DEFAULT_DASHICON = 'dashicons-admin-generic';

	/**
	 * Record a copy's candidacy. Idempotent per copy; a later claim for the
	 * same copy replaces the earlier one (same code, so nothing to lose).
	 */
	public static function claim( string $copy, int $schema, string $version ): void {
		if ( ! isset( $GLOBALS[ self::COPIES_KEY ] ) || ! is_array( $GLOBALS[ self::COPIES_KEY ] ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- the key is a contract constant, deliberately unprefixed so every copy agrees on it (see Contract's class docblock).
			$GLOBALS[ self::COPIES_KEY ] = array();
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- the key is a contract constant, deliberately unprefixed so every copy agrees on it (see Contract's class docblock).
		$GLOBALS[ self::COPIES_KEY ][ $copy ] = array(
			'schema'  => $schema,
			'version' => $version,
		);
	}

	/**
	 * The winning copy's class name, or null when no copy has claimed.
	 */
	public static function owner(): ?string {
		$winner = null;
		$best   = null;

		foreach ( self::claims() as $copy => $claim ) {
			if ( null === $best || self::outranks( $claim, $copy, $best, (string) $winner ) ) {
				$winner = $copy;
				$best   = $claim;
			}
		}

		return $winner;
	}

	/**
	 * Every well-formed claim this request. Unknown fields a newer copy
	 * added are carried, never dropped.
	 *
	 * @return array<string,array{schema:int,version:string}>
	 */
	public static function claims(): array {
		$raw = $GLOBALS[ self::COPIES_KEY ] ?? array();
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$claims = array();
		foreach ( $raw as $copy => $claim ) {
			if ( is_string( $copy ) && '' !== $copy && is_array( $claim )
				&& isset( $claim['schema'], $claim['version'] )
				&& is_int( $claim['schema'] ) && $claim['schema'] >= 1 && is_string( $claim['version'] ) ) {
				$claims[ $copy ] = $claim;
			}
		}

		return $claims;
	}

	/**
	 * Write this copy's entry for a plugin, unless a copy that outranks it
	 * already wrote that slug. A copy never replaces an entry of a higher
	 * `schema` (the schema is never lowered), and an entry it leaves alone
	 * keeps every field, including ones this copy does not know.
	 *
	 * @param string                   $copy         The writing copy's `Menu` class name.
	 * @param string                   $version      The writing copy's kit version.
	 * @param string                   $slug         The plugin slug (registry key).
	 * @param string|callable():string $label        Display name; a callable is resolved at render time only.
	 * @param string                   $submenu_slug The plugin's own `add_submenu_page()` menu slug.
	 * @param string|callable():string $description  One-line description; lazy like `$label`.
	 * @param string                   $dashicon     Dashicon class for the landing-page row.
	 * @param string                   $capability   Capability a user needs to see the row.
	 */
	public static function register( string $copy, string $version, string $slug, $label, string $submenu_slug, $description, string $dashicon, string $capability ): void {
		if ( ! isset( $GLOBALS[ self::PLUGINS_KEY ] ) || ! is_array( $GLOBALS[ self::PLUGINS_KEY ] ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- the key is a contract constant, deliberately unprefixed so every copy agrees on it (see Contract's class docblock).
			$GLOBALS[ self::PLUGINS_KEY ] = array();
		}

		$entry = array(
			'schema'       => self::SCHEMA,
			'label'        => $label,
			'submenu_slug' => $submenu_slug,
			'description'  => $description,
			'dashicon'     => '' !== $dashicon ? $dashicon : self::DEFAULT_DASHICON,
			'capability'   => '' !== $capability ? $capability : self::DEFAULT_CAPABILITY,
			'version'      => $version,
			'copy'         => $copy,
		);

		$existing = isset( $GLOBALS[ self::PLUGINS_KEY ][ $slug ] ) && is_array( $GLOBALS[ self::PLUGINS_KEY ][ $slug ] )
			? self::normalize( $GLOBALS[ self::PLUGINS_KEY ][ $slug ] )
			: null;

		// Same copy: the plugin re-registering itself, later call wins. A
		// different copy: only if it outranks what is there.
		if ( null !== $existing && $existing['copy'] !== $copy
			&& self::outranks( $existing, $existing['copy'], $entry, $copy ) ) {
			return;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- the key is a contract constant, deliberately unprefixed so every copy agrees on it (see Contract's class docblock).
		$GLOBALS[ self::PLUGINS_KEY ][ $slug ] = $entry;
	}

	/**
	 * The merged registry: every well-formed entry, normalised, sorted by
	 * slug. Unknown fields a newer copy wrote are kept.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function plugins(): array {
		$raw = $GLOBALS[ self::PLUGINS_KEY ] ?? array();
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$plugins = array();
		foreach ( $raw as $slug => $entry ) {
			if ( ! is_string( $slug ) || '' === $slug || ! is_array( $entry ) ) {
				continue;
			}

			$normal = self::normalize( $entry );
			if ( null !== $normal ) {
				$plugins[ $slug ] = $normal;
			}
		}

		ksort( $plugins );

		return $plugins;
	}

	/**
	 * A registry entry in canonical shape, or null when it cannot be used
	 * (no schema, no label, no link target). Known fields first in a fixed
	 * order, then any field a newer copy added, untouched.
	 *
	 * @param array<mixed> $entry
	 * @return array<string,mixed>|null
	 */
	private static function normalize( array $entry ): ?array {
		if ( ! isset( $entry['schema'], $entry['label'], $entry['submenu_slug'] )
			|| ! is_int( $entry['schema'] ) || $entry['schema'] < 1
			|| ! ( is_string( $entry['label'] ) || is_callable( $entry['label'] ) )
			|| ! is_string( $entry['submenu_slug'] ) || '' === $entry['submenu_slug'] ) {
			return null;
		}

		$description = $entry['description'] ?? '';
		$dashicon    = $entry['dashicon'] ?? '';
		$capability  = $entry['capability'] ?? '';
		$version     = $entry['version'] ?? '';
		$copy        = $entry['copy'] ?? '';

		$known = array(
			'schema'       => $entry['schema'],
			'label'        => $entry['label'],
			'submenu_slug' => $entry['submenu_slug'],
			'description'  => is_string( $description ) || is_callable( $description ) ? $description : '',
			'dashicon'     => is_string( $dashicon ) && '' !== $dashicon ? $dashicon : self::DEFAULT_DASHICON,
			'capability'   => is_string( $capability ) && '' !== $capability ? $capability : self::DEFAULT_CAPABILITY,
			'version'      => is_string( $version ) ? $version : '',
			'copy'         => is_string( $copy ) ? $copy : '',
		);

		return $known + $entry;
	}

	/**
	 * Does $a (written by copy $a_copy) outrank $b (copy $b_copy)? Contract
	 * schema first, then kit version, then the lowest copy name: a total
	 * order, so the answer never depends on load order.
	 *
	 * @param array<string,mixed> $a
	 * @param array<string,mixed> $b
	 */
	private static function outranks( array $a, string $a_copy, array $b, string $b_copy ): bool {
		if ( $a['schema'] !== $b['schema'] ) {
			return $a['schema'] > $b['schema'];
		}

		$by_version = version_compare( (string) $a['version'], (string) $b['version'] );
		if ( 0 !== $by_version ) {
			return $by_version > 0;
		}

		return strcmp( $a_copy, $b_copy ) < 0;
	}
}
