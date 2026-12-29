<?php
/**
 * Dashboard Widget Template
 *
 * @package SpamShield_WP
 * @since 0.6.0
 *
 * Variables available in this template:
 * @var array<string,int>        $tile_totals    The last week's counts, keyed by view.
 * @var array<string,mixed>      $chart          The chart geometry from Dashboard_Widget::build_chart().
 * @var array<int,array>         $recent_entries The latest entries, flood left out.
 * @var string                   $activity_url   The Activity page's URL.
 * @var string                   $settings_url   The settings page's URL.
 * @var bool                     $is_passive     Whether the older Spam Shield plugin is active.
 * @var string                   $health_problem Why the API can't be reached; empty when it can.
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

if ( $is_passive ) {
	/* translators: %s is the older plugin's name, Spam Shield */
	printf( '<p class="spamshield-widget-notice is-warning">%s</p>', esc_html( sprintf( __( 'Paused: the older %s plugin is still active.', 'spamshield-wp' ), SpamShield_WP\LEGACY_PLUGIN_NAME ) ) );
} elseif ( '' !== $health_problem ) {
	printf( '<p class="spamshield-widget-notice is-error"><strong>%s</strong> %s</p>', esc_html_x( 'Not checking:', 'status; the plugin is not scanning for spam at the moment, followed by the reason', 'spamshield-wp' ), esc_html( $health_problem ) );
} else {
	// Working normally.
}

$spamshield_tiles = array(
	SpamShield_WP\Activity_Log::VIEW_BLOCKED   => __( 'blocked as spam', 'spamshield-wp' ),
	SpamShield_WP\Activity_Log::VIEW_UNCERTAIN => __( 'delivered, marked uncertain', 'spamshield-wp' ),
	SpamShield_WP\Activity_Log::VIEW_ALLOWED   => __( 'delivered', 'spamshield-wp' ),
);

printf( '<p class="spamshield-widget-period">%s</p>', esc_html__( 'Last 7 days', 'spamshield-wp' ) );
echo '<ul class="spamshield-tiles">';

foreach ( $spamshield_tiles as $spamshield_view => $spamshield_tile_caption ) {
	printf(
		'<li class="spamshield-tile is-%1$s"><a href="%2$s"><strong>%3$s</strong><span>%4$s</span></a></li>',
		esc_attr( $spamshield_view ),
		esc_url( add_query_arg( 'view', $spamshield_view, $activity_url ) ),
		esc_html( number_format_i18n( $tile_totals[ $spamshield_view ] ) ),
		esc_html( $spamshield_tile_caption )
	);
}

echo '</ul>';

if ( $tile_totals[ SpamShield_WP\Activity_Log::VIEW_FLOOD ] > 0 ) {
	printf(
		'<p class="spamshield-widget-flood"><a href="%s">%s</a></p>',
		esc_url( add_query_arg( 'view', SpamShield_WP\Activity_Log::VIEW_FLOOD, $activity_url ) ),
		esc_html(
			sprintf(
				/* translators: %s is a number of submissions */
				_n( 'Also refused %s repeat submission without using any API calls.', 'Also refused %s repeat submissions without using any API calls.', $tile_totals[ SpamShield_WP\Activity_Log::VIEW_FLOOD ], 'spamshield-wp' ),
				number_format_i18n( $tile_totals[ SpamShield_WP\Activity_Log::VIEW_FLOOD ] )
			)
		)
	);
}

echo '<div class="spamshield-chart">';
echo '<ul class="spamshield-legend">';

foreach ( array( SpamShield_WP\Activity_Log::VIEW_BLOCKED, SpamShield_WP\Activity_Log::VIEW_UNCERTAIN, SpamShield_WP\Activity_Log::VIEW_ALLOWED ) as $spamshield_view ) {
	printf( '<li class="is-%s">%s</li>', esc_attr( $spamshield_view ), esc_html( SpamShield_WP\get_activity_view_label( $spamshield_view ) ) );
}

printf(
	'<li class="spamshield-legend-title">%s</li>',
	/* translators: %s is the busiest day's number of checks */
	esc_html( sprintf( __( 'Last 14 days. Most checks in one day: %s', 'spamshield-wp' ), number_format_i18n( (int) $chart['peak'] ) ) )
);
echo '</ul>';

