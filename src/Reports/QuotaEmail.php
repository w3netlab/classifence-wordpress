<?php
/**
 * The email that says a monthly quota is used up.
 *
 * @package Classifence
 */

namespace Classifence\Reports;

use Classifence\Admin\Upgrade;
use Classifence\Connection;
use Classifence\Options;
use Classifence\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * When a product's month is used up, its checks are skipped and submissions
 * are let through on the site's own checks only, so the site owner should
 * know the day it happens, not at the next weekly report. One plain email,
 * at most once a month per product, to the report address; off with the
 * quota_email setting. It names what stopped and how to get more checks.
 *
 * It is triggered by the API's quota_exceeded answer (Connection::record_issue
 * schedules a check a minute later, outside the visitor's request) and by
 * the daily usage refresh.
 */
class QuotaEmail {

	/**
	 * Product => the month (Y-m) its email was sent.
	 */
	const SENT_OPTION = 'classifence_quota_email_sent';

	/**
	 * The one-off check scheduled when the API says the quota is used up.
	 */
	const CHECK_ACTION = 'classifence_quota_check';

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the email.
	 *
	 * @param Options $options The settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * Hook the scheduled check.
	 *
	 * @return void
	 */
	public function register() {
		add_action( self::CHECK_ACTION, array( $this, 'check_now' ) );
	}

	/**
	 * Schedule a check a minute from now, once: called when the API answers
	 * quota_exceeded while checking a visitor.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CHECK_ACTION ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CHECK_ACTION );
		}
	}

	/**
	 * The scheduled check: refresh this month's usage, then send if due.
	 *
	 * @return void
	 */
	public function check_now() {
		if ( '' === $this->options->api_key() ) {
			return;
		}
		Connection::refresh( Plugin::instance()->client() );
		$this->maybe_send( time() );
	}

	/**
	 * Send the email for the products used up this month that have not had
	 * one yet.
	 *
	 * @param int $now A Unix time.
	 * @return string[] The products the email was sent for.
	 */
	public function maybe_send( $now ) {
		if ( ! $this->options->get( 'quota_email' ) ) {
			return array();
		}
		$due = $this->due( Connection::status(), $now );
		if ( array() === $due ) {
			return array();
		}
		$status = Connection::status();
		if ( ! wp_mail( ( new WeeklyReport( $this->options ) )->recipient(), $this->subject( $due ), $this->body( $due, $status ), array( 'Content-Type: text/plain; charset=UTF-8' ) ) ) {
			return array();
		}
		$sent  = get_option( self::SENT_OPTION, array() );
		$sent  = is_array( $sent ) ? $sent : array();
		$month = gmdate( 'Y-m', $now );
		foreach ( $due as $product ) {
			$sent[ $product ] = $month;
		}
		update_option( self::SENT_OPTION, $sent, false );
		return $due;
	}

	/**
	 * The products whose quota is used up and whose email was not sent this
	 * month.
	 *
	 * @param array<string, mixed> $status The last connection test.
	 * @param int                  $now    A Unix time.
	 * @return string[]
	 */
	public function due( array $status, $now ) {
		if ( empty( $status['ok'] ) || ! isset( $status['products'] ) || ! is_array( $status['products'] ) ) {
			return array();
		}
		$sent  = get_option( self::SENT_OPTION, array() );
		$sent  = is_array( $sent ) ? $sent : array();
		$month = gmdate( 'Y-m', $now );
		$due   = array();
		foreach ( array_keys( self::effects() ) as $product ) {
			$item = isset( $status['products'][ $product ] ) && is_array( $status['products'][ $product ] ) ? $status['products'][ $product ] : array();
			if ( ! isset( $item['quota'] ) || (int) $item['quota'] <= 0 ) {
				continue;
			}
			$used = isset( $item['used'] ) ? (int) $item['used'] : 0;
			if ( $used >= (int) $item['quota'] && ( ! isset( $sent[ $product ] ) || $sent[ $product ] !== $month ) ) {
				$due[] = $product;
			}
		}
		return $due;
	}

	/**
	 * Each product: its name, and what stops while its quota is used up.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function effects() {
		return array(
			'messages' => array( __( 'AI analyses', 'classifence' ), __( 'AI spam detection and smart routing are skipped: messages are not checked for spam or sent to a team.', 'classifence' ) ),
			'email'    => array( __( 'Disposable email checks', 'classifence' ), __( 'Temporary email addresses are no longer refused.', 'classifence' ) ),
			'ip'       => array( __( 'IP lookups', 'classifence' ), __( 'Lead locations count countries only, from the country database.', 'classifence' ) ),
		);
	}

	/**
	 * The subject.
	 *
	 * @param string[] $due The products used up.
	 * @return string
	 */
	private function subject( array $due ) {
		$effects = self::effects();
		$names   = array();
		foreach ( $due as $product ) {
			$names[] = $effects[ $product ][0];
		}
		return sprintf(
			/* translators: 1: the site's name, 2: products, such as "AI analyses". */
			__( '[%1$s] Classifence: this month\'s %2$s are used up', 'classifence' ),
			wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ),
			implode( ', ', $names )
		);
	}

	/**
	 * The plain-text body.
	 *
	 * @param string[]             $due    The products used up.
	 * @param array<string, mixed> $status The last connection test.
	 * @return string
	 */
	private function body( array $due, array $status ) {
		$effects = self::effects();
		$lines   = array(
			sprintf(
				/* translators: %s: the site's address. */
				__( 'Classifence on %s has used this month\'s quota for:', 'classifence' ),
				home_url( '/' )
			),
			'',
		);
		foreach ( $due as $product ) {
			$item    = $status['products'][ $product ];
			$lines[] = sprintf(
				/* translators: 1: a product, 2: checks used, 3: the monthly quota. */
				__( '- %1$s: %2$s of %3$s used.', 'classifence' ),
				$effects[ $product ][0],
				number_format_i18n( (int) $item['used'] ),
				number_format_i18n( (int) $item['quota'] )
			) . ' ' . $effects[ $product ][1];
		}
		$renews  = isset( $status['period_end'] ) ? strtotime( (string) $status['period_end'] ) : false;
		$lines[] = '';
		if ( false !== $renews ) {
			/* translators: %s: a date. */
			$lines[] = sprintf( __( 'Until the quota renews on %s, the site\'s own checks keep working: bot traps, rate limits, login protection, Turnstile and your rules.', 'classifence' ), date_i18n( (string) get_option( 'date_format' ), (int) $renews ) );
		} else {
			$lines[] = __( 'Until the quota renews, the site\'s own checks keep working: bot traps, rate limits, login protection, Turnstile and your rules.', 'classifence' );
		}
		$lines[] = '';
		/* translators: %s: an address. */
		$lines[] = sprintf( __( 'To keep every check running now, upgrade your plan: %s', 'classifence' ), Upgrade::BILLING_URL );
		/* translators: %s: an address. */
		$lines[] = sprintf( __( 'Compare plans: %s', 'classifence' ), Upgrade::PRICING_URL );
		$lines[] = '';
		$lines[] = __( 'This email comes at most once a month for each check. Turn it off in Classifence, Settings, General.', 'classifence' );
		return implode( "\n", $lines );
	}
}
