<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Pro\Gate;
use Ops404DataTables\Support\Mask;

defined( 'ABSPATH' ) || exit;

/**
 * The License screen: this plugin's half of the estate's licence channel.
 *
 * WHAT WAS ACTUALLY MISSING, because it is narrower than "no licence wiring
 * at all". `Pro\Gate` already existed here and is the same shape as
 * `404ops-payment-forms`'s, down to the OPTION/FILTER constants and the
 * `OPS404_DATA_TABLES_FORCE_PRO` development override. The shared licence
 * CLIENT (`Ops404\Licence\*`, the `404ops/licence-client` package) is not
 * something a free plugin requires in the first place -- in both siblings it
 * is required by `pro/composer.json`, inside the separate Pro ADD-ON plugin,
 * and never by the free plugin's own `composer.json`.
 *
 * What the free plugin owes the channel is a SURFACE: a screen that reports
 * the current tier and calls `apply_filters()` on a licence-info hook the Pro
 * add-on answers. `Ops404MailRelayPro\Bootstrap::boot()` hooks exactly that
 * filter and renders `Ops404\Licence\ActivationUi` -- key entry, status,
 * activate, deactivate -- as a side effect, returning an empty array because
 * it has already rendered the richer view itself. Without that filter being
 * called from a screen a user can reach, a purchased add-on has NOWHERE TO
 * PUT ITS ACTIVATION FORM. That is the wiring this plugin did not have.
 *
 * On a site with no add-on installed, nothing is hooked, `apply_filters()`
 * returns its `array()` default, `Render::details()` is handed three empty
 * values and renders nothing at all rather than three blank rows. The screen
 * is then the tier chip and one sentence, which is the correct output for a
 * site that has no licence: this plugin's Pro tier does not exist yet, and
 * saying so plainly is the only honest thing to put here.
 *
 * THE PRO FEATURE LIST ARRIVED IN 1.1.0, and its absence before then was
 * the correct answer at the time rather than an oversight: through 1.0.0
 * this plugin had no `pro/` directory, no add-on and nothing to sell, so a
 * feature list here would have been advertising software that had not been
 * written -- the exact failure `tests/Unit/ReadmeClaimsTest.php` exists to
 * keep out of `readme.txt`, and an admin screen is no more allowed to make
 * a claim than a readme is. That class's own instruction was to add the
 * list in the same change that ships the add-on. 1.1.0 is that change:
 * `pro/` exists, both features named below are real code with tests, and
 * `readme.txt` says the same thing in the same words.
 *
 * THIS IS THE ONLY SCREEN IN THE PLUGIN THAT MENTIONS PRO AT ALL. Nothing
 * else nags: no dashboard notice, no locked stub tab, no upsell beside a
 * free control. A free user only reads the paragraph below if they went
 * looking for a screen called "License", which is the one place the answer
 * genuinely belongs.
 *
 * @since 1.0.0
 */
final class LicenseScreen {

	/**
	 * The filter a Pro add-on answers, named as a constant so this class
	 * stays the single source of truth for the string rather than the
	 * add-on's `Bootstrap` hardcoding a literal -- the same estate
	 * convention `Pro\Gate::FILTER` already follows here.
	 */
	public const INFO_FILTER = 'ops404_data_tables_license_info';

