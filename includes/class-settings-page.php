<?php
/**
 * Settings Page
 *
 * @package SpamShield_WP
 * @since 0.3.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * The schema-driven settings page: General, Protection, Modules and Advanced tabs, one options group each.
 *
 * Protection holds the site-wide rules, which apply to every module; Modules holds settings
 * that apply to one module only, and each module's section lists the site-wide rules in force.
 *
 * Every option registered in a group is rendered in that tab's form, because options.php
 * saves an absent field as null. Options that are read-only, or belong to a module whose
 * host isn't installed, are therefore not registered at all.
 *
 * @since 0.3.0
 */
class Settings_Page {

	/**
	 * Where the API key comes from, for the field's notes.
	 */
	public const API_KEY_STATE_NONE     = 'none';
	public const API_KEY_STATE_CONSTANT = 'constant';
	public const API_KEY_STATE_STORED   = 'stored';
	public const API_KEY_STATE_BOTH     = 'both';

	/**
	 * The settings page's hook suffix, once the page is added.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * The settings the page shows and saves.
	 *
	 * @since 3.1.0
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Build the page over the settings it shows and saves.
	 *
	 * @since 3.1.0
	 * @param Settings $settings The settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Add SpamShield, Settings, under the menu Activity_Page adds.
	 */
	public function add_settings_page(): void {
		$hook_suffix = add_submenu_page(
			ADMIN_MENU_SLUG,
			/* translators: %s is the plugin name, SpamShield */
			sprintf( __( '%s Settings', 'spamshield-wp' ), PLUGIN_NAME ),
			_x( 'Settings', 'admin menu item', 'spamshield-wp' ),
			SETTINGS_CAPABILITY,
			SETTINGS_PAGE_SLUG,
			array( $this, 'render_settings_page' )
		);

		$this->hook_suffix = is_string( $hook_suffix ) ? $hook_suffix : '';
	}

	/**
	 * Link to the settings page from the Plugins screen.
	 *
	 * @param mixed $action_links The plugin's action links.
	 * @return mixed The links, with Settings first.
	 */
	public function add_action_links( mixed $action_links ): mixed {
		if ( is_array( $action_links ) ) {
			array_unshift( $action_links, sprintf( '<a href="%s">%s</a>', esc_url( get_settings_page_url() ), esc_html__( 'Settings', 'spamshield-wp' ) ) );
		}

		return $action_links;
	}

	/**
	 * Register every rendered option, with a sanitiser built from its schema entry.
	 */
	public function register_settings(): void {
		foreach ( $this->get_registered_schema() as $tab_slug => $tab_schema ) {
			foreach ( $tab_schema as $option_key => $schema_entry ) {
				register_setting(
					SETTINGS_GROUP_PREFIX . $tab_slug,
					$option_key,
					array(
						'type'              => Option_Schema::TYPE_BOOL === $schema_entry['type'] ? 'boolean' : ( Option_Schema::TYPE_INT === $schema_entry['type'] ? 'integer' : 'string' ),
						'default'           => $schema_entry['default'],
						'sanitize_callback' => fn( $raw_value ) => $this->sanitize_option( $option_key, $raw_value, $schema_entry ),
					)
				);
			}
		}
	}

	/**
	 * Enqueue the settings script and admin stylesheet on the settings page only.
	 *
	 * @param mixed $hook_suffix The current admin page.
	 */
	public function enqueue_scripts( mixed $hook_suffix ): void {
		if ( '' !== $this->hook_suffix && $this->hook_suffix === $hook_suffix ) {
			wp_enqueue_style( 'spamshield-admin', SPAMSHIELD_WP_URL . 'assets/admin/admin.css', array(), SPAMSHIELD_WP_VERSION );
			wp_enqueue_script( 'spamshield-settings', SPAMSHIELD_WP_URL . 'assets/admin/settings.js', array(), SPAMSHIELD_WP_VERSION, true );
		}
	}

	/**
	 * Test the connection with GET /v3/account and keep the outcome briefly for the page to show.
	 */
	public function handle_test_connection(): void {
		if ( ! current_user_can( SETTINGS_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'spamshield-wp' ), 403 );
		}

		check_admin_referer( ACTION_TEST_CONNECTION );

		$api_result   = Plugin::instance()->get_api_client()->get_account();
		$account_body = $api_result->get_body();
		$test_outcome = array(
			'is_success'  => $api_result->is_success(),
			'tested_at'   => time(),
			'explanation' => $api_result->is_success() ? '' : Plugin::instance()->get_api_health()->get_failure_explanation(),
			'account'     => is_array( $account_body['account'] ?? null ) ? $account_body['account'] : array(),
			'key'         => is_array( $account_body['key'] ?? null ) ? $account_body['key'] : array(),
			'caller'      => is_array( $account_body['caller'] ?? null ) ? $account_body['caller'] : array(),
		);

		set_transient( TRANSIENT_CONNECTION_TEST . get_current_user_id(), $test_outcome, CONNECTION_TEST_TTL_SECS );

