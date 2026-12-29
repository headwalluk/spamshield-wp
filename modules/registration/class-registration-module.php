<?php
/**
 * Account Registration Module
 *
 * @package SpamShield_WP
 * @since 0.9.0
 */

namespace SpamShield_WP\Modules;

use SpamShield_WP\Flood;
use SpamShield_WP\Module;
use SpamShield_WP\Option_Schema;
use SpamShield_WP\Submission;
use SpamShield_WP\Verdict;

use function SpamShield_WP\is_country_ruled_out;

use const SpamShield_WP\API_KIND_IP;
use const SpamShield_WP\FLOOD_REGISTRATION_BUCKET;
use const SpamShield_WP\FLOOD_REGISTRATION_LIMIT;
use const SpamShield_WP\FLOOD_REGISTRATION_WINDOW;
use const SpamShield_WP\MODULE_API_VERSION;
use const SpamShield_WP\PLUGIN_NAME;
use const SpamShield_WP\SITE_RULE_COUNTRY;
use const SpamShield_WP\SITE_RULE_DATA_CENTRE;
use const SpamShield_WP\VERDICT_REASON_COUNTRY;
use const SpamShield_WP\VERDICT_REASON_DATA_CENTRE;
use const SpamShield_WP\VERDICT_SPAM;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Checks new account sign-ups by the visitor's address, through classify/ip.
 *
 * Covers the WordPress registration form, multisite sign-up and the WooCommerce My Account
 * form. A refused sign-up gets an error on the form, so no account is created. The country
 * and data-centre rules are applied by this module's own spamshield_verdict callback, since
 * they are separate switches from the site-wide ones. Logged-in users are never checked.
 *
 * @since 0.9.0
 */
class Registration_Module extends Module {

	/**
	 * Entry points, sent as context and recorded in Activity.
	 */
	private const ENTRY_POINT_WORDPRESS   = 'wordpress';
	private const ENTRY_POINT_MULTISITE   = 'multisite';
	private const ENTRY_POINT_WOOCOMMERCE = 'woocommerce';
	private const ENTRY_POINT_CUSTOM      = 'custom';

	/**
	 * The error code added to a refused sign-up.
	 */
	private const ERROR_CODE = 'spamshield_registration';

	/**
	 * Get the module id.
	 *
	 * @return string The id.
	 */
	public function get_id(): string {
		return 'registration';
	}

	/**
	 * Get the label.
	 *
	 * @return string The label.
	 */
	public function get_label(): string {
		return _x( 'Account registration', 'settings section heading; new user sign-ups', 'spamshield-wp' );
	}

	/**
	 * Get the switch's label.
	 *
	 * @return string The label.
	 */
	public function get_enabled_label(): string {
		return __( 'Check new account sign-ups', 'spamshield-wp' );
	}

	/**
	 * Get the description.
	 *
	 * @return string The description.
	 */
	public function get_description(): string {
		/* translators: %s is the plugin name, SpamShield */
		return sprintf( __( 'Checks the address of everyone who signs up through the WordPress registration form, multisite sign-up or the WooCommerce My Account form, before the account is created. Addresses %s knows as spam sources are refused. Accounts created at the WooCommerce checkout, or by a logged-in administrator, are not checked.', 'spamshield-wp' ), PLUGIN_NAME );
	}

	/**
	 * Get the module API version.
	 *
	 * @return int The version.
	 */
	public function get_api_version(): int {
		return MODULE_API_VERSION;
	}

	/**
	 * Registration is part of WordPress, so it is always available.
	 *
	 * @return bool True.
	 */
	public function is_host_available(): bool {
		return true;
	}

	/**
	 * Get the API kinds: the address alone, until the API checks registrations.
	 *
	 * @return array<int,string> The kinds.
	 */
	public function get_object_types(): array {
		return array( API_KIND_IP );
	}

	/**
	 * Get the option schema.
	 *
	 * @return array<string,array<string,mixed>> The schema.
	 */
	public function get_option_schema(): array {
		return array(
			'reject_neutral'     => array(
				'type'    => Option_Schema::TYPE_BOOL,
				'default' => false,
				'label'   => __( 'Also refuse sign-ups from addresses that have sent spam recently', 'spamshield-wp' ),
				/* translators: %s is the plugin name, SpamShield */
				'help'    => sprintf( __( 'Off: only addresses %s is sure about are refused, and the rest are listed as uncertain under Activity. On: these are refused too, so some real people sharing an address with a spammer will be turned away.', 'spamshield-wp' ), PLUGIN_NAME ),
			),
			'country_rule'       => array(
				'type'    => Option_Schema::TYPE_BOOL,
				'default' => false,
				'label'   => _x( 'Apply the country rule to new accounts', 'setting switch; the rule accepts or blocks people by country', 'spamshield-wp' ),
				'help'    => __( 'Uses the country rule on the Protection tab. An address whose country is unknown is allowed.', 'spamshield-wp' ),
			),
			'block_data_centres' => array(
				'type'    => Option_Schema::TYPE_BOOL,
				'default' => false,
				'label'   => __( 'Refuse new accounts from data centres (VPNs, proxies and hosting providers)', 'spamshield-wp' ),
				'help'    => __( 'This is separate from the data-centre rule on the Protection tab, which covers messages. Real people using a VPN will be asked to switch it off.', 'spamshield-wp' ),
			),
		);
	}

