<?php
/**
 * IP addresses and CIDR networks.
 *
 * @package Classifence
 */

namespace Classifence\Net;

defined( 'ABSPATH' ) || exit;

/**
 * Checks whether an address is inside a network, for IPv4 and IPv6.
 */
class IpRange {

	/**
	 * Whether text is an address or a CIDR network (192.0.2.0/24, 2001:db8::/32).
	 *
	 * @param string $network The text.
	 * @return bool
	 */
	public static function is_valid( $network ) {
		return null !== self::parse( $network );
	}

	/**
	 * Whether an address is inside a network or equal to an address.
	 *
	 * @param string $ip      The address.
	 * @param string $network An address or a CIDR network.
	 * @return bool
	 */
	public static function contains( $ip, $network ) {
		$parsed = self::parse( $network );
		$addr   = self::packed( $ip );
		if ( null === $parsed || null === $addr || strlen( $addr ) !== strlen( $parsed[0] ) ) {
			return false;
		}
		list( $base, $bits ) = $parsed;
		$bytes               = intdiv( $bits, 8 );
		if ( $bytes > 0 && 0 !== substr_compare( $addr, $base, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
		return ( ord( $addr[ $bytes ] ) & $mask ) === ( ord( $base[ $bytes ] ) & $mask );
	}

	/**
	 * Whether an address is inside any of the networks.
	 *
	 * @param string   $ip       The address.
	 * @param string[] $networks Addresses and CIDR networks.
	 * @return bool
	 */
	public static function in_any( $ip, array $networks ) {
		foreach ( $networks as $network ) {
			if ( self::contains( $ip, $network ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * An address in canonical form: IPv4-mapped IPv6 (::ffff:192.0.2.1)
	 * becomes IPv4, IPv6 is compressed and lower case.
	 *
	 * @param string $ip The address.
	 * @return string Empty when it is not an address.
	 */
	public static function normalize( $ip ) {
		$packed = self::packed( $ip );
		if ( null === $packed ) {
			return '';
		}
		$text = inet_ntop( $packed );
		return false === $text ? '' : $text;
	}

	/**
	 * What to count attempts by: an IPv4 address itself, and an IPv6
	 * address's /64, which one customer usually holds whole and can take a new
	 * address from for every attempt.
	 *
	 * @param string $ip The address.
	 * @return string The address, the network (2001:db8:1:2::/64), or the text itself when it is neither.
	 */
	public static function counted_as( $ip ) {
		$packed = self::packed( $ip );
		if ( null === $packed ) {
			return (string) $ip;
		}
		if ( 4 === strlen( $packed ) ) {
			return self::normalize( $ip );
		}
		return (string) inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	/**
	 * An address as bytes, for comparing and storing: 4 for IPv4 (also when
	 * written as IPv4-mapped IPv6), 16 for IPv6. Bytes compare in address order.
	 *
	 * @param string $ip The address.
	 * @return string|null Null when it is not an address.
	 */
	public static function pack( $ip ) {
		return self::packed( $ip );
	}

	/**
	 * An address as bytes: 4 for IPv4 (also when written as IPv4-mapped IPv6),
	 * 16 for IPv6.
	 *
	 * @param string $ip The address.
	 * @return string|null
	 */
	private static function packed( $ip ) {
		$ip = trim( (string) $ip );
		if ( '' === $ip || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return null;
		}
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return null;
		}
		if ( 16 === strlen( $packed ) && 0 === strpos( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return substr( $packed, 12 );
		}
		return $packed;
	}

	/**
	 * A network as its base address bytes and prefix length.
	 *
	 * @param string $network An address or a CIDR network.
	 * @return array{0: string, 1: int}|null
	 */
	private static function parse( $network ) {
		$parts = explode( '/', trim( (string) $network ), 2 );
		$base  = self::packed( $parts[0] );
		if ( null === $base ) {
			return null;
		}
		$max = 8 * strlen( $base );
		if ( ! isset( $parts[1] ) ) {
			return array( $base, $max );
		}
		if ( ! preg_match( '/^\d{1,3}$/', $parts[1] ) ) {
			return null;
		}
		$bits = (int) $parts[1];
		// An IPv4-mapped network keeps its prefix in IPv4 terms.
		if ( 4 === strlen( $base ) && false !== strpos( $parts[0], ':' ) ) {
			$bits -= 96;
		}
		if ( $bits < 0 || $bits > $max ) {
			return null;
		}
		return array( $base, $bits );
	}
}
