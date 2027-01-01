<?php
/**
 * Reasons in words.
 *
 * @package Classifence
 */

namespace Classifence\Log;

use Classifence\Areas;
use Classifence\Pipeline\Verdict;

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
			'trap_missing'        => array( __( 'Bot trap: sent without the form', 'classifence' ), 'bots' ),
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
			'relay_email'         => array( __( 'Email relay address', 'classifence' ), 'email' ),
			'ai_spam'             => array( __( 'AI spam detection', 'classifence' ), 'ai' ),
		);
	}

	/**
	 * What happened to a stopped submission, in words. Only comments have a Spam
	 * folder: a message sent through a form is refused, whatever the check said.
	 *
	 * @param string $action The verdict's action.
	 * @param string $area   Where it was sent.
	 * @return string
	 */
	public static function decision( $action, $area ) {
		if ( Verdict::HOLD === $action ) {
			return __( 'Held for review', 'classifence' );
		}
		if ( Verdict::SPAM === $action && Areas::COMMENT === $area ) {
			return __( 'Marked as spam', 'classifence' );
		}
		return __( 'Refused', 'classifence' );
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
			'email'     => __( 'Disposable or invalid email', 'classifence' ),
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
	 * The reasons of a group.
	 *
	 * @param string $group A group slug.
	 * @return string[]
	 */
	public static function in_group( $group ) {
		$out = array();
		foreach ( self::all() as $code => $reason ) {
			if ( $reason[1] === $group ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/**
	 * What a reason means, and what to do when it caught a real person.
	 *
	 * @param string $reason The code.
	 * @return array{0: string, 1: string} Meaning, and the fix for a mistake.
	 */
	public static function explain( $reason ) {
		$allow = __( 'If this was a real person, always allow their email or address below.', 'classifence' );
		$texts = array(
			'honeypot'            => array( __( 'A field hidden from people was filled in. Browsers leave it empty; bots fill in every field they find.', 'classifence' ), __( 'Real people almost never trip this. Some browser autofill extensions can; always allow the person below.', 'classifence' ) ),
			'too_fast'            => array( __( 'The form was sent sooner after the page opened than a person can type it (Protection, Traps and limits).', 'classifence' ), __( 'If people with saved autofill are caught, lower the minimum time on Protection, Traps and limits.', 'classifence' ) ),
			'trap_tampered'       => array( __( 'The form\'s hidden time stamp was changed or copied from another page, as bots that replay forms do.', 'classifence' ), __( 'A page cache that keeps the form for more than a day can cause this: clear the cache.', 'classifence' ) ),
			'trap_missing'        => array( __( 'The comment came without the hidden fields of your comment form, as from bots that never open the page. It waits for you in Comments instead of being published.', 'classifence' ), __( 'Approve it in Comments. If real visitors are held, clear your page cache; a theme with a comment form of its own can cause it too.', 'classifence' ) ),
			'rate_limit'          => array( __( 'This address sent more submissions in a short time than the rate limit allows, so it was paused for a few minutes.', 'classifence' ), __( 'Raise the limit on Protection, Traps and limits if people share an address (an office, a school).', 'classifence' ) ),
			'login_lockout'       => array( __( 'Too many failed logins from this address; logins from it are paused for a while.', 'classifence' ), $allow ),
			'country'             => array( __( 'The visitor\'s country is not accepted by your country rule.', 'classifence' ), __( 'Change the countries on Protection, Countries, or always allow the address below.', 'classifence' ) ),
			'turnstile_missing'   => array( __( 'The form came back without Turnstile\'s check, which bots that post forms directly cannot pass.', 'classifence' ), __( 'If you use a page cache, clear it after turning Turnstile on, so every page shows the widget.', 'classifence' ) ),
			'turnstile_failed'    => array( __( 'Cloudflare Turnstile did not accept the visitor\'s browser check.', 'classifence' ), $allow ),
			'blocked_ip'          => array( __( 'The address is on your block list (Rules).', 'classifence' ), __( 'Remove it from the block list on the Rules tab.', 'classifence' ) ),
			'blocked_domain'      => array( __( 'The email\'s domain is on your block list (Rules).', 'classifence' ), __( 'Remove the domain from the block list on the Rules tab.', 'classifence' ) ),
			'blocked_email'       => array( __( 'The email address is on your block list (Rules).', 'classifence' ), __( 'Remove it from the block list on the Rules tab.', 'classifence' ) ),
			'plus_alias'          => array( __( 'The email uses a plus-address (name+tag@), which you chose to refuse.', 'classifence' ), __( 'Turn the plus-address rule off on the Rules tab, or always allow the email below.', 'classifence' ) ),
			'suspicious_gmail'    => array( __( 'The Gmail address looks made up (many dots or digits), which you chose to refuse.', 'classifence' ), __( 'Turn the Gmail rule off on the Rules tab, or always allow the email below.', 'classifence' ) ),
			'blocked_keyword'     => array( __( 'The message holds a word from your block list (Rules).', 'classifence' ), __( 'Make the word more specific on the Rules tab.', 'classifence' ) ),
			'too_many_links'      => array( __( 'The message holds more links than you allow (Rules).', 'classifence' ), __( 'Raise the link limit on the Rules tab.', 'classifence' ) ),
			'disposable_email'    => array( __( 'Classifence knows the email\'s domain as a temporary (disposable) email service.', 'classifence' ), __( 'If the domain is a real mail provider, report it below: people check reports before the list changes.', 'classifence' ) ),
			'undeliverable_email' => array( __( 'The email\'s domain has no mail server, so nothing sent to it could arrive. Often a typo.', 'classifence' ), $allow ),
			'relay_email'         => array( __( 'The email belongs to a relay service, such as Firefox Relay or Apple Hide My Email, which you chose to refuse.', 'classifence' ), __( 'Real people use these for privacy: turn the setting off on AI and email, or always allow the email below.', 'classifence' ) ),
			'ai_spam'             => array( __( 'Classifence\'s AI read the message and judged it spam.', 'classifence' ), __( 'If this was a real message, always allow the sender below. A Custom profile (AI and email) can teach the AI what your business expects.', 'classifence' ) ),
		);
		return isset( $texts[ $reason ] ) ? $texts[ $reason ] : array( __( 'A check stopped this submission.', 'classifence' ), $allow );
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
