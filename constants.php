<?php
/**
 * Plugin Constants
 *
 * @package SpamShield_WP
 * @since 0.1.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Product names, passed into UI strings as placeholders so they are never translated.
 *
 * PLUGIN_NAME is this plugin and the service; LEGACY_PLUGIN_NAME is the older plugin's display name.
 *
 * @since 0.9.0
 */
const PLUGIN_NAME        = 'SpamShield';
const LEGACY_PLUGIN_NAME = 'Spam Shield';

/**
 * Prefixes shared by every option and transient the plugin stores.
 *
 * Clean-up finds keys by prefix, so a new key is covered as long as it uses one.
 *
 * @since 0.1.0
 */
const OPTION_PREFIX    = 'spamshield_';
const TRANSIENT_PREFIX = 'spamshield_';

/**
 * Options.
 *
 * @since 0.1.0
 */
const OPTION_VERSION                  = 'spamshield_version';
const OPTION_DELETE_DATA_ON_UNINSTALL = 'spamshield_delete_data_on_uninstall';
const OPTION_API_HEALTH               = 'spamshield_api_health';
const OPTION_API_BASE_URL             = 'spamshield_api_base_url';
const OPTION_API_KEY                  = 'spamshield_api_key';
const OPTION_TRUSTED_PROXY_HEADER     = 'spamshield_trusted_proxy_header';
const OPTION_TRUSTED_PROXY_RANGES     = 'spamshield_trusted_proxy_ranges';
const OPTION_NEUTRAL_SUBJECT_PREFIX   = 'spamshield_neutral_subject_prefix';
const OPTION_COUNTRY_RULE_MODE        = 'spamshield_country_rule_mode';
const OPTION_COUNTRY_RULE_CODES       = 'spamshield_country_rule_codes';
const OPTION_SCRIPT_RULE              = 'spamshield_script_rule';
const OPTION_BLOCK_DATA_CENTRES       = 'spamshield_block_data_centres';
const OPTION_LEGACY_IMPORT            = 'spamshield_legacy_import';
const OPTION_ACTIVITY_RETENTION_DAYS  = 'spamshield_activity_retention_days';
const OPTION_DASHBOARD_WIDGET         = 'spamshield_dashboard_widget';
const OPTION_DB_VERSION               = 'spamshield_db_version';
const OPTION_ABILITIES_ENABLED        = 'spamshield_abilities_enabled';

/**
 * Transients.
 *
 * @since 0.2.0
 */
const TRANSIENT_API_CAPABILITIES = 'spamshield_api_capabilities';
const TRANSIENT_API_BACKOFF      = 'spamshield_api_backoff';
const TRANSIENT_IP_PREFIX        = 'spamshield_ip_';
const TRANSIENT_API_PREFIX       = 'spamshield_api_';
const TRANSIENT_FLOOD_PREFIX     = 'spamshield_flood_';

/**
 * Constants a site operator may define in wp-config.php.
 *
 * Read only by the getters in functions-private.php.
 *
 * @since 0.1.0
 */
const CONFIG_API_KEY      = 'SPAMSHIELD_API_KEY';
const CONFIG_API_BASE_URL = 'SPAMSHIELD_API_BASE_URL';
const CONFIG_LOG_LEVEL    = 'SPAMSHIELD_LOG_LEVEL';

/**
 * SpamShield API.
 *
 * @since 0.1.0
 */
const DEFAULT_API_BASE_URL        = 'https://api.spamshield.cloud';
const API_PATH_PREFIX             = '/v3';
const API_KEY_PATTERN             = '/^ss_[A-Za-z0-9]{40}$/';
const LEGACY_API_KEY_PATTERN      = '/^[A-Za-z0-9]{32}$/';
const API_TIMEOUT_SECONDS         = 7;
const API_CAPABILITIES_CACHE_SECS = HOUR_IN_SECONDS;
const API_DEFAULT_BACKOFF_SECS    = 60;
const API_MAX_BACKOFF_SECS        = DAY_IN_SECONDS;
const API_CAPABILITIES_RETRY_SECS = 5 * MINUTE_IN_SECONDS;

/**
 * The GitHub repository the updater reads releases from.
 *
 * @since 3.0.0
 */
const UPDATER_GITHUB_REPO = 'headwalluk/spamshield-wp';

/**
 * How long a reputation lookup on the checkout path waits: a slow API costs a shopper seconds
 * at the worst moment, and the check fails open.
 *
 * @since 0.11.0
 */
const CHECKOUT_API_TIMEOUT_SECONDS = 3;

