<?php
/**
 * The attack alert email.
 *
 * @package Classifence
 */

namespace Classifence\Reports;

use Classifence\Admin\DashboardPage;
use Classifence\Country\Countries;
use Classifence\Log\Log;
use Classifence\Log\Reasons;
use Classifence\Options;

defined( 'ABSPATH' ) || exit;

/**
 * When switched on (General tab), an email to the site owner when more
 * submissions than the set number are stopped within an hour: how many, why,
 * on which forms and from which countries, and what can help.
 *
 * It costs a stopped visitor's request almost nothing: the count is looked
 * at most every 5 minutes, and the email is sent by WordPress's scheduler,
 * never during the visitor's request. At most one email every 6 hours.
 */
class AttackAlert {

	const SENT_OPTION       = 'classifence_alert_sent_at';
	const CHECKED_TRANSIENT = 'classifence_alert_checked';
	const SEND_ACTION       = 'classifence_send_attack_alert';

	/**
	 * Seconds between two emails at least.
	 */
	const COOLDOWN = 21600;

	/**
	 * Seconds between two looks at the count.
	 */
	const CHECK_EVERY = 300;

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the alert.
	 *
	 * @param Options $options The settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * Register with WordPress.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'classifence_stopped', array( $this, 'on_stopped' ), 20, 0 );
		add_action( self::SEND_ACTION, array( $this, 'send_now' ) );
	}

	/**
	 * A submission was stopped: look at the count, now and then.
	 *
	 * @return void
	 */
	public function on_stopped() {
		$this->maybe_schedule( time() );
	}

	/**
	 * Schedule the email when the hour's count reached the limit.
	 *
	 * @param int $now A Unix time.
	 * @return bool Whether the email was scheduled.
	 */
	public function maybe_schedule( $now ) {
		if ( ! $this->options->get( 'attack_alert' ) || false !== get_transient( self::CHECKED_TRANSIENT ) ) {
			return false;
		}
		set_transient( self::CHECKED_TRANSIENT, 1, self::CHECK_EVERY );
		if ( ! $this->due( $now ) ) {
			return false;
		}
		if ( ! wp_next_scheduled( self::SEND_ACTION ) ) {
			wp_schedule_single_event( $now, self::SEND_ACTION );
		}
		return true;
	}

	/**
	 * Whether an email is due: the limit reached, and none sent lately.
	 *
	 * @param int $now A Unix time.
	 * @return bool
	 */
	public function due( $now ) {
		$last = (int) get_option( self::SENT_OPTION, 0 );
		if ( $last > 0 && $now - $last < self::COOLDOWN ) {
			return false;
		}
		return $this->count( $now ) >= (int) $this->options->get( 'attack_alert_threshold' );
	}

	/**
	 * Submissions stopped (or only logged, in monitor mode) in the last hour.
	 *
	 * @param int $now A Unix time.
	 * @return int
	 */
	public function count( $now ) {
		return Log::counts_since( $now - HOUR_IN_SECONDS )['total'];
	}

	/**
	 * The scheduler's call.
	 *
	 * @return void
	 */
	public function send_now() {
		$this->send( time() );
	}

	/**
	 * Send the email, if it is on and due.
	 *
	 * @param int $now A Unix time.
	 * @return bool Whether WordPress accepted the email.
	 */
	public function send( $now ) {
		if ( ! $this->options->get( 'attack_alert' ) || ! $this->due( $now ) ) {
			return false;
		}
		update_option( self::SENT_OPTION, $now, false );
		$counts  = Log::counts_since( $now - HOUR_IN_SECONDS );
		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = sprintf(
			$counts['total'] > $counts['monitored']
				/* translators: 1: site name, 2: number of submissions. */
				? _n( '[%1$s] Classifence stopped %2$s spam or bot submission in the last hour', '[%1$s] Classifence stopped %2$s spam and bot submissions in the last hour', $counts['total'], 'classifence' )
				/* translators: 1: site name, 2: number of submissions. */
				: _n( '[%1$s] Classifence would have stopped %2$s spam or bot submission in the last hour', '[%1$s] Classifence would have stopped %2$s spam and bot submissions in the last hour', $counts['total'], 'classifence' ),
			$site,
			number_format_i18n( $counts['total'] )
		);
		return wp_mail( ( new WeeklyReport( $this->options ) )->recipient(), $subject, $this->html( $counts, Log::sources_since( $now - HOUR_IN_SECONDS ), $now ), array( 'Content-Type: text/html; charset=UTF-8' ) );
	}

	/**
	 * The email's HTML. No visitor's email, address or message is in it.
	 *
	 * @param array{reasons: array<string, int>, total: int, monitored: int}  $counts  The hour's counts.
	 * @param array{forms: array<string, int>, countries: array<string, int>} $sources Where they came from.
	 * @param int                                                             $now     A Unix time.
	 * @return string
	 */
	public function html( array $counts, array $sources, $now ) {
		$week    = DashboardPage::overview( 7, $now );
		$usual   = ( $week['stopped'] + $week['monitored'] ) / ( 7 * 24 );
		$reasons = array();
		foreach ( array_slice( $counts['reasons'], 0, 6, true ) as $reason => $count ) {
			$reasons[ Reasons::label( (string) $reason ) ] = (int) $count;
		}
		$forms = array();
		foreach ( array_slice( $sources['forms'], 0, 5, true ) as $key => $count ) {
			$parts = array_pad( explode( '|', (string) $key, 3 ), 3, '' );
			$forms[ DashboardPage::form_name( $parts[0], $parts[1], $parts[2] ) ] = (int) $count;
		}
		$names     = Countries::all();
		$countries = array();
		foreach ( array_slice( $sources['countries'], 0, 5, true ) as $code => $count ) {
			$countries[ isset( $names[ $code ] ) ? $names[ $code ] : (string) $code ] = (int) $count;
		}

		$body = Email::tiles(
			array(
				array( $counts['total'] > $counts['monitored'] ? __( 'Stopped in the last hour', 'classifence' ) : __( 'Caught in the last hour', 'classifence' ), number_format_i18n( $counts['total'] ), __( 'spam and bot submissions', 'classifence' ) ),
				array( __( 'Usually', 'classifence' ), number_format_i18n( $usual, $usual < 10 ? 1 : 0 ), __( 'an hour, over the last 7 days', 'classifence' ) ),
			)
		);
		if ( $counts['monitored'] > 0 ) {
			$body .= Email::note( __( 'Monitor mode is on: these submissions were logged and let through. Turn it off in Classifence, Settings, General to stop them.', 'classifence' ) );
		} else {
			$body .= '<p style="margin:0 0 20px">' . esc_html__( 'Classifence stopped them: nothing needs doing to keep them out. This is a heads-up, in case you want to look closer.', 'classifence' ) . '</p>';
		}
		$body .= Email::heading( __( 'Why they were stopped', 'classifence' ) ) . Email::bars( $reasons );
		if ( array() !== $forms ) {
			$body .= Email::heading( __( 'Forms', 'classifence' ) ) . Email::bars( $forms );
		}
		if ( array() !== $countries ) {
			$body .= Email::heading( __( 'Countries', 'classifence' ) ) . Email::bars( $countries );
		}
		$tips = $this->tips( $counts['reasons'], $sources['countries'] );
		if ( array() !== $tips ) {
			$body .= Email::heading( __( 'What can help', 'classifence' ) ) . '<ul style="margin:0 0 8px;padding-left:20px">';
			foreach ( $tips as $tip ) {
				$body .= '<li style="margin:0 0 4px">' . esc_html( $tip ) . '</li>';
			}
			$body .= '</ul>';
		}
		$body .= Email::button( admin_url( 'admin.php?page=classifence-log' ), __( 'Open the activity log', 'classifence' ) );
		return Email::layout(
			$counts['total'] > $counts['monitored'] ? __( 'Many submissions are being stopped', 'classifence' ) : __( 'Many spam and bot submissions are arriving', 'classifence' ),
			/* translators: %s: a time of day. */
			sprintf( __( 'The hour up to %s', 'classifence' ), wp_date( (string) get_option( 'time_format' ), $now ) ),
			$body,
			sprintf(
				/* translators: %s: number of submissions. */
				__( 'You get this email because attack alerts are on in Classifence, Settings, General, for more than %s stopped submissions in an hour. At most one every 6 hours.', 'classifence' ),
				number_format_i18n( (int) $this->options->get( 'attack_alert_threshold' ) )
			)
		);
	}

	/**
	 * Suggestions that fit what is happening and what is not on yet.
	 *
	 * @param array<string, int> $reasons   The hour's counts per reason.
	 * @param array<string, int> $countries The hour's counts per country.
	 * @return string[]
	 */
	public function tips( array $reasons, array $countries ) {
		$tips  = array();
		$total = max( 1, array_sum( $reasons ) );
		if ( '' === $this->options->turnstile_site_key() || array() === $this->options->strings( 'turnstile_areas' ) ) {
			$tips[] = __( 'Cloudflare Turnstile (free) stops most bots before any other check: set it up in Classifence, Protection, Turnstile.', 'classifence' );
		}
		$top = array() === $countries ? 0 : (int) reset( $countries );
		if ( 'off' === $this->options->get( 'country_mode' ) && $top > 0.6 * $total ) {
			$tips[] = __( 'Most of them come from one country. If your visitors do not, a country rule (Protection, Countries) can refuse it.', 'classifence' );
		}
		$limited = ( isset( $reasons['rate_limit'] ) ? $reasons['rate_limit'] : 0 ) + ( isset( $reasons['login_lockout'] ) ? $reasons['login_lockout'] : 0 );
		if ( $limited > 0.5 * $total ) {
			$tips[] = __( 'Most were paused by the rate limit or login lockout: someone is trying many times. Longer pauses (Protection, Traps and limits) slow them further.', 'classifence' );
		}
		if ( '' === $this->options->api_key() ) {
			$tips[] = __( 'A free Classifence key adds AI spam detection and disposable email detection, for what the site\'s own checks miss.', 'classifence' );
		}
		return $tips;
	}
}
