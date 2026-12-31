<?php
/**
 * Settings
 *
 * @package SpamShield_WP
 * @since 0.3.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Reads and sanitises the plugin's settings: typed getters for core's, and read_option() for a module's.
 *
 * The rules here hold no translated text, so a setting can be read before init, when WordPress
 * doesn't allow translating yet. Settings_Page adds the labels.
 *
 * @since 0.3.0
 */
class Settings {

	/**
	 * Core's rules, keyed by option key; null until first used.
	 *
	 * @since 3.1.0
	 * @var ?array<string,array<string,mixed>>
	 */
	private ?array $rules = null;

	/**
	 * Option keys whose stored value has been reported this request.
	 *
	 * @since 3.1.0
	 * @var array<string,true>
	 */
	private array $reported_keys = array();

	/**
	 * Get a text setting.
	 *
	 * @since 3.1.0
	 * @param string $option_key An OPTION_* key.
	 * @return string The value, or its default when unset or not valid.
	 * @throws \LogicException When the key is not a text setting.
	 */
	public function get_string( string $option_key ): string {
		$value = $this->read_option( $option_key, $this->get_rule( $option_key ) );

		if ( ! is_string( $value ) ) {
			throw new \LogicException( esc_html( $option_key . ' is not a text setting.' ) );
		}

		return $value;
	}

	/**
	 * Get a whole-number setting.
	 *
	 * @since 3.1.0
	 * @param string $option_key An OPTION_* key.
	 * @return int The value, within its bounds, or its default when unset or not a number.
	 * @throws \LogicException When the key is not a number setting.
	 */
	public function get_int( string $option_key ): int {
		$value = $this->read_option( $option_key, $this->get_rule( $option_key ) );

		if ( ! is_int( $value ) ) {
			throw new \LogicException( esc_html( $option_key . ' is not a number setting.' ) );
		}

		return $value;
	}

	/**
	 * Get an on/off setting.
	 *
	 * @since 3.1.0
	 * @param string $option_key An OPTION_* key.
	 * @return bool The value, or its default when unset or not valid.
	 * @throws \LogicException When the key is not an on/off setting.
	 */
	public function get_bool( string $option_key ): bool {
		$value = $this->read_option( $option_key, $this->get_rule( $option_key ) );

		if ( ! is_bool( $value ) ) {
			throw new \LogicException( esc_html( $option_key . ' is not an on/off setting.' ) );
		}

		return $value;
	}

	/**
	 * Get the rule for one of core's settings: type, default, bounds, choices and sanitiser.
	 *
	 * @since 3.1.0
	 * @param string $option_key An OPTION_* key.
	 * @return array<string,mixed> The rule.
	 * @throws \LogicException When the key is not one of core's settings.
	 */
	public function get_rule( string $option_key ): array {
		if ( null === $this->rules ) {
			$this->rules = $this->build_rules();
		}

		if ( ! isset( $this->rules[ $option_key ] ) ) {
			throw new \LogicException( esc_html( $option_key . ' is not a setting.' ) );
		}

		return $this->rules[ $option_key ];
	}

	/**
	 * Read an option by its schema entry, typed and defaulted. An unset option reads as its default, never as 0.
	 *
	 * A stored value of the wrong type reads as the default, and a number outside its bounds as
	 * the nearest bound. Either is logged once per request, without the value.
	 *
	 * @since 3.1.0
	 * @param string              $option_key   The option name.
	 * @param array<string,mixed> $schema_entry The schema entry (see Option_Schema).
	 * @return mixed The value.
	 */
	public function read_option( string $option_key, array $schema_entry ): mixed {
		$stored_value = get_option( $option_key, null );
		$typed_value  = null === $stored_value ? $schema_entry['default'] : $this->cast( $stored_value, $schema_entry );

		if ( null === $typed_value ) {
			$this->report_once( $option_key, 'is not valid; using the default' );
			$typed_value = $schema_entry['default'];
		} elseif ( null !== $stored_value && is_int( $typed_value ) && (int) $stored_value !== $typed_value ) {
			$this->report_once( $option_key, sprintf( 'is outside its range; using %d', $typed_value ) );
		} else {
			// Unset, or valid as stored.
		}

		return $typed_value;
	}

