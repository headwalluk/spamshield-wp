<?php
/**
 * Visitor IP
 *
 * @package SpamShield_WP
 * @since 0.3.0
 */

namespace SpamShield_WP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || die();

/**
 * Resolves the visitor's IP from the request, trusting forwarding headers only from known proxies.
 *
 * Pure: it reads only what it is given, so it can be tested without WordPress.
 * The rules are in docs/developers/how-it-works.md.
 *
 * @since 0.3.0
 */
class Visitor_Ip {

	/**
	 * The resolved visitor IP, or null when none can be trusted.
	 *
	 * @var string|null
	 */
	private ?string $ip = null;

	/**
	 * Where the IP came from: one of the IP_SOURCE_* values.
	 *
	 * @var string
	 */
	private string $source = IP_SOURCE_NONE;

	/**
	 * Why resolution needs an operator's attention: one of the IP_WARNING_* values.
	 *
	 * @var string
	 */
	private string $warning = IP_WARNING_NONE;

	/**
	 * REMOTE_ADDR, normalised, or null when absent or invalid.
	 *
	 * @var string|null
	 */
	private ?string $remote_addr = null;

	/**
	 * Resolve the visitor IP from server variables and the proxy configuration.
	 *
	 * @param array<string,mixed> $server_vars       $_SERVER, or a test's stand-in.
	 * @param array<int,string>   $cloudflare_ranges Cloudflare's CIDR ranges.
	 * @param string              $proxy_header      HTTP header an operator's proxy writes, e.g. X-Forwarded-For; empty for none.
	 * @param array<int,string>   $proxy_ranges      CIDR ranges (or single addresses) of the operator's proxies.
	 */
	public function __construct( array $server_vars, array $cloudflare_ranges, string $proxy_header, array $proxy_ranges ) {
		$this->remote_addr = self::normalise( $server_vars['REMOTE_ADDR'] ?? null );

		$parsed_cloudflare_ranges = self::parse_ranges( $cloudflare_ranges );
		$parsed_proxy_ranges      = self::parse_ranges( $proxy_ranges );
		$proxy_server_key         = self::header_to_server_key( $proxy_header );

		if ( null === $this->remote_addr ) {
			$this->warning = IP_WARNING_INVALID_REMOTE_ADDR;
		} elseif ( '' !== $proxy_server_key && self::is_in_ranges( $this->remote_addr, $parsed_proxy_ranges ) ) {
			$this->ip = self::find_rightmost_untrusted_hop(
				is_string( $server_vars[ $proxy_server_key ] ?? null ) ? $server_vars[ $proxy_server_key ] : '',
				array_merge( $parsed_proxy_ranges, $parsed_cloudflare_ranges )
			);

			$this->source  = null === $this->ip ? IP_SOURCE_NONE : IP_SOURCE_TRUSTED_PROXY;
			$this->warning = null === $this->ip ? IP_WARNING_PROXY_HEADER_UNUSABLE : IP_WARNING_NONE;
		} elseif ( self::is_in_ranges( $this->remote_addr, $parsed_cloudflare_ranges ) ) {
			$this->ip = self::normalise( $server_vars[ CLOUDFLARE_IP_SERVER_KEY ] ?? null );

			$this->source  = null === $this->ip ? IP_SOURCE_NONE : IP_SOURCE_CLOUDFLARE;
			$this->warning = null === $this->ip ? IP_WARNING_CLOUDFLARE_NO_HEADER : IP_WARNING_NONE;
		} elseif ( ! self::is_public( $this->remote_addr ) ) {
			// Sent anyway: the API records nothing against a private address.
			$this->ip      = $this->remote_addr;
			$this->source  = IP_SOURCE_REMOTE_ADDR;
			$this->warning = IP_WARNING_PRIVATE_REMOTE_ADDR;
		} else {
			$this->ip     = $this->remote_addr;
			$this->source = IP_SOURCE_REMOTE_ADDR;
		}
	}