/**
 * IP reputation: classify/ip answers may be cached for 300 seconds (its max-age).
 *
 * @since 0.3.0
 */
const IP_REPUTATION_CACHE_SECS = 5 * MINUTE_IN_SECONDS;
const IP_REPUTATION_BATCH_MAX  = 100;

/**
 * API kinds: the object types the API classifies. Used verbatim as Submission object types.
 *
 * @since 0.2.0
 */
const API_KIND_CONTACT_MESSAGE = 'contact-message';
const API_KIND_COMMENT         = 'comment';
const API_KIND_FORUM_POST      = 'forum-post';
const API_KIND_IP              = 'ip';

/**
 * Kinds whose request body takes policy.countryRestriction and policy.scriptRestriction.
 *
 * @since 0.4.0
 */
const API_KINDS_WITH_POLICY = array( API_KIND_CONTACT_MESSAGE, API_KIND_COMMENT, API_KIND_FORUM_POST );

/**
 * API problem types: the last segment of an RFC 9457 problem's type URI.
 *
 * @since 0.2.0
 */
const API_PROBLEM_VALIDATION          = 'validation';
const API_PROBLEM_MISSING_CREDENTIALS = 'missing-credentials';
const API_PROBLEM_INVALID_CREDENTIALS = 'invalid-credentials';
const API_PROBLEM_INSUFFICIENT_SCOPE  = 'insufficient-scope';
const API_PROBLEM_SOURCE_NOT_ALLOWED  = 'source-not-allowed';
const API_PROBLEM_ACCOUNT_ON_HOLD     = 'account-on-hold';
const API_PROBLEM_ACCOUNT_BLOCKED     = 'account-blocked';
const API_PROBLEM_PAYLOAD_TOO_LARGE   = 'payload-too-large';
const API_PROBLEM_UNSUPPORTED_MEDIA   = 'unsupported-media-type';
const API_PROBLEM_QUOTA_EXHAUSTED     = 'quota-exhausted';
const API_PROBLEM_INTERNAL            = 'internal';
const API_PROBLEM_UNAVAILABLE         = 'unavailable';
const API_PROBLEM_KIND_DISABLED       = 'kind-disabled';
const API_PROBLEM_UNKNOWN             = 'unknown';

/**
 * Log levels, mapped to their severity. A message is written when its severity is
 * at or below the configured threshold's.
 *
 * @since 0.1.0
 */
const LOG_LEVEL_ERROR   = 'error';
const LOG_LEVEL_WARNING = 'warning';
const LOG_LEVEL_INFO    = 'info';
const LOG_LEVEL_DEBUG   = 'debug';

const LOG_LEVEL_SEVERITIES = array(
	LOG_LEVEL_ERROR   => 1,
	LOG_LEVEL_WARNING => 2,
	LOG_LEVEL_INFO    => 3,
	LOG_LEVEL_DEBUG   => 4,
);

const LOG_TAG = 'SpamShield_WP';

/**
 * The old Spam Shield plugin (spam-shield, 2.x). While it is active this plugin
 * stays passive, so no submission is checked twice.
 *
 * @since 0.1.0
 */
const LEGACY_PLUGIN_VERSION_CONSTANT = 'PP_SPS_VERSION';
const LEGACY_PLUGIN_CLASS            = 'Spam_Shield\Plugin';
const LEGACY_PLUGIN_BASENAME         = 'spam-shield/spam-shield.php';

/**
 * Visitor IP resolution. Cloudflare's published ranges, checked 2026-11-15 against
 * https://www.cloudflare.com/ips/ and filterable with spamshield_cloudflare_ip_ranges.
 *
 * @since 0.3.0
 */
const CLOUDFLARE_IP_SERVER_KEY = 'HTTP_CF_CONNECTING_IP';
const CLOUDFLARE_IP_RANGES     = array(
	'173.245.48.0/20',
	'103.21.244.0/22',
	'103.22.200.0/22',
	'103.31.4.0/22',
	'141.101.64.0/18',
	'108.162.192.0/18',
	'190.93.240.0/20',
	'188.114.96.0/20',
	'197.234.240.0/22',
	'198.41.128.0/17',
	'162.158.0.0/15',
	'104.16.0.0/13',
	'104.24.0.0/14',
	'172.64.0.0/13',
	'131.0.72.0/22',
	'2400:cb00::/32',
	'2606:4700::/32',
	'2803:f800::/32',
	'2405:b500::/32',
	'2405:8100::/32',
	'2a06:98c0::/29',
	'2c0f:f248::/32',
);

