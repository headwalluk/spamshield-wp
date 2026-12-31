<?php
/**
 * Activity Log
 *
 * @package SpamShield_WP
 * @since 0.6.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- The plugin's own table (D7); nothing caches it.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only the table name and placeholder-built WHERE clauses are interpolated, so the sniffs can't count their placeholders; every value goes through prepare().

/**
 * The activity table: one row per check made while active, with the original submission.
 *
 * Views split rows into four groups that don't overlap: blocked, uncertain (a neutral
 * verdict that was delivered), allowed, and flood (refused without an API call). The
 * default view leaves flood rows out. What is stored: docs/developers/how-it-works.md.
 *
 * @since 0.6.0
 */
class Activity_Log {

	public const VIEW_ALL       = 'all';
	public const VIEW_BLOCKED   = 'blocked';
	public const VIEW_UNCERTAIN = 'uncertain';
	public const VIEW_ALLOWED   = 'allowed';
	public const VIEW_FLOOD     = 'flood';
	public const VIEWS          = array( self::VIEW_ALL, self::VIEW_BLOCKED, self::VIEW_UNCERTAIN, self::VIEW_ALLOWED, self::VIEW_FLOOD );

	private const SORTABLE_COLUMNS = array( 'created_gmt', 'verdict', 'score', 'ip' );

	/**
	 * Get the table name, with the site's prefix.
	 *
	 * @return string The table.
	 */
	public function get_table_name(): string {
		global $wpdb;

		return $wpdb->prefix . ACTIVITY_TABLE_SUFFIX;
	}

	/**
	 * Create or alter the table when the stored schema version is behind the code's.
	 */
	public function maybe_install(): void {
		global $wpdb;

		if ( (int) get_option( OPTION_DB_VERSION, 0 ) < ACTIVITY_DB_VERSION ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';

			// dbDelta() needs each column on its own line and two spaces after PRIMARY KEY.
			dbDelta(
				"CREATE TABLE {$this->get_table_name()} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_gmt datetime NOT NULL,
				module_id varchar(64) NOT NULL DEFAULT '',
				object_type varchar(32) NOT NULL DEFAULT '',
				reference varchar(128) NOT NULL DEFAULT '',
				verdict varchar(16) NOT NULL DEFAULT '',
				reason varchar(64) NOT NULL DEFAULT '',
				outcome varchar(16) NOT NULL DEFAULT '',
				score float NULL,
				ip varchar(45) NOT NULL DEFAULT '',
				country char(2) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				author_name varchar(255) NOT NULL DEFAULT '',
				author_email varchar(255) NOT NULL DEFAULT '',
				subject varchar(255) NOT NULL DEFAULT '',
				body longtext NOT NULL,
				details longtext NOT NULL,
				classification_id varchar(32) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY created_gmt (created_gmt),
				KEY outcome (outcome,created_gmt),
				KEY module_id (module_id),
				KEY ip (ip)
				) {$wpdb->get_charset_collate()};"
			);

			if ( '' === $wpdb->last_error ) {
				update_option( OPTION_DB_VERSION, ACTIVITY_DB_VERSION );
				write_log( LOG_LEVEL_INFO, sprintf( 'Activity table at schema version %d.', ACTIVITY_DB_VERSION ) );
			} else {
				write_log( LOG_LEVEL_ERROR, sprintf( 'Activity table not created: %s', $wpdb->last_error ) );
			}
		}

		if ( false === wp_next_scheduled( ACTIVITY_PRUNE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', ACTIVITY_PRUNE_HOOK );
		}
	}

