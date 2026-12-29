<?php
/**
 * Activity Table
 *
 * Required by Activity_Page::render_page() after WordPress's WP_List_Table.
 *
 * @package SpamShield_WP
 * @since 0.6.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * The Activity screen's table: views by outcome, filters by source, kind and period, search, bulk delete.
 *
 * Every control is a GET parameter, so a filtered view can be bookmarked.
 *
 * @since 0.6.0
 */
class Activity_Table extends \WP_List_Table {

	private const PERIODS = array( 'today', '7d', '30d' );

	/**
	 * The filters read from the request: view, module_id, object_type, period, search.
	 *
	 * @var array<string,mixed>
	 */
	private array $filters;

	/**
	 * Build the table and read its filters.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'entry',
				'plural'   => 'entries',
				'ajax'     => false,
			)
		);

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Filters what is shown; changes nothing.
		$requested_view   = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$requested_period = isset( $_GET['period'] ) ? sanitize_key( wp_unslash( $_GET['period'] ) ) : '';

		$this->filters = array(
			'view'        => in_array( $requested_view, Activity_Log::VIEWS, true ) ? $requested_view : Activity_Log::VIEW_ALL,
			'module_id'   => isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : '',
			'object_type' => isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : '',
			'period'      => in_array( $requested_period, self::PERIODS, true ) ? $requested_period : '',
			'search'      => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$this->filters['since'] = $this->get_period_start( $this->filters['period'] );
	}

	/**
	 * Get the columns.
	 *
	 * @return array<string,string> Labels keyed by column.
	 */
	public function get_columns(): array {
		return array(
			'cb'      => '<input type="checkbox">',
			'created' => _x( 'When', 'activity column; date and time of the check', 'spamshield-wp' ),
			'status'  => _x( 'Result', 'activity column; blocked, allowed and so on', 'spamshield-wp' ),
			'sender'  => _x( 'From', 'activity column; who sent it', 'spamshield-wp' ),
			'message' => _x( 'Message', 'activity column', 'spamshield-wp' ),
			'source'  => _x( 'Source', 'activity column; which form or plugin', 'spamshield-wp' ),
		);
	}

	/**
	 * Get the sortable columns.
	 *
	 * @return array<string,array{0:string,1:bool}> Columns, with their sort key and whether descending is first.
	 */
	protected function get_sortable_columns(): array {
		return array(
			'created' => array( 'created_gmt', true ),
		);
	}

	/**
	 * Load the page of entries.
	 */
	public function prepare_items(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Sorts what is shown; changes nothing.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created_gmt';
		$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$per_page    = $this->get_items_per_page( ACTIVITY_PER_PAGE_OPTION, ACTIVITY_DEFAULT_PER_PAGE );
		$found_items = Plugin::instance()->get_activity_log()->find( $this->filters, $per_page, $this->get_pagenum(), $orderby, $order );

		$this->items           = $found_items['entries'];
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'message' );

