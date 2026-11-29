<?php
/**
 * Verdict
 *
 * @package SpamShield_WP
 * @since 0.3.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * What core hands back for a Submission: ham, neutral, spam, or none (not checked).
 *
 * @since 0.3.0
 */
class Verdict {

	/**
	 * One of the VERDICT_* values.
	 *
	 * @var string
	 */
	private string $verdict;

	/**
	 * Why: VERDICT_REASON_API for the API's own verdict, otherwise what stopped the check.
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * The decoded classification block, or an empty array when there was none.
	 *
	 * @var array<string,mixed>
	 */
	private array $classification;

	/**
	 * The API's IP profile of the sender, or null when none came back.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $client;

	/**
	 * The API call behind it, or null when none was made.
	 *
	 * @var Api_Result|null
	 */
	private ?Api_Result $api_result;

	/**
	 * The site rules (SITE_RULE_* values) that matched this submission.
	 *
	 * @var array<int,string>
	 */
	private array $site_rules;

	/**
	 * The activity log entry recorded for it, or 0 before it is recorded.
	 *
	 * @var int
	 */
	private int $activity_id = 0;

	/**
	 * Build a verdict; use the named constructors.
	 *
	 * @param string                   $verdict        One of the VERDICT_* values.
	 * @param string                   $reason         Why.
	 * @param array<string,mixed>      $classification The classification block.
	 * @param array<string,mixed>|null $client         The IP profile.
	 * @param Api_Result|null          $api_result     The API call.
	 * @param array<int,string>        $site_rules     The site rules that matched.
	 */
	private function __construct( string $verdict, string $reason, array $classification, ?array $client, ?Api_Result $api_result, array $site_rules = array() ) {
		$this->verdict        = in_array( $verdict, VERDICTS, true ) ? $verdict : VERDICT_NONE;
		$this->reason         = $reason;
		$this->classification = $classification;
		$this->client         = $client;
		$this->api_result     = $api_result;
		$this->site_rules     = $site_rules;
	}

	/**
	 * Build a verdict from a successful classify response.
	 *
	 * @param Api_Result $api_result A success.
	 * @return Verdict The API's verdict, or none when the response carries no usable one.
	 */
	public static function from_api_result( Api_Result $api_result ): Verdict {
		$response_body  = $api_result->get_body();
		$classification = is_array( $response_body['classification'] ?? null ) ? $response_body['classification'] : array();
		$client         = is_array( $response_body['client'] ?? null ) ? $response_body['client'] : null;
		$api_verdict    = $classification['verdict'] ?? null;
		$is_usable      = in_array( $api_verdict, array( VERDICT_HAM, VERDICT_NEUTRAL, VERDICT_SPAM ), true );

		return new self( $is_usable ? $api_verdict : VERDICT_NONE, $is_usable ? VERDICT_REASON_API : VERDICT_REASON_MALFORMED, $classification, $client, $api_result );
	}

	/**
	 * Build a verdict from an IP reputation entry, for kinds the API can't check yet.
	 *
	 * @since 0.9.0
	 * @param array<string,mixed> $reputation_entry An Ip_Reputation entry: verdict, reasons, profile.
	 * @return Verdict The address's verdict, or none when the entry carries no usable one.
	 */
	public static function from_ip_reputation( array $reputation_entry ): Verdict {
		$api_verdict = $reputation_entry['verdict'] ?? null;
		$is_usable   = in_array( $api_verdict, array( VERDICT_HAM, VERDICT_NEUTRAL, VERDICT_SPAM ), true );
		$profile     = is_array( $reputation_entry['profile'] ?? null ) ? $reputation_entry['profile'] : null;
		$reasons     = is_array( $reputation_entry['reasons'] ?? null ) ? $reputation_entry['reasons'] : array();

		return new self(
			$is_usable ? $api_verdict : VERDICT_NONE,
			$is_usable ? VERDICT_REASON_API : VERDICT_REASON_MALFORMED,
			array(
				'kind'    => API_KIND_IP,
				'verdict' => $is_usable ? $api_verdict : null,
				'reasons' => $reasons,
			),
			$profile,
			null
		);
	}

	/**
	 * Build a no-verdict: the check didn't run, or failed.
	 *
	 * @param string          $reason     Why.
	 * @param Api_Result|null $api_result The failed call, if one was made.
	 * @return Verdict The verdict.
	 */
	public static function none( string $reason, ?Api_Result $api_result = null ): Verdict {
		return new self( VERDICT_NONE, $reason, array(), null, $api_result );
	}

	/**
	 * Build a spam verdict reached without the API, e.g. a flood block.
	 *
	 * @since 0.6.0
	 * @param string $reason Why, e.g. VERDICT_REASON_FLOOD.
	 * @return Verdict The verdict.
	 */
	public static function refused_locally( string $reason ): Verdict {
		return new self( VERDICT_SPAM, $reason, array(), null, null );
	}

