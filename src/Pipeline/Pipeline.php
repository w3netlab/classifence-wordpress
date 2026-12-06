<?php
/**
 * The checks every submission goes through.
 *
 * @package Classifence
 */

namespace Classifence\Pipeline;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the checks in order until one decides; the first decision wins. Cheap,
 * local checks come first, so most bots are stopped before any API call.
 *
 * In monitor mode a decision to stop is logged but not applied: the visitor
 * gets through, and the log shows what would have happened.
 *
 * A check that fails (throws) is skipped: a broken check never blocks a
 * visitor.
 */
class Pipeline {

	/**
	 * The checks, in order.
	 *
	 * @var Check[]
	 */
	private $checks;

	/**
	 * Whether monitor mode is on.
	 *
	 * @var bool
	 */
	private $monitor;

	/**
	 * Called with each decision that stops a submission (or would have).
	 *
	 * @var callable|null
	 */
	private $recorder;

	/**
	 * Called once for every submission checked, with what happened to it.
	 *
	 * @var callable|null
	 */
	private $counter;

	/**
	 * Create a pipeline.
	 *
	 * @param Check[]       $checks   The checks, in order.
	 * @param bool          $monitor  Monitor mode.
	 * @param callable|null $recorder function ( Submission, Verdict ): void, to log decisions that stop.
	 * @param callable|null $counter  function ( Submission, Verdict ): void, for every submission: the
	 *                                stopping decision (marked monitored in monitor mode) or the allow.
	 */
	public function __construct( array $checks, $monitor = false, $recorder = null, $counter = null ) {
		$this->checks   = array_values(
			array_filter(
				$checks,
				static function ( $check ) {
					return $check instanceof Check;
				}
			)
		);
		$this->monitor  = (bool) $monitor;
		$this->recorder = $recorder;
		$this->counter  = $counter;
	}

	/**
	 * The IDs of the checks, in order.
	 *
	 * @return string[]
	 */
	public function check_ids() {
		return array_map(
			static function ( Check $check ) {
				return $check->id();
			},
			$this->checks
		);
	}

	/**
	 * Check a submission.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return Verdict What to do; in monitor mode never anything but allow.
	 */
	public function run( Submission $submission ) {
		$verdict = null;
		foreach ( $this->checks as $check ) {
			if ( in_array( $check->id(), $submission->skip, true ) ) {
				continue;
			}
			try {
				$verdict = $check->inspect( $submission );
			} catch ( \Throwable $e ) {
				$verdict = null;
			}
			if ( $verdict instanceof Verdict ) {
				$verdict->check = $check->id();
				break;
			}
		}
		if ( ! $verdict instanceof Verdict ) {
			$verdict = Verdict::allow();
		}
		if ( ! $verdict->stops() ) {
			$this->count( $submission, $verdict );
			return $verdict;
		}
		// The form says how it will apply a refusal (comments: often the Spam
		// folder), so the log records what really happens.
		if ( null !== $submission->settle ) {
			$settled = call_user_func( $submission->settle, $verdict );
			if ( $settled instanceof Verdict ) {
				$verdict = $settled;
			}
		}
		if ( $this->monitor ) {
			$verdict->monitored = true;
		}
		if ( null !== $this->recorder ) {
			try {
				call_user_func( $this->recorder, $submission, $verdict );
			} catch ( \Throwable $e ) {
				// The log is not worth failing a visitor's request for.
				unset( $e );
			}
		}
		$this->count( $submission, $verdict );
		if ( $verdict->monitored ) {
			$allowed            = Verdict::allow( 'monitor_mode', array( 'would_have' => $verdict->action ) );
			$allowed->monitored = true;
			$allowed->check     = $verdict->check;
			return $allowed;
		}
		return $verdict;
	}

	/**
	 * Count a submission; counting never fails a visitor's request.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @param Verdict    $verdict    What happened.
	 * @return void
	 */
	private function count( Submission $submission, Verdict $verdict ) {
		if ( null === $this->counter ) {
			return;
		}
		try {
			call_user_func( $this->counter, $submission, $verdict );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