	/**
	 * Record one check: the submission as sent, the verdict and the sender's profile.
	 *
	 * @param Submission           $submission   The submission.
	 * @param Verdict              $verdict      The final verdict.
	 * @param array<string,string> $client_block The client block: ip, userAgent, acceptLanguage.
	 * @return int The entry id, or 0 when it could not be written.
	 */
	public function record( Submission $submission, Verdict $verdict, array $client_block ): int {
		global $wpdb;

		// On multisite, a site may record a check before its first admin visit creates the table.
		$this->maybe_install();

		$author  = $submission->get_author();
		$content = $submission->get_content();
		$subject = $this->as_text( $content['subject'] ?? null );
		$subject = '' !== $subject ? $subject : $this->as_text( $content['title'] ?? null );
		$details = array(
			'authorUrl'      => $this->as_text( $author['url'] ?? null ),
			'fields'         => $submission->get_fields(),
			'context'        => $submission->get_context(),
			'userAgent'      => $client_block['userAgent'] ?? '',
			'acceptLanguage' => $client_block['acceptLanguage'] ?? '',
			'siteRules'      => $verdict->get_site_rules(),
			'reasonMessages' => $verdict->get_reason_messages(),
			'reasons'        => $verdict->get_reasons(),
			'client'         => $verdict->get_client(),
			'profile'        => $verdict->get_profile(),
		);

		$was_written = $wpdb->insert(
			$this->get_table_name(),
			array(
				'created_gmt'       => gmdate( 'Y-m-d H:i:s' ),
				'module_id'         => $submission->get_module_id(),
				'object_type'       => $submission->get_object_type(),
				'reference'         => $submission->get_reference(),
				'verdict'           => $verdict->get_verdict(),
				'reason'            => $verdict->get_reason(),
				'outcome'           => $verdict->is_spam() ? ACTIVITY_OUTCOME_BLOCKED : ACTIVITY_OUTCOME_ALLOWED,
				'score'             => $verdict->get_score(),
				'ip'                => $client_block['ip'] ?? '',
				'country'           => is_known_country_code( $verdict->get_client_field( 'country' ) ) ? $verdict->get_client_field( 'country' ) : '',
				'user_id'           => $submission->get_user_id(),
				'author_name'       => mb_substr( $this->as_text( $author['name'] ?? null ), 0, 255 ),
				'author_email'      => mb_substr( $this->as_text( $author['email'] ?? null ), 0, 255 ),
				'subject'           => mb_substr( $subject, 0, 255 ),
				'body'              => mb_strcut( $this->as_text( $content['body'] ?? null ), 0, CONTENT_BODY_MAX_BYTES, 'UTF-8' ),
				'details'           => (string) wp_json_encode( $details ),
				'classification_id' => $verdict->get_classification_id() ?? '',
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%f', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		$activity_id = false === $was_written ? 0 : (int) $wpdb->insert_id;

		if ( 0 === $activity_id ) {
			write_log( LOG_LEVEL_ERROR, sprintf( 'Activity entry not written for reference=%s: %s', $submission->get_reference(), $wpdb->last_error ) );
		}

		return $activity_id;
	}

	/**
	 * Mark an entry as blocked, for a module that refused a verdict other than spam.
	 *
	 * @param int $activity_id The entry id; 0 does nothing.
	 */
	public function mark_blocked( int $activity_id ): void {
		global $wpdb;

		if ( $activity_id > 0 && false === $wpdb->update( $this->get_table_name(), array( 'outcome' => ACTIVITY_OUTCOME_BLOCKED ), array( 'id' => $activity_id ), array( '%s' ), array( '%d' ) ) ) {
			write_log( LOG_LEVEL_ERROR, sprintf( 'Activity entry %d not marked blocked: %s', $activity_id, $wpdb->last_error ) );
		}
	}

	/**
	 * Get one entry, with its details decoded.
	 *
	 * @param int $activity_id The entry id.
	 * @return array<string,mixed>|null The entry, or null when there is none.
	 */
	public function get_entry( int $activity_id ): ?array {
		global $wpdb;

		$entry = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->get_table_name(), $activity_id ), ARRAY_A );

		return is_array( $entry ) ? $this->decode_entry( $entry ) : null;
	}

