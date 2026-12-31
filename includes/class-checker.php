<?php
/**
 * Checker
 *
 * @package SpamShield_WP
 * @since 0.3.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * The check pipeline: a Submission in, a Verdict out. Every failure gives none, never spam.
 *
 * Steps and their order: docs/developers/how-it-works.md. The country and script rules travel
 * in the request's policy block; the data-centre rule is applied here, before the filter. A
 * flooding address is refused before any API call. After the filter, every check made while
 * active is counted towards the flood limit and written to the activity log.
 * Exemptions and heavy-spammer persistence arrive with their own steps.
 *
 * @since 0.3.0
 */
class Checker {

	/**
	 * The API client.
	 *
	 * @var Api_Client
	 */
	private Api_Client $api_client;

	/**
	 * The IP reputation cache, seeded from each response.
	 *
	 * @var Ip_Reputation
	 */
	private Ip_Reputation $ip_reputation;

	/**
	 * Build the pipeline.
	 *
	 * @param Api_Client    $api_client    The client.
	 * @param Ip_Reputation $ip_reputation The reputation cache.
	 */
	public function __construct( Api_Client $api_client, Ip_Reputation $ip_reputation ) {
		$this->api_client    = $api_client;
		$this->ip_reputation = $ip_reputation;
	}

	/**
	 * Check one submission.
	 *
	 * @param Submission $submission The submission.
	 * @param Flood|null $flood      The flood counter for it; null to count nothing.
	 * @return Verdict The verdict.
	 */
	public function check( Submission $submission, ?Flood $flood ): Verdict {
		$object_type  = $submission->get_object_type();
		$client_block = $this->build_client_block( $submission );
		$client_ip    = $client_block['ip'] ?? null;
		$is_active    = Plugin::instance()->is_active();
		$is_served    = $is_active && false !== $this->api_client->is_kind_enabled( $object_type );
		$flood        = $is_served ? $this->apply_flood_filter( $flood, $submission ) : null;
		$is_flooding  = null !== $flood && null !== $client_ip && ! $flood->admit( $client_ip );
		$verdict      = null;

		if ( ! $is_active ) {
			$verdict = new Verdict( VERDICT_NONE, VERDICT_REASON_INACTIVE );
		} elseif ( ! $is_served ) {
			$verdict = new Verdict( VERDICT_NONE, VERDICT_REASON_KIND_UNAVAILABLE );
		} elseif ( $is_flooding ) {
			$verdict = new Verdict( VERDICT_SPAM, VERDICT_REASON_FLOOD );
		} elseif ( API_KIND_CONTACT_MESSAGE === $object_type && ! $this->has_text( $submission ) ) {
			$verdict = new Verdict( VERDICT_NONE, VERDICT_REASON_NO_TEXT );
		} elseif ( API_KIND_IP === $object_type ) {
			$verdict = $this->check_address( $client_ip );
		} else {
			$policy_block = get_policy_block( $object_type );
			$api_result   = $this->api_client->classify( $object_type, $submission->to_request_body( $client_block, $policy_block ) );
			$verdict      = $this->build_verdict( $api_result );

			if ( VERDICT_REASON_MALFORMED === $verdict->get_reason() ) {
				write_log( LOG_LEVEL_ERROR, sprintf( 'classify/%s succeeded without a usable verdict; treated as unchecked.', $object_type ) );
			}

			$verdict = $this->apply_site_rules( $verdict, isset( $policy_block['countryRestriction'] ) );

			$this->ip_reputation->seed( $verdict->get_client() );
		}

		$verdict = $this->apply_verdict_filter( $verdict, $submission );

		if ( $is_active ) {
			$verdict = $verdict->with_activity_id( Plugin::instance()->get_activity_log()->record( $submission, $verdict, $client_block ) );
		}

		write_log(
			$verdict->is_checked() || VERDICT_REASON_NO_TEXT === $verdict->get_reason() ? LOG_LEVEL_INFO : LOG_LEVEL_WARNING,
			sprintf(
				'check module=%s object=%s reference=%s ip=%s %s',
				'' !== $submission->get_module_id() ? $submission->get_module_id() : '-',
				$object_type,
				'' !== $submission->get_reference() ? $submission->get_reference() : '-',
				$client_block['ip'] ?? '-',
				$verdict->describe()
			)
		);

		return $verdict;
	}

