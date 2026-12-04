<?php
/**
 * The country database: build, look up, update.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Brain\Monkey\Functions;
use Classifence\Country\Builder;
use Classifence\Country\CountryDb;
use Classifence\Country\Resolver;
use Classifence\Country\Updater;
use Classifence\Api\Client;
use Classifence\Tests\Fixtures\CountryCsv;

/**
 * Built from a small DB-IP-shaped file in a temporary folder; nothing is
 * downloaded.
 */
class CountryTest extends TestCase {

	/**
	 * A temporary folder per test.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Options written during the test.
	 *
	 * @var array<string, mixed>
	 */
	private $saved = array();

	protected function set_up() {
		parent::set_up();
		$this->dir = sys_get_temp_dir() . '/classifence-country-' . uniqid();
		mkdir( $this->dir );
		$this->saved = array();
		Functions\when( 'wp_mkdir_p' )->alias(
			static function ( $dir ) {
				return is_dir( $dir ) || mkdir( $dir, 0777, true );
			}
		);
		Functions\when( 'trailingslashit' )->alias(
			static function ( $path ) {
				return rtrim( $path, '/\\' ) . '/';
			}
		);
		Functions\when( 'wp_delete_file' )->alias(
			static function ( $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( $name, $fallback = false ) {
				return array_key_exists( $name, $this->saved ) ? $this->saved[ $name ] : $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->saved[ $name ] = $value;
				return true;
			}
		);
	}

	protected function tear_down() {
		foreach ( (array) glob( $this->dir . '/*' ) as $file ) {
			unlink( (string) $file );
		}
		rmdir( $this->dir );
		parent::tear_down();
	}

	/**
	 * Build the fixture into the folder.
	 *
	 * @return CountryDb
	 */
	private function built() {
		( new Builder( 1 ) )->build( CountryCsv::write_gz( $this->dir . '/src.csv.gz' ), $this->dir );
		return new CountryDb( $this->dir );
	}

	public function test_lookups_for_ipv4_and_ipv6() {
		$db = $this->built();
		$this->assertTrue( $db->available() );
		$this->assertSame( 'AU', $db->lookup( '1.0.0.1' ) );
		$this->assertSame( 'CN', $db->lookup( '1.0.2.9' ) );
		$this->assertSame( 'CN', $db->lookup( '1.0.7.255' ) );
		$this->assertSame( 'US', $db->lookup( '8.8.8.8' ) );
		$this->assertSame( 'IN', $db->lookup( '49.36.10.20' ) );
		$this->assertSame( 'IN', $db->lookup( '::ffff:49.36.10.20' ) );
		$this->assertSame( 'DE', $db->lookup( '2001:db8:1::5' ) );
		$this->assertSame( 'IN', $db->lookup( '2401:4900:abcd::1' ) );
		// Between ranges, unknown (ZZ), private, invalid.
		$this->assertSame( '', $db->lookup( '1.0.8.0' ) );
		$this->assertSame( '', $db->lookup( '0.1.2.3' ) );
		$this->assertSame( '', $db->lookup( '10.1.2.3' ) );
		$this->assertSame( '', $db->lookup( '255.255.255.255' ) );
		$this->assertSame( '', $db->lookup( '2402::1' ) );
		$this->assertSame( '', $db->lookup( 'not an ip' ) );
	}

	public function test_neighbouring_ranges_of_one_country_are_merged_and_zz_dropped() {
		$counts = ( new Builder( 1 ) )->build( CountryCsv::write_gz( $this->dir . '/src.csv.gz' ), $this->dir );
		// 9 IPv4 lines: 2 ZZ dropped, the two CN ranges merged: 6 left.
		$this->assertSame( 6, $counts[4] );
		$this->assertSame( 3, $counts[6] );
		$this->assertSame( 16 + 6 * 10, filesize( $this->dir . '/country-v4.bin' ) );
		$this->assertSame( 16 + 3 * 34, filesize( $this->dir . '/country-v6.bin' ) );
	}

	public function test_a_bad_file_never_replaces_a_good_database() {
		$db = $this->built();
		foreach (
			array(
				"1.0.0.0,1.0.0.255\n",
				"1.0.0.0,1.0.0.255,AU\n0.9.0.0,0.9.0.255,AU\n",
				"1.0.0.9,1.0.0.1,AU\n",
				"1.0.0.0,1.0.0.255,Australia\n",
				"1.0.0.0,2001:db8::,AU\n",
			) as $bad
		) {
			try {
				( new Builder( 1 ) )->build( CountryCsv::write_gz( $this->dir . '/bad.csv.gz', $bad ), $this->dir );
				$this->fail( 'Built from a bad file: ' . $bad );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'AU', $db->lookup( '1.0.0.1' ), $bad );
				$this->assertFileDoesNotExist( $this->dir . '/country-v4.bin.tmp' );
			}
		}
	}

