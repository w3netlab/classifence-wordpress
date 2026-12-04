<?php
/**
 * What to do with a submission.
 *
 * @package Classifence
 */

namespace Classifence\Pipeline;

defined( 'ABSPATH' ) || exit;

/**
 * A check's decision: allow, block (refuse with a message), spam (keep it, in
 * the spam folder where the form has one) or hold (keep it for review).
 */
class Verdict {

	const ALLOW = 'allow';
	const BLOCK = 'block';
	const SPAM  = 'spam';
	const HOLD  = 'hold';

	/**
	 * One of the constants.
	 *
	 * @var string
	 */
	public $action;

	/**
	 * Why, as a code: country, disposable_email, ai_spam, rate_limit, …
	 *
	 * @var string
	 */
	public $reason;

	/**
	 * The message for the visitor, when they are refused.
	 *
	 * @var string
	 */
	public $message;

	/**
	 * Details for the log (the country, the API's signals, …); nothing secret.
	 *
	 * @var array<string, mixed>
	 */
	public $details;

	/**
	 * True when monitor mode turned a decision into allow: logged, not applied.
	 *
	 * @var bool
	 */
	public $monitored = false;

	/**
	 * The check that decided, filled in by the pipeline.
	 *
	 * @var string
	 */
	public $check = '';

	/**
	 * Create a verdict.
	 *
	 * @param string               $action  One of the constants.
	 * @param string               $reason  Reason code.
	 * @param string               $message Message for the visitor.
	 * @param array<string, mixed> $details Details for the log.
	 */
	public function __construct( $action, $reason = '', $message = '', array $details = array() ) {
		$this->action  = in_array( $action, array( self::ALLOW, self::BLOCK, self::SPAM, self::HOLD ), true ) ? $action : self::ALLOW;
		$this->reason  = (string) $reason;
		$this->message = (string) $message;
		$this->details = $details;
	}

	/**
	 * Let it through.
	 *
	 * @param string               $reason  Why, if it matters (allowlist, api_unavailable).
	 * @param array<string, mixed> $details Details for the log.
	 * @return self
	 */
	public static function allow( $reason = '', array $details = array() ) {
		return new self( self::ALLOW, $reason, '', $details );
	}

	/**
	 * Refuse it, with a message for the visitor.
	 *
	 * @param string               $reason  Reason code.
	 * @param string               $message Message for the visitor.
	 * @param array<string, mixed> $details Details for the log.
	 * @return self
	 */
	public static function block( $reason, $message, array $details = array() ) {
		return new self( self::BLOCK, $reason, $message, $details );
	}

	/**
	 * Whether the submission is stopped or set aside (anything but allow).
	 *
	 * @return bool
	 */
	public function stops() {
		return self::ALLOW !== $this->action;
	}
}
