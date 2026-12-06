<?php
/**
 * Pipeline tests.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Classifence\Pipeline\Check;
use Classifence\Pipeline\Pipeline;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Stats\Stats;

/**
 * Order, first decision wins, monitor mode, and failing checks.
 */
class PipelineTest extends TestCase {

	/**
	 * Decisions passed to the recorder.
	 *
	 * @var array<int, array{0: Submission, 1: Verdict}>
	 */
	private $recorded = array();

	/**
	 * Checks that ran, in order.
	 *
	 * @var string[]
	 */
	private $ran = array();

	protected function set_up() {
		parent::set_up();
		$this->recorded = array();
		$this->ran      = array();
	}

	/**
	 * A check that returns a fixed verdict (or throws).
	 *
	 * @param string              $id      Its ID.
	 * @param Verdict|null|string $outcome A verdict, null, or 'throw'.
	 * @return Check
	 */
	private function check( $id, $outcome ) {
		$ran = &$this->ran;
		return new class( $id, $outcome, $ran ) implements Check {
			/**
			 * ID.
			 *
			 * @var string
			 */
			private $id;
			/**
			 * Outcome.
			 *
			 * @var Verdict|null|string
			 */
			private $outcome;
			/**
			 * Checks that ran.
			 *
			 * @var string[]
			 */
			private $ran;

			/**
			 * Create.
			 *
			 * @param string              $id      ID.
			 * @param Verdict|null|string $outcome Outcome.
			 * @param string[]            $ran     Checks that ran.
			 */
			public function __construct( $id, $outcome, array &$ran ) {
				$this->id      = $id;
				$this->outcome = $outcome;
				$this->ran     = &$ran;
			}

			public function id() {
				return $this->id;
			}

			public function inspect( Submission $submission ) {
				$this->ran[] = $this->id;
				if ( 'throw' === $this->outcome ) {
					throw new \RuntimeException( 'broken check' );
				}
				return $this->outcome instanceof Verdict ? clone $this->outcome : null;
			}
		};
	}

	/**
	 * A pipeline that records into $this->recorded.
	 *
	 * @param Check[] $checks  Checks.
	 * @param bool    $monitor Monitor mode.
	 * @return Pipeline
	 */
	private function pipeline( array $checks, $monitor = false ) {
		return new Pipeline(
			$checks,
			$monitor,
			function ( Submission $submission, Verdict $verdict ) {
				$this->recorded[] = array( $submission, $verdict );
			}
		);
	}

	private function submission() {
		return new Submission(
			array(
				'area'    => 'comment',
				'email'   => 'someone@example.com',
				'message' => 'Hello',
				'ip'      => '203.0.113.5',
			)
		);
	}

	public function test_nothing_decides_so_it_is_allowed() {
		$verdict = $this->pipeline( array( $this->check( 'a', null ), $this->check( 'b', null ) ) )->run( $this->submission() );
		$this->assertSame( Verdict::ALLOW, $verdict->action );
		$this->assertSame( array( 'a', 'b' ), $this->ran );
		$this->assertSame( array(), $this->recorded );
	}

	public function test_the_first_decision_wins_and_later_checks_do_not_run() {
		$verdict = $this->pipeline(
			array(
				$this->check( 'country', null ),
				$this->check( 'lists', Verdict::block( 'blocked_domain', 'Not allowed.' ) ),
				$this->check( 'api', Verdict::block( 'disposable_email', 'Nope.' ) ),
			)
		)->run( $this->submission() );

		$this->assertSame( Verdict::BLOCK, $verdict->action );
		$this->assertSame( 'blocked_domain', $verdict->reason );
		$this->assertSame( 'lists', $verdict->check );
		$this->assertSame( array( 'country', 'lists' ), $this->ran );
		$this->assertCount( 1, $this->recorded );
		$this->assertFalse( $this->recorded[0][1]->monitored );
	}

	public function test_an_allowlist_ends_the_pipeline_without_logging() {
		$verdict = $this->pipeline(
			array(
				$this->check( 'allowlist', Verdict::allow( 'allowlist' ) ),
				$this->check( 'country', Verdict::block( 'country', 'No.' ) ),
			)
		)->run( $this->submission() );
		$this->assertSame( Verdict::ALLOW, $verdict->action );
		$this->assertSame( 'allowlist', $verdict->reason );
		$this->assertSame( array( 'allowlist' ), $this->ran );
		$this->assertSame( array(), $this->recorded );
	}

	public function test_every_submission_is_counted_once_with_what_happened() {
		$counted = array();
		$counter = static function ( Submission $submission, Verdict $verdict ) use ( &$counted ) {
			unset( $submission );
			$counted[] = $verdict;
		};
		( new Pipeline( array( $this->check( 'a', null ) ), false, null, $counter ) )->run( $this->submission() );
		( new Pipeline( array( $this->check( 'traps', Verdict::block( 'honeypot', 'No.' ) ) ), false, null, $counter ) )->run( $this->submission() );
		( new Pipeline( array( $this->check( 'country', Verdict::block( 'country', 'No.' ) ) ), true, null, $counter ) )->run( $this->submission() );
		( new Pipeline( array( $this->check( 'allowlist', Verdict::allow( 'allowlist' ) ) ), false, null, $counter ) )->run( $this->submission() );
		$this->assertCount( 4, $counted );
		$this->assertSame( Verdict::ALLOW, $counted[0]->action );
		$this->assertSame( 'honeypot', $counted[1]->reason );
		$this->assertTrue( $counted[2]->monitored, 'Monitor mode is counted as monitored, not as let through.' );
		$this->assertSame( Verdict::BLOCK, $counted[2]->action );
		$this->assertSame( 'allowlist', $counted[3]->reason );

		$broken = static function () {
			throw new \RuntimeException( 'database down' );
		};
		$this->assertSame( Verdict::ALLOW, ( new Pipeline( array(), false, null, $broken ) )->run( $this->submission() )->action, 'Counting never fails a visitor.' );
	}

