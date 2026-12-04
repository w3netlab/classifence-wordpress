<?php
/**
 * The site's own block lists and email rules.
 *
 * @package Classifence
 */

namespace Classifence\Checks;

use Classifence\Messages;
use Classifence\Net\IpRange;
use Classifence\Options;
use Classifence\Pipeline\Check;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;

defined( 'ABSPATH' ) || exit;

/**
 * Blocked addresses (IPs and networks), blocked emails and email domains
 * (with their subdomains), plus-aliases (name+tag@) and suspicious Gmail
 * addresses, when those rules are on.
 */
class ListCheck implements Check {

	const GMAIL_DOMAINS = array( 'gmail.com', 'googlemail.com' );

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
		return 'lists';
	}

	/**
	 * Apply the lists and email rules.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return Verdict|null
	 */
	public function inspect( Submission $submission ) {
		$message = Messages::get( $this->options, Messages::BLOCKED );
		if ( '' !== $submission->ip && IpRange::in_any( $submission->ip, $this->options->list_of( 'blocked_ips' ) ) ) {
			return Verdict::block( 'blocked_ip', $message );
		}
		$email = strtolower( $submission->email );
		$parts = AllowlistCheck::split_email( $email );
		if ( null === $parts ) {
			return null;
		}
		list( $local, $domain ) = $parts;
		if ( AllowlistCheck::email_listed( $email, $this->options->list_of( 'blocked_emails' ) ) ) {
			return Verdict::block( 'blocked_email', $message );
		}
		$blocked_domains = $this->options->list_of( 'blocked_domains' );
		foreach ( AllowlistCheck::domain_and_parents( $domain ) as $candidate ) {
			if ( in_array( $candidate, $blocked_domains, true ) ) {
				return Verdict::block( 'blocked_domain', $message, array( 'domain' => $candidate ) );
			}
		}
		if ( $this->options->get( 'block_plus_alias' ) && false !== strpos( $local, '+' ) ) {
			return Verdict::block( 'plus_alias', $message );
		}
		if ( $this->options->get( 'block_suspicious_gmail' ) && in_array( $domain, self::GMAIL_DOMAINS, true ) && self::suspicious_gmail( $local ) ) {
			return Verdict::block( 'suspicious_gmail', $message );
		}
		return null;
	}

	/**
	 * Whether a Gmail name looks generated: dots or a plus-tag hiding letters
	 * whose frequencies are far from English ones (SecureForm7's test).
	 *
	 * @param string $local The part before @.
	 * @return bool
	 */
	public static function suspicious_gmail( $local ) {
		$local = strtolower( (string) $local );
		$plus  = false !== strpos( $local, '+' );
		$dots  = substr_count( $local, '.' );
		if ( ! $plus && $dots <= 3 ) {
			return false;
		}
		$deviation = self::frequency_deviation( $local );
		return $plus ? $deviation > 7 : $deviation > 9;
	}

	/**
	 * How far the letters of each dot- or plus-separated part are from
	 * English letter frequencies, as the mean standard deviation.
	 *
	 * @param string $local The part before @.
	 * @return float
	 */
	public static function frequency_deviation( $local ) {
		$expected   = array(
			'A' => 8.4966,
			'B' => 2.0720,
			'C' => 4.5388,
			'D' => 3.3844,
			'E' => 11.1607,
			'F' => 1.8121,
			'G' => 2.4705,
			'H' => 3.0034,
			'I' => 7.5448,
			'J' => 0.1965,
			'K' => 1.1016,
			'L' => 5.4893,
			'M' => 3.0129,
			'N' => 6.6544,
			'O' => 7.1635,
			'P' => 3.1671,
			'Q' => 0.1962,
			'R' => 7.5809,
			'S' => 5.7351,
			'T' => 6.9509,
			'U' => 3.6308,
			'V' => 1.0074,
			'W' => 1.2899,
			'X' => 0.2902,
			'Y' => 1.7779,
			'Z' => 0.2722,
		);
		$parts      = preg_split( '/[.+]/', strtoupper( (string) $local ) );
		$deviations = array();
		foreach ( is_array( $parts ) ? $parts : array() as $part ) {
			$size = strlen( $part );
			if ( 0 === $size ) {
				continue;
			}
			$actual = array();
			foreach ( count_chars( $part, 1 ) as $byte => $count ) {
				$char = chr( $byte );
				if ( ctype_alpha( $char ) ) {
					$actual[ $char ] = $count / $size * 100;
				}
			}
			$squares = array();
			foreach ( $expected as $char => $frequency ) {
				$squares[] = pow( ( isset( $actual[ $char ] ) ? $actual[ $char ] : 0 ) - $frequency, 2 );
			}
			$deviations[] = sqrt( array_sum( $squares ) / count( $squares ) );
		}
		return array() === $deviations ? 0.0 : array_sum( $deviations ) / count( $deviations );
	}
}
