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
	public function enqueue_styles( mixed $hook_suffix ): void {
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

			wp_safe_redirect( add_query_arg( 'deleted', $deleted_count, get_activity_page_url() ) );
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
			$page_url   = get_activity_page_url();
			$delete_url = get_activity_delete_url( $entry_id );

			require SPAMSHIELD_WP_PATH . 'views/activity-entry.php';
		} else {
			// WP_List_Table is admin-only and not loaded for every admin request.
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
			require_once SPAMSHIELD_WP_PATH . 'includes/class-activity-table.php';

			$activity_table = new Activity_Table();
			$activity_table->prepare_items();
			$retention_days = get_activity_retention_days();
			$settings_url   = get_settings_page_url( SETTINGS_TAB_ADVANCED );

			require SPAMSHIELD_WP_PATH . 'views/activity-page.php';
		}
	}
}
