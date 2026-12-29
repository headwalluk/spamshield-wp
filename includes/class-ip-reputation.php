<?php
/**
 * IP Reputation
 *
 * @package SpamShield_WP
 * @since 0.3.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Looks up IP reputation with classify/ip, and caches each answer for up to five minutes.
 *
 * A cache entry is array{ip:string, verdict:?string, reasons:array, profile:array, checked_at:int,
 * base_url:string}. Entries seeded from a classify response's client block have a profile but no
 * verdict. An entry from another API server is a miss, since a persistent object cache keeps
 * transients out of reach of clear_api_caches().
 *
 * @since 0.3.0
 */
class Ip_Reputation {

	/**
	 * The API client.
	 *
	 * @var Api_Client
	 */
	private Api_Client $api_client;

	/**
	 * The most recent failed classify/ip call, or null.
	 *
	 * @var Api_Result|null
	 */
	private ?Api_Result $last_failure = null;

	/**
	 * Build the service around an API client.
	 *
	 * @param Api_Client $api_client The client.
	 */
	public function __construct( Api_Client $api_client ) {
		$this->api_client = $api_client;
	}

	/**
	 * Look up one address.
	 *
	 * @param string $ip              An IPv4 or IPv6 address.
	 * @param bool   $needs_verdict   Whether a seeded entry, which has no verdict, is not enough.
	 * @param int    $timeout_seconds How long to wait for the server on a cache miss.
	 * @return array<string,mixed>|null The entry, or null for an invalid address or a failed lookup.
	 */
	public function lookup( string $ip, bool $needs_verdict = true, int $timeout_seconds = API_TIMEOUT_SECONDS ): ?array {
		$normalised_ip = normalise_ip( $ip );
		$found_entries = null === $normalised_ip ? array() : $this->lookup_many( array( $normalised_ip ), $needs_verdict, $timeout_seconds );

		return null === $normalised_ip ? null : ( $found_entries[ $normalised_ip ] ?? null );
	}

	/**
	 * Look up several addresses, sending only the uncached ones, in batches of up to 100.
	 *
	 * @param array<int,string> $ips             Addresses; invalid ones and repeats are dropped.
	 * @param bool              $needs_verdict   Whether a seeded entry is not enough.
	 * @param int               $timeout_seconds How long to wait for the server on each batch.
	 * @return array<string,array<string,mixed>> Entries keyed by normalised address; failed lookups are absent.
	 */
	public function lookup_many( array $ips, bool $needs_verdict = true, int $timeout_seconds = API_TIMEOUT_SECONDS ): array {
		$found_entries      = array();
		$uncached_ips       = array();
		$this->last_failure = null;

		foreach ( array_unique( array_filter( array_map( __NAMESPACE__ . '\normalise_ip', $ips ) ) ) as $normalised_ip ) {
			$cached_entry = $this->get_cached_entry( $normalised_ip );

			if ( null !== $cached_entry && ( ! $needs_verdict || null !== $cached_entry['verdict'] ) ) {
				$found_entries[ $normalised_ip ] = $cached_entry;
			} else {
				$uncached_ips[] = $normalised_ip;
			}
		}

		foreach ( array_chunk( $uncached_ips, IP_REPUTATION_BATCH_MAX ) as $ip_batch ) {
			$found_entries = array_merge( $found_entries, $this->fetch_batch( $ip_batch, $timeout_seconds ) );
		}

		return $found_entries;
	}

	/**
	 * Get the failed classify/ip call from the latest lookup, if one failed.
	 *
	 * @since 0.9.0
	 * @return Api_Result|null The failure, or null when none has failed.
	 */
	public function get_last_failure(): ?Api_Result {
		return $this->last_failure;
	}

	/**
	 * Cache the IP profile from a classify response's client block, keeping any fuller entry.
	 *
	 * @param mixed $client_block The response's client block; null when no client.ip was sent.
	 */
	public function seed( mixed $client_block ): void {
		$normalised_ip = is_array( $client_block ) ? normalise_ip( $client_block['ip'] ?? null ) : null;

		if ( null !== $normalised_ip && null === $this->get_cached_entry( $normalised_ip ) ) {
			$this->store_entry( $normalised_ip, null, array(), $client_block );
		}
	}

	/**
	 * Forget a cached address.
	 *
	 * @param string $ip The address.
	 */
	public function forget( string $ip ): void {
		$normalised_ip = normalise_ip( $ip );

		if ( null !== $normalised_ip ) {
			delete_transient( $this->get_transient_name( $normalised_ip ) );
		}
	}