	/**
	 * Get the visitor IP.
	 *
	 * @return string|null The normalised IP, or null when none can be trusted.
	 */
	public function get_ip(): ?string {
		return $this->ip;
	}

	/**
	 * Get where the IP came from.
	 *
	 * @return string One of the IP_SOURCE_* values.
	 */
	public function get_source(): string {
		return $this->source;
	}

	/**
	 * Get the warning for the operator, if resolution looks wrong.
	 *
	 * @return string One of the IP_WARNING_* values; IP_WARNING_NONE when all is well.
	 */
	public function get_warning(): string {
		return $this->warning;
	}

	/**
	 * Get REMOTE_ADDR as received.
	 *
	 * @return string|null The normalised address, or null when absent or invalid.
	 */
	public function get_remote_addr(): ?string {
		return $this->remote_addr;
	}

	/**
	 * Normalise an IP address: validated, compressed, and IPv4-mapped IPv6 turned into IPv4.
	 *
	 * @param mixed $candidate_ip A value that may hold an IP address.
	 * @return string|null The normalised address, or null when it is not one.
	 */
	public static function normalise( mixed $candidate_ip ): ?string {
		$normalised_ip = null;
		$trimmed_ip    = is_string( $candidate_ip ) ? trim( $candidate_ip ) : '';

		if ( '' !== $trimmed_ip && false !== filter_var( $trimmed_ip, FILTER_VALIDATE_IP ) ) {
			$packed_ip = (string) inet_pton( $trimmed_ip );

			if ( 16 === strlen( $packed_ip ) && str_starts_with( $packed_ip, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
				$packed_ip = substr( $packed_ip, 12 );
			}

			$normalised_ip = (string) inet_ntop( $packed_ip );
		}

		return $normalised_ip;
	}

	/**
	 * Check that a value is a CIDR range or a single address.
	 *
	 * @param string $candidate_range The value, e.g. 10.0.0.0/8, 2001:db8::/32 or 10.0.0.5.
	 * @return bool True when it parses.
	 */
	public static function is_valid_range( string $candidate_range ): bool {
		return null !== self::parse_range( $candidate_range );
	}

	/**
	 * Check whether an address is public: not private, loopback, link-local or reserved.
	 *
	 * @param string $ip A normalised address.
	 * @return bool True for a public address.
	 */
	public static function is_public( string $ip ): bool {
		return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Find the client in a forwarding header: the rightmost hop that is not a trusted proxy.
	 *
	 * Hops left of the client were written by the client, so they are never read. An
	 * unparseable hop, or a header holding only trusted proxies, gives null: a proxy's own
	 * address is never returned as the visitor's.
	 *
	 * @param string                                    $header_value   The header, comma-separated.
	 * @param array<int,array{network:string,bits:int}> $trusted_ranges Parsed trusted ranges.
	 * @return string|null The client IP, or null when the header gives none.
	 */
	private static function find_rightmost_untrusted_hop( string $header_value, array $trusted_ranges ): ?string {
		$client_ip = null;
		$hops      = array_reverse( array_map( 'trim', explode( ',', $header_value ) ) );

		foreach ( $hops as $raw_hop ) {
			$hop_ip = self::normalise( self::strip_port( $raw_hop ) );

			if ( null === $hop_ip ) {
				break;
			}

			if ( ! self::is_in_ranges( $hop_ip, $trusted_ranges ) ) {
				$client_ip = $hop_ip;
				break;
			}
		}

		return $client_ip;
	}

	/**
	 * Strip a port from a forwarded hop: 192.0.2.1:443 or [2001:db8::1]:443.
	 *
	 * @param string $raw_hop One hop from the header.
	 * @return string The address part.
	 */
	private static function strip_port( string $raw_hop ): string {
		$address = $raw_hop;

		if ( 1 === preg_match( '/^\[([0-9a-fA-F:.]+)\](?::\d+)?$/', $raw_hop, $bracket_match ) ) {
			$address = $bracket_match[1];
		} elseif ( 1 === preg_match( '/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $raw_hop, $port_match ) ) {
			$address = $port_match[1];
		} else {
			// No port to strip.
		}

		return $address;
	}

	/**
	 * Turn an HTTP header name into its $_SERVER key: X-Forwarded-For becomes HTTP_X_FORWARDED_FOR.
	 *
	 * @param string $header_name The header name.
	 * @return string The key, or an empty string for an empty or malformed name.
	 */
	private static function header_to_server_key( string $header_name ): string {
		$server_key   = '';
		$trimmed_name = trim( $header_name );

		if ( 1 === preg_match( '/^[A-Za-z0-9-]+$/', $trimmed_name ) ) {
			$server_key = 'HTTP_' . strtoupper( str_replace( '-', '_', $trimmed_name ) );
		}

		return $server_key;
	}

	/**
	 * Parse a list of ranges, dropping any that don't parse.
	 *
	 * @param array<int,mixed> $raw_ranges CIDR ranges or single addresses.
	 * @return array<int,array{network:string,bits:int}> Packed network and prefix length per range.
	 */
	private static function parse_ranges( array $raw_ranges ): array {
		$parsed_ranges = array();

		foreach ( $raw_ranges as $raw_range ) {
			$parsed_range = is_string( $raw_range ) ? self::parse_range( $raw_range ) : null;

			if ( null !== $parsed_range ) {
				$parsed_ranges[] = $parsed_range;
			}
		}

		return $parsed_ranges;
	}

	/**
	 * Parse one CIDR range or single address.
	 *
	 * @param string $raw_range The range.
	 * @return array{network:string,bits:int}|null The packed network and prefix length, or null.
	 */
	private static function parse_range( string $raw_range ): ?array {
		$parsed_range = null;
		$range_parts  = explode( '/', trim( $raw_range ), 2 );
		$network_ip   = self::normalise( $range_parts[0] );

		if ( null !== $network_ip ) {
			$packed_network = (string) inet_pton( $network_ip );
			$max_bits       = strlen( $packed_network ) * 8;
			$prefix_text    = $range_parts[1] ?? (string) $max_bits;

			if ( ctype_digit( $prefix_text ) && (int) $prefix_text <= $max_bits ) {
				$parsed_range = array(
					'network' => $packed_network,
					'bits'    => (int) $prefix_text,
				);
			}
		}

		return $parsed_range;
	}

	/**
	 * Check whether an address falls inside any of the parsed ranges.
	 *
	 * @param string                                    $ip            A normalised address.
	 * @param array<int,array{network:string,bits:int}> $parsed_ranges The ranges.
	 * @return bool True when it does.
	 */
	private static function is_in_ranges( string $ip, array $parsed_ranges ): bool {
		$is_inside = false;
		$packed_ip = (string) inet_pton( $ip );

		foreach ( $parsed_ranges as $parsed_range ) {
			if ( strlen( $parsed_range['network'] ) === strlen( $packed_ip ) && self::prefix_matches( $packed_ip, $parsed_range['network'], $parsed_range['bits'] ) ) {
				$is_inside = true;
				break;
			}
		}

		return $is_inside;
	}

	/**
	 * Compare the first $bits bits of two packed addresses of the same family.
	 *
	 * @param string $packed_ip      The address.
	 * @param string $packed_network The network.
	 * @param int    $bits           Prefix length.
	 * @return bool True when the prefixes match.
	 */
	private static function prefix_matches( string $packed_ip, string $packed_network, int $bits ): bool {
		$whole_bytes   = intdiv( $bits, 8 );
		$leftover_bits = $bits % 8;
		$is_match      = substr( $packed_ip, 0, $whole_bytes ) === substr( $packed_network, 0, $whole_bytes );

		if ( $is_match && $leftover_bits > 0 ) {
			$mask     = ( 0xff << ( 8 - $leftover_bits ) ) & 0xff;
			$is_match = ( ord( $packed_ip[ $whole_bytes ] ) & $mask ) === ( ord( $packed_network[ $whole_bytes ] ) & $mask );
		}

		return $is_match;
	}
}
