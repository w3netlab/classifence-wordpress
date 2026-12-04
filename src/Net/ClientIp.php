<?php
/**
 * The visitor's address.
 *
 * @package Classifence
 */

namespace Classifence\Net;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the visitor's real address without trusting headers a visitor could
 * forge: a proxy header counts only when the request came from a proxy the
 * site trusts (Cloudflare's published networks, or the site's own list).
 */
class ClientIp {

	/**
	 * Cloudflare's networks, from cloudflare.com/ips (checked 2026-12-04).
	 * Filter with classifence_cloudflare_networks when they change.
	 */
	const CLOUDFLARE_NETWORKS = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/**
	 * The visitor's address.
	 *
	 * @param array<string, mixed> $server   $_SERVER.
	 * @param string               $mode     direct, cloudflare or custom.
	 * @param string               $header   For custom: the header with the visitor's address.
	 * @param string[]             $trusted  For custom: the proxies' addresses and networks.
	 * @param string[]|null        $cloudflare Cloudflare's networks; null for the built-in list.
	 * @return string Empty when no valid address is known.
	 */
	public static function resolve( array $server, $mode, $header = 'X-Forwarded-For', array $trusted = array(), $cloudflare = null ) {
		$remote = IpRange::normalize( self::server_value( $server, 'REMOTE_ADDR' ) );
		if ( '' === $remote ) {
			return '';
		}
		if ( 'cloudflare' === $mode ) {
			$networks = null === $cloudflare ? self::CLOUDFLARE_NETWORKS : $cloudflare;
			if ( ! IpRange::in_any( $remote, $networks ) ) {
				return $remote;
			}
			$visitor = IpRange::normalize( self::server_value( $server, 'HTTP_CF_CONNECTING_IP' ) );
			return '' === $visitor ? $remote : $visitor;
		}
		if ( 'custom' === $mode ) {
			if ( ! IpRange::in_any( $remote, $trusted ) ) {
				return $remote;
			}
			$value = self::server_value( $server, self::header_key( $header ) );
			// A list such as X-Forwarded-For grows to the right with each proxy:
			// the first address from the right that is not a trusted proxy is the
			// visitor. Anything further left could have been written by them.
			$hops = array_reverse( array_map( 'trim', explode( ',', $value ) ) );
			foreach ( $hops as $hop ) {
				$hop = IpRange::normalize( $hop );
				if ( '' === $hop ) {
					return $remote;
				}
				if ( ! IpRange::in_any( $hop, $trusted ) ) {
					return $hop;
				}
			}
			return $remote;
		}
		return $remote;
	}

	/**
	 * Which proxy the request seems to come through, to suggest a setting.
	 *
	 * @param array<string, mixed> $server $_SERVER.
	 * @return string cloudflare, proxy or empty.
	 */
	public static function detect( array $server ) {
		if ( '' !== self::server_value( $server, 'HTTP_CF_CONNECTING_IP' ) ) {
			return 'cloudflare';
		}
		if ( '' !== self::server_value( $server, 'HTTP_X_FORWARDED_FOR' ) || '' !== self::server_value( $server, 'HTTP_X_REAL_IP' ) ) {
			return 'proxy';
		}
		return '';
	}

	/**
	 * The $_SERVER key of a request header: X-Real-IP is HTTP_X_REAL_IP.
	 *
	 * @param string $header The header name.
	 * @return string
	 */
	public static function header_key( $header ) {
		return 'HTTP_' . strtoupper( str_replace( '-', '_', (string) $header ) );
	}

	/**
	 * A $_SERVER value as a string.
	 *
	 * @param array<string, mixed> $server $_SERVER.
	 * @param string               $key    The key.
	 * @return string
	 */
	private static function server_value( array $server, $key ) {
		return isset( $server[ $key ] ) && is_string( $server[ $key ] ) ? trim( $server[ $key ] ) : '';
	}
}
