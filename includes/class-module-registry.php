<?php
/**
 * Module Registry
 *
 * @package SpamShield_WP
 * @since 0.3.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Collects core and bundled modules, checks each one, and starts those that pass.
 *
 * @since 0.3.0
 */
class Module_Registry {

	/**
	 * Registered modules, keyed by id.
	 *
	 * @var array<string,Module>
	 */
	private array $modules = array();

	/**
	 * Ids of the modules that ship in this plugin.
	 *
	 * @var array<string,bool>
	 */
	private array $core_module_ids = array();

	/**
	 * Each module's status, keyed by id: one of the MODULE_STATUS_* values.
	 *
	 * @var array<string,string>
	 */
	private array $statuses = array();

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private bool $is_booted = false;

	/**
	 * Register a module. Bundled modules call this from the spamshield_register_modules action.
	 *
	 * A bundled module whose id matches a core module's replaces it (open decision 1 in the
	 * tracker); otherwise the first module registered under an id keeps it.
	 *
	 * @param mixed $module A Module.
	 * @return bool True when registered.
	 */
	public function register( mixed $module ): bool {
		$is_registered = false;

		if ( $this->is_booted ) {
			write_log( LOG_LEVEL_WARNING, 'A module was registered after spamshield_register_modules fired; ignored.' );
		} elseif ( ! $module instanceof Module ) {
			write_log( LOG_LEVEL_WARNING, 'Something other than a SpamShield_WP\Module was registered; ignored.' );
		} elseif ( 1 !== preg_match( MODULE_ID_PATTERN, $module->get_id() ) ) {
			write_log( LOG_LEVEL_WARNING, sprintf( 'Module id "%s" is not lower-case letters, digits and hyphens; ignored.', $module->get_id() ) );
		} elseif ( $module->get_api_version() < MODULE_API_VERSION_MIN || $module->get_api_version() > MODULE_API_VERSION ) {
			write_log( LOG_LEVEL_WARNING, sprintf( 'Module %s was written for module API %d; this SpamShield supports %d to %d. Ignored.', $module->get_id(), $module->get_api_version(), MODULE_API_VERSION_MIN, MODULE_API_VERSION ) );
		} elseif ( isset( $this->modules[ $module->get_id() ] ) && ! isset( $this->core_module_ids[ $module->get_id() ] ) ) {
			write_log( LOG_LEVEL_WARNING, sprintf( 'Module id %s is already registered; the second one is ignored.', $module->get_id() ) );
		} else {
			if ( isset( $this->modules[ $module->get_id() ] ) ) {
				write_log( LOG_LEVEL_INFO, sprintf( 'A bundled %s module replaces the core one.', $module->get_id() ) );
				unset( $this->core_module_ids[ $module->get_id() ] );
			}

			$this->modules[ $module->get_id() ] = $module;
			$is_registered                      = true;
		}

		return $is_registered;
	}

	/**
	 * Load core modules, collect bundled ones, check each, and start those that pass.
	 *
	 * @param bool $is_passive Whether the plugin is standing aside for the legacy plugin.
	 */
	public function boot( bool $is_passive ): void {
		$this->register_core_modules();

		/**
		 * Register bundled modules: call $registry->register( new My_Module( __DIR__ ) ).
		 *
		 * Fires on plugins_loaded. Require the module class inside the callback, since it
		 * extends SpamShield_WP\Module.
		 *
		 * @since 0.3.0
		 *
		 * @param Module_Registry $registry The registry.
		 */
		do_action( 'spamshield_register_modules', $this );

		$this->is_booted = true;

		foreach ( $this->modules as $module_id => $module ) {
			$this->statuses[ $module_id ] = $this->evaluate( $module, $is_passive );

			if ( MODULE_STATUS_HOST_MISSING !== $this->statuses[ $module_id ] ) {
				$this->add_clean_up_hooks( $module );
			}

			if ( MODULE_STATUS_ACTIVE === $this->statuses[ $module_id ] ) {
				$this->start( $module );
			}
		}
	}

	/**
	 * Get every registered module.
	 *
	 * @return array<string,Module> Modules keyed by id.
	 */
	public function get_modules(): array {
		return $this->modules;
	}

	/**
	 * Get one module.
	 *
	 * @param string $module_id The id.
	 * @return Module|null The module, or null.
	 */
	public function get_module( string $module_id ): ?Module {
		return $this->modules[ $module_id ] ?? null;
	}

	/**
	 * Get a module's status.
	 *
	 * @param string $module_id The id.
	 * @return string One of the MODULE_STATUS_* values; empty before boot.
	 */
	public function get_status( string $module_id ): string {
		return $this->statuses[ $module_id ] ?? '';
	}

	/**
	 * Check whether a module ships in this plugin.
	 *
	 * @param string $module_id The id.
	 * @return bool True for a core module.
	 */
	public function is_core_module( string $module_id ): bool {
		return isset( $this->core_module_ids[ $module_id ] );
	}

	/**
	 * Get the schema entry for a module's on/off switch.
	 *
	 * @param Module $module The module.
	 * @return array<string,mixed> The entry.
	 */
	public function get_enabled_schema( Module $module ): array {
		return array(
			'type'    => Option_Schema::TYPE_BOOL,
			'default' => $module->is_enabled_by_default(),
			'label'   => $module->get_enabled_label(),
		);
	}

