<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Edit;

defined( 'ABSPATH' ) || exit;

/**
 * THE first free listener for `ops404_data_tables_verified_email` (P06 !101,
 * dt#17 completion): the end-visitor email-verification flow that turns "a
 * visitor who can prove an address" into an OWN-ROW actor of
 * `Edit\EditPolicy`'s model.
 *
 * The seam is EditPolicy's, unchanged: `EditPolicy::visitor_identity()`
 * still asks the filter and trusts whatever a listener answers. What this
 * class adds is the answer itself -- a signed, expiring, verified cookie --
 * and the two-step flow that mints it:
 *
 *  1. REQUEST. A visitor submits an email on the verification form (see
 *     `Frontend\EmailVerificationController`). The server mints a ONE-TIME
 *     link, stores a single-use marker, mails the link, and answers the
 *     form identically whatever it did -- the response never depends on
 *     whether the address owns rows, because NOTHING here ever looks.
 *     There is no row lookup on this path at all: enumeration resistance
 *     is structural, not cosmetic.
 *  2. CONFIRM. Opening the link validates the token (HMAC + expiry +
 *     single-use marker), sets the verified cookie, and redirects back.
 *     For the rest of that browsing session, `verified_email()` -- this
 *     class's listener -- answers the address, and EditPolicy resolves
 *     `owner` for exactly the rows whose ownership cell equals it.
 *
 * THE TOKEN (shape follows `Admin\JsonPreviewProof`'s proven pattern):
 *
 *     `{expires}.{nonce}.{mac}`
 *
 * - `expires` is a 10-digit Unix timestamp ($now + self::TTL = 30 minutes).
 * - `nonce` is 16 hex chars of CSPRNG output, so two mints for the same
 *   address never share a marker.
 * - `mac` is `hash_hmac( 'sha256', sha256( purpose | email | expires |
 *   nonce | redirect ), wp_salt( 'auth' ) )` -- domain-separated by the
 *   purpose string, bound to the exact email and redirect target, and
 *   compared with `hash_equals()`. The redirect travels as its own link
 *   parameter but is covered by the MAC: a tampered target cannot pass.
 *
 * THE STORAGE: one transient per (email + token) pair, TTL = the token's
 * own 30 minutes -- WordPress sweeps it on expiry, and the uninstaller's
 * `_transient_ops404_data_tables_%` sweep already covers the family. The
 * marker is DELETED on first successful confirm, so a link is single-use:
 * a replayed token fails the marker check with the same uniform answer as
 * a forged or expired one. No new table, no option row, nothing to
 * migrate.
 *
 * THE COOKIE (see cookie_value()/cookie_email()): a session cookie (no
 * Max-Age -- it dies with the browser, which is what "for that browsing
 * session" means) whose value is `{expires}.{mac}.{email-b64url}`, signed
 * under its OWN purpose string with its own 24-hour bound. HttpOnly;
 * Secure when is_ssl(); SameSite=Lax; path / so every page's table render
 * sees it. Its payload is independently verified on every read -- a
 * stolen or hand-made value fails the MAC or the clock, and answers ''.
 *
 * @since 2.5.0
 */
final class EmailVerification {

	/** The email link's lifetime, in seconds: 30 minutes. */
	public const TTL = 1800;

	/**
	 * The verified cookie's SIGNED lifetime, in seconds: 24 hours. The
	 * cookie itself is a session cookie; this bound is the signed payload's
	 * own ceiling, so a browser that never closes still re-verifies daily.
	 */
	public const COOKIE_TTL = 86400;

	/** The cookie's name. Site-wide on purpose: ownership is per table, verification is per visitor. */
	public const COOKIE = 'ops404_dt_verified';

	/**
	 * Domain separation for the LINK token's MAC. Changing this string
	 * invalidates every outstanding link at once (deploy-safe by
	 * construction); sharing a purpose with another HMAC context here or
	 * elsewhere in the estate is the bug this field exists to make
	 * impossible.
	 */
	public const TOKEN_PURPOSE = '404ops-data-tables/email-verify-link/v1';

