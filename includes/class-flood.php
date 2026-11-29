<?php
/**
 * Flood
 *
 * @package SpamShield_WP
 * @since 0.6.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * A per-address submission counter: once an address passes the limit, it is refused without an API call.
 *
 * The address may also be any other key that isn't an IP address, such as user-42, which is
 * counted as it is.
 *
 * Every submission counts, whatever its verdict. When the count reaches the limit inside one
 * window, the address is blocked until it has been quiet for a whole window, so a bot that
 * keeps trying never gets through. IPv6 addresses count by their /64. One transient per
 * bucket and address holds the count, the window's start and the block's end.
 *
 * @since 0.6.0
 */
class Flood {

	/**
	 * Groups the submissions counted together, e.g. an API kind or a module id.
	 *
	 * @var string
	 */
	private string $bucket;

	/**
	 * The most submissions allowed per window.
	 *
	 * @var int
	 */
	private int $limit;

	/**
	 * The window, in seconds.
	 *
	 * @var int
	 */
	private int $window_secs;

	/**
	 * Build a counter.
	 *
	 * @param string $bucket      What the submissions are counted under.
	 * @param int    $limit       The most allowed per window, at least 1.
	 * @param int    $window_secs The window, at least 1 second.
	 */
	public function __construct( string $bucket, int $limit, int $window_secs ) {
		$this->bucket      = $bucket;
		$this->limit       = max( 1, $limit );
		$this->window_secs = max( 1, $window_secs );
	}

	/**
	 * Build the default counter for an API kind, counted under the kind.
	 *
	 * @param string $object_type The API kind.
	 * @return Flood The counter.
	 */
	public static function for_kind( string $object_type ): Flood {
		$kind_limits = FLOOD_LIMITS_BY_KIND[ $object_type ] ?? array( FLOOD_DEFAULT_LIMIT, FLOOD_DEFAULT_WINDOW_SECS );

		return new self( $object_type, $kind_limits[0], $kind_limits[1] );
	}

	/**
	 * Get the bucket.
	 *
	 * @return string The bucket.
	 */
	public function get_bucket(): string {
		return $this->bucket;
	}

	/**
	 * Get the limit.
	 *
	 * @return int The most submissions allowed per window.
	 */
	public function get_limit(): int {
		return $this->limit;
	}

	/**
	 * Get the window.
	 *
	 * @return int Seconds.
	 */
	public function get_window_secs(): int {
		return $this->window_secs;
	}

	/**
	 * Check whether an address is blocked.
	 *
	 * @param string $ip A normalised IP address.
	 * @return bool True while it is blocked.
	 */
	public function is_flooding( string $ip ): bool {
		return $this->read_state( $ip )['blocked_until'] > time();
	}

	/**
	 * Count one submission from an address and say whether it may go ahead, in one locked step.
	 *
	 * @since 0.10.0
	 * @param string $ip A normalised IP address.
	 * @return bool False while the address is blocked.
	 */
	public function admit( string $ip ): bool {
		$is_locked   = $this->acquire_lock( $ip );
		$is_admitted = ! $this->is_flooding( $ip );

		$this->write_attempt( $ip );

		if ( $is_locked ) {
			$this->release_lock( $ip );
		}

		return $is_admitted;
	}

	/**
	 * Count one submission from an address, blocking it at the limit, or extending a block it is under.
	 *
	 * @param string $ip A normalised IP address.
	 */
	public function record( string $ip ): void {
		$is_locked = $this->acquire_lock( $ip );

		$this->write_attempt( $ip );

		if ( $is_locked ) {
			$this->release_lock( $ip );
		}
	}

	/**
	 * Forget an address, e.g. after a false alarm.
	 *
	 * @param string $ip A normalised IP address.
	 */
	public function clear( string $ip ): void {
		delete_transient( $this->get_transient_name( $ip ) );
	}

