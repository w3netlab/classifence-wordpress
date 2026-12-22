<?php
/**
 * Locks out an address after failed logins.
 *
 * @package Classifence
 */

namespace Classifence\Protection;

use Classifence\Areas;
use Classifence\Log\Log;
use Classifence\Net\IpRange;
use Classifence\Options;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Stats\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * After a number of failed logins from one address within a window, logins
 * from it are refused for a while, even with the right password. Counted per
 * address, not per user name, so nobody can lock a real user out by failing
 * logins in their name. Covers every login that goes through WordPress's
 * authenticate filter (the login page, XML-RPC, most login plugins).
 */
class LoginLockout {

	const ERROR_CODE = 'classifence_locked';

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Failed logins per address.
	 *
	 * @var Counter
	 */
	private $counter;

	/**
	 * The visitor's address: function (): string.
	 *
	 * @var callable
	 */
	private $ip;

	/**
	 * The clock: function (): int.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Create the lockout.
	 *
	 * @param Options       $options The settings.
	 * @param callable      $ip      The visitor's address.
	 * @param Counter|null  $counter Failed logins per address.
	 * @param callable|null $now     The clock.
	 */
	public function __construct( Options $options, $ip, $counter = null, $now = null ) {
		$this->options = $options;
		$this->ip      = $ip;
		$this->counter = null === $counter ? new Counter( 'classifence_ll_' ) : $counter;
		$this->now     = null === $now ? 'time' : $now;
	}

	/**
	 * Register with WordPress.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'authenticate', array( $this, 'refuse_locked' ), 99, 1 );
		add_action( 'wp_login_failed', array( $this, 'failed' ), 10, 2 );
		add_action( 'wp_login', array( $this, 'succeeded' ), 10, 1 );
	}

	/**
	 * Refuse a login from a locked-out address, whatever the password.
	 *
	 * @param \WP_User|\WP_Error|null $user The result so far.
	 * @return \WP_User|\WP_Error|null
	 */
	public function refuse_locked( $user ) {
		$ip = $this->applicable_ip();
		if ( '' === $ip ) {
			return $user;
		}
		$left = $this->counter->blocked_for( IpRange::counted_as( $ip ), (int) call_user_func( $this->now ) );
		if ( $left <= 0 ) {
			return $user;
		}
		return new \WP_Error(
			self::ERROR_CODE,
			sprintf(
				/* translators: %d: minutes. */
				_n( 'Too many failed logins. Try again in %d minute.', 'Too many failed logins. Try again in %d minutes.', (int) ceil( $left / 60 ), 'classifence' ),
				(int) ceil( $left / 60 )
			)
		);
	}

	/**
	 * Count a failed login; lock the address out once there are too many.
	 *
	 * @param string         $username The user name tried.
	 * @param \WP_Error|null $error    Why it failed.
	 * @return void
	 */
	public function failed( $username, $error = null ) {
		if ( $error instanceof \WP_Error && self::ERROR_CODE === $error->get_error_code() ) {
			return;
			// Refused by the lockout itself: already counted.
		}
		$ip = $this->applicable_ip();
		if ( '' === $ip ) {
			return;
		}
		$who   = IpRange::counted_as( $ip );
		$now   = (int) call_user_func( $this->now );
		$count = $this->counter->hit( $who, (int) $this->options->get( 'login_window_minutes' ) * MINUTE_IN_SECONDS, $now );
		if ( $count < (int) $this->options->get( 'login_max_failures' ) ) {
			return;
		}
		$minutes = (int) $this->options->get( 'login_lockout_minutes' );
		$verdict = Verdict::block(
			'login_lockout',
			'',
			array(
				'failures' => $count,
				'minutes'  => $minutes,
				// The last user name tried, so the owner sees what was attacked.
				'username' => mb_substr( sanitize_user( (string) $username ), 0, 60 ),
			)
		);
		if ( $this->options->monitor_mode() ) {
			$verdict->monitored = true;
		} else {
			$this->counter->block( $who, $minutes * MINUTE_IN_SECONDS, $now );
		}
		$verdict->check = 'login_lockout';
		$this->counter->reset( $who );
		$submission = new Submission(
			array(
				'area' => Areas::LOGIN,
				'ip'   => $ip,
				'name' => (string) $username,
			)
		);
		Log::record( $submission, $verdict );
		Stats::record( $submission, $verdict );
	}

	/**
	 * A successful login clears the address's failures.
	 *
	 * @return void
	 */
	public function succeeded() {
		$ip = (string) call_user_func( $this->ip );
		if ( '' !== $ip ) {
			$this->counter->reset( IpRange::counted_as( $ip ) );
		}
	}

	/**
	 * The visitor's address when the lockout applies to it; empty when it is
	 * off, the address is unknown or on the allowlist.
	 *
	 * @return string
	 */
	private function applicable_ip() {
		if ( ! $this->options->get( 'login_lockout_enabled' ) ) {
			return '';
		}
		$ip = (string) call_user_func( $this->ip );
		if ( '' === $ip || IpRange::in_any( $ip, $this->options->list_of( 'allowed_ips' ) ) ) {
			return '';
		}
		return $ip;
	}
}
