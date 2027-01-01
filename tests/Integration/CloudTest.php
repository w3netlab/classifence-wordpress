<?php
/**
 * Classifence's checks and smart routing on a real site, against a fake API.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\SettingsPage;
use Classifence\Admin\SiteHealth;
use Classifence\Connection;
use Classifence\Integrations\ContactForm7;
use Classifence\Log\Log;
use Classifence\Options;
use Classifence\Plugin;
use Classifence\Protection\Traps;
use Classifence\Routing\Router;

/**
 * Spam comments to the Spam folder, disposable sign-ups refused, a contact
 * form message routed, and API problems shown, all with one request each.
 */
class CloudTest extends TestCase {

	/**
	 * Globals before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $saved = array();

	/**
	 * The components the fake API answers with: name => data.
	 *
	 * @var array<string, mixed>
	 */
	private $components = array();

	public function set_up() {
		parent::set_up();
		$this->saved               = array(
			'server' => $_SERVER,
			'post'   => $_POST,
		);
		$_SERVER['REMOTE_ADDR']    = '198.51.100.' . wp_rand( 1, 254 );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array();
		$this->components          = array();
		add_filter( 'comment_flood_filter', '__return_false' );
		update_option( Options::KEY_OPTION, 'clf_live_fixture_key' );
		delete_option( Connection::ISSUE_OPTION );
		Router::forget();
		$this->settings( array() );
	}

	public function tear_down() {
		$_SERVER = $this->saved['server'];
		$_POST   = $this->saved['post'];
		Router::forget();
		parent::tear_down();
	}

	/**
	 * Save settings.
	 *
	 * @param array<string, mixed> $values Settings over the defaults.
	 * @return void
	 */
	private function settings( array $values ) {
		update_option( Options::OPTION, array_merge( Options::defaults(), $values ) );
		Plugin::instance()->options()->flush();
	}

	/**
	 * Answer /v1/analyze from $this->components (status ok for each given),
	 * or with $this->answer when it is not a 200.
	 *
	 * @param false|array<string, mixed> $pre  Short-circuit value.
	 * @param array<string, mixed>       $args Request arguments.
	 * @param string                     $url  URL.
	 * @return array<string, mixed>
	 */
	public function fake_http( $pre, $args, $url ) {
		if ( false === strpos( $url, '/v1/analyze' ) || 200 !== $this->answer[0] ) {
			return parent::fake_http( $pre, $args, $url );
		}
		$data = array(
			'schema_version' => '2.0',
			'request_id'     => 'req_fixture',
			'status'         => 'complete',
			'http_status'    => 200,
			'error'          => null,
		);
		foreach ( array( 'disposable_email', 'spam', 'ticket', 'sender_insights', 'language', 'ip_location', 'custom' ) as $name ) {
			$data[ $name ] = array(
				'status'      => isset( $this->components[ $name ] ) ? 'ok' : 'not_requested',
				'data'        => isset( $this->components[ $name ] ) ? $this->components[ $name ] : null,
				'error'       => null,
				'skip_reason' => null,
			);
		}
		$this->answer = array( 200, (string) wp_json_encode( $data ) );
		return parent::fake_http( $pre, $args, $url );
	}

	/**
	 * The body of the last request to the API.
	 *
	 * @return array<string, mixed>
	 */
	private function last_request() {
		$last = end( $this->requests );
		return (array) json_decode( (string) $last['args']['body'], true );
	}

	/**
	 * The last log entry.
	 *
	 * @return array<string, mixed>
	 */
	private function last_log() {
		global $wpdb;
		return (array) $wpdb->get_row( 'SELECT * FROM ' . Log::table() . ' ORDER BY id DESC LIMIT 1', ARRAY_A );
	}

	/**
	 * A comment from the comment form.
	 *
	 * @param string $content The comment.
	 * @return int|false|\WP_Error
	 */
	private function comment( $content ) {
		$post_id = self::factory()->post->create();
		$_POST   = array(
			'comment_post_ID' => (string) $post_id,
			Traps::TIMESTAMP  => Traps::stamp( time() - 30 ),
			Traps::HONEYPOT   => '',
		);
		return wp_new_comment(
			array(
				'comment_post_ID'      => $post_id,
				'comment_author'       => 'A Reader',
				'comment_author_email' => 'reader@example.com',
				'comment_author_url'   => '',
				'comment_content'      => $content,
				'comment_type'         => 'comment',
			),
			true
		);
	}