	public function register(): void {
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ), 10 );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_LICENSE === $slug ) {
			$this->render();
		}
	}

	/**
	 * Whatever `ops404_data_tables_license_info` supplies, reduced to the
	 * three display rows this screen knows how to show.
	 *
	 * The masking and shape handling stay defensively general rather than
	 * narrowed to "the add-on's shape" on purpose: this is a public filter
	 * contract, not a private call into one known caller, and a third-party
	 * callback is under no obligation to return anything in particular.
	 *
	 * The key is masked on the way out (`Support\Mask::key()`), so the full
	 * value never reaches the page even though the filter had it. A licence
	 * key is a credential; an admin screen has no reason to display one in
	 * full, and screenshots of admin screens end up in support tickets.
	 *
	 * @return array<string,string> Pre-translated label => display value.
	 */
	public static function info_rows(): array {
		/*
		 * No PHPDoc on the apply_filters() call, deliberately: with one,
		 * phpstan-wordpress pins the filtered value's type to the empty-array
		 * literal passed as the default, which makes the is_array() guard on
		 * the next line "always true" and every isset() below "impossible".
		 * A third-party callback is not actually guaranteed to return that
		 * shape, so the runtime guard stays and only the doc-comment form
		 * that defeats it is left off.
		 */
		/** @var mixed $filtered */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::INFO_FILTER is the literal, properly-prefixed constant 'ops404_data_tables_license_info' declared above; phpcs cannot resolve a class-constant hook name statically.
		$filtered = apply_filters( self::INFO_FILTER, array() );
		$info     = is_array( $filtered ) ? $filtered : array();

		return array(
			__( 'License key', '404ops-data-tables' ) => isset( $info['key'] ) && is_string( $info['key'] ) ? Mask::key( $info['key'] ) : '',
			__( 'Status', '404ops-data-tables' )      => isset( $info['status'] ) && is_scalar( $info['status'] ) ? (string) $info['status'] : '',
			__( 'Renews', '404ops-data-tables' )      => isset( $info['renewal'] ) && is_scalar( $info['renewal'] ) ? (string) $info['renewal'] : '',
		);
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<div class="wrap o4o-wrap">';
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'License', '404ops-data-tables' ),
			__( 'Which tier this site is running, and where a key goes.', '404ops-data-tables' )
		);

		Menu::page_nav( Menu::SLUG_LICENSE );

		echo '<div class="ops404-dt-license" data-testid="csv-tables-license">';

		// The legacy filter both displays the add-on form and handles activation.
		ob_start();
		$info_rows = self::info_rows();
		$info_ui = (string) ob_get_clean();
		$is_pro = Gate::is_pro();
		// green|neutral only. The chip and any notice under it must agree
		// about severity, which is why there is no notice under it: "you are
		// on the free plan" is not a warning, and painting it amber would say
		// something is wrong when nothing is.
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::chip(
			$is_pro ? 'green' : 'neutral',
			$is_pro ? __( 'Pro active', '404ops-data-tables' ) : __( 'Free plan', '404ops-data-tables' ),
			'csv-tables-license-status'
		);

		// Only same-page form controls and ordinary post markup may be emitted by subscribers.
		$allowed = wp_kses_allowed_html( 'post' );
		$attributes = array_fill_keys( array( 'id', 'class', 'aria-label', 'aria-labelledby', 'aria-describedby', 'aria-required', 'aria-invalid', 'data-testid' ), true );
		$allowed['form'] = $attributes + array( 'method' => true );
		$allowed['input'] = $attributes + array_fill_keys( array( 'type', 'name', 'value', 'placeholder', 'autocomplete', 'required', 'disabled', 'readonly', 'maxlength' ), true );
		$allowed['button'] = $attributes + array_fill_keys( array( 'type', 'name', 'value', 'disabled' ), true );
		echo wp_kses( $info_ui, $allowed );

		\Ops404\DataTables\Vendor\Ops404\Ui\Render::details( $info_rows, 'csv-tables-license-info' );

		if ( ! $is_pro ) {
			// Two sentences that have to stay TRUE, not merely
			// encouraging. The first is a fact about this plugin: no
			// feature it ships is gated, and 1.1.0 moved nothing behind a
			// key. The second describes a separate download, names what it
			// adds, and stops -- no price, no link-out, no "upgrade now".
			// If a future change ever gates an existing free feature, this
			// paragraph is the first thing that becomes a lie, which is
			// exactly why it is worded as a claim rather than a slogan.
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
				'info',
				'<p>' . esc_html__( 'No license key is needed for anything in this plugin. Every feature it ships is on the free plan, and none of them is gated behind a key.', '404ops-data-tables' ) . '</p>'
				. '<p>' . esc_html__( '404ops Data Tables Pro is a separate add-on plugin. It adds highlight rules (colour a cell or a row when a column meets a condition) and row detail (hidden columns move into an expandable panel under each row instead of disappearing). Install it and its activation form appears on this screen.', '404ops-data-tables' ) . '</p>',
				'csv-tables-license-free'
			);
		}

		echo '</div></div>';
	}
}
