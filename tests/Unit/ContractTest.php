<?php
/**
 * The plugin against the API contract.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Brain\Monkey\Functions;
use Classifence\Api\Response;
use Classifence\Connection;

/**
 * The fields the plugin reads must exist in docs/api-contract/openapi.yaml,
 * the copy of the API's contract. When the API renames or removes one, this
 * fails after scripts/sync-api-contract.ps1.
 */
class ContractTest extends TestCase {

	/**
	 * The contract's text.
	 *
	 * @var string
	 */
	private static $contract = '';

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::$contract = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/api-contract/openapi.yaml' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
	}

	/**
	 * The required fields of a schema in the contract.
	 *
	 * @param string $schema Schema name.
	 * @return string[]
	 */
	private function required( $schema ) {
		$this->assertMatchesRegularExpression( '/^    ' . $schema . ':\n/m', self::$contract, "Schema {$schema} is in the contract." );
		preg_match( '/^    ' . $schema . ':\n(?:.*\n)*?\s+required: \[([^\]]*)\]/m', self::$contract, $m );
		return array_map( 'trim', explode( ',', isset( $m[1] ) ? $m[1] : '' ) );
	}

	public function test_the_plan_fields_the_plugin_reads_exist() {
		foreach ( array( 'tier', 'quota_per_month', 'used_this_month' ) as $field ) {
			$this->assertContains( $field, $this->required( 'ProductPlan' ) );
		}
		$this->assertStringContainsString( 'required: [products, period, request_id]', self::$contract );
		$this->assertStringContainsString( 'required: [rate_limit, features, max_input_chars, profiles]', self::$contract );
	}

	public function test_the_error_envelope() {
		foreach ( array( 'request_id', 'status', 'http_status', 'error' ) as $field ) {
			$this->assertContains( $field, $this->required( 'Error' ) );
		}
		foreach ( array( 'code', 'message' ) as $field ) {
			$this->assertContains( $field, $this->required( 'ComponentError' ) );
		}
		$this->assertStringContainsString( 'error code unauthorized', self::$contract );
		$this->assertStringContainsString( 'quota_exceeded', self::$contract );
		$this->assertStringContainsString( 'rate_limited', self::$contract );
	}

	public function test_the_analysis_components_the_plugin_will_use() {
		foreach ( array( 'disposable_email', 'spam', 'ticket', 'sender_insights', 'language', 'ip_location' ) as $component ) {
			$this->assertContains( $component, $this->required( 'AnalysisResponse' ) );
		}
		foreach ( array( 'disposable_email', 'spam_detection', 'ticket_classification', 'language_detection', 'ip_location' ) as $feature ) {
			$this->assertMatchesRegularExpression( '/^        ' . $feature . ': \{ type: boolean/m', self::$contract, $feature );
		}
	}

	public function test_the_analysis_fields_the_check_reads() {
		foreach ( array( 'verdict', 'disposable', 'domain' ) as $field ) {
			$this->assertContains( $field, $this->required( 'Result' ), $field );
		}
		$this->assertStringContainsString( 'enum: [clean, disposable, undeliverable, invalid]', self::$contract );
		$this->assertContains( 'is_spam', $this->required( 'SpamResult' ) );
		foreach ( array( 'team', 'urgent' ) as $field ) {
			$this->assertContains( $field, $this->required( 'TicketResult' ), $field );
		}
		$this->assertContains( 'code', $this->required( 'LanguageResult' ) );
		foreach ( array( 'status', 'data', 'error', 'skip_reason' ) as $field ) {
			$this->assertContains( $field, $this->required( 'AnalysisComponent' ), $field );
		}
		$this->assertStringContainsString( 'enum: [spam_detected, spam_detection_failed, plan_required, null]', self::$contract );
		$this->assertStringContainsString( 'check_dns: { type: boolean', self::$contract );
		foreach ( array( 'profile_not_found', 'feature_not_in_plan' ) as $code ) {
			$this->assertStringContainsString( $code, self::$contract, $code );
		}
	}

	public function test_the_ip_lookup_and_the_country_database() {
		foreach ( array( 'found', 'country_code', 'region', 'city' ) as $field ) {
			$this->assertContains( $field, $this->required( 'IPLocation' ), $field );
		}
		$this->assertMatchesRegularExpression( '/^  \/v1\/ip\/country-database:\n    get:/m', self::$contract );
		foreach ( array( 'ETag:', 'X-Data-Release:', 'application/zip:' ) as $text ) {
			$this->assertStringContainsString( $text, self::$contract, $text );
		}
		// The free check the Updater makes before any download.
		$this->assertMatchesRegularExpression( '/^  \/v1\/ip\/country-database\/info:\n    get:/m', self::$contract );
		foreach ( array( 'release', 'sha256', 'bytes' ) as $field ) {
			$this->assertContains( $field, $this->required( 'CountryDatabaseInfo' ), $field );
		}
	}

	public function test_the_contract_has_the_relay_fields_the_plugin_reads() {
		$this->assertContains( 'relay', $this->required( 'Result' ) );
		$this->assertContains( 'status', $this->required( 'RelayResult' ) );
		$this->assertContains( 'service', $this->required( 'RelayResult' ) );
	}

	public function test_a_fixture_plan_is_summarized() {
		Functions\when( 'update_option' )->justReturn( true );
		$fixture = array(
			'products'   => array(
				'email'    => array(
					'tier'            => 'free',
					'source'          => 'free',
					'quota_per_month' => 500,
					'used_this_month' => 12,
					'relay_detection' => true,
				),
				'ip'       => array(
					'tier'            => 'pro',
					'source'          => 'subscription',
					'quota_per_month' => null,
					'used_this_month' => 0,
				),
				'messages' => array(
					'tier'            => 'free',
					'source'          => 'free',
					'quota_per_month' => 100,
					'used_this_month' => 3,
					'ai'              => array(
						'features' => array( 'spam_detection', 'ticket_classification' ),
						'profiles' => array( 'profiles' => 0 ),
					),
				),
			),
			'period'     => array( 'end' => '2027-01-01T00:00:00Z' ),
			'request_id' => 'req_fixture',
		);
		$summary = Connection::summarize( new Response( 200, $fixture ) );
		$this->assertTrue( $summary['ok'] );
		$this->assertSame(
			array(
				'tier'   => 'free',
				'quota'  => 500,
				'used'   => 12,
				'relays' => true,
			),
			$summary['products']['email']
		);
		$this->assertNull( $summary['products']['ip']['quota'] );
		$this->assertSame( array( 'spam_detection', 'ticket_classification' ), $summary['products']['messages']['features'] );
		$this->assertSame( '2027-01-01T00:00:00Z', $summary['period_end'] );
		$this->assertSame( 'req_fixture', $summary['request_id'] );

		$failed = Connection::summarize( new Response( 401, array(), 'unauthorized', 'Invalid API key.' ) );
		$this->assertFalse( $failed['ok'] );
		$this->assertSame( 'unauthorized', $failed['error_code'] );
		$this->assertSame( array(), $failed['products'] );
	}
}
