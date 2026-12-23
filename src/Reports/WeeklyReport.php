<?php
/**
 * The weekly email report.
 *
 * @package Classifence
 */

namespace Classifence\Reports;

use Classifence\Log\Reasons;
use Classifence\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Once a week, when switched on (General tab) and something was stopped (or
 * would have been, in monitor mode), an email to the site owner:
 * the week's numbers with a column per day, what was stopped by group, the
 * top reasons and this month's use of the plan. The chart is plain HTML:
 * nothing is sent to a chart service.
 */
class WeeklyReport {

	const SENT_OPTION = 'classifence_report_sent_at';

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the report.
	 *
	 * @param Options $options The settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * Send the report if it is on and a week has passed (run by the daily job).
	 * A week with nothing to tell passes without an email.
	 *
	 * @param int $now A Unix time.
	 * @return bool Whether it was sent.
	 */
	public function maybe_send( $now ) {
		if ( ! $this->options->get( 'weekly_report' ) ) {
			return false;
		}
		$last = (int) get_option( self::SENT_OPTION, 0 );
		if ( $last > 0 && $now - $last < 7 * DAY_IN_SECONDS - HOUR_IN_SECONDS ) {
			return false;
		}
		update_option( self::SENT_OPTION, $now, false );
		return $this->send( $now );
	}

	/**
	 * The report's address: the one set, else the site's admin email.
	 *
	 * @return string
	 */
	public function recipient() {
		$email = (string) $this->options->get( 'report_email' );
		return is_email( $email ) ? $email : (string) get_option( 'admin_email' );
	}

	/**
	 * Send the report now, unless nothing was stopped.
	 *
	 * @param int $now A Unix time.
	 * @return bool Whether WordPress accepted the email.
	 */
	public function send( $now ) {
		$summary = Summary::build( 7, $now );
		if ( $summary['total'] <= 0 ) {
			return false;
		}
		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = sprintf(
			$summary['stopped'] > 0
				/* translators: 1: site name, 2: number of submissions. */
				? _n( '[%1$s] Classifence stopped %2$s spam or bot submission this week', '[%1$s] Classifence stopped %2$s spam and bot submissions this week', $summary['stopped'], 'classifence' )
				/* translators: 1: site name, 2: number of submissions. */
				: _n( '[%1$s] Classifence would have stopped %2$s spam or bot submission this week', '[%1$s] Classifence would have stopped %2$s spam and bot submissions this week', $summary['monitored'], 'classifence' ),
			$site,
			number_format_i18n( $summary['stopped'] > 0 ? $summary['stopped'] : $summary['monitored'] )
		);
		return wp_mail( $this->recipient(), $subject, $this->html( $summary ), array( 'Content-Type: text/html; charset=UTF-8' ) );
	}

	/**
	 * The email's HTML: the week's numbers, a column per day, what was
	 * stopped, the plan's use, and a link to the Dashboard. No visitor's
	 * email, address or message is in it.
	 *
	 * @param array<string, mixed> $summary As Summary::build() returns it.
	 * @return string
	 */
	public function html( array $summary ) {
		$body = Email::tiles(
			array(
				array( __( 'Checked', 'classifence' ), number_format_i18n( (int) $summary['checked'] ), __( 'submissions', 'classifence' ) ),
				/* translators: %s: a percentage. */
				array( __( 'Spam and bots stopped', 'classifence' ), number_format_i18n( (int) $summary['stopped'] ), sprintf( __( '%s%% of everything checked', 'classifence' ), number_format_i18n( (float) $summary['rate'], 1 ) ) ),
				array( __( 'The week before', 'classifence' ), number_format_i18n( (int) $summary['previous_stopped'] ), __( 'stopped', 'classifence' ) ),
			)
		);
		if ( '' !== $summary['kinds'] ) {
			$body .= '<p style="margin:0 0 20px">' . esc_html(
				sprintf(
					$summary['stopped'] > 0
						/* translators: %s: a list such as "41 form messages, 13 comments, and 4 login attempts". */
						? __( 'Stopped this week: %s.', 'classifence' )
						/* translators: %s: a list such as "41 form messages, 13 comments, and 4 login attempts". */
						: __( 'Would have been stopped this week: %s.', 'classifence' ),
					(string) $summary['kinds']
				)
			) . '</p>';
		}
		$body .= Email::columns( $summary['buckets'] );
		if ( $summary['monitored'] > 0 ) {
			$body .= Email::note(
				sprintf(
					/* translators: %s: number of submissions. */
					_n( 'Monitor mode: %s submission would have been stopped, and was let through.', 'Monitor mode: %s submissions would have been stopped, and were let through.', (int) $summary['monitored'], 'classifence' ),
					number_format_i18n( (int) $summary['monitored'] )
				)
			);
		}
		if ( array() !== $summary['groups'] ) {
			$groups = Reasons::groups();
			$named  = array();
			foreach ( $summary['groups'] as $group => $count ) {
				$named[ $groups[ $group ] ] = (int) $count;
			}
			$body .= Email::heading( __( 'What was stopped', 'classifence' ) ) . Email::bars( $named );
			$body .= Email::heading( __( 'Top reasons', 'classifence' ) ) . '<ul style="margin:0 0 20px;padding-left:20px">';
			foreach ( $summary['reasons'] as $reason => $count ) {
				$body .= '<li>' . esc_html( Reasons::label( (string) $reason ) ) . ': <strong>' . esc_html( number_format_i18n( (int) $count ) ) . '</strong></li>';
			}
			$body .= '</ul>';
		}
		if ( ! empty( $summary['usage'] ) ) {
			$body .= Email::heading( __( 'Your plan this month', 'classifence' ) );
			$plan  = array();
			foreach ( $summary['usage'] as $product => $usage ) {
				if ( null !== $usage['quota'] ) {
					/* translators: 1: the product, 2: checks used, 3: monthly quota. */
					$plan[ sprintf( __( '%1$s (%2$s of %3$s)', 'classifence' ), Summary::product_label( (string) $product ), number_format_i18n( (int) $usage['used'] ), number_format_i18n( (int) $usage['quota'] ) ) ] = Summary::used_percent( (int) $usage['used'], (int) $usage['quota'] );
				}
			}
			$body .= self::percent_bars( $plan );
		}
		$body .= Email::button( admin_url( 'admin.php?page=classifence-dashboard' ), __( 'Open the dashboard', 'classifence' ) );
		return Email::layout(
			__( 'Your week with Classifence', 'classifence' ),
			/* translators: 1: first day, 2: last day. */
			sprintf( __( '%1$s to %2$s', 'classifence' ), (string) $summary['buckets'][0]['title'], (string) $summary['buckets'][ count( $summary['buckets'] ) - 1 ]['title'] ),
			$body,
			__( 'You get this email because the weekly report is on in Classifence, Settings, General.', 'classifence' )
		);
	}

	/**
	 * Bars that show a percentage each, with the label holding the numbers.
	 *
	 * @param array<string, int> $values Label => percent.
	 * @return string
	 */
	private static function percent_bars( array $values ) {
		$html = '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;margin:0 0 8px">';
		foreach ( $values as $label => $percent ) {
			$html .= '<tr><td style="padding:5px 0 2px">' . esc_html( (string) $label ) . '</td></tr><tr><td style="padding:0 0 8px"><div style="background:' . Email::ACCENT_SOFT . ';border-radius:999px"><div style="background:' . ( $percent >= 80 ? Email::WARN : Email::ACCENT ) . ';height:8px;border-radius:999px;width:' . (int) max( 1, $percent ) . '%"></div></div></td></tr>';
		}
		return $html . '</table>';
	}
}
