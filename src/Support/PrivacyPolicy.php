<?php
/**
 * Suggested privacy-policy text for WordPress.
 *
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Describes the plugin's data handling in WordPress's native privacy editor.
 *
 * The text deliberately describes optional behavior conditionally. This
 * plugin cannot know which table sources, editing surfaces or AI providers a
 * site owner will enable, so the owner still decides which paragraphs belong
 * in the site's published policy.
 *
 * @since 3.26.4
 */
final class PrivacyPolicy {

	/** Register the native privacy-policy suggestion. */
	public static function register(): void {
		add_action( 'admin_init', array( __CLASS__, 'add_content' ) );
	}

	/** Add the suggestion to Settings -> Privacy when the Core API is present. */
	public static function add_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content(
			__( '404ops Data Tables', '404ops-data-tables' ),
			wp_kses_post( self::content() )
		);
	}

	/**
	 * Suggested policy text as escaped HTML paragraphs.
	 *
	 * @return string
	 */
	public static function content(): string {
		$paragraphs = array(
			__( '404ops Data Tables stores table definitions, settings and imported rows in this site\'s database. Tables may contain personal data selected or supplied by this site\'s administrators. Refreshable file imports also keep a private source copy in this site\'s uploads directory. On a single site, uninstall normally preserves this business data unless deletion was configured. On multisite, these Free and Pro versions stop standard uninstall unless a removal handler configured by the host approves it. The host must apply each site\'s cleanup choice to its own data and review ownership of shared uploads and legacy user metadata before deleting them. Retained data may include personal data, credentials and licence keys, which may be stored in plaintext. Older or mixed versions can behave differently. Tools that skip uninstall can remove shared plugin files that another site uses.', '404ops-data-tables' ),
			__( 'If this site enables local table reports, each table view and interaction adds an aggregate counter to this site\'s database. These reports do not store visitor identifiers, cookies or IP addresses, and 404ops Data Tables does not send the counters to 404ops or another service.', '404ops-data-tables' ),
			__( 'If this site enables visitor editing by verified email, the verification form sends a one-time link to the address entered. Short-lived, hashed verification and rate-limit markers are stored on this site. After the link is opened, the browser receives a signed session cookie containing the verified email address; its signature expires within 24 hours. The address is used only to decide which table rows that visitor may edit.', '404ops-data-tables' ),
			__( 'Administrators can optionally connect remote files, private Google Sheets through a service account they store, external databases or an AI provider. When they use those features, 404ops Data Tables sends the requested source address, credentials, query or selected table content to the service they configured. The site administrator should identify each configured service and its privacy policy here. Ordinary table rendering makes no request to 404ops.', '404ops-data-tables' ),
		);

		return '<p>' . implode( '</p><p>', array_map( 'esc_html', $paragraphs ) ) . '</p>';
	}
}
