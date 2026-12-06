<?php
/**
 * Smart routing of contact form messages.
 *
 * @package Classifence
 */

namespace Classifence\Routing;

use Classifence\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers, for the current request, what Classifence said about the
 * message just checked (the profile that analysed it, its team, whether it is
 * urgent, its language), so the form plugin's notification email that
 * follows can go to that team's addresses for that profile (AI and email tab)
 * and carry tags in its subject. A message with no team goes to the
 * profile's "no team" addresses, and an urgent one also to its "urgent"
 * addresses, when set. Mail sent to the visitor (a copy or auto-reply) is
 * never changed.
 */
class Router {

	/**
	 * The current message's analysis: team, urgent, language, email, profile.
	 *
	 * @var array{team: string, urgent: bool, language: string, email: string, profile: string}|null
	 */
	private static $current = null;

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create a router.
	 *
	 * @param Options $options The settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * Remember the analysis of the message being sent.
	 *
	 * @param string $team     The team, or empty.
	 * @param bool   $urgent   Whether it is urgent.
	 * @param string $language Language code, or empty.
	 * @param string $email    The visitor's email.
	 * @param string $profile  The ID of the profile that analysed it (Profiles::DEFAULT_ID for Default).
	 * @return void
	 */
	public static function remember( $team, $urgent, $language, $email, $profile = Profiles::DEFAULT_ID ) {
		self::$current = array(
			'team'     => (string) $team,
			'urgent'   => (bool) $urgent,
			'language' => (string) $language,
			'email'    => strtolower( trim( (string) $email ) ),
			'profile'  => '' !== (string) $profile ? (string) $profile : Profiles::DEFAULT_ID,
		);
	}

	/**
	 * Forget it (tests; each request starts empty anyway).
	 *
	 * @return void
	 */
	public static function forget() {
		self::$current = null;
	}

	/**
	 * The remembered analysis, if any.
	 *
	 * @return array{team: string, urgent: bool, language: string, email: string, profile: string}|null
	 */
	public static function current() {
		return self::$current;
	}

	/**
	 * A team's addresses for a profile (AI and email tab). Without addresses
	 * there, the Default profile's for a team of the same name, or its "no
	 * team" or "urgent" addresses, so they need setting once, and a message
	 * analysed by Default after a profile was deleted still finds its team.
	 *
	 * @param string $team    The team; Profiles::NO_TEAM or Profiles::URGENT for those addresses.
	 * @param string $profile The profile's ID.
	 * @return string[]
	 */
	public function addresses_for( $team, $profile = Profiles::DEFAULT_ID ) {
		$map  = $this->options->get( 'routing_addresses' );
		$map  = is_array( $map ) ? $map : array();
		$list = isset( $map[ $profile ][ $team ] ) ? (string) $map[ $profile ][ $team ] : '';
		if ( '' === $list && Profiles::DEFAULT_ID !== $profile && isset( $map[ Profiles::DEFAULT_ID ][ $team ] ) ) {
			$list = (string) $map[ Profiles::DEFAULT_ID ][ $team ];
		}
		return array_values( array_filter( array_map( 'trim', explode( ',', $list ) ), array( __CLASS__, 'is_address' ) ) );
	}

	/**
	 * Whether a notification goes to the visitor (and must be left alone).
	 *
	 * @param string[] $addresses The notification's recipients.
	 * @return bool
	 */
	public static function is_to_visitor( array $addresses ) {
		$current = self::$current;
		if ( null === $current || '' === $current['email'] ) {
			return false;
		}
		foreach ( $addresses as $address ) {
			if ( strtolower( trim( (string) $address ) ) === $current['email'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A notification's recipients, routed: the team's addresses (or the "no
	 * team" ones) added, or in their place, plus the "urgent" ones for an
	 * urgent message. Unchanged without an analysis or addresses for it.
	 *
	 * @param string[] $addresses The recipients.
	 * @return string[]
	 */
	public function route( array $addresses ) {
		$current = self::$current;
		if ( null === $current || ! $this->options->get( 'routing_enabled' ) || self::is_to_visitor( $addresses ) ) {
			return $addresses;
		}
		$team   = $this->addresses_for( '' !== $current['team'] ? $current['team'] : Profiles::NO_TEAM, $current['profile'] );
		$urgent = $current['urgent'] ? $this->addresses_for( Profiles::URGENT, $current['profile'] ) : array();
		if ( array() === $team && array() === $urgent ) {
			return $addresses;
		}
		$base = 'replace' === $this->options->get( 'routing_mode' ) && array() !== $team ? array() : $addresses;
		$all  = array();
		foreach ( array_merge( $base, $team, $urgent ) as $address ) {
			$all[ strtolower( trim( (string) $address ) ) ] = trim( (string) $address );
		}
		return array_values( array_filter( $all, array( __CLASS__, 'is_filled' ) ) );
	}

	/**
	 * Recipients written as one comma-separated string, routed.
	 *
	 * @param string $addresses The recipients, comma-separated.
	 * @return string
	 */
	public function route_string( $addresses ) {
		$list = array_values( array_filter( array_map( 'trim', explode( ',', (string) $addresses ) ), array( __CLASS__, 'is_filled' ) ) );
		return implode( ', ', $this->route( $list ) );
	}

	/**
	 * A subject with the message's tags in front: [Billing · Urgent · ES].
	 *
	 * @param string $subject The subject.
	 * @return string
	 */
	public function tag( $subject ) {
		$current = self::$current;
		if ( null === $current || ! $this->options->get( 'subject_tags' ) ) {
			return $subject;
		}
		$tags = array();
		if ( '' !== $current['team'] ) {
			$tags[] = ucwords( str_replace( '_', ' ', $current['team'] ) );
		}
		if ( $current['urgent'] ) {
			$tags[] = __( 'Urgent', 'classifence' );
		}
		if ( '' !== $current['language'] && 'und' !== $current['language'] ) {
			$tags[] = strtoupper( $current['language'] );
		}
		return array() === $tags ? $subject : '[' . implode( ' · ', $tags ) . '] ' . $subject;
	}

	/**
	 * Whether a text is an email address.
	 *
	 * @param string $text The text.
	 * @return bool
	 */
	public static function is_address( $text ) {
		return false !== is_email( (string) $text );
	}

	/**
	 * Whether a text is not empty.
	 *
	 * @param string $text The text.
	 * @return bool
	 */
	public static function is_filled( $text ) {
		return '' !== (string) $text;
	}
}
