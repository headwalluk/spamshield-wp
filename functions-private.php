<?php
/**
 * Private Functions
 *
 * Internal helpers: settings defaults, configuration getters, logging and
 * environment detection. Everything here is private to the plugin; other code
 * should use the public functions in functions.php and the documented hooks.
 *
 * @package SpamShield_WP
 * @since 0.1.0
 */

namespace SpamShield_WP;

// Block direct access.
defined( 'ABSPATH' ) || die();

// ============================================================================
// Settings
// ============================================================================

/**
 * Get the settings page URL.
 *
 * @since 3.1.0
 * @param string $tab_slug A SETTINGS_TAB_* value, or empty for the default tab.
 * @return string The URL.
 */
function get_settings_page_url( string $tab_slug = '' ): string {
	$query_args = array( 'page' => SETTINGS_PAGE_SLUG );

	if ( '' !== $tab_slug ) {
		$query_args['tab'] = $tab_slug;
	}

	return add_query_arg( $query_args, admin_url( 'admin.php' ) );
}

/**
 * Get the subject prefix for a message SpamShield is unsure about, without a trailing space.
 *
 * @since 0.3.0
 * @return string The prefix; empty to mark nothing.
 */
function get_neutral_subject_prefix(): string {
	$stored_prefix = Plugin::instance()->get_settings()->get_string( OPTION_NEUTRAL_SUBJECT_PREFIX );

	/**
	 * Filter the subject prefix on messages delivered with a neutral verdict.
	 *
	 * @since 0.3.0
	 *
	 * @param string $stored_prefix The prefix from the settings; empty for none.
	 */
	$filtered_prefix = apply_filters( 'spamshield_neutral_subject_prefix', $stored_prefix );

	return is_string( $filtered_prefix ) ? trim( $filtered_prefix ) : trim( $stored_prefix );
}

/**
 * Build the direct-email offer a module adds to its host's response for a message SpamShield refused.
 *
 * @since 0.4.0
 * @param string $address The address to offer.
 * @param string $subject The configured subject; empty for "Website enquiry" and the site's domain.
 * @return array{address:string,subject:string,label:string} The offer.
 */
