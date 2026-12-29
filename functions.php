<?php
/**
 * Public Functions
 *
 * The plugin's public PHP API, in the global namespace with the spamshield_
 * prefix. Host plugins, bundled modules and site code call these; they are a
 * contract, documented in docs/developers/ and changed only additively.
 *
 * @package SpamShield_WP
 * @since 0.1.0
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Check whether SpamShield is protecting this site.
 *
 * False before plugins_loaded, and while the old Spam Shield plugin is active.
 *
 * @since 0.1.0
 * @return bool True once booted and not passive.
 */
function spamshield_is_active(): bool {
	return SpamShield_WP\Plugin::instance()->is_active();
}

/**
 * Get an IP address's reputation from SpamShield, cached for up to five minutes.
 *
 * The array has ip, verdict (ham, neutral or spam), reasons (each with code and message),
 * profile (country, isDataCenter, isSpammer, reputation and the rest of the API's IP
 * profile) and checked_at. Null means unknown: treat the address as allowed.
 *
 * @since 0.3.0
 * @param string $ip An IPv4 or IPv6 address.
 * @return array<string,mixed>|null The reputation, or null when unknown.
 */
function spamshield_get_ip_reputation( string $ip ): ?array {
	return spamshield_is_active() ? SpamShield_WP\Plugin::instance()->get_ip_reputation()->lookup( $ip ) : null;
}

/**
 * Get the visitor's IP address, as SpamShield resolves it through Cloudflare and trusted proxies.
 *
 * Resolved once per request. Empty when no address can be trusted.
 *
 * @since 0.10.0
 * @return string An IPv4 or IPv6 address, or an empty string.
 */
function spamshield_get_visitor_ip(): string {
	return (string) SpamShield_WP\Plugin::instance()->get_visitor_ip()->get_ip();
}

/**
 * Check a submission that doesn't come through a module, such as a theme's own form.
 *
 * Build the submission as a module would (see docs/developers/). A none verdict means not
 * checked: treat it as ham. Counted towards the API kind's default flood limit.
 *
 * @since 0.3.0
 * @param SpamShield_WP\Submission $submission The submission.
 * @return SpamShield_WP\Verdict The verdict.
 */
function spamshield_check_submission( SpamShield_WP\Submission $submission ): SpamShield_WP\Verdict {
	return SpamShield_WP\Plugin::instance()->get_checker()->check( $submission, SpamShield_WP\Plugin::instance()->get_checker()->get_default_flood( $submission->get_object_type() ) );
}

/**
 * Check a sign-up from a custom registration form, before creating the account.
 *
 * Applies the Account registration module's checks and settings to the visitor's address.
 * True when the module is off, the visitor is logged in, or the check couldn't run.
 *
 * @since 0.9.0
 * @param string $user_login The requested username, for Activity.
 * @param string $user_email The email address, for Activity.
 * @param string $ip         The address to check; empty for the visitor's.
 * @return bool True when the sign-up may go ahead.
 */
function spamshield_is_registration_allowed( string $user_login = '', string $user_email = '', string $ip = '' ): bool {
	$registry = SpamShield_WP\Plugin::instance()->get_module_registry();
	$module   = $registry->get_module( 'registration' );

	return ! $module instanceof SpamShield_WP\Modules\Registration_Module
		|| SpamShield_WP\MODULE_STATUS_ACTIVE !== $registry->get_status( 'registration' )
		|| $module->is_allowed( $user_login, $user_email, $ip );
}
