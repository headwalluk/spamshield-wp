<?php
/**
 * Abilities
 *
 * @package SpamShield_WP
 * @since 3.2.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Registers and runs the abilities that let an AI agent set the plugin up and test it, over REST or MCP.
 *
 * Nothing here returns the API key, or anything from the activity log but daily counts. What is
 * left out, and why: docs/developers/abilities.md.
 *
 * The notes on schema fields are not translated: they name the exact values an agent sends and gets
 * back, which a translation would change.
 *
 * @since 3.2.0
 */
class Abilities {

	/**
	 * The settings the abilities read and change.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Build the abilities over the settings they read and change.
	 *
	 * @param Settings $settings The settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Check whether the abilities are on: the setting, then the spamshield_abilities_enabled filter.
	 *
	 * @return bool True when they are.
	 */
	public function is_enabled(): bool {
		$is_enabled = $this->settings->get_bool( OPTION_ABILITIES_ENABLED );

		/**
		 * Filter whether SpamShield's abilities are registered. Runs after the setting.
		 *
		 * @since 3.2.0
		 *
		 * @param bool $is_enabled The setting.
		 */
		return (bool) filter_var( apply_filters( 'spamshield_abilities_enabled', $is_enabled ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Register the ability category.
	 */
	public function register_category(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}

		wp_register_ability_category(
			ABILITY_CATEGORY,
			array(
				'label'       => PLUGIN_NAME,
				'description' => __( 'Set up and test spam protection for this site\'s forms, comments, sign-ups and checkout.', 'spamshield-wp' ),
			)
		);
	}

	/**
	 * Register every ability.
	 */
	public function register_abilities(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}

		$this->register(
			ABILITY_GET_STATUS,
			__( 'Get the spam protection status', 'spamshield-wp' ),
			__( 'Start here. Reports whether spam protection is working: anything that needs fixing, the API server and key in use, the calls left today, each module (the connection to one form, comment or shop plugin) and whether it is checking submissions, and how this request\'s IP address was found.', 'spamshield-wp' ),
			null,
			$this->get_status_schema(),
			'get_status',
			$this->get_meta( true )
		);

		$this->register(
			ABILITY_GET_SETTINGS,
			__( 'Get the spam protection settings', 'spamshield-wp' ),
			__( 'Lists every setting with its value, default, allowed values and what it does. The site-wide settings apply to every module; each module whose plugin is active also has its own. The API key is not included.', 'spamshield-wp' ),
			null,
			$this->get_settings_output_schema(),
			'get_settings',
			$this->get_meta( true )
		);

		$this->register(
			ABILITY_UPDATE_SETTINGS,
			__( 'Change the spam protection settings', 'spamshield-wp' ),
			__( 'Changes the settings given and leaves the rest alone. If any value is refused, nothing is changed. Returns each changed setting\'s previous value, so a change can be undone. A module switched on or off starts or stops with the next request. The country, alphabet and data-centre rules, and refusing messages that might be spam, can stop genuine messages: ask the site\'s owner before turning them on.', 'spamshield-wp' ),
			$this->get_update_input_schema(),
			$this->get_update_output_schema(),
			'update_settings',
			$this->get_meta( false, true )
		);

		$this->register(
			ABILITY_SET_API_KEY,
			__( 'Set the API key', 'spamshield-wp' ),
			__( 'Stores the API key, replacing any stored one. Refused when the key is set in wp-config.php. The key is never returned, only its first and last characters. Run test-connection next, to check that it works.', 'spamshield-wp' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'api_key' => array(
						'type'        => 'string',
						'minLength'   => 1,
						'description' => 'The key from the SpamShield account: ss_ followed by 40 letters and digits.',
					),
				),
				'required'             => array( 'api_key' ),
				'additionalProperties' => false,
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'api_key_hint' => array( 'type' => 'string' ),
				),
			),
			'set_api_key',
			$this->get_meta( false, true )
		);

		$this->register(
			ABILITY_TEST_CONNECTION,
			__( 'Test the API connection', 'spamshield-wp' ),
			__( 'Calls the API with the configured key, and reports whether it was accepted, the daily quota, and why it failed if it did. Uses none of the quota.', 'spamshield-wp' ),
			null,
			$this->get_connection_schema(),
			'test_connection',
			$this->get_meta( true )
		);