	/**
	 * Check a made-up submission from an administrator, with the site's country and script rules.
	 *
	 * Sent from TEST_MESSAGE_IP with no browser details, and kept out of the flood count, the activity
	 * log and the spamshield_verdict filter. The data-centre rule can't apply to that address.
	 *
	 * @since 3.2.0
	 * @param Submission $submission The submission.
	 * @return Verdict The verdict.
	 */
	public function check_test_submission( Submission $submission ): Verdict {
		$object_type = $submission->get_object_type();
		$verdict     = null;

		if ( ! Plugin::instance()->is_active() ) {
			$verdict = new Verdict( VERDICT_NONE, VERDICT_REASON_INACTIVE );
		} elseif ( false === $this->api_client->is_kind_enabled( $object_type ) ) {
			$verdict = new Verdict( VERDICT_NONE, VERDICT_REASON_KIND_UNAVAILABLE );
		} elseif ( ! $this->has_text( $submission ) ) {
			$verdict = new Verdict( VERDICT_NONE, VERDICT_REASON_NO_TEXT );
		} else {
			$verdict = $this->build_verdict( $this->api_client->classify( $object_type, $submission->to_request_body( array( 'ip' => TEST_MESSAGE_IP ), get_policy_block( $object_type ) ) ) );
		}

		return $verdict;
	}

	/**
	 * Check whether a contact message has any text to score. The API marks an empty one down as malformed.
	 *
	 * @since 3.1.0
	 * @param Submission $submission The submission.
	 * @return bool True when its body, subject or fields hold any.
	 */
	private function has_text( Submission $submission ): bool {
		$content     = $submission->get_content();
		$text_values = array_merge( array( $content['body'] ?? '', $content['subject'] ?? '' ), array_values( $submission->get_fields() ) );

		return ! empty( array_filter( $text_values, fn( $text_value ) => ! is_scalar( $text_value ) || '' !== trim( (string) $text_value ) ) );
	}

	/**
	 * Get the default flood counter for an API kind, counted under the kind.
	 *
	 * @since 3.1.0
	 * @param string $object_type The API kind.
	 * @return Flood The counter.
	 */
	public function get_default_flood( string $object_type ): Flood {
		$kind_limits = FLOOD_LIMITS_BY_KIND[ $object_type ] ?? array( FLOOD_DEFAULT_LIMIT, FLOOD_DEFAULT_WINDOW_SECS );

		return new Flood( $object_type, $kind_limits[0], $kind_limits[1] );
	}

	/**
	 * Build a verdict from a classify call: the API's own, or none when the call failed or carries no usable one.
	 *
	 * @since 3.1.0
	 * @param Api_Result $api_result The call's result.
	 * @return Verdict The verdict.
	 */
	private function build_verdict( Api_Result $api_result ): Verdict {
		$response_body  = $api_result->is_success() ? $api_result->get_body() : array();
		$classification = is_array( $response_body['classification'] ?? null ) ? $response_body['classification'] : array();
		$client         = is_array( $response_body['client'] ?? null ) ? $response_body['client'] : null;
		$api_verdict    = $classification['verdict'] ?? null;
		$verdict        = null;

		if ( ! $api_result->is_success() ) {
			$verdict = new Verdict( VERDICT_NONE, $api_result->get_failure_code(), api_result: $api_result );
		} elseif ( in_array( $api_verdict, array( VERDICT_HAM, VERDICT_NEUTRAL, VERDICT_SPAM ), true ) ) {
			$verdict = new Verdict( $api_verdict, VERDICT_REASON_API, $classification, $client, $api_result );
		} else {
			$verdict = new Verdict( VERDICT_NONE, VERDICT_REASON_MALFORMED, $classification, $client, $api_result );
		}

		return $verdict;
	}

	/**
	 * Check a submission by its sender's address alone, through the IP reputation cache.
	 *
	 * The site rules are left to the module, since they differ by entry point.
	 *
	 * @param string|null $client_ip The sender's address, or null when unknown.
	 * @return Verdict The address's verdict, or none.
	 */
	private function check_address( ?string $client_ip ): Verdict {
		$reputation_entry = null === $client_ip ? null : $this->ip_reputation->lookup( $client_ip );
		$verdict          = null;

		if ( null === $client_ip ) {
			$verdict = new Verdict( VERDICT_NONE, VERDICT_REASON_NO_ADDRESS );
		} elseif ( null !== $reputation_entry ) {
			$verdict = $this->ip_reputation->build_verdict( $reputation_entry );
		} elseif ( null !== $this->ip_reputation->get_last_failure() ) {
			$verdict = $this->build_verdict( $this->ip_reputation->get_last_failure() );
		} else {
			$verdict = new Verdict( VERDICT_NONE, VERDICT_REASON_MALFORMED );
		}

		return $verdict;
	}

