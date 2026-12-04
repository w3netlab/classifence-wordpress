<?php
/**
 * The pipeline, the log and WordPress's privacy tools.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Log\Log;
use Classifence\Options;
use Classifence\Pipeline\Check;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Plugin;
use Classifence\Privacy;

/**
 * Decisions reach the log; the log can be exported, erased and purged.
 */
class LogTest extends TestCase {

	/**
	 * A check that blocks every submission.
	 *
	 * @return Check
	 */
	private function blocker() {
		return new class() implements Check {
			public function id() {
				return 'test_blocker';
			}

			public function inspect( Submission $submission ) {
				return Verdict::block( 'blocked_domain', 'Not allowed.', array( 'domain' => $submission->email_domain() ) );
			}
		};
	}

	/**
	 * A submission.
	 *
	 * @param string $email Email.
	 * @return Submission
	 */
	private function submission( $email = 'visitor@example.com' ) {
		return new Submission(
			array(
				'area'    => 'form',
				'email'   => $email,
				'ip'      => '203.0.113.5',
				'subject' => 'Hello',
				'message' => str_repeat( 'x', 1500 ),
			)
		);
	}

	/**
	 * The log's rows.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function rows() {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . Log::table() . ' ORDER BY id', ARRAY_A );
	}

	public function test_a_block_is_logged_and_announced() {
		$blocker = $this->blocker();
		add_filter(
			'classifence_checks',
			static function ( $checks ) use ( $blocker ) {
				$checks[] = $blocker;
				return $checks;
			}
		);
		$announced = 0;
		add_action(
			'classifence_stopped',
			static function () use ( &$announced ) {
				++$announced;
			}
		);

		$verdict = Plugin::instance()->pipeline()->run( $this->submission() );

		$this->assertSame( Verdict::BLOCK, $verdict->action );
		$this->assertSame( 1, $announced );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'blocked_domain', $rows[0]['reason'] );
		$this->assertSame( 'test_blocker', $rows[0]['check_id'] );
		$this->assertSame( '0', (string) $rows[0]['monitored'] );
		$this->assertSame( 'visitor@example.com', $rows[0]['email'] );
		$this->assertSame( Log::EXCERPT_CHARS, strlen( $rows[0]['excerpt'] ) );
		$this->assertSame( array( 'domain' => 'example.com' ), json_decode( $rows[0]['details'], true ) );
	}

	public function test_monitor_mode_logs_and_lets_through() {
		update_option( Options::OPTION, array( 'monitor_mode' => true ) );
		$blocker = $this->blocker();
		add_filter(
			'classifence_checks',
			static function () use ( $blocker ) {
				return array( $blocker );
			}
		);
		$verdict = Plugin::instance()->pipeline()->run( $this->submission() );
		$this->assertSame( Verdict::ALLOW, $verdict->action );
		$this->assertSame( '1', (string) $this->rows()[0]['monitored'] );
	}

	public function test_privacy_export_and_erasure() {
		Log::record( $this->submission( 'a@example.com' ), Verdict::block( 'x', 'y' ) );
		Log::record( $this->submission( 'a@example.com' ), Verdict::block( 'x', 'y' ) );
		Log::record( $this->submission( 'b@example.com' ), Verdict::block( 'x', 'y' ) );

		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$this->assertArrayHasKey( 'classifence', $exporters );
		$export = call_user_func( $exporters['classifence']['callback'], 'a@example.com', 1 );
		$this->assertCount( 2, $export['data'] );
		$this->assertTrue( $export['done'] );

		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$erased  = call_user_func( $erasers['classifence']['callback'], 'a@example.com', 1 );
		$this->assertTrue( $erased['items_removed'] );
		$this->assertSame( array( 'b@example.com' ), array_column( $this->rows(), 'email' ) );

		$this->assertFalse( ( new Privacy() )->erase( 'nobody@example.com' )['items_removed'] );
	}

	public function test_the_daily_job_deletes_entries_older_than_the_retention() {
		global $wpdb;
		update_option( Options::OPTION, array( 'log_retention_days' => 7 ) );
		Log::record( $this->submission( 'new@example.com' ), Verdict::block( 'x', 'y' ) );
		Log::record( $this->submission( 'old@example.com' ), Verdict::block( 'x', 'y' ) );
		$wpdb->update( Log::table(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ) ), array( 'email' => 'old@example.com' ) );

		do_action( Plugin::CRON_DAILY );

		$this->assertSame( array( 'new@example.com' ), array_column( $this->rows(), 'email' ) );
	}
}