	public function test_classifence_runs_after_every_check_on_the_site() {
		$ids = Plugin::instance()->pipeline()->check_ids();
		$this->assertSame( array( 'classifence', 'direct_post' ), array_slice( $ids, -2 ), 'Only the hold for comments sent without the form comes later.' );
	}

	public function test_an_ai_spam_comment_goes_to_spam_with_one_request() {
		$this->components = array(
			'disposable_email' => array(
				'verdict'    => 'clean',
				'disposable' => false,
				'domain'     => 'example.com',
			),
			'spam'             => array(
				'is_spam' => 1,
				'signals' => array( 'bulk_promotion' => 0.91 ),
			),
		);
		$id               = $this->comment( 'Cheap followers, visit now ' . wp_generate_password( 6, false ) );
		$this->assertSame( 'spam', get_comment( $id )->comment_approved );
		$this->assertCount( 1, $this->requests );
		$body = $this->last_request();
		$this->assertSame(
			array(
				'disposable_email' => true,
				'spam_detection'   => true,
			),
			$body['features']
		);
		$this->assertSame( 'reader@example.com', $body['email'] );
		$this->assertSame( 'Bearer clf_live_fixture_key', $this->requests[0]['args']['headers']['Authorization'] );
		$this->assertSame( 'ai_spam', $this->last_log()['reason'] );
		$this->assertSame( 'classifence', $this->last_log()['check_id'] );
	}

	public function test_bots_caught_locally_never_reach_the_api() {
		$post_id = self::factory()->post->create();
		$_POST   = array(
			'comment_post_ID' => (string) $post_id,
			Traps::HONEYPOT   => 'bot',
		);
		wp_new_comment(
			array(
				'comment_post_ID'      => $post_id,
				'comment_author'       => 'Bot',
				'comment_author_email' => 'bot@example.com',
				'comment_author_url'   => '',
				'comment_content'      => 'Spam',
				'comment_type'         => 'comment',
			),
			true
		);
		$this->assertSame( array(), $this->requests, 'No quota used on a trapped bot.' );
	}

	public function test_a_disposable_sign_up_is_refused_with_its_message() {
		$this->components = array(
			'disposable_email' => array(
				'verdict'    => 'disposable',
				'disposable' => true,
				'domain'     => 'mailinator.com',
			),
		);
		$errors           = apply_filters( 'registration_errors', new \WP_Error(), 'newbie', 'newbie@mailinator.com' );
		$this->assertSame( array( 'classifence_blocked' ), $errors->get_error_codes() );
		$this->assertStringContainsString( 'permanent email address', $errors->get_error_message() );
		$this->assertSame( array( 'disposable_email' => true ), $this->last_request()['features'] );
	}

