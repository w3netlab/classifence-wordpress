<?php
/**
 * The country database: look up, fetch from the API, install.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Brain\Monkey\Functions;
use Classifence\Country\CountryDb;
use Classifence\Country\Resolver;
use Classifence\Country\Updater;
use Classifence\Api\Client;
use Classifence\Tests\Fixtures\Db1Bin;

/**
 * A small IP2Location-shaped DB1 file in a temporary folder, and a faked API;
 * nothing is downloaded.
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

	/**
	 * Requests the fake API received: method => count.
	 *
	 * @var array<string, int>
	 */
	private $asked = array();

	/**
	 * What the fake API answers: status, the zip, and the ETag it claims.
	 *
	 * @var array{status: int, zip: string, etag: string}
	 */
	private $api = array(
		'status' => 200,
		'zip'    => '',
		'etag'   => '',
	);

	protected function set_up() {
		parent::set_up();
		$this->dir   = sys_get_temp_dir() . '/classifence-country-' . uniqid();
		$this->saved = array();
		$this->asked = array();
		mkdir( $this->dir );
		Functions\when( 'wp_mkdir_p' )->alias(
			static function ( $dir ) {
				return is_dir( $dir ) || mkdir( $dir, 0777, true );
			}
		);
		Functions\when( 'wp_delete_file' )->alias(
			static function ( $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		);
		Functions\when( 'wp_tempnam' )->alias(
			static function () {
				return (string) tempnam( sys_get_temp_dir(), 'db1' );
			}
		);
		Functions\when( 'wp_hash' )->alias(
			static function ( $data ) {
				return hash_hmac( 'md5', (string) $data, 'unit-test-salt' );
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
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->saved[ $name ] );
				return true;
			}
		);
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return $response['response']['code'];
			}
		);
		Functions\when( 'wp_remote_retrieve_header' )->alias(
			static function ( $response, $name ) {
				return isset( $response['headers'][ $name ] ) ? $response['headers'][ $name ] : '';
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return $response['body'];
			}
		);
		$this->api = array(
			'status' => 200,
			'zip'    => Db1Bin::zip(),
			'etag'   => '',
		);
		// The fake API: /info describes the file (free), the file's GET writes
		// the zip where asked (or the error when its status is not 200).
		Functions\when( 'wp_remote_request' )->alias(
			function ( $url, $args ) {
				$this->assertSame( 'GET', $args['method'], 'never a HEAD' );
				$this->assertSame( 'Bearer clf_live_fixture', $args['headers']['Authorization'] );
				$sha = hash( 'sha256', $this->api['zip'] );
				if ( 'https://api.example.test/v1/ip/country-database/info' === $url ) {
					$this->asked['info'] = ( isset( $this->asked['info'] ) ? $this->asked['info'] : 0 ) + 1;
					return array(
						'headers'  => array(),
						'body'     => '{"release":"2026-12-01","sha256":"' . $sha . '","bytes":' . strlen( $this->api['zip'] ) . ',"request_id":"req_1"}',
						'response' => array( 'code' => 200 ),
					);
				}
				$this->assertSame( 'https://api.example.test/v1/ip/country-database', $url );
				$this->asked['file'] = ( isset( $this->asked['file'] ) ? $this->asked['file'] : 0 ) + 1;
				$ok                  = 200 === $this->api['status'];
				file_put_contents( $args['filename'], $ok ? $this->api['zip'] : '{"error":{"code":"rate_limited","message":"rate limit exceeded"}}' );
				return array(
					'headers'  => $ok ? array(
						'etag'           => '"' . ( '' !== $this->api['etag'] ? $this->api['etag'] : $sha ) . '"',
						'x-data-release' => '2026-12-01',
					) : array(),
					'body'     => '',
					'response' => array( 'code' => $this->api['status'] ),
				);
			}
		);
	}

	protected function tear_down() {
		foreach ( array( $this->dir . '/.new', $this->dir ) as $dir ) {
			foreach ( (array) glob( $dir . '/{,.}*', GLOB_BRACE ) as $file ) {
				if ( is_file( (string) $file ) ) {
					unlink( (string) $file );
				}
			}
			if ( is_dir( $dir ) ) {
				rmdir( $dir );
			}
		}
		parent::tear_down();
	}

	/**
	 * An updater for the folder, with a fixture key.
	 *
	 * @return Updater
	 */
	private function updater() {
		return new Updater( $this->dir, new Client( 'clf_live_fixture', 'https://api.example.test' ) );
	}

	public function test_lookups_for_ipv4_and_ipv6_with_and_without_the_index() {
		foreach ( array( true, false ) as $index ) {
			Db1Bin::install( $this->dir, Db1Bin::bytes( '2026-12-01', null, null, $index ) );
			$db = new CountryDb( $this->dir );
			$this->assertTrue( $db->available() );
			$this->assertSame( '2026-12-01', $db->release() );
			foreach ( array(
				'1.0.0.0'                              => 'AU',
				'1.0.0.255'                            => 'AU',
				'1.0.1.0'                              => 'CN',
				'1.0.7.255'                            => 'CN',
				'1.0.8.0'                              => '',
				'8.8.8.8'                              => 'US',
				'49.36.10.20'                          => 'IN',
				'::ffff:49.36.10.20'                   => 'IN',
				'2002:3124:a14::1'                     => 'IN', // 6to4 carrying 49.36.10.20
				'2001:0:4136:e378:8000:63bf:cedb:f5eb' => 'IN', // Teredo carrying 49.36.10.20, inverted
				'2001:db8:1::5'                        => 'DE',
				'2401:4900:abcd::1'                    => 'IN',
				'2401:4901::'                          => '',
				'0.1.2.3'                              => '',
				'10.1.2.3'                             => '',
				'255.255.255.255'                      => '',
				'2402::1'                              => '',
				'not an ip'                            => '',
			) as $ip => $want ) {
				$this->assertSame( $want, $db->lookup( $ip ), $ip . ( $index ? ' with' : ' without' ) . ' the index' );
			}
		}
	}

	public function test_files_that_are_not_db1_are_not_used() {
		$good = Db1Bin::bytes();
		foreach ( array(
			'DB11'        => chr( 11 ) . chr( 8 ) . substr( $good, 2 ),
			'columns'     => chr( 1 ) . chr( 3 ) . substr( $good, 2 ),
			'month 13'    => substr( $good, 0, 3 ) . chr( 13 ) . substr( $good, 4 ),
			'IP2Proxy'    => substr( $good, 0, 29 ) . chr( 2 ) . substr( $good, 30 ),
			'truncated'   => substr( $good, 0, 2000 ),
			'header only' => substr( $good, 0, 40 ),
			'empty'       => '',
		) as $name => $bytes ) {
			file_put_contents( $this->dir . '/' . CountryDb::FILE, $bytes );
			clearstatcache();
			$db = new CountryDb( $this->dir );
			$this->assertFalse( $db->available(), $name );
			$this->assertSame( '', $db->lookup( '8.8.8.8' ), $name );
		}
		$this->assertFalse( ( new CountryDb( $this->dir . '/none' ) )->available() );
	}

	public function test_the_first_update_downloads_checks_and_installs_the_zip() {
		$updater = $this->updater();
		$now     = gmmktime( 3, 0, 0, 12, 8, 2026 );
		$this->assertTrue( $updater->due( $now ) );
		$meta = $updater->update( $now );
		$this->assertSame( '', $meta['error'] );
		$this->assertSame( '2026-12-01', $meta['release'] );
		$this->assertSame( hash( 'sha256', $this->api['zip'] ), $meta['sha256'] );
		$this->assertSame( 11, $meta['ipv4_rows'] );
		$this->assertSame( 5, $meta['ipv6_rows'] );
		$this->assertSame(
			array(
				'info' => 1,
				'file' => 1,
			),
			$this->asked
		);
		$this->assertSame( 'US', ( new CountryDb( $this->dir ) )->lookup( '8.8.8.8' ) );
		foreach ( array( CountryDb::FILE, CountryDb::LICENSE, 'README_LITE.TXT', 'index.php' ) as $file ) {
			$this->assertFileExists( $this->dir . '/' . $file );
		}
		$this->assertDirectoryDoesNotExist( $this->dir . '/.new' );
		$this->assertFalse( $updater->due( $now + 29 * DAY_IN_SECONDS ) );
		$this->assertTrue( $updater->due( $now + 30 * DAY_IN_SECONDS ) );
	}

	public function test_an_unchanged_file_is_only_checked_with_info() {
		$updater = $this->updater();
		$now     = gmmktime( 3, 0, 0, 12, 8, 2026 );
		$updater->update( $now );
		$meta = $updater->update( $now + 30 * DAY_IN_SECONDS );
		$this->assertSame( '', $meta['error'] );
		$this->assertSame( $now + 30 * DAY_IN_SECONDS, $meta['checked_at'] );
		$this->assertSame( $now, $meta['downloaded_at'] );
		$this->assertSame(
			array(
				'info' => 2,
				'file' => 1,
			),
			$this->asked
		);
	}

	public function test_a_bad_download_never_replaces_the_database() {
		$updater = $this->updater();
		$now     = gmmktime( 3, 0, 0, 12, 8, 2026 );
		$updater->update( $now );
		$new = Db1Bin::bytes( '2026-12-15' );
		foreach ( array(
			'checksum_mismatch'      => array(
				'zip'  => Db1Bin::zip( $new ),
				'etag' => str_repeat( 'a', 64 ),
			),
			'incomplete_zip'         => array(
				'zip'  => Db1Bin::zip( $new, false ),
				'etag' => '',
			),
			'not_a_country_database' => array(
				'zip'  => Db1Bin::zip( substr( $new, 0, 1000 ) ),
				'etag' => '',
			),
			'rate_limited'           => array(
				'zip'    => Db1Bin::zip( $new ),
				'etag'   => '',
				'status' => 429,
			),
		) as $error => $api ) {
			$this->api = array_merge(
				array(
					'status' => 200,
					'etag'   => '',
				),
				$api
			);
			$meta      = $updater->update( $now + 31 * DAY_IN_SECONDS );
			$this->assertSame( $error, $meta['error'], $error );
			$this->assertSame( '2026-12-01', ( new CountryDb( $this->dir ) )->release(), $error );
			$this->assertSame( 'US', ( new CountryDb( $this->dir ) )->lookup( '8.8.8.8' ), $error );
			$this->assertDirectoryDoesNotExist( $this->dir . '/.new', $error );
		}
		// A failure waits before the next try.
		$this->assertFalse( $updater->due( $now + 31 * DAY_IN_SECONDS + HOUR_IN_SECONDS ) );
		$this->assertTrue( $updater->due( $now + 32 * DAY_IN_SECONDS ) );
	}

	public function test_without_a_key_nothing_is_asked() {
		$updater = new Updater( $this->dir );
		$this->assertFalse( $updater->due( time() ) );
		$this->assertSame( 'no_key', $updater->update( time() )['error'] );
		$this->assertSame( array(), $this->asked );
	}

	public function test_the_db_ip_files_of_earlier_versions_are_removed() {
		file_put_contents( $this->dir . '/country-v4.bin', 'old' );
		file_put_contents( $this->dir . '/country-v6.bin', 'old' );
		$this->saved[ CountryDb::META_OPTION ] = array(
			'release'     => '2026-11',
			'ipv4_ranges' => 9,
			'built_at'    => 1,
		);
		$this->assertTrue( $this->updater()->remove_legacy() );
		$this->assertFileDoesNotExist( $this->dir . '/country-v4.bin' );
		$this->assertFileDoesNotExist( $this->dir . '/country-v6.bin' );
		$this->assertArrayNotHasKey( CountryDb::META_OPTION, $this->saved );
		$this->assertFalse( $this->updater()->remove_legacy() );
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
		// The address is never a cache key, only a salted hash of it.
		foreach ( array_keys( $this->transients ) as $key ) {
			$this->assertStringNotContainsString( '203.0.113.9', $key );
		}

		// With the database there, the API is never asked.
		Db1Bin::install( $this->dir );
		$this->assertSame( 'US', $resolver->country( '203.0.113.9' ) );
		$this->assertSame( 1, $calls );

		// No key and no database: unknown.
		$this->assertSame( '', ( new Resolver( new CountryDb( $this->dir . '/none' ) ) )->country( '8.8.8.8' ) );
	}
}
