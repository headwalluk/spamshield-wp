<?php
/**
 * Activity Page Template
 *
 * @package SpamShield_WP
 * @since 0.6.0
 *
 * Variables available in this template:
 * @var SpamShield_WP\Activity_Table $activity_table The prepared table.
 * @var int|null                     $deleted_count  How many entries the last delete removed, or null.
 * @var bool                         $is_passive     Whether the older Spam Shield plugin is active.
 * @var int                          $retention_days How many days entries are kept.
 * @var string                       $settings_url   The Advanced settings tab's URL.
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

echo '<div class="wrap spamshield-activity">';
printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html( get_admin_page_title() ) );
echo '<hr class="wp-header-end">';

if ( $is_passive ) {
	printf(
		'<div class="notice notice-warning inline"><p>%s</p></div>',
		/* translators: 1: the plugin name, SpamShield, 2: the older plugin's name, Spam Shield */
		esc_html( sprintf( __( 'The older %2$s plugin is still active, so %1$s is paused and records nothing new.', 'spamshield-wp' ), SpamShield_WP\PLUGIN_NAME, SpamShield_WP\LEGACY_PLUGIN_NAME ) )
	);
}

if ( null !== $deleted_count ) {
	printf(
		'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
		/* translators: %d is a number of activity entries */
		esc_html( sprintf( _n( '%d entry deleted.', '%d entries deleted.', $deleted_count, 'spamshield-wp' ), $deleted_count ) )
	);
}

printf(
	'<p>%s <a href="%s">%s</a></p>',
	esc_html(
		sprintf(
			/* translators: 1: a number of days, 2: the plugin name, SpamShield */
			_n( 'This list shows what %2$s has checked, and what was sent. Entries are kept for %1$d day.', 'This list shows what %2$s has checked, and what was sent. Entries are kept for %1$d days.', $retention_days, 'spamshield-wp' ),
			$retention_days,
			SpamShield_WP\PLUGIN_NAME
		)
	),
	esc_url( $settings_url ),
	esc_html__( 'Change how long', 'spamshield-wp' )
);

$activity_table->views();

echo '<form method="get">';
printf( '<input type="hidden" name="page" value="%s">', esc_attr( SpamShield_WP\ACTIVITY_PAGE_SLUG ) );

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Carries the current view into the form; changes nothing.
if ( isset( $_GET['view'] ) ) {
	printf( '<input type="hidden" name="view" value="%s">', esc_attr( sanitize_key( wp_unslash( $_GET['view'] ) ) ) );
}
// phpcs:enable WordPress.Security.NonceVerification.Recommended

$activity_table->search_box( _x( 'Search activity', 'verb; button that searches the activity log', 'spamshield-wp' ), 'spamshield-activity' );
$activity_table->display();
echo '</form>';
echo '</div>';
