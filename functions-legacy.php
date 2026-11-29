<?php
/**
 * Legacy Functions
 *
 * The older Spam Shield plugin's public functions, for site code that still calls them.
 * Loaded by Plugin::boot() only when that plugin is inactive, because it declares the same
 * names without a function_exists() guard.
 *
 * @package SpamShield_WP
 * @since 0.10.0
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

// Other code may already declare it.
if ( ! function_exists( 'spam_shield_is_registration_allowed' ) ) {
	/**
	 * The legacy plugin's registration check, for custom sign-up forms that still call it.
	 *
	 * @since 0.9.0
	 * @param string $ip_address The address to check; empty for the visitor's.
	 * @return bool True when the sign-up may go ahead.
	 */
	function spam_shield_is_registration_allowed( string $ip_address = '' ): bool { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The legacy plugin's public function, kept under its own name.
		return spamshield_is_registration_allowed( '', '', $ip_address );
	}
}