	/**
	 * Get the legacy plugin's options for the import. The legacy gates had no on/off switch of their own.
	 *
	 * @return array<string,string> Legacy option keys by option name.
	 */
	public function get_legacy_options(): array {
		return array(
			'country_rule'       => 'spam_shield_registration_country_gate',
			'block_data_centres' => 'spam_shield_block_data_centre_registrations',
		);
	}

	/**
	 * Count sign-ups per address under their own bucket and limit.
	 *
	 * @param Submission $submission The submission.
	 * @return Flood|null The counter.
	 */
	public function get_flood( Submission $submission ): ?Flood {
		return new Flood( FLOOD_REGISTRATION_BUCKET, FLOOD_REGISTRATION_LIMIT, FLOOD_REGISTRATION_WINDOW );
	}

	/**
	 * Add the sign-up hooks and the site-rule callback.
	 */
	public function register_hooks(): void {
		add_filter( 'registration_errors', array( $this, 'filter_wordpress_errors' ), 20, 3 );
		add_filter( 'wpmu_validate_user_signup', array( $this, 'filter_multisite_signup' ), 20 );
		add_filter( 'woocommerce_process_registration_errors', array( $this, 'filter_woocommerce_errors' ), 20, 4 );
		add_filter( 'spamshield_verdict', array( $this, 'apply_site_rules' ), 5, 2 );
	}

	/**
	 * Refuse a sign-up through wp-login.php?action=register.
	 *
	 * @param mixed $errors     WordPress's errors so far.
	 * @param mixed $user_login The sanitised username.
	 * @param mixed $user_email The email address.
	 * @return mixed The errors, with this module's when refused.
	 */
	public function filter_wordpress_errors( mixed $errors, mixed $user_login, mixed $user_email ): mixed {
		if ( $errors instanceof \WP_Error ) {
			$this->add_refusal( $errors, $this->as_text( $user_login ), $this->as_text( $user_email ), self::ENTRY_POINT_WORDPRESS );
		}

		return $errors;
	}

	/**
	 * Refuse a multisite sign-up through wp-signup.php.
	 *
	 * @param mixed $signup_result user_name, user_email and errors, from wpmu_validate_user_signup().
	 * @return mixed The result, with this module's error when refused.
	 */
	public function filter_multisite_signup( mixed $signup_result ): mixed {
		if ( is_array( $signup_result ) && ( $signup_result['errors'] ?? null ) instanceof \WP_Error ) {
			$this->add_refusal( $signup_result['errors'], $this->as_text( $signup_result['user_name'] ?? null ), $this->as_text( $signup_result['user_email'] ?? null ), self::ENTRY_POINT_MULTISITE );
		}

		return $signup_result;
	}

	/**
	 * Refuse a WooCommerce My Account sign-up. Accounts created at checkout don't pass through here.
	 *
	 * @param mixed $errors     WooCommerce's errors so far.
	 * @param mixed $user_login The username; may be empty when WooCommerce generates it.
	 * @param mixed $password   The password; not used.
	 * @param mixed $user_email The email address.
	 * @return mixed The errors, with this module's when refused.
	 */
	public function filter_woocommerce_errors( mixed $errors, mixed $user_login, mixed $password, mixed $user_email ): mixed {
		if ( $errors instanceof \WP_Error ) {
			$this->add_refusal( $errors, $this->as_text( $user_login ), $this->as_text( $user_email ), self::ENTRY_POINT_WOOCOMMERCE );
		}

		return $errors;
	}

	/**
	 * Check a sign-up from a custom form, for spamshield_is_registration_allowed().
	 *
	 * @param string $user_login The username.
	 * @param string $user_email The email address.
	 * @param string $ip         The address to check; empty for the visitor's.
	 * @return bool True when the sign-up may go ahead.
	 */
	public function is_allowed( string $user_login, string $user_email, string $ip = '' ): bool {
		$is_allowed = true;

		if ( ! is_user_logged_in() ) {
			$is_allowed = ! $this->is_refused( $this->check( $this->build_submission( $user_login, $user_email, self::ENTRY_POINT_CUSTOM, $ip ) ) );
		}

		return $is_allowed;
	}

