<?php
/**
 * API Client
 *
 * @package SpamShield_WP
 * @since 0.2.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * The only code that makes HTTP calls to the SpamShield v3 API.
 *
 * @since 0.2.0
 */
class Api_Client {

	/**
	 * An ss_ key, or null when none is configured.
	 *
	 * @var string|null
	 */
	private ?string $api_key;

	/**
	 * Server root, without a trailing slash.
	 *
	 * @var string
	 */
	private string $base_url;

	/**
	 * Host sent as X-Caller.
	 *
	 * @var string
	 */
	private string $caller_host;

	/**
	 * Build a client.
	 *
	 * @param string|null $api_key     An ss_ key, or null.
	 * @param string      $base_url    Server root, without a trailing slash.
	 * @param string      $caller_host Host sent as X-Caller.
	 */
	public function __construct( ?string $api_key, string $base_url, string $caller_host ) {
		$this->api_key     = $api_key;
		$this->base_url    = $base_url;
		$this->caller_host = $caller_host;
	}

	/**
	 * Get the server root this client talks to.
	 *
	 * @return string The base URL, without a trailing slash.
	 */
	public function get_base_url(): string {
		return $this->base_url;
	}

	/**
	 * Get a one-way fingerprint of the API key, to tell which key a cached answer came from.
	 *
	 * @since 3.1.0
	 * @return string The fingerprint, or an empty string without a key.
	 */
	public function get_key_fingerprint(): string {
		return null === $this->api_key ? '' : substr( wp_hash( 'spamshield-key|' . $this->api_key ), 0, 16 );
	}

	/**
	 * Check that the server is up. No key needed.
	 *
	 * @return Api_Result The result.
	 */
	public function ping(): Api_Result {
		return $this->request( 'GET', '/ping', null, false );
	}

	/**
	 * Get the account, quota and caller attribution for the configured key.
	 *
	 * @param int $timeout_seconds How long to wait for the server.
	 * @return Api_Result The result.
	 */
	public function get_account( int $timeout_seconds = API_TIMEOUT_SECONDS ): Api_Result {
		return $this->request( 'GET', '/account', null, true, $timeout_seconds );
	}

	/**
	 * Get the server's capabilities, cached for an hour per base URL. No key needed.
	 *
	 * A failed fetch is cached as null for API_CAPABILITIES_RETRY_SECS, since modules ask
	 * at boot and an unreachable server would otherwise cost every page load a timeout.
	 *
	 * @return array<string,mixed>|null The decoded capabilities, or null when unavailable.
	 */
	public function get_capabilities(): ?array {
		$capabilities = null;
		$cached_entry = get_transient( TRANSIENT_API_CAPABILITIES );
		$is_cached    = is_array( $cached_entry ) && ( $cached_entry['base_url'] ?? '' ) === $this->base_url && array_key_exists( 'capabilities', $cached_entry );

		if ( $is_cached ) {
			$capabilities = is_array( $cached_entry['capabilities'] ) ? $cached_entry['capabilities'] : null;
		} else {
			$api_result   = $this->request( 'GET', '/capabilities', null, false );
			$capabilities = $api_result->is_success() ? $api_result->get_body() : null;

			set_transient(
				TRANSIENT_API_CAPABILITIES,
				array(
					'base_url'     => $this->base_url,
					'capabilities' => $capabilities,
				),
				null === $capabilities ? API_CAPABILITIES_RETRY_SECS : API_CAPABILITIES_CACHE_SECS
			);
		}

		return $capabilities;
	}

	/**
	 * Check whether the server serves a kind and has it switched on.
	 *
	 * @param string $kind An API_KIND_* value.
	 * @return bool|null True or false from the capabilities, or null when they're unavailable.
	 */
	public function is_kind_enabled( string $kind ): ?bool {
		$is_enabled   = null;
		$capabilities = $this->get_capabilities();

		if ( null !== $capabilities ) {
			$is_enabled    = false;
			$declared_kind = array_values(
				array_filter(
					is_array( $capabilities['kinds'] ?? null ) ? $capabilities['kinds'] : array(),
					fn( $kind_entry ) => is_array( $kind_entry ) && ( $kind_entry['kind'] ?? null ) === $kind
				)
			);

			if ( ! empty( $declared_kind ) ) {
				$is_enabled = true === ( $declared_kind[0]['enabled'] ?? false );
			}
		}

		return $is_enabled;
	}

