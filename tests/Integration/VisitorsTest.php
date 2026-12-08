<?php
/**
 * Visitor insights and the country of logged entries (W2).
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\DashboardPage;
use Classifence\Api\Client;
use Classifence\Country\CountryDb;
use Classifence\Country\Updater;
use Classifence\Log\Log;
use Classifence\Options;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Plugin;
use Classifence\Stats\Stats;
use Classifence\Stats\Visitors;
use Classifence\Tests\Fixtures\Db1Bin;

/**
 * Submissions let through are counted by place; the API is faked.
 */
class VisitorsTest extends TestCase {

	const KEY = 'clf_live_fixture';

	public function set_up() {
		parent::set_up();
		Stats::install();
		Log::install();
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Stats::dims_table() ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Log::table() ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, '%' . $wpdb->esc_like( Visitors::CACHE_PREFIX ) . '%' ) );
		// phpcs:enable
		// The rows are gone; so must be any copy of them in the object cache.
		wp_cache_flush();
		delete_option( Visitors::PAUSE_OPTION );
		Visitors::reset();
		update_option( Options::KEY_OPTION, self::KEY, false );
		Plugin::instance()->options()->flush();
		$this->answer = array( 200, '{"ip":"49.36.10.20","found":true,"country_code":"IN","country_name":"India","region":"Maharashtra","city":"Mumbai","precision":"city","data_release":"2026-12-01"}' );
	}

	public function tear_down() {
		( new Updater() )->remove();
		Visitors::reset();
		parent::tear_down();
	}

	/**
	 * Run a submission through the pipeline, then what shutdown would do.
	 *
	 * @param array<string, mixed> $fields The submission.
	 * @return Verdict
	 */
	private function send( array $fields ) {
		$verdict = Plugin::instance()->pipeline()->run( new Submission( array_merge( array( 'area' => 'form' ), $fields ) ) );
		Visitors::flush( new Client( self::KEY ), time() );
		return $verdict;
	}

	/**
	 * The counts of a dimension over today.
	 *
	 * @param string $dimension The dimension.
	 * @return array<string, int>
	 */
	private function counted( $dimension ) {
		$today = wp_date( 'Y-m-d' );
		return Stats::top( $dimension, $today, $today, 50 );
	}

	public function test_a_submission_let_through_is_counted_by_place_and_remembered() {
		$this->assertSame( Verdict::ALLOW, $this->send( array( 'ip' => '49.36.10.20' ) )->action );
		$this->assertSame( array( 'IN' => 1 ), $this->counted( 'visitor_country' ) );
		$this->assertSame( array( 'IN|Maharashtra' => 1 ), $this->counted( 'visitor_region' ) );
		$this->assertSame( array( 'IN|Maharashtra|Mumbai' => 1 ), $this->counted( 'visitor_city' ) );
		$this->assertCount( 1, $this->requests );
		$this->assertStringEndsWith( '/v1/ip/lookup', $this->requests[0]['url'] );

		// The same visitor again: counted, from what was remembered.
		$this->send( array( 'ip' => '49.36.10.20' ) );
		$this->assertSame( array( 'IN|Maharashtra|Mumbai' => 2 ), $this->counted( 'visitor_city' ) );
		$this->assertCount( 1, $this->requests );

		// Remembered under a salted hash, never the address.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, '%' . $wpdb->esc_like( Visitors::CACHE_PREFIX ) . '%' ) );
		$this->assertNotEmpty( $names );
		foreach ( $names as $name ) {
			$this->assertStringNotContainsString( '49.36.10.20', $name );
		}
	}

	public function test_only_real_visitors_count() {
		update_option(
			Options::OPTION,
			array_merge(
				Options::defaults(),
				array(
					'allowed_ips'  => '198.51.100.7',
					'blocked_ips'  => '203.0.113.66',
					'monitor_mode' => false,
				)
			)
		);
		Plugin::instance()->options()->flush();
		$this->send(
			array(
				'ip'   => '49.36.10.20',
				'area' => 'login',
			)
		);          // a login
		$this->send(
			array(
				'ip'   => '49.36.10.20',
				'area' => 'lost_password',
			)
		);  // a lost password
		$this->send( array( 'ip' => '198.51.100.7' ) );                            // allowlisted
		$this->send( array( 'ip' => '203.0.113.66' ) );                            // stopped
		$this->send( array( 'ip' => '10.1.2.3' ) );                                // private
		$this->send(
			array(
				'ip'   => '49.36.10.20',
				'test' => true,
			)
		); // Test a submission.
		$this->assertSame( array(), $this->counted( 'visitor_country' ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_nothing_is_looked_up_when_off_or_without_a_key() {
		update_option( Options::OPTION, array_merge( Options::defaults(), array( 'visitor_insights' => false ) ) );
		Plugin::instance()->options()->flush();
		$this->send( array( 'ip' => '49.36.10.20' ) );
		delete_option( Options::OPTION );
		delete_option( Options::KEY_OPTION );
		Plugin::instance()->options()->flush();
		$this->send( array( 'ip' => '49.36.10.20' ) );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->counted( 'visitor_country' ) );
	}

	public function test_a_used_up_quota_pauses_lookups_and_counts_the_country_from_the_database() {
		Db1Bin::install( CountryDb::default_dir() );
		$this->answer = array( 429, '{"error":{"code":"quota_exceeded","message":"monthly quota exceeded"},"request_id":"req_1"}' );
		$this->send( array( 'ip' => '49.36.10.20' ) );
		$this->assertSame( array( 'IN' => 1 ), $this->counted( 'visitor_country' ) );
		$this->assertSame( array(), $this->counted( 'visitor_city' ) );
		$this->assertSame( Visitors::next_month( time() ), Visitors::paused_until( time() ) );

		// Paused: no more lookups this month, still counted by country.
		$this->send( array( 'ip' => '8.8.8.8' ) );
		$this->assertCount( 1, $this->requests );
		$this->assertSame(
			array(
				'IN' => 1,
				'US' => 1,
			),
			$this->counted( 'visitor_country' )
		);
	}

	public function test_the_dashboard_and_csv_show_the_places() {
		$this->send( array( 'ip' => '49.36.10.20' ) );
		$today  = wp_date( 'Y-m-d' );
		$places = DashboardPage::visitor_places( $today, $today, 8 );
		$this->assertSame( array( 'India' => 1 ), $places['country'] );
		$this->assertSame( array( 'Maharashtra, India' => 1 ), $places['region'] );
		$this->assertSame( array( 'Mumbai, Maharashtra, India' => 1 ), $places['city'] );

		$out = fopen( 'php://memory', 'w+' );
		$this->assertSame( 3, DashboardPage::write_visitors_csv( $out, $today, $today ) );
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		$this->assertStringContainsString( 'city,IN,India,Maharashtra,Mumbai,1', $csv );

		$this->as_admin();
		ob_start();
		( new DashboardPage( Plugin::instance()->options() ) )->render();
		$page = (string) ob_get_clean();
		$this->assertStringContainsString( 'Where your leads come from', $page );
		$this->assertStringContainsString( 'Mumbai, Maharashtra, India', $page );
		$this->assertStringContainsString( 'IP2Location LITE', $page );
	}

	public function test_log_entries_get_the_country_from_the_database() {
		Db1Bin::install( CountryDb::default_dir() );
		update_option( Options::OPTION, array_merge( Options::defaults(), array( 'blocked_ips' => '8.8.8.8' ) ) );
		Plugin::instance()->options()->flush();
		$this->assertTrue( $this->send( array( 'ip' => '8.8.8.8' ) )->stops() );
		$row = Log::query( array(), 1, 1 )['rows'][0];
		$this->assertSame( 'US', json_decode( (string) $row['details'], true )['country'] );
		$today = wp_date( 'Y-m-d' );
		$this->assertSame( array( 'US' => 1 ), Stats::top( 'country', $today, $today ) );
	}
}