	/**
	 * Get a copy with a different verdict, keeping the API's details. For spamshield_verdict callbacks.
	 *
	 * @param string $verdict One of the VERDICT_* values.
	 * @param string $reason  Why; VERDICT_REASON_FILTERED by default.
	 * @return Verdict The copy.
	 */
	public function with_verdict( string $verdict, string $reason = VERDICT_REASON_FILTERED ): Verdict {
		return $this->copy_with( new self( $verdict, $reason, $this->classification, $this->client, $this->api_result, $this->site_rules ) );
	}

	/**
	 * Get a copy recording that a site rule matched. The verdict itself is unchanged.
	 *
	 * @param string $site_rule A SITE_RULE_* value.
	 * @return Verdict The copy.
	 */
	public function with_site_rule( string $site_rule ): Verdict {
		return $this->copy_with( new self( $this->verdict, $this->reason, $this->classification, $this->client, $this->api_result, array_values( array_unique( array_merge( $this->site_rules, array( $site_rule ) ) ) ) ) );
	}

	/**
	 * Get a copy carrying the activity log entry recorded for it. Called by Checker.
	 *
	 * @since 0.6.0
	 * @param int $activity_id The entry id.
	 * @return Verdict The copy.
	 */
	public function with_activity_id( int $activity_id ): Verdict {
		$verdict_copy              = clone $this;
		$verdict_copy->activity_id = $activity_id;

		return $verdict_copy;
	}

	/**
	 * Get the activity log entry recorded for it.
	 *
	 * @since 0.6.0
	 * @return int The entry id, or 0 when none was recorded.
	 */
	public function get_activity_id(): int {
		return $this->activity_id;
	}

	/**
	 * Carry the activity id over to a modified copy.
	 *
	 * @param Verdict $verdict_copy The copy.
	 * @return Verdict The copy, with this verdict's activity id.
	 */
	private function copy_with( Verdict $verdict_copy ): Verdict {
		$verdict_copy->activity_id = $this->activity_id;

		return $verdict_copy;
	}

	/**
	 * Get the site rules that matched.
	 *
	 * @return array<int,string> SITE_RULE_* values.
	 */
	public function get_site_rules(): array {
		return $this->site_rules;
	}

	/**
	 * Get the verdict.
	 *
	 * @return string One of the VERDICT_* values.
	 */
	public function get_verdict(): string {
		return $this->verdict;
	}

	/**
	 * Check for spam.
	 *
	 * @return bool True for spam.
	 */
	public function is_spam(): bool {
		return VERDICT_SPAM === $this->verdict;
	}

	/**
	 * Check for neutral: deliver, flagged.
	 *
	 * @return bool True for neutral.
	 */
	public function is_neutral(): bool {
		return VERDICT_NEUTRAL === $this->verdict;
	}

	/**
	 * Check whether a verdict was reached.
	 *
	 * @return bool False for none.
	 */
	public function is_checked(): bool {
		return VERDICT_NONE !== $this->verdict;
	}

	/**
	 * Get why.
	 *
	 * @return string VERDICT_REASON_API, or what stopped or overrode the check.
	 */
	public function get_reason(): string {
		return $this->reason;
	}

	/**
	 * Get the API's classification id, a ULID, for storing alongside the host object.
	 *
	 * @return string|null The id, or null.
	 */
	public function get_classification_id(): ?string {
		return is_string( $this->classification['id'] ?? null ) ? $this->classification['id'] : null;
	}

	/**
	 * Get the scoring profile, e.g. contact-message@1.
	 *
	 * @return string|null The profile, or null.
	 */
	public function get_profile(): ?string {
		return is_string( $this->classification['engine']['profile'] ?? null ) ? $this->classification['engine']['profile'] : null;
	}

	/**
	 * Get the score.
	 *
	 * @return float|null The score, or null.
	 */
	public function get_score(): ?float {
		return is_numeric( $this->classification['score'] ?? null ) ? (float) $this->classification['score'] : null;
	}

	/**
	 * Get the reasons, each with code, score and message.
	 *
	 * @return array<int,array{code:string,score:?float,message:string}> The reasons.
	 */
	public function get_reasons(): array {
		$reasons = array();

		foreach ( is_array( $this->classification['reasons'] ?? null ) ? $this->classification['reasons'] : array() as $raw_reason ) {
			if ( is_array( $raw_reason ) ) {
				$reasons[] = array(
					'code'    => (string) ( $raw_reason['code'] ?? '' ),
					'score'   => is_numeric( $raw_reason['score'] ?? null ) ? (float) $raw_reason['score'] : null,
					'message' => (string) ( $raw_reason['message'] ?? '' ),
				);
			}
		}

		return $reasons;
	}