	/**
	 * Find entries for the Activity screen.
	 *
	 * @param array<string,mixed> $filters     view, module_id, object_type, search, since (a timestamp).
	 * @param int                 $per_page    Entries per page.
	 * @param int                 $page_number The page, from 1.
	 * @param string              $orderby     A sortable column; created_gmt otherwise.
	 * @param string              $order       asc or desc.
	 * @return array{entries:array<int,array<string,mixed>>,total:int} The page and the matching total.
	 */
	public function find( array $filters, int $per_page, int $page_number, string $orderby = 'created_gmt', string $order = 'desc' ): array {
		global $wpdb;

		list( $where_sql, $where_values ) = $this->build_where( $filters );

		$orderby    = in_array( $orderby, self::SORTABLE_COLUMNS, true ) ? $orderby : 'created_gmt';
		$order      = 'asc' === strtolower( $order ) ? 'ASC' : 'DESC';
		$per_page   = max( 1, $per_page );
		$row_offset = max( 0, $page_number - 1 ) * $per_page;

		$total = $this->count_where( $where_sql, $where_values );
		$rows  = $wpdb->get_results( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where_sql is built by build_where() from fixed fragments and placeholders.
			$wpdb->prepare( "SELECT * FROM %i WHERE {$where_sql} ORDER BY %i {$order}, id {$order} LIMIT %d OFFSET %d", array_merge( array( $this->get_table_name() ), $where_values, array( $orderby, $per_page, $row_offset ) ) ),
			ARRAY_A
		);

		return array(
			'entries' => array_map( array( $this, 'decode_entry' ), is_array( $rows ) ? $rows : array() ),
			'total'   => $total,
		);
	}

	/**
	 * Count entries in each view, under the other filters.
	 *
	 * @param array<string,mixed> $filters The filters, without the view.
	 * @return array<string,int> Counts keyed by VIEW_*.
	 */
	public function count_views( array $filters ): array {
		$view_counts = array();

		foreach ( self::VIEWS as $view ) {
			list( $where_sql, $where_values ) = $this->build_where( array_merge( $filters, array( 'view' => $view ) ) );
			$view_counts[ $view ]             = $this->count_where( $where_sql, $where_values );
		}

		return $view_counts;
	}

	/**
	 * Count entries per day and view for the last few days, in the site's time zone.
	 *
	 * @param int $day_count How many days, today included.
	 * @return array<string,array<string,int>> Counts keyed by Y-m-d, oldest first, then by VIEW_* (blocked, uncertain, allowed, flood).
	 */
	public function get_daily_counts( int $day_count ): array {
		global $wpdb;

		$site_timezone = wp_timezone();
		$first_day     = new \DateTimeImmutable( 'today', $site_timezone );
		$first_day     = $first_day->modify( sprintf( '-%d days', max( 1, $day_count ) - 1 ) );
		$daily_counts  = array();
		$day_count     = max( 1, $day_count );

		for ( $day_offset = 0; $day_offset < $day_count; ++$day_offset ) {
			$daily_counts[ $first_day->modify( "+{$day_offset} days" )->format( 'Y-m-d' ) ] = array_fill_keys( array( self::VIEW_BLOCKED, self::VIEW_UNCERTAIN, self::VIEW_ALLOWED, self::VIEW_FLOOD ), 0 );
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT created_gmt, verdict, reason, outcome FROM %i WHERE created_gmt >= %s',
				$this->get_table_name(),
				$first_day->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' )
			),
			ARRAY_A
		);

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$local_day = ( new \DateTimeImmutable( (string) $row['created_gmt'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( $site_timezone )->format( 'Y-m-d' );

			if ( isset( $daily_counts[ $local_day ] ) ) {
				++$daily_counts[ $local_day ][ $this->get_entry_view( $row ) ];
			}
		}

		return $daily_counts;
	}

	/**
	 * Get the time of the oldest entry still kept. Days before it have no record.
	 *
	 * @since 3.3.0
	 *
	 * @return int|null The timestamp, or null when there are no entries.
	 */
	public function get_oldest_entry_time(): ?int {
		global $wpdb;

		$oldest_gmt = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created_gmt) FROM %i', $this->get_table_name() ) );

		return is_string( $oldest_gmt ) ? (int) strtotime( $oldest_gmt . ' UTC' ) : null;
	}

