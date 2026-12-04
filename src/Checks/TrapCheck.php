<?php
/**
 * The hidden field and the time stamp.
 *
 * @package Classifence
 */

namespace Classifence\Checks;

use Classifence\Areas;
use Classifence\Messages;
use Classifence\Options;
use Classifence\Pipeline\Check;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Protection\Traps;

defined( 'ABSPATH' ) || exit;

/**
 * Stops a submission whose hidden field was filled in, whose time stamp was
 * made up, or that came back faster than a person could fill in the form.
 * A form without the trap fields (one Classifence did not draw) passes.
 */
class TrapCheck implements Check {

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * The clock: function (): int.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Create the check.
	 *
	 * @param Options       $options The settings.
	 * @param callable|null $now     The clock.
	 */
	public function __construct( Options $options, $now = null ) {
		$this->options = $options;
		$this->now     = null === $now ? 'time' : $now;
	}

	/**
	 * The check's ID.
	 *
	 * @return string
	 */
	public function id() {
		return 'traps';
	}

	/**
	 * Look at the trap fields.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return Verdict|null
	 */
	public function inspect( Submission $submission ) {
		if ( ! $this->options->get( 'traps_enabled' ) ) {
			return null;
		}
		$message  = Messages::get( $this->options, Messages::BLOCKED );
		$honeypot = $submission->token( Traps::HONEYPOT );
		if ( null !== $honeypot && '' !== trim( $honeypot ) ) {
			return Verdict::block( 'honeypot', $message );
		}
		$stamp = $submission->token( Traps::TIMESTAMP );
		// Password managers fill in and send login forms at once: no time check there.
		if ( null === $stamp || Areas::LOGIN === $submission->area ) {
			return null;
		}
		$shown = Traps::read_stamp( $stamp );
		if ( null === $shown ) {
			return Verdict::block( 'trap_tampered', $message );
		}
		$seconds = (int) call_user_func( $this->now ) - $shown;
		$minimum = (int) $this->options->get( 'trap_min_seconds' );
		if ( $seconds < $minimum ) {
			return Verdict::block( 'too_fast', $message, array( 'seconds' => $seconds ) );
		}
		return null;
	}
}
