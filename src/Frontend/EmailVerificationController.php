<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Edit\EmailVerification;
use Ops404DataTables\Edit\EditPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * The HTTP half of the end-visitor email-verification flow (P06 !101, dt#17
 * completion): the bounded form, its two `admin-post.php` handlers, and the
 * ONE filter listener the free plugin registers for EditPolicy's
 * `ops404_data_tables_verified_email` seam. All mechanics -- token shape,
 * single-use marker, cookie scope, mail discipline -- live in
 * `Edit\EmailVerification` and are documented there; this class is where
 * untrusted input meets them.
 *
 * WHY admin-post.php AND NOT REST: the form is a human flow, not an API.
 * Both handlers end in a redirect (POST/Redirect/GET for the form, click-
 * through for the emailed link), which is exactly what admin-post.php is
 * for and exactly what a JSON-only REST response cannot offer a plain
 * browser. It also keeps the documented REST contract untouched: no new
 * wp-json route, no client, no cache surface, nothing for
 * `docs/REST-API.md` to qualify.
 *
 * A form nonce and the browser's origin protect mail requests. Each emailed link
 * also requires the host-only cookie from the browser that requested it.
 *
 * NO ENUMERATION, STRUCTURALLY. handle_request() never reads a table, a
 * row, or an ownership cell -- the response depends only on whether the
 * EMAIL FIELD PARSED, never on what the address owns, and a valid address
 * gets the identical answer whether a link was mailed, throttled, or
 * would edit nothing. handle_confirm() refuses forged, expired, replayed
 * and malformed tokens with one code and no distinguishing signals.
 *
 * @since 2.5.0
 */
final class EmailVerificationController {

	public static function browser_cookie(): string {
		return is_ssl() ? '__Host-ops404_dt_verify_browser' : 'ops404_dt_verify_browser';
	}

	private static function browser_id(): string {
		$name = self::browser_cookie();
		$id   = isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
		return preg_match( '/^[a-f0-9]{64}$/D', $id ) ? $id : '';
	}

	private static function same_origin(): bool {
		$source = isset( $_SERVER['HTTP_ORIGIN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';
		if ( '' === $source && isset( $_SERVER['HTTP_REFERER'] ) ) {
			$source = esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) );
		}
		$source = wp_parse_url( $source );
		$site   = wp_parse_url( home_url() );
		return is_array( $source ) && is_array( $site ) && isset( $source['scheme'], $source['host'] )
			&& $source['scheme'] === $site['scheme'] && strtolower( $source['host'] ) === strtolower( $site['host'] )
			&& ( $source['port'] ?? ( 'https' === $source['scheme'] ? 443 : 80 ) ) === ( $site['port'] ?? ( 'https' === $site['scheme'] ? 443 : 80 ) );
	}

	private static function destination( string $url ): string {
		$fallback = home_url( '/' );
		return '' === $url ? $fallback : wp_validate_redirect( $url, $fallback );
	}

	/** The form's POST action (admin_post / admin_post_nopriv hook name). */
	public const REQUEST_ACTION = 'ops404_dt_verify_request';

	/** The emailed link's GET action. */
	public const CONFIRM_ACTION = 'ops404_dt_verify_confirm';

	/** The redirect status argument both handlers report through. */
	public const STATUS_ARG = 'ops404_dt_verify';

	/** The shortcode tag; the admin places it wherever visitors edit their own rows. */
	public const LEGACY_TAG = 'data_table_verify_email';
	public const TAG = 'ops404_dt_verify_email';

	public function register(): void {
		$request = array( $this, 'handle_request' );
		add_action( 'admin_post_' . self::REQUEST_ACTION, $request );
		add_action( 'admin_post_nopriv_' . self::REQUEST_ACTION, $request );

		$confirm = array( $this, 'handle_confirm' );
		add_action( 'admin_post_' . self::CONFIRM_ACTION, $confirm );
		add_action( 'admin_post_nopriv_' . self::CONFIRM_ACTION, $confirm );

		// THE SEAM'S FIRST FREE LISTENER. EditPolicy::visitor_identity()
		// only asks this when core has not authenticated a user, so the
		// cookie never competes with a logged-in session -- it answers for
		// the anonymous visitor only, and its answer is re-verified (MAC +
		// clock + shape) on every single request before EditPolicy sees it.
		add_filter( EditPolicy::VERIFIED_EMAIL_FILTER, array( $this, 'verified_email' ) );

		add_action( 'init', array( $this, 'add_shortcode' ) );
	}

	public function add_shortcode(): void {
		add_shortcode( self::TAG, array( $this, 'render_form' ) );

	}