	/**
	 * Apply this module's country and data-centre switches to its own checked verdicts.
	 *
	 * @param mixed $verdict    The verdict so far.
	 * @param mixed $submission The submission.
	 * @return mixed The verdict, refused when a switched-on rule matches.
	 */
	public function apply_site_rules( mixed $verdict, mixed $submission ): mixed {
		if ( ! $verdict instanceof Verdict || ! $submission instanceof Submission || $this->get_id() !== $submission->get_module_id() || ! $verdict->is_checked() ) {
			return $verdict;
		}

		$client_profile = $verdict->get_client() ?? array();
		$is_data_centre = true === ( $client_profile['isDataCenter'] ?? null ) && true !== ( $client_profile['isAlwaysAllowed'] ?? null );

		if ( true === $this->get_option( 'country_rule' ) && is_country_ruled_out( $verdict->get_client_field( 'country' ) ) ) {
			$verdict = $verdict->with_site_rule( SITE_RULE_COUNTRY );
			$verdict = $verdict->is_spam() ? $verdict : $verdict->with_verdict( VERDICT_SPAM, VERDICT_REASON_COUNTRY );
		}

		if ( $is_data_centre && true === $this->get_option( 'block_data_centres' ) ) {
			$verdict = $verdict->with_site_rule( SITE_RULE_DATA_CENTRE );
			$verdict = $verdict->is_spam() ? $verdict : $verdict->with_verdict( VERDICT_SPAM, VERDICT_REASON_DATA_CENTRE );
		}

		return $verdict;
	}

	/**
	 * Check a sign-up and add the refusal to its errors. A sign-up already refused isn't checked.
	 *
	 * @param \WP_Error $errors      The form's errors.
	 * @param string    $user_login  The username.
	 * @param string    $user_email  The email address.
	 * @param string    $entry_point One of the ENTRY_POINT_* values.
	 */
	private function add_refusal( \WP_Error $errors, string $user_login, string $user_email, string $entry_point ): void {
		if ( $errors->has_errors() || is_user_logged_in() ) {
			return;
		}

		$verdict = $this->check( $this->build_submission( $user_login, $user_email, $entry_point ) );

		if ( $this->is_refused( $verdict, $entry_point ) ) {
			$errors->add( self::ERROR_CODE, $this->get_refusal_message( $verdict ) );
		}
	}

	/**
	 * Decide whether a verdict refuses the sign-up, and record the block when it does.
	 *
	 * @param Verdict $verdict     The verdict.
	 * @param string  $entry_point One of the ENTRY_POINT_* values.
	 * @return bool True when refused.
	 */
	private function is_refused( Verdict $verdict, string $entry_point = self::ENTRY_POINT_CUSTOM ): bool {
		$is_refused = $verdict->is_spam() || ( $verdict->is_neutral() && true === $this->get_option( 'reject_neutral' ) );

		if ( $is_refused ) {
			$this->log_block( $verdict, array( 'entry' => $entry_point ) );
		}

		return $is_refused;
	}

	/**
	 * Get the message shown on a refused sign-up form.
	 *
	 * @param Verdict $verdict The refusing verdict.
	 * @return string The message, plain text.
	 */
	private function get_refusal_message( Verdict $verdict ): string {
		$refusal_message = in_array( SITE_RULE_DATA_CENTRE, $verdict->get_site_rules(), true )
			? __( 'We could not create your account from your current network. If you are using a VPN or proxy, please switch it off and try again.', 'spamshield-wp' )
			: __( 'Sorry, we are not able to accept new accounts from your network or location.', 'spamshield-wp' );

		/**
		 * Filter the message shown when SpamShield refuses a new account.
		 *
		 * @since 0.9.0
		 *
		 * @param string  $refusal_message The message, plain text.
		 * @param Verdict $verdict         The refusing verdict; get_site_rules() names any site rule.
		 */
		$filtered_message = apply_filters( 'spamshield_registration_refusal_message', $refusal_message, $verdict );

		return is_string( $filtered_message ) && '' !== $filtered_message ? $filtered_message : $refusal_message;
	}

	/**
	 * Map a sign-up onto an ip Submission, with the username and email kept for Activity.
	 *
	 * @param string $user_login  The username.
	 * @param string $user_email  The email address.
	 * @param string $entry_point One of the ENTRY_POINT_* values.
	 * @param string $ip          The address to check; empty for the visitor's.
	 * @return Submission The submission.
	 */
	private function build_submission( string $user_login, string $user_email, string $entry_point, string $ip = '' ): Submission {
		return new Submission(
			object_type: API_KIND_IP,
			reference: sprintf( 'registration-%s-%s', $entry_point, strtolower( wp_generate_password( 12, false ) ) ),
			author: array(
				'name'  => $user_login,
				'email' => $user_email,
			),
			context: array( 'entryPoint' => $entry_point ),
			ip: '' !== $ip ? $ip : null
		);
	}

	/**
	 * Read a hook argument as a trimmed string.
	 *
	 * @param mixed $raw_value The value.
	 * @return string The string, or empty for a non-scalar.
	 */
	private function as_text( mixed $raw_value ): string {
		return is_scalar( $raw_value ) ? trim( (string) $raw_value ) : '';
	}
}
