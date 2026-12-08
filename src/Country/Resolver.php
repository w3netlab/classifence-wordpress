<?php
/**
 * An address's country.
 *
 * @package Classifence
 */

namespace Classifence\Country;

use Classifence\Api\Client;

defined( 'ABSPATH' ) || exit;

/**
 * The site's own country database first. Until it is downloaded, and only
 * with a Classifence key, the Classifence API answers instead, remembered
 * for a day per address so each visitor costs one lookup at most.
 */
class Resolver {

	const CACHE_PREFIX = 'classifence_cc_';

	/**
	 * The site's database.
	 *
	 * @var CountryDb
	 */
	private $db;

	/**
	 * The API client, or null for none.
	 *
	 * @var Client|null
	 */
	private $client;

	/**
	 * Create a resolver.
	 *
	 * @param CountryDb   $db     The site's database.
	 * @param Client|null $client The API, used while the database is missing.
	 */
	public function __construct( CountryDb $db, $client = null ) {
		$this->db     = $db;
		$this->client = $client;
	}

	/**
	 * The country of an address.
	 *
	 * @param string $ip The address.
	 * @return string The code, or empty when unknown.
	 */
	public function country( $ip ) {
		if ( '' === (string) $ip ) {
			return '';
		}
		if ( $this->db->available() ) {
			return $this->db->lookup( $ip );
		}
		if ( null === $this->client ) {
			return '';
		}
		// A salted hash: the address itself is never stored.
		$key    = self::CACHE_PREFIX . md5( wp_hash( (string) $ip ) );
		$cached = get_transient( $key );
		if ( is_string( $cached ) ) {
			return '-' === $cached ? '' : $cached;
		}
		$response = $this->client->ip_lookup( (string) $ip );
		if ( ! $response->ok() ) {
			// Not remembered: the next visitor may get an answer.
			return '';
		}
		$data = $response->data();
		$code = isset( $data['country_code'] ) && is_string( $data['country_code'] ) && preg_match( '/^[A-Z]{2}$/', $data['country_code'] ) ? $data['country_code'] : '';
		set_transient( $key, '' === $code ? '-' : $code, DAY_IN_SECONDS );
		return $code;
	}
}