		$this->set_pagination_args(
			array(
				'total_items' => $found_items['total'],
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Get the view links, with their counts under the other filters.
	 *
	 * @return array<string,string> Links keyed by view.
	 */
	protected function get_views(): array {
		$view_counts = Plugin::instance()->get_activity_log()->count_views( array_merge( $this->filters, array( 'view' => '' ) ) );
		$view_links  = array();

		foreach ( Activity_Log::VIEWS as $view ) {
			$view_url = remove_query_arg( array( 'paged', 'deleted' ), add_query_arg( 'view', Activity_Log::VIEW_ALL === $view ? false : $view ) );

			$view_links[ $view ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url( $view_url ),
				$view === $this->filters['view'] ? ' class="current" aria-current="page"' : '',
				esc_html( get_activity_view_label( $view ) ),
				esc_html( number_format_i18n( $view_counts[ $view ] ?? 0 ) )
			);
		}

		return $view_links;
	}

	/**
	 * Get the bulk actions.
	 *
	 * @return array<string,string> Labels keyed by action.
	 */
	protected function get_bulk_actions(): array {
		return array(
			'delete' => _x( 'Delete', 'verb; bulk action', 'spamshield-wp' ),
		);
	}

	/**
	 * Render the source, kind and period filters above the table.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' === $which ) {
			$activity_log = Plugin::instance()->get_activity_log();
			$source_names = array();
			$kind_names   = array();

			foreach ( $activity_log->get_distinct_values( 'module_id' ) as $module_id ) {
				$source_names[ $module_id ] = get_activity_module_label( $module_id );
			}

			foreach ( $activity_log->get_distinct_values( 'object_type' ) as $object_type ) {
				$kind_names[ $object_type ] = get_activity_kind_label( $object_type );
			}

			$period_names = array(
				'today' => _x( 'Today', 'activity period', 'spamshield-wp' ),
				'7d'    => _x( 'Last 7 days', 'activity period', 'spamshield-wp' ),
				'30d'   => _x( 'Last 30 days', 'activity period', 'spamshield-wp' ),
			);

			echo '<div class="alignleft actions">';
			$this->render_filter( 'source', __( 'All sources', 'spamshield-wp' ), $source_names, (string) $this->filters['module_id'] );
			$this->render_filter( 'kind', _x( 'All kinds', 'filter choice; every kind of submission', 'spamshield-wp' ), $kind_names, (string) $this->filters['object_type'] );
			$this->render_filter( 'period', _x( 'Any time', 'filter choice; from any date', 'spamshield-wp' ), $period_names, (string) $this->filters['period'] );
			submit_button( _x( 'Filter', 'verb; button label', 'spamshield-wp' ), '', 'filter_action', false );
			echo '</div>';
		}
	}

	/**
	 * Say there is nothing to show.
	 */
	public function no_items(): void {
		esc_html_e( 'No checked submissions match.', 'spamshield-wp' );
	}

	/**
	 * Render the checkbox column.
	 *
	 * @param mixed $item The entry.
	 * @return string The cell.
	 */
	protected function column_cb( $item ): string {
		return sprintf( '<input type="checkbox" name="entries[]" value="%d">', (int) $item['id'] );
	}

	/**
	 * Render the When column: how long ago, with the date and time beneath.
	 *
	 * @param array<string,mixed> $item The entry.
	 * @return string The cell.
	 */
	protected function column_created( array $item ): string {
		$entry_time = format_activity_time( (string) $item['created_gmt'] );

		return sprintf( '<a href="%s">%s</a><br><span class="description">%s</span>', esc_url( get_activity_entry_url( (int) $item['id'] ) ), esc_html( $entry_time['ago'] ), esc_html( $entry_time['date'] ) );
	}

	/**
	 * Render the Result column: the status pill and the first reason.
	 *
	 * @param array<string,mixed> $item The entry.
	 * @return string The cell.
	 */
	protected function column_status( array $item ): string {
		$status_pill     = get_activity_status_pill( $item );
		$reason_messages = is_array( $item['details']['reasonMessages'] ?? null ) ? $item['details']['reasonMessages'] : array();

		return sprintf(
			'<span class="spamshield-pill %s">%s</span>%s',
			esc_attr( $status_pill['class'] ),
			esc_html( $status_pill['label'] ),
			empty( $reason_messages ) ? '' : sprintf( '<br><span class="description">%s</span>', esc_html( (string) reset( $reason_messages ) ) )
		);
	}

	/**
	 * Render the From column: name, email, and the address with its country.
	 *
	 * @param array<string,mixed> $item The entry.
	 * @return string The cell.
	 */
	protected function column_sender( array $item ): string {
		$sender_lines = array();

		if ( '' !== $item['author_name'] ) {
			$sender_lines[] = sprintf( '<strong>%s</strong>', esc_html( $item['author_name'] ) );
		}

		if ( '' !== $item['author_email'] ) {
			$sender_lines[] = esc_html( $item['author_email'] );
		}

		if ( '' !== $item['ip'] ) {
			$sender_lines[] = sprintf(
				'<span class="description">%s%s</span>',
				esc_html( $item['ip'] ),
				'' !== $item['country'] ? esc_html( ' · ' . get_country_name( $item['country'] ) ) : ''
			);
		}

		return implode( '<br>', $sender_lines );
	}

	/**
	 * Render the Message column: subject and excerpt, with the row actions.
	 *
	 * @param array<string,mixed> $item The entry.
	 * @return string The cell.
	 */
	protected function column_message( array $item ): string {
		$entry_url = get_activity_entry_url( (int) $item['id'] );
		$excerpt   = get_activity_excerpt( (string) $item['body'] );

		return sprintf(
			'%s%s%s',
			'' !== $item['subject'] ? sprintf( '<a class="row-title" href="%s">%s</a><br>', esc_url( $entry_url ), esc_html( $item['subject'] ) ) : '',
			'' !== $excerpt ? esc_html( $excerpt ) : sprintf( '<em>%s</em>', esc_html__( '(no message)', 'spamshield-wp' ) ),
			$this->row_actions(
				array(
					'view'   => sprintf( '<a href="%s">%s</a>', esc_url( $entry_url ), esc_html_x( 'View', 'verb; row action', 'spamshield-wp' ) ),
					'delete' => sprintf( '<a class="submitdelete" href="%s">%s</a>', esc_url( get_activity_delete_url( (int) $item['id'] ) ), esc_html_x( 'Delete', 'verb; row action', 'spamshield-wp' ) ),
				)
			)
		);
	}

	/**
	 * Render the Source column: the module and the kind of submission.
	 *
	 * @param array<string,mixed> $item The entry.
	 * @return string The cell.
	 */
	protected function column_source( array $item ): string {
		return sprintf(
			'%s<br><span class="description">%s</span>',
			esc_html( get_activity_module_label( (string) $item['module_id'] ) ),
			esc_html( get_activity_kind_label( (string) $item['object_type'] ) )
		);
	}

	/**
	 * Render one filter dropdown.
	 *
	 * @param string               $field_name     The GET parameter.
	 * @param string               $all_label      The label for no filter.
	 * @param array<string,string> $choice_labels  Labels keyed by value.
	 * @param string               $selected_value The current value.
	 */
	private function render_filter( string $field_name, string $all_label, array $choice_labels, string $selected_value ): void {
		printf( '<label class="screen-reader-text" for="spamshield-filter-%1$s">%2$s</label><select name="%1$s" id="spamshield-filter-%1$s">', esc_attr( $field_name ), esc_html( $all_label ) );
		printf( '<option value="">%s</option>', esc_html( $all_label ) );

		foreach ( $choice_labels as $choice_value => $choice_label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( (string) $choice_value ), selected( $selected_value, (string) $choice_value, false ), esc_html( $choice_label ) );
		}

		echo '</select>';
	}

	/**
	 * Get when a period starts.
	 *
	 * @param string $period today, 7d, 30d, or empty for any time.
	 * @return int A timestamp, or 0 for any time.
	 */
	private function get_period_start( string $period ): int {
		$period_start = 0;

		if ( 'today' === $period ) {
			$period_start = ( new \DateTimeImmutable( 'today', wp_timezone() ) )->getTimestamp();
		} elseif ( '7d' === $period ) {
			$period_start = time() - 7 * DAY_IN_SECONDS;
		} elseif ( '30d' === $period ) {
			$period_start = time() - 30 * DAY_IN_SECONDS;
		} else {
			// Any time.
		}

		return $period_start;
	}
}
