<?php
/**
 * ClientIp tests.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Classifence\Net\ClientIp;

/**
 * The visitor's address, and that a forged header never changes it.
 */
class ClientIpTest extends TestCase {

	const CLOUDFLARE_EDGE = '172.70.1.1';

	public function test_direct_ignores_every_header() {
		$server = array(
			'REMOTE_ADDR'           => '198.51.100.7',
			'HTTP_CF_CONNECTING_IP' => '203.0.113.1',
			'HTTP_X_FORWARDED_FOR'  => '203.0.113.2',
		);
		$this->assertSame( '198.51.100.7', ClientIp::resolve( $server, 'direct' ) );
	}

	public function test_cloudflare_header_counts_only_from_cloudflare() {
		$from_cloudflare = array(
			'REMOTE_ADDR'           => self::CLOUDFLARE_EDGE,
			'HTTP_CF_CONNECTING_IP' => '203.0.113.1',
		);
		$this->assertSame( '203.0.113.1', ClientIp::resolve( $from_cloudflare, 'cloudflare' ) );

		// A bot that skips Cloudflare and sends the header itself.
		$forged = array(
			'REMOTE_ADDR'           => '198.51.100.7',
			'HTTP_CF_CONNECTING_IP' => '203.0.113.1',
		);
		$this->assertSame( '198.51.100.7', ClientIp::resolve( $forged, 'cloudflare' ) );

		// Through Cloudflare, but the header is missing or not an address.
		$this->assertSame( self::CLOUDFLARE_EDGE, ClientIp::resolve( array( 'REMOTE_ADDR' => self::CLOUDFLARE_EDGE ), 'cloudflare' ) );
		$bad = array(
			'REMOTE_ADDR'           => self::CLOUDFLARE_EDGE,
			'HTTP_CF_CONNECTING_IP' => 'garbage',
		);
		$this->assertSame( self::CLOUDFLARE_EDGE, ClientIp::resolve( $bad, 'cloudflare' ) );

		// IPv6 edges and visitors.
		$six = array(
			'REMOTE_ADDR'           => '2606:4700:10::1',
			'HTTP_CF_CONNECTING_IP' => '2001:db8::5',
		);
		$this->assertSame( '2001:db8::5', ClientIp::resolve( $six, 'cloudflare' ) );
	}

	public function test_custom_proxy_takes_the_first_untrusted_address_from_the_right() {
		$trusted = array( '10.0.0.0/8' );
		$server  = array(
			'REMOTE_ADDR'          => '10.0.0.2',
			// The visitor forged the first entry; the proxy appended the real one.
			'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.9, 10.0.0.3',
		);
		$this->assertSame( '203.0.113.9', ClientIp::resolve( $server, 'custom', 'X-Forwarded-For', $trusted ) );

		// Not from a trusted proxy: the header is ignored.
		$server['REMOTE_ADDR'] = '198.51.100.7';
		$this->assertSame( '198.51.100.7', ClientIp::resolve( $server, 'custom', 'X-Forwarded-For', $trusted ) );

		// Another header name.
		$real = array(
			'REMOTE_ADDR'    => '10.0.0.2',
			'HTTP_X_REAL_IP' => '203.0.113.10',
		);
		$this->assertSame( '203.0.113.10', ClientIp::resolve( $real, 'custom', 'X-Real-IP', $trusted ) );

		// Garbage in the header: the proxy's own address, never the garbage.
		$garbage = array(
			'REMOTE_ADDR'          => '10.0.0.2',
			'HTTP_X_FORWARDED_FOR' => 'unknown',
		);
		$this->assertSame( '10.0.0.2', ClientIp::resolve( $garbage, 'custom', 'X-Forwarded-For', $trusted ) );

		// Every hop trusted: the proxy's own address.
		$internal = array(
			'REMOTE_ADDR'          => '10.0.0.2',
			'HTTP_X_FORWARDED_FOR' => '10.0.0.9',
		);
		$this->assertSame( '10.0.0.2', ClientIp::resolve( $internal, 'custom', 'X-Forwarded-For', $trusted ) );
	}

	public function test_no_remote_address() {
		$this->assertSame( '', ClientIp::resolve( array(), 'direct' ) );
		$this->assertSame( '', ClientIp::resolve( array( 'REMOTE_ADDR' => 'nope' ), 'cloudflare' ) );
	}

	public function test_ipv4_mapped_remote_address() {
		$this->assertSame( '198.51.100.7', ClientIp::resolve( array( 'REMOTE_ADDR' => '::ffff:198.51.100.7' ), 'direct' ) );
	}

	public function test_detect() {
		$this->assertSame( 'cloudflare', ClientIp::detect( array( 'HTTP_CF_CONNECTING_IP' => '203.0.113.1' ) ) );
		$this->assertSame( 'proxy', ClientIp::detect( array( 'HTTP_X_FORWARDED_FOR' => '203.0.113.1' ) ) );
		$this->assertSame( 'proxy', ClientIp::detect( array( 'HTTP_X_REAL_IP' => '203.0.113.1' ) ) );
		$this->assertSame( '', ClientIp::detect( array( 'REMOTE_ADDR' => '203.0.113.1' ) ) );
	}

	public function test_header_key() {
		$this->assertSame( 'HTTP_X_FORWARDED_FOR', ClientIp::header_key( 'X-Forwarded-For' ) );
		$this->assertSame( 'HTTP_TRUE_CLIENT_IP', ClientIp::header_key( 'true-client-ip' ) );
	}
}
