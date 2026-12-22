<?php
/**
 * Where the site's real visitors are.
 *
 * @package Classifence
 */

namespace Classifence\Stats;

use Classifence\Api\Client;
use Classifence\Areas;
use Classifence\Country\CountryDb;
use Classifence\Options;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;

defined( 'ABSPATH' ) || exit;

/**
 * Visitor insights: counts by country, region and city of the submissions the
 * checks let through (comments, registrations and contact forms; never logins
 * or lost-password requests, which are mostly the site's own people, and never
 * allowlisted staff or monitor mode).
 *
 * Each address is looked up with the Classifence API (POST /v1/ip/lookup, one
 * IP lookup from the plan) at most once a day: the place is remembered under a
 * salted hash of the address, which itself is never stored. The lookups run
 * when WordPress shuts down, after the page is sent where PHP allows it, so a
 * visitor never waits for them. Only the place is counted, in the statistics
 * tables (dimensions visitor_country, visitor_region "CC|Region" and
 * visitor_city "CC|Region|City"). When the month's IP lookups are used up,
 * lookups pause until the 1st of next month and visitors are counted by
 * country alone from the site's country database.
 */
class Visitors {

	const CACHE_PREFIX = 'classifence_vi_';

	/**
	 * Until when lookups pause (a Unix time), after quota_exceeded.
	 */
	const PAUSE_OPTION = 'classifence_visitor_lookups_paused';

	/**
	 * The areas counted.
	 */
	const AREAS = array( Areas::COMMENT, Areas::REGISTER, Areas::FORM );

	/**
	 * Addresses noted in this request => submissions.
	 *
	 * @var array<string, int>
	 */
	private static $queue = array();

	/**
	 * Whether the shutdown hook is added.
	 *
	 * @var bool
	 */
	private static $hooked = false;

	/**
	 * Whether a submission counts: let through with no rule deciding it, in a
	 * counted area, from a public address, not a test.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @param Verdict    $verdict    What happened.
	 * @return bool
	 */
	public static function counts( Submission $submission, Verdict $verdict ) {
		return ! $submission->test && ! $verdict->stops() && ! $verdict->monitored && '' === (string) $verdict->reason
			&& in_array( $submission->area, self::AREAS, true ) && self::is_public( $submission->ip );
	}

