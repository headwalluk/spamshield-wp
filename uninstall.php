<?php
/**
 * Uninstall
 *
 * Deletes the plugin's options, transients, comment meta and activity table, only when the
 * delete-data setting is on. On multisite, every site is visited and decides by its own
 * setting. Runs without the plugin loaded.
 *
 * @package SpamShield_WP
 * @since 0.3.0
 */

namespace SpamShield_WP;

defined( 'WP_UNINSTALL_PLUGIN' ) || die();

require_once __DIR__ . '/constants.php';
require_once __DIR__ . '/includes/class-github-updater.php';

/**
 * Delete the current site's SpamShield data, when its own delete-data setting is on.
 *
 * @since 0.10.0
 * @return bool True when the data was deleted.
 */
function uninstall_site(): bool {
	if ( ! (bool) filter_var( get_option( OPTION_DELETE_DATA_ON_UNINSTALL, DEFAULT_DELETE_DATA_ON_UNINSTALL ), FILTER_VALIDATE_BOOLEAN ) ) {
		return false;
	}

	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deleting by prefix has no API.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( OPTION_PREFIX ) . '%',
			$wpdb->esc_like( '_transient_' . TRANSIENT_PREFIX ) . '%',
			$wpdb->esc_like( '_transient_timeout_' . TRANSIENT_PREFIX ) . '%'
		)
	);

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Dropping the plugin's own table; the name is built from constants.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}" . ACTIVITY_TABLE_SUFFIX );

	foreach ( COMMENT_META_KEYS as $spamshield_meta_key ) {
		delete_metadata( 'comment', 0, $spamshield_meta_key, '', true );
	}

	delete_metadata( 'post', 0, META_NINJA_FORMS_CHECK, '', true );

	// Order meta: in the posts tables, and in WooCommerce's order tables when they exist.
	delete_metadata( 'post', 0, META_ORDER_IP, '', true );
	$orders_meta_table = $wpdb->prefix . 'wc_orders_meta';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking for WooCommerce's table; no API while the plugin is uninstalled.
	if ( $orders_meta_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $orders_meta_table ) ) ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce's order meta, deleted by our key; WooCommerce may not be loaded.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $orders_meta_table, META_ORDER_IP ) );
	}

	$entry_meta_table = $wpdb->prefix . 'gf_entry_meta';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking for Gravity Forms' table; no API while the plugin is uninstalled.
	if ( $entry_meta_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $entry_meta_table ) ) ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Gravity Forms' entry meta, deleted by our key; Gravity Forms may not be loaded.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $entry_meta_table, META_GRAVITY_FORMS_VERDICT ) );
	}

	wp_clear_scheduled_hook( ACTIVITY_PRUNE_HOOK );
	Github_Updater::delete_cache( basename( __DIR__ ) );

	return true;
}

$spamshield_has_deleted = false;

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $spamshield_site_id ) {
		switch_to_blog( (int) $spamshield_site_id );
		$spamshield_has_deleted = uninstall_site() || $spamshield_has_deleted;
		restore_current_blog();
	}
} else {
	$spamshield_has_deleted = uninstall_site();
}

// Once, not per site: on multisite the object cache is shared by the whole network.
if ( $spamshield_has_deleted ) {
	wp_cache_flush();
}