	/**
	 * The listener: reads the verified cookie, re-proves it, answers the
	 * address or ''. Every failure mode collapses to '' -- an expired,
	 * forged or absent cookie is simply "no verified email this request".
	 *
	 * $email is the incoming filter value: a listener EARLIER in the chain
	 * may have resolved an identity already (tests seed this seam; other
	 * integrations may too), and WP filters are chains -- the last
	 * listener's return wins, so returning '' unconditionally would clobber
	 * a positive answer upstream. First positive resolution wins: respect
	 * a non-empty incoming value and only fill from the cookie when it is
	 * empty. (The "rogue upstream listener" risk is symmetric -- a rogue
	 * listener can return an email regardless of what this one does.)
	 */
	public function verified_email( string $email ): string {
		if ( '' !== $email ) {
			return $email;
		}
		$value = isset( $_COOKIE[ EmailVerification::COOKIE ] ) ? sanitize_text_field( wp_unslash( (string) $_COOKIE[ EmailVerification::COOKIE ] ) ) : '';
		if ( '' === $value ) {
			return '';
		}
		return EmailVerification::cookie_email( $value, time() );
	}

	/**
	 * The bounded form (shortcode `[ops404_dt_verify_email]`): one email
	 * field, the redirect target the form carries forward, and the status
	 * strip the handlers redirect back with. Server-rendered plain HTML;
	 * no JavaScript, no asset, no styling dependency -- it submits like
	 * 1998 and that is the whole point.
	 */
	public function render_form(): string {
		$redirect = get_permalink();
		if ( ! is_string( $redirect ) || '' === $redirect ) {
			$redirect = home_url( '/' );
		}

		$out  = '<form class="o4dt-verify" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-testid="csv-tables-verify-email">';
		$out .= wp_nonce_field( self::REQUEST_ACTION, 'ops404_dt_nonce', false, false );
		$out .= '<input type="hidden" name="action" value="' . esc_attr( self::REQUEST_ACTION ) . '" />';
		$out .= '<input type="hidden" name="redirect_to" value="' . esc_url( $redirect ) . '" />';
		$out .= '<p>' . esc_html__( 'Edit rows that are yours: enter your email address and we will send you a one-time editing link.', '404ops-data-tables' ) . '</p>';
		$out .= '<p><label for="o4dt-verify-email-field">' . esc_html__( 'Email address', '404ops-data-tables' ) . '</label> ';
		$out .= '<input type="email" id="o4dt-verify-email-field" name="email" maxlength="' . absint( EmailVerification::MAX_EMAIL_CHARS ) . '" required autocomplete="email" /> ';
		$out .= '<button type="submit">' . esc_html__( 'Email me an editing link', '404ops-data-tables' ) . '</button></p>';
		$out .= $this->status_strip();
		$out .= '</form>';

		return $out;
	}

	/**
	 * The status strip: what the handlers' redirects come back with. The
	 * 'sent' wording is the no-enumeration promise in prose -- it says
	 * "sent", not "found", whether or not the address owns anything and
	 * whether or not the mail budget already spent itself.
	 */
	private function status_strip(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only status, matched against fixed messages below.
		$status = isset( $_GET[ self::STATUS_ARG ] ) && is_string( $_GET[ self::STATUS_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::STATUS_ARG ] ) ) : '';
		if ( '' === $status && 'yes' === get_option( \Ops404DataTables\Database\Schema::LEGACY_NAMES ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Same display-only status on an upgraded site.
			$status = isset( $_GET['csv_tables_verify'] ) && is_string( $_GET['csv_tables_verify'] ) ? sanitize_key( wp_unslash( $_GET['csv_tables_verify'] ) ) : '';
		}
		switch ( $status ) {
			case 'sent':
				return '<p class="o4dt-verify-status" data-testid="csv-tables-verify-sent">' . esc_html__( 'If that address can edit rows here, a one-time editing link is on its way. It expires in 30 minutes -- check your inbox.', '404ops-data-tables' ) . '</p>';
			case 'invalid':
				return '<p class="o4dt-verify-status" data-testid="csv-tables-verify-invalid">' . esc_html__( 'Please enter a valid email address.', '404ops-data-tables' ) . '</p>';
			case 'ok':
				return '<p class="o4dt-verify-status" data-testid="csv-tables-verify-ok">' . esc_html__( 'You are verified for this browsing session. Pages showing this table now let you edit the rows that belong to your address.', '404ops-data-tables' ) . '</p>';
			case 'failed':
				return '<p class="o4dt-verify-status" data-testid="csv-tables-verify-failed">' . esc_html__( 'That link does not work any more. Request a new one below.', '404ops-data-tables' ) . '</p>';
		}
		return '';
	}