	/**
	 * Get the address a counter keys on: an IPv4 address as it is, an IPv6 address as its /64.
	 *
	 * @param string $ip A normalised IP address.
	 * @return string The key.
	 */
	public static function get_address_key( string $ip ): string {
		$packed_address = inet_pton( $ip );
		$address_key    = $ip;

		if ( is_string( $packed_address ) && 16 === strlen( $packed_address ) ) {
			$address_key = inet_ntop( substr( $packed_address, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
		}

		return $address_key;
	}

	/**
	 * Read the stored state for an address, with zeroes for none.
	 *
	 * @param string $ip A normalised IP address.
	 * @return array{count:int,started:int,blocked_until:int} The state.
	 */
	private function read_state( string $ip ): array {
		$stored_state = get_transient( $this->get_transient_name( $ip ) );

		return array(
			'count'         => is_array( $stored_state ) ? (int) ( $stored_state['count'] ?? 0 ) : 0,
			'started'       => is_array( $stored_state ) ? (int) ( $stored_state['started'] ?? 0 ) : 0,
			'blocked_until' => is_array( $stored_state ) ? (int) ( $stored_state['blocked_until'] ?? 0 ) : 0,
		);
	}

	/**
	 * Count one submission. The caller holds the lock, when one could be taken.
	 *
	 * @param string $ip A normalised IP address.
	 */
	private function write_attempt( string $ip ): void {
		$now         = time();
		$flood_state = $this->read_state( $ip );

		if ( $flood_state['blocked_until'] > $now ) {
			$flood_state['blocked_until'] = $now + $this->window_secs;
		} elseif ( $flood_state['started'] + $this->window_secs <= $now ) {
			$flood_state = array(
				'count'         => 1,
				'started'       => $now,
				'blocked_until' => 0,
			);
		} else {
			++$flood_state['count'];
		}

		if ( $flood_state['count'] >= $this->limit && $flood_state['blocked_until'] <= $now ) {
			$flood_state['blocked_until'] = $now + $this->window_secs;
			write_log( LOG_LEVEL_INFO, sprintf( 'flood bucket=%s ip=%s count=%d limit=%d window=%d: blocked until quiet for a window.', $this->bucket, $ip, $flood_state['count'], $this->limit, $this->window_secs ) );
		}

		$expires_at = max( $flood_state['started'] + $this->window_secs, $flood_state['blocked_until'] );

		set_transient( $this->get_transient_name( $ip ), $flood_state, max( 1, $expires_at - $now ) );
	}

	/**
	 * Take the database lock for an address, waiting up to FLOOD_LOCK_TIMEOUT_SECS.
	 *
	 * @param string $ip A normalised IP address.
	 * @return bool True when the lock is held; false counts without it.
	 */
	private function acquire_lock( string $ip ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A MySQL named lock has no WordPress API.
		$is_locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $this->get_lock_name( $ip ), FLOOD_LOCK_TIMEOUT_SECS ) );

		if ( ! $is_locked ) {
			write_log( LOG_LEVEL_WARNING, sprintf( 'flood bucket=%s ip=%s: no database lock; counted without it.', $this->bucket, $ip ) );
		}

		return $is_locked;
	}

	/**
	 * Release the database lock for an address.
	 *
	 * @param string $ip A normalised IP address.
	 */
	private function release_lock( string $ip ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A MySQL named lock has no WordPress API.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $this->get_lock_name( $ip ) ) );
	}

	/**
	 * Get the lock name: unique to this site's tables, since MySQL lock names are server-wide.
	 *
	 * @param string $ip A normalised IP address.
	 * @return string The name, 49 characters.
	 */
	private function get_lock_name( string $ip ): string {
		global $wpdb;

		return FLOOD_LOCK_PREFIX . md5( $wpdb->dbname . '|' . $wpdb->prefix . '|' . $this->bucket . '|' . self::get_address_key( $ip ) );
	}

	/**
	 * Get the transient name: the prefix and a hash of the bucket and address key, inside the 172-character limit.
	 *
	 * @param string $ip A normalised IP address.
	 * @return string The name.
	 */
	private function get_transient_name( string $ip ): string {
		return TRANSIENT_FLOOD_PREFIX . md5( $this->bucket . '|' . self::get_address_key( $ip ) );
	}
}