	/**
	 * Get the distinct values a column holds, for a filter's choices.
	 *
	 * @param string $column module_id or object_type.
	 * @return array<int,string> The values, sorted; empty for another column.
	 */
	public function get_distinct_values( string $column ): array {
		global $wpdb;

		$values = array();

		if ( in_array( $column, array( 'module_id', 'object_type' ), true ) ) {
			$values = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT %i FROM %i WHERE %i <> '' ORDER BY %i", $column, $this->get_table_name(), $column, $column ) );
		}

		return is_array( $values ) ? array_map( 'strval', $values ) : array();
	}

	/**
	 * Delete entries by id.
	 *
	 * @param array<int,int> $activity_ids The ids.
	 * @return int How many were deleted.
	 */
	public function delete_entries( array $activity_ids ): int {
		global $wpdb;

		$activity_ids  = array_values( array_filter( array_map( 'absint', $activity_ids ) ) );
		$deleted_count = 0;

		if ( ! empty( $activity_ids ) ) {
			$id_placeholders = implode( ',', array_fill( 0, count( $activity_ids ), '%d' ) );
			$deleted_count   = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ({$id_placeholders})", array_merge( array( $this->get_table_name() ), $activity_ids ) ) );
		}

		return $deleted_count;
	}

	/**
	 * Delete entries older than the retention period, then the oldest beyond the row cap. Runs daily.
	 *
	 * @return int How many were deleted.
	 */
	public function prune(): int {
		global $wpdb;

		$cutoff_gmt    = gmdate( 'Y-m-d H:i:s', time() - get_activity_retention_days() * DAY_IN_SECONDS );
		$deleted_count = 0;
		$failed_steps  = array();
		$aged_deleted  = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_gmt < %s', $this->get_table_name(), $cutoff_gmt ) );

		// Each step's error is read straight away: the next query clears $wpdb->last_error.
		if ( false === $aged_deleted ) {
			$failed_steps[] = sprintf( 'deleting entries older than %s: %s', $cutoff_gmt, $wpdb->last_error );
		} else {
			$deleted_count += (int) $aged_deleted;
		}

		$oldest_kept = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', $this->get_table_name(), ACTIVITY_MAX_ROWS - 1 ) );

		if ( '' !== $wpdb->last_error ) {
			$failed_steps[] = sprintf( 'finding the row cap: %s', $wpdb->last_error );
		} elseif ( null !== $oldest_kept ) {
			$capped_deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id < %d', $this->get_table_name(), (int) $oldest_kept ) );

			if ( false === $capped_deleted ) {
				$failed_steps[] = sprintf( 'deleting entries beyond the row cap: %s', $wpdb->last_error );
			} else {
				$deleted_count += (int) $capped_deleted;
			}
		} else {
			// Fewer entries than the row cap.
		}

		if ( ! empty( $failed_steps ) ) {
			write_log( LOG_LEVEL_ERROR, sprintf( 'Activity prune failed %s; %d entries deleted.', implode( '; ', $failed_steps ), $deleted_count ) );
		} elseif ( $deleted_count > 0 ) {
			write_log( LOG_LEVEL_INFO, sprintf( 'Activity prune deleted %d entries.', $deleted_count ) );
		} else {
			// Nothing was old enough.
		}

		return $deleted_count;
	}

	/**
	 * Get the view an entry belongs to.
	 *
	 * @param array<string,mixed> $entry A row with verdict, reason and outcome.
	 * @return string A VIEW_* value other than VIEW_ALL.
	 */
	public function get_entry_view( array $entry ): string {
		$entry_view = self::VIEW_ALLOWED;

		if ( VERDICT_REASON_FLOOD === ( $entry['reason'] ?? '' ) ) {
			$entry_view = self::VIEW_FLOOD;
		} elseif ( ACTIVITY_OUTCOME_BLOCKED === ( $entry['outcome'] ?? '' ) ) {
			$entry_view = self::VIEW_BLOCKED;
		} elseif ( VERDICT_NEUTRAL === ( $entry['verdict'] ?? '' ) ) {
			$entry_view = self::VIEW_UNCERTAIN;
		} else {
			// Ham, or not checked: delivered.
		}

		return $entry_view;
	}