	/**
	 * Sanitise a submitted value by its schema entry.
	 *
	 * @since 3.1.0
	 * @param mixed               $raw_value    The value from the form; null when the field was absent.
	 * @param array<string,mixed> $schema_entry The schema entry (see Option_Schema).
	 * @return mixed The value, or a WP_Error saying why it was refused.
	 */
	public function sanitize( mixed $raw_value, array $schema_entry ): mixed {
		$type            = (string) ( $schema_entry['type'] ?? Option_Schema::TYPE_STRING );
		$sanitized_value = null;

		if ( isset( $schema_entry['sanitize'] ) && is_callable( $schema_entry['sanitize'] ) ) {
			$sanitized_value = call_user_func( $schema_entry['sanitize'], $raw_value );
		} elseif ( Option_Schema::TYPE_BOOL === $type ) {
			// An unticked checkbox is absent from the form.
			$sanitized_value = (bool) filter_var( $raw_value, FILTER_VALIDATE_BOOLEAN );
		} elseif ( Option_Schema::TYPE_INT === $type ) {
			$sanitized_value = $this->sanitize_int( $raw_value, $schema_entry );
		} elseif ( Option_Schema::TYPE_EMAIL === $type ) {
			$sanitized_value = $this->sanitize_email( $raw_value );
		} elseif ( Option_Schema::TYPE_URL === $type ) {
			$sanitized_value = is_string( $raw_value ) ? esc_url_raw( trim( $raw_value ) ) : '';
		} elseif ( Option_Schema::TYPE_ENUM === $type ) {
			$sanitized_value = $this->is_choice( $raw_value, $schema_entry ) ? $raw_value : new \WP_Error( 'spamshield_invalid_choice', __( 'That is not one of the choices.', 'spamshield-wp' ) );
		} elseif ( Option_Schema::TYPE_TEXT === $type ) {
			$sanitized_value = is_string( $raw_value ) ? sanitize_textarea_field( $raw_value ) : '';
		} else {
			$sanitized_value = is_string( $raw_value ) ? $this->truncate( sanitize_text_field( $raw_value ), $schema_entry ) : '';
		}

		return $sanitized_value;
	}

	/**
	 * Sanitise the API key: an ss_ key replaces the stored one, and empty keeps it.
	 *
	 * The field never shows the stored key, so an empty submission means "unchanged".
	 * delete_option() is the way to remove it.
	 *
	 * @param mixed $raw_value The submitted value.
	 * @return string|\WP_Error The key to store, or why it was refused.
	 */
	public function sanitize_api_key( mixed $raw_value ): string|\WP_Error {
		$candidate_key = is_string( $raw_value ) ? trim( $raw_value ) : '';
		$result        = new \WP_Error( 'spamshield_invalid_api_key', __( 'An API key is ss_ followed by 40 letters and digits. Check it was copied in full.', 'spamshield-wp' ) );

		if ( '' === $candidate_key ) {
			$result = get_stored_api_key();
		} elseif ( 1 === preg_match( API_KEY_PATTERN, $candidate_key ) ) {
			$result = $candidate_key;
		} elseif ( 1 === preg_match( LEGACY_API_KEY_PATTERN, $candidate_key ) ) {
			/* translators: %1$s is the plugin name, SpamShield */
			$result = new \WP_Error( 'spamshield_legacy_api_key', sprintf( __( 'That is an old-style key, which this version of %1$s cannot use. Create a new key in your %1$s account.', 'spamshield-wp' ), PLUGIN_NAME ) );
		} else {
			// Refused; the error stands.
		}

		return $result;
	}