	/** Domain separation for the COOKIE value's MAC. Never shared with TOKEN_PURPOSE. */
	public const COOKIE_PURPOSE = '404ops-data-tables/email-verify-cookie/v1';

	/** The single-use marker's transient prefix. Swept on expiry and by Uninstaller::purge_transients(). */
	public const TRANSIENT_PREFIX = 'ops404_data_tables_verify_';

	/** The per-IP send budget's transient prefix (same uninstall sweep). */
	public const RATE_PREFIX = 'ops404_data_tables_verify_rl_';

	/** Emails sent per IP per rolling window. A budget, not a ban: it bounds the mail resource. */
	public const MAX_SENDS_PER_WINDOW = 5;

	/** The per-RECIPIENT send budget's transient prefix (same uninstall sweep). */
	public const RECIPIENT_PREFIX = 'ops404_data_tables_verify_rcpt_';

	/**
	 * Links mailed to ONE address per rolling window, whoever asks. The per-IP
	 * budget alone does not stop many addresses of a botnet from mailing one
	 * victim; this does, and a person who needs a fourth link in an hour
	 * simply waits for the window.
	 */
	public const MAX_SENDS_PER_RECIPIENT = 3;

	/** The send budget's rolling window, in seconds. */
	public const RATE_WINDOW = 3600;

	/** Verified emails are bounded exactly as EditPolicy bounds them. */
	public const MAX_EMAIL_CHARS = EditPolicy::MAX_EMAIL_CHARS;

	/** The link token's shape: 10-digit expiry, 16-hex nonce, 64-hex MAC. */
	private const TOKEN_SHAPE = '/^([0-9]{10})\.([0-9a-f]{16})\.([a-f0-9]{64})$/D';

	/**
	 * Normalizes an email the way this flow stores and compares it:
	 * trimmed, bounded, lowercased. EditPolicy re-bounds and re-lowercases
	 * whatever its filter seam answers, so the two ends of the flow agree
	 * by construction rather than by convention.
	 */
	public static function normalize( string $email ): string {
		return strtolower( trim( substr( $email, 0, self::MAX_EMAIL_CHARS ) ) );
	}

	/**
	 * Mints a one-time link token for $email (pure: no clock, no storage --
	 * both are injected so the shape is unit-provable).
	 *
	 * @param string $email       The verified-in-waiting address (normalized here).
	 * @param string $redirect_to Where confirm() should send the visitor; MAC-covered, never trusted on its own.
	 * @param int    $now         Current Unix time.
	 */
	public static function mint( string $email, string $redirect_to, int $now ): string {
		$email   = self::normalize( $email );
		$expires = $now + self::TTL;
		$nonce   = bin2hex( random_bytes( 8 ) );

		return $expires . '.' . $nonce . '.' . self::mac( self::TOKEN_PURPOSE, $email, (string) $expires, $nonce, $redirect_to );
	}

	/**
	 * Verifies a link token against the request's own parameters (pure).
	 * Shape, freshness and MAC must all hold; any failure is null, and no
	 * caller distinguishes WHY -- forged, expired and malformed tokens get
	 * the same answer, which is what makes the confirm side's uniform
	 * refusal honest rather than staged.
	 *
	 * @return string|null The normalized, MAC-proven email, or null.
	 */
	public static function verify( string $token, string $email, string $redirect_to, int $now ): ?string {
		if ( 1 !== preg_match( self::TOKEN_SHAPE, $token, $parts ) ) {
			return null;
		}

		$expires = (int) $parts[1];
		// Freshness both ways: an expired link fails, and so does an expiry
		// stamp further out than mint() could have written -- a token whose
		// clock claims more than TTL is a forgery even with a good MAC.
		if ( $expires < $now || $expires > $now + self::TTL ) {
			return null;
		}

		$email = self::normalize( $email );
		if ( '' === $email ) {
			return null;
		}

		$expected = self::mac( self::TOKEN_PURPOSE, $email, (string) $parts[1], $parts[2], $redirect_to );
		if ( ! hash_equals( $expected, $parts[3] ) ) {
			return null;
		}

		return $email;
	}

