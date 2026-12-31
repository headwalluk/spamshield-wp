<?php
/**
 * Main Plugin Class
 *
 * @package SpamShield_WP
 * @since 0.1.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Main Plugin Class.
 *
 * @since 0.1.0
 */
class Plugin {

	/**
	 * Single instance of the class.
	 *
	 * @since 0.1.0
	 * @var ?Plugin
	 */
	private static ?Plugin $instance = null;

	/**
	 * Whether boot() has run.
	 *
	 * @since 0.1.0
	 * @var bool
	 */
	private bool $is_booted = false;

	/**
	 * Whether the plugin is standing aside for the old Spam Shield plugin.
	 *
	 * @since 0.1.0
	 * @var bool
	 */
	private bool $is_passive = false;

	/**
	 * The settings reader, built on first use.
	 *
	 * @since 3.1.0
	 * @var ?Settings
	 */
	private ?Settings $settings = null;

	/**
	 * The shared API client, built on first use.
	 *
	 * @since 0.10.0
	 * @var ?Api_Client
	 */
	private ?Api_Client $api_client = null;

	/**
	 * The shared IP reputation service, built on first use.
	 *
	 * @since 0.10.0
	 * @var ?Ip_Reputation
	 */
	private ?Ip_Reputation $ip_reputation = null;

	/**
	 * The shared check pipeline, built on first use.
	 *
	 * @since 0.10.0
	 * @var ?Checker
	 */
	private ?Checker $checker = null;

	/**
	 * The activity log, built on first use.
	 *
	 * @since 0.10.0
	 * @var ?Activity_Log
	 */
	private ?Activity_Log $activity_log = null;

	/**
	 * The record of how API calls are going, built on first use.
	 *
	 * @since 3.1.0
	 * @var ?Api_Health
	 */
	private ?Api_Health $api_health = null;

	/**
	 * The import of the older plugin's settings, built on first use.
	 *
	 * @since 3.1.0
	 * @var ?Legacy_Import
	 */
	private ?Legacy_Import $legacy_import = null;

	/**
	 * The module registry, built on first use.
	 *
	 * @since 0.10.0
	 * @var ?Module_Registry
	 */
	private ?Module_Registry $module_registry = null;

	/**
	 * This request's visitor IP resolution, built on first use.
	 *
	 * @since 0.10.0
	 * @var ?Visitor_Ip
	 */
	private ?Visitor_Ip $visitor_ip = null;

	/**
	 * The abilities offered to AI agents, built on first use.
	 *
	 * @since 3.2.0
	 * @var ?Abilities
	 */
	private ?Abilities $abilities = null;

	/**
	 * Get single instance of the class.
	 *
	 * @since 0.1.0
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Get the settings reader.
	 *
	 * @since 3.1.0
	 * @return Settings The reader.
	 */
	public function get_settings(): Settings {
		if ( null === $this->settings ) {
			$this->settings = new Settings();
		}

		return $this->settings;
	}

	/**
	 * Get the shared API client, built from the configured key, base URL and caller host.
	 *
	 * @since 0.10.0
	 * @return Api_Client The client.
	 */
	public function get_api_client(): Api_Client {
		if ( null === $this->api_client ) {
			$this->api_client = new Api_Client( get_api_key(), get_api_base_url(), get_caller_host() );
		}

		return $this->api_client;
	}

	/**
	 * Get the shared IP reputation service.
	 *
	 * @since 0.10.0
	 * @return Ip_Reputation The service.
	 */
	public function get_ip_reputation(): Ip_Reputation {
		if ( null === $this->ip_reputation ) {
			$this->ip_reputation = new Ip_Reputation( $this->get_api_client() );
		}

		return $this->ip_reputation;
	}

	/**
	 * Get the shared check pipeline.
	 *
	 * @since 0.10.0
	 * @return Checker The pipeline.
	 */
	public function get_checker(): Checker {
		if ( null === $this->checker ) {
			$this->checker = new Checker( $this->get_api_client(), $this->get_ip_reputation() );
		}

		return $this->checker;
	}