	/**
	 * Note a submission (the pipeline's counter); the lookups wait for shutdown.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @param Verdict    $verdict    What happened.
	 * @param Options    $options    The settings.
	 * @return void
	 */
	public static function observe( Submission $submission, Verdict $verdict, Options $options ) {
		if ( empty( $options->get( 'visitor_insights' ) ) || '' === $options->api_key() || ! self::counts( $submission, $verdict ) ) {
			return;
		}
		$ip                 = (string) $submission->ip;
		self::$queue[ $ip ] = ( isset( self::$queue[ $ip ] ) ? self::$queue[ $ip ] : 0 ) + 1;
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( __CLASS__, 'shutdown' ), 20 );
		}
	}

	/**
	 * At shutdown: send the page on its way if PHP allows, then count.
	 *
	 * @return void
	 */
	public static function shutdown() {
		if ( array() === self::$queue ) {
			return;
		}
		// Only when a lookup is due: the visitor need not wait for it.
		if ( self::needs_lookup( array_keys( self::$queue ) ) && function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		$client = new Client( \Classifence\Plugin::instance()->options()->api_key() );
		self::flush( $client, time() );
	}

	/**
	 * Count the noted submissions.
	 *
	 * @param Client $client The API.
	 * @param int    $now    A Unix time.
	 * @return void
	 */
	public static function flush( Client $client, $now ) {
		$queue       = self::$queue;
		self::$queue = array();
		foreach ( $queue as $ip => $times ) {
			self::count( self::locate( (string) $ip, $client, $now ), $times, $now );
		}
	}

	/**
	 * Whether any of the addresses has no remembered place.
	 *
	 * @param string[] $ips The addresses.
	 * @return bool
	 */
	private static function needs_lookup( array $ips ) {
		foreach ( $ips as $ip ) {
			if ( ! is_array( get_transient( self::cache_key( (string) $ip ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Where an address is: remembered, else from the API (unless paused),
	 * else the country alone from the site's country database.
	 *
	 * @param string $ip     The address.
	 * @param Client $client The API.
	 * @param int    $now    A Unix time.
	 * @return array{country: string, region: string, city: string}
	 */
	public static function locate( $ip, Client $client, $now ) {
		$key    = self::cache_key( $ip );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['country'], $cached['region'], $cached['city'] ) ) {
			return $cached;
		}
		$place = array(
			'country' => '',
			'region'  => '',
			'city'    => '',
		);
		if ( (int) get_option( self::PAUSE_OPTION, 0 ) <= $now ) {
			$response = $client->ip_lookup( $ip );
			$data     = $response->data();
			if ( $response->ok() ) {
				$text  = static function ( $value, $max ) {
					return is_string( $value ) ? mb_substr( sanitize_text_field( $value ), 0, $max ) : '';
				};
				$code  = isset( $data['country_code'] ) && is_string( $data['country_code'] ) && preg_match( '/^[A-Z]{2}$/', $data['country_code'] ) ? $data['country_code'] : '';
				$place = array(
					'country' => $code,
					'region'  => '' === $code ? '' : $text( isset( $data['region'] ) ? $data['region'] : null, 80 ),
					'city'    => '' === $code ? '' : $text( isset( $data['city'] ) ? $data['city'] : null, 80 ),
				);
				set_transient( $key, $place, DAY_IN_SECONDS );
				return $place;
			}
			if ( 'quota_exceeded' === $response->error_code() ) {
				update_option( self::PAUSE_OPTION, self::next_month( $now ), false );
			}
		}
		// Not remembered: once lookups work again, this address gets its place.
		$place['country'] = ( new CountryDb( CountryDb::default_dir() ) )->lookup( $ip );
		return $place;
	}

	/**
	 * Count a place.
	 *
	 * @param array{country: string, region: string, city: string} $place Where.
	 * @param int                                                  $times How many submissions.
	 * @param int                                                  $now   A Unix time.
	 * @return void
	 */
	public static function count( array $place, $times, $now ) {
		if ( '' === $place['country'] ) {
			return;
		}
		$times = max( 1, (int) $times );
		for ( $i = 0; $i < $times; $i++ ) {
			Stats::dimension( 'visitor_country', $place['country'], $now );
			if ( '' !== $place['region'] ) {
				Stats::dimension( 'visitor_region', $place['country'] . '|' . $place['region'], $now );
				if ( '' !== $place['city'] ) {
					Stats::dimension( 'visitor_city', $place['country'] . '|' . $place['region'] . '|' . $place['city'], $now );
				}
			}
		}
	}

	/**
	 * End a pause early: there are lookups left again.
	 *
	 * @return void
	 */
	public static function resume() {
		if ( false !== get_option( self::PAUSE_OPTION ) ) {
			delete_option( self::PAUSE_OPTION );
		}
	}

	/**
	 * Whether lookups pause now, and until when.
	 *
	 * @param int $now A Unix time.
	 * @return int The time they resume, or 0.
	 */
	public static function paused_until( $now ) {
		$until = (int) get_option( self::PAUSE_OPTION, 0 );
		return $until > $now ? $until : 0;
	}

	/**
	 * The first moment of next month, UTC, when the plan's quota resets.
	 *
	 * @param int $now A Unix time.
	 * @return int
	 */
	public static function next_month( $now ) {
		return (int) gmmktime( 0, 0, 0, (int) gmdate( 'n', $now ) + 1, 1, (int) gmdate( 'Y', $now ) );
	}

	/**
	 * The cache key of an address: a salted hash, never the address.
	 *
	 * @param string $ip The address.
	 * @return string
	 */
	private static function cache_key( $ip ) {
		return self::CACHE_PREFIX . md5( wp_hash( $ip ) );
	}

	/**
	 * Whether an address is public (worth a lookup).
	 *
	 * @param string $ip The address.
	 * @return bool
	 */
	private static function is_public( $ip ) {
		return false !== filter_var( (string) $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Forget what this request noted (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$queue = array();
	}
}
