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
 * Looks up an address's country in two files the Builder writes from DB-IP
 * Lite: one for IPv4, one for IPv6. Each is a 16-byte header ("CLFCTRY1", the
 * number of ranges, 4 bytes spare) and fixed-size ranges sorted by start
 * address (start, end, two-letter code), so a lookup is a binary search of
 * about 20 reads, with nothing loaded into memory.
 */
class CountryDb {

	const MAGIC       = 'CLFCTRY1';
	const HEADER_SIZE = 16;
	const META_OPTION = 'classifence_country_db';

	/**
	 * The folder holding the files.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Open a database.
	 *
	 * @param string $dir The folder holding country-v4.bin and country-v6.bin.
	 */
	public function __construct( $dir ) {
		$this->dir = rtrim( (string) $dir, '/\\' );
	}

	/**
	 * The site's folder for the files: uploads/classifence.
	 *
	 * @return string
	 */
	public static function default_dir() {
		$uploads = wp_upload_dir( null, false );
		return trailingslashit( $uploads['basedir'] ) . 'classifence';
	}

	/**
	 * A file's path.
	 *
	 * @param int $family 4 or 6.
	 * @return string
	 */
	public function path( $family ) {
		return $this->dir . '/country-v' . ( 6 === (int) $family ? 6 : 4 ) . '.bin';
	}

	/**
	 * Whether both files are there.
	 *
	 * @return bool
	 */
	public function available() {
		return is_readable( $this->path( 4 ) ) && is_readable( $this->path( 6 ) );
	}

	/**
	 * The country of an address.
	 *
	 * @param string $ip The address.
	 * @return string The two-letter code; empty when unknown, private or not in the files.
	 */
	public function lookup( $ip ) {
		$packed = IpRange::pack( $ip );
		if ( null === $packed ) {
			return '';
		}
		$width  = strlen( $packed );
		$handle = @fopen( $this->path( 16 === $width ? 6 : 4 ), 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a missing file means "unknown".
		if ( false === $handle ) {
			return '';
		}
		$code = '';
		$head = (string) fread( $handle, self::HEADER_SIZE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( self::HEADER_SIZE === strlen( $head ) && 0 === strpos( $head, self::MAGIC ) ) {
			$fields = unpack( 'N', substr( $head, 8, 4 ) );
			$count  = is_array( $fields ) ? (int) $fields[1] : 0;
			$record = 2 * $width + 2;
			$low    = 0;
			$high   = $count - 1;
			while ( $low <= $high ) {
				$mid = intdiv( $low + $high, 2 );
				fseek( $handle, self::HEADER_SIZE + $mid * $record );
				$row = (string) fread( $handle, $record ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( strlen( $row ) !== $record ) {
					break;
				}
				$start = substr( $row, 0, $width );
				$end   = substr( $row, $width, $width );
				if ( strcmp( $packed, $start ) < 0 ) {
					$high = $mid - 1;
				} elseif ( strcmp( $packed, $end ) > 0 ) {
					$low = $mid + 1;
				} else {
					$code = substr( $row, 2 * $width, 2 );
					break;
				}
			}
		}//end if
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return preg_match( '/^[A-Z]{2}$/', $code ) ? $code : '';
	}

	/**
	 * What the files hold: release (YYYY-MM), ranges per family, when built.
	 *
	 * @return array<string, mixed>
	 */
	public static function meta() {
		$meta = get_option( self::META_OPTION, array() );
		return is_array( $meta ) ? $meta : array();
	}
}