	/**
	 * Get the activity log.
	 *
	 * @since 0.10.0
	 * @return Activity_Log The log.
	 */
	public function get_activity_log(): Activity_Log {
		if ( null === $this->activity_log ) {
			$this->activity_log = new Activity_Log();
		}

		return $this->activity_log;
	}

	/**
	 * Get the record of how API calls are going.
	 *
	 * @since 3.1.0
	 * @return Api_Health The record.
	 */
	public function get_api_health(): Api_Health {
		if ( null === $this->api_health ) {
			$this->api_health = new Api_Health();
		}

		return $this->api_health;
	}

	/**
	 * Get the import of the older plugin's settings.
	 *
	 * @since 3.1.0
	 * @return Legacy_Import The import.
	 */
	public function get_legacy_import(): Legacy_Import {
		if ( null === $this->legacy_import ) {
			$this->legacy_import = new Legacy_Import();
		}

		return $this->legacy_import;
	}

	/**
	 * Get the abilities offered to AI agents.
	 *
	 * @since 3.2.0
	 * @return Abilities The abilities.
	 */
	public function get_abilities(): Abilities {
		if ( null === $this->abilities ) {
			$this->abilities = new Abilities( $this->get_settings() );
		}

		return $this->abilities;
	}

	/**
	 * Get the module registry.
	 *
	 * @since 0.10.0
	 * @return Module_Registry The registry.
	 */
	public function get_module_registry(): Module_Registry {
		if ( null === $this->module_registry ) {
			$this->module_registry = new Module_Registry();
		}

		return $this->module_registry;
	}

