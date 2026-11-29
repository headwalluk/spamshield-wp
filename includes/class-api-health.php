<?php
/**
 * API Health
 *
 * @package SpamShield_WP
 * @since 0.2.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * The durable record of how API calls are going, read by admin notices and Site Health.
 *
 * @since 0.2.0
 */
class Api_Health {

	/**
	 * Record one API result. Results the plugin chose not to send are not recorded.
	 *
	 * A keyed call refused for its key (a problem answer, or no key) stays failing until a
	 * keyed call succeeds: a keyless success shows only that the server is reachable.
	 *
	 * @param Api_Result $api_result The result.
	 * @param bool       $is_keyed   Whether the call needed the API key.
	 */
	public static function record( Api_Result $api_result, bool $is_keyed ): void {
		if ( Api_Result::KIND_NOT_SENT === $api_result->get_kind() ) {
			return;
		}

		$health_record = self::get();
		$current_time  = time();

		if ( $api_result->is_success() && ( $is_keyed || ! $health_record['is_key_failure_pending'] ) ) {
			$health_record['last_success_at']        = $current_time;
			$health_record['consecutive_failures']   = 0;
			$health_record['is_key_failure_pending'] = false;
		} elseif ( $api_result->is_success() ) {
			// Keyless success while a keyed call is refused: reachable, still failing.
			$health_record['last_success_at'] = $current_time;
		} else {
			$health_record['last_failure_at']      = $current_time;
			$health_record['last_failure_code']    = $api_result->get_failure_code();
			$health_record['last_failure_reason']  = $api_result->get_problem_reason();
			$health_record['last_failure_message'] = $api_result->describe();
			++$health_record['consecutive_failures'];

			if ( $is_keyed && in_array( $api_result->get_kind(), array( Api_Result::KIND_PROBLEM, Api_Result::KIND_NOT_CONFIGURED ), true ) ) {
				$health_record['is_key_failure_pending'] = true;
			}
		}

		// Errors and unmetered accounts send no RateLimit headers; keep the last known value.
		if ( null !== $api_result->get_rate_limit_remaining() ) {
			$health_record['rate_limit_remaining']  = $api_result->get_rate_limit_remaining();
			$health_record['rate_limit_checked_at'] = $current_time;
		}

		update_option( OPTION_API_HEALTH, $health_record, false );
	}

	/**
	 * Get the health record, with every field present.
	 *
	 * @return array{last_success_at:?int,last_failure_at:?int,last_failure_code:string,last_failure_reason:?string,last_failure_message:string,consecutive_failures:int,rate_limit_remaining:?int,rate_limit_checked_at:?int,is_key_failure_pending:bool} The record.
	 */
	public static function get(): array {
		$stored_record = get_option( OPTION_API_HEALTH, array() );
		$stored_record = is_array( $stored_record ) ? $stored_record : array();

		return array(
			'last_success_at'        => isset( $stored_record['last_success_at'] ) ? (int) $stored_record['last_success_at'] : null,
			'last_failure_at'        => isset( $stored_record['last_failure_at'] ) ? (int) $stored_record['last_failure_at'] : null,
			'last_failure_code'      => (string) ( $stored_record['last_failure_code'] ?? '' ),
			'last_failure_reason'    => isset( $stored_record['last_failure_reason'] ) ? (string) $stored_record['last_failure_reason'] : null,
			'last_failure_message'   => (string) ( $stored_record['last_failure_message'] ?? '' ),
			'consecutive_failures'   => (int) ( $stored_record['consecutive_failures'] ?? 0 ),
			'rate_limit_remaining'   => isset( $stored_record['rate_limit_remaining'] ) ? (int) $stored_record['rate_limit_remaining'] : null,
			'rate_limit_checked_at'  => isset( $stored_record['rate_limit_checked_at'] ) ? (int) $stored_record['rate_limit_checked_at'] : null,
			'is_key_failure_pending' => ! empty( $stored_record['is_key_failure_pending'] ),
		);
	}

	/**
	 * Check whether the most recent recorded call failed.
	 *
	 * @return bool True when there is at least one failure since the last success.
	 */
	public static function is_failing(): bool {
		return self::get()['consecutive_failures'] > 0;
	}

	/**
	 * Get an admin-facing explanation of the last failure, from its code and reason.
	 *
	 * @return string Translated sentence; empty when not failing.
	 */
	public static function get_failure_explanation(): string {
		$health_record = self::get();
		$explanation   = '';

		if ( $health_record['consecutive_failures'] > 0 ) {
			$explanation = self::explain_failure_code( $health_record['last_failure_code'], $health_record['last_failure_reason'] );
		}

		return $explanation;
	}