	/**
	 * Sanitise the API server URL: empty, or the root of an https server.
	 *
	 * @param mixed $raw_value The submitted value.
	 * @return string|\WP_Error The URL without a trailing slash, empty, or why it was refused.
	 */
	public function sanitize_api_base_url( mixed $raw_value ): string|\WP_Error {
		$candidate_url = is_string( $raw_value ) ? trim( $raw_value ) : '';
		$result        = new \WP_Error( 'spamshield_invalid_api_base_url', __( 'The API server must be an https address with no path, such as https://api.example.com.', 'spamshield-wp' ) );

		if ( '' === $candidate_url ) {
			$result = '';
		} elseif ( is_valid_api_base_url( $candidate_url ) ) {
			$result = untrailingslashit( esc_url_raw( $candidate_url, array( 'https' ) ) );
		} else {
			// Refused; the error stands.
		}

		return $result;
	}

	/**
	 * Sanitise the country list, naming every code that isn't a known country.
	 *
	 * @param mixed $raw_value The submitted value.
	 * @return string|\WP_Error The codes, sorted and comma-separated, or why they were refused.
	 */
	public function sanitize_country_codes( mixed $raw_value ): string|\WP_Error {
		$country_codes = parse_country_codes( is_string( $raw_value ) ? sanitize_text_field( $raw_value ) : '' );
		$unknown_codes = array_filter( $country_codes, fn( $country_code ) => ! is_known_country_code( $country_code ) );
		$result        = new \WP_Error(
			'spamshield_unknown_country_codes',
			/* translators: %s is a list of entries that are not country codes */
			sprintf( __( 'These are not two-letter country codes: %s', 'spamshield-wp' ), implode( ', ', $unknown_codes ) )
		);

		if ( empty( $unknown_codes ) ) {
			sort( $country_codes );
			$result = implode( ', ', $country_codes );
		}

		return $result;
	}

	/**
	 * Sanitise the proxy header name.
	 *
	 * @param mixed $raw_value The submitted value.
	 * @return string|\WP_Error The header name, empty, or why it was refused.
	 */
	public function sanitize_proxy_header( mixed $raw_value ): string|\WP_Error {
		$header_name = is_string( $raw_value ) ? trim( $raw_value ) : '';
		$result      = $header_name;

		if ( '' !== $header_name && 1 !== preg_match( '/^[A-Za-z0-9-]+$/', $header_name ) ) {
			$result = new \WP_Error( 'spamshield_invalid_proxy_header', __( 'A header name is letters, digits and hyphens only, such as X-Forwarded-For.', 'spamshield-wp' ) );
		}

		return $result;
	}

	/**
	 * Sanitise the proxy ranges, naming every entry that doesn't parse.
	 *
	 * @param mixed $raw_value The submitted value.
	 * @return string|\WP_Error One range per line, or why it was refused.
	 */
	public function sanitize_proxy_ranges( mixed $raw_value ): string|\WP_Error {
		$raw_ranges     = is_string( $raw_value ) ? array_filter( array_map( 'trim', preg_split( '/[\s,]+/', $raw_value ) ) ) : array();
		$invalid_ranges = array_filter( $raw_ranges, fn( $raw_range ) => ! is_valid_ip_range( $raw_range ) );
		$result         = implode( "\n", $raw_ranges );

		if ( ! empty( $invalid_ranges ) ) {
			$result = new \WP_Error(
				'spamshield_invalid_proxy_ranges',
				/* translators: %s is a list of entries that are not IP addresses or ranges */
				sprintf( __( 'These are not IP addresses or ranges: %s', 'spamshield-wp' ), implode( ', ', array_map( 'sanitize_text_field', $invalid_ranges ) ) )
			);
		}

		return $result;
	}

