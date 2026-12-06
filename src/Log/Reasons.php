<?php
/**
 * Reasons in words.
 *
 * @package Classifence
 */

namespace Classifence\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Each reason code the checks log, in words for the site owner, and the
 * group it belongs to for the dashboard and the weekly report.
 */
class Reasons {

	/**
	 * Reason => array( label, group ).
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function all() {
		return array(
			'honeypot'            => array( __( 'Bot trap: hidden field filled in', 'classifence' ), 'bots' ),
			'too_fast'            => array( __( 'Bot trap: sent too fast', 'classifence' ), 'bots' ),
			'trap_tampered'       => array( __( 'Bot trap: forged time stamp', 'classifence' ), 'bots' ),
			'rate_limit'          => array( __( 'Too many submissions', 'classifence' ), 'limits' ),
			'login_lockout'       => array( __( 'Login lockout', 'classifence' ), 'limits' ),
			'country'             => array( __( 'Country rule', 'classifence' ), 'country' ),
			'turnstile_missing'   => array( __( 'Turnstile: no check sent', 'classifence' ), 'turnstile' ),
			'turnstile_failed'    => array( __( 'Turnstile: check failed', 'classifence' ), 'turnstile' ),
			'blocked_ip'          => array( __( 'Blocked IP address', 'classifence' ), 'rules' ),
			'blocked_domain'      => array( __( 'Blocked email domain', 'classifence' ), 'rules' ),
			'blocked_email'       => array( __( 'Blocked email address', 'classifence' ), 'rules' ),
			'plus_alias'          => array( __( 'Plus-address', 'classifence' ), 'rules' ),
			'suspicious_gmail'    => array( __( 'Suspicious Gmail address', 'classifence' ), 'rules' ),
			'blocked_keyword'     => array( __( 'Blocked word', 'classifence' ), 'rules' ),
			'too_many_links'      => array( __( 'Too many links', 'classifence' ), 'rules' ),
			'disposable_email'    => array( __( 'Disposable email address', 'classifence' ), 'email' ),
			'undeliverable_email' => array( __( 'Email domain cannot receive mail', 'classifence' ), 'email' ),
			'ai_spam'             => array( __( 'AI spam detection', 'classifence' ), 'ai' ),
		);
	}

	/**
	 * The groups, in display order: slug => label.
	 *
	 * @return array<string, string>
	 */
	public static function groups() {
		return array(
			'bots'      => __( 'Bots caught by the traps', 'classifence' ),
			'ai'        => __( 'AI spam', 'classifence' ),
			'email'     => __( 'Disposable email', 'classifence' ),
			'rules'     => __( 'Your rules', 'classifence' ),
			'country'   => __( 'Country rule', 'classifence' ),
			'turnstile' => __( 'Turnstile', 'classifence' ),
			'limits'    => __( 'Rate limits and lockouts', 'classifence' ),
			'other'     => __( 'Other', 'classifence' ),
		);
	}

	/**
	 * A reason in words.
	 *
	 * @param string $reason The code.
	 * @return string
	 */
	public static function label( $reason ) {
		$all = self::all();
		return isset( $all[ $reason ] ) ? $all[ $reason ][0] : (string) $reason;
	}

	/**
	 * A reason's group, or other when unknown.
	 *
	 * @param string $reason The reason.
	 * @return string
	 */
	public static function group( $reason ) {
		$all = self::all();
		return isset( $all[ $reason ] ) ? $all[ $reason ][1] : 'other';
	}

	/**
	 * Counts per reason, added up per group, in display order, without empty groups.
	 *
	 * @param array<string, int> $by_reason Counts per reason.
	 * @return array<string, int> Group slug => count.
	 */
	public static function by_group( array $by_reason ) {
		$all = self::all();
		$out = array_fill_keys( array_keys( self::groups() ), 0 );
		foreach ( $by_reason as $reason => $count ) {
			$group          = isset( $all[ $reason ] ) ? $all[ $reason ][1] : 'other';
			$out[ $group ] += (int) $count;
		}
		return array_filter( $out );
	}
}