function build_direct_email_offer( string $address, string $subject ): array {
	return array(
		'address' => $address,
		/* translators: %s is the site's domain name */
		'subject' => '' !== trim( $subject ) ? trim( $subject ) : sprintf( __( 'Website enquiry: %s', 'spamshield-wp' ), (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
		'label'   => __( 'Send your message by email instead', 'spamshield-wp' ),
	);
}

/**
 * Split a list of country codes on commas and whitespace, upper-cased, without repeats.
 *
 * @since 0.4.0
 * @param string $raw_codes The list, e.g. "br, by ru".
 * @return array<int,string> The codes, in the order given; not checked against the country list.
 */
function parse_country_codes( string $raw_codes ): array {
	$split_codes = preg_split( '/[\s,]+/', strtoupper( $raw_codes ), -1, PREG_SPLIT_NO_EMPTY );

	return array_values( array_unique( is_array( $split_codes ) ? $split_codes : array() ) );
}

/**
 * Check a country code against the country list.
 *
 * @since 0.4.0
 * @param string $country_code An upper-case ISO 3166-1 alpha-2 code.
 * @return bool True when it is a known country.
 */
function is_known_country_code( string $country_code ): bool {
	return 1 === preg_match( COUNTRY_CODE_PATTERN, $country_code ) && array_key_exists( $country_code, get_english_country_names() );
}

/**
 * Get a country's name in the admin's language, or in English when PHP's intl extension can't name it.
 *
 * @since 0.4.0
 * @param string $country_code An upper-case ISO 3166-1 alpha-2 code.
 * @return string The name, or the code itself for an unknown one.
 */
function get_country_name( string $country_code ): string {
	$english_names = get_english_country_names();
	$country_name  = $english_names[ $country_code ] ?? $country_code;

	if ( isset( $english_names[ $country_code ] ) && class_exists( '\Locale' ) ) {
		$display_name = \Locale::getDisplayRegion( '-' . $country_code, get_user_locale() );

		// intl answers "Unknown Region" (in English) for a code its data lacks.
		if ( is_string( $display_name ) && '' !== $display_name && 'Unknown Region' !== $display_name ) {
			$country_name = $display_name;
		}
	}

	return $country_name;
}

/**
 * Get the site's country rule as the API's policy.countryRestriction.
 *
 * @since 0.4.0
 * @return array{mode:string,countryCodes:array<int,string>}|null The rule, or null when off or no countries are listed.
 */
function get_country_rule(): ?array {
	$rule_mode     = Plugin::instance()->get_settings()->get_string( OPTION_COUNTRY_RULE_MODE );
	$country_codes = array_values( array_filter( parse_country_codes( Plugin::instance()->get_settings()->get_string( OPTION_COUNTRY_RULE_CODES ) ), __NAMESPACE__ . '\is_known_country_code' ) );
	$is_in_force   = in_array( $rule_mode, array( COUNTRY_RULE_BLOCK_LIST, COUNTRY_RULE_ALLOW_LIST ), true ) && ! empty( $country_codes );

	return $is_in_force ? array(
		'mode'         => $rule_mode,
		'countryCodes' => $country_codes,
	) : null;
}

/**
 * Check whether a country breaks the site's country rule.
 *
 * @since 0.4.0
 * @param string $country_code The sender's country code; empty when unknown.
 * @return bool True when the rule is in force and the country is blocked, or not on the allow list.
 */
function is_country_ruled_out( string $country_code ): bool {
	$country_rule = get_country_rule();
	$is_listed    = null !== $country_rule && in_array( strtoupper( $country_code ), $country_rule['countryCodes'], true );

	return null !== $country_rule && '' !== $country_code && ( COUNTRY_RULE_BLOCK_LIST === $country_rule['mode'] ? $is_listed : ! $is_listed );
}

/**
 * Get the site's script rule as the API's policy.scriptRestriction.
 *
 * @since 0.4.0
 * @return array<string,float>|null The rule, e.g. {nonLatin: 0.2}, or null when off.
 */
function get_script_rule(): ?array {
	$script_rule = Plugin::instance()->get_settings()->get_string( OPTION_SCRIPT_RULE );

	return isset( SCRIPT_RULE_API_NAMES[ $script_rule ] ) ? array( SCRIPT_RULE_API_NAMES[ $script_rule ] => SCRIPT_RULE_THRESHOLD ) : null;
}

/**
 * Check whether the site refuses messages sent from data-centre addresses.
 *
 * @since 0.4.0
 * @return bool True when it does.
 */
function is_blocking_data_centres(): bool {
	return Plugin::instance()->get_settings()->get_bool( OPTION_BLOCK_DATA_CENTRES );
}

/**
 * Build the policy block a kind's request body takes from the site-wide rules.
 *
 * @since 0.4.0
 * @param string $kind An API_KIND_* value.
 * @return array<string,mixed> The block; empty when the kind takes none or no rule is in force.
 */
function get_policy_block( string $kind ): array {
	$policy_block = array();

	if ( in_array( $kind, API_KINDS_WITH_POLICY, true ) ) {
		$policy_block = array_filter(
			array(
				'countryRestriction' => get_country_rule(),
				'scriptRestriction'  => get_script_rule(),
			)
		);
	}

	return $policy_block;
}

/**
 * Delete every transient whose name starts with a prefix.
 *
 * With a persistent object cache the transients aren't in the options table; they expire on
 * their own.
 *
 * @since 0.3.0
 * @param string $transient_prefix The prefix, e.g. spamshield_ip_.
 */
function delete_transients_with_prefix( string $transient_prefix ): void {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No API deletes transients by name pattern.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_' . $transient_prefix ) . '%',
			$wpdb->esc_like( '_transient_timeout_' . $transient_prefix ) . '%'
		)
	);
}

/**
 * Forget everything learned from the API server: its caches and the health record.
 *
 * Called when the API server or the stored key changes, so no answer, back-off or failure
 * from the old one carries over. IP reputation entries also carry their server and a fingerprint
 * of their key, so ones a sweep can't reach are ignored.
 *
 * @since 0.3.0
 * @param string $change_description What changed, for the log, such as "API server".
 */