	public function test_outcomes() {
		$monitored            = Verdict::block( 'country', 'No.' );
		$monitored->monitored = true;
		$this->assertSame( Stats::ALLOWED, Stats::outcome( Verdict::allow() ) );
		$this->assertSame( Stats::BLOCKED, Stats::outcome( Verdict::block( 'honeypot', 'No.' ) ) );
		$this->assertSame( Stats::SPAM, Stats::outcome( new Verdict( Verdict::SPAM, 'ai_spam' ) ) );
		$this->assertSame( Stats::HELD, Stats::outcome( new Verdict( Verdict::HOLD, 'x' ) ) );
		$this->assertSame( Stats::MONITORED, Stats::outcome( $monitored ) );
	}

	public function test_the_form_settles_a_refusal_before_it_is_logged() {
		$submission         = $this->submission();
		$submission->settle = static function ( Verdict $verdict ) {
			$verdict->action = Verdict::SPAM;
			return $verdict;
		};
		$verdict            = $this->pipeline( array( $this->check( 'traps', Verdict::block( 'honeypot', 'No.' ) ) ) )->run( $submission );
		$this->assertSame( Verdict::SPAM, $verdict->action );
		$this->assertSame( Verdict::SPAM, $this->recorded[0][1]->action, 'The log says what was done.' );

		$submission         = $this->submission();
		$submission->settle = static function () {
			return 'not a verdict';
		};
		$this->assertSame( Verdict::BLOCK, $this->pipeline( array( $this->check( 'traps', Verdict::block( 'honeypot', 'No.' ) ) ) )->run( $submission )->action );
		$this->assertSame( Verdict::ALLOW, $this->pipeline( array() )->run( new Submission( array( 'settle' => 'not callable' ) ) )->action );
	}

	public function test_monitor_mode_logs_but_lets_the_visitor_through() {
		$verdict = $this->pipeline( array( $this->check( 'country', new Verdict( Verdict::SPAM, 'ai_spam' ) ) ), true )->run( $this->submission() );

		$this->assertSame( Verdict::ALLOW, $verdict->action );
		$this->assertTrue( $verdict->monitored );
		$this->assertSame( 'monitor_mode', $verdict->reason );
		$this->assertSame( array( 'would_have' => Verdict::SPAM ), $verdict->details );
		$this->assertCount( 1, $this->recorded );
		$this->assertSame( Verdict::SPAM, $this->recorded[0][1]->action );
		$this->assertTrue( $this->recorded[0][1]->monitored );
	}

	public function test_a_broken_check_is_skipped() {
		$verdict = $this->pipeline(
			array(
				$this->check( 'broken', 'throw' ),
				$this->check( 'lists', Verdict::block( 'blocked_ip', 'No.' ) ),
			)
		)->run( $this->submission() );
		$this->assertSame( 'blocked_ip', $verdict->reason );
		$this->assertSame( array( 'broken', 'lists' ), $this->ran );
	}

	public function test_a_failing_log_never_fails_the_visitor() {
		$pipeline = new Pipeline(
			array( $this->check( 'lists', Verdict::block( 'blocked_ip', 'No.' ) ) ),
			false,
			static function () {
				throw new \RuntimeException( 'database down' );
			}
		);
		$this->assertSame( Verdict::BLOCK, $pipeline->run( $this->submission() )->action );
	}

	public function test_only_checks_are_kept() {
		$pipeline = new Pipeline( array( 'not a check', $this->check( 'a', null ), 42 ) );
		$this->assertSame( array( 'a' ), $pipeline->check_ids() );
	}

	public function test_submission_fields() {
		$submission = new Submission(
			array(
				'email'   => '  Someone@Example.COM ',
				'user_id' => '7',
				'subject' => array( 'not text' ),
			)
		);
		$this->assertSame( 'Someone@Example.COM', $submission->email );
		$this->assertSame( 'example.com', $submission->email_domain() );
		$this->assertSame( 7, $submission->user_id );
		$this->assertSame( '', $submission->subject );
		$this->assertSame( 'form', $submission->area );
		$this->assertSame( '', ( new Submission( array( 'email' => 'no-at-sign' ) ) )->email_domain() );
	}

	public function test_unknown_actions_become_allow() {
		$this->assertSame( Verdict::ALLOW, ( new Verdict( 'explode' ) )->action );
		$this->assertTrue( Verdict::block( 'x', 'y' )->stops() );
		$this->assertFalse( Verdict::allow()->stops() );
	}
}