const IP_SOURCE_REMOTE_ADDR   = 'remote-addr';
const IP_SOURCE_CLOUDFLARE    = 'cloudflare';
const IP_SOURCE_TRUSTED_PROXY = 'trusted-proxy';
const IP_SOURCE_NONE          = 'none';

const IP_WARNING_NONE                  = '';
const IP_WARNING_INVALID_REMOTE_ADDR   = 'invalid-remote-addr';
const IP_WARNING_PRIVATE_REMOTE_ADDR   = 'private-remote-addr';
const IP_WARNING_CLOUDFLARE_NO_HEADER  = 'cloudflare-without-header';
const IP_WARNING_PROXY_HEADER_UNUSABLE = 'proxy-header-unusable';

/**
 * Verdicts. none means not checked, or the check failed: modules treat it as ham.
 *
 * @since 0.3.0
 */
const VERDICT_HAM     = 'ham';
const VERDICT_NEUTRAL = 'neutral';
const VERDICT_SPAM    = 'spam';
const VERDICT_NONE    = 'none';
const VERDICTS        = array( VERDICT_HAM, VERDICT_NEUTRAL, VERDICT_SPAM, VERDICT_NONE );

const VERDICT_REASON_API              = 'api';
const VERDICT_REASON_INACTIVE         = 'inactive';
const VERDICT_REASON_KIND_UNAVAILABLE = 'kind-unavailable';
const VERDICT_REASON_MALFORMED        = 'malformed-verdict';
const VERDICT_REASON_FILTERED         = 'filtered';
const VERDICT_REASON_DATA_CENTRE      = 'data-centre';
const VERDICT_REASON_FLOOD            = 'flood';
const VERDICT_REASON_COUNTRY          = 'country';
const VERDICT_REASON_NO_ADDRESS       = 'no-address';
const VERDICT_REASON_NO_TEXT          = 'no-text';
const VERDICT_REASON_FAILED_ORDERS    = 'failed-orders';

/**
 * Site rules: the site-wide policies a verdict can record as having matched.
 *
 * @since 0.4.0
 */
const SITE_RULE_COUNTRY     = 'country';
const SITE_RULE_DATA_CENTRE = 'data-centre';

/**
 * Site-wide policy values. A script rule's threshold is the share of letters in that script
 * at which the API scores the message as spam.
 *
 * @since 0.4.0
 */
const COUNTRY_RULE_OFF        = 'off';
const COUNTRY_RULE_BLOCK_LIST = 'block-list';
const COUNTRY_RULE_ALLOW_LIST = 'allow-list';

const SCRIPT_RULE_OFF       = 'off';
const SCRIPT_RULE_NON_LATIN = 'non-latin';
const SCRIPT_RULE_CYRILLIC  = 'cyrillic';
const SCRIPT_RULE_API_NAMES = array(
	SCRIPT_RULE_NON_LATIN => 'nonLatin',
	SCRIPT_RULE_CYRILLIC  => 'cyrillic',
);
const SCRIPT_RULE_THRESHOLD = 0.2;
const COUNTRY_CODE_PATTERN  = '/^[A-Z]{2}$/';

/**
 * Request limits, kept under the API's per-kind body limits (100 KB for contact-message).
 *
 * @since 0.3.0
 */
const CONTENT_BODY_MAX_BYTES   = 90000;
const USER_AGENT_MAX_LENGTH    = 1024;
const ACCEPT_LANGUAGE_MAX_LEN  = 256;
const REFERENCE_MAX_LENGTH     = 128;
const NEUTRAL_PREFIX_MAX_CHARS = 64;

/**
 * Modules. MODULE_API_VERSION goes up only on a breaking change to the module contract;
 * core accepts modules written against MODULE_API_VERSION_MIN to MODULE_API_VERSION.
 *
 * @since 0.3.0
 */
const MODULE_API_VERSION     = 1;
const MODULE_API_VERSION_MIN = 1;
const MODULE_ID_PATTERN      = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
const CORE_MODULE_IDS        = array( 'contact-form-7', 'generateblocks-forms', 'wp-comments', 'asgaros-forum', 'fluent-forms', 'ninja-forms', 'kadence-blocks', 'wpforms', 'gravity-forms', 'forminator', 'elementor-pro', 'beaver-builder', 'spectra', 'registration', 'woocommerce' );

const MODULE_STATUS_ACTIVE           = 'active';
const MODULE_STATUS_PASSIVE          = 'passive';
const MODULE_STATUS_HOST_MISSING     = 'host-missing';
const MODULE_STATUS_DISABLED         = 'disabled';
const MODULE_STATUS_KIND_UNAVAILABLE = 'kind-unavailable';
const MODULE_STATUS_FAILED           = 'failed';