	/**
	 * Build core's rules. Sanitisers are named only where the type's own isn't enough.
	 *
	 * @since 3.1.0
	 * @return array<string,array<string,mixed>> Rules keyed by option key.
	 */
	private function build_rules(): array {
		return array(
			OPTION_API_KEY                  => array(
				'type'     => Option_Schema::TYPE_STRING,
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_api_key' ),
			),
			OPTION_API_BASE_URL             => array(
				'type'     => Option_Schema::TYPE_STRING,
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_api_base_url' ),
			),
			OPTION_DASHBOARD_WIDGET         => array(
				'type'    => Option_Schema::TYPE_BOOL,
				'default' => DEFAULT_DASHBOARD_WIDGET,
			),
			OPTION_COUNTRY_RULE_MODE        => array(
				'type'    => Option_Schema::TYPE_ENUM,
				'default' => DEFAULT_COUNTRY_RULE_MODE,
				'choices' => array_fill_keys( array( COUNTRY_RULE_OFF, COUNTRY_RULE_BLOCK_LIST, COUNTRY_RULE_ALLOW_LIST ), '' ),
			),
			OPTION_COUNTRY_RULE_CODES       => array(
				'type'     => Option_Schema::TYPE_STRING,
				'default'  => DEFAULT_COUNTRY_RULE_CODES,
				'sanitize' => array( $this, 'sanitize_country_codes' ),
			),
			OPTION_SCRIPT_RULE              => array(
				'type'    => Option_Schema::TYPE_ENUM,
				'default' => DEFAULT_SCRIPT_RULE,
				'choices' => array_fill_keys( array( SCRIPT_RULE_OFF, SCRIPT_RULE_NON_LATIN, SCRIPT_RULE_CYRILLIC ), '' ),
			),
			OPTION_BLOCK_DATA_CENTRES       => array(
				'type'    => Option_Schema::TYPE_BOOL,
				'default' => DEFAULT_BLOCK_DATA_CENTRES,
			),
			OPTION_NEUTRAL_SUBJECT_PREFIX   => array(
				'type'       => Option_Schema::TYPE_STRING,
				'default'    => DEFAULT_NEUTRAL_SUBJECT_PREFIX,
				'max_length' => NEUTRAL_PREFIX_MAX_CHARS,
			),
			OPTION_TRUSTED_PROXY_HEADER     => array(
				'type'     => Option_Schema::TYPE_STRING,
				'default'  => DEFAULT_TRUSTED_PROXY_HEADER,
				'sanitize' => array( $this, 'sanitize_proxy_header' ),
			),
			OPTION_TRUSTED_PROXY_RANGES     => array(
				'type'     => Option_Schema::TYPE_TEXT,
				'default'  => DEFAULT_TRUSTED_PROXY_RANGES,
				'sanitize' => array( $this, 'sanitize_proxy_ranges' ),
			),
			OPTION_ACTIVITY_RETENTION_DAYS  => array(
				'type'    => Option_Schema::TYPE_INT,
				'default' => DEFAULT_ACTIVITY_RETENTION_DAYS,
				'min'     => ACTIVITY_RETENTION_MIN_DAYS,
				'max'     => ACTIVITY_RETENTION_MAX_DAYS,
			),
			OPTION_ABILITIES_ENABLED        => array(
				'type'    => Option_Schema::TYPE_BOOL,
				'default' => DEFAULT_ABILITIES_ENABLED,
			),
			OPTION_DELETE_DATA_ON_UNINSTALL => array(
				'type'    => Option_Schema::TYPE_BOOL,
				'default' => DEFAULT_DELETE_DATA_ON_UNINSTALL,
			),
		);
	}

