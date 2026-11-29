<?php
/**
 * Activity Page
 *
 * @package SpamShield_WP
 * @since 0.6.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * The top-level SpamShield menu, opening on Activity: the table of recent checks, and one entry's detail.
 *
 * @since 0.6.0
 */
class Activity_Page {

	/**
	 * Add the admin hooks. The menu goes in before Settings adds its submenu.
	 */
	public function run(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 9 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_styles' ) );
		add_filter( 'set_screen_option_' . ACTIVITY_PER_PAGE_OPTION, array( $this, 'save_per_page' ), 10, 3 );
	}

	/**
	 * Add the SpamShield menu and its Activity page.
	 */
	public function add_menu(): void {
		add_menu_page(
			/* translators: %s is the plugin name, SpamShield */
			sprintf( __( '%s activity', 'spamshield-wp' ), PLUGIN_NAME ),
			PLUGIN_NAME,
			SETTINGS_CAPABILITY,
			ADMIN_MENU_SLUG,
			array( $this, 'render_page' ),
			'dashicons-shield',
			76
		);

		$hook_suffix = add_submenu_page(
			ADMIN_MENU_SLUG,
			/* translators: %s is the plugin name, SpamShield */
			sprintf( __( '%s activity', 'spamshield-wp' ), PLUGIN_NAME ),
			_x( 'Activity', 'admin menu item; recent spam checks', 'spamshield-wp' ),
			SETTINGS_CAPABILITY,
			ACTIVITY_PAGE_SLUG,
			array( $this, 'render_page' )
		);

		if ( is_string( $hook_suffix ) ) {
			add_action( 'load-' . $hook_suffix, array( $this, 'on_load' ) );
		}
	}

	/**
	 * Enqueue the admin styles on SpamShield's pages and the Dashboard.
	 *
	 * @param mixed $hook_suffix The current admin page.
	 */
	public static function enqueue_styles( mixed $hook_suffix ): void {
		if ( is_string( $hook_suffix ) && ( 'index.php' === $hook_suffix || str_contains( $hook_suffix, 'page_' . ADMIN_MENU_SLUG ) ) ) {
			wp_enqueue_style( 'spamshield-admin', SPAMSHIELD_WP_URL . 'assets/admin/admin.css', array(), SPAMSHIELD_WP_VERSION );
		}
	}

	/**
	 * Keep the per-page screen option when it is ours.
	 *
	 * @param mixed $screen_value The value to save, or false.
	 * @param mixed $option_name  The option.
	 * @param mixed $new_value    The submitted value.
	 * @return mixed The value to save.
	 */
	public function save_per_page( mixed $screen_value, mixed $option_name, mixed $new_value ): mixed {
		return ACTIVITY_PER_PAGE_OPTION === $option_name && is_numeric( $new_value ) ? max( 1, min( 200, (int) $new_value ) ) : $screen_value;
	}

