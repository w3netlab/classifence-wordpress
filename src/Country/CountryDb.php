<?php
/**
 * The country database on the site.
 *
 * @package Classifence
 */

namespace Classifence\Country;

use Classifence\Net\IpRange;

defined( 'ABSPATH' ) || exit;

/**
 * Looks up an address's country in IP2Location's LITE DB1 file
 * (IP2LOCATION-LITE-DB1.IPV6.BIN), which the Updater fetches from the
 * Classifence API and keeps in uploads/classifence with its licence. Nothing
 * is loaded into memory: a lookup reads the header, one index entry, a dozen
 * rows of the address's part of the table and the country code.
 *
 * The BIN format, as IP2Location's open-source readers read it: a 64-byte
 * header (type 1 and 2 columns for DB1; release year, month and day; for each
 * family the row count and the table's and the index's 1-based offsets), an
 * index of 65,536 entries per family (the first and last row whose addresses
 * start with each 16-bit prefix), and rows sorted by their first address
 * (IPv4: 4 bytes, IPv6: 16, both little-endian) followed by a pointer to the
 * country: a length byte and the two-letter code, "-" when unknown. A row runs
 * until the next row's first address.
 *
 * Uses the IP2Location LITE database for IP geolocation
 * (https://www.ip2location.com), licensed under CC BY-SA 4.0.
 */
class CountryDb {

	const FILE        = 'IP2LOCATION-LITE-DB1.IPV6.BIN';
	const LICENSE     = 'LICENSE-CC-BY-SA-4.0.TXT';
	const HEADER_SIZE = 64;
	const META_OPTION = 'classifence_country_db';

	/**
	 * The folder holding the file.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Headers read in this request, by path and modification time.
	 *
	 * @var array<string, array<string, int>|null>
	 */
	private static $headers = array();

	/**
	 * Open a database.
	 *
	 * @param string $dir The folder holding the BIN file.
	 */
	public function __construct( $dir ) {
		$this->dir = rtrim( (string) $dir, '/\\' );
	}

	/**
	 * The site's folder for the file: uploads/classifence.
	 *
	 * @return string
	 */
	public static function default_dir() {
		$uploads = wp_upload_dir( null, false );
		return trailingslashit( $uploads['basedir'] ) . 'classifence';
	}

	/**
	 * The BIN file's path.
	 *
	 * @return string
	 */
	public function path() {
		return $this->dir . '/' . self::FILE;
	}

	/**
	 * Whether the file is there and is a DB1 database.
	 *
	 * @return bool
	 */
	public function available() {
		return null !== $this->header();
	}

	/**
	 * Read a DB1 header: type, columns, release date, row counts and offsets.
	 *
	 * @param string $bytes The file's first HEADER_SIZE bytes.
	 * @return array<string, int>|null Null when it is not a DB1 file.
	 */
	public static function parse_header( $bytes ) {
		if ( strlen( (string) $bytes ) < self::HEADER_SIZE ) {
			return null;
		}
		$h = unpack( 'Ctype/Ccolumns/Cyear/Cmonth/Cday/Vv4_count/Vv4_base/Vv6_count/Vv6_base/Vv4_index/Vv6_index/Cproduct', (string) $bytes );
		if ( ! is_array( $h ) || 1 !== $h['type'] || 2 !== $h['columns'] || ! checkdate( $h['month'], $h['day'], 2000 + $h['year'] ) ) {
			return null;
		}
		// From 2021 the product byte says IP2Location (1) rather than IP2Proxy.
		if ( $h['year'] >= 21 && 1 !== $h['product'] ) {
			return null;
		}
		return array_map( 'intval', $h );
	}

