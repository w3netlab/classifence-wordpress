<?php
/**
 * Cloudflare Turnstile's verdict.
 *
 * @package Classifence
 */

namespace Classifence\Checks;

use Classifence\Messages;
use Classifence\Options;
use Classifence\Pipeline\Check;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Protection\Turnstile;

defined( 'ABSPATH' ) || exit;

/**
 * Last of the local checks, because it calls Cloudflare: a submission the
 * traps or lists already stopped never costs a verification. Turned on per
 * area on the Turnstile tab.
 */
class TurnstileCheck implements Check {

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Turnstile.
	 *
	 * @var Turnstile
	 */
	private $turnstile;

	/**
	 * Create the check.
	 *
	 * @param Options   $options   The settings.
	 * @param Turnstile $turnstile Turnstile.
	 */
	public function __construct( Options $options, Turnstile $turnstile ) {
		$this->options   = $options;
		$this->turnstile = $turnstile;
	}

	/**
	 * The check's ID.
	 *
	 * @return string
	 */
	public function id() {
		return 'turnstile';
	}

	/**
	 * Verify the token. Only the visitor's own failures stop them: while
	 * Cloudflare cannot be reached, or refuses the site's secret key, they are
	 * let through, and the latter is remembered for the site owner.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return Verdict|null
	 */
	public function inspect( Submission $submission ) {
		if ( ! $this->turnstile->enabled_for( $submission->area ) ) {
			return null;
		}
		$result = $this->turnstile->verify( (string) $submission->token( Turnstile::TOKEN ), $submission->ip );
		if ( 'misconfigured' === $result['status'] ) {
			Turnstile::record_problem( time() );
			return null;
		}
		if ( 'passed' === $result['status'] ) {
			Turnstile::clear_problem();
			return null;
		}
		if ( 'unreachable' === $result['status'] ) {
			return null;
		}
		return Verdict::block(
			'turnstile_' . $result['status'],
			Messages::get( $this->options, Messages::TURNSTILE ),
			array( 'codes' => $result['codes'] )
		);
	}
}