	/**
	 * Form handler: mint, store, mail, redirect -- identically for every
	 * well-formed address. Field order matters: budget BEFORE mail, so a
	 * spent budget mints nothing and sends nothing while the visitor still
	 * reads the same 'sent' answer the unthrottled path gives.
	 */
	public function handle_request(): void {
		$method     = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : '';
		$default_to = home_url( '/' );

		// The form is POST-only; a stray GET on the action is answered like
		// any other malformed submission, never with mint or mail.
		$nonce = isset( $_POST['ops404_dt_nonce'] ) && is_string( $_POST['ops404_dt_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['ops404_dt_nonce'] ) ) : '';
		if ( 'POST' !== $method || ! self::same_origin() || ! wp_verify_nonce( $nonce, self::REQUEST_ACTION ) ) {
			$this->redirect_with_status( add_query_arg( self::STATUS_ARG, 'invalid', $default_to ) );
			return;
		}

		$raw_email = isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['email'] ) ) : '';
		$redirect  = isset( $_POST['redirect_to'] ) && is_string( $_POST['redirect_to'] ) ? self::destination( esc_url_raw( wp_unslash( $_POST['redirect_to'] ), array( 'http', 'https' ) ) ) : $default_to;

		$valid   = false !== is_email( $raw_email ) && strlen( $raw_email ) <= EmailVerification::MAX_EMAIL_CHARS;
		$outcome = $valid ? 'sent' : 'invalid';

		if ( $valid ) {
			$email = EmailVerification::normalize( $raw_email );
			$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';

			if ( EmailVerification::allow_send( $ip ) && EmailVerification::allow_send_to( $email ) ) {
				$token = EmailVerification::mint( $email, $redirect, time() );
				$browser = self::browser_id();
				if ( '' === $browser ) {
					$browser = bin2hex( random_bytes( 32 ) );
					$this->set_cookie( self::browser_cookie(), $browser );
				}
				EmailVerification::remember_token( $email, $token, $browser );
				EmailVerification::send_link( $email, self::confirm_url( $email, $token, $redirect ) );
			}
		}

		$this->redirect_with_status( add_query_arg( self::STATUS_ARG, $outcome, $redirect ) );
	}

	/**
	 * Link handler: one success shape, one refusal shape, forever. The
	 * redirect target is the link's own MAC-covered `r` (validated
	 * same-host again by wp_validate_redirect), so a forged link refuses
	 * the same way a real one would have redirected -- and a tampered `r`
	 * never even reaches the redirect, because it fails the MAC first.
	 */
	public function handle_confirm(): void {
		$default_to = home_url( '/' );
		$email_raw  = isset( $_GET['e'] ) && is_string( $_GET['e'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['e'] ) ) : '';
		$token      = isset( $_GET['t'] ) && is_string( $_GET['t'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['t'] ) ) : '';
		$redirect   = isset( $_GET['r'] ) && is_string( $_GET['r'] ) ? self::destination( esc_url_raw( wp_unslash( $_GET['r'] ), array( 'http', 'https' ) ) ) : $default_to;

		$now      = time();
		$verified = EmailVerification::verify( $token, $email_raw, $redirect, $now );

		$nonce = isset( $_GET['ops404_dt_nonce'] ) && is_string( $_GET['ops404_dt_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_dt_nonce'] ) ) : '';
		if ( wp_verify_nonce( $nonce, self::CONFIRM_ACTION . '_' . $token ) && null !== $verified && EmailVerification::consume_token( $verified, $token, self::browser_id() ) ) {
			$this->set_cookie( EmailVerification::COOKIE, EmailVerification::cookie_value( $verified, $now ) );
			// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same HMAC-bound destination as above; the server minted it.
			$this->redirect_with_status( add_query_arg( self::STATUS_ARG, 'ok', $redirect ) );
			return;
		}

		$this->redirect_with_status( add_query_arg( self::STATUS_ARG, 'failed', $redirect ) );
	}

	/** The emailed link: one-time, 30 minutes, same-host redirect covered by the token's MAC. */
	public static function confirm_url( string $email, string $token, string $redirect_to ): string {
		return add_query_arg(
			array(
				'action' => self::CONFIRM_ACTION,
				'e'      => rawurlencode( $email ),
				't'      => $token,
				'r'      => rawurlencode( $redirect_to ),
				'ops404_dt_nonce' => wp_create_nonce( self::CONFIRM_ACTION . '_' . $token ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Sets the verified cookie. Session-scoped (no Max-Age: it dies with
	 * the browser -- "for that browsing session", literally), HttpOnly
	 * always, Secure when the page is HTTPS, SameSite=Lax, path / so the
	 * site's table pages all see it. The value is also mirrored into
	 * $_COOKIE so the remainder of THIS request (and any test) observes
	 * the state the browser is about to hold.
	 */
	private function set_cookie( string $name, string $value ): void {
		$_COOKIE[ $name ] = $value;
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			$name,
			$value,
			array(
				'expires'  => 0,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * POST/Redirect/GET exit. Same in-process testability stance as
	 * `TableEditorSaveHandler::redirect()` (documented there): under the
	 * `wp_redirect` filter the redirect can be captured instead of exiting,
	 * so the handlers are provable without killing the test run.
	 */
	private function redirect_with_status( string $url ): void {
		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}
}