	/**
	 * Explain the verdict for an admin: why it wasn't checked, each matched site rule, then each API reason that added to the score.
	 *
	 * @return array<int,string> The messages; empty when nothing counted against the submission.
	 */
	public function get_reason_messages(): array {
		$reason_messages = array();

		if ( ! $this->is_checked() ) {
			$reason_messages[] = sprintf(
				/* translators: %s is why the check didn't run, e.g. "The SpamShield API server could not be reached." */
				__( 'Delivered without a check. %s', 'spamshield-wp' ),
				$this->explain_unchecked()
			);
		}

		if ( in_array( SITE_RULE_COUNTRY, $this->site_rules, true ) ) {
			$reason_messages[] = sprintf(
				/* translators: %s is a country name */
				__( 'Sent from %s, which this site\'s country rule does not allow', 'spamshield-wp' ),
				get_country_name( $this->get_client_field( 'country' ) )
			);
		}

		if ( VERDICT_REASON_FLOOD === $this->reason ) {
			$reason_messages[] = __( 'Too many submissions from the same address in a short time, so it was refused without being checked', 'spamshield-wp' );
		}

		if ( VERDICT_REASON_FAILED_ORDERS === $this->reason ) {
			$reason_messages[] = __( 'Too many failed orders from the same address in a short time, so the checkout was refused without being checked', 'spamshield-wp' );
		}

		if ( in_array( SITE_RULE_DATA_CENTRE, $this->site_rules, true ) ) {
			$reason_messages[] = __( 'Sent from a data-centre address (a VPN, proxy or hosting provider), which this site blocks', 'spamshield-wp' );
		}

		foreach ( $this->get_reasons() as $reason ) {
			if ( null === $reason['score'] || $reason['score'] > 0 ) {
				$reason_messages[] = '' !== $reason['message'] ? $reason['message'] : $reason['code'];
			}
		}

		return $reason_messages;
	}

	/**
	 * Explain why a submission wasn't checked, from the reason and the failed API call.
	 *
	 * @return string The sentence.
	 */
	private function explain_unchecked(): string {
		$explanation = '';

		if ( VERDICT_REASON_KIND_UNAVAILABLE === $this->reason ) {
			/* translators: %s is the plugin name, SpamShield */
			$explanation = sprintf( __( 'The %s server is not checking this kind of submission.', 'spamshield-wp' ), PLUGIN_NAME );
		} elseif ( VERDICT_REASON_MALFORMED === $this->reason ) {
			/* translators: %s is the plugin name, SpamShield */
			$explanation = sprintf( __( 'The %s API answered without a usable verdict.', 'spamshield-wp' ), PLUGIN_NAME );
		} elseif ( VERDICT_REASON_INACTIVE === $this->reason ) {
			/* translators: 1: the plugin name, SpamShield, 2: the older plugin's name, Spam Shield */
			$explanation = sprintf( __( '%1$s was paused while the older %2$s plugin was active.', 'spamshield-wp' ), PLUGIN_NAME, LEGACY_PLUGIN_NAME );
		} elseif ( VERDICT_REASON_NO_ADDRESS === $this->reason ) {
			$explanation = __( 'The visitor\'s address could not be worked out, so there was nothing to check.', 'spamshield-wp' );
		} elseif ( VERDICT_REASON_FILTERED === $this->reason ) {
			$explanation = __( 'Code on this site, through the spamshield_verdict filter, said not to check it.', 'spamshield-wp' );
		} else {
			$explanation = Api_Health::explain_failure_code( $this->reason, $this->api_result?->get_problem_reason() );
		}

		return $explanation;
	}

	/**
	 * Get the API's IP profile of the sender.
	 *
	 * @return array<string,mixed>|null The profile, or null.
	 */
	public function get_client(): ?array {
		return $this->client;
	}

	/**
	 * Get one string field of the sender's IP profile: ip, country, countryName, continentName…
	 *
	 * @param string $field_name The field.
	 * @return string The value, or an empty string.
	 */
	public function get_client_field( string $field_name ): string {
		return is_scalar( $this->client[ $field_name ] ?? null ) ? (string) $this->client[ $field_name ] : '';
	}

	/**
	 * Get the API call behind it.
	 *
	 * @return Api_Result|null The result, or null when none was made.
	 */
	public function get_api_result(): ?Api_Result {
		return $this->api_result;
	}

	/**
	 * Describe it in one line for the log.
	 *
	 * @return string The description.
	 */
	public function describe(): string {
		return sprintf(
			'verdict=%s reason=%s score=%s rules=%s id=%s profile=%s',
			$this->verdict,
			$this->reason,
			null === $this->get_score() ? '-' : (string) $this->get_score(),
			empty( $this->site_rules ) ? '-' : implode( ',', $this->site_rules ),
			$this->get_classification_id() ?? '-',
			$this->get_profile() ?? '-'
		);
	}
}
