<?php
/**
 * Works out which client a request comes from.
 *
 * @package CampusHub
 */

namespace CampusHub\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the client IP safely behind reverse proxies and normalizes it for rate limiting.
 */
final class ClientIp {

	/**
	 * Constructor.
	 *
	 * @param string[] $trusted_proxies IPs of our own reverse proxies (for example NGINX).
	 */
	public function __construct( private array $trusted_proxies = array() ) {}

	/**
	 * Client identifier for rate limiting.
	 *
	 * @param string $remote_addr   The address that connected to us (REMOTE_ADDR).
	 * @param string $forwarded_for The X-Forwarded-For header, if any.
	 * @return string IPv4 address, IPv6 /64 network, or 'unknown'.
	 */
	public function resolve( string $remote_addr, string $forwarded_for = '' ): string {
		$ip = $remote_addr;

		// Anyone can send X-Forwarded-For, so only believe it when our own proxy connected to us.
		if ( '' !== $forwarded_for && in_array( $remote_addr, $this->trusted_proxies, true ) ) {
			$ip = $this->last_untrusted_hop( $forwarded_for ) ?? $remote_addr;
		}

		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return 'unknown';
		}

		return $this->normalize( $ip );
	}

	/**
	 * The right-most address in X-Forwarded-For that isn't one of our proxies.
	 *
	 * Entries on the left are written by the client and can be faked; entries on the right were
	 * appended by proxies, so walking from the right finds the real client.
	 *
	 * @param string $forwarded_for Header value, e.g. "1.2.3.4, 10.0.0.2".
	 */
	private function last_untrusted_hop( string $forwarded_for ): ?string {
		$hops = array_reverse( array_map( 'trim', explode( ',', $forwarded_for ) ) );

		foreach ( $hops as $hop ) {
			if ( ! in_array( $hop, $this->trusted_proxies, true ) ) {
				return $hop;
			}
		}

		return null;
	}

	/**
	 * IPv4 stays as is. IPv6 is grouped by /64, because one user can hold billions of addresses in it.
	 *
	 * @param string $ip Valid IP address.
	 */
	private function normalize( string $ip ): string {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}

		$packed = (string) inet_pton( $ip );

		// IPv4-mapped IPv6 (::ffff:1.2.3.4) is really an IPv4 client; don't lump them all into one /64.
		if ( str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return (string) inet_ntop( substr( $packed, 12 ) );
		}

		return inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}
}
