<?php
/**
 * A small country file in DB-IP Lite's format.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Fixtures;

/**
 * Lines as DB-IP writes them (start,end,code; IPv4 then IPv6; ZZ for
 * unknown), including two ranges that follow each other with the same
 * country, which the builder merges.
 */
class CountryCsv {

	/**
	 * The CSV text.
	 *
	 * @return string
	 */
	public static function text() {
		return implode(
			"\n",
			array(
				'0.0.0.0,0.255.255.255,ZZ',
				'1.0.0.0,1.0.0.255,AU',
				'1.0.1.0,1.0.3.255,CN',
				'1.0.4.0,1.0.7.255,CN',
				'8.8.8.0,8.8.8.255,US',
				'10.0.0.0,10.255.255.255,ZZ',
				'49.36.0.0,49.36.255.255,IN',
				'198.51.100.0,198.51.100.255,IN',
				'203.0.113.0,203.0.113.255,US',
				'2001:db8::,2001:db8:ffff:ffff:ffff:ffff:ffff:ffff,DE',
				'2400:cb00::,2400:cb00:ffff:ffff:ffff:ffff:ffff:ffff,US',
				'2401:4900::,2401:4900:ffff:ffff:ffff:ffff:ffff:ffff,IN',
			)
		) . "\n";
	}

	/**
	 * Write the CSV gzipped, as DB-IP serves it.
	 *
	 * @param string $path    Where.
	 * @param string $content The CSV; the fixture by default.
	 * @return string The path.
	 */
	public static function write_gz( $path, $content = '' ) {
		file_put_contents( $path, gzencode( '' === $content ? self::text() : $content ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $path;
	}
}