	/**
	 * The single-use marker: remembered at REQUEST time, consumed at
	 * CONFIRM time. TTL equals the token's, so the marker never outlives
	 * the link it authorizes and WordPress sweeps it on its own.
	 */
	public static function remember_token( string $email, string $token, string $browser ): void {
		set_transient( self::marker_key( $email, $token ), hash( 'sha256', $browser ), self::TTL );
	}

	/**
	 * Consumes the single-use marker, deleting it on success: a second
	 * confirm with the same link finds no marker and fails like any other
	 * refusal. (The get-then-delete window is not atomic across concurrent
	 * clicks; the boundary it guards is minutes wide and the token is
	 * single-link by mail, so a raced double-click degrades to "one of the
	 * two clicks wins", which is the feature working.)
	 */
	public static function consume_token( string $email, string $token, string $browser ): bool {
		$key = self::marker_key( $email, $token );
		$digest = get_transient( $key );
		if ( '' === $browser || ! is_string( $digest ) || ! hash_equals( $digest, hash( 'sha256', $browser ) ) ) {
			return false;
		}
		return delete_transient( $key );
	}

	/**
	 * The send budget: MAX_SENDS_PER_WINDOW mails per IP per rolling
	 * window. The IP is never stored -- only its SHA-256 hashes into the
	 * transient key, which expires on its own (the same data-minimization
	 * stance UsageTracker's docblock pins: no IP, not even hashed, outlives
	 * its one narrow purpose). An over-budget request still answers the
	 * form's uniform success -- the budget bounds the mail resource, it
	 * must not become an enumeration oracle.
	 *
	 * Behind a reverse proxy REMOTE_ADDR is the proxy's, so the budget
	 * applies per proxy rather than per visitor; that errs conservative
	 * (shared budget, sooner exhausted) which is the safe direction for a
	 * mail sender.
	 */
	public static function allow_send( string $ip ): bool {
		return self::spend( self::RATE_PREFIX . hash( 'sha256', $ip ), self::MAX_SENDS_PER_WINDOW );
	}

	/**
	 * The per-recipient send budget: MAX_SENDS_PER_RECIPIENT mails per
	 * (normalized) address per rolling window. It bounds what a stranger can
	 * make this site mail to somebody else's inbox, which the per-IP budget
	 * cannot. The address is never stored: only a keyed hash of it names the
	 * transient, which expires on its own, and an over-budget request answers
	 * the form's uniform success exactly as an over-IP-budget one does (no
	 * oracle for "this address was mailed recently").
	 */
	public static function allow_send_to( string $email ): bool {
		$key = self::RECIPIENT_PREFIX . hash_hmac( 'sha256', self::normalize( $email ), (string) wp_salt( 'auth' ) );

		return self::spend( $key, self::MAX_SENDS_PER_RECIPIENT );
	}

	/**
	 * One unit of a rolling-window budget held in a transient. Spends the
	 * unit when it grants it; a spent budget stays spent until the window
	 * (set at the first unit) expires.
	 */
	private static function spend( string $key, int $max ): bool {
		$count = get_transient( $key );
		if ( false === $count ) {
			set_transient( $key, 1, self::RATE_WINDOW );
			return true;
		}
		$count = (int) $count;
		if ( $count >= $max ) {
			return false;
		}
		set_transient( $key, $count + 1, self::RATE_WINDOW );
		return true;
	}

	/**
	 * The verified cookie's value for $email (pure). See the class
	 * docblock for the shape; the email rides base64url inside the value
	 * because the listener must be able to ANSWER the address without any
	 * lookup -- the cookie is the only place the verified identity lives.
	 */
	public static function cookie_value( string $email, int $now ): string {
		$email   = self::normalize( $email );
		$expires = $now + self::COOKIE_TTL;

		return (string) $expires . '.' . self::mac( self::COOKIE_PURPOSE, $email, (string) $expires, '', '' ) . '.' . self::to_b64url( $email );
	}

