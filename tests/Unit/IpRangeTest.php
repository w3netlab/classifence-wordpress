<?php
/**
 * IpRange tests.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Classifence\Net\IpRange;

/**
 * Addresses and networks, IPv4 and IPv6.
 */
class IpRangeTest extends TestCase {

	public function test_ipv4_networks() {
		$this->assertTrue( IpRange::contains( '192.0.2.10', '192.0.2.0/24' ) );
		$this->assertFalse( IpRange::contains( '192.0.3.10', '192.0.2.0/24' ) );
		$this->assertTrue( IpRange::contains( '104.20.1.1', '104.16.0.0/13' ) );
		$this->assertFalse( IpRange::contains( '104.24.0.1', '104.16.0.0/13' ) );
		$this->assertTrue( IpRange::contains( '10.1.2.3', '0.0.0.0/0' ) );
		$this->assertTrue( IpRange::contains( '203.0.113.7', '203.0.113.7' ) );
		$this->assertFalse( IpRange::contains( '203.0.113.8', '203.0.113.7' ) );
		$this->assertTrue( IpRange::contains( '203.0.113.7', '203.0.113.7/32' ) );
		// A prefix that is not a whole number of bytes.
		$this->assertTrue( IpRange::contains( '173.245.63.255', '173.245.48.0/20' ) );
		$this->assertFalse( IpRange::contains( '173.245.64.0', '173.245.48.0/20' ) );
	}

	public function test_ipv6_networks() {
		$this->assertTrue( IpRange::contains( '2606:4700:10::6816:1', '2606:4700::/32' ) );
		$this->assertFalse( IpRange::contains( '2606:4701::1', '2606:4700::/32' ) );
		$this->assertTrue( IpRange::contains( '2a06:98c7:ffff::1', '2a06:98c0::/29' ) );
		$this->assertFalse( IpRange::contains( '2a06:98c8::1', '2a06:98c0::/29' ) );
		$this->assertTrue( IpRange::contains( '2001:DB8::1', '2001:db8::/32' ) );
	}

	public function test_families_never_match_each_other() {
		$this->assertFalse( IpRange::contains( '2001:db8::1', '0.0.0.0/0' ) );
		$this->assertFalse( IpRange::contains( '192.0.2.1', '::/0' ) );
	}

	public function test_ipv4_mapped_ipv6_is_ipv4() {
		$this->assertTrue( IpRange::contains( '::ffff:192.0.2.10', '192.0.2.0/24' ) );
		$this->assertSame( '192.0.2.10', IpRange::normalize( '::ffff:192.0.2.10' ) );
		$this->assertTrue( IpRange::contains( '192.0.2.10', '::ffff:192.0.2.0/120' ) );
	}

	public function test_invalid_input() {
		foreach ( array( '', 'example.com', '192.0.2.0/33', '2001:db8::/129', '192.0.2.0/', '192.0.2.0/x', '300.1.1.1', '192.0.2.0/-1' ) as $network ) {
			$this->assertFalse( IpRange::is_valid( $network ), $network );
		}
		$this->assertFalse( IpRange::contains( 'not an ip', '192.0.2.0/24' ) );
		$this->assertFalse( IpRange::contains( '192.0.2.1', 'not a network' ) );
		$this->assertSame( '', IpRange::normalize( 'nope' ) );
		$this->assertSame( '2001:db8::1', IpRange::normalize( ' 2001:0DB8:0:0:0:0:0:1 ' ) );
	}

	public function test_in_any() {
		$this->assertTrue( IpRange::in_any( '10.0.0.5', array( '192.0.2.0/24', '10.0.0.0/8' ) ) );
		$this->assertFalse( IpRange::in_any( '10.0.0.5', array() ) );
	}

	public function test_what_attempts_are_counted_by() {
		$this->assertSame( '203.0.113.9', IpRange::counted_as( '203.0.113.9' ) );
		$this->assertSame( '203.0.113.9', IpRange::counted_as( '::ffff:203.0.113.9' ) );
		$this->assertSame( '2001:db8:1:2::/64', IpRange::counted_as( '2001:DB8:1:2:3:4:5:6' ) );
		$this->assertSame( IpRange::counted_as( '2001:db8:1:2::1' ), IpRange::counted_as( '2001:db8:1:2:ffff::' ) );
		$this->assertNotSame( IpRange::counted_as( '2001:db8:1:2::1' ), IpRange::counted_as( '2001:db8:1:3::1' ) );
		$this->assertSame( '', IpRange::counted_as( '' ) );
	}
}