	/**
	 * Map a failure code and reason onto a translated sentence.
	 *
	 * @param string      $failure_code   A problem type or an Api_Result kind.
	 * @param string|null $failure_reason The problem's reason, if any.
	 * @return string The sentence.
	 */
	public static function explain_failure_code( string $failure_code, ?string $failure_reason ): string {
		$credential_explanations = array(
			'malformed'        => __( 'The API key is not in the right format. Check it was copied in full.', 'spamshield-wp' ),
			/* translators: %1$s is the plugin name, SpamShield */
			'legacy-key'       => sprintf( __( 'The API key is an old-style key, which this version of %1$s cannot use. Create a new key in your %1$s account.', 'spamshield-wp' ), PLUGIN_NAME ),
			'unknown'          => __( 'The API key was not recognised. Check it was copied in full.', 'spamshield-wp' ),
			/* translators: %s is the plugin name, SpamShield */
			'revoked'          => sprintf( __( 'The API key has been revoked. Create a new key in your %s account.', 'spamshield-wp' ), PLUGIN_NAME ),
			/* translators: %s is the plugin name, SpamShield */
			'account-inactive' => sprintf( __( 'The %s account for this API key is not active.', 'spamshield-wp' ), PLUGIN_NAME ),
		);

		$code_explanations = array(
			/* translators: %s is the plugin name, SpamShield */
			Api_Result::KIND_NOT_CONFIGURED  => sprintf( __( 'No API key is configured. Enter it in %s, Settings, or add SPAMSHIELD_API_KEY to wp-config.php.', 'spamshield-wp' ), PLUGIN_NAME ),
			/* translators: 1: the plugin name, SpamShield, 2: the name of a wp-config.php constant */
			Api_Result::KIND_BAD_BASE_URL    => sprintf( __( 'The %1$s API server URL is not valid, so nothing is being sent to it. It must be an https address with no path, such as https://api.spamshield.cloud. Check %2$s in wp-config.php and the API server setting.', 'spamshield-wp' ), PLUGIN_NAME, CONFIG_API_BASE_URL ),
			/* translators: %s is the plugin name, SpamShield */
			Api_Result::KIND_TRANSPORT_ERROR => sprintf( __( 'The %s API server could not be reached.', 'spamshield-wp' ), PLUGIN_NAME ),
			/* translators: %s is the plugin name, SpamShield */
			Api_Result::KIND_MALFORMED       => sprintf( __( 'The %s API server sent a response that was not from the API. Check the API server URL.', 'spamshield-wp' ), PLUGIN_NAME ),
			/* translators: %s is the plugin name, SpamShield */
			Api_Result::KIND_NOT_SENT        => sprintf( __( 'The check was not sent, usually because today\'s %s quota is used up. Checks resume when it resets.', 'spamshield-wp' ), PLUGIN_NAME ),
			API_PROBLEM_MISSING_CREDENTIALS  => __( 'The API key was not sent.', 'spamshield-wp' ),
			API_PROBLEM_INVALID_CREDENTIALS  => __( 'The API key is wrong, or has been revoked.', 'spamshield-wp' ),
			API_PROBLEM_INSUFFICIENT_SCOPE   => __( 'The API key is not allowed to classify messages. It needs the classify scope.', 'spamshield-wp' ),
			API_PROBLEM_SOURCE_NOT_ALLOWED   => __( 'The API key cannot be used from this server\'s network.', 'spamshield-wp' ),
			/* translators: %s is the plugin name, SpamShield */
			API_PROBLEM_ACCOUNT_ON_HOLD      => sprintf( __( 'The %s account is on hold.', 'spamshield-wp' ), PLUGIN_NAME ),
			/* translators: %s is the plugin name, SpamShield */
			API_PROBLEM_ACCOUNT_BLOCKED      => sprintf( __( 'The %s account is blocked.', 'spamshield-wp' ), PLUGIN_NAME ),
			/* translators: %s is the plugin name, SpamShield */
			API_PROBLEM_QUOTA_EXHAUSTED      => sprintf( __( 'Today\'s %s quota is used up. Checks resume when it resets.', 'spamshield-wp' ), PLUGIN_NAME ),
			/* translators: %s is the plugin name, SpamShield */
			API_PROBLEM_KIND_DISABLED        => sprintf( __( 'The %s server has switched off checks of this type.', 'spamshield-wp' ), PLUGIN_NAME ),
			/* translators: %s is the plugin name, SpamShield */
			API_PROBLEM_VALIDATION           => sprintf( __( '%s sent the API a request it could not accept. This is a plugin bug; the PHP error log has the details.', 'spamshield-wp' ), PLUGIN_NAME ),
			/* translators: %s is the plugin name, SpamShield */
			API_PROBLEM_UNSUPPORTED_MEDIA    => sprintf( __( '%s sent the API a request it could not accept. This is a plugin bug; the PHP error log has the details.', 'spamshield-wp' ), PLUGIN_NAME ),
			API_PROBLEM_PAYLOAD_TOO_LARGE    => __( 'A submission was too large for the API to check.', 'spamshield-wp' ),
			/* translators: %s is the plugin name, SpamShield */
			API_PROBLEM_INTERNAL             => sprintf( __( 'The %s API server had an internal error.', 'spamshield-wp' ), PLUGIN_NAME ),
			/* translators: %s is the plugin name, SpamShield */
			API_PROBLEM_UNAVAILABLE          => sprintf( __( 'The %s API server is temporarily unavailable.', 'spamshield-wp' ), PLUGIN_NAME ),
		);

		/* translators: %s is the plugin name, SpamShield */
		$explanation = sprintf( __( 'The %s API returned an error. The PHP error log has the details.', 'spamshield-wp' ), PLUGIN_NAME );

		if ( API_PROBLEM_INVALID_CREDENTIALS === $failure_code && isset( $credential_explanations[ (string) $failure_reason ] ) ) {
			$explanation = $credential_explanations[ (string) $failure_reason ];
		} elseif ( isset( $code_explanations[ $failure_code ] ) ) {
			$explanation = $code_explanations[ $failure_code ];
		} else {
			// An unknown code or reason gets the generic sentence.
		}

		return $explanation;
	}
}