	/**
	 * Build a WHERE clause and its values from the filters.
	 *
	 * @param array<string,mixed> $filters view, module_id, object_type, search, since.
	 * @return array{0:string,1:array<int,mixed>} The clause, with placeholders, and its values; never without a value.
	 */
	private function build_where( array $filters ): array {
		global $wpdb;

		$view          = in_array( $filters['view'] ?? '', self::VIEWS, true ) ? $filters['view'] : self::VIEW_ALL;
		$where_clauses = array();
		$where_values  = array();

		if ( self::VIEW_FLOOD === $view ) {
			$where_clauses[] = 'reason = %s';
			$where_values[]  = VERDICT_REASON_FLOOD;
		} else {
			$where_clauses[] = 'reason <> %s';
			$where_values[]  = VERDICT_REASON_FLOOD;
		}

		if ( self::VIEW_BLOCKED === $view ) {
			$where_clauses[] = 'outcome = %s';
			$where_values[]  = ACTIVITY_OUTCOME_BLOCKED;
		} elseif ( self::VIEW_UNCERTAIN === $view ) {
			$where_clauses[] = 'outcome <> %s AND verdict = %s';
			array_push( $where_values, ACTIVITY_OUTCOME_BLOCKED, VERDICT_NEUTRAL );
		} elseif ( self::VIEW_ALLOWED === $view ) {
			$where_clauses[] = 'outcome <> %s AND verdict <> %s';
			array_push( $where_values, ACTIVITY_OUTCOME_BLOCKED, VERDICT_NEUTRAL );
		} else {
			// All and flood take no outcome condition.
		}

		foreach ( array( 'module_id', 'object_type' ) as $column ) {
			if ( is_string( $filters[ $column ] ?? null ) && '' !== $filters[ $column ] ) {
				$where_clauses[] = "{$column} = %s";
				$where_values[]  = $filters[ $column ];
			}
		}

		if ( is_int( $filters['since'] ?? null ) && $filters['since'] > 0 ) {
			$where_clauses[] = 'created_gmt >= %s';
			$where_values[]  = gmdate( 'Y-m-d H:i:s', $filters['since'] );
		}

		if ( is_string( $filters['search'] ?? null ) && '' !== trim( $filters['search'] ) ) {
			$search_pattern  = '%' . $wpdb->esc_like( trim( $filters['search'] ) ) . '%';
			$where_clauses[] = '(ip LIKE %s OR author_name LIKE %s OR author_email LIKE %s OR subject LIKE %s OR body LIKE %s OR reference LIKE %s)';
			$where_values    = array_merge( $where_values, array_fill( 0, 6, $search_pattern ) );
		}

		return array( implode( ' AND ', $where_clauses ), $where_values );
	}

	/**
	 * Count rows matching a WHERE clause.
	 *
	 * @param string           $where_sql    The clause.
	 * @param array<int,mixed> $where_values Its values.
	 * @return int The count.
	 */
	private function count_where( string $where_sql, array $where_values ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where_sql}", array_merge( array( $this->get_table_name() ), $where_values ) ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where_sql is built by build_where() from fixed fragments and placeholders.
	}

	/**
	 * Decode an entry's details and cast its numbers.
	 *
	 * @param array<string,mixed> $entry A row.
	 * @return array<string,mixed> The entry.
	 */
	private function decode_entry( array $entry ): array {
		$decoded_details = json_decode( (string) ( $entry['details'] ?? '' ), true );

		$entry['id']      = (int) $entry['id'];
		$entry['user_id'] = (int) $entry['user_id'];
		$entry['score']   = is_numeric( $entry['score'] ) ? (float) $entry['score'] : null;
		$entry['details'] = is_array( $decoded_details ) ? $decoded_details : array();
		$entry['view']    = $this->get_entry_view( $entry );

		return $entry;
	}

	/**
	 * Get a submission value as text.
	 *
	 * @param mixed $raw_value The value.
	 * @return string The text, or an empty string.
	 */
	private function as_text( mixed $raw_value ): string {
		return is_scalar( $raw_value ) ? (string) $raw_value : '';
	}
}

// phpcs:enable