function clear_api_caches( string $change_description ): void {
	// Named deletes reach a persistent object cache; the prefix sweeps only the options table.
	delete_transient( TRANSIENT_API_CAPABILITIES );
	delete_transient( TRANSIENT_API_BACKOFF );
	delete_transients_with_prefix( TRANSIENT_API_PREFIX );
	delete_transients_with_prefix( TRANSIENT_IP_PREFIX );
	delete_option( OPTION_API_HEALTH );
	write_log( LOG_LEVEL_INFO, sprintf( '%s changed; API caches and the health record cleared.', $change_description ) );
}

// ============================================================================
// Configuration — every wp-config.php constant the plugin honours is read here.
// ============================================================================

/**
 * Get the site's SpamShield API key: SPAMSHIELD_API_KEY, else the stored setting, else null.
 *
 * A defined constant wins even when malformed, so a bad wp-config.php value is reported
 * rather than hidden by the setting. A malformed key is logged once per request.
 *
 * @since 0.2.0
 * @return string|null An ss_ key, or null.
 */
function get_api_key(): ?string {
	static $is_resolved = false;
	static $api_key     = null;

	if ( ! $is_resolved ) {
		$is_resolved   = true;
		$key_source    = is_api_key_from_constant() ? CONFIG_API_KEY : OPTION_API_KEY;
		$source_value  = is_api_key_from_constant() ? constant( CONFIG_API_KEY ) : get_stored_api_key();
		$candidate_key = is_string( $source_value ) ? trim( $source_value ) : '';

		if ( '' === $candidate_key && OPTION_API_KEY === $key_source ) {
			// Not configured; the API client reports it as not_configured.
		} elseif ( 1 === preg_match( API_KEY_PATTERN, $candidate_key ) ) {
			$api_key = $candidate_key;
		} elseif ( 1 === preg_match( LEGACY_API_KEY_PATTERN, $candidate_key ) ) {
			write_log( LOG_LEVEL_ERROR, $key_source . ' holds a legacy 32-character key, which the v3 API refuses. Create a new ss_ key.' );
		} else {
			write_log( LOG_LEVEL_ERROR, sprintf( '%s is not an ss_ key (ss_ and 40 letters and digits); it has %d characters. Ignoring it.', $key_source, strlen( $candidate_key ) ) );
		}
	}

	return $api_key;
}

/**
 * Check whether the API key is fixed by the SPAMSHIELD_API_KEY constant.
 *
 * @since 0.7.0
 * @return bool True when the constant is defined.
 */
function is_api_key_from_constant(): bool {
	return defined( CONFIG_API_KEY );
}

/**
 * Get the API key stored as a setting, whether or not the constant overrides it.
 *
 * @since 0.7.0
 * @return string The stored key, or an empty string.
 */
function get_stored_api_key(): string {
	return trim( Plugin::instance()->get_settings()->get_string( OPTION_API_KEY ) );
}

/**
 * Get a loggable hint for an API key, in the server's own ss_ABCD…WXYZ form.
 *
 * @since 0.2.0
 * @param string $api_key The key.
 * @return string The hint; never the whole key.
 */
function get_api_key_hint( string $api_key ): string {
	$hint = '(none)';

	if ( strlen( $api_key ) > 12 ) {
		$hint = substr( $api_key, 0, 7 ) . '…' . substr( $api_key, -4 );
	} elseif ( '' !== $api_key ) {
		$hint = '(too short to hint)';
	} else {
		// Empty key; the default hint applies.
	}

	return $hint;
}

/**
 * Get the host sent as X-Caller: home_url()'s host, lower-cased.
 *
 * @since 0.2.0
 * @return string The host, or an empty string if home_url() has none.
 */
function get_caller_host(): string {
	return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
}


/**
 * Check whether the API base URL is fixed by the SPAMSHIELD_API_BASE_URL constant.
 *
 * @since 0.3.0
 * @return bool True when the constant is defined.
 */
function is_api_base_url_from_constant(): bool {
	return defined( CONFIG_API_BASE_URL );
}




/**
 * Get how many days activity entries are kept.
 *
 * @since 0.6.0
 * @return int Days, within the retention bounds.
 */
function get_activity_retention_days(): int {
	return Plugin::instance()->get_settings()->get_int( OPTION_ACTIVITY_RETENTION_DAYS );
}

