<?php
/**
 * Base class for integration tests.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Connection;
use Classifence\Options;
use Classifence\Plugin;

/**
 * A clean plugin state per test, and a fake Classifence API: no request leaves
 * the test site.
 */
abstract class TestCase extends \WP_UnitTestCase {

	/**
	 * Requests the fake API received: url and args.
	 *
	 * @var array<int, array{url: string, args: array<string, mixed>}>
	 */
	protected $requests = array();

	/**
	 * The fake API's next answer: status and body.
	 *
	 * @var array{0: int, 1: string}
	 */
	protected $answer = array( 200, '{}' );

	/**
	 * Reset the plugin's options and fake the HTTP API.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		delete_option( Options::OPTION );
		delete_option( Options::KEY_OPTION );
		delete_option( Connection::OPTION );
		delete_option( \Classifence\Routing\Profiles::OPTION );
		delete_option( \Classifence\Routing\Profiles::NOTIFIED_OPTION );
		delete_transient( \Classifence\Routing\Profiles::SOON_TRANSIENT );
		delete_option( \Classifence\Admin\Setup::PROGRESS_OPTION );
		delete_option( \Classifence\Admin\Setup::OPTION );
		// Most tests are about what a key does once the owner agreed;
		// ConsentTest withdraws it to test the agreement itself.
		\Classifence\Consent::record( 1, time() );
		Plugin::instance()->options()->flush();
		$this->requests = array();
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
	}

	/**
	 * Stop faking.
	 *
	 * @return void
	 */
	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'fake_http' ), 10 );
		parent::tear_down();
	}

	/**
	 * Answer every outgoing request from the test, never the network.
	 *
	 * @param false|array<string, mixed> $pre  Short-circuit value.
	 * @param array<string, mixed>       $args Request arguments.
	 * @param string                     $url  URL.
	 * @return array<string, mixed>
	 */
	public function fake_http( $pre, $args, $url ) {
		unset( $pre );
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);
		return array(
			'headers'  => array(),
			'body'     => $this->answer[1],
			'response' => array(
				'code'    => $this->answer[0],
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * A /v1/plan answer, shaped as the API contract says.
	 *
	 * @return string
	 */
	protected function plan_json() {
		$product                                = static function ( $tier, $quota, $used ) {
			return array(
				'tier'            => $tier,
				'source'          => 'free' === $tier ? 'free' : 'subscription',
				'rate_limit'      => array(
					'rps'   => 2,
					'burst' => 5,
				),
				'quota_per_month' => $quota,
				'used_this_month' => $used,
			);
		};
		$messages                               = $product( 'free', 100, 3 );
		$messages['ai']                         = array(
			'rate_limit'      => array(
				'rps'   => 0.2,
				'burst' => 2,
			),
			'features'        => array( 'spam_detection', 'ticket_classification', 'sender_insights', 'language_detection' ),
			'max_input_chars' => 1000,
			'profiles'        => array(
				'profiles'      => 0,
				'questions'     => 0,
				'context_chars' => 0,
				'text_chars'    => 0,
			),
		);
		$messages['ai_input_tokens_this_month'] = 6750;
		return (string) wp_json_encode(
			array(
				'products'   => array(
					'email'    => $product( 'free', 500, 12 ),
					'ip'       => $product( 'pro', 50000, 40 ),
					'messages' => $messages,
				),
				'period'     => array(
					'start' => '2026-12-01T00:00:00Z',
					'end'   => '2027-01-01T00:00:00Z',
				),
				'request_id' => 'req_fixture_plan',
			)
		);
	}

	/**
	 * Open a Classifence screen, where the setup dialog is drawn.
	 *
	 * @return void
	 */
	protected function on_our_screen() {
		( new \Classifence\Admin\Menu( Plugin::instance()->options() ) )->add_menu();
		set_current_screen( \Classifence\Admin\Menu::hook( \Classifence\Admin\DashboardPage::SLUG ) );
	}

	/**
	 * Sign in as a new administrator.
	 *
	 * @return int The user's ID.
	 */
	protected function as_admin() {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $id );
		return $id;
	}
}