	/**
	 * Get the module failures recorded when register_hooks() threw.
	 *
	 * @return array<string,array{message:string,failed_at:int}> Failures keyed by module id.
	 */
	public function get_failures(): array {
		$stored_failures = get_option( OPTION_MODULE_FAILURES, array() );

		return is_array( $stored_failures ) ? $stored_failures : array();
	}

	/**
	 * Require and register the modules that ship in modules/.
	 */
	private function register_core_modules(): void {
		foreach ( CORE_MODULE_IDS as $module_id ) {
			$module_directory = SPAMSHIELD_WP_PATH . 'modules/' . $module_id;
			$module_class     = __NAMESPACE__ . '\\Modules\\' . str_replace( ' ', '_', ucwords( str_replace( '-', ' ', $module_id ) ) ) . '_Module';

			require_once $module_directory . '/class-' . $module_id . '-module.php';

			$this->core_module_ids[ $module_id ] = true;
			$this->register( new $module_class( $module_directory ) );
		}
	}

	/**
	 * Decide a module's status. The kind check runs last, since it may need the capabilities.
	 *
	 * @param Module $module     The module.
	 * @param bool   $is_passive Whether the plugin is passive.
	 * @return string One of the MODULE_STATUS_* values.
	 */
	private function evaluate( Module $module, bool $is_passive ): string {
		$status = MODULE_STATUS_ACTIVE;

		if ( ! $module->is_host_available() ) {
			$status = MODULE_STATUS_HOST_MISSING;
		} elseif ( ! $this->is_switched_on( $module ) ) {
			$status = MODULE_STATUS_DISABLED;
		} elseif ( $is_passive ) {
			$status = MODULE_STATUS_PASSIVE;
		} elseif ( $this->has_unavailable_kind( $module ) ) {
			$status = MODULE_STATUS_KIND_UNAVAILABLE;
		} else {
			// Every check passed.
		}

		return $status;
	}

	/**
	 * Check whether a module's on/off switch is on.
	 *
	 * Read without get_enabled_schema(), whose translated label can't be fetched this early:
	 * modules are evaluated on plugins_loaded, before init.
	 *
	 * @since 3.1.0
	 * @param Module $module The module.
	 * @return bool True when it is on.
	 */
	private function is_switched_on( Module $module ): bool {
		$switch_rule = array(
			'type'    => Option_Schema::TYPE_BOOL,
			'default' => $module->is_enabled_by_default(),
		);

		return true === Plugin::instance()->get_settings()->read_option( $module->get_option_key( 'enabled' ), $switch_rule );
	}

	/**
	 * Check whether the server says any of the module's kinds is absent or switched off.
	 *
	 * Unknown capabilities (server unreachable) count as available: the check itself then fails open.
	 *
	 * @param Module $module The module.
	 * @return bool True when a kind is known to be unavailable.
	 */
	private function has_unavailable_kind( Module $module ): bool {
		$unavailable_kinds = array_filter(
			$module->get_object_types(),
			fn( $object_type ) => false === Plugin::instance()->get_api_client()->is_kind_enabled( (string) $object_type )
		);

		if ( ! empty( $unavailable_kinds ) ) {
			$module->log( LOG_LEVEL_WARNING, sprintf( 'Standing down: the API server does not serve %s.', implode( ', ', $unavailable_kinds ) ) );
		}

		return ! empty( $unavailable_kinds );
	}

	/**
	 * Call a module's register_clean_up_hooks(), logging a failure instead of taking the site down.
	 *
	 * @since 3.1.0
	 * @param Module $module The module.
	 */
	private function add_clean_up_hooks( Module $module ): void {
		try {
			$module->register_clean_up_hooks();
		} catch ( \Throwable $thrown_error ) {
			write_log( LOG_LEVEL_ERROR, sprintf( 'Module %s could not add its clean-up hooks: %s in %s:%d', $module->get_id(), $thrown_error->getMessage(), $thrown_error->getFile(), $thrown_error->getLine() ) );
		}
	}

	/**
	 * Call a module's register_hooks(), recording a failure instead of taking the site down.
	 *
	 * @param Module $module The module.
	 */
	private function start( Module $module ): void {
		$module_id = $module->get_id();
		$failures  = $this->get_failures();

		try {
			$module->register_hooks();

			if ( isset( $failures[ $module_id ] ) ) {
				unset( $failures[ $module_id ] );
				update_option( OPTION_MODULE_FAILURES, $failures );
			}
		} catch ( \Throwable $thrown_error ) {
			$this->statuses[ $module_id ] = MODULE_STATUS_FAILED;
			$failures[ $module_id ]       = array(
				'message'   => $thrown_error->getMessage(),
				'failed_at' => time(),
			);

			update_option( OPTION_MODULE_FAILURES, $failures );
			write_log( LOG_LEVEL_ERROR, sprintf( 'Module %s failed to start: %s in %s:%d', $module_id, $thrown_error->getMessage(), $thrown_error->getFile(), $thrown_error->getLine() ) );
		}
	}
}