	/**
	 * The file's header, read once per request (and again after it changes).
	 *
	 * @return array<string, int>|null
	 */
	public function header() {
		$path = $this->path();
		if ( ! is_readable( $path ) ) {
			return null;
		}
		$key = $path . '|' . (int) filemtime( $path ) . '|' . (int) filesize( $path );
		if ( ! array_key_exists( $key, self::$headers ) ) {
			$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read-only, a few bytes at a time.
			$bytes  = false === $handle ? '' : (string) fread( $handle, self::HEADER_SIZE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false !== $handle ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			$header = self::parse_header( $bytes );
			$size   = (int) filesize( $path );
			// Both tables must lie inside the file.
			if ( null !== $header && ( $header['v4_base'] - 1 + 8 * $header['v4_count'] > $size || $header['v6_base'] - 1 + 20 * $header['v6_count'] > $size ) ) {
				$header = null;
			}
			self::$headers[ $key ] = $header;
		}
		return self::$headers[ $key ];
	}

	/**
	 * The release date, Y-m-d, or empty when there is no file.
	 *
	 * @return string
	 */
	public function release() {
		$h = $this->header();
		return null === $h ? '' : sprintf( '%04d-%02d-%02d', 2000 + $h['year'], $h['month'], $h['day'] );
	}

	/**
	 * The country of an address. IPv4-mapped, 6to4 and Teredo addresses are
	 * looked up as the IPv4 address they carry.
	 *
	 * @param string $ip The address.
	 * @return string The two-letter code; empty when unknown, private or not in the file.
	 */
	public function lookup( $ip ) {
		$packed = IpRange::pack( $ip );
		$h      = $this->header();
		if ( null === $packed || null === $h ) {
			return '';
		}
		if ( 16 === strlen( $packed ) ) {
			if ( "\x20\x02" === substr( $packed, 0, 2 ) ) {
				$packed = substr( $packed, 2, 4 );
			} elseif ( "\x20\x01\x00\x00" === substr( $packed, 0, 4 ) ) {
				$packed = ~substr( $packed, 12, 4 );
			}
		}
		$v4    = 4 === strlen( $packed );
		$width = $v4 ? 4 : 16;
		$size  = $width + 4;
		$count = $v4 ? $h['v4_count'] : $h['v6_count'];
		$base  = $v4 ? $h['v4_base'] : $h['v6_base'];
		$index = $v4 ? $h['v4_index'] : $h['v6_index'];
		if ( $count < 1 ) {
			return '';
		}
		$handle = fopen( $this->path(), 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read-only, a few bytes at a time.
		if ( false === $handle ) {
			return '';
		}
		$low  = 0;
		$high = $count - 1;
		if ( $index > 0 ) {
			$prefix = unpack( 'n', substr( $packed, 0, 2 ) );
			$range  = is_array( $prefix ) ? self::read( $handle, $index - 1 + 8 * (int) $prefix[1], 8 ) : '';
			$rows   = 8 === strlen( $range ) ? unpack( 'Vlow/Vhigh', $range ) : false;
			if ( is_array( $rows ) ) {
				$low  = max( 0, min( (int) $rows['low'], $count - 1 ) );
				$high = max( $low, min( (int) $rows['high'], $count - 1 ) );
			}
		}
		// The last row of [low, high] that starts at or before the address;
		// rows hold their first address little-endian, reversed here to compare.
		$found = -1;
		while ( $low <= $high ) {
			$mid   = intdiv( $low + $high, 2 );
			$first = self::read( $handle, $base - 1 + $mid * $size, $width );
			if ( strlen( $first ) !== $width ) {
				break;
			}
			if ( strcmp( strrev( $first ), $packed ) <= 0 ) {
				$found = $mid;
				$low   = $mid + 1;
			} else {
				$high = $mid - 1;
			}
		}
		$code = '';
		if ( $found >= 0 ) {
			$pointer = unpack( 'V', self::read( $handle, $base - 1 + $found * $size + $width, 4 ) . "\0\0\0\0" );
			$string  = is_array( $pointer ) ? self::read( $handle, (int) $pointer[1], 3 ) : '';
			if ( 3 === strlen( $string ) && 2 === ord( $string[0] ) ) {
				$code = substr( $string, 1, 2 );
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return preg_match( '/^[A-Z]{2}$/', $code ) ? $code : '';
	}

	/**
	 * Read bytes at an offset.
	 *
	 * @param resource $handle The open file.
	 * @param int      $offset 0-based offset.
	 * @param int      $length Bytes.
	 * @return string Fewer bytes at the end of the file.
	 */
	private static function read( $handle, $offset, $length ) {
		if ( $length < 1 || $offset < 0 || 0 !== fseek( $handle, $offset ) ) {
			return '';
		}
		return (string) fread( $handle, $length ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
	}

	/**
	 * What is known about the file: release, sha256 (the API's ETag), rows,
	 * when downloaded and last checked, and the last error.
	 *
	 * @return array<string, mixed>
	 */
	public static function meta() {
		$meta = get_option( self::META_OPTION, array() );
		return is_array( $meta ) ? $meta : array();
	}
}
