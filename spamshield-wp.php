<?php
/**
 * Plugin Name: SpamShield
 * Plugin URI: https://spamshield.cloud/docs/wordpress/
 * Description: Modular spam and fraud protection for forms, comments, registrations and checkout, powered by the SpamShield API.
 * Version: 3.3.0
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Author: Paul Faulkner
 * Author URI: https://headwall-hosting.com/a-web-guys-blog/
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: spamshield-wp
 * Domain Path: /languages
 *
 * @package SpamShield_WP
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

define( 'SPAMSHIELD_WP_VERSION', '3.3.0' );
define( 'SPAMSHIELD_WP_FILE', __FILE__ );
define( 'SPAMSHIELD_WP_PATH', plugin_dir_path( __FILE__ ) );
define( 'SPAMSHIELD_WP_URL', plugin_dir_url( __FILE__ ) );
define( 'SPAMSHIELD_WP_BASENAME', plugin_basename( __FILE__ ) );

require_once SPAMSHIELD_WP_PATH . 'constants.php';
require_once SPAMSHIELD_WP_PATH . 'functions-private.php';
require_once SPAMSHIELD_WP_PATH . 'functions-activity.php';
require_once SPAMSHIELD_WP_PATH . 'functions.php';

require_once SPAMSHIELD_WP_PATH . 'includes/country-names.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-api-result.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-api-health.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-api-client.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-visitor-ip.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-ip-reputation.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-option-schema.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-settings.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-submission.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-verdict.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-flood.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-activity-log.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-checker.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-module.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-contact-message-module.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-module-registry.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-settings-page.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-activity-page.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-dashboard-widget.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-legacy-import.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-abilities.php';
require_once SPAMSHIELD_WP_PATH . 'includes/class-plugin.php';

// Updates from GitHub releases: admin, cron and WP-CLI only, where WordPress checks for updates.
if ( is_admin() || ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	require_once SPAMSHIELD_WP_PATH . 'includes/class-github-updater.php';
	new SpamShield_WP\Github_Updater( SPAMSHIELD_WP_FILE, SpamShield_WP\UPDATER_GITHUB_REPO, SPAMSHIELD_WP_VERSION, 'spamshield_updater_enabled' );
}

/**
 * Store default options and the installed version on activation.
 *
 * @since 0.1.0
 */
function spamshield_wp_activate(): void {
	SpamShield_WP\Plugin::instance()->check_first_run();
}
register_activation_hook( __FILE__, 'spamshield_wp_activate' );

/**
 * Delete the plugin's transients and unschedule its cron on deactivation. Settings and activity are kept.
 *
 * @since 0.1.0
 */
function spamshield_wp_deactivate(): void {
	SpamShield_WP\delete_transients_with_prefix( SpamShield_WP\TRANSIENT_PREFIX );
	wp_clear_scheduled_hook( SpamShield_WP\ACTIVITY_PRUNE_HOOK );
}
register_deactivation_hook( __FILE__, 'spamshield_wp_deactivate' );

/**
 * Initialize the plugin.
 *
 * @since 0.1.0
 */
function spamshield_wp_run(): void {
	$plugin = SpamShield_WP\Plugin::instance();
	$plugin->run();
}
spamshield_wp_run();
