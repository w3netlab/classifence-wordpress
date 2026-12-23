<?php
/**
 * API client tests.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Classifence\Api\Client;
use Classifence\Api\Response;

/**
 * What the client sends, and how it reads answers and failures. No request
 * leaves the test: wp_remote_request is faked.
 */
class ClientTest extends TestCase {

	/**
	 * The last request the fake HTTP API received.
	 *
	 * @var array<string, mixed>
	 */
	private $sent = array();

	protected function set_up() {
		parent::set_up();
		$this->sent = array();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
	}

	/**
	 * Make wp_remote_request answer with a status and body.
	 *
	 * @param int    $status HTTP status.
	 * @param string $body   Body.
	 * @return void
	 */
	private function answer( $status, $body ) {
		Functions\when( 'wp_remote_request' )->alias(
			function ( $url, $args ) use ( $status, $body ) {
				$this->sent = array(
					'url'  => $url,
					'args' => $args,
				);
				return array(
					'response' => array( 'code' => $status ),
					'body'     => $body,
				);
			}
		);
	}

	public function test_analyze_sends_the_key_json_and_a_short_time_limit() {
		$this->answer( 200, '{"status":"complete","request_id":"req_1"}' );
		$response = ( new Client( 'clf_live_fixture', 'https://api.example.test/' ) )->analyze( array( 'features' => array( 'disposable_email' => true ) ) );

		$this->assertTrue( $response->ok() );
		$this->assertSame( 'req_1', $response->request_id() );
		$this->assertSame( 'https://api.example.test/v1/analyze', $this->sent['url'] );
		$this->assertSame( 'POST', $this->sent['args']['method'] );
		$this->assertSame( 'Bearer clf_live_fixture', $this->sent['args']['headers']['Authorization'] );
		$this->assertSame( 'application/json', $this->sent['args']['headers']['Content-Type'] );
		$this->assertSame( '{"features":{"disposable_email":true}}', $this->sent['args']['body'] );
		$this->assertSame( Client::VISITOR_TIMEOUT, $this->sent['args']['timeout'] );
		$this->assertSame( 0, $this->sent['args']['redirection'] );
		// The site's address never goes into the user agent.
		$this->assertSame( 'Classifence-WordPress/0.1.0-test', $this->sent['args']['user-agent'] );
		// TLS is verified: the client never turns it off.
		$this->assertArrayNotHasKey( 'sslverify', $this->sent['args'] );
	}

	public function test_a_form_waits_longer_than_the_api_does_for_the_ai() {
		// The API gives the AI 6 seconds, then answers with what it has.
		$this->assertGreaterThan( 6, Client::VISITOR_TIMEOUT );
	}

	public function test_a_place_lookup_waits_less_than_a_form() {
		$this->answer( 200, '{"country_code":"US"}' );
		( new Client( 'clf_live_fixture', 'https://api.example.test' ) )->ip_lookup( '203.0.113.7' );
		$this->assertSame( 'https://api.example.test/v1/ip/lookup', $this->sent['url'] );
		$this->assertSame( 3, $this->sent['args']['timeout'] );
	}

	public function test_plan_is_a_get_with_the_admin_time_limit() {
		$this->answer( 200, '{"products":{}}' );
		( new Client( 'clf_live_fixture', 'https://api.example.test' ) )->plan();
		$this->assertSame( 'https://api.example.test/v1/plan', $this->sent['url'] );
		$this->assertSame( 'GET', $this->sent['args']['method'] );
		$this->assertSame( Client::ADMIN_TIMEOUT, $this->sent['args']['timeout'] );
		$this->assertArrayNotHasKey( 'body', $this->sent['args'] );
	}

	public function test_no_key_sends_nothing() {
		Functions\expect( 'wp_remote_request' )->never();
		$response = ( new Client( '', 'https://api.example.test' ) )->plan();
		$this->assertSame( 'no_api_key', $response->error_code() );
		$this->assertTrue( $response->is_unavailable() );
	}

	public function test_visitor_timeout_filter_is_clamped() {
		Filters\expectApplied( 'classifence_api_timeout' )->andReturn( 60 );
		$this->assertSame( 10, Client::visitor_timeout() );
	}

	public function test_api_errors_keep_the_api_code() {
		$this->answer( 401, '{"schema_version":"2.0","request_id":"req_2","status":"failed","http_status":401,"error":{"code":"unauthorized","message":"Invalid API key.","http_status":401}}' );
		$response = ( new Client( 'clf_live_fixture', 'https://api.example.test' ) )->plan();
		$this->assertFalse( $response->ok() );
		$this->assertSame( 401, $response->status() );
		$this->assertSame( 'unauthorized', $response->error_code() );
		$this->assertSame( 'Invalid API key.', $response->error_message() );
		$this->assertSame( 'req_2', $response->request_id() );
		$this->assertFalse( $response->is_unavailable() );
	}

	public function test_quota_and_rate_limits_let_visitors_through() {
		$this->answer( 429, '{"error":{"code":"quota_exceeded","message":"Monthly quota used.","http_status":429}}' );
		$this->assertTrue( ( new Client( 'k_fixture_1', 'https://api.example.test' ) )->plan()->is_unavailable() );
		$this->answer( 429, '{"error":{"code":"rate_limited","message":"Slow down.","http_status":429}}' );
		$this->assertTrue( ( new Client( 'k_fixture_1', 'https://api.example.test' ) )->plan()->is_unavailable() );
	}

	public function test_network_failures_and_non_json_are_unavailable() {
		$this->assertSame( 'unavailable', Response::from_http( new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) )->error_code() );

		$this->answer( 502, '<html>Bad gateway</html>' );
		$response = ( new Client( 'k_fixture_1', 'https://api.example.test' ) )->plan();
		$this->assertSame( 'unavailable', $response->error_code() );
		$this->assertTrue( $response->is_unavailable() );

		$this->answer( 200, 'not json' );
		$response = ( new Client( 'k_fixture_1', 'https://api.example.test' ) )->plan();
		$this->assertSame( 'bad_response', $response->error_code() );
		$this->assertTrue( $response->is_unavailable() );

		$this->answer( 503, '{"error":{"code":"ai_busy","message":"Busy.","http_status":503}}' );
		$this->assertTrue( ( new Client( 'k_fixture_1', 'https://api.example.test' ) )->plan()->is_unavailable() );
	}

	public function test_base_url_is_production_by_default() {
		$this->assertSame( 'https://api.classifence.com', Client::base_url() );
	}
}
