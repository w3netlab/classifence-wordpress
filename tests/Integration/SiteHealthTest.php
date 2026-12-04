<?php
/**
 * Site Health tests.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\SiteHealth;
use Classifence\Connection;
use Classifence\Options;
use Classifence\Plugin;

/**
 * The connection and proxy tests, and the Info section.
 */
class SiteHealthTest extends TestCase {

	/**
	 * $_SERVER before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $server = array();

	public function set_up() {
		parent::set_up();
		$this->server = $_SERVER;
	}

	public function tear_down() {
		$_SERVER = $this->server;
		parent::tear_down();
	}

	/**
	 * The tests.
	 *
	 * @return SiteHealth
	 */
	private function health() {
		return new SiteHealth( Plugin::instance()->options() );
	}

	public function test_the_tests_are_registered() {
		$tests = apply_filters( 'site_status_tests', array( 'direct' => array() ) );
		$this->assertArrayHasKey( 'classifence_connection', $tests['direct'] );
		$this->assertArrayHasKey( 'classifence_proxy', $tests['direct'] );
	}

	public function test_connection_states() {
		$this->assertSame( 'recommended', $this->health()->test_connection()['status'] );

		update_option( Options::KEY_OPTION, 'clf_live_fixture_key' );
		$this->assertStringContainsString( 'not been tested', $this->health()->test_connection()['label'] );

		update_option(
			Connection::OPTION,
			array(
				'ok'         => true,
				'checked_at' => time(),
			)
		);
		$this->assertSame( 'good', $this->health()->test_connection()['status'] );

		update_option(
			Connection::OPTION,
			array(
				'ok'            => false,
				'checked_at'    => time(),
				'error_code'    => 'unauthorized',
				'error_message' => 'Invalid API key.',
			)
		);
		$this->assertSame( 'critical', $this->health()->test_connection()['status'] );
	}

	public function test_proxy_advice() {
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'] );
		$this->assertSame( 'good', $this->health()->test_proxy()['status'] );

		$_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.1';
		$result                           = $this->health()->test_proxy();
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'Cloudflare', $result['label'] );

		update_option(
			Options::OPTION,
			array(
				'_tab'       => 'general',
				'proxy_mode' => 'cloudflare',
			)
		);
		$this->assertSame( 'good', $this->health()->test_proxy()['status'] );
	}

	public function test_the_info_section_never_shows_the_key() {
		update_option( Options::KEY_OPTION, 'clf_live_secret_fixture_value' );
		$info = $this->health()->add_info( array() );
		$this->assertSame( 'settings', $info['classifence']['fields']['key']['value'] );
		$this->assertStringNotContainsString( 'secret_fixture', (string) wp_json_encode( $info ) );
	}
}