	/**
	 * Get this request's visitor IP resolution, resolved once per request.
	 *
	 * @since 0.10.0
	 * @return Visitor_Ip The resolution.
	 */
	public function get_visitor_ip(): Visitor_Ip {
		if ( null === $this->visitor_ip ) {
			// Visitor_Ip validates every value it reads; nothing here is output or stored unvalidated.
			$this->visitor_ip = new Visitor_Ip( $_SERVER, get_cloudflare_ip_ranges(), get_trusted_proxy_header(), get_trusted_proxy_ranges() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated as IP addresses inside Visitor_Ip.
		}

		return $this->visitor_ip;
	}

	/**
	 * Register the plugin's top-level hooks.
	 *
	 * @since 0.1.0
	 */
	public function run(): void {
		add_action( 'plugins_loaded', array( $this, 'boot' ) );
		add_action( 'init', array( $this, 'load_textdomain' ) );

		// Supports must-use installs, where activation hooks don't fire.
		add_action( 'admin_init', array( $this, 'check_first_run' ), 1 );
		add_action( 'admin_init', array( $this->get_legacy_import(), 'maybe_run' ), 2 );

		add_action( 'before_woocommerce_init', array( $this, 'declare_woocommerce_compatibility' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
		add_action( 'admin_init', array( $this, 'add_privacy_policy_content' ) );
		add_action( ACTIVITY_PRUNE_HOOK, array( $this, 'prune_activity' ) );

		// Setting up and testing by AI agents, through the Abilities API.
		add_action( 'wp_abilities_api_categories_init', array( $this->get_abilities(), 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this->get_abilities(), 'register_abilities' ) );

		// Fires only when the value changes, from the settings page, WP-CLI or code.
		add_action( 'add_option_' . OPTION_API_BASE_URL, array( $this, 'on_api_base_url_change' ) );
		add_action( 'update_option_' . OPTION_API_BASE_URL, array( $this, 'on_api_base_url_change' ) );
		add_action( 'add_option_' . OPTION_API_KEY, array( $this, 'on_stored_api_key_change' ) );
		add_action( 'update_option_' . OPTION_API_KEY, array( $this, 'on_stored_api_key_change' ) );
		add_action( 'delete_option_' . OPTION_API_KEY, array( $this, 'on_stored_api_key_change' ) );

		if ( is_admin() ) {
			$activity_page    = new Activity_Page();
			$settings_page    = new Settings_Page( $this->get_settings() );
			$dashboard_widget = new Dashboard_Widget();

			// The SpamShield menu and Activity screen. Before the Settings submenu, which hangs from it.
			add_action( 'admin_menu', array( $activity_page, 'add_menu' ), 9 );
			add_action( 'admin_enqueue_scripts', array( $activity_page, 'enqueue_styles' ) );
			add_filter( 'set_screen_option_' . ACTIVITY_PER_PAGE_OPTION, array( $activity_page, 'save_per_page' ), 10, 3 );

			// The settings page, its two buttons, and its link on the Plugins screen.
			add_action( 'admin_menu', array( $settings_page, 'add_settings_page' ) );
			add_action( 'admin_init', array( $settings_page, 'register_settings' ) );
			add_action( 'admin_enqueue_scripts', array( $settings_page, 'enqueue_scripts' ) );
			add_action( 'admin_post_' . ACTION_TEST_CONNECTION, array( $settings_page, 'handle_test_connection' ) );
			add_action( 'admin_post_' . ACTION_DELETE_STORED_KEY, array( $settings_page, 'handle_delete_stored_key' ) );
			add_filter( 'plugin_action_links_' . SPAMSHIELD_WP_BASENAME, array( $settings_page, 'add_action_links' ) );

			// The Dashboard summary.
			add_action( 'wp_dashboard_setup', array( $dashboard_widget, 'add_widget' ) );

			// Plugins screen: the older plugin's row and this one's point at each other.
			add_action( 'after_plugin_row_' . LEGACY_PLUGIN_BASENAME, array( $this, 'render_legacy_plugin_row_note' ) );
			add_filter( 'plugin_row_meta', array( $this, 'add_plugin_row_meta' ), 10, 2 );
		}
	}

	/**
	 * Add a note under the older Spam Shield plugin's row on the Plugins screen, saying this plugin replaces it.
	 *
	 * @since 3.0.0
	 */
	public function render_legacy_plugin_row_note(): void {
		global $wp_list_table;

		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$is_legacy_active = is_plugin_active( LEGACY_PLUGIN_BASENAME );
		$column_count     = $wp_list_table instanceof \WP_List_Table ? $wp_list_table->get_column_count() : 3;

		if ( $is_legacy_active ) {
			/* translators: 1: the older plugin's name, Spam Shield, 2: the plugin name, SpamShield */
			$note_text = sprintf( __( 'This is the older %1$s 2.x. %2$s is paused while it is active, so nothing is checked twice. Deactivate it to switch over: %2$s copies across the settings they share.', 'spamshield-wp' ), LEGACY_PLUGIN_NAME, PLUGIN_NAME );
		} else {
			/* translators: 1: the older plugin's name, Spam Shield, 2: the plugin name, SpamShield */
			$note_text = sprintf( __( 'This is the older %1$s 2.x, and %2$s has taken over from it. Keep it until you are sure you won\'t switch back, then delete it.', 'spamshield-wp' ), LEGACY_PLUGIN_NAME, PLUGIN_NAME );
		}

		printf(
			'<tr class="plugin-update-tr %1$s"><td colspan="%2$d" class="plugin-update colspanchange"><div class="notice inline notice-%3$s notice-alt"><p><strong>%4$s</strong> %5$s</p></div></td></tr>',
			esc_attr( $is_legacy_active ? 'active' : 'inactive' ),
			(int) $column_count,
			esc_attr( $is_legacy_active ? 'warning' : 'info' ),
			/* translators: %s is the plugin name, SpamShield */
			esc_html( sprintf( __( 'Replaced by %s.', 'spamshield-wp' ), PLUGIN_NAME ) ),
			esc_html( $note_text )
		);
	}

	/**
	 * Add "Replaces Spam Shield 2.x" to this plugin's row on the Plugins screen.
	 *
	 * @since 3.0.0
	 * @param mixed $plugin_meta The row's links and details.
	 * @param mixed $plugin_file The plugin's basename.
	 * @return mixed The row's links and details.
	 */
	public function add_plugin_row_meta( mixed $plugin_meta, mixed $plugin_file ): mixed {
		$updated_meta = $plugin_meta;

		if ( SPAMSHIELD_WP_BASENAME === $plugin_file && is_array( $plugin_meta ) ) {
			/* translators: %s is the older plugin's name, Spam Shield */
			$updated_meta[] = esc_html( sprintf( __( 'Replaces %s 2.x', 'spamshield-wp' ), LEGACY_PLUGIN_NAME ) );
		}

		return $updated_meta;
	}

	/**
	 * Decide, once every plugin has loaded, whether to protect the site or stay passive.
	 *
	 * @since 0.1.0
	 */
	public function boot(): void {
		$this->is_passive = is_legacy_plugin_active();
		$this->is_booted  = true;

		// Declared only once the legacy plugin is known to be inactive: it declares the same names unguarded.
		if ( ! $this->is_passive ) {
			require_once SPAMSHIELD_WP_PATH . 'functions-legacy.php';
		}

		$this->get_module_registry()->boot( $this->is_passive );
	}

	/**
	 * Declare that the plugin works with WooCommerce's order tables (HPOS): it touches orders only through WC_Order.
	 *
	 * @since 0.11.0
	 */
	public function declare_woocommerce_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SPAMSHIELD_WP_FILE, true );
		}
	}

