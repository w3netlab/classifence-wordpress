<?php
/**
 * Too many submissions from one address.
 *
 * @package Classifence
 */

namespace Classifence\Checks;

use Classifence\Areas;
use Classifence\Messages;
use Classifence\Net\IpRange;
use Classifence\Options;
use Classifence\Pipeline\Check;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Protection\Counter;

defined( 'ABSPATH' ) || exit;

/**
 * Counts every protected submission per address. Over the limit within the
 * window, the address is blocked for a while. Logins have their own lockout
 * (failed passwords only), so they are not counted here.
 */
class RateLimitCheck implements Check {

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * The counter.
	 *
	 * @var Counter
	 */
	private $counter;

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
	 * @param Counter|null  $counter The counter.
	 * @param callable|null $now     The clock.
	 */
	public function __construct( Options $options, $counter = null, $now = null ) {
		$this->options = $options;
		$this->counter = null === $counter ? new Counter( 'classifence_rl_' ) : $counter;
		$this->now     = null === $now ? 'time' : $now;
	}

	/**
	 * The check's ID.
	 *
	 * @return string
	 */
	public function id() {
		return 'rate_limit';
	}

	/**
	 * Count the submission; block when over the limit.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return Verdict|null
	 */
	public function inspect( Submission $submission ) {
		if ( ! $this->options->get( 'rate_limit_enabled' ) || Areas::LOGIN === $submission->area || '' === $submission->ip ) {
			return null;
		}
		$now  = (int) call_user_func( $this->now );
		$who  = IpRange::counted_as( $submission->ip );
		$left = $this->counter->blocked_for( $who, $now );
		if ( $left > 0 ) {
			return Verdict::block( 'rate_limit', Messages::get( $this->options, Messages::RATE_LIMIT ), array( 'seconds_left' => $left ) );
		}
		$count = $this->counter->hit( $who, (int) $this->options->get( 'rate_limit_window' ), $now );
		if ( $count > (int) $this->options->get( 'rate_limit_max' ) ) {
			$this->counter->block( $who, (int) $this->options->get( 'rate_limit_block_minutes' ) * MINUTE_IN_SECONDS, $now );
			return Verdict::block( 'rate_limit', Messages::get( $this->options, Messages::RATE_LIMIT ), array( 'attempts' => $count ) );
		}
		return null;
	}
}