	/**
	 * Classify one object of a kind.
	 *
	 * @param string              $kind            An API_KIND_* value.
	 * @param array<string,mixed> $request_body    The request body, already typed for the kind.
	 * @param int                 $timeout_seconds How long to wait for the server.
	 * @return Api_Result The result.
	 */
	public function classify( string $kind, array $request_body, int $timeout_seconds = API_TIMEOUT_SECONDS ): Api_Result {
		return $this->request( 'POST', '/classify/' . rawurlencode( $kind ), $request_body, true, $timeout_seconds );
	}

	/**
	 * Make one request, record its outcome, and log any failure.
	 *
	 * @param string                   $method       GET or POST.
	 * @param string                   $path         Path after the /v3 prefix, starting with a slash.
	 * @param array<string,mixed>|null $request_body JSON body for a POST.
	 * @param bool                     $needs_key       Whether the route needs the API key.
	 * @param int                      $timeout_seconds How long to wait for the server.
	 * @return Api_Result The result.
	 */
	private function request( string $method, string $path, ?array $request_body, bool $needs_key, int $timeout_seconds = API_TIMEOUT_SECONDS ): Api_Result {
		$api_result = $this->send( $method, $path, $request_body, $needs_key, $timeout_seconds );

		Plugin::instance()->get_api_health()->record( $api_result, $needs_key );

		if ( API_PROBLEM_QUOTA_EXHAUSTED === $api_result->get_problem_type() ) {
			$backoff_seconds = min( API_MAX_BACKOFF_SECS, max( 1, $api_result->get_retry_after_seconds() ?? API_DEFAULT_BACKOFF_SECS ) );
			set_transient( TRANSIENT_API_BACKOFF, time() + $backoff_seconds, $backoff_seconds );
		}

		$this->log_result( $method, $path, $api_result );

		return $api_result;
	}