	/**
	 * Clear what was learned from the old API server when the setting changes.
	 *
	 * @since 0.3.0
	 */
	public function on_api_base_url_change(): void {
		clear_api_caches( 'API server' );
	}

	/**
	 * Clear what was learned with the old key when the stored key changes and is the one in use.
	 *
	 * @since 0.7.0
	 */
	public function on_stored_api_key_change(): void {
		if ( ! is_api_key_from_constant() ) {
			clear_api_caches( 'Stored API key' );
		}
	}

	/**
	 * Check whether the plugin is booted and protecting the site.
	 *
	 * @since 0.1.0
	 * @return bool True once booted and not passive.
	 */
	public function is_active(): bool {
		return $this->is_booted && ! $this->is_passive;
	}

	/**
	 * Load plugin text domain for translations bundled in languages/.
	 *
	 * @since 0.1.0
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'spamshield-wp', false, dirname( SPAMSHIELD_WP_BASENAME ) . '/languages' );
	}

	/**
	 * Delete activity entries past their retention. Runs on the daily cron.
	 *
	 * @since 0.6.0
	 */
	public function prune_activity(): void {
		$this->get_activity_log()->prune();
	}

	/**
	 * Suggest a paragraph for the site's privacy policy, in Settings, Privacy.
	 *
	 * @since 0.6.0
	 */
	public function add_privacy_policy_content(): void {
		$retention_days = get_activity_retention_days();
		$policy_text    = sprintf(
			/* translators: 1: a number of days, 2: the plugin name, SpamShield */
			_n(
				'To protect this site from spam and abuse, what you submit through its forms (your name, email address, message and IP address, and details of your browser) is checked by the %2$s service. A copy is kept on this site for %1$d day, so that a message blocked by mistake can be found and answered, and is then deleted.',
				'To protect this site from spam and abuse, what you submit through its forms (your name, email address, message and IP address, and details of your browser) is checked by the %2$s service. A copy is kept on this site for %1$d days, so that a message blocked by mistake can be found and answered, and is then deleted.',
				$retention_days,
				'spamshield-wp'
			),
			$retention_days,
			PLUGIN_NAME
		);

		wp_add_privacy_policy_content( PLUGIN_NAME, wp_kses_post( wpautop( $policy_text, false ) ) );
	}

