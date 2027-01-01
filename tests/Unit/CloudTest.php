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
use Classifence\Routing\Profiles;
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
	 * Profiles as GET /v1/profiles listed them: Default, the key's own
	 * (sales-inbox), and one the plan no longer covers (old-desk).
	 *
	 * @return void
	 */
	private function profiles() {
		$profile                           = static function ( $id, $name, $key, $usable, array $teams ) {
			return array(
				'id'          => $id,
				'name'        => $name,
				'version'     => 1,
				'default'     => 'default' === $id,
				'key_profile' => $key,
				'usable'      => $usable,
				'teams'       => array_fill_keys( $teams, '' ),
			);
		};
		$this->written[ Profiles::OPTION ] = array(
			'fetched_at' => 1,
			'allowed'    => true,
			'limit'      => 3,
			'profiles'   => array(
				'default' => $profile( 'default', 'default', false, true, array( 'billing', 'sales' ) ),
				'p-sales' => $profile( 'p-sales', 'sales-inbox', true, true, array( 'quotes', 'orders' ) ),
				'p-old'   => $profile( 'p-old', 'old-desk', false, false, array( 'billing' ) ),
			),
		);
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
		// The DNS check and subject tags (on by default) are covered by their own tests.
		$check = $this->check(
			$this->options(
				array(
					'cloud_check_dns' => false,
					'subject_tags'    => false,
				)
			)
		);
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
						'subject_tags'     => false,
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
		$this->profiles();
		$check = $this->check(
			$this->options(
				array(
					'cloud_check_dns'  => true,
					'subject_tags'     => true,
					'form_profile_map' => array(
						'cf7:12'        => 'p-sales',
						'wpforms:99'    => 'default',
						'fluentforms:3' => 'p-old',
						'forminator:5'  => 'p-gone',
					),
				)
			)
		);
		$body  = $check->request( $this->submission() );
		$this->assertSame( array( 'check_dns' => true ), $body['options'] );
		$this->assertTrue( $body['features']['ticket_classification'] );
		$this->assertTrue( $body['features']['language_detection'] );
		$this->assertSame( 'sales-inbox', $body['profile'], 'The mapped ID is sent by its current name.' );
		$form = function ( $integration, $id ) {
			return $this->submission(
				array(
					'integration' => $integration,
					'form_id'     => $id,
				)
			);
		};
		$this->assertSame(
			array(
				'id'      => 'default',
				'name'    => 'default',
				'missing' => '',
			),
			$check->profile_for( $form( 'wpforms', '99' ) )
		);
		$this->assertSame(
			array(
				'id'      => 'default',
				'name'    => 'default',
				'missing' => 'p-old',
			),
			$check->profile_for( $form( 'fluentforms', '3' ) ),
			'Not in the plan: Default.'
		);
		$this->assertSame( 'p-gone', $check->profile_for( $form( 'forminator', '5' ) )['missing'], 'Deleted: Default.' );
		$this->assertSame(
			array(
				'id'      => 'p-sales',
				'name'    => '',
				'missing' => '',
			),
			$check->profile_for( $form( 'elementor', 'abc' ) ),
			'Unmapped: the key\'s own, sent as no profile.'
		);
		$this->assertArrayNotHasKey( 'profile', $check->request( $form( 'elementor', 'abc' ) ) );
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

	public function test_a_relay_address_is_refused_only_when_the_owner_chose_to() {
		$relay = array(
			'disposable_email' => array(
				'verdict'    => 'clean',
				'disposable' => false,
				'domain'     => 'mozmail.com',
				'relay'      => array(
					'status'  => 'found',
					'service' => 'Firefox Relay',
				),
			),
		);
		$this->assertNull( $this->check( $this->options() )->verdict( $this->submission(), array(), $this->answer( $relay ) ), 'Off by default.' );

		$strict  = $this->check( $this->options( array( 'cloud_block_relays' => true ) ) );
		$verdict = $strict->verdict( $this->submission(), array(), $this->answer( $relay ) );
		$this->assertSame( Verdict::BLOCK, $verdict->action );
		$this->assertSame( 'relay_email', $verdict->reason );
		$this->assertStringContainsString( 'your own email address', $verdict->message );
		$this->assertSame( 'Firefox Relay', $verdict->details['relay'] );
		$this->assertSame( 'mozmail.com', $verdict->details['domain'] );

		// No relay, a plan without relay detection, an API that does not say, and a disposable address keep their own answers.
		$none     = array(
			'status'  => 'none',
			'service' => null,
		);
		$unpaid   = array( 'status' => 'plan_required' ) + $none;
		$silences = array( array( 'relay' => $none ), array( 'relay' => $unpaid ), array() );
		foreach ( $silences as $field ) {
			$clean = array(
				'disposable_email' => array(
					'verdict'    => 'clean',
					'disposable' => false,
					'domain'     => 'example.org',
				) + $field,
			);
			$this->assertNull( $strict->verdict( $this->submission(), array(), $this->answer( $clean ) ) );
		}
		$relay['disposable_email']['verdict']    = 'disposable';
		$relay['disposable_email']['disposable'] = true;
		$this->assertSame( 'disposable_email', $strict->verdict( $this->submission(), array(), $this->answer( $relay ) )->reason );
	}

	public function test_login_and_lost_password_are_never_sent_whatever_is_stored() {
		$check = $this->check(
			$this->options(
				array(
					'cloud_disposable_areas' => array( 'login', 'lost_password', 'register' ),
				)
			)
		);
		$this->assertNull( $check->request( $this->submission( array( 'area' => 'login' ) ) ) );
		$this->assertNull( $check->request( $this->submission( array( 'area' => 'lost_password' ) ) ) );
		$this->assertNotNull( $check->request( $this->submission( array( 'area' => 'register' ) ) ) );

		$clean = Options::sanitize_fields(
			array(
				'cloud_disposable_areas' => array( 'login', 'register', 'lost_password', 'form' ),
			),
			array( 'cloud_disposable_areas' )
		);
		$this->assertSame( array( 'register', 'form' ), $clean['cloud_disposable_areas'] );
	}

	public function test_spam_is_marked_spam_and_clean_mail_is_remembered_for_routing() {
		$check = $this->check(
			$this->options(
				array(
					'routing_enabled'   => true,
					'routing_addresses' => array( 'default' => array( 'billing' => 'accounts@example.com' ) ),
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
				'profile'  => 'default',
			),
			Router::current()
		);
	}

	public function test_ai_spam_detection_reads_comments_and_contact_forms_only() {
		$check = $this->check( $this->options() );
		foreach ( array( 'comment', 'form' ) as $area ) {
			$this->assertArrayHasKey( 'spam_detection', $check->request( $this->submission( array( 'area' => $area ) ) )['features'], $area );
		}
		$this->assertSame( array( 'disposable_email' => true ), $check->request( $this->submission( array( 'area' => 'register' ) ) )['features'], 'Even with a message.' );
		$this->assertNull(
			$check->verdict(
				$this->submission( array( 'area' => 'register' ) ),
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
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_schedule_single_event' )->once()->with( \Mockery::type( 'int' ), \Classifence\Reports\QuotaEmail::CHECK_ACTION );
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
					'routing_enabled'   => true,
					'routing_addresses' => array(
						'default' => array(
							'billing'   => 'accounts@example.com, finance@example.com',
							'technical' => 'support@example.com',
							'_none'     => 'inbox@example.com',
						),
						'p-sales' => array(
							'quotes'  => 'quotes@example.com',
							'_urgent' => 'boss@example.com',
						),
					),
					'subject_tags'      => true,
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
		$this->assertSame( array( 'owner@example.com' ), $router->route( array( 'owner@example.com' ) ), 'No addresses for the team.' );
		$this->assertSame( '[Sales] New message', $router->tag( 'New message' ) );

		Router::remember( '', false, 'en', 'asha@example.com' );
		$this->assertSame( array( 'owner@example.com', 'inbox@example.com' ), $router->route( array( 'owner@example.com' ) ), 'No team: the "no team" addresses.' );

		// Each profile has its own teams; urgent messages also go to its urgent addresses.
		Router::remember( 'quotes', true, 'en', 'asha@example.com', 'p-sales' );
		$this->assertSame( array( 'owner@example.com', 'quotes@example.com', 'boss@example.com' ), $router->route( array( 'owner@example.com' ) ) );
		Router::remember( 'billing', false, 'en', 'asha@example.com', 'p-sales' );
		$this->assertSame( array( 'owner@example.com', 'accounts@example.com', 'finance@example.com' ), $router->route( array( 'owner@example.com' ) ), 'A team the profile has no addresses for uses Default\'s of the same name.' );
		Router::remember( '', false, 'en', 'asha@example.com', 'p-sales' );
		$this->assertSame( array( 'owner@example.com', 'inbox@example.com' ), $router->route( array( 'owner@example.com' ) ), 'No team, unset in the profile: Default\'s "no team" addresses.' );

		$replace = new Router(
			$this->options(
				array(
					'routing_enabled'   => true,
					'subject_tags'      => false,
					'routing_mode'      => 'replace',
					'routing_addresses' => array(
						'default' => array(
							'sales'   => 'sales@example.com',
							'_urgent' => 'boss@example.com',
						),
					),
				)
			)
		);
		Router::remember( 'sales', false, 'en', 'asha@example.com' );
		$this->assertSame( array( 'sales@example.com' ), $replace->route( array( 'owner@example.com' ) ) );
		$this->assertSame( 'New message', $replace->tag( 'New message' ), 'Tags are off.' );

		Router::remember( '', true, 'en', 'asha@example.com' );
		$this->assertSame( array( 'owner@example.com', 'boss@example.com' ), $replace->route( array( 'owner@example.com' ) ), 'No team: the form\'s recipients stay, and urgent adds its addresses.' );
	}

	public function test_profile_and_routing_settings_are_checked() {
		$clean = Options::sanitize_fields(
			array(
				'form_profile_map'  => array(
					'default'       => 'p-sales',
					'cf7:12'        => 'default',
					'wpforms:16'    => '',
					'bad key'       => 'p-sales',
					'fluentforms:3' => 'Not An ID!',
					'area:comment'  => '20a94128-316d-449a-857c-277aee0edb56',
				),
				'routing_addresses' => array(
					'default'   => array(
						'billing'   => 'a@example.com, not-an-email, B@example.com, a@example.com',
						'Bad Team!' => 'c@example.com',
						'_none'     => 'inbox@example.com',
						'sales'     => 'nobody',
					),
					'NOT AN ID' => array( 'billing' => 'd@example.com' ),
				),
			),
			array( 'form_profile_map', 'routing_addresses' )
		);
		$this->assertSame(
			array(
				'default'      => 'p-sales',
				'cf7:12'       => 'default',
				'area:comment' => '20a94128-316d-449a-857c-277aee0edb56',
			),
			$clean['form_profile_map']
		);
		$this->assertSame(
			array(
				'default' => array(
					'billing' => 'a@example.com, B@example.com',
					'_none'   => 'inbox@example.com',
				),
			),
			$clean['routing_addresses']
		);
	}
}