/**
 * Check whether the dashboard widget is shown: the setting, then the spamshield_dashboard_widget_enabled filter.
 *
 * @since 0.6.0
 * @return bool True to show it.
 */
function is_dashboard_widget_enabled(): bool {
	$is_enabled = Plugin::instance()->get_settings()->get_bool( OPTION_DASHBOARD_WIDGET );

	/**
	 * Filter whether the SpamShield dashboard widget is shown. Runs after the setting.
	 *
	 * @since 0.6.0
	 *
	 * @param bool $is_enabled The setting.
	 */
	return (bool) apply_filters( 'spamshield_dashboard_widget_enabled', $is_enabled );
}


/**
 * Get the SpamShield API base URL, without a trailing slash, resolved once per request.
 *
 * @since 0.1.0
 * @return string HTTPS base URL, or an empty string when the configured one is not valid.
 */
function get_api_base_url(): string {
	static $api_base_url = null;

	if ( null === $api_base_url ) {
		$api_base_url = resolve_api_base_url();
	}

	return $api_base_url;
}

/**
 * Work out the API base URL from the constant, the setting, the default and the filter.
 *
 * Precedence: the SPAMSHIELD_API_BASE_URL constant, then the spamshield_api_base_url
 * option, then DEFAULT_API_BASE_URL; the spamshield_api_base_url filter runs over the result.
 * An invalid result is not replaced by the default, so the key and submissions never go to a
 * server the site didn't choose: the API client sends nothing and reports bad_base_url.
 *
 * @since 0.10.0
 * @return string HTTPS base URL, or an empty string when the result is not valid.
 */
function resolve_api_base_url(): string {
	$stored_url    = Plugin::instance()->get_settings()->get_string( OPTION_API_BASE_URL );
	$candidate_url = '' !== $stored_url ? $stored_url : DEFAULT_API_BASE_URL;
	$api_base_url  = '';

	if ( is_api_base_url_from_constant() ) {
		$candidate_url = constant( CONFIG_API_BASE_URL );
	}

	/**
	 * Filter the SpamShield API base URL.
	 *
	 * The result must be an https URL with a host and no path. Anything else leaves the API
	 * unconfigured: nothing is sent, and every submission goes through unchecked.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $candidate_url The constant if defined, else the setting, else the default.
	 */
	$candidate_url = apply_filters( 'spamshield_api_base_url', $candidate_url );

	if ( is_valid_api_base_url( $candidate_url ) ) {
		$api_base_url = untrailingslashit( $candidate_url );
	} else {
		write_log( LOG_LEVEL_ERROR, 'The API base URL is not the root of an https server (no path, query or fragment), so nothing is sent to the API. Check ' . CONFIG_API_BASE_URL . ', the setting and the spamshield_api_base_url filter.' );
	}

	return $api_base_url;
}

/**
 * Check that a value is usable as the API base URL.
 *
 * @since 0.1.0
 * @param mixed $candidate_url Value from the constant or the filter.
 * @return bool True for an https URL with a host and no path, query or fragment.
 */
function is_valid_api_base_url( mixed $candidate_url ): bool {
	$is_valid = false;

	if ( is_string( $candidate_url ) && '' !== $candidate_url ) {
		$url_parts = wp_parse_url( $candidate_url );

		// The /v3 prefix is added per request, so a base URL ending in /v3 would double it.
		$is_valid = is_array( $url_parts )
			&& 'https' === strtolower( $url_parts['scheme'] ?? '' )
			&& '' !== ( $url_parts['host'] ?? '' )
			&& in_array( $url_parts['path'] ?? '', array( '', '/' ), true )
			&& ! isset( $url_parts['query'] )
			&& ! isset( $url_parts['fragment'] );
	}

	return $is_valid;
}

/**
 * Get the HTTP header the operator's trusted proxy writes the client address into.
 *
 * @since 0.3.0
 * @return string Header name, e.g. X-Forwarded-For; empty when no proxy is configured.
 */
function get_trusted_proxy_header(): string {
	return trim( Plugin::instance()->get_settings()->get_string( OPTION_TRUSTED_PROXY_HEADER ) );
}