const OPTION_MODULE_FAILURES = 'spamshield_module_failures';

const BLOCK_LOG_MARKER = 'SpamShield BLOCK';

/**
 * Comment meta written by the wp-comments module. Uninstall deletes it by these keys.
 *
 * @since 0.8.0
 */
const META_COMMENT_CLASSIFICATION_ID = 'spamshield_classification_id';
const META_COMMENT_ACTIVITY_ID       = 'spamshield_activity_id';
const COMMENT_META_KEYS              = array( META_COMMENT_CLASSIFICATION_ID, META_COMMENT_ACTIVITY_ID );

/**
 * Ninja Forms submission meta written by the ninja-forms module, through Ninja's extra values.
 * Holds the verdict and the activity id. Uninstall deletes it by this key.
 *
 * @since 0.8.0
 */
const META_NINJA_FORMS_CHECK = 'spamshield_check';

/**
 * Gravity Forms entry meta written by the gravity-forms module: the verdict of a message delivered
 * as neutral, which its notifications read in a later request. Uninstall deletes it by this key.
 *
 * @since 3.1.0
 */
const META_GRAVITY_FORMS_VERDICT = 'spamshield_verdict';

/**
 * WooCommerce order meta written by the woocommerce module: the visitor's address as core
 * resolved it, which the failed-order limit counts (WooCommerce's own customer_ip_address
 * believes X-Forwarded-For from anyone). Uninstall deletes it by this key.
 *
 * @since 0.11.0
 */
const META_ORDER_IP = '_spamshield_ip';

/**
 * The direct-email offer: the key a module adds to its host's response for a refused message,
 * read by the module's script, and the longest subject it suggests.
 *
 * @since 0.4.0
 */
const DIRECT_EMAIL_RESPONSE_KEY      = 'spamshieldDirectEmail';
const DIRECT_EMAIL_SUBJECT_MAX_CHARS = 200;
const DIRECT_EMAIL_BODY_MAX_CHARS    = 1500;

/**
 * Flood protection: the most submissions one address may make per window, by API kind, before
 * the rest are refused without an API call. A blocked address stays blocked until it has been
 * quiet for a whole window.
 *
 * @since 0.6.0
 */
const FLOOD_DEFAULT_LIMIT       = 5;
const FLOOD_DEFAULT_WINDOW_SECS = 15 * MINUTE_IN_SECONDS;
const FLOOD_LIMITS_BY_KIND      = array(
	API_KIND_CONTACT_MESSAGE => array( 5, 15 * MINUTE_IN_SECONDS ),
	API_KIND_COMMENT         => array( 5, 15 * MINUTE_IN_SECONDS ),
	API_KIND_FORUM_POST      => array( 10, 15 * MINUTE_IN_SECONDS ),
);
const FLOOD_REGISTRATION_BUCKET = 'registration';
const FLOOD_REGISTRATION_LIMIT  = 3;
const FLOOD_REGISTRATION_WINDOW = HOUR_IN_SECONDS;

/**
 * Flood counting: the database lock that makes one address's check-and-count atomic, and how
 * long a request waits for it. MySQL lock names are server-wide and at most 64 characters.
 *
 * @since 0.10.0
 */
const FLOOD_LOCK_PREFIX       = 'spamshield_flood_';
const FLOOD_LOCK_TIMEOUT_SECS = 2;

/**
 * The activity log: its table, schema version, outcomes, retention bounds and daily prune.
 *
 * @since 0.6.0
 */
const ACTIVITY_TABLE_SUFFIX       = 'spamshield_activity';
const ACTIVITY_DB_VERSION         = 1;
const ACTIVITY_OUTCOME_BLOCKED    = 'blocked';
const ACTIVITY_OUTCOME_ALLOWED    = 'allowed';
const ACTIVITY_MAX_ROWS           = 10000;
const ACTIVITY_RETENTION_MIN_DAYS = 1;
const ACTIVITY_RETENTION_MAX_DAYS = 365;
const ACTIVITY_PRUNE_HOOK         = 'spamshield_prune_activity';
const ACTIVITY_EXCERPT_CHARS      = 140;
const ACTIVITY_PER_PAGE_OPTION    = 'spamshield_activity_per_page';
const ACTIVITY_DEFAULT_PER_PAGE   = 20;
const ACTION_DELETE_ACTIVITY      = 'spamshield_delete_activity';

/**
 * Admin menu: the top-level SpamShield menu opens on Activity.
 *
 * @since 0.6.0
 */