	/**
	 * Cast a stored value to its entry's type, bringing a number within its bounds.
	 *
	 * @since 3.1.0
	 * @param mixed               $stored_value The stored value.
	 * @param array<string,mixed> $schema_entry The schema entry.
	 * @return mixed The typed value, or null when the stored one is not valid.
	 */
	private function cast( mixed $stored_value, array $schema_entry ): mixed {
		$type        = (string) ( $schema_entry['type'] ?? Option_Schema::TYPE_STRING );
		$typed_value = null;

		if ( Option_Schema::TYPE_BOOL === $type ) {
			$typed_value = filter_var( $stored_value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
		} elseif ( Option_Schema::TYPE_INT === $type ) {
			$typed_value = is_numeric( $stored_value ) ? max( (int) ( $schema_entry['min'] ?? PHP_INT_MIN ), min( (int) ( $schema_entry['max'] ?? PHP_INT_MAX ), (int) $stored_value ) ) : null;
		} elseif ( Option_Schema::TYPE_ENUM === $type ) {
			$typed_value = $this->is_choice( $stored_value, $schema_entry ) ? $stored_value : null;
		} else {
			$typed_value = is_scalar( $stored_value ) ? (string) $stored_value : null;
		}

		return $typed_value;
	}

	/**
	 * Check whether a value is one of an entry's choices.
	 *
	 * @since 3.1.0
	 * @param mixed               $candidate_value The value.
	 * @param array<string,mixed> $schema_entry    The schema entry.
	 * @return bool True when it is.
	 */
	private function is_choice( mixed $candidate_value, array $schema_entry ): bool {
		return is_string( $candidate_value ) && is_array( $schema_entry['choices'] ?? null ) && array_key_exists( $candidate_value, $schema_entry['choices'] );
	}

	/**
	 * Log a problem with a stored value, once per option and request.
	 *
	 * @since 3.1.0
	 * @param string $option_key The option.
	 * @param string $problem    The problem, following "The stored value".
	 */
	private function report_once( string $option_key, string $problem ): void {
		if ( ! isset( $this->reported_keys[ $option_key ] ) ) {
			$this->reported_keys[ $option_key ] = true;
			write_log( LOG_LEVEL_WARNING, sprintf( '%s: the stored value %s.', $option_key, $problem ) );
		}
	}

	/**
	 * Sanitise an integer against the entry's bounds.
	 *
	 * @param mixed               $raw_value    The value.
	 * @param array<string,mixed> $schema_entry The schema entry.
	 * @return int|\WP_Error The integer, or why it was refused.
	 */
	private function sanitize_int( mixed $raw_value, array $schema_entry ): int|\WP_Error {
		$minimum = (int) ( $schema_entry['min'] ?? PHP_INT_MIN );
		$maximum = (int) ( $schema_entry['max'] ?? PHP_INT_MAX );
		$result  = new \WP_Error(
			'spamshield_out_of_range',
			/* translators: 1: lowest allowed number, 2: highest allowed number */
			sprintf( __( 'Enter a whole number from %1$d to %2$d.', 'spamshield-wp' ), $minimum, $maximum )
		);

		if ( is_numeric( $raw_value ) && (int) $raw_value >= $minimum && (int) $raw_value <= $maximum ) {
			$result = (int) $raw_value;
		}

		return $result;
	}

	/**
	 * Sanitise an email address; an empty value is allowed.
	 *
	 * @param mixed $raw_value The value.
	 * @return string|\WP_Error The address, empty, or why it was refused.
	 */
	private function sanitize_email( mixed $raw_value ): string|\WP_Error {
		$trimmed_value = is_string( $raw_value ) ? trim( $raw_value ) : '';
		$result        = sanitize_email( $trimmed_value );

		if ( '' !== $trimmed_value && ! is_email( $result ) ) {
			$result = new \WP_Error( 'spamshield_invalid_email', __( 'That is not a valid email address.', 'spamshield-wp' ) );
		}

		return $result;
	}

	/**
	 * Truncate a string to the entry's max_length, if it has one.
	 *
	 * @param string              $value        The value.
	 * @param array<string,mixed> $schema_entry The schema entry.
	 * @return string The value.
	 */
	private function truncate( string $value, array $schema_entry ): string {
		return isset( $schema_entry['max_length'] ) ? mb_substr( $value, 0, (int) $schema_entry['max_length'] ) : $value;
	}
}
