<?php
/**
 * Classifence's checks and smart routing.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Brain\Monkey\Functions;
use Classifence\Api\Client;
use Classifence\Api\Response;
use Classifence\Checks\ClassifenceCheck;
use Classifence\Options;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Routing\Router;

/**
 * What is asked, how the answer becomes a decision, and where mail goes.
 * Answers are shaped as the API contract (docs/api-contract) says.
 */
class CloudTest extends TestCase {

	/**
	 * Options written (issues recorded).
	 *
	 * @var array<string, mixed>
	 */
	private $written = array();

	protected function set_up() {
		parent::set_up();
		Router::forget();
		$this->written = array();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->written[ $name ] = $value;
				return true;
			}
		);
	}

	/**
	 * Settings with some values set.
	 *
	 * @param array<string, mixed> $values Settings.
	 * @return Options
	 */
	private function options( array $values = array() ) {
		$stored = array_merge( Options::defaults(), $values );
		Functions\when( 'get_option' )->alias(
			function ( $name, $fallback = false ) use ( $stored ) {
				if ( Options::OPTION === $name ) {
					return $stored;
				}
				return array_key_exists( $name, $this->written ) ? $this->written[ $name ] : $fallback;
			}
		);
		return new Options();
	}

	/**
	 * A submission.
	 *
	 * @param array<string, mixed> $fields Fields over the defaults.
	 * @return Submission
	 */
	private function submission( array $fields = array() ) {
		return new Submission(
			array_merge(
				array(
					'area'        => 'form',
					'integration' => 'cf7',
					'form_id'     => '12',
					'email'       => 'asha@example.com',
					'subject'     => 'Order',
					'message'     => 'Where is my order 1234?',
				),
				$fields
			)
		);
	}

	/**
	 * An analysis answer with the given components.
	 *
	 * @param array<string, mixed> $components name => data (status ok), or a full component.
	 * @return Response
	 */
	private function answer( array $components ) {
		$data = array(
			'schema_version' => '2.0',
			'request_id'     => 'req_fixture',
			'status'         => 'complete',
			'http_status'    => 200,
			'error'          => null,
		);
		foreach ( array( 'disposable_email', 'spam', 'ticket', 'sender_insights', 'language', 'ip_location', 'custom' ) as $name ) {
			$data[ $name ] = array(
				'status'      => 'not_requested',
				'data'        => null,
				'error'       => null,
				'skip_reason' => null,
			);
		}
		foreach ( $components as $name => $value ) {
			$data[ $name ] = isset( $value['status'] ) ? $value : array(
				'status'      => 'ok',
				'data'        => $value,
				'error'       => null,
				'skip_reason' => null,
			);
		}
		return new Response( 200, $data );
	}

	/**
	 * The check, without a client (request() and verdict() need none).
	 *
	 * @param Options $options Settings.
	 * @return ClassifenceCheck
	 */
	private function check( Options $options ) {
		return new ClassifenceCheck( $options, null );
	}

	public function test_only_the_parts_switched_on_for_the_area_are_asked() {
		$check = $this->check( $this->options() );
		$this->assertSame(
			array(
				'features' => array(
					'disposable_email' => true,
					'spam_detection'   => true,
				),
				'email'    => 'asha@example.com',
				'message'  => array(
					'text'    => 'Where is my order 1234?',
					'subject' => 'Order',
				),
			),
			$check->request( $this->submission() )
		);

		// Registration: an email but no message.
		$this->assertSame(
			array(
				'features' => array( 'disposable_email' => true ),
				'email'    => 'asha@example.com',
			),
			$check->request(
				$this->submission(
					array(
						'area'    => 'register',
						'message' => '',
					)
				)
			)
		);

		// Login and lost password are never sent; nothing switched on, nothing sent.
		$this->assertNull( $check->request( $this->submission( array( 'area' => 'login' ) ) ) );
		$this->assertNull(
			$this->check(
				$this->options(
					array(
						'cloud_disposable' => false,
						'cloud_spam'       => false,
					)
				)
			)->request( $this->submission() )
		);
		$this->assertNull(
			$check->request(
				$this->submission(
					array(
						'email'   => 'not an email',
						'message' => '',
					)
				)
			)
		);
	}

	public function test_dns_routing_and_profiles_are_added_when_on() {
		$check = $this->check(
			$this->options(
				array(
					'cloud_check_dns' => true,
					'subject_tags'    => true,
					'profile_default' => 'support-desk',
					'form_profiles'   => "cf7:12 = sales-inbox\nwpforms:* = web-leads",
				)
			)
		);
		$body  = $check->request( $this->submission() );
		$this->assertSame( array( 'check_dns' => true ), $body['options'] );
		$this->assertTrue( $body['features']['ticket_classification'] );
		$this->assertTrue( $body['features']['language_detection'] );
		$this->assertSame( 'sales-inbox', $body['profile'] );
		$this->assertSame(
			'web-leads',
			$check->profile_for(
				$this->submission(
					array(
						'integration' => 'wpforms',
						'form_id'     => '99',
					)
				)
			)
		);
		$this->assertSame( 'support-desk', $check->profile_for( $this->submission( array( 'integration' => 'fluentforms' ) ) ) );
		$this->assertArrayNotHasKey(
			'profile',
			$check->request(
				$this->submission(
					array(
						'area'    => 'register',
						'message' => '',
					)
				)
			),
			'No profile without a message.'
		);
	}

	public function test_a_disposable_or_undeliverable_address_is_refused_with_its_own_message() {
		$check   = $this->check( $this->options() );
		$verdict = $check->verdict(
			$this->submission(),
			array(),
			$this->answer(
				array(
					'disposable_email' => array(
						'verdict'    => 'disposable',
						'disposable' => true,
						'domain'     => 'mailinator.com',
					),
				)
			)
		);
		$this->assertSame( Verdict::BLOCK, $verdict->action );
		$this->assertSame( 'disposable_email', $verdict->reason );
		$this->assertStringContainsString( 'permanent email address', $verdict->message );
		$this->assertSame( 'mailinator.com', $verdict->details['domain'] );

		$undeliverable = $check->verdict(
			$this->submission(),
			array(),
			$this->answer(
				array(
					'disposable_email' => array(
						'verdict'    => 'undeliverable',
						'disposable' => false,
						'domain'     => 'no-mx.example',
					),
				)
			)
		);
		$this->assertSame( 'undeliverable_email', $undeliverable->reason );
		$this->assertStringContainsString( 'cannot receive mail', $undeliverable->message, 'A typo in the domain is not called a temporary inbox.' );
	}

	public function test_login_and_lost_password_are_never_sent_whatever_is_stored() {
		$check = $this->check(
			$this->options(
				array(
					'cloud_disposable_areas' => array( 'login', 'lost_password', 'register' ),
					'cloud_spam_areas'       => array( 'login', 'lost_password', 'comment' ),
				)
			)
		);
		$this->assertNull( $check->request( $this->submission( array( 'area' => 'login' ) ) ) );
		$this->assertNull( $check->request( $this->submission( array( 'area' => 'lost_password' ) ) ) );
		$this->assertNotNull( $check->request( $this->submission( array( 'area' => 'register' ) ) ) );

		$clean = Options::sanitize_fields(
			array(
				'cloud_disposable_areas' => array( 'login', 'register', 'lost_password', 'form' ),
				'cloud_spam_areas'       => array( 'lost_password', 'comment' ),
			),
			array( 'cloud_disposable_areas', 'cloud_spam_areas' )
		);
		$this->assertSame( array( 'register', 'form' ), $clean['cloud_disposable_areas'] );
		$this->assertSame( array( 'comment' ), $clean['cloud_spam_areas'] );
	}

	public function test_spam_is_marked_spam_and_clean_mail_is_remembered_for_routing() {
		$check = $this->check(
			$this->options(
				array(
					'routing_enabled' => true,
					'routing_rules'   => 'billing = accounts@example.com',
				)
			)
		);
		$body  = $check->request( $this->submission() );
		$spam  = $check->verdict(
			$this->submission(),
			$body,
			$this->answer(
				array(
					'spam' => array(
						'is_spam' => 1,
						'signals' => array( 'scam' => 0.93 ),
					),
				)
			)
		);
		$this->assertSame( Verdict::SPAM, $spam->action );
		$this->assertSame( 'ai_spam', $spam->reason );
		$this->assertSame( array( 'scam' => 0.93 ), $spam->details['signals'] );
		$this->assertNull( Router::current(), 'Spam is never routed.' );

		$clean = $check->verdict(
			$this->submission(),
			$body,
			$this->answer(
				array(
					'spam'     => array(
						'is_spam' => 0,
						'signals' => array(),
					),
					'ticket'   => array(
						'team'        => 'billing',
						'urgent'      => true,
						'frustration' => 'calm',
						'churn_risk'  => false,
					),
					'language' => array(
						'code'          => 'es',
						'name'          => 'Spanish',
						'determined_by' => 'model',
						'probability'   => 0.98,
					),
				)
			)
		);
		$this->assertNull( $clean );
		$this->assertSame(
			array(
				'team'     => 'billing',
				'urgent'   => true,
				'language' => 'es',
				'email'    => 'asha@example.com',
			),
			Router::current()
		);
	}

	public function test_spam_detection_off_for_the_area_does_not_refuse() {
		$check = $this->check( $this->options( array( 'cloud_spam_areas' => array( 'comment' ) ) ) );
		$this->assertNull(
			$check->verdict(
				$this->submission(),
				array(),
				$this->answer(
					array(
						'spam' => array(
							'is_spam' => 1,
							'signals' => array(),
						),
					)
				)
			)
		);
	}

	public function test_plan_problems_are_recorded() {
		$check = $this->check( $this->options() );
		$check->verdict(
			$this->submission(),
			array(),
			$this->answer(
				array(
					'custom' => array(
						'status'      => 'skipped',
						'data'        => null,
						'error'       => null,
						'skip_reason' => 'plan_required',
					),
				)
			)
		);
		$this->assertSame( 'plan_required', $this->written['classifence_api_issue']['code'] );
	}

	public function test_an_unanswered_request_lets_the_visitor_through_and_is_recorded() {
		Functions\when( 'wp_remote_request' )->justReturn(
			array(
				'response' => array( 'code' => 429 ),
				'body'     => '{"status":"failed","http_status":429,"error":{"code":"quota_exceeded","message":"Messages quota used.","http_status":429}}',
			)
		);
		$check = new ClassifenceCheck( $this->options(), new Client( 'clf_live_fixture', 'https://api.example.test' ) );
		$this->assertNull( $check->inspect( $this->submission() ) );
		$this->assertSame( 'quota_exceeded', $this->written['classifence_api_issue']['code'] );

		$this->assertNull( ( new ClassifenceCheck( $this->options(), null ) )->inspect( $this->submission() ), 'No key: nothing asked.' );
	}

	public function test_routing() {
		$router = new Router(
			$this->options(
				array(
					'routing_enabled' => true,
					'routing_rules'   => "billing = accounts@example.com, finance@example.com\ntechnical = support@example.com",
					'subject_tags'    => true,
				)
			)
		);
		$this->assertSame( array( 'owner@example.com' ), $router->route( array( 'owner@example.com' ) ), 'Nothing remembered: unchanged.' );
		$this->assertSame( 'New message', $router->tag( 'New message' ) );

		Router::remember( 'billing', true, 'es', 'Asha@Example.com' );
		$this->assertSame( array( 'owner@example.com', 'accounts@example.com', 'finance@example.com' ), $router->route( array( 'owner@example.com' ) ) );
		$this->assertSame( 'owner@example.com, accounts@example.com, finance@example.com', $router->route_string( 'owner@example.com' ) );
		$this->assertSame( '[Billing · Urgent · ES] New message', $router->tag( 'New message' ) );
		$this->assertSame( array( 'asha@example.com' ), $router->route( array( 'asha@example.com' ) ), 'A copy to the visitor is left alone.' );
		$this->assertTrue( Router::is_to_visitor( array( 'ASHA@example.com' ) ) );

		Router::remember( 'sales', false, 'und', 'asha@example.com' );
		$this->assertSame( array( 'owner@example.com' ), $router->route( array( 'owner@example.com' ) ), 'No line for the team.' );
		$this->assertSame( '[Sales] New message', $router->tag( 'New message' ) );

		$replace = new Router(
			$this->options(
				array(
					'routing_enabled' => true,
					'routing_mode'    => 'replace',
					'routing_rules'   => 'sales = sales@example.com',
				)
			)
		);
		$this->assertSame( array( 'sales@example.com' ), $replace->route( array( 'owner@example.com' ) ) );
		$this->assertSame( 'New message', $replace->tag( 'New message' ), 'Tags are off.' );

		Router::remember( '', false, 'en', 'asha@example.com' );
		$this->assertSame( array( 'owner@example.com' ), $replace->route( array( 'owner@example.com' ) ), 'No team.' );
	}

	public function test_profile_and_routing_settings_are_checked() {
		$clean = Options::sanitize_fields(
			array(
				'profile_default' => 'Support-Desk',
				'form_profiles'   => "cf7:12 = Sales-Inbox\nnonsense\nwpforms:* = web leads\nfluentforms:3=ok",
				'routing_rules'   => "Billing = a@example.com, not-an-email, b@example.com\nbad team! = c@example.com\nsales = nobody",
			),
			array( 'profile_default', 'form_profiles', 'routing_rules' )
		);
		$this->assertSame( 'support-desk', $clean['profile_default'] );
		$this->assertSame( "cf7:12 = sales-inbox\nfluentforms:3 = ok", $clean['form_profiles'] );
		$this->assertSame( 'billing = a@example.com, b@example.com', $clean['routing_rules'] );
		$this->assertSame( '', Options::sanitize_fields( array( 'profile_default' => '-bad' ), array( 'profile_default' ) )['profile_default'] );
	}
}