	/**
	 * Build the client block: the IP (the host's, else the resolved visitor's), user agent and language.
	 *
	 * @param Submission $submission The submission.
	 * @return array<string,string> The block; keys absent when unknown.
	 */
	private function build_client_block( Submission $submission ): array {
		$client_block = array();
		$client_ip    = null !== $submission->get_ip() ? normalise_ip( $submission->get_ip() ) : Plugin::instance()->get_visitor_ip()->get_ip();

		if ( null !== $client_ip ) {
			$client_block['ip'] = $client_ip;
		}

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised by read_request_header().
		$user_agent      = $this->read_request_header( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ), USER_AGENT_MAX_LENGTH );
		$accept_language = $this->read_request_header( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '' ), ACCEPT_LANGUAGE_MAX_LEN );
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( '' !== $user_agent ) {
			$client_block['userAgent'] = $user_agent;
		}

		if ( '' !== $accept_language ) {
			$client_block['acceptLanguage'] = $accept_language;
		}

		return $client_block;
	}

	/**
	 * Sanitise an unslashed request header for sending: plain text, truncated.
	 *
	 * @param mixed $raw_value  The header from $_SERVER, unslashed.
	 * @param int   $max_length Longest value the API accepts.
	 * @return string The value, or an empty string.
	 */
	private function read_request_header( mixed $raw_value, int $max_length ): string {
		return is_string( $raw_value ) ? mb_substr( sanitize_text_field( $raw_value ), 0, $max_length ) : '';
	}

	/**
	 * Record the site rules a checked verdict matched, and refuse a data-centre sender when the site says so.
	 *
	 * The country rule is scored by the API; it is recorded here so the reason can name it. The
	 * API's classification is left untouched: a data-centre block changes only the verdict.
	 *
	 * @param Verdict $verdict          The API's verdict, or none.
	 * @param bool    $was_country_sent Whether the request carried the country rule.
	 * @return Verdict The verdict.
	 */
	private function apply_site_rules( Verdict $verdict, bool $was_country_sent ): Verdict {
		$client_profile = $verdict->get_client() ?? array();
		$is_data_centre = true === ( $client_profile['isDataCenter'] ?? null ) && true !== ( $client_profile['isAlwaysAllowed'] ?? null );

		if ( $was_country_sent && $verdict->is_checked() && is_country_ruled_out( $verdict->get_client_field( 'country' ) ) ) {
			$verdict = $verdict->with_site_rule( SITE_RULE_COUNTRY );
		}

		if ( $is_data_centre && $verdict->is_checked() && is_blocking_data_centres() ) {
			$verdict = $verdict->with_site_rule( SITE_RULE_DATA_CENTRE );
			$verdict = $verdict->is_spam() ? $verdict : $verdict->with_verdict( VERDICT_SPAM, VERDICT_REASON_DATA_CENTRE );
		}

		return $verdict;
	}

	/**
	 * Run the spamshield_flood filter, keeping the counter when a callback returns something else.
	 *
	 * @param Flood|null $flood      The module's counter, or null for none.
	 * @param Submission $submission The submission.
	 * @return Flood|null The counter, or null to count nothing.
	 */
	private function apply_flood_filter( ?Flood $flood, Submission $submission ): ?Flood {
		/**
		 * Filter the flood counter for a submission: return a new Flood to change the limit, or null to switch it off.
		 *
		 * @since 0.6.0
		 *
		 * @param Flood|null $flood      The counter (bucket, limit and window), or null for none.
		 * @param Submission $submission The submission.
		 */
		$filtered_flood = apply_filters( 'spamshield_flood', $flood, $submission );

		if ( null !== $filtered_flood && ! $filtered_flood instanceof Flood ) {
			write_log( LOG_LEVEL_ERROR, 'A spamshield_flood callback returned something other than a Flood or null; ignoring it.' );
			$filtered_flood = $flood;
		}

		return $filtered_flood;
	}

	/**
	 * Run the spamshield_verdict filter, keeping the verdict when a callback returns something else.
	 *
	 * @param Verdict    $verdict    The verdict so far.
	 * @param Submission $submission The submission.
	 * @return Verdict The final verdict.
	 */
	private function apply_verdict_filter( Verdict $verdict, Submission $submission ): Verdict {
		/**
		 * Filter the verdict for a submission. The last word, before anything acts on it.
		 *
		 * Return $verdict->with_verdict( 'spam' ) and so on to change it; any other return is ignored.
		 *
		 * @since 0.3.0
		 *
		 * @param Verdict    $verdict    The verdict.
		 * @param Submission $submission The submission.
		 */
		$filtered_verdict = apply_filters( 'spamshield_verdict', $verdict, $submission );

		if ( ! $filtered_verdict instanceof Verdict ) {
			write_log( LOG_LEVEL_ERROR, 'A spamshield_verdict callback returned something other than a Verdict; ignoring it.' );
			$filtered_verdict = $verdict;
		}

		return $filtered_verdict;
	}
}
