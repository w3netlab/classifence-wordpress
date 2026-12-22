<?php
/**
 * The API key and the connection test.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\SettingsPage;
use Classifence\Connection;
use Classifence\Options;
use Classifence\Plugin;

/**
 * Saving, testing and removing the key, against the fake API.
 */
class ConnectionTest extends TestCase {

	const KEY = 'clf_live_fixtureFixtureFixtureFixtureFixtureFixtur_abc123';

	/**
	 * The settings page.
	 *
	 * @return SettingsPage
	 */
	private function page() {
		return new SettingsPage( Plugin::instance()->options() );
	}

	public function test_saving_a_key_tests_it_and_remembers_the_plan() {
		$this->as_admin();
		$this->answer = array( 200, $this->plan_json() );

		$this->assertSame( 'key_saved', $this->page()->save_key( '  ' . self::KEY . "\n" ) );

		$this->assertSame( self::KEY, get_option( Options::KEY_OPTION ) );
		$this->assertSame( 'settings', Plugin::instance()->options()->api_key_source() );
		// The key is never autoloaded on every page.
		global $wpdb;
		$this->assertContains( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Options::KEY_OPTION ) ), array( 'no', 'off' ) );

		$this->assertCount( 2, $this->requests, 'The plan, then the profiles the key can use.' );
		$this->assertSame( 'https://api.classifence.com/v1/plan', $this->requests[0]['url'] );
		$this->assertSame( 'https://api.classifence.com/v1/profiles', $this->requests[1]['url'] );
		$this->assertSame( 'Bearer ' . self::KEY, $this->requests[0]['args']['headers']['Authorization'] );

		$status = Connection::status();
		$this->assertTrue( $status['ok'] );
		$this->assertSame( 'free', $status['products']['email']['tier'] );
		$this->assertSame( 500, $status['products']['email']['quota'] );
		$this->assertSame( 12, $status['products']['email']['used'] );
		$this->assertSame( 'pro', $status['products']['ip']['tier'] );
		$this->assertContains( 'spam_detection', $status['products']['messages']['features'] );
		// The remembered outcome never holds the key.
		$this->assertStringNotContainsString( self::KEY, (string) wp_json_encode( $status ) );
	}

	public function test_a_refused_key_is_remembered_as_refused() {
		$this->as_admin();
		$this->answer = array( 401, '{"schema_version":"2.0","request_id":"req_x","status":"failed","http_status":401,"error":{"code":"unauthorized","message":"Invalid API key.","http_status":401}}' );
		$this->page()->save_key( self::KEY );
		$status = Connection::status();
		$this->assertFalse( $status['ok'] );
		$this->assertSame( 'unauthorized', $status['error_code'] );
		$this->assertSame( 'req_x', $status['request_id'] );
	}

	public function test_a_warning_and_a_pause_end_with_what_caused_them() {
		$client = new \Classifence\Api\Client( self::KEY );
		$pause  = \Classifence\Stats\Visitors::PAUSE_OPTION;

		// A failed test proves nothing.
		Connection::record_issue( 'unauthorized', 'Refused.' );
		update_option( $pause, time() + DAY_IN_SECONDS );
		$this->answer = array( 503, '{}' );
		Connection::test( $client );
		$this->assertSame( 'unauthorized', Connection::recent_issue()['code'] );
		$this->assertNotFalse( get_option( $pause ) );

		$this->answer = array( 200, $this->plan_json() );
		Connection::test( $client );
		$this->assertSame( array(), Connection::recent_issue() );
		$this->assertFalse( get_option( $pause ), 'There are lookups left.' );

		// The daily refresh ends only what it can judge.
		Connection::record_issue( 'unavailable', 'No answer.' );
		Connection::refresh( $client );
		$this->assertSame( 'unavailable', Connection::recent_issue()['code'] );

		// Used-up checks stay a warning until there are some again.
		$plan = json_decode( $this->plan_json(), true );

		$plan['products']['messages']['used_this_month'] = $plan['products']['messages']['quota_per_month'];
		$plan['products']['ip']['used_this_month']       = $plan['products']['ip']['quota_per_month'];
		Connection::record_issue( 'quota_exceeded', 'Used up.' );
		update_option( $pause, time() + DAY_IN_SECONDS );
		$this->answer = array( 200, (string) wp_json_encode( $plan ) );
		Connection::test( $client );
		$this->assertSame( 'quota_exceeded', Connection::recent_issue()['code'] );
		$this->assertNotFalse( get_option( $pause ) );
		$this->answer = array( 200, $this->plan_json() );
		Connection::refresh( $client );
		$this->assertSame( array(), Connection::recent_issue(), 'An upgrade is noticed by the daily refresh.' );
		$this->assertFalse( get_option( $pause ) );
	}

	public function test_something_that_is_not_a_key_is_not_saved_or_sent() {
		$this->as_admin();
		$this->assertSame( 'key_invalid', $this->page()->save_key( 'not a key' ) );
		$this->assertFalse( get_option( Options::KEY_OPTION ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_removing_the_key_forgets_the_plan() {
		$this->as_admin();
		$this->answer = array( 200, $this->plan_json() );
		$this->page()->save_key( self::KEY );
		$this->assertSame( 'key_removed', $this->page()->remove_key() );
		$this->assertFalse( get_option( Options::KEY_OPTION ) );
		$this->assertSame( array(), Connection::status() );
		$this->assertSame( 'none', Plugin::instance()->options()->api_key_source() );
	}

	public function test_the_connection_tab_shows_the_plan_never_the_key() {
		$this->as_admin();
		$this->answer = array( 200, $this->plan_json() );
		$this->page()->save_key( self::KEY );

		$_GET['tab'] = 'connection';
		ob_start();
		$this->page()->render();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );

		$this->assertStringContainsString( 'Connected.', $html );
		$this->assertStringContainsString( 'Test connection', $html );
		$this->assertStringContainsString( 'Remove the key', $html );
		$this->assertStringContainsString( 'clf_live_••••••••c123', $html );
		$this->assertStringNotContainsString( self::KEY, $html );
	}

	public function test_an_unreachable_api_is_explained() {
		$this->as_admin();
		remove_filter( 'pre_http_request', array( $this, 'fake_http' ), 10 );
		add_filter(
			'pre_http_request',
			static function () {
				return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
			}
		);
		$this->page()->save_key( self::KEY );
		$status = Connection::status();
		$this->assertSame( 'unavailable', $status['error_code'] );
		$this->assertStringContainsString( 'could not be reached', SettingsPage::error_text( 'unavailable', '' ) );
	}
}