	public function test_a_contact_form_message_is_routed_and_tagged() {
		$this->settings(
			array(
				'routing_enabled'   => true,
				'routing_addresses' => array( 'default' => array( 'billing' => 'accounts@example.com' ) ),
				'subject_tags'      => true,
			)
		);
		$this->components = array(
			'disposable_email' => array(
				'verdict'    => 'clean',
				'disposable' => false,
				'domain'     => 'example.com',
			),
			'spam'             => array(
				'is_spam' => 0,
				'signals' => array(),
			),
			'ticket'           => array(
				'team'        => 'billing',
				'urgent'      => true,
				'frustration' => 'frustrated',
				'churn_risk'  => false,
			),
			'language'         => array(
				'code'          => 'es',
				'name'          => 'Spanish',
				'determined_by' => 'model',
				'probability'   => 0.97,
			),
		);
		$verdict          = ( new \Classifence\Integrations\Custom( Plugin::instance() ) )->run(
			array(
				'email'   => 'asha@example.com',
				'subject' => 'Factura',
				'message' => 'Me cobraron dos veces, necesito el reembolso hoy.',
				'form'    => '12',
			)
		);
		$this->assertTrue( $verdict['allowed'] );
		$body = $this->last_request();
		$this->assertTrue( $body['features']['ticket_classification'] );
		$this->assertTrue( $body['features']['language_detection'] );

		$cf7  = new ContactForm7( Plugin::instance() );
		$main = new class() {
			public function name() {
				return 'mail';
			}
		};
		$copy = new class() {
			public function name() {
				return 'mail_2';
			}
		};
		$mail = $cf7->route_mail(
			array(
				'recipient' => 'owner@example.com',
				'subject'   => 'New message',
			),
			null,
			$main
		);
		$this->assertSame( 'owner@example.com, accounts@example.com', $mail['recipient'] );
		$this->assertSame( '[Billing · Urgent · ES] New message', $mail['subject'] );
		$this->assertSame(
			array(
				'recipient' => 'asha@example.com',
				'subject'   => 'Thanks',
			),
			$cf7->route_mail(
				array(
					'recipient' => 'asha@example.com',
					'subject'   => 'Thanks',
				),
				null,
				$copy
			),
			'The copy to the visitor is left alone.'
		);
	}

	public function test_the_form_profile_is_sent() {
		update_option(
			\Classifence\Routing\Profiles::OPTION,
			array(
				'fetched_at' => time(),
				'profiles'   => array(
					'default' => array(
						'id'          => 'default',
						'name'        => 'default',
						'version'     => 0,
						'default'     => true,
						'key_profile' => true,
						'usable'      => true,
						'teams'       => array(),
					),
					'p-sales' => array(
						'id'          => 'p-sales',
						'name'        => 'sales-inbox',
						'version'     => 2,
						'default'     => false,
						'key_profile' => false,
						'usable'      => true,
						'teams'       => array(),
					),
				),
			)
		);
		$this->settings( array( 'form_profile_map' => array( 'custom:quote' => 'p-sales' ) ) );
		$this->components = array(
			'spam' => array(
				'is_spam' => 0,
				'signals' => array(),
			),
		);
		classifence_check(
			array(
				'message' => 'A supplier offer.',
				'form'    => 'quote',
			)
		);
		$this->assertSame( 'sales-inbox', $this->last_request()['profile'] );
	}

	public function test_a_used_up_quota_lets_visitors_through_and_tells_the_owner() {
		$this->answer = array( 429, '{"status":"failed","http_status":429,"error":{"code":"quota_exceeded","message":"Messages quota used.","http_status":429}}' );
		$id           = $this->comment( 'A normal comment ' . wp_generate_password( 6, false ) );
		$this->assertNotSame( 'spam', get_comment( $id )->comment_approved );
		$this->assertSame( 'quota_exceeded', Connection::recent_issue()['code'] );

		$health = ( new SiteHealth( Plugin::instance()->options() ) )->test_connection();
		$this->assertSame( 'recommended', $health['status'] );
		$this->assertStringContainsString( 'checks are used up', $health['description'] );

		$this->as_admin();
		$_GET['tab'] = 'connection';
		ob_start();
		( new SettingsPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		$this->assertStringContainsString( 'A problem while checking visitors', $html );
	}

	public function test_the_ai_and_email_tab_renders() {
		$this->as_admin();
		( new \Classifence\Admin\ProtectionTabs( Plugin::instance()->options() ) )->register();
		$_GET['tab'] = 'cloud';
		ob_start();
		( new SettingsPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		remove_all_filters( 'classifence_settings_tabs' );
		foreach ( array( '[cloud_disposable]', '[cloud_check_dns]', '[cloud_block_relays]', '[cloud_spam]', '[routing_enabled]', '[routing_addresses][default][billing]', '[subject_tags]', 'Fetch profiles', 'value="cloud"' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html, $needle );
		}
	}

	public function test_without_a_key_nothing_is_sent() {
		delete_option( Options::KEY_OPTION );
		$this->comment( 'Hello ' . wp_generate_password( 6, false ) );
		$this->assertSame( array(), $this->requests );
	}
}
