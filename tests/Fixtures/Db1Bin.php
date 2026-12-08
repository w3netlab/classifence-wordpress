<?php
/**
 * A small IP2Location LITE DB1 file for tests.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Fixtures;

/**
 * Writes a DB1 BIN file the way IP2Location lays one out: a 64-byte header,
 * the IPv4 and IPv6 indexes (65,536 entries of first and last row per 16-bit
 * prefix), the rows (first address little-endian, then a pointer to the
 * country), and the country strings. Nothing is downloaded in tests.
 */
class Db1Bin {

	/**
	 * The fixture's rows: first address => country ("-" for none), sorted.
	 *
	 * @return array{0: array<string, string>, 1: array<string, string>}
	 */
	public static function rows() {
		return array(
			array(
				'0.0.0.0'       => '-',
				'1.0.0.0'       => 'AU',
				'1.0.1.0'       => 'CN',
				'1.0.8.0'       => '-',
				'8.8.8.0'       => 'US',
				'8.8.9.0'       => '-',
				'49.36.0.0'     => 'IN',
				'49.37.0.0'     => '-',
				'203.0.113.0'   => 'US',
				'203.0.114.0'   => '-',
				'255.255.255.0' => '-',
			),
			array(
				'::'          => '-',
				'2001:db8::'  => 'DE',
				'2001:db9::'  => '-',
				'2401:4900::' => 'IN',
				'2401:4901::' => '-',
			),
		);
	}

	/**
	 * The file's bytes.
	 *
	 * @param string                     $release Y-m-d.
	 * @param array<string, string>|null $v4      IPv4 rows; the fixture's by default.
	 * @param array<string, string>|null $v6      IPv6 rows; the fixture's by default.
	 * @param bool                       $index   Whether to write the indexes.
	 * @return string
	 */
	public static function bytes( $release = '2026-12-01', $v4 = null, $v6 = null, $index = true ) {
		static $cache = array();
		$rows         = array();
		foreach ( array( (array) $v4, (array) $v6 ) as $table ) {
			foreach ( $table as $first => $code ) {
				$rows[] = $first . '=' . $code;
			}
			$rows[] = '/';
		}
		$key = md5( $release . '|' . ( $index ? 1 : 0 ) . '|' . ( null === $v4 ? 'default' : '' ) . ( null === $v6 ? 'default' : '' ) . '|' . implode( ',', $rows ) );
		if ( ! isset( $cache[ $key ] ) ) {
			$cache[ $key ] = self::build( $release, $v4, $v6, $index );
		}
		return $cache[ $key ];
	}

	/**
	 * Build the file's bytes; see bytes().
	 *
	 * @param string                     $release Y-m-d.
	 * @param array<string, string>|null $v4      IPv4 rows.
	 * @param array<string, string>|null $v6      IPv6 rows.
	 * @param bool                       $index   Whether to write the indexes.
	 * @return string
	 */
	private static function build( $release, $v4, $v6, $index ) {
		$rows = self::rows();
		$v4   = null === $v4 ? $rows[0] : $v4;
		$v6   = null === $v6 ? $rows[1] : $v6;
		$keys = array(
			4 => array_map( 'inet_pton', array_keys( $v4 ) ),
			6 => array_map( 'inet_pton', array_keys( $v6 ) ),
		);

		$index_size = $index ? 65536 * 8 : 0;
		$v4_index   = $index ? 65 : 0;
		$v6_index   = $index ? 65 + $index_size : 0;
		$v4_base    = 65 + 2 * $index_size;
		$v6_base    = $v4_base + 8 * count( $v4 );
		$strings    = $v6_base - 1 + 20 * count( $v6 );

		// One string per country: length, code, length, long name (the code again).
		$text    = '';
		$pointer = array();
		foreach ( array_unique( array_merge( array_values( $v4 ), array_values( $v6 ) ) ) as $code ) {
			$pointer[ $code ] = $strings + strlen( $text );
			$text            .= chr( strlen( $code ) ) . $code . chr( strlen( $code ) ) . $code;
		}

		list( $year, $month, $day ) = array_map( 'intval', explode( '-', $release ) );
		$out                        = pack( 'C5V6C', 1, 2, $year - 2000, $month, $day, count( $v4 ), $v4_base, count( $v6 ), $v6_base, $v4_index, $v6_index, 1 );
		$out                        = str_pad( $out, 64, "\0" );
		if ( $index ) {
			$out .= self::index( $keys[4], 4 ) . self::index( $keys[6], 16 );
		}
		foreach ( array(
			4 => $v4,
			6 => $v6,
		) as $family => $table ) {
			foreach ( array_values( $table ) as $i => $code ) {
				$out .= strrev( (string) $keys[ $family ][ $i ] ) . pack( 'V', $pointer[ $code ] );
			}
		}
		return $out . $text;
	}

	/**
	 * An index: for each 16-bit prefix, the rows holding its first and last address.
	 *
	 * @param string[] $keys  The rows' first addresses, as bytes.
	 * @param int      $width 4 or 16.
	 * @return string
	 */
	private static function index( array $keys, $width ) {
		$out = '';
		for ( $prefix = 0; $prefix < 65536; $prefix++ ) {
			$low  = pack( 'n', $prefix ) . str_repeat( "\0", $width - 2 );
			$high = pack( 'n', $prefix ) . str_repeat( "\xff", $width - 2 );
			$out .= pack( 'V2', self::row_of( $keys, $low ), self::row_of( $keys, $high ) );
		}
		return $out;
	}

	/**
	 * The last row starting at or before an address.
	 *
	 * @param string[] $keys    The rows' first addresses.
	 * @param string   $address The address.
	 * @return int
	 */
	private static function row_of( array $keys, $address ) {
		$found = 0;
		foreach ( $keys as $i => $key ) {
			if ( strcmp( $key, $address ) > 0 ) {
				break;
			}
			$found = $i;
		}
		return $found;
	}

	/**
	 * Write the file into a folder as the plugin keeps it.
	 *
	 * @param string $dir The folder.
	 * @param string $bin The file's bytes; the fixture's by default.
	 * @return void
	 */
	public static function install( $dir, $bin = '' ) {
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}
		file_put_contents( $dir . '/IP2LOCATION-LITE-DB1.IPV6.BIN', '' === $bin ? self::bytes() : $bin );
		file_put_contents( $dir . '/LICENSE-CC-BY-SA-4.0.TXT', 'licence' );
	}

	/**
	 * The zip the API hands out.
	 *
	 * @param string $bin     The BIN file's bytes; the fixture's by default.
	 * @param bool   $licence Whether to include the licence.
	 * @return string
	 */
	public static function zip( $bin = '', $licence = true ) {
		$path = tempnam( sys_get_temp_dir(), 'db1zip' );
		$zip  = new \ZipArchive();
		$zip->open( $path, \ZipArchive::OVERWRITE );
		if ( $licence ) {
			$zip->addFromString( 'LICENSE-CC-BY-SA-4.0.TXT', 'licence' );
		}
		$zip->addFromString( 'README_LITE.TXT', 'readme' );
		$zip->addFromString( 'IP2LOCATION-LITE-DB1.IPV6.BIN', '' === $bin ? self::bytes() : $bin );
		$zip->close();
		$data = (string) file_get_contents( $path );
		unlink( $path );
		return $data;
	}
}