/**
 * Get the operator's trusted proxy ranges, one CIDR range or address per stored line.
 *
 * @since 0.3.0
 * @return array<int,string> The ranges, blank lines removed.
 */
function get_trusted_proxy_ranges(): array {
	$stored_ranges = Plugin::instance()->get_settings()->get_string( OPTION_TRUSTED_PROXY_RANGES );

	return array_values( array_filter( array_map( 'trim', preg_split( '/[\s,]+/', $stored_ranges ) ) ) );
}

/**
 * Get Cloudflare's IP ranges, as shipped or as filtered.
 *
 * @since 0.3.0
 * @return array<int,string> CIDR ranges.
 */
function get_cloudflare_ip_ranges(): array {
	/**
	 * Filter the Cloudflare IP ranges trusted to send CF-Connecting-IP.
	 *
	 * Return an empty array on a site that is not behind Cloudflare and never will be.
	 *
	 * @since 0.3.0
	 *
	 * @param array<int,string> $cloudflare_ranges CIDR ranges.
	 */
	$filtered_ranges = apply_filters( 'spamshield_cloudflare_ip_ranges', CLOUDFLARE_IP_RANGES );

	return is_array( $filtered_ranges ) ? array_values( array_filter( $filtered_ranges, 'is_string' ) ) : CLOUDFLARE_IP_RANGES;
}


/**
 * Normalise an IP address: validated, compressed, and IPv4-mapped IPv6 turned into IPv4.
 *
 * @param mixed $candidate_ip A value that may hold an IP address.
 * @return string|null The normalised address, or null when it is not one.
 */
