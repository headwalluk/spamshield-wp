<?php
/**
 * Dashboard Widget
 *
 * @package SpamShield_WP
 * @since 0.6.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * The Dashboard summary: a week's totals as tiles, two weeks as a stacked bar chart, and the latest entries.
 *
 * Shown when the setting and the spamshield_dashboard_widget_enabled filter allow it, to users
 * who can see the settings. The chart is inline SVG, built here and printed by the template.
 *
 * @since 0.6.0
 */
class Dashboard_Widget {

	private const CHART_WIDTH        = 420;
	private const CHART_PLOT_HEIGHT  = 96;
	private const CHART_TOP_PADDING  = 4;
	private const CHART_LABEL_HEIGHT = 18;
	private const CHART_BAR_WIDTH    = 18;
	private const CHART_SEGMENT_GAP  = 2;
	private const CHART_CORNER       = 4;
	private const CHART_MIN_SEGMENT  = 2;

	/**
	 * The series stacked from the baseline up.
	 */
	private const CHART_SERIES = array( Activity_Log::VIEW_BLOCKED, Activity_Log::VIEW_UNCERTAIN, Activity_Log::VIEW_ALLOWED );

	/**
	 * Add the hook.
	 */
	public function run(): void {
		add_action( 'wp_dashboard_setup', array( $this, 'add_widget' ) );
	}

	/**
	 * Add the widget when it is enabled and the user can see the settings.
	 */
	public function add_widget(): void {
		if ( current_user_can( SETTINGS_CAPABILITY ) && is_dashboard_widget_enabled() ) {
			wp_add_dashboard_widget( DASHBOARD_WIDGET_ID, PLUGIN_NAME, array( $this, 'render' ) );
		}
	}

	/**
	 * Render the widget.
	 */
	public function render(): void {
		$activity_log = Plugin::instance()->get_activity_log();
		$daily_counts = $activity_log->get_daily_counts( DASHBOARD_DAYS );
		$tile_totals  = array_fill_keys( array_merge( self::CHART_SERIES, array( Activity_Log::VIEW_FLOOD ) ), 0 );

		foreach ( array_slice( $daily_counts, -DASHBOARD_TILE_DAYS, null, true ) as $day_counts ) {
			foreach ( $day_counts as $view => $view_count ) {
				$tile_totals[ $view ] += $view_count;
			}
		}

		$chart          = self::build_chart( $daily_counts );
		$recent_entries = $activity_log->find( array( 'view' => Activity_Log::VIEW_ALL ), DASHBOARD_RECENT, 1 )['entries'];
		$activity_url   = Activity_Page::get_page_url();
		$settings_url   = Settings::get_page_url();
		$is_passive     = is_legacy_plugin_active();
		$health_problem = ! $is_passive && Api_Health::is_failing() ? Api_Health::get_failure_explanation() : '';

		require SPAMSHIELD_WP_PATH . 'views/dashboard-widget.php';
	}

	/**
	 * Build the stacked bar chart's geometry: one bar per day, segments in CHART_SERIES order.
	 *
	 * @param array<string,array<string,int>> $daily_counts Counts keyed by Y-m-d, then view.
	 * @return array<string,mixed> width, height, baseline_y, peak, bars (x, segments, tooltip, label), axis labels.
	 */
	private static function build_chart( array $daily_counts ): array {
		$day_count   = max( 1, count( $daily_counts ) );
		$slot_width  = self::CHART_WIDTH / $day_count;
		$baseline_y  = self::CHART_TOP_PADDING + self::CHART_PLOT_HEIGHT;
		$daily_peaks = array_map( fn( $day_counts ) => array_sum( array_intersect_key( $day_counts, array_flip( self::CHART_SERIES ) ) ), $daily_counts );
		$peak        = max( array_merge( array( 1 ), $daily_peaks ) );
		$bars        = array();
		$day_index   = 0;

		foreach ( $daily_counts as $day_key => $day_counts ) {
			$bar_x        = $day_index * $slot_width + ( $slot_width - self::CHART_BAR_WIDTH ) / 2;
			$segment_top  = (float) $baseline_y;
			$segments     = array();
			$day_label    = wp_date( 'D j M', self::get_midday( (string) $day_key ) );
			$tooltip_bits = array();
			$series_shown = array_values( array_filter( self::CHART_SERIES, fn( $view ) => ( $day_counts[ $view ] ?? 0 ) > 0 ) );

			foreach ( self::CHART_SERIES as $view ) {
				$view_count     = (int) ( $day_counts[ $view ] ?? 0 );
				$tooltip_bits[] = sprintf( '%s %s', number_format_i18n( $view_count ), Activity_Page::get_view_label( $view ) );

				if ( $view_count > 0 ) {
					$segment_height = max( self::CHART_MIN_SEGMENT, $view_count / $peak * self::CHART_PLOT_HEIGHT );
					$is_top         = end( $series_shown ) === $view;
					$segments[]     = array(
						'view' => $view,
						'path' => self::build_bar_path( $bar_x, $segment_top - $segment_height, self::CHART_BAR_WIDTH, $segment_height, $is_top ),
					);
					$segment_top   -= $segment_height + self::CHART_SEGMENT_GAP;
				}
			}

			$bars[] = array(
				'x'        => $bar_x,
				'slot_x'   => $day_index * $slot_width,
				'segments' => $segments,
				'tooltip'  => $day_label . ': ' . implode( ', ', $tooltip_bits ),
			);

			++$day_index;
		}

		$day_keys = array_keys( $daily_counts );

		return array(
			'width'       => self::CHART_WIDTH,
			'height'      => $baseline_y + self::CHART_LABEL_HEIGHT,
			'baseline_y'  => $baseline_y,
			'slot_width'  => $slot_width,
			'peak'        => $peak,
			'is_empty'    => 0 === array_sum( $daily_peaks ),
			'bars'        => $bars,
			'first_label' => empty( $day_keys ) ? '' : wp_date( 'j M', self::get_midday( (string) reset( $day_keys ) ) ),
			'last_label'  => _x( 'Today', 'chart axis label', 'spamshield-wp' ),
		);
	}

	/**
	 * Get midday on a day in the site's time zone, for formatting the day.
	 *
	 * @param string $day_key A Y-m-d date.
	 * @return int The timestamp.
	 */
	private static function get_midday( string $day_key ): int {
		return ( new \DateTimeImmutable( $day_key . ' 12:00:00', wp_timezone() ) )->getTimestamp();
	}

	/**
	 * Build an SVG path for a bar segment, with rounded top corners when it is the top one.
	 *
	 * @param float $left_x   Left edge.
	 * @param float $top_y    Top edge.
	 * @param float $width    Width.
	 * @param float $height   Height.
	 * @param bool  $is_top   Whether to round the top corners.
	 * @return string The path data.
	 */
	private static function build_bar_path( float $left_x, float $top_y, float $width, float $height, bool $is_top ): string {
		$corner   = $is_top ? min( self::CHART_CORNER, $height, $width / 2 ) : 0;
		$right_x  = $left_x + $width;
		$bottom_y = $top_y + $height;

		return sprintf(
			'M%1$.1f %2$.1fV%3$.1fQ%1$.1f %4$.1f %5$.1f %4$.1fH%6$.1fQ%7$.1f %4$.1f %7$.1f %3$.1fV%2$.1fZ',
			$left_x,
			$bottom_y,
			$top_y + $corner,
			$top_y,
			$left_x + $corner,
			$right_x - $corner,
			$right_x
		);
	}
}