printf(
	'<svg viewBox="0 0 %1$d %2$d" role="img" aria-label="%3$s">',
	(int) $chart['width'],
	(int) $chart['height'],
	esc_attr__( 'Checks per day for the last 14 days, by result', 'spamshield-wp' )
);

foreach ( $chart['bars'] as $spamshield_bar ) {
	printf( '<g class="spamshield-bar"><title>%s</title>', esc_html( $spamshield_bar['tooltip'] ) );
	printf( '<rect class="spamshield-hit" x="%.1f" y="0" width="%.1f" height="%d"></rect>', (float) $spamshield_bar['slot_x'], (float) $chart['slot_width'], (int) $chart['baseline_y'] );

	foreach ( $spamshield_bar['segments'] as $spamshield_segment ) {
		printf( '<path class="is-%s" d="%s"></path>', esc_attr( $spamshield_segment['view'] ), esc_attr( $spamshield_segment['path'] ) );
	}

	echo '</g>';
}

printf( '<line class="spamshield-baseline" x1="0" x2="%1$d" y1="%2$d" y2="%2$d"></line>', (int) $chart['width'], (int) $chart['baseline_y'] );
printf( '<text class="spamshield-axis" x="0" y="%d">%s</text>', (int) $chart['height'] - 4, esc_html( $chart['first_label'] ) );
printf( '<text class="spamshield-axis" x="%d" y="%d" text-anchor="end">%s</text>', (int) $chart['width'], (int) $chart['height'] - 4, esc_html( $chart['last_label'] ) );
echo '</svg>';

if ( $chart['is_empty'] ) {
	printf( '<p class="spamshield-chart-empty">%s</p>', esc_html__( 'No submissions were checked in the last 14 days.', 'spamshield-wp' ) );
}

echo '</div>';

if ( ! empty( $recent_entries ) ) {
	printf( '<h3 class="spamshield-widget-heading">%s</h3>', esc_html_x( 'Latest', 'heading; the most recent spam checks', 'spamshield-wp' ) );
	echo '<ul class="spamshield-recent">';

	foreach ( $recent_entries as $spamshield_entry ) {
		$spamshield_pill   = SpamShield_WP\get_activity_status_pill( $spamshield_entry );
		$spamshield_time   = SpamShield_WP\format_activity_time( (string) $spamshield_entry['created_gmt'] );
		$spamshield_sender = '' !== $spamshield_entry['author_name'] ? $spamshield_entry['author_name'] : ( '' !== $spamshield_entry['author_email'] ? $spamshield_entry['author_email'] : $spamshield_entry['ip'] );
		$spamshield_title  = '' !== $spamshield_entry['subject'] ? $spamshield_entry['subject'] : SpamShield_WP\get_activity_excerpt( (string) $spamshield_entry['body'] );
		$spamshield_why    = is_array( $spamshield_entry['details']['reasonMessages'] ?? null ) ? (string) reset( $spamshield_entry['details']['reasonMessages'] ) : '';

		printf(
			'<li><span class="spamshield-pill %1$s" title="%7$s">%2$s</span> <a href="%3$s">%4$s</a><span class="spamshield-recent-meta">%5$s · %6$s</span></li>',
			esc_attr( $spamshield_pill['class'] ),
			esc_html( $spamshield_pill['label'] ),
			esc_url( SpamShield_WP\get_activity_entry_url( (int) $spamshield_entry['id'] ) ),
			esc_html( '' !== $spamshield_title ? $spamshield_title : __( '(no message)', 'spamshield-wp' ) ),
			esc_html( (string) $spamshield_sender ),
			esc_html( $spamshield_time['ago'] ),
			esc_attr( $spamshield_why )
		);
	}

	echo '</ul>';
}

printf(
	'<p class="spamshield-widget-links"><a href="%s">%s &rarr;</a> <a href="%s">%s</a></p>',
	esc_url( $activity_url ),
	esc_html__( 'View all activity', 'spamshield-wp' ),
	esc_url( $settings_url ),
	esc_html_x( 'Settings', 'link to the settings page', 'spamshield-wp' )
);
