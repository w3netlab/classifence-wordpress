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
 * Once a week, when switched on (General tab), an email to the site owner:
 * what was stopped by group, the top reasons, and this month's use of the
 * plan. The bars are plain HTML: nothing is sent to a chart service.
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
	 * Send the report now.
	 *
	 * @param int $now A Unix time.
	 * @return bool Whether WordPress accepted the email.
	 */
	public function send( $now ) {
		$summary = Summary::build( 7, $now );
		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = sprintf(
			/* translators: 1: site name, 2: number of submissions. */
			_n( '[%1$s] Classifence stopped %2$s submission this week', '[%1$s] Classifence stopped %2$s submissions this week', $summary['total'], 'classifence' ),
			$site,
			number_format_i18n( $summary['total'] )
		);
		return wp_mail( $this->recipient(), $subject, $this->html( $summary, $site ), array( 'Content-Type: text/html; charset=UTF-8' ) );
	}

	/**
	 * The email's HTML, with inline styles only (mail programs ignore stylesheets).
	 *
	 * @param array<string, mixed> $summary As Summary::build() returns it.
	 * @param string               $site    The site's name.
	 * @return string
	 */
	public function html( array $summary, $site ) {
		$groups = Reasons::groups();
		$max    = array() === $summary['groups'] ? 0 : max( $summary['groups'] );
		$html   = '<div style="font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;max-width:560px;margin:0 auto;color:#1d2327">';
		$html  .= '<h2 style="margin:0 0 4px">' . esc_html__( 'Your week with Classifence', 'classifence' ) . '</h2>';
		$html  .= '<p style="margin:0 0 16px;color:#50575e">' . esc_html( $site ) . '</p>';
		$html  .= '<p style="font-size:28px;margin:0"><strong>' . esc_html( number_format_i18n( (int) $summary['total'] ) ) . '</strong></p>';
		$html  .= '<p style="margin:0 0 16px">' . esc_html__( 'submissions stopped in the last 7 days', 'classifence' );
		if ( $summary['monitored'] > 0 ) {
			$html .= ' ' . esc_html(
				sprintf(
					/* translators: %d: count. */
					__( '(%d in monitor mode: logged, let through)', 'classifence' ),
					(int) $summary['monitored']
				)
			);
		}
		$html .= '</p>';
		if ( $max > 0 ) {
			$html .= '<table role="presentation" style="width:100%;border-collapse:collapse">';
			foreach ( $summary['groups'] as $group => $count ) {
				$html .= sprintf(
					'<tr><td style="padding:4px 8px 4px 0;width:45%%">%1$s</td><td style="padding:4px 0"><div style="background:#2271b1;height:12px;border-radius:2px;width:%2$d%%"></div></td><td style="padding:4px 0 4px 8px;text-align:right">%3$s</td></tr>',
					esc_html( $groups[ $group ] ),
					(int) Summary::percent( (int) $count, (int) $max ),
					esc_html( number_format_i18n( (int) $count ) )
				);
			}
			$html .= '</table>';
			$html .= '<h3 style="margin:20px 0 6px">' . esc_html__( 'Top reasons', 'classifence' ) . '</h3><ul style="margin:0;padding-left:20px">';
			foreach ( $summary['reasons'] as $reason => $count ) {
				$html .= '<li>' . esc_html( Reasons::label( (string) $reason ) ) . ': ' . esc_html( number_format_i18n( (int) $count ) ) . '</li>';
			}
			$html .= '</ul>';
		} else {
			$html .= '<p>' . esc_html__( 'Nothing was stopped this week.', 'classifence' ) . '</p>';
		}
		if ( ! empty( $summary['usage'] ) ) {
			$html .= '<h3 style="margin:20px 0 6px">' . esc_html__( 'Your plan this month', 'classifence' ) . '</h3><ul style="margin:0;padding-left:20px">';
			foreach ( $summary['usage'] as $product => $usage ) {
				$html .= '<li>' . esc_html( Summary::product_label( (string) $product ) ) . ': ' . esc_html( number_format_i18n( (int) $usage['used'] ) )
					. ( null === $usage['quota'] ? '' : ' / ' . esc_html( number_format_i18n( (int) $usage['quota'] ) ) ) . '</li>';
			}
			$html .= '</ul><p style="color:#50575e;font-size:12px">' . esc_html__( 'As of the last connection test on the Connection tab.', 'classifence' ) . '</p>';
		}
		$html .= sprintf(
			'<p style="margin-top:24px"><a href="%1$s" style="color:#2271b1">%2$s</a></p>',
			esc_url( admin_url( 'admin.php?page=classifence-log' ) ),
			esc_html__( 'Open the activity log', 'classifence' )
		);
		$html .= '<p style="color:#8c8f94;font-size:12px">' . esc_html__( 'You get this email because the weekly report is on in Classifence → General.', 'classifence' ) . '</p>';
		return $html . '</div>';
	}
}