	/**
	 * Build a verdict from an entry, for checks made by address alone.
	 *
	 * @since 3.1.0
	 * @param array<string,mixed> $reputation_entry An entry from lookup(): verdict, reasons, profile.
	 * @return Verdict The address's verdict, or none when the entry carries no usable one.
	 */
	public function build_verdict( array $reputation_entry ): Verdict {
		$api_verdict = $reputation_entry['verdict'] ?? null;
		$is_usable   = in_array( $api_verdict, array( VERDICT_HAM, VERDICT_NEUTRAL, VERDICT_SPAM ), true );

		return new Verdict(
			$is_usable ? $api_verdict : VERDICT_NONE,
			$is_usable ? VERDICT_REASON_API : VERDICT_REASON_MALFORMED,
			array(
				'kind'    => API_KIND_IP,
				'verdict' => $is_usable ? $api_verdict : null,
				'reasons' => is_array( $reputation_entry['reasons'] ?? null ) ? $reputation_entry['reasons'] : array(),
			),
			is_array( $reputation_entry['profile'] ?? null ) ? $reputation_entry['profile'] : null
		);
	}

	/**
	 * Send one batch to classify/ip and cache each answer.
	 *
	 * @param array<int,string> $ip_batch        Up to 100 normalised addresses.
	 * @param int               $timeout_seconds How long to wait for the server.
	 * @return array<string,array<string,mixed>> Entries keyed by address.
	 */
	private function fetch_batch( array $ip_batch, int $timeout_seconds ): array {
		$fetched_entries = array();
		$api_result      = $this->api_client->classify( API_KIND_IP, array( 'ips' => array_values( $ip_batch ) ), $timeout_seconds );
		$batch_results   = $api_result->is_success() ? ( $api_result->get_body()['results'] ?? null ) : null;

		if ( ! $api_result->is_success() ) {
			$this->last_failure = $api_result;
		}

		if ( $api_result->is_success() && ! is_array( $batch_results ) ) {
			write_log( LOG_LEVEL_ERROR, 'classify/ip answered without a results list; no reputation cached.' );
		}

		foreach ( is_array( $batch_results ) ? array_values( $batch_results ) : array() as $result_index => $batch_result ) {
			$classification = is_array( $batch_result['classification'] ?? null ) ? $batch_result['classification'] : array();
			$verdict        = is_string( $classification['verdict'] ?? null ) ? $classification['verdict'] : null;
			$profile        = is_array( $batch_result['ip'] ?? null ) ? $batch_result['ip'] : array();

			// Matched on the address in the answer, never on its position in the list.
			$answered_ip = normalise_ip( $profile['ip'] ?? null );

			if ( null === $answered_ip || null === $verdict || ! in_array( $answered_ip, $ip_batch, true ) ) {
				write_log( LOG_LEVEL_WARNING, sprintf( 'classify/ip result %d had no verdict, or was not for an address that was asked about; skipped.', $result_index ) );
				continue;
			}

			$fetched_entries[ $answered_ip ] = $this->store_entry( $answered_ip, $verdict, is_array( $classification['reasons'] ?? null ) ? $classification['reasons'] : array(), $profile );
		}

		return $fetched_entries;
	}

	/**
	 * Write one entry to the cache.
	 *
	 * @param string              $normalised_ip The address.
	 * @param string|null         $verdict       ham, neutral or spam; null for a seeded entry.
	 * @param array<int,mixed>    $reasons       The classification's reasons.
	 * @param array<string,mixed> $profile       The IP profile.
	 * @return array<string,mixed> The entry.
	 */
	private function store_entry( string $normalised_ip, ?string $verdict, array $reasons, array $profile ): array {
		$cache_entry = array(
			'ip'         => $normalised_ip,
			'verdict'    => $verdict,
			'reasons'    => $reasons,
			'profile'    => $profile,
			'checked_at' => time(),
			'base_url'   => $this->api_client->get_base_url(),
			'key_id'     => $this->api_client->get_key_fingerprint(),
		);

		set_transient( $this->get_transient_name( $normalised_ip ), $cache_entry, IP_REPUTATION_CACHE_SECS );

		return $cache_entry;
	}

	/**
	 * Read one entry from the cache.
	 *
	 * @param string $normalised_ip The address.
	 * @return array<string,mixed>|null The entry, or null when absent or unreadable.
	 */
	private function get_cached_entry( string $normalised_ip ): ?array {
		$cached_entry = get_transient( $this->get_transient_name( $normalised_ip ) );

		$is_usable = is_array( $cached_entry )
			&& ( $cached_entry['ip'] ?? null ) === $normalised_ip
			&& ( $cached_entry['base_url'] ?? null ) === $this->api_client->get_base_url()
			&& ( $cached_entry['key_id'] ?? null ) === $this->api_client->get_key_fingerprint()
			&& is_array( $cached_entry['profile'] ?? null );

		return $is_usable ? $cached_entry : null;
	}

	/**
	 * Get the transient name for an address.
	 *
	 * @param string $normalised_ip The address.
	 * @return string The name.
	 */
	private function get_transient_name( string $normalised_ip ): string {
		return TRANSIENT_IP_PREFIX . $normalised_ip;
	}
}