	/**
	 * Reads a verified cookie's value (pure): signature, clock, shape and
	 * validity must all hold, exactly like the link token. Answers the
	 * verified address, or '' -- the answer EditPolicy's seam translates
	 * into "no email identity", never an error the visitor could probe.
	 *
	 * @return string The verified email, '' when untrusted.
	 */
	public static function cookie_email( string $value, int $now ): string {
		$parts = explode( '.', $value );
		if ( 3 !== count( $parts ) ) {
			return '';
		}

		list( $expires, $mac, $encoded ) = $parts;
		if ( ! preg_match( '/^[0-9]{10}$/', $expires ) || ! preg_match( '/^[a-f0-9]{64}$/', $mac ) ) {
			return '';
		}
		if ( (int) $expires < $now ) {
			return '';
		}

		$email = self::from_b64url( $encoded );
		if ( '' === $email || strlen( $email ) > self::MAX_EMAIL_CHARS || ! is_email( $email ) ) {
			return '';
		}

		$expected = self::mac( self::COOKIE_PURPOSE, self::normalize( $email ), $expires, '', '' );
		if ( ! hash_equals( $expected, $mac ) ) {
			return '';
		}

		return self::normalize( $email );
	}

	/**
	 * The honest mail. One shape for every address: it says "here is your
	 * editing link" whether the address owns one row, ten thousand, or
	 * none -- because the sender never knew which, and the email must not
	 * become the enumeration oracle the HTTP response refuses to be.
	 *
	 * A false return (the transport failed) changes nothing the visitor
	 * sees; the form already answered its uniform answer.
	 */
	public static function send_link( string $to, string $link ): bool {
		$blogname = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );

		$subject = sprintf(
			'[%s] %s',
			$blogname,
			__( 'Your editing link', '404ops-data-tables' )
		);

		$body = sprintf(
			/* translators: 1: site name, 2: the one-time link, 3: the address, 4: lifetime in minutes. */
			__(
				"Hi,\n\nSomeone (hopefully you) asked for an editing link for the tables on %1\$s.\nHere it is:\n\n%2\$s\n\nOpen this link in the browser you used to request it. It works once, for one browsing session, and stops working in %4\$d minutes. While that session lasts, the browser that opened the link can edit the rows that belong to %3\$s -- and nothing else.\n\nIf you did not request this, ignore the email: nothing changes unless the link is opened.",
				'404ops-data-tables'
			),
			$blogname,
			$link,
			self::normalize( $to ),
			(int) ceil( self::TTL / 60 )
		);

		return wp_mail( $to, $subject, $body );
	}

	/**
	 * The LINK token's MAC: HMAC-SHA256 over a domain-separated, double-
	 * hashed digest (the inner sha256 makes the HMAC input a fixed-length
	 * opaque blob regardless of how long a redirect target is), keyed by
	 * wp_salt('auth'). Comparison is always hash_equals().
	 */
	private static function mac( string $purpose, string $email, string $expires, string $nonce, string $redirect ): string {
		return hash_hmac(
			'sha256',
			hash( 'sha256', $purpose . '|' . $email . '|' . $expires . '|' . $nonce . '|' . $redirect ),
			(string) wp_salt( 'auth' )
		);
	}

	/**
	 * The marker key: one transient name per (email + token) pair, hashed
	 * so neither the address nor the token ever sits in an option row.
	 */
	private static function marker_key( string $email, string $token ): string {
		return self::TRANSIENT_PREFIX . hash( 'sha256', self::normalize( $email ) . '|' . $token );
	}

	/** base64url without padding: cookie-safe, dot-free, deterministic. */
	private static function to_b64url( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- transport encoding for a cookie value, not obfuscation; the value is MAC-covered, never a secret from the holder.
	}

	private static function from_b64url( string $encoded ): string {
		$raw = base64_decode( strtr( $encoded, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- see to_b64url(); strict mode so a hand-mangled value decodes to false, not to garbage.
		return is_string( $raw ) ? $raw : '';
	}
}