const ADMIN_MENU_SLUG     = 'spamshield';
const ACTIVITY_PAGE_SLUG  = 'spamshield';
const DASHBOARD_WIDGET_ID = 'spamshield_dashboard';
const DASHBOARD_DAYS      = 14;
const DASHBOARD_TILE_DAYS = 7;
const DASHBOARD_RECENT    = 5;

/**
 * Settings page.
 *
 * @since 0.3.0
 */
const SETTINGS_PAGE_SLUG         = 'spamshield-settings';
const SETTINGS_CAPABILITY        = 'manage_options';
const SETTINGS_TAB_GENERAL       = 'general';
const SETTINGS_TAB_PROTECTION    = 'protection';
const SETTINGS_TAB_MODULES       = 'modules';
const SETTINGS_TAB_ADVANCED      = 'advanced';
const SETTINGS_GROUP_PREFIX      = 'spamshield_settings_';
const ACTION_TEST_CONNECTION     = 'spamshield_test_connection';
const ACTION_DELETE_STORED_KEY   = 'spamshield_delete_stored_api_key';
const TRANSIENT_CONNECTION_TEST  = 'spamshield_api_connection_test_';
const CONNECTION_TEST_TTL_SECS   = 2 * MINUTE_IN_SECONDS;
const TRANSIENT_QUOTA_REFRESH    = 'spamshield_api_quota_refresh';
const QUOTA_REFRESH_AFTER_SECS   = HOUR_IN_SECONDS;
const QUOTA_REFRESH_TIMEOUT_SECS = 3;

/**
 * Abilities API: the category and ability names, which are public contracts, and the core settings
 * an agent can read but not change. See docs/developers/abilities.md.
 *
 * @since 3.2.0
 */
const ABILITY_CATEGORY           = 'spamshield';
const ABILITY_GET_STATUS         = 'spamshield/get-status';
const ABILITY_GET_SETTINGS       = 'spamshield/get-settings';
const ABILITY_UPDATE_SETTINGS    = 'spamshield/update-settings';
const ABILITY_SET_API_KEY        = 'spamshield/set-api-key';
const ABILITY_TEST_CONNECTION    = 'spamshield/test-connection';
const ABILITY_TEST_MESSAGE       = 'spamshield/test-message';
const ABILITY_ACTIVITY_SUMMARY   = 'spamshield/get-activity-summary';
const ABILITY_READ_ONLY_SETTINGS = array( OPTION_API_BASE_URL, OPTION_ABILITIES_ENABLED, OPTION_DELETE_DATA_ON_UNINSTALL );

/**
 * Test messages: the longest one, and its sender's address. That is TEST-NET-2, reserved for
 * documentation, so a spam verdict is never recorded against a real address.
 *
 * @since 3.2.0
 */
const TEST_MESSAGE_IP        = '198.51.100.23';
const TEST_MESSAGE_MAX_CHARS = 5000;

/**
 * Defaults.
 *
 * @since 0.1.0
 */
const DEFAULT_DELETE_DATA_ON_UNINSTALL = false;
const DEFAULT_TRUSTED_PROXY_HEADER     = '';
const DEFAULT_TRUSTED_PROXY_RANGES     = '';
const DEFAULT_NEUTRAL_SUBJECT_PREFIX   = '[Please check]';
const DEFAULT_COUNTRY_RULE_MODE        = COUNTRY_RULE_OFF;
const DEFAULT_COUNTRY_RULE_CODES       = '';
const DEFAULT_SCRIPT_RULE              = SCRIPT_RULE_OFF;
const DEFAULT_BLOCK_DATA_CENTRES       = false;
const DEFAULT_ACTIVITY_RETENTION_DAYS  = 30;
const DEFAULT_DASHBOARD_WIDGET         = true;
const DEFAULT_ABILITIES_ENABLED        = true;

/**
 * The legacy spam-shield plugin's options, read once by Legacy_Import and never written.
 *
 * @since 0.4.0
 */
const LEGACY_OPTION_COUNTRY_RULE_ON    = 'spam_shield_restrict_countries_on';
const LEGACY_OPTION_COUNTRY_RULE_MODE  = 'spam_shield_restrict_countries_mode';
const LEGACY_OPTION_COUNTRY_RULE_CODES = 'spam_shield_restrict_countries';
const LEGACY_OPTION_SCRIPT_RULE        = 'spam_shield_language_checker_mode';
const LEGACY_OPTION_BLOCK_DATA_CENTRES = 'spam_shield_block_data_centres';
