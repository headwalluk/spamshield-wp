<?php
/**
 * API Result
 *
 * @package SpamShield_WP
 * @since 0.2.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * The typed outcome of one SpamShield API call.
 *
 * @since 0.2.0
 */
class Api_Result {

	/**
	 * A 2xx response with a JSON body carrying timing.
	 */
	public const KIND_SUCCESS = 'success';

	/**
	 * A non-2xx response carrying an RFC 9457 problem.
	 */
	public const KIND_PROBLEM = 'problem';

	/**
	 * The request never got a response (DNS, TLS, timeout).
	 */
	public const KIND_TRANSPORT_ERROR = 'transport_error';

	/**
	 * A response that isn't the API's: not JSON, no timing, or a redirect.
	 */
	public const KIND_MALFORMED = 'malformed';

	/**
	 * No usable API key is configured.
	 */
	public const KIND_NOT_CONFIGURED = 'not_configured';

	/**
	 * The configured API base URL is not valid, so nothing was sent.
	 *
	 * @since 0.10.0
	 */
	public const KIND_BAD_BASE_URL = 'bad_base_url';

	/**
	 * The plugin chose not to send the request (quota back-off, unencodable body).
	 */
	public const KIND_NOT_SENT = 'not_sent';

	/**
	 * One of the KIND_* values.
	 *
	 * @var string
	 */
	private string $kind;

	/**
	 * HTTP status, or 0 when there was no response.
	 *
	 * @var int
	 */
	private int $http_status;

	/**
	 * Decoded JSON body; empty when there was none.
	 *
	 * @var array<string,mixed>
	 */
	private array $body;

	/**
	 * Human-readable explanation for logs; never shown to visitors.
	 *
	 * @var string
	 */
	private string $message;

	/**
	 * Seconds to wait before the next call, from Retry-After; null when not given.
	 *
	 * @var int|null
	 */
	private ?int $retry_after_seconds;

	/**
	 * RateLimit-Remaining, or null when the account is unmetered or there was no response.
	 *
	 * @var int|null
	 */
	private ?int $rate_limit_remaining;

	/**
	 * Build a result; use the named constructors.
	 *
	 * @param string              $kind                 One of the KIND_* values.
	 * @param int                 $http_status          HTTP status, or 0.
	 * @param array<string,mixed> $body                 Decoded body.
	 * @param string              $message              Log explanation.
	 * @param int|null            $retry_after_seconds  Retry-After, if given.
	 * @param int|null            $rate_limit_remaining RateLimit-Remaining, if given.
	 */
	private function __construct( string $kind, int $http_status, array $body, string $message, ?int $retry_after_seconds, ?int $rate_limit_remaining ) {
		$this->kind                 = $kind;
		$this->http_status          = $http_status;
		$this->body                 = $body;
		$this->message              = $message;
		$this->retry_after_seconds  = $retry_after_seconds;
		$this->rate_limit_remaining = $rate_limit_remaining;
	}

	/**
	 * Build a success result.
	 *
	 * @param int                 $http_status          HTTP status.
	 * @param array<string,mixed> $body                 Decoded body.
	 * @param int|null            $rate_limit_remaining RateLimit-Remaining, if given.
	 * @return Api_Result The result.
	 */
	public static function success( int $http_status, array $body, ?int $rate_limit_remaining ): Api_Result {
		return new self( self::KIND_SUCCESS, $http_status, $body, '', null, $rate_limit_remaining );
	}

	/**
	 * Build a problem result from an error response's decoded body.
	 *
	 * @param int                 $http_status          HTTP status.
	 * @param array<string,mixed> $body                 Decoded problem body.
	 * @param int|null            $retry_after_seconds  Retry-After, if given.
	 * @param int|null            $rate_limit_remaining RateLimit-Remaining, if given.
	 * @return Api_Result The result.
	 */
	public static function problem( int $http_status, array $body, ?int $retry_after_seconds, ?int $rate_limit_remaining ): Api_Result {
		$title = is_string( $body['title'] ?? null ) ? $body['title'] : '';

		return new self( self::KIND_PROBLEM, $http_status, $body, $title, $retry_after_seconds, $rate_limit_remaining );
	}

	/**
	 * Build a transport-error result.
	 *
	 * @param string $message The WP_Error message.
	 * @return Api_Result The result.
	 */
	public static function transport_error( string $message ): Api_Result {
		return new self( self::KIND_TRANSPORT_ERROR, 0, array(), $message, null, null );
	}

	/**
	 * Build a malformed-response result.
	 *
	 * @param int    $http_status HTTP status.
	 * @param string $message     What was wrong with it.
	 * @return Api_Result The result.
	 */
	public static function malformed( int $http_status, string $message ): Api_Result {
		return new self( self::KIND_MALFORMED, $http_status, array(), $message, null, null );
	}

	/**
	 * Build a not-configured result.
	 *
	 * @return Api_Result The result.
	 */
	public static function not_configured(): Api_Result {
		return new self( self::KIND_NOT_CONFIGURED, 0, array(), 'No usable API key: neither SPAMSHIELD_API_KEY nor the stored setting holds an ss_ key.', null, null );
	}

	/**
	 * Build a bad-base-URL result.
	 *
	 * @since 0.10.0
	 * @return Api_Result The result.
	 */
	public static function bad_base_url(): Api_Result {
		return new self( self::KIND_BAD_BASE_URL, 0, array(), 'The API base URL is not valid, so nothing was sent.', null, null );
	}