	/**
	 * Before output: run a delete, or add the per-page screen option.
	 */
	public function on_load(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reads the action to choose a nonce; check_admin_referer() runs before anything changes.
		$requested_action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		$requested_action = '' !== $requested_action && '-1' !== $requested_action ? $requested_action : ( isset( $_REQUEST['action2'] ) ? sanitize_key( wp_unslash( $_REQUEST['action2'] ) ) : '' );
		$single_id        = isset( $_REQUEST['entry'] ) ? absint( $_REQUEST['entry'] ) : 0;
		$bulk_ids         = isset( $_REQUEST['entries'] ) && is_array( $_REQUEST['entries'] ) ? array_map( 'absint', wp_unslash( $_REQUEST['entries'] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'delete' === $requested_action ) {
			if ( ! current_user_can( SETTINGS_CAPABILITY ) ) {
				wp_die( esc_html__( 'You are not allowed to do that.', 'spamshield-wp' ), 403 );
			}

			if ( empty( $bulk_ids ) ) {
				check_admin_referer( ACTION_DELETE_ACTIVITY . '_' . $single_id );
				$bulk_ids = array( $single_id );
			} else {
				check_admin_referer( 'bulk-entries' );
			}

			$deleted_count = Plugin::instance()->get_activity_log()->delete_entries( $bulk_ids );

			wp_safe_redirect( add_query_arg( 'deleted', $deleted_count, self::get_page_url() ) );
			exit;
		}

		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Entries per page', 'spamshield-wp' ),
				'default' => ACTIVITY_DEFAULT_PER_PAGE,
				'option'  => ACTIVITY_PER_PAGE_OPTION,
			)
		);
	}

	/**
	 * Render the activity table, or one entry when one is asked for.
	 */
	public function render_page(): void {
		if ( ! current_user_can( SETTINGS_CAPABILITY ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Chooses what to view; changes nothing.
		$entry_id      = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;
		$deleted_count = isset( $_GET['deleted'] ) ? absint( $_GET['deleted'] ) : null;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$is_passive = is_legacy_plugin_active();

		if ( $entry_id > 0 ) {
			$entry      = Plugin::instance()->get_activity_log()->get_entry( $entry_id );
			$page_url   = self::get_page_url();
			$delete_url = self::get_delete_url( $entry_id );

			require SPAMSHIELD_WP_PATH . 'views/activity-entry.php';
		} else {
			// WP_List_Table is admin-only and not loaded for every admin request.
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
			require_once SPAMSHIELD_WP_PATH . 'includes/class-activity-table.php';

			$activity_table = new Activity_Table();
			$activity_table->prepare_items();
			$retention_days = get_activity_retention_days();
			$settings_url   = Settings::get_page_url( SETTINGS_TAB_ADVANCED );

			require SPAMSHIELD_WP_PATH . 'views/activity-page.php';
		}
	}

	/**
	 * Get the Activity page's URL.
	 *
	 * @param array<string,string> $query_args Extra query arguments, e.g. a view.
	 * @return string The URL.
	 */
	public static function get_page_url( array $query_args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => ACTIVITY_PAGE_SLUG ), $query_args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Get one entry's URL.
	 *
	 * @param int $entry_id The entry id.
	 * @return string The URL.
	 */
	public static function get_entry_url( int $entry_id ): string {
		return self::get_page_url( array( 'entry' => (string) $entry_id ) );
	}

	/**
	 * Get the nonced URL that deletes one entry.
	 *
	 * @param int $entry_id The entry id.
	 * @return string The URL.
	 */
	public static function get_delete_url( int $entry_id ): string {
		return wp_nonce_url(
			self::get_page_url(
				array(
					'action' => 'delete',
					'entry'  => (string) $entry_id,
				)
			),
			ACTION_DELETE_ACTIVITY . '_' . $entry_id
		);
	}

	/**
	 * Get a view's label: Blocked, Uncertain, Allowed, Flood.
	 *
	 * @param string $view An Activity_Log::VIEW_* value.
	 * @return string The label.
	 */
	public static function get_view_label( string $view ): string {
		$view_labels = array(
			Activity_Log::VIEW_ALL       => _x( 'All', 'activity filter', 'spamshield-wp' ),
			Activity_Log::VIEW_BLOCKED   => _x( 'Blocked', 'activity status; refused as spam', 'spamshield-wp' ),
			Activity_Log::VIEW_UNCERTAIN => _x( 'Uncertain', 'activity status; delivered but flagged as possible spam', 'spamshield-wp' ),
			Activity_Log::VIEW_ALLOWED   => _x( 'Allowed', 'activity status; delivered', 'spamshield-wp' ),
			Activity_Log::VIEW_FLOOD     => _x( 'Flood', 'activity status; refused for sending too often', 'spamshield-wp' ),
		);

		return $view_labels[ $view ] ?? $view;
	}

	/**
	 * Get the status pill for an entry: its view's label, or Not checked for an unchecked delivery.
	 *
	 * @param array<string,mixed> $entry An entry.
	 * @return array{label:string,class:string} The label and the pill's modifier class.
	 */
	public static function get_status_pill( array $entry ): array {
		$entry_view = (string) ( $entry['view'] ?? Activity_Log::get_entry_view( $entry ) );
		$status     = array(
			'label' => self::get_view_label( $entry_view ),
			'class' => 'is-' . $entry_view,
		);

		if ( Activity_Log::VIEW_ALLOWED === $entry_view && VERDICT_NONE === ( $entry['verdict'] ?? '' ) ) {
			$status = array(
				'label' => _x( 'Not checked', 'activity status; delivered without a spam check', 'spamshield-wp' ),
				'class' => 'is-unchecked',
			);
		}

		return $status;
	}

	/**
	 * Get a module's label from the registry, or its id when it is no longer registered.
	 *
	 * @param string $module_id The module id; empty for the public function.
	 * @return string The label.
	 */
	public static function get_module_label( string $module_id ): string {
		$module = '' !== $module_id ? Plugin::instance()->get_module_registry()->get_module( $module_id ) : null;
		$label  = $module_id;

		if ( $module instanceof Module ) {
			$label = $module->get_label();
		} elseif ( '' === $module_id ) {
			$label = _x( 'Custom code', 'activity source; checked by the site\'s own code', 'spamshield-wp' );
		} else {
			// A module that is no longer registered keeps its id.
		}

		return $label;
	}

	/**
	 * Get an API kind's label.
	 *
	 * @param string $object_type The API kind.
	 * @return string The label, or the kind itself.
	 */
	public static function get_kind_label( string $object_type ): string {
		$kind_labels = array(
			API_KIND_CONTACT_MESSAGE => _x( 'Contact message', 'kind of submission', 'spamshield-wp' ),
			API_KIND_COMMENT         => _x( 'Comment', 'kind of submission; a blog comment', 'spamshield-wp' ),
			API_KIND_FORUM_POST      => _x( 'Forum post', 'kind of submission', 'spamshield-wp' ),
		);

		return $kind_labels[ $object_type ] ?? $object_type;
	}

	/**
	 * Format an entry's time in the site's time zone.
	 *
	 * @param string $created_gmt The stored UTC time.
	 * @return array{date:string,ago:string} The date and time, and how long ago.
	 */
	public static function format_entry_time( string $created_gmt ): array {
		$timestamp = (int) strtotime( $created_gmt . ' UTC' );

		return array(
			'date' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp ),
			/* translators: %s is a length of time, e.g. 5 mins */
			'ago'  => sprintf( __( '%s ago', 'spamshield-wp' ), human_time_diff( $timestamp ) ),
		);
	}

	/**
	 * Get the start of a message, on one line.
	 *
	 * @param string $body The message.
	 * @return string The excerpt.
	 */
	public static function get_excerpt( string $body ): string {
		$single_line = trim( (string) preg_replace( '/\s+/u', ' ', $body ) );

		return mb_strlen( $single_line ) > ACTIVITY_EXCERPT_CHARS ? mb_substr( $single_line, 0, ACTIVITY_EXCERPT_CHARS - 1 ) . '…' : $single_line;
	}
}
