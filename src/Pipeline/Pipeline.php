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
	 * Create a pipeline.
	 *
	 * @param Check[]       $checks   The checks, in order.
	 * @param bool          $monitor  Monitor mode.
	 * @param callable|null $recorder function ( Submission, Verdict ): void, to log decisions.
	 */
	public function __construct( array $checks, $monitor = false, $recorder = null ) {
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
			return Verdict::allow();
		}
		if ( ! $verdict->stops() ) {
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
		if ( $verdict->monitored ) {
			$allowed            = Verdict::allow( 'monitor_mode', array( 'would_have' => $verdict->action ) );
			$allowed->monitored = true;
			$allowed->check     = $verdict->check;
			return $allowed;
		}
		return $verdict;
	}
}