	public function test_too_few_ranges_means_a_broken_download() {
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessageMatches( '/looks incomplete/' );
		( new Builder( 100 ) )->build( CountryCsv::write_gz( $this->dir . '/src.csv.gz' ), $this->dir );
	}

	public function test_next_address() {
		$this->assertSame( inet_pton( '1.0.4.0' ), Builder::next( (string) inet_pton( '1.0.3.255' ) ) );
		$this->assertNull( Builder::next( (string) inet_pton( '255.255.255.255' ) ) );
	}

	public function test_releases_to_try() {
		$this->assertSame( array( '2026-12', '2026-11' ), Updater::months( gmmktime( 3, 0, 0, 12, 4, 2026 ) ) );
		$this->assertSame( array( '2027-01', '2026-12' ), Updater::months( gmmktime( 0, 0, 0, 1, 1, 2027 ) ) );
	}

	public function test_update_falls_back_to_last_month_and_records_the_release() {
		$asked = array();
		$fetch = function ( $url ) use ( &$asked ) {
			$asked[] = $url;
			if ( false !== strpos( $url, '2026-12' ) ) {
				return new \WP_Error( 'http_404', 'Not Found' );
			}
			return CountryCsv::write_gz( $this->dir . '/download.gz' );
		};
		$now   = gmmktime( 1, 0, 0, 12, 1, 2026 );
		$meta  = ( new Updater( $this->dir, $fetch, new Builder( 1 ) ) )->update( $now );

		$this->assertSame( '2026-11', $meta['release'] );
		$this->assertSame( 6, $meta['ipv4_ranges'] );
		$this->assertSame( '', $meta['error'] );
		$this->assertSame(
			array(
				'https://download.db-ip.com/free/dbip-country-lite-2026-12.csv.gz',
				'https://download.db-ip.com/free/dbip-country-lite-2026-11.csv.gz',
			),
			$asked
		);
		$this->assertFileDoesNotExist( $this->dir . '/download.gz' );
		$this->assertSame( 'US', ( new CountryDb( $this->dir ) )->lookup( '8.8.8.8' ) );
	}

	public function test_a_failed_update_is_recorded_and_retried_later() {
		$fetch   = static function () {
			return new \WP_Error( 'http_request_failed', 'Could not resolve host' );
		};
		$updater = new Updater( $this->dir, $fetch, new Builder( 1 ) );
		$now     = gmmktime( 1, 0, 0, 12, 4, 2026 );
		$this->assertTrue( $updater->due( $now ) );
		$meta = $updater->update( $now );
		$this->assertStringContainsString( 'Could not resolve host', $meta['error'] );
		$this->assertFalse( $updater->due( $now + HOUR_IN_SECONDS ) );
		$this->assertTrue( $updater->due( $now + 21 * HOUR_IN_SECONDS ) );
	}

	public function test_a_current_database_is_not_downloaded_again() {
		$this->built();
		$this->saved[ CountryDb::META_OPTION ] = array( 'release' => '2026-12' );
		$updater                               = new Updater( $this->dir, null, new Builder( 1 ) );
		$this->assertFalse( $updater->due( gmmktime( 1, 0, 0, 12, 20, 2026 ) ) );
		$this->assertTrue( $updater->due( gmmktime( 1, 0, 0, 1, 2, 2027 ) ) );
	}

	public function test_the_resolver_uses_the_api_only_without_a_database_and_remembers() {
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		$calls = 0;
		Functions\when( 'wp_remote_request' )->alias(
			static function () use ( &$calls ) {
				++$calls;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"ip":"203.0.113.9","found":true,"country_code":"FR"}',
				);
			}
		);
		$client   = new Client( 'clf_live_fixture', 'https://api.example.test' );
		$resolver = new Resolver( new CountryDb( $this->dir ), $client );
		$this->assertSame( 'FR', $resolver->country( '203.0.113.9' ) );
		$this->assertSame( 'FR', $resolver->country( '203.0.113.9' ) );
		$this->assertSame( 1, $calls );

		// With the database there, the API is never asked.
		$this->built();
		$this->assertSame( 'US', $resolver->country( '203.0.113.9' ) );
		$this->assertSame( 1, $calls );

		// No key and no database: unknown.
		$this->assertSame( '', ( new Resolver( new CountryDb( $this->dir . '/none' ) ) )->country( '8.8.8.8' ) );
	}
}