	/**
	 * Build a not-sent result.
	 *
	 * @param string $message Why the request wasn't sent.
	 * @return Api_Result The result.
	 */
	public static function not_sent( string $message ): Api_Result {
		return new self( self::KIND_NOT_SENT, 0, array(), $message, null, null );
	}

	/**
	 * Get the result kind.
	 *
	 * @return string One of the KIND_* values.
	 */
	public function get_kind(): string {
		return $this->kind;
	}

	/**
	 * Check whether the call succeeded.
	 *
	 * @return bool True for KIND_SUCCESS.
	 */
	public function is_success(): bool {
		return self::KIND_SUCCESS === $this->kind;
	}

	/**
	 * Get the HTTP status.
	 *
	 * @return int The status, or 0 when there was no response.
	 */
	public function get_http_status(): int {
		return $this->http_status;
	}

	/**
	 * Get the decoded body.
	 *
	 * @return array<string,mixed> The body; empty when there was none.
	 */
	public function get_body(): array {
		return $this->body;
	}

	/**
	 * Get the problem type: the last segment of the problem's type URI.
	 *
	 * @return string|null An API_PROBLEM_* value (or a newer one), or null when not a problem.
	 */
	public function get_problem_type(): ?string {
		$problem_type = null;

		if ( self::KIND_PROBLEM === $this->kind ) {
			$type_uri     = is_string( $this->body['type'] ?? null ) ? $this->body['type'] : '';
			$last_segment = basename( (string) wp_parse_url( $type_uri, PHP_URL_PATH ) );
			$problem_type = '' !== $last_segment ? $last_segment : API_PROBLEM_UNKNOWN;
		}

		return $problem_type;
	}

	/**
	 * Get the problem's machine-readable reason, where the API gives one (invalid-credentials).
	 *
	 * @return string|null The reason, or null.
	 */
	public function get_problem_reason(): ?string {
		return ( self::KIND_PROBLEM === $this->kind && is_string( $this->body['reason'] ?? null ) ) ? $this->body['reason'] : null;
	}

	/**
	 * Get the problem's detail: English prose for logs, not for parsing.
	 *
	 * @return string|null The detail, or null.
	 */
	public function get_problem_detail(): ?string {
		return ( self::KIND_PROBLEM === $this->kind && is_string( $this->body['detail'] ?? null ) ) ? $this->body['detail'] : null;
	}

	/**
	 * Get a validation problem's errors.
	 *
	 * @return array<int,array{path:string,message:string}> The errors; empty for any other result.
	 */
	public function get_validation_errors(): array {
		$validation_errors = array();
		$raw_errors        = ( self::KIND_PROBLEM === $this->kind && is_array( $this->body['errors'] ?? null ) ) ? $this->body['errors'] : array();

		foreach ( $raw_errors as $raw_error ) {
			if ( ! is_array( $raw_error ) ) {
				continue;
			}

			$validation_errors[] = array(
				'path'    => (string) ( $raw_error['path'] ?? '' ),
				'message' => (string) ( $raw_error['message'] ?? '' ),
			);
		}

		return $validation_errors;
	}

	/**
	 * Get the response's developer notes.
	 *
	 * @return array<int,string> The notes; empty when there are none.
	 */
	public function get_notes(): array {
		$raw_notes = is_array( $this->body['notes'] ?? null ) ? $this->body['notes'] : array();

		return array_values( array_filter( $raw_notes, 'is_string' ) );
	}

	/**
	 * Get Retry-After.
	 *
	 * @return int|null Seconds, or null when not given.
	 */
	public function get_retry_after_seconds(): ?int {
		return $this->retry_after_seconds;
	}

	/**
	 * Get RateLimit-Remaining.
	 *
	 * @return int|null Calls left today, or null when not given.
	 */
	public function get_rate_limit_remaining(): ?int {
		return $this->rate_limit_remaining;
	}

	/**
	 * Get the failure code recorded in the health record: the problem type, or the kind.
	 *
	 * @return string The code; empty for a success.
	 */
	public function get_failure_code(): string {
		$failure_code = '';

		if ( self::KIND_PROBLEM === $this->kind ) {
			$failure_code = (string) $this->get_problem_type();
		} elseif ( self::KIND_SUCCESS !== $this->kind ) {
			$failure_code = $this->kind;
		} else {
			// A success has no failure code.
		}

		return $failure_code;
	}

	/**
	 * Describe the result in one line for the log.
	 *
	 * @return string The description.
	 */
	public function describe(): string {
		$description = sprintf( '%s (HTTP %d)', $this->kind, $this->http_status );

		if ( self::KIND_PROBLEM === $this->kind ) {
			$description = sprintf( 'problem %s (HTTP %d)', $this->get_problem_type(), $this->http_status );

			if ( null !== $this->get_problem_reason() ) {
				$description .= ', reason ' . $this->get_problem_reason();
			}

			if ( null !== $this->get_problem_detail() ) {
				$description .= ': ' . $this->get_problem_detail();
			} elseif ( '' !== $this->message ) {
				$description .= ': ' . $this->message;
			} else {
				// No detail or title to add.
			}
		} elseif ( '' !== $this->message ) {
			$description .= ': ' . $this->message;
		} else {
			// Nothing to add beyond the kind and status.
		}

		return $description;
	}
}