	/**
	 * Store default options on first run, record the installed version, and keep the activity table current.
	 *
	 * Called from the activation hook and from admin_init, so must-use installs
	 * get their defaults too.
	 *
	 * @since 0.1.0
	 */
	public function check_first_run(): void {
		$this->get_activity_log()->maybe_install();

		$stored_version = get_option( OPTION_VERSION );

		if ( false === $stored_version ) {
			// add_option() leaves an existing value untouched.
			add_option( OPTION_DELETE_DATA_ON_UNINSTALL, DEFAULT_DELETE_DATA_ON_UNINSTALL );
			add_option( OPTION_VERSION, SPAMSHIELD_WP_VERSION );
		} elseif ( SPAMSHIELD_WP_VERSION !== $stored_version ) {
			update_option( OPTION_VERSION, SPAMSHIELD_WP_VERSION );
		} else {
			// Stored version is already current.
		}
	}

	/**
	 * Display admin notices.
	 *
	 * @since 0.1.0
	 */
	public function admin_notices(): void {
		if ( $this->is_passive && current_user_can( 'activate_plugins' ) ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%s</strong> %s</p></div>',
				/* translators: %s is the plugin name, SpamShield */
				esc_html( sprintf( __( '%s is paused.', 'spamshield-wp' ), PLUGIN_NAME ) ),
				/* translators: 1: the plugin name, SpamShield, 2: the older plugin's name, Spam Shield */
				esc_html( sprintf( __( 'The older %2$s plugin is still active, so %1$s is not checking anything. This stops every submission being checked twice.', 'spamshield-wp' ), PLUGIN_NAME, LEGACY_PLUGIN_NAME ) )
			);
		} elseif ( $this->is_active() && current_user_can( 'manage_options' ) && $this->get_api_health()->is_failing() ) {
			printf(
				'<div class="notice notice-error"><p><strong>%s</strong> %s %s</p></div>',
				/* translators: %s is the plugin name, SpamShield */
				esc_html( sprintf( __( '%s cannot reach the API, so submissions are not being checked.', 'spamshield-wp' ), PLUGIN_NAME ) ),
				esc_html( $this->get_api_health()->get_failure_explanation() ),
				esc_html_x( 'Submissions are still delivered.', 'messages sent through website forms still arrive', 'spamshield-wp' )
			);
		} else {
			// Nothing to report.
		}

		foreach ( current_user_can( 'manage_options' ) ? $this->get_module_registry()->get_failures() : array() as $failed_module_id => $module_failure ) {
			printf(
				'<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
				/* translators: 1: a module id such as contact-form-7, 2: the plugin name, SpamShield */
				esc_html( sprintf( __( 'The %2$s %1$s module failed to start, so it is not checking anything.', 'spamshield-wp' ), $failed_module_id, PLUGIN_NAME ) ),
				esc_html( (string) ( $module_failure['message'] ?? '' ) )
			);
		}

		$imported_keys = current_user_can( 'manage_options' ) ? $this->get_legacy_import()->get_pending_notice_keys() : array();

		if ( ! empty( $imported_keys ) ) {
			printf(
				'<div class="notice notice-info is-dismissible"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
				esc_html(
					sprintf(
						/* translators: 1: a number of settings, 2: the plugin name, SpamShield, 3: the older plugin's name, Spam Shield */
						_n( '%2$s copied %1$d setting from the older %3$s plugin.', '%2$s copied %1$d settings from the older %3$s plugin.', count( $imported_keys ), 'spamshield-wp' ),
						count( $imported_keys ),
						PLUGIN_NAME,
						LEGACY_PLUGIN_NAME
					)
				),
				esc_html__( 'Settings you had already saved here were left alone.', 'spamshield-wp' ),
				esc_url( get_settings_page_url( SETTINGS_TAB_PROTECTION ) ),
				esc_html__( 'Review them', 'spamshield-wp' )
			);
			$this->get_legacy_import()->clear_pending_notice();
		}

		$ip_warning = $this->is_active() && current_user_can( 'manage_options' ) ? get_visitor_ip_warning_explanation( $this->get_visitor_ip() ) : '';

		if ( '' !== $ip_warning ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%s</strong> %s</p></div>',
				/* translators: %s is the plugin name, SpamShield */
				esc_html( sprintf( __( '%s cannot see visitors\' real IP addresses.', 'spamshield-wp' ), PLUGIN_NAME ) ),
				esc_html( $ip_warning )
			);
		}
	}
}
