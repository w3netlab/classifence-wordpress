<?php
/**
 * Visitors who always get through.
 *
 * @package Classifence
 */

namespace Classifence\Checks;

use Classifence\Net\IpRange;
use Classifence\Options;
use Classifence\Pipeline\Check;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;

defined( 'ABSPATH' ) || exit;

/**
 * First in line: the Rules tab's allowed addresses and emails skip every other
 * check, and so do signed-in users where the site chose that. By default nobody
 * signed in skips: the owner's first test of a form shows what visitors get.
 */
class AllowlistCheck implements Check {

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the check.
	 *
	 * @param Options $options The settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * The check's ID.
	 *
	 * @return string
	 */
	public function id() {
		return 'allowlist';
	}

	/**
	 * Allow listed visitors.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return Verdict|null
	 */
	public function inspect( Submission $submission ) {
		if ( '' !== $submission->ip && IpRange::in_any( $submission->ip, $this->options->list_of( 'allowed_ips' ) ) ) {
			return Verdict::allow( 'allowlist', array( 'by' => 'ip' ) );
		}
		if ( '' !== $submission->email && self::email_listed( $submission->email, $this->options->list_of( 'allowed_emails' ) ) ) {
			return Verdict::allow( 'allowlist', array( 'by' => 'email' ) );
		}
		if ( $submission->user_id > 0 ) {
			$who = (string) $this->options->get( 'bypass_users' );
			if ( 'users' === $who || ( 'editors' === $who && user_can( $submission->user_id, 'edit_others_posts' ) ) ) {
				return Verdict::allow( 'allowlist', array( 'by' => 'user' ) );
			}
		}
		return null;
	}

	/**
	 * Whether an email is in a list of addresses and @domains; a domain also
	 * covers its subdomains.
	 *
	 * @param string   $email The email.
	 * @param string[] $entries Addresses and @domains, lower case.
	 * @return bool
	 */
	public static function email_listed( $email, array $entries ) {
		$email = strtolower( trim( (string) $email ) );
		if ( in_array( $email, $entries, true ) ) {
			return true;
		}
		$parts = self::split_email( $email );
		if ( null === $parts ) {
			return false;
		}
		foreach ( self::domain_and_parents( $parts[1] ) as $domain ) {
			if ( in_array( '@' . $domain, $entries, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * An email's local part and domain, lower case; null without an @.
	 *
	 * @param string $email The email.
	 * @return array{0: string, 1: string}|null
	 */
	public static function split_email( $email ) {
		$email = strtolower( trim( (string) $email ) );
		$at    = strrpos( $email, '@' );
		if ( false === $at ) {
			return null;
		}
		return array( (string) substr( $email, 0, $at ), (string) substr( $email, $at + 1 ) );
	}

	/**
	 * A domain and the domains it is under: mail.example.com, example.com.
	 * The last label alone (com) is never included.
	 *
	 * @param string $domain The domain.
	 * @return string[]
	 */
	public static function domain_and_parents( $domain ) {
		$labels = explode( '.', strtolower( trim( (string) $domain, '. ' ) ) );
		$out    = array();
		$last   = count( $labels ) - 1;
		for ( $i = 0; $i < $last; $i++ ) {
			$out[] = implode( '.', array_slice( $labels, $i ) );
		}
		return $out;
	}
}