		wp_safe_redirect( get_settings_page_url( SETTINGS_TAB_GENERAL ) );
		exit;
	}

	/**
	 * Delete the stored API key, then return to the General tab with a notice.
	 */
	public function handle_delete_stored_key(): void {
		if ( ! current_user_can( SETTINGS_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'spamshield-wp' ), 403 );
		}

		check_admin_referer( ACTION_DELETE_STORED_KEY );

		if ( delete_option( OPTION_API_KEY ) ) {
			write_log( LOG_LEVEL_INFO, 'Stored API key deleted from the settings page.' );
			add_settings_error( OPTION_API_KEY, 'spamshield_stored_key_deleted', __( 'The stored API key was deleted.', 'spamshield-wp' ), 'success' );
		} else {
			add_settings_error( OPTION_API_KEY, 'spamshield_stored_key_absent', __( 'There was no stored API key to delete.', 'spamshield-wp' ), 'info' );
		}

		// The settings-updated argument makes settings_errors() show what is in this transient, as options.php does.
		set_transient( 'settings_errors', get_settings_errors(), 30 );

		wp_safe_redirect( add_query_arg( 'settings-updated', 'true', get_settings_page_url( SETTINGS_TAB_GENERAL ) ) );
		exit;
	}

	/**
	 * Render the settings page for the current tab.
	 */
	public function render_settings_page(): void {
		if ( ! current_user_can( SETTINGS_CAPABILITY ) ) {
			return;
		}

		$tabs = array(
			SETTINGS_TAB_GENERAL    => _x( 'General', 'settings tab', 'spamshield-wp' ),
			SETTINGS_TAB_PROTECTION => _x( 'Protection', 'settings tab; site-wide spam rules', 'spamshield-wp' ),
			SETTINGS_TAB_MODULES    => _x( 'Modules', 'settings tab; integrations with other plugins', 'spamshield-wp' ),
			SETTINGS_TAB_ADVANCED   => _x( 'Advanced', 'settings tab', 'spamshield-wp' ),
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects a tab to view; changes nothing.
		$requested_tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : SETTINGS_TAB_GENERAL;
		$active_tab     = array_key_exists( $requested_tab, $tabs ) ? $requested_tab : SETTINGS_TAB_GENERAL;
		$tab_urls       = array_combine( array_keys( $tabs ), array_map( __NAMESPACE__ . '\get_settings_page_url', array_keys( $tabs ) ) );
		$settings_group = SETTINGS_GROUP_PREFIX . $active_tab;
		$sections       = $this->build_sections( $active_tab );
		$is_passive     = is_legacy_plugin_active();

		if ( SETTINGS_TAB_GENERAL === $active_tab ) {
			$this->refresh_stale_quota();
		}

		$status_rows    = SETTINGS_TAB_GENERAL === $active_tab ? $this->build_status_rows() : array();
		$test_outcome   = SETTINGS_TAB_GENERAL === $active_tab ? $this->take_connection_test() : null;
		$test_action    = ACTION_TEST_CONNECTION;
		$ip_rows        = SETTINGS_TAB_ADVANCED === $active_tab ? $this->build_ip_rows() : array();
		$missing_hosts  = SETTINGS_TAB_MODULES === $active_tab ? $this->get_missing_host_labels() : array();
		$tab_intro      = $this->build_tab_intro( $active_tab );
		$protection_url = get_settings_page_url( SETTINGS_TAB_PROTECTION );
		$delete_action  = ACTION_DELETE_STORED_KEY;
		$has_dead_key   = SETTINGS_TAB_GENERAL === $active_tab && self::API_KEY_STATE_BOTH === $this->get_api_key_state();

		require SPAMSHIELD_WP_PATH . 'views/settings-page.php';
	}

	/**
	 * Get the core options' schema, by tab: the rules from Settings, with the page's labels.
	 *
	 * @return array<string,array<string,array<string,mixed>>> Entries keyed by tab, then option key.
	 */
	public function get_core_schema(): array {
		$page_entries = array(
			SETTINGS_TAB_GENERAL    => array(
				OPTION_API_KEY          => array(
					'display'     => 'secret',
					'section'     => 'connection',
					'label'       => __( 'API key', 'spamshield-wp' ),
					/* translators: %s is the plugin name, SpamShield */
					'help'        => sprintf( __( 'The key from your %s account. It starts with ss_.', 'spamshield-wp' ), PLUGIN_NAME ),
					'placeholder' => 'ss_…',
				),
				OPTION_API_BASE_URL     => array(
					'section'     => 'connection',
					'label'       => _x( 'API server', 'setting; the address of the server that provides the API', 'spamshield-wp' ),
					/* translators: %1$s is the plugin name, SpamShield */
					'help'        => sprintf( __( 'Leave empty to use the %1$s service. A hosting provider running its own %1$s server gives you its address: an https address with no path. Changing it clears everything cached from the old server.', 'spamshield-wp' ), PLUGIN_NAME ),
					'placeholder' => DEFAULT_API_BASE_URL,
				),
				OPTION_DASHBOARD_WIDGET => array(
					'section' => 'dashboard',
					/* translators: %s is the plugin name, SpamShield */
					'label'   => sprintf( __( 'Show the %s summary on the Dashboard', 'spamshield-wp' ), PLUGIN_NAME ),
					'help'    => __( 'A summary of recent activity, for everyone who can see these settings.', 'spamshield-wp' ),
				),
			),
			SETTINGS_TAB_PROTECTION => array(
				OPTION_COUNTRY_RULE_MODE      => array(
					'display' => 'radio',
					'section' => 'countries',
					'label'   => _x( 'Country rule', 'setting; accept or block messages by the sender\'s country', 'spamshield-wp' ),
					'choices' => array(
						COUNTRY_RULE_OFF        => _x( 'No country rule', 'setting choice; messages are accepted from every country', 'spamshield-wp' ),
						COUNTRY_RULE_BLOCK_LIST => __( 'Block messages from these countries', 'spamshield-wp' ),
						COUNTRY_RULE_ALLOW_LIST => __( 'Only accept messages from these countries', 'spamshield-wp' ),
					),
				),
				OPTION_COUNTRY_RULE_CODES     => array(
					'section'     => 'countries',
					'label'       => __( 'Countries', 'spamshield-wp' ),
					'help'        => __( 'Two-letter country codes, separated by commas, such as GB, IE, FR. With no countries listed, the rule is off.', 'spamshield-wp' ),
					'placeholder' => 'GB, IE',
					'depends_on'  => OPTION_COUNTRY_RULE_MODE,
					'describe'    => array( $this, 'describe_country_codes' ),
				),
				OPTION_SCRIPT_RULE            => array(
					'section' => 'scripts',
					'label'   => __( 'Alphabet rule', 'spamshield-wp' ),
					'help'    => __( 'For a site that only expects messages in languages written in the Latin alphabet, such as English, French or Spanish. A message counts once a fifth of its letters are in another alphabet, so a foreign name or word on its own is fine.', 'spamshield-wp' ),
					'choices' => array(
						SCRIPT_RULE_OFF       => __( 'Accept any alphabet', 'spamshield-wp' ),
						SCRIPT_RULE_NON_LATIN => __( 'Refuse messages written mostly in other alphabets', 'spamshield-wp' ),
						SCRIPT_RULE_CYRILLIC  => __( 'Refuse messages written mostly in Cyrillic', 'spamshield-wp' ),
					),
				),
				OPTION_BLOCK_DATA_CENTRES     => array(
					'section' => 'data-centres',
					'label'   => __( 'Block messages sent from data centres', 'spamshield-wp' ),
					'help'    => __( 'Most real messages come from home and mobile connections, and a lot of spam comes from servers. But corporate VPNs, Apple\'s iCloud Private Relay and some mobile networks look like data centres too, so this will block some real messages. Turn it on only if you get a lot of spam from VPNs and proxies.', 'spamshield-wp' ),
				),
				OPTION_NEUTRAL_SUBJECT_PREFIX => array(
					'section' => 'uncertain',
					'label'   => _x( 'Subject prefix', 'setting; text added to the start of an email\'s subject line', 'spamshield-wp' ),
					/* translators: %s is the plugin name, SpamShield */
					'help'    => sprintf( __( 'When %s is not sure about a message, it is still delivered, with this at the start of the email subject. The message may well be genuine, so read it before replying or clicking any links. Leave empty to mark nothing. A module can be set to refuse these messages instead.', 'spamshield-wp' ), PLUGIN_NAME ),
				),
			),
			SETTINGS_TAB_ADVANCED   => array(
				OPTION_TRUSTED_PROXY_HEADER     => array(
					'section'     => 'proxy',
					'label'       => __( 'Proxy header', 'spamshield-wp' ),
					'help'        => __( 'The header your proxy or load balancer writes the visitor\'s address into, usually X-Forwarded-For. Leave empty if the site is not behind a proxy. Cloudflare is recognised without this.', 'spamshield-wp' ),
					'placeholder' => 'X-Forwarded-For',
				),
				OPTION_TRUSTED_PROXY_RANGES     => array(
					'section'     => 'proxy',
					'label'       => __( 'Proxy addresses', 'spamshield-wp' ),
					'help'        => __( 'The addresses your proxies connect from, one per line, as single addresses or ranges such as 10.0.0.0/8. The proxy header is believed only from these.', 'spamshield-wp' ),
					'placeholder' => "10.0.0.0/8\nfd00::/8",
				),
				OPTION_ACTIVITY_RETENTION_DAYS  => array(
					'section' => 'activity',
					'label'   => __( 'Keep activity for (days)', 'spamshield-wp' ),
					'help'    => __( 'Each entry holds what the visitor sent, including their message and IP address, so a message blocked by mistake can be found. Older entries are deleted once a day, and only the newest 10,000 are kept. Say how long in your privacy policy: WordPress suggests some wording in Settings, Privacy.', 'spamshield-wp' ),
				),
				OPTION_ABILITIES_ENABLED        => array(
					'section' => 'agents',
					/* translators: %s is the plugin name, SpamShield */
					'label'   => sprintf( __( 'Let AI agents set up %s', 'spamshield-wp' ), PLUGIN_NAME ),
					'help'    => __( 'An AI agent that connects to this site as an administrator can then read and change these settings, and test them. It can count the messages blocked and allowed, but never read them. It can\'t read the API key or change the API server.', 'spamshield-wp' ),
				),
				OPTION_DELETE_DATA_ON_UNINSTALL => array(
					'section' => 'uninstall',
					/* translators: %s is the plugin name, SpamShield */
					'label'   => sprintf( __( 'Delete all %s data when the plugin is deleted', 'spamshield-wp' ), PLUGIN_NAME ),
					'help'    => __( 'Deleting the plugin from the Plugins screen then also deletes its settings, caches and activity. Deactivating it never deletes anything.', 'spamshield-wp' ),
				),
			),
		);

		return array_map(
			fn( $tab_entries ) => array_combine(
				array_keys( $tab_entries ),
				array_map( fn( $option_key, $page_entry ) => array_merge( $this->settings->get_rule( $option_key ), $page_entry ), array_keys( $tab_entries ), $tab_entries )
			),
			$page_entries
		);
	}

	/**
	 * Get where the API key comes from: one of the API_KEY_STATE_* values.
	 *
	 * @return string The state.
	 */
	public function get_api_key_state(): string {
		$has_stored_key = '' !== get_stored_api_key();
		$key_state      = self::API_KEY_STATE_NONE;

		if ( is_api_key_from_constant() && $has_stored_key ) {
			$key_state = self::API_KEY_STATE_BOTH;
		} elseif ( is_api_key_from_constant() ) {
			$key_state = self::API_KEY_STATE_CONSTANT;
		} elseif ( $has_stored_key ) {
			$key_state = self::API_KEY_STATE_STORED;
		} else {
			// Neither is set.
		}

		return $key_state;
	}

	/**
	 * Name the countries in a stored list, for the note under the field.
	 *
	 * @param mixed $stored_value The stored list.
	 * @return string The names, or an empty string for an empty list.
	 */
	public function describe_country_codes( mixed $stored_value ): string {
		$country_codes = parse_country_codes( is_string( $stored_value ) ? $stored_value : '' );

		return implode( ', ', array_map( __NAMESPACE__ . '\get_country_name', array_filter( $country_codes, __NAMESPACE__ . '\is_known_country_code' ) ) );
	}

	/**
	 * Describe the site-wide rules in force for a module, for the top of its section.
	 *
	 * @param Module $module The module.
	 * @return string The description.
	 */
	public function describe_rules_in_force( Module $module ): string {
		$takes_policy = ! empty( array_intersect( $module->get_object_types(), API_KINDS_WITH_POLICY ) );
		$country_rule = $takes_policy ? get_country_rule() : null;
		$rule_phrases = array();

		if ( null !== $country_rule ) {
			$country_count = count( $country_rule['countryCodes'] );

			if ( COUNTRY_RULE_BLOCK_LIST === $country_rule['mode'] ) {
				/* translators: 1: number of countries, 2: their codes, such as BR, RU */
				$phrase_format = _n( 'blocking %1$d country (%2$s)', 'blocking %1$d countries (%2$s)', $country_count, 'spamshield-wp' );
			} else {
				/* translators: 1: number of countries, 2: their codes, such as GB, IE */
				$phrase_format = _n( 'only accepting %1$d country (%2$s)', 'only accepting %1$d countries (%2$s)', $country_count, 'spamshield-wp' );
			}

			$rule_phrases[] = sprintf( $phrase_format, $country_count, implode( ', ', $country_rule['countryCodes'] ) );
		}

		$script_phrases = array(
			SCRIPT_RULE_NON_LATIN => __( 'refusing messages written mostly in other alphabets', 'spamshield-wp' ),
			SCRIPT_RULE_CYRILLIC  => __( 'refusing messages written mostly in Cyrillic', 'spamshield-wp' ),
		);

		if ( $takes_policy && null !== get_script_rule() ) {
			$rule_phrases[] = $script_phrases[ $this->settings->get_string( OPTION_SCRIPT_RULE ) ] ?? '';
		}

		// Checker applies the data-centre rule to the content kinds only; an ip check leaves it to the module.
		if ( $takes_policy && is_blocking_data_centres() ) {
			$rule_phrases[] = __( 'blocking data centres', 'spamshield-wp' );
		}

		$rules_description = '';

		if ( ! $takes_policy ) {
			// A module checking by address alone applies its own rules, so there is nothing site-wide to describe.
			$rules_description = '';
		} elseif ( empty( $rule_phrases ) ) {
			$rules_description = __( 'Site-wide rules in force here: none.', 'spamshield-wp' );
		} else {
			/* translators: %s is a list of rules, such as "blocking 4 countries (BR, BY, IR, RU); blocking data centres" */
			$rules_description = sprintf( __( 'Site-wide rules in force here: %s.', 'spamshield-wp' ), implode( '; ', $rule_phrases ) );
		}

		return $rules_description;
	}

	/**
	 * Sanitise one option, keeping its stored value (and saying why) when the input is refused.
	 *
	 * @param string              $option_key   The option.
	 * @param mixed               $raw_value    The submitted value.
	 * @param array<string,mixed> $schema_entry The schema entry.
	 * @return mixed The value to store.
	 */
	private function sanitize_option( string $option_key, mixed $raw_value, array $schema_entry ): mixed {
		$sanitized_value = $this->settings->sanitize( $raw_value, $schema_entry );

		if ( is_wp_error( $sanitized_value ) ) {
			add_settings_error( $option_key, $sanitized_value->get_error_code(), sprintf( '%s: %s', $schema_entry['label'], $sanitized_value->get_error_message() ) );
			$sanitized_value = $this->settings->read_option( $option_key, $schema_entry );
		}

		return $sanitized_value;
	}

	/**
	 * Get the schema of every option to register, by tab: core ones not fixed by a constant,
	 * and the modules whose host is installed.
	 *
	 * @return array<string,array<string,array<string,mixed>>> Entries keyed by tab, then option key.
	 */
	private function get_registered_schema(): array {
		$registered_schema = $this->get_core_schema();

		foreach ( array_keys( $registered_schema[ SETTINGS_TAB_GENERAL ] ) as $option_key ) {
			if ( $this->is_fixed_by_constant( $option_key ) ) {
				unset( $registered_schema[ SETTINGS_TAB_GENERAL ][ $option_key ] );
			}
		}

		$registered_schema[ SETTINGS_TAB_MODULES ] = array();

		foreach ( $this->get_detected_modules() as $module ) {
			$registered_schema[ SETTINGS_TAB_MODULES ] = array_merge( $registered_schema[ SETTINGS_TAB_MODULES ], $this->get_module_schema( $module ) );
		}

		return $registered_schema;
	}

	/**
	 * Get a module's options, keyed by stored key: its on/off switch, then its own schema.
	 *
	 * The module's own options depend on the switch, so they hide while it is off.
	 *
	 * @param Module $module The module.
	 * @return array<string,array<string,mixed>> Entries keyed by option key.
	 */
	private function get_module_schema( Module $module ): array {
		$enabled_key   = $module->get_option_key( 'enabled' );
		$module_schema = array( $enabled_key => array_merge( Plugin::instance()->get_module_registry()->get_enabled_schema( $module ), array( 'section' => $module->get_id() ) ) );

		foreach ( $module->get_option_schema() as $option_name => $schema_entry ) {
			$depends_on = isset( $schema_entry['depends_on'] ) ? $module->get_option_key( (string) $schema_entry['depends_on'] ) : $enabled_key;

			$module_schema[ $module->get_option_key( $option_name ) ] = array_merge(
				$schema_entry,
				array(
					'section'    => $module->get_id(),
					'depends_on' => $depends_on,
				)
			);
		}

		return $module_schema;
	}

	/**
	 * Get the modules whose host plugin is installed.
	 *
	 * @return array<string,Module> Modules keyed by id.
	 */
	private function get_detected_modules(): array {
		return array_filter( Plugin::instance()->get_module_registry()->get_modules(), fn( $module ) => $module->is_host_available() );
	}

	/**
	 * Build the sections for a tab: a title, description and fields each.
	 *
	 * @param string $active_tab A SETTINGS_TAB_* value.
	 * @return array<int,array{title:string,description:string,status:string,rules_in_force:string,fields:array<int,array<string,mixed>>}> The sections.
	 */
	private function build_sections( string $active_tab ): array {
		$section_titles = array(
			'connection'   => array( __( 'Connection', 'spamshield-wp' ), '' ),
			'dashboard'    => array( _x( 'Dashboard', 'settings section heading; the WordPress Dashboard', 'spamshield-wp' ), '' ),
			'activity'     => array( _x( 'Activity', 'settings section heading; the log of recent checks', 'spamshield-wp' ), '' ),
			'countries'    => array( __( 'Countries', 'spamshield-wp' ), __( 'The country is looked up from the visitor\'s address. When it can\'t be found, the rule doesn\'t apply.', 'spamshield-wp' ) ),
			'scripts'      => array( __( 'Alphabets', 'spamshield-wp' ), '' ),
			'data-centres' => array( __( 'Data centres', 'spamshield-wp' ), '' ),
			'uncertain'    => array( __( 'Uncertain messages', 'spamshield-wp' ), '' ),
			'proxy'        => array( __( 'Proxies', 'spamshield-wp' ), __( 'Only needed when the site sits behind a proxy or load balancer other than Cloudflare. Without it, every visitor appears to come from the proxy.', 'spamshield-wp' ) ),
			'agents'       => array( _x( 'AI agents', 'settings section heading', 'spamshield-wp' ), '' ),
			'uninstall'    => array( _x( 'Uninstall', 'settings section heading', 'spamshield-wp' ), '' ),
		);

		foreach ( $this->get_detected_modules() as $module_id => $module ) {
			$section_titles[ $module_id ] = array( $module->get_label(), $module->get_description() );
		}

		// General shows its options fixed by a constant too, read-only and unregistered.
		$tab_schema = SETTINGS_TAB_GENERAL === $active_tab ? $this->get_core_schema()[ SETTINGS_TAB_GENERAL ] : ( $this->get_registered_schema()[ $active_tab ] ?? array() );

		$sections = array();

		foreach ( $tab_schema as $option_key => $schema_entry ) {
			$section_id = (string) ( $schema_entry['section'] ?? 'general' );

			if ( ! isset( $sections[ $section_id ] ) ) {
				$section_module          = SETTINGS_TAB_MODULES === $active_tab ? Plugin::instance()->get_module_registry()->get_module( $section_id ) : null;
				$sections[ $section_id ] = array(
					'title'          => $section_titles[ $section_id ][0] ?? '',
					'description'    => $section_titles[ $section_id ][1] ?? '',
					'status'         => $section_module instanceof Module ? $this->describe_module_status( Plugin::instance()->get_module_registry()->get_status( $section_id ) ) : '',
					'rules_in_force' => $section_module instanceof Module ? $this->describe_rules_in_force( $section_module ) : '',
					'fields'         => array(),
				);
			}

			$sections[ $section_id ]['fields'][] = $this->build_field( $option_key, $schema_entry );
		}

		return array_values( $sections );
	}

	/**
	 * Build one field's render data.
	 *
	 * @param string              $option_key   The option.
	 * @param array<string,mixed> $schema_entry The schema entry.
	 * @return array<string,mixed> The field.
	 */
	private function build_field( string $option_key, array $schema_entry ): array {
		$is_constant = $this->is_fixed_by_constant( $option_key );
		$field_value = $is_constant ? get_api_base_url() : $this->settings->read_option( $option_key, $schema_entry );

		// An invalid constant resolves to no URL; show what wp-config.php holds, so it can be corrected.
		if ( $is_constant && OPTION_API_BASE_URL === $option_key && '' === $field_value ) {
			$constant_value = constant( CONFIG_API_BASE_URL );
			$field_value    = is_scalar( $constant_value ) ? (string) $constant_value : '';
		}
		$value_note  = isset( $schema_entry['describe'] ) && is_callable( $schema_entry['describe'] ) ? (string) call_user_func( $schema_entry['describe'], $field_value ) : '';
		$key_state   = OPTION_API_KEY === $option_key ? $this->get_api_key_state() : '';
		$placeholder = (string) ( $schema_entry['placeholder'] ?? '' );

		if ( OPTION_API_KEY === $option_key ) {
			// The key itself never reaches the page; a hint stands in for it.
			$api_key     = get_api_key();
			$field_value = $is_constant ? ( null === $api_key ? __( 'Not a valid ss_ key', 'spamshield-wp' ) : get_api_key_hint( $api_key ) ) : '';
			$placeholder = self::API_KEY_STATE_STORED === $key_state ? get_api_key_hint( get_stored_api_key() ) : $placeholder;
		}

		if ( self::API_KEY_STATE_STORED === $key_state ) {
			$schema_entry['help'] = __( 'A key is already saved. Leave this empty to keep it, or enter a new one to replace it.', 'spamshield-wp' );
		}

		return array(
			'key'           => $option_key,
			'type'          => (string) $schema_entry['type'],
			'label'         => (string) ( $schema_entry['label'] ?? $option_key ),
			'help'          => (string) ( $schema_entry['help'] ?? '' ),
			'placeholder'   => $placeholder,
			'choices'       => is_array( $schema_entry['choices'] ?? null ) ? $schema_entry['choices'] : array(),
			'min'           => $schema_entry['min'] ?? null,
			'max'           => $schema_entry['max'] ?? null,
			'depends_on'    => (string) ( $schema_entry['depends_on'] ?? '' ),
			'display'       => (string) ( $schema_entry['display'] ?? '' ),
			'value_note'    => $value_note,
			'value'         => $field_value,
			'is_readonly'   => $is_constant,
			/* translators: %s is the name of a wp-config.php constant */
			'readonly_note' => $is_constant ? sprintf( __( 'Set by %s in wp-config.php.', 'spamshield-wp' ), OPTION_API_KEY === $option_key ? CONFIG_API_KEY : CONFIG_API_BASE_URL ) : '',
			'key_state'     => $key_state,
		);
	}

	/**
	 * Check whether an option is overridden by its wp-config.php constant.
	 *
	 * @param string $option_key The option.
	 * @return bool True when the constant is defined.
	 */
	private function is_fixed_by_constant( string $option_key ): bool {
		$is_fixed = false;

		if ( OPTION_API_KEY === $option_key ) {
			$is_fixed = is_api_key_from_constant();
		} elseif ( OPTION_API_BASE_URL === $option_key ) {
			$is_fixed = is_api_base_url_from_constant();
		} else {
			// Other options have no constant.
		}

		return $is_fixed;
	}

	/**
	 * Build the paragraph under the tabs that says what a tab's settings reach.
	 *
	 * @param string $active_tab A SETTINGS_TAB_* value.
	 * @return string The paragraph, or an empty string.
	 */
	private function build_tab_intro( string $active_tab ): string {
		$module_labels = array_values( array_map( fn( $module ) => $module->get_label(), $this->get_detected_modules() ) );
		$tab_intro     = '';

		if ( SETTINGS_TAB_PROTECTION === $active_tab && empty( $module_labels ) ) {
			/* translators: %s is the plugin name, SpamShield */
			$tab_intro = sprintf( __( 'These rules apply to every module. No module is in use yet: none of the plugins %s works with is installed.', 'spamshield-wp' ), PLUGIN_NAME );
		} elseif ( SETTINGS_TAB_PROTECTION === $active_tab ) {
			/* translators: 1: a list of module names, such as "Contact Form 7", 2: the plugin name, SpamShield */
			$tab_intro = sprintf( __( 'These rules apply to every module, and so to everything %2$s checks on this site. In use here: %1$s. Settings for one module only are on the Modules tab.', 'spamshield-wp' ), implode( ', ', $module_labels ), PLUGIN_NAME );
		} elseif ( SETTINGS_TAB_MODULES === $active_tab ) {
			/* translators: %s is the plugin name, SpamShield */
			$tab_intro = sprintf( __( 'Each module connects %s to one plugin. The settings here apply to that plugin only. The rules on the Protection tab apply to every module.', 'spamshield-wp' ), PLUGIN_NAME );
		} else {
			// General and Advanced need no introduction.
		}

		return $tab_intro;
	}

	/**
	 * Build the General tab's status rows: server, key, health, quota and kinds.
	 *
	 * @return array<int,array{label:string,value:string,is_problem:bool}> The rows.
	 */
	private function build_status_rows(): array {
		$capabilities  = Plugin::instance()->get_api_client()->get_capabilities();
		$health_record = Plugin::instance()->get_api_health()->get();
		$api_key       = get_api_key();
		$server_source = __( 'the default', 'spamshield-wp' );

		if ( is_api_base_url_from_constant() ) {
			/* translators: %s is the name of a wp-config.php constant */
			$server_source = sprintf( __( '%s in wp-config.php', 'spamshield-wp' ), CONFIG_API_BASE_URL );
		} elseif ( '' !== $this->settings->get_string( OPTION_API_BASE_URL ) ) {
			$server_source = __( 'the setting below', 'spamshield-wp' );
		} else {
			// The default server is in use.
		}

		$server_version = is_array( $capabilities['server'] ?? null )
			? sprintf( '%s %s', (string) ( $capabilities['server']['name'] ?? '' ), (string) ( $capabilities['server']['version'] ?? '' ) )
			: _x( 'Not reachable just now', 'status of a server', 'spamshield-wp' );

		$kind_labels = array();

		foreach ( is_array( $capabilities['kinds'] ?? null ) ? $capabilities['kinds'] : array() as $kind_entry ) {
			if ( is_array( $kind_entry ) && is_string( $kind_entry['kind'] ?? null ) ) {
				/* translators: %s is an API kind such as contact-message */
				$kind_labels[] = true === ( $kind_entry['enabled'] ?? false ) ? $kind_entry['kind'] : sprintf( __( '%s (switched off)', 'spamshield-wp' ), $kind_entry['kind'] );
			}
		}

		/* translators: %s is the name of a wp-config.php constant */
		$key_source = is_api_key_from_constant() ? sprintf( __( '%s in wp-config.php', 'spamshield-wp' ), CONFIG_API_KEY ) : __( 'the setting below', 'spamshield-wp' );

		if ( null !== $api_key ) {
			/* translators: 1: an API server URL or a shortened API key, 2: where it came from, such as "the setting below" */
			$key_value = sprintf( __( '%1$s (from %2$s)', 'spamshield-wp' ), get_api_key_hint( $api_key ), $key_source );
		} elseif ( is_api_key_from_constant() ) {
			/* translators: %s is the name of a wp-config.php constant */
			$key_value = sprintf( __( '%s in wp-config.php is not a valid ss_ key.', 'spamshield-wp' ), CONFIG_API_KEY );
		} elseif ( '' !== get_stored_api_key() ) {
			$key_value = __( 'The stored key is not a valid ss_ key. Enter it again below.', 'spamshield-wp' );
		} else {
			$key_value = __( 'Not set. Enter it below.', 'spamshield-wp' );
		}

		$quota_value = __( 'Not known yet', 'spamshield-wp' );

		if ( null !== $health_record['rate_limit_remaining'] && null !== $health_record['rate_limit_checked_at'] ) {
			/* translators: 1: a number of API calls, 2: a date and time */
			$quota_value = sprintf( __( '%1$s (checked %2$s)', 'spamshield-wp' ), number_format_i18n( $health_record['rate_limit_remaining'] ), $this->format_time( $health_record['rate_limit_checked_at'] ) );
		} elseif ( null !== $health_record['rate_limit_remaining'] ) {
			$quota_value = number_format_i18n( $health_record['rate_limit_remaining'] );
		} else {
			// No quota figure recorded yet.
		}

		if ( '' !== get_api_base_url() ) {
			/* translators: 1: an API server URL or a shortened API key, 2: where it came from, such as "the setting below" */
			$server_value = sprintf( __( '%1$s (from %2$s)', 'spamshield-wp' ), get_api_base_url(), $server_source );
		} else {
			/* translators: %s is where the API server URL came from, such as "the setting below" */
			$server_value = sprintf( __( 'Not valid (from %s), so nothing is being checked', 'spamshield-wp' ), $server_source );
		}

		return array(
			array(
				'label'      => _x( 'API server', 'setting; the address of the server that provides the API', 'spamshield-wp' ),
				'value'      => $server_value,
				'is_problem' => '' === get_api_base_url(),
			),
			array(
				'label'      => __( 'Server software', 'spamshield-wp' ),
				'value'      => $server_version,
				'is_problem' => null === $capabilities,
			),
			array(
				'label'      => __( 'API key', 'spamshield-wp' ),
				'value'      => $key_value,
				'is_problem' => null === $api_key,
			),
			array(
				'label'      => _x( 'Last successful call', 'status label; an API request, not a phone call', 'spamshield-wp' ),
				'value'      => $this->format_time( $health_record['last_success_at'] ),
				'is_problem' => false,
			),
			array(
				'label'      => _x( 'Last failure', 'status label; an API request that failed', 'spamshield-wp' ),
				'value'      => null === $health_record['last_failure_at'] ? __( 'None', 'spamshield-wp' ) : sprintf( '%s: %s', $this->format_time( $health_record['last_failure_at'] ), $this->explain_last_failure( $health_record ) ),
				'is_problem' => Plugin::instance()->get_api_health()->is_failing(),
			),
			array(
				'label'      => __( 'API calls available at last check', 'spamshield-wp' ),
				'value'      => $quota_value,
				'is_problem' => 0 === $health_record['rate_limit_remaining'],
			),
			array(
				'label'      => _x( 'Checks the server offers', 'status label; the kinds of spam check that the server can do', 'spamshield-wp' ),
				'value'      => empty( $kind_labels ) ? __( 'Not known yet', 'spamshield-wp' ) : implode( ', ', $kind_labels ),
				'is_problem' => false,
			),
		);
	}

	/**
	 * Fetch the account once when the recorded quota figure is missing or over an hour old.
	 */
	private function refresh_stale_quota(): void {
		$checked_at  = Plugin::instance()->get_api_health()->get()['rate_limit_checked_at'];
		$is_stale    = null === $checked_at || ( time() - $checked_at ) > QUOTA_REFRESH_AFTER_SECS;
		$is_too_soon = false !== get_transient( TRANSIENT_QUOTA_REFRESH );

		// The transient limits attempts to one an hour, since unmetered accounts and failures record no figure.
		if ( $is_stale && ! $is_too_soon && null !== get_api_key() ) {
			set_transient( TRANSIENT_QUOTA_REFRESH, time(), QUOTA_REFRESH_AFTER_SECS );
			Plugin::instance()->get_api_client()->get_account( QUOTA_REFRESH_TIMEOUT_SECS );
		}
	}

	/**
	 * Build the Advanced tab's rows describing how this very request's IP was resolved.
	 *
	 * @return array<int,array{label:string,value:string,is_problem:bool}> The rows.
	 */
	private function build_ip_rows(): array {
		$visitor_ip     = Plugin::instance()->get_visitor_ip();
		$source_labels  = array(
			IP_SOURCE_REMOTE_ADDR   => __( 'the connection itself (REMOTE_ADDR)', 'spamshield-wp' ),
			IP_SOURCE_CLOUDFLARE    => __( 'Cloudflare\'s CF-Connecting-IP header', 'spamshield-wp' ),
			IP_SOURCE_TRUSTED_PROXY => __( 'the trusted proxy\'s header', 'spamshield-wp' ),
			IP_SOURCE_NONE          => __( 'nowhere: no trustworthy address', 'spamshield-wp' ),
		);
		$ip_explanation = get_visitor_ip_warning_explanation( $visitor_ip );

		return array(
			array(
				/* translators: %s is the plugin name, SpamShield */
				'label'      => sprintf( __( 'Your address, as %s sees it', 'spamshield-wp' ), PLUGIN_NAME ),
				'value'      => $visitor_ip->get_ip() ?? __( 'Unknown', 'spamshield-wp' ),
				'is_problem' => null === $visitor_ip->get_ip(),
			),
			array(
				'label'      => _x( 'Found from', 'status label; where the visitor\'s IP address was read from', 'spamshield-wp' ),
				'value'      => $source_labels[ $visitor_ip->get_source() ] ?? $visitor_ip->get_source(),
				'is_problem' => false,
			),
			array(
				'label'      => __( 'Connection address (REMOTE_ADDR)', 'spamshield-wp' ),
				'value'      => $visitor_ip->get_remote_addr() ?? __( 'Missing or invalid', 'spamshield-wp' ),
				'is_problem' => false,
			),
			array(
				'label'      => __( 'Problem', 'spamshield-wp' ),
				'value'      => '' !== $ip_explanation ? $ip_explanation : __( 'None found', 'spamshield-wp' ),
				'is_problem' => '' !== $ip_explanation,
			),
		);
	}

	/**
	 * Get the labels of registered modules whose host plugin isn't installed.
	 *
	 * @return array<int,string> The labels.
	 */
	private function get_missing_host_labels(): array {
		$missing_modules = array_filter( Plugin::instance()->get_module_registry()->get_modules(), fn( $module ) => ! $module->is_host_available() );

		return array_values( array_map( fn( $module ) => $module->get_label(), $missing_modules ) );
	}

	/**
	 * Read and forget this user's last connection test.
	 *
	 * @return array<string,mixed>|null The outcome, or null when there was none.
	 */
	private function take_connection_test(): ?array {
		$transient_name = TRANSIENT_CONNECTION_TEST . get_current_user_id();
		$test_outcome   = get_transient( $transient_name );

		delete_transient( $transient_name );

		return is_array( $test_outcome ) ? $test_outcome : null;
	}

	/**
	 * Describe a module status for its section heading.
	 *
	 * @param string $module_status A MODULE_STATUS_* value.
	 * @return string The description.
	 */
	private function describe_module_status( string $module_status ): string {
		$status_labels = array(
			MODULE_STATUS_ACTIVE           => _x( 'Checking submissions', 'status; the plugin is scanning submitted forms for spam', 'spamshield-wp' ),
			/* translators: %s is the older plugin's name, Spam Shield */
			MODULE_STATUS_PASSIVE          => sprintf( __( 'Paused while the older %s plugin is active', 'spamshield-wp' ), LEGACY_PLUGIN_NAME ),
			MODULE_STATUS_DISABLED         => _x( 'Switched off', 'status of a feature; disabled', 'spamshield-wp' ),
			MODULE_STATUS_KIND_UNAVAILABLE => __( 'Standing down: the API server does not offer this check', 'spamshield-wp' ),
			MODULE_STATUS_FAILED           => __( 'Failed to start; see the notice above', 'spamshield-wp' ),
		);

		return $status_labels[ $module_status ] ?? '';
	}

	/**
	 * Explain the health record's last failure from its code and reason, whether or not calls are failing now.
	 *
	 * @param array<string,mixed> $health_record The record.
	 * @return string The explanation.
	 */
	private function explain_last_failure( array $health_record ): string {
		return Plugin::instance()->get_api_health()->explain_failure_code( (string) $health_record['last_failure_code'], $health_record['last_failure_reason'] );
	}

	/**
	 * Format a Unix time for the page, in the site's date and time format.
	 *
	 * @param int|null $timestamp The time, or null.
	 * @return string The formatted time, or Never.
	 */
	private function format_time( ?int $timestamp ): string {
		return null === $timestamp ? __( 'Never', 'spamshield-wp' ) : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}
}