		$this->register(
			ABILITY_TEST_MESSAGE,
			__( 'Test a contact message', 'spamshield-wp' ),
			__( 'Sends a made-up contact message to the API for a verdict, with this site\'s country and alphabet rules. Uses one call of the daily quota. Nothing is delivered, or kept in Activity. The message is sent from a reserved test address with no country, so it can\'t show the effect of the country or data-centre rule. It doesn\'t go through a form: to test a form plugin\'s module, submit the form itself. Use made-up details, never a real person\'s.', 'spamshield-wp' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'message' => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => TEST_MESSAGE_MAX_CHARS,
					),
					'subject' => array( 'type' => 'string' ),
					'name'    => array( 'type' => 'string' ),
					'email'   => array( 'type' => 'string' ),
				),
				'required'             => array( 'message' ),
				'additionalProperties' => false,
			),
			$this->get_test_message_schema(),
			'test_message',
			$this->get_meta( false )
		);

		$this->register(
			ABILITY_ACTIVITY_SUMMARY,
			__( 'Summarise recent spam activity', 'spamshield-wp' ),
			__( 'Counts the messages blocked, delivered and refused for flooding on each of the last few days, to show how much spam arrives and when it rose. Returns only counts, never the messages or who sent them. To see those, give the user the links: they open the Activity screen, where the user signs in to WordPress themselves.', 'spamshield-wp' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'days' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => ACTIVITY_RETENTION_MAX_DAYS,
						'default'     => DASHBOARD_DAYS,
						'description' => 'How many days to count, today included.',
					),
				),
				'additionalProperties' => false,
				// Core uses this when no input is sent, and refuses the call without it.
				'default'              => array( 'days' => DASHBOARD_DAYS ),
			),
			$this->get_activity_summary_schema(),
			'get_activity_summary',
			$this->get_meta( true )
		);
	}

	/**
	 * Check that the current user may run the abilities.
	 *
	 * @param mixed $input The ability's input; unused.
	 * @return bool|\WP_Error True, or why not.
	 */
	public function check_permission( mixed $input = null ): bool|\WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by the permission_callback signature.
		/**
		 * Filter the capability a user needs to run SpamShield's abilities.
		 *
		 * @since 3.2.0
		 *
		 * @param string $capability Default 'manage_options', as for the settings page.
		 */
		$capability = apply_filters( 'spamshield_abilities_capability', SETTINGS_CAPABILITY );
		$capability = is_string( $capability ) && '' !== $capability ? $capability : SETTINGS_CAPABILITY;

		// phpcs:ignore WordPress.WP.Capabilities.Undetermined -- manage_options unless a site's own filter changes it.
		return current_user_can( $capability ) ? true : new \WP_Error( 'spamshield_ability_forbidden', __( 'You are not allowed to do that.', 'spamshield-wp' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Run spamshield/get-status.
	 *
	 * @return array<string,mixed> The status.
	 */
	public function get_status(): array {
		$plugin        = Plugin::instance();
		$registry      = $plugin->get_module_registry();
		$health_record = $plugin->get_api_health()->get();
		$visitor_ip    = $plugin->get_visitor_ip();
		$api_key       = get_api_key();
		$module_rows   = array();

		foreach ( $registry->get_modules() as $module_id => $module ) {
			$module_rows[] = array(
				'id'     => $module_id,
				'label'  => $module->get_label(),
				'status' => $registry->get_status( $module_id ),
			);
		}

		return array(
			'plugin_version' => SPAMSHIELD_WP_VERSION,
			'is_active'      => $plugin->is_active(),
			'problems'       => $this->get_problems(),
			'api'            => array(
				'server'          => get_api_base_url(),
				'has_valid_key'   => null !== $api_key,
				'key_hint'        => null === $api_key ? '' : get_api_key_hint( $api_key ),
				'is_key_fixed'    => is_api_key_from_constant(),
				'is_failing'      => $plugin->get_api_health()->is_failing(),
				'last_success_at' => $this->format_time( $health_record['last_success_at'] ),
				'last_failure_at' => $this->format_time( $health_record['last_failure_at'] ),
				'calls_remaining' => $health_record['rate_limit_remaining'],
			),
			'modules'        => $module_rows,
			'request_ip'     => array(
				'ip'          => $visitor_ip->get_ip(),
				'source'      => $visitor_ip->get_source(),
				'remote_addr' => $visitor_ip->get_remote_addr(),
			),
		);
	}

	/**
	 * Run spamshield/get-settings.
	 *
	 * @return array<string,mixed> The site-wide settings, and each detected module's.
	 */
	public function get_settings(): array {
		$module_rows = array();

		foreach ( $this->get_detected_modules() as $module_id => $module ) {
			$module_rows[] = array(
				'id'          => $module_id,
				'label'       => $module->get_label(),
				'description' => $module->get_description(),
				'status'      => Plugin::instance()->get_module_registry()->get_status( $module_id ),
				'settings'    => $this->describe_settings( $this->get_module_entries( $module ) ),
			);
		}

		return array(
			'settings' => $this->describe_settings( $this->get_core_entries() ),
			'modules'  => $module_rows,
		);
	}

	/**
	 * Run spamshield/update-settings: check every value, then store them all, or none.
	 *
	 * @param mixed $input Validated input: settings, and modules keyed by id.
	 * @return array<string,mixed>|\WP_Error What changed, or why nothing did.
	 */
	public function update_settings( mixed $input = null ): array|\WP_Error {
		$input          = is_array( $input ) ? $input : array();
		$module_input   = is_array( $input['modules'] ?? null ) ? $input['modules'] : array();
		$pending_values = $this->sanitize_group( '', $this->get_writable_core_entries(), $input['settings'] ?? null );

		foreach ( $this->get_detected_modules() as $module_id => $module ) {
			$pending_values = array_merge( $pending_values, $this->sanitize_group( $module_id, $this->get_module_entries( $module ), $module_input[ $module_id ] ?? null ) );
		}

		$refusals = array();

		foreach ( $pending_values as $pending_value ) {
			if ( is_wp_error( $pending_value['value'] ) ) {
				$refusals[] = sprintf( '%s: %s', $this->get_setting_path( $pending_value ), $pending_value['value']->get_error_message() );
			}
		}

		return empty( $refusals )
			? $this->store_values( $pending_values )
			: new \WP_Error( 'spamshield_ability_invalid_settings', implode( '; ', $refusals ), array( 'status' => 400 ) );
	}

	/**
	 * Run spamshield/set-api-key.
	 *
	 * @param mixed $input Validated input: api_key.
	 * @return array<string,string>|\WP_Error A hint of the stored key, or why it was refused.
	 */
	public function set_api_key( mixed $input = null ): array|\WP_Error {
		$raw_key = is_array( $input ) && is_string( $input['api_key'] ?? null ) ? trim( $input['api_key'] ) : '';
		$api_key = $this->settings->sanitize_api_key( $raw_key );
		$result  = null;

		if ( is_api_key_from_constant() ) {
			/* translators: %s is the name of a wp-config.php constant */
			$result = new \WP_Error( 'spamshield_ability_key_fixed', sprintf( __( 'The API key is set by %s in wp-config.php, so it can only be changed there.', 'spamshield-wp' ), CONFIG_API_KEY ), array( 'status' => 409 ) );
		} elseif ( '' === $raw_key ) {
			// The sanitiser reads an empty key as "keep the stored one", which suits only the settings form.
			$result = new \WP_Error( 'spamshield_invalid_api_key', __( 'The API key is empty.', 'spamshield-wp' ), array( 'status' => 400 ) );
		} elseif ( is_wp_error( $api_key ) ) {
			$result = new \WP_Error( $api_key->get_error_code(), $api_key->get_error_message(), array( 'status' => 400 ) );
		} else {
			$this->store_option( OPTION_API_KEY, $api_key );

			$result = get_stored_api_key() === $api_key
				? array( 'api_key_hint' => get_api_key_hint( $api_key ) )
				: $this->get_storage_error( 'api_key' );

			write_log( LOG_LEVEL_INFO, sprintf( 'API key set through the Abilities API by user %d.', get_current_user_id() ) );
		}

		return $result;
	}

	/**
	 * Run spamshield/test-connection.
	 *
	 * @return array<string,mixed> The outcome.
	 */
	public function test_connection(): array {
		$api_result   = Plugin::instance()->get_api_client()->get_account();
		$account_body = $api_result->is_success() ? $api_result->get_body() : array();
		$quota        = is_array( $account_body['account']['quota'] ?? null ) ? $account_body['account']['quota'] : array();
		$is_limited   = true === ( $quota['isLimited'] ?? false );

		return array(
			'is_connected'       => $api_result->is_success(),
			'explanation'        => $api_result->is_success() ? '' : Plugin::instance()->get_api_health()->explain_failure_code( $api_result->get_failure_code(), $api_result->get_problem_reason() ),
			'account'            => (string) ( $account_body['account']['title'] ?? '' ),
			'daily_quota'        => $is_limited ? (int) ( $quota['daily'] ?? 0 ) : null,
			'calls_remaining'    => $is_limited ? (int) ( $quota['remaining'] ?? 0 ) : null,
			'is_site_recognised' => is_array( $account_body['caller']['site'] ?? null ),
		);
	}

	/**
	 * Run spamshield/test-message.
	 *
	 * @param mixed $input Validated input: message, and optional subject, name and email.
	 * @return array<string,mixed> The verdict, and what a form would do with it.
	 */
	public function test_message( mixed $input = null ): array {
		$input      = is_array( $input ) ? $input : array();
		$submission = new Submission(
			object_type: API_KIND_CONTACT_MESSAGE,
			reference: 'spamshield-test-message',
			author: array(
				'name'  => sanitize_text_field( (string) ( $input['name'] ?? '' ) ),
				'email' => sanitize_email( (string) ( $input['email'] ?? '' ) ),
			),
			content: array_filter(
				array(
					'subject' => sanitize_text_field( (string) ( $input['subject'] ?? '' ) ),
					// Sent as given, since markup and links count towards the verdict; it is never stored or shown.
					'body'    => wp_check_invalid_utf8( (string) ( $input['message'] ?? '' ) ),
				)
			)
		);
		$verdict    = Plugin::instance()->get_checker()->check_test_submission( $submission );

		if ( $verdict->is_spam() ) {
			$outcome = __( 'A form would refuse this message.', 'spamshield-wp' );
		} elseif ( $verdict->is_neutral() ) {
			$outcome = __( 'A form would deliver this message with the subject prefix, or refuse it if its module is set to refuse messages that might be spam.', 'spamshield-wp' );
		} else {
			$outcome = __( 'A form would deliver this message.', 'spamshield-wp' );
		}

		return array(
			'is_checked' => $verdict->is_checked(),
			'verdict'    => $verdict->get_verdict(),
			'outcome'    => $outcome,
			'score'      => $verdict->get_score(),
			'reasons'    => $verdict->get_reason_messages(),
		);
	}

	/**
	 * Run spamshield/get-activity-summary.
	 *
	 * @since 3.3.0
	 *
	 * @param mixed $input Validated input: days, a numeric string when it comes from a URL.
	 * @return array<string,mixed>|\WP_Error Counts per day and in total, with links to Activity, or why they couldn't be read.
	 */
	public function get_activity_summary( mixed $input = null ): array|\WP_Error {
		global $wpdb;

		$activity_log = Plugin::instance()->get_activity_log();
		$day_count    = is_array( $input ) && is_numeric( $input['days'] ?? null ) ? (int) $input['days'] : DASHBOARD_DAYS;
		$day_count    = max( 1, min( ACTIVITY_RETENTION_MAX_DAYS, $day_count ) );

		// On multisite, a site may be asked before its first admin visit creates the table.
		$activity_log->maybe_install();

		$daily_counts = $activity_log->get_daily_counts( $day_count );
		$read_error   = $wpdb->last_error;

		if ( '' !== $read_error ) {
			// A failed read comes back as zeros, which would look like a site with no spam.
			write_log( LOG_LEVEL_ERROR, sprintf( 'Activity summary not read: %s', $read_error ) );

			$result = new \WP_Error( 'spamshield_ability_activity_unreadable', __( 'The activity counts could not be read from the database.', 'spamshield-wp' ), array( 'status' => 500 ) );
		} else {
			$oldest_entry_time = $activity_log->get_oldest_entry_time();
			$totals            = array_fill_keys( array_keys( reset( $daily_counts ) ), 0 );
			$day_rows          = array();

			foreach ( $daily_counts as $day_key => $day_counts ) {
				$day_rows[] = array_merge( array( 'date' => $day_key ), $day_counts );

				foreach ( $day_counts as $view => $view_count ) {
					$totals[ $view ] += $view_count;
				}
			}

			$result = array(
				'timezone'        => wp_timezone_string(),
				'oldest_entry_at' => $this->format_time( $oldest_entry_time ),
				'totals'          => $totals,
				'days'            => $day_rows,
				'links'           => $this->get_activity_links( $day_count ),
			);
		}

		return $result;
	}

	/**
	 * Get a link to each Activity view, over the shortest period the screen offers that covers the days.
	 *
	 * @param int $day_count How many days, today included.
	 * @return array<string,string> URLs keyed by Activity_Log::VIEW_*.
	 */
	private function get_activity_links( int $day_count ): array {
		$activity_links = array();

		if ( 1 === $day_count ) {
			$period_args = array( 'period' => 'today' );
		} elseif ( $day_count <= 7 ) {
			$period_args = array( 'period' => '7d' );
		} elseif ( $day_count <= 30 ) {
			$period_args = array( 'period' => '30d' );
		} else {
			// Any time.
			$period_args = array();
		}

		foreach ( Activity_Log::VIEWS as $view ) {
			$activity_links[ $view ] = get_activity_page_url( array_merge( array( 'view' => $view ), $period_args ) );
		}

		return $activity_links;
	}

	/**
	 * Register one ability, with the shared category and permission check.
	 *
	 * @param string                   $ability_name  An ABILITY_* name.
	 * @param string                   $label         The label.
	 * @param string                   $description   What it does, for the agent.
	 * @param array<string,mixed>|null $input_schema  The input's JSON Schema, or null when it takes none.
	 * @param array<string,mixed>      $output_schema The output's JSON Schema.
	 * @param string                   $method_name   The method that runs it.
	 * @param array<string,mixed>      $meta          Meta from get_meta().
	 */
	private function register( string $ability_name, string $label, string $description, ?array $input_schema, array $output_schema, string $method_name, array $meta ): void {
		$ability_args = array(
			'label'               => $label,
			'description'         => $description,
			'category'            => ABILITY_CATEGORY,
			'output_schema'       => $output_schema,
			'execute_callback'    => array( $this, $method_name ),
			'permission_callback' => array( $this, 'check_permission' ),
			'meta'                => $meta,
		);

		if ( null !== $input_schema ) {
			$ability_args['input_schema'] = $input_schema;
		}

		wp_register_ability( $ability_name, $ability_args );
	}

	/**
	 * Build an ability's meta: its annotations, and its exposure over REST and MCP.
	 *
	 * WordPress 7.1 and later read `public`; the MCP adapter reads `mcp` on any version. The
	 * idempotent hint is left out of the abilities that write: with destructive, it would make
	 * WordPress expect a DELETE request.
	 *
	 * @param bool $is_read_only   Whether it changes nothing.
	 * @param bool $is_destructive Whether it replaces something stored.
	 * @return array<string,mixed> The meta.
	 */
	private function get_meta( bool $is_read_only, bool $is_destructive = false ): array {
		return array(
			'annotations'  => array(
				'readonly'    => $is_read_only,
				'destructive' => $is_destructive,
				'idempotent'  => $is_read_only ? true : null,
			),
			'show_in_rest' => true,
			'public'       => true,
			'mcp'          => array(
				'public' => true,
				'type'   => 'tool',
			),
		);
	}

	/**
	 * Get everything that stops the plugin working properly, in the words the admin notices use.
	 *
	 * @return array<int,string> The problems; empty when there are none.
	 */
	private function get_problems(): array {
		$plugin   = Plugin::instance();
		$problems = array();

		if ( ! $plugin->is_active() ) {
			/* translators: 1: the plugin name, SpamShield, 2: the older plugin's name, Spam Shield */
			$problems[] = sprintf( __( 'The older %2$s plugin is still active, so %1$s is not checking anything. This stops every submission being checked twice.', 'spamshield-wp' ), PLUGIN_NAME, LEGACY_PLUGIN_NAME );
		}

		if ( '' === get_api_base_url() ) {
			$problems[] = $plugin->get_api_health()->explain_failure_code( Api_Result::KIND_BAD_BASE_URL, null );
		} elseif ( null === get_api_key() ) {
			$problems[] = $plugin->get_api_health()->explain_failure_code( Api_Result::KIND_NOT_CONFIGURED, null );
		} elseif ( $plugin->get_api_health()->is_failing() ) {
			$problems[] = $plugin->get_api_health()->get_failure_explanation();
		} else {
			// The API is configured and answering.
		}

		foreach ( array_keys( $plugin->get_module_registry()->get_failures() ) as $module_id ) {
			/* translators: 1: a module id such as contact-form-7, 2: the plugin name, SpamShield */
			$problems[] = sprintf( __( 'The %2$s %1$s module failed to start, so it is not checking anything.', 'spamshield-wp' ), $module_id, PLUGIN_NAME );
		}

		$problems[] = get_visitor_ip_warning_explanation( $plugin->get_visitor_ip() );

		return array_values( array_filter( $problems ) );
	}

	/**
	 * Get the modules whose host plugin is active, in the order the settings page lists them.
	 *
	 * @return array<string,Module> Modules keyed by id.
	 */
	private function get_detected_modules(): array {
		return array_filter( Plugin::instance()->get_module_registry()->get_modules(), fn( $module ) => $module->is_host_available() );
	}

	/**
	 * Get core's settings, without the API key.
	 *
	 * @return array<string,array<string,mixed>> Schema entries keyed by setting name, each with its option_key.
	 */
	private function get_core_entries(): array {
		$core_entries = array();

		foreach ( ( new Settings_Page( $this->settings ) )->get_core_schema() as $tab_schema ) {
			foreach ( $tab_schema as $option_key => $schema_entry ) {
				if ( OPTION_API_KEY === $option_key ) {
					continue;
				}

				$core_entries[ substr( $option_key, strlen( OPTION_PREFIX ) ) ] = array_merge(
					$schema_entry,
					array(
						'option_key'   => $option_key,
						'is_read_only' => in_array( $option_key, ABILITY_READ_ONLY_SETTINGS, true ),
					)
				);
			}
		}

		return $core_entries;
	}

	/**
	 * Get the core settings an agent may change.
	 *
	 * @return array<string,array<string,mixed>> Entries, as from get_core_entries().
	 */
	private function get_writable_core_entries(): array {
		return array_filter( $this->get_core_entries(), fn( $schema_entry ) => ! $schema_entry['is_read_only'] );
	}

	/**
	 * Get a module's settings: its on/off switch, then its own.
	 *
	 * @param Module $module The module.
	 * @return array<string,array<string,mixed>> Schema entries keyed by setting name, each with its option_key.
	 */
	private function get_module_entries( Module $module ): array {
		$module_entries = array_merge( array( 'enabled' => Plugin::instance()->get_module_registry()->get_enabled_schema( $module ) ), $module->get_option_schema() );

		foreach ( array_keys( $module_entries ) as $setting_name ) {
			$module_entries[ $setting_name ]['option_key']   = $module->get_option_key( $setting_name );
			$module_entries[ $setting_name ]['is_read_only'] = false;
		}

		return $module_entries;
	}

	/**
	 * Describe a group of settings, with their values.
	 *
	 * @param array<string,array<string,mixed>> $schema_entries Entries keyed by setting name.
	 * @return array<int,array<string,mixed>> One description per setting.
	 */
	private function describe_settings( array $schema_entries ): array {
		$descriptions = array();

		foreach ( $schema_entries as $setting_name => $schema_entry ) {
			$description = array(
				'name'         => $setting_name,
				'label'        => (string) ( $schema_entry['label'] ?? $setting_name ),
				'help'         => (string) ( $schema_entry['help'] ?? '' ),
				'type'         => $this->get_value_schema( $schema_entry )['type'],
				// The server in use may come from wp-config.php or a filter instead of the setting.
				'value'        => OPTION_API_BASE_URL === $schema_entry['option_key'] ? get_api_base_url() : $this->settings->read_option( $schema_entry['option_key'], $schema_entry ),
				'default'      => $schema_entry['default'],
				'is_read_only' => $schema_entry['is_read_only'],
			);

			if ( is_array( $schema_entry['choices'] ?? null ) ) {
				$description['choices'] = array_map(
					fn( $choice_value, $choice_label ) => array(
						'value' => (string) $choice_value,
						'label' => (string) $choice_label,
					),
					array_keys( $schema_entry['choices'] ),
					$schema_entry['choices']
				);
			}

			$descriptions[] = $description;
		}

		return $descriptions;
	}

	/**
	 * Sanitise the values given for one group of settings.
	 *
	 * @param string                            $module_id      The module's id, or empty for the site-wide settings.
	 * @param array<string,array<string,mixed>> $schema_entries Entries keyed by setting name.
	 * @param mixed                             $raw_values     The values given, keyed by setting name.
	 * @return array<int,array{module:string,name:string,entry:array<string,mixed>,value:mixed}> One row per value given; a refused value is a WP_Error.
	 */
	private function sanitize_group( string $module_id, array $schema_entries, mixed $raw_values ): array {
		$pending_values = array();

		foreach ( is_array( $raw_values ) ? array_intersect_key( $raw_values, $schema_entries ) : array() as $setting_name => $raw_value ) {
			$pending_values[] = array(
				'module' => $module_id,
				'name'   => $setting_name,
				'entry'  => $schema_entries[ $setting_name ],
				'value'  => $this->settings->sanitize( $raw_value, $schema_entries[ $setting_name ] ),
			);
		}

		return $pending_values;
	}

	/**
	 * Store sanitised values, skipping those already in force.
	 *
	 * @param array<int,array<string,mixed>> $pending_values Rows from sanitize_group().
	 * @return array<string,mixed>|\WP_Error What changed, or which settings couldn't be stored.
	 */
	private function store_values( array $pending_values ): array|\WP_Error {
		$changes        = array();
		$unsaved_paths  = array();
		$settings_paths = array();

		foreach ( $pending_values as $pending_value ) {
			$option_key     = $pending_value['entry']['option_key'];
			$previous_value = $this->settings->read_option( $option_key, $pending_value['entry'] );

			if ( $previous_value === $pending_value['value'] ) {
				continue;
			}

			$this->store_option( $option_key, $pending_value['value'] );

			if ( $this->settings->read_option( $option_key, $pending_value['entry'] ) === $pending_value['value'] ) {
				$settings_paths[] = $this->get_setting_path( $pending_value );
				$changes[]        = array(
					'module'   => $pending_value['module'],
					'name'     => $pending_value['name'],
					'previous' => $previous_value,
					'value'    => $pending_value['value'],
				);
			} else {
				$unsaved_paths[] = $this->get_setting_path( $pending_value );
			}
		}

		if ( ! empty( $settings_paths ) ) {
			write_log( LOG_LEVEL_INFO, sprintf( 'Settings changed through the Abilities API by user %d: %s.', get_current_user_id(), implode( ', ', $settings_paths ) ) );
		}

		return empty( $unsaved_paths ) ? array( 'changes' => $changes ) : $this->get_storage_error( implode( ', ', $unsaved_paths ) );
	}

	/**
	 * Store an option, whether or not it has been stored before.
	 *
	 * The update_option() function ignores a false value for an option that isn't stored, taking it as
	 * unchanged, so a switch that is on by default could never be turned off.
	 *
	 * @param string $option_key The option.
	 * @param mixed  $new_value  The value.
	 */
	private function store_option( string $option_key, mixed $new_value ): void {
		if ( null === get_option( $option_key, null ) ) {
			add_option( $option_key, $new_value );
		} else {
			update_option( $option_key, $new_value );
		}
	}

	/**
	 * Log that settings couldn't be stored, and build the error for it.
	 *
	 * @param string $setting_paths The settings, separated by commas.
	 * @return \WP_Error The error.
	 */
	private function get_storage_error( string $setting_paths ): \WP_Error {
		write_log( LOG_LEVEL_ERROR, sprintf( 'The Abilities API could not store: %s.', $setting_paths ) );

		/* translators: %s is a list of setting names */
		return new \WP_Error( 'spamshield_ability_not_stored', sprintf( __( 'These settings could not be saved: %s. Any others were. Run get-settings to see the current values.', 'spamshield-wp' ), $setting_paths ), array( 'status' => 500 ) );
	}

	/**
	 * Get a setting's name for messages, such as contact-form-7.enabled.
	 *
	 * @param array<string,mixed> $pending_value A row from sanitize_group().
	 * @return string The name.
	 */
	private function get_setting_path( array $pending_value ): string {
		return ltrim( $pending_value['module'] . '.' . $pending_value['name'], '.' );
	}

	/**
	 * Format a Unix time as ISO 8601 in UTC.
	 *
	 * @param int|null $timestamp The time, or null.
	 * @return string|null The formatted time, or null.
	 */
	private function format_time( ?int $timestamp ): ?string {
		return null === $timestamp ? null : gmdate( 'c', $timestamp );
	}

	/**
	 * Get the JSON Schema for a setting's value.
	 *
	 * @param array<string,mixed> $schema_entry The schema entry (see Option_Schema).
	 * @return array<string,mixed> The JSON Schema.
	 */
	private function get_value_schema( array $schema_entry ): array {
		$setting_type = (string) ( $schema_entry['type'] ?? Option_Schema::TYPE_STRING );
		$value_schema = array( 'type' => 'string' );

		if ( Option_Schema::TYPE_BOOL === $setting_type ) {
			$value_schema['type'] = 'boolean';
		} elseif ( Option_Schema::TYPE_INT === $setting_type ) {
			$value_schema = array_filter(
				array(
					'type'    => 'integer',
					'minimum' => $schema_entry['min'] ?? null,
					'maximum' => $schema_entry['max'] ?? null,
				),
				fn( $keyword_value ) => null !== $keyword_value
			);
		} elseif ( Option_Schema::TYPE_ENUM === $setting_type ) {
			$value_schema['enum'] = array_map( 'strval', array_keys( (array) ( $schema_entry['choices'] ?? array() ) ) );
		} elseif ( isset( $schema_entry['max_length'] ) ) {
			$value_schema['maxLength'] = (int) $schema_entry['max_length'];
		} else {
			// Any string; the setting's sanitiser checks the rest.
		}

		return $value_schema;
	}

	/**
	 * Get the JSON Schema for a group of settings being changed.
	 *
	 * @param array<string,array<string,mixed>> $schema_entries Entries keyed by setting name.
	 * @return array<string,mixed> The JSON Schema.
	 */
	private function get_group_input_schema( array $schema_entries ): array {
		return array(
			'type'                 => 'object',
			'properties'           => array_map(
				fn( $schema_entry ) => array_merge( $this->get_value_schema( $schema_entry ), array( 'description' => trim( ( $schema_entry['label'] ?? '' ) . '. ' . ( $schema_entry['help'] ?? '' ) ) ) ),
				$schema_entries
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Get the input schema for update-settings: every setting that may be changed here.
	 *
	 * @return array<string,mixed> The JSON Schema.
	 */
	private function get_update_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'settings' => array_merge( $this->get_group_input_schema( $this->get_writable_core_entries() ), array( 'description' => 'Site-wide settings, by name.' ) ),
				'modules'  => array(
					'type'                 => 'object',
					'description'          => 'Module settings, by module id and then name.',
					'properties'           => array_map( fn( $module ) => $this->get_group_input_schema( $this->get_module_entries( $module ) ), $this->get_detected_modules() ),
					'additionalProperties' => false,
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Get the output schema for update-settings.
	 *
	 * @return array<string,mixed> The JSON Schema.
	 */
	private function get_update_output_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'changes' => array(
					'type'        => 'array',
					'description' => 'The settings that changed. One already at the value given is left out.',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'module'   => array(
								'type'        => 'string',
								'description' => 'The module\'s id, or empty for a site-wide setting.',
							),
							'name'     => array( 'type' => 'string' ),
							'previous' => array( 'type' => array( 'boolean', 'integer', 'string' ) ),
							'value'    => array( 'type' => array( 'boolean', 'integer', 'string' ) ),
						),
					),
				),
			),
		);
	}

	/**
	 * Get the output schema for get-settings.
	 *
	 * @return array<string,mixed> The JSON Schema.
	 */
	private function get_settings_output_schema(): array {
		$settings_schema = array(
			'type'  => 'array',
			'items' => array(
				'type'       => 'object',
				'properties' => array(
					'name'         => array( 'type' => 'string' ),
					'label'        => array( 'type' => 'string' ),
					'help'         => array( 'type' => 'string' ),
					'type'         => array( 'type' => 'string' ),
					'value'        => array( 'type' => array( 'boolean', 'integer', 'string' ) ),
					'default'      => array( 'type' => array( 'boolean', 'integer', 'string' ) ),
					'is_read_only' => array(
						'type'        => 'boolean',
						'description' => 'True for a setting that update-settings can\'t change.',
					),
					'choices'      => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'value' => array( 'type' => 'string' ),
								'label' => array( 'type' => 'string' ),
							),
						),
					),
				),
			),
		);

		return array(
			'type'       => 'object',
			'properties' => array(
				'settings' => $settings_schema,
				'modules'  => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'          => array( 'type' => 'string' ),
							'label'       => array( 'type' => 'string' ),
							'description' => array( 'type' => 'string' ),
							'status'      => $this->get_module_status_schema(),
							'settings'    => $settings_schema,
						),
					),
				),
			),
		);
	}

	/**
	 * Get the output schema for get-status.
	 *
	 * @return array<string,mixed> The JSON Schema.
	 */
	private function get_status_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'plugin_version' => array( 'type' => 'string' ),
				'is_active'      => array(
					'type'        => 'boolean',
					'description' => 'False while the plugin is paused for the older one it replaces.',
				),
				'problems'       => array(
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'description' => 'What needs fixing. Empty when nothing does.',
				),
				'api'            => array(
					'type'       => 'object',
					'properties' => array(
						'server'          => array( 'type' => 'string' ),
						'has_valid_key'   => array(
							'type'        => 'boolean',
							'description' => 'Whether a key in the right format is set. Run test-connection to see whether it is accepted.',
						),
						'key_hint'        => array( 'type' => 'string' ),
						'is_key_fixed'    => array(
							'type'        => 'boolean',
							'description' => 'True when the key is set in wp-config.php, so set-api-key can\'t change it.',
						),
						'is_failing'      => array( 'type' => 'boolean' ),
						'last_success_at' => array( 'type' => array( 'string', 'null' ) ),
						'last_failure_at' => array( 'type' => array( 'string', 'null' ) ),
						'calls_remaining' => array(
							'type'        => array( 'integer', 'null' ),
							'description' => 'The daily quota left at the last call; null when not known or unlimited.',
						),
					),
				),
				'modules'        => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'     => array( 'type' => 'string' ),
							'label'  => array( 'type' => 'string' ),
							'status' => $this->get_module_status_schema(),
						),
					),
				),
				'request_ip'     => array(
					'type'        => 'object',
					'description' => 'How this request\'s own address was found. A private address, or a proxy\'s, means the proxy settings need attention.',
					'properties'  => array(
						'ip'          => array( 'type' => array( 'string', 'null' ) ),
						'source'      => array(
							'type' => 'string',
							'enum' => array( IP_SOURCE_REMOTE_ADDR, IP_SOURCE_CLOUDFLARE, IP_SOURCE_TRUSTED_PROXY, IP_SOURCE_NONE ),
						),
						'remote_addr' => array( 'type' => array( 'string', 'null' ) ),
					),
				),
			),
		);
	}

	/**
	 * Get the JSON Schema for a module's status.
	 *
	 * @return array<string,mixed> The JSON Schema.
	 */
	private function get_module_status_schema(): array {
		return array(
			'type'        => 'string',
			'enum'        => array( MODULE_STATUS_ACTIVE, MODULE_STATUS_PASSIVE, MODULE_STATUS_HOST_MISSING, MODULE_STATUS_DISABLED, MODULE_STATUS_KIND_UNAVAILABLE, MODULE_STATUS_FAILED ),
			'description' => 'active: checking submissions. disabled: switched off. host-missing: its plugin is not active. passive: paused for the older plugin. kind-unavailable: the API server does not offer this check. failed: could not start.',
		);
	}

	/**
	 * Get the output schema for test-connection.
	 *
	 * @return array<string,mixed> The JSON Schema.
	 */
	private function get_connection_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'is_connected'       => array( 'type' => 'boolean' ),
				'explanation'        => array(
					'type'        => 'string',
					'description' => 'Why it failed; empty when it worked.',
				),
				'account'            => array( 'type' => 'string' ),
				'daily_quota'        => array(
					'type'        => array( 'integer', 'null' ),
					'description' => 'Null when there is no daily limit, or the test failed.',
				),
				'calls_remaining'    => array( 'type' => array( 'integer', 'null' ) ),
				'is_site_recognised' => array(
					'type'        => 'boolean',
					'description' => 'Whether the account lists this site. Checks work either way.',
				),
			),
		);
	}

	/**
	 * Get the output schema for get-activity-summary.
	 *
	 * @return array<string,mixed> The JSON Schema.
	 */
	private function get_activity_summary_schema(): array {
		$count_properties = array(
			Activity_Log::VIEW_BLOCKED   => array(
				'type'        => 'integer',
				'description' => 'Refused as spam, or by one of the site\'s own rules.',
			),
			Activity_Log::VIEW_UNCERTAIN => array(
				'type'        => 'integer',
				'description' => 'Delivered, but might be spam.',
			),
			Activity_Log::VIEW_ALLOWED   => array(
				'type'        => 'integer',
				'description' => 'Delivered. Includes any that could not be checked, such as while the API was unreachable.',
			),
			Activity_Log::VIEW_FLOOD     => array(
				'type'        => 'integer',
				'description' => 'Refused for sending too often. Not included in blocked.',
			),
		);

		return array(
			'type'       => 'object',
			'properties' => array(
				'timezone'        => array(
					'type'        => 'string',
					'description' => 'The site\'s time zone, which decides where each day starts and ends.',
				),
				'oldest_entry_at' => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'The oldest entry still kept. A zero for a day before it means no record, not no spam. Null when nothing is kept.',
				),
				'totals'          => array(
					'type'       => 'object',
					'properties' => $count_properties,
				),
				'days'            => array(
					'type'        => 'array',
					'description' => 'One row per day, oldest first. The last is today, so far.',
					'items'       => array(
						'type'       => 'object',
						'properties' => array_merge( array( 'date' => array( 'type' => 'string' ) ), $count_properties ),
					),
				),
				'links'           => array(
					'type'        => 'object',
					'description' => 'Activity screen links for the user to open, by result. They need an administrator\'s sign-in, and may cover a longer period than was counted. all leaves out flood.',
					'properties'  => array_fill_keys( Activity_Log::VIEWS, array( 'type' => 'string' ) ),
				),
			),
		);
	}

	/**
	 * Get the output schema for test-message.
	 *
	 * @return array<string,mixed> The JSON Schema.
	 */
	private function get_test_message_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'is_checked' => array(
					'type'        => 'boolean',
					'description' => 'False when the check could not run; the reasons say why.',
				),
				'verdict'    => array(
					'type'        => 'string',
					'enum'        => VERDICTS,
					'description' => 'ham: genuine. neutral: not sure. spam. none: not checked, which is treated as genuine.',
				),
				'outcome'    => array( 'type' => 'string' ),
				'score'      => array( 'type' => array( 'number', 'null' ) ),
				'reasons'    => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
			),
		);
	}
}