	/**
	 * Send one request and turn the response into a result. No side effects beyond HTTP.
	 *
	 * @param string                   $method       GET or POST.
	 * @param string                   $path         Path after the /v3 prefix.
	 * @param array<string,mixed>|null $request_body JSON body for a POST.
	 * @param bool                     $needs_key       Whether the route needs the API key.
	 * @param int                      $timeout_seconds How long to wait for the server.
	 * @return Api_Result The result.
	 */
	private function send( string $method, string $path, ?array $request_body, bool $needs_key, int $timeout_seconds ): Api_Result {
		$backoff_until = get_transient( TRANSIENT_API_BACKOFF );

		if ( '' === $this->base_url ) {
			return new Api_Result( Api_Result::KIND_BAD_BASE_URL, message: 'The API base URL is not valid, so nothing was sent.' );
		}

		if ( $needs_key && null === $this->api_key ) {
			return new Api_Result( Api_Result::KIND_NOT_CONFIGURED, message: 'No usable API key: neither SPAMSHIELD_API_KEY nor the stored setting holds an ss_ key.' );
		}

		if ( $needs_key && is_numeric( $backoff_until ) && (int) $backoff_until > time() ) {
			return new Api_Result( Api_Result::KIND_NOT_SENT, message: sprintf( 'Quota exhausted; backing off for %d more seconds.', (int) $backoff_until - time() ) );
		}

		$headers = array(
			'Accept'   => 'application/json, application/problem+json',
			'X-Caller' => $this->caller_host,
		);

		if ( $needs_key ) {
			$headers['Authorization'] = 'Bearer ' . $this->api_key;
		}

		$encoded_body = null;

		if ( null !== $request_body ) {
			$encoded_body            = wp_json_encode( $request_body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$headers['Content-Type'] = 'application/json';
		}

		if ( false === $encoded_body ) {
			$api_result = new Api_Result( Api_Result::KIND_NOT_SENT, message: 'The request body could not be encoded as JSON: ' . json_last_error_msg() );
		} else {
			$response = wp_remote_request(
				$this->base_url . API_PATH_PREFIX . $path,
				array(
					'method'      => $method,
					'timeout'     => $timeout_seconds,
					'sslverify'   => true,
					// A redirect could carry the Bearer key to another host.
					'redirection' => 0,
					'headers'     => $headers,
					'body'        => $encoded_body,
				)
			);

			$api_result = $this->parse_response( $response );
		}

		return $api_result;
	}

	/**
	 * Turn a wp_remote_request() response into a result.
	 *
	 * @param array<string,mixed>|\WP_Error $response The response.
	 * @return Api_Result The result.
	 */
	private function parse_response( array|\WP_Error $response ): Api_Result {
		if ( is_wp_error( $response ) ) {
			return new Api_Result( Api_Result::KIND_TRANSPORT_ERROR, message: $response->get_error_message() );
		}

		$http_status          = (int) wp_remote_retrieve_response_code( $response );
		$decoded_body         = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$rate_limit_remaining = $this->read_integer_header( $response, 'ratelimit-remaining' );
		$api_result           = null;

		if ( $http_status >= 300 && $http_status < 400 ) {
			$api_result = new Api_Result( Api_Result::KIND_MALFORMED, $http_status, message: 'The server answered with a redirect, which is not followed. Check the API server URL.' );
		} elseif ( ! is_array( $decoded_body ) || ! isset( $decoded_body['timing'] ) ) {
			// No top-level timing: a proxy error page or captive portal, not the API.
			$api_result = new Api_Result( Api_Result::KIND_MALFORMED, $http_status, message: 'The response was not JSON carrying timing.' );
		} elseif ( $http_status >= 200 && $http_status < 300 ) {
			$api_result = new Api_Result( Api_Result::KIND_SUCCESS, $http_status, $decoded_body, rate_limit_remaining: $rate_limit_remaining );
		} else {
			$problem_title = is_string( $decoded_body['title'] ?? null ) ? $decoded_body['title'] : '';
			$api_result    = new Api_Result( Api_Result::KIND_PROBLEM, $http_status, $decoded_body, $problem_title, $this->read_integer_header( $response, 'retry-after' ), $rate_limit_remaining );
		}

		return $api_result;
	}

	/**
	 * Read a response header as a non-negative integer.
	 *
	 * @param array<string,mixed> $response    The response.
	 * @param string              $header_name Lower-case header name.
	 * @return int|null The value, or null when absent or not an integer.
	 */
	private function read_integer_header( array $response, string $header_name ): ?int {
		$header_value = wp_remote_retrieve_header( $response, $header_name );
		$header_value = is_array( $header_value ) ? (string) reset( $header_value ) : (string) $header_value;

		return ctype_digit( $header_value ) ? (int) $header_value : null;
	}

	/**
	 * Log a result: failures at warning (plugin bugs at error), notes at debug.
	 *
	 * @param string     $method     GET or POST.
	 * @param string     $path       Path after the /v3 prefix.
	 * @param Api_Result $api_result The result.
	 */
	private function log_result( string $method, string $path, Api_Result $api_result ): void {
		$request_label = sprintf( '%s %s%s', $method, API_PATH_PREFIX, $path );
		$problem_type  = $api_result->get_problem_type();

		if ( $api_result->is_success() ) {
			write_log( LOG_LEVEL_DEBUG, $request_label . ': ' . $api_result->describe() );
		} elseif ( in_array( $problem_type, array( API_PROBLEM_VALIDATION, API_PROBLEM_UNSUPPORTED_MEDIA ), true ) ) {
			$error_lines = array_map(
				fn( $validation_error ) => $validation_error['path'] . ' ' . $validation_error['message'],
				$api_result->get_validation_errors()
			);
			write_log( LOG_LEVEL_ERROR, sprintf( '%s: %s. Plugin bug. Errors: %s', $request_label, $api_result->describe(), implode( '; ', $error_lines ) ) );
		} else {
			write_log( LOG_LEVEL_WARNING, sprintf( '%s: %s (key %s)', $request_label, $api_result->describe(), null === $this->api_key ? '(none)' : get_api_key_hint( $this->api_key ) ) );
		}

		foreach ( $api_result->get_notes() as $api_note ) {
			write_log( LOG_LEVEL_DEBUG, $request_label . ' note: ' . $api_note );
		}
	}
}
