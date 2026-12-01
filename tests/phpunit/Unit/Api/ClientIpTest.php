<?php
/**
 * Tests for the ClientIp class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Api;

use CampusHub\Api\ClientIp;
use PHPUnit\Framework\TestCase;

final class ClientIpTest extends TestCase {

	private const PROXY = '10.0.0.2';

	/**
	 * @dataProvider cases
	 */
	public function test_resolve( string $remote_addr, string $forwarded_for, string $expected ): void {
		$client_ip = new ClientIp( array( self::PROXY ) );

		$this->assertSame( $expected, $client_ip->resolve( $remote_addr, $forwarded_for ) );
	}

	public static function cases(): array {
		return array(
			'direct visitor'                       => array( '203.0.113.5', '', '203.0.113.5' ),
			'fake header from untrusted source'    => array( '203.0.113.5', '1.1.1.1', '203.0.113.5' ),
			'real client behind our proxy'         => array( self::PROXY, '198.51.100.7', '198.51.100.7' ),
			'spoofed entry on the left is ignored' => array( self::PROXY, '1.1.1.1, 198.51.100.7', '198.51.100.7' ),
			'chain of our own proxies'             => array( self::PROXY, '198.51.100.7, 10.0.0.2', '198.51.100.7' ),
			'garbage forwarded value'              => array( self::PROXY, 'not-an-ip', 'unknown' ),
			'garbage remote address'               => array( 'nonsense', '', 'unknown' ),
			'ipv6 grouped by /64'                  => array( '2001:db8:1:2:aaaa:bbbb:cccc:dddd', '', '2001:db8:1:2::/64' ),
			'same /64, different address'          => array( '2001:db8:1:2::1', '', '2001:db8:1:2::/64' ),
			'ipv4-mapped ipv6 becomes ipv4'        => array( '::ffff:203.0.113.5', '', '203.0.113.5' ),
		);
	}
}
