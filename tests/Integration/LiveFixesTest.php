<?php
/**
 * What the live test on a real host found (docs/live-test-plan.md, F1-F7).
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\ProtectionTabs;
use Classifence\Admin\SettingsPage;
use Classifence\Api\Client;
use Classifence\Connection;
use Classifence\Integrations\Elementor;
use Classifence\Log\Log;
use Classifence\Options;
use Classifence\Plugin;
use Classifence\Protection\Traps;

/**
 * Elementor's element cache, comments logged as applied, the daily usage
 * refresh, the trap default and the cloud areas.
 */
class LiveFixesTest extends TestCase {

	public function set_up() {
		parent::set_up();
		update_option( Options::OPTION, Options::defaults() );
		Plugin::instance()->options()->flush();
		delete_option( Elementor::CACHE_CLEARED_OPTION );
	}

	public function test_the_elementor_form_is_kept_out_of_elementors_cache() {
		$elementor = new Elementor( Plugin::instance() );
		$this->assertTrue( $elementor->is_dynamic( false, array( 'widgetType' => 'form' ) ), 'The form is rendered on every request.' );
		$this->assertFalse( $elementor->is_dynamic( false, array( 'widgetType' => 'heading' ) ) );
		$this->assertTrue( $elementor->is_dynamic( true, array( 'widgetType' => 'heading' ) ), 'Other elements keep Elementor\'s decision.' );
		$this->assertFalse( $elementor->is_dynamic( false, 'not an array' ) );

		$elementor->register();
		$this->assertNotFalse( has_filter( 'elementor/element/is_dynamic_content', array( $elementor, 'is_dynamic' ) ) );
	}

	public function test_elementors_cache_is_cleared_once_when_protection_starts() {
		$elementor = new Elementor( Plugin::instance() );
		$elementor->clear_cache_once();
		$this->assertFalse( get_option( Elementor::CACHE_CLEARED_OPTION ), 'Only for administrators.' );

		$this->as_admin();
		$elementor->clear_cache_once();
		$this->assertSame( '1', get_option( Elementor::CACHE_CLEARED_OPTION ), 'Without Elementor nothing breaks.' );

		Plugin::deactivate();
		$this->assertFalse( get_option( Elementor::CACHE_CLEARED_OPTION ), 'Forms cached while the plugin is off are cleared when it is back.' );
		Plugin::activate();

		$elementor->clear_cache_once();
		update_option( Options::OPTION, array_merge( Options::defaults(), array( 'protect_elementor' => false ) ) );
		Plugin::instance()->options()->flush();
		( new Elementor( Plugin::instance() ) )->register();
		$this->assertNotFalse( has_action( 'admin_init', array( Elementor::class, 'forget_cache_cleared' ) ) );
		Elementor::forget_cache_cleared();
		$this->assertFalse( get_option( Elementor::CACHE_CLEARED_OPTION ), 'The same for forms cached while Elementor is switched off.' );
	}

	public function test_a_trapped_comment_is_logged_as_spam() {
		global $wpdb;
		$server                    = $_SERVER;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REMOTE_ADDR']    = '198.51.100.' . wp_rand( 1, 254 );
		$post                      = self::factory()->post->create();
		$_POST                     = array(
			'comment_post_ID' => (string) $post,
			Traps::TIMESTAMP  => Traps::stamp( time() - 30 ),
			Traps::HONEYPOT   => 'https://spam.example',
		);
		$id                        = wp_new_comment(
			array(
				'comment_post_ID'      => $post,
				'comment_author'       => 'Bot',
				'comment_author_email' => 'bot@example.com',
				'comment_author_url'   => '',
				'comment_content'      => 'Nice post',
				'comment_type'         => 'comment',
			),
			true
		);
		$_POST                     = array();
		$_SERVER                   = $server;
		$this->assertSame( 'spam', get_comment( $id )->comment_approved );
		$this->assertSame( 'spam', $wpdb->get_var( $wpdb->prepare( 'SELECT action FROM %i ORDER BY id DESC LIMIT 1', Log::table() ) ), 'The log says what happened: Spam folder, not refused.' );
	}

	public function test_usage_is_refreshed_daily_and_kept_through_an_outage() {
		update_option( Options::KEY_OPTION, 'clf_live_fixture_key' );
		$this->answer = array( 200, $this->plan_json() );
		$this->assertTrue( Connection::refresh( new Client( 'clf_live_fixture_key' ) ) );
		$good = Connection::status();
		$this->assertTrue( $good['ok'] );

		$this->answer = array( 503, '{"error":{"code":"unavailable","message":"Down"}}' );
		$this->assertFalse( Connection::refresh( new Client( 'clf_live_fixture_key' ) ) );
		$this->assertSame( $good, Connection::status(), 'An outage does not turn the Connection tab red.' );

		$this->answer   = array( 200, $this->plan_json() );
		$this->requests = array();
		Plugin::instance()->daily();
		$this->assertNotEmpty(
			array_filter(
				$this->requests,
				static function ( $request ) {
					return false !== strpos( $request['url'], '/v1/plan' );
				}
			),
			'The daily task asks for the plan.'
		);
	}

	public function test_defaults_from_the_live_test() {
		$this->assertSame( 5, Options::defaults()['trap_min_seconds'] );
		$this->assertSame( array( 'register', 'comment', 'form' ), \Classifence\Areas::cloud_slugs() );
	}

	public function test_the_ai_tab_offers_no_login_or_lost_password() {
		$this->as_admin();
		( new ProtectionTabs( Plugin::instance()->options() ) )->register();
		$_GET['tab'] = 'cloud';
		ob_start();
		( new SettingsPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		remove_all_filters( 'classifence_settings_tabs' );
		$this->assertStringNotContainsString( 'cloud_disposable_areas][]" value="login"', $html );
		$this->assertStringContainsString( 'cloud_disposable_areas][]" value="register"', $html );
	}
}