function normalise_ip( mixed $candidate_ip ): ?string {
	$normalised_ip = null;
	$trimmed_ip    = is_string( $candidate_ip ) ? trim( $candidate_ip ) : '';

	if ( '' !== $trimmed_ip && false !== filter_var( $trimmed_ip, FILTER_VALIDATE_IP ) ) {
		$packed_ip = (string) inet_pton( $trimmed_ip );

		if ( 16 === strlen( $packed_ip ) && str_starts_with( $packed_ip, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			$packed_ip = substr( $packed_ip, 12 );
		}

		$normalised_ip = (string) inet_ntop( $packed_ip );
	}

	return $normalised_ip;
}

/**
 * Check whether an address is public: not private, loopback, link-local or reserved.
 *
 * @param string $ip A normalised address.
 * @return bool True for a public address.
 */
function is_public_ip( string $ip ): bool {
	return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
}

/**
 * Check that a value is a CIDR range or a single address.
 *
 * @param string $candidate_range The value, e.g. 10.0.0.0/8, 2001:db8::/32 or 10.0.0.5.
 * @return bool True when it parses.
 */
function is_valid_ip_range( string $candidate_range ): bool {
	return null !== parse_ip_range( $candidate_range );
}

/**
 * Parse one CIDR range or single address.
 *
 * @param string $raw_range The range.
 * @return array{network:string,bits:int}|null The packed network and prefix length, or null.
 */
function parse_ip_range( string $raw_range ): ?array {
	$parsed_range = null;
	$range_parts  = explode( '/', trim( $raw_range ), 2 );
	$network_ip   = normalise_ip( $range_parts[0] );

	if ( null !== $network_ip ) {
		$packed_network = (string) inet_pton( $network_ip );
		$max_bits       = strlen( $packed_network ) * 8;
		$prefix_text    = $range_parts[1] ?? (string) $max_bits;

		if ( ctype_digit( $prefix_text ) && (int) $prefix_text <= $max_bits ) {
			$parsed_range = array(
				'network' => $packed_network,
				'bits'    => (int) $prefix_text,
			);
		}
	}

	return $parsed_range;
}

/**
 * Explain a visitor-IP warning to a site operator.
 *
 * @since 0.3.0
 * @param Visitor_Ip $visitor_ip The resolution carrying the warning.
 * @return string Translated sentence; empty when there is no warning.
 */
function get_visitor_ip_warning_explanation( Visitor_Ip $visitor_ip ): string {
	$explanation = '';
	$remote_addr = (string) $visitor_ip->get_remote_addr();

	switch ( $visitor_ip->get_warning() ) {
		case IP_WARNING_PRIVATE_REMOTE_ADDR:
			/* translators: 1: an IP address such as 10.0.0.1, 2: the plugin name, SpamShield */
			$explanation = sprintf( __( 'Requests reach this site from a private address (%1$s), so %2$s is probably behind a proxy it cannot see through, and every visitor would share that address. Set the trusted proxy under %2$s, Settings, Advanced.', 'spamshield-wp' ), $remote_addr, PLUGIN_NAME );
			break;

		case IP_WARNING_CLOUDFLARE_NO_HEADER:
			/* translators: %s is an IP address such as 162.158.1.1 */
			$explanation = sprintf( __( 'A request came from a Cloudflare address (%s) without a usable CF-Connecting-IP header, so the visitor\'s address could not be found.', 'spamshield-wp' ), $remote_addr );
			break;

		case IP_WARNING_PROXY_HEADER_UNUSABLE:
			/* translators: 1: an HTTP header name such as X-Forwarded-For, 2: the plugin name, SpamShield */
			$explanation = sprintf( __( 'The trusted proxy\'s %1$s header held no usable visitor address. Check the trusted proxy settings under %2$s, Settings, Advanced.', 'spamshield-wp' ), get_trusted_proxy_header(), PLUGIN_NAME );
			break;

		case IP_WARNING_INVALID_REMOTE_ADDR:
			$explanation = __( 'The web server did not pass PHP a valid client address (REMOTE_ADDR), so visitors cannot be identified.', 'spamshield-wp' );
			break;

		default:
			// No warning.
			break;
	}

	return $explanation;
}

/**
 * Get the logging threshold.
 *
 * SPAMSHIELD_LOG_LEVEL when it names a known level, otherwise debug with
 * WP_DEBUG on and warning without.
 *
 * @since 0.1.0
 * @return string One of the LOG_LEVEL_* values.
 */
function get_log_level(): string {
	static $log_level = null;

	if ( null === $log_level ) {
		$log_level        = ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? LOG_LEVEL_DEBUG : LOG_LEVEL_WARNING;
		$configured_level = defined( CONFIG_LOG_LEVEL ) ? constant( CONFIG_LOG_LEVEL ) : null;
		$normalised_level = is_string( $configured_level ) ? strtolower( trim( $configured_level ) ) : '';
		$is_known_level   = array_key_exists( $normalised_level, LOG_LEVEL_SEVERITIES );

		if ( null === $configured_level ) {
			// Not configured; the WP_DEBUG-based default applies.
		} elseif ( $is_known_level ) {
			$log_level = $normalised_level;
		} else {
			// Written directly: write_log() depends on this function.
			error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The plugin's logger.
				sprintf(
					'%s [%s]: %s must be one of %s; using %s.',
					LOG_TAG,
					LOG_LEVEL_ERROR,
					CONFIG_LOG_LEVEL,
					implode( ', ', array_keys( LOG_LEVEL_SEVERITIES ) ),
					$log_level
				)
			);
		}
	}

	return $log_level;
}

// ============================================================================
// Logging
// ============================================================================

/**
 * Write a message to the PHP error log when its level is within the threshold.
 *
 * An unrecognised level is written as an error, so a typo never hides a message.
 *
 * @since 0.1.0
 * @param string $level   One of the LOG_LEVEL_* values.
 * @param string $message The message.
 */
function write_log( string $level, string $message ): void {
	$severity = LOG_LEVEL_SEVERITIES[ $level ] ?? LOG_LEVEL_SEVERITIES[ LOG_LEVEL_ERROR ];

	if ( $severity <= LOG_LEVEL_SEVERITIES[ get_log_level() ] ) {
		error_log( sprintf( '%s [%s]: %s', LOG_TAG, $level, $message ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The plugin's logger.
	}
}

// ============================================================================
// Environment
// ============================================================================

/**
 * Check whether the old Spam Shield plugin (spam-shield 2.x) is loaded.
 *
 * Only reliable from plugins_loaded, once every plugin file has run.
 *
 * @since 0.1.0
 * @return bool True when the legacy plugin's version constant or main class exists.
 */
function is_legacy_plugin_active(): bool {
	return defined( LEGACY_PLUGIN_VERSION_CONSTANT ) || class_exists( LEGACY_PLUGIN_CLASS, false );
}
