<?php
/**
 * The Classifence API client.
 *
 * @package Classifence
 */

namespace Classifence\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Calls the Classifence API through WordPress's HTTP API, with a short time
 * limit on visitors' requests so a slow answer never holds up a form.
 */
class Client {

	const DEFAULT_URL = 'https://api.classifence.com';

	/**
	 * Seconds a visitor's request may wait for the API before the plugin lets
	 * them through without its answer.
	 */
	const VISITOR_TIMEOUT = 3;

	/**
	 * Seconds an administrator's request (Test connection) may wait.
	 */
	const ADMIN_TIMEOUT = 10;

	/**
	 * API base URL, without a trailing slash.
	 *
	 * @var string
	 */
	private $base_url;

	/**
	 * API key.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Create a client.
	 *
	 * @param string $key      The API key; empty means requests are not sent.
	 * @param string $base_url The API's URL; the default unless CLASSIFENCE_API_URL is set.
	 */
	public function __construct( $key, $base_url = '' ) {
		$this->key      = (string) $key;
		$this->base_url = rtrim( '' === $base_url ? self::base_url() : $base_url, '/' );
	}

	/**
	 * The API's URL: CLASSIFENCE_API_URL in wp-config.php (for development
	 * against a local API), else the production API. Only https, or http on
	 * this computer.
	 *
	 * @return string
	 */
	public static function base_url() {
		if ( defined( 'CLASSIFENCE_API_URL' ) && is_string( CLASSIFENCE_API_URL ) ) {
			$url    = rtrim( CLASSIFENCE_API_URL, '/' );
			$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
			$host   = wp_parse_url( $url, PHP_URL_HOST );
			$local  = in_array( $host, array( 'localhost', '127.0.0.1', '[::1]', 'host.docker.internal' ), true );
			if ( 'https' === $scheme || ( 'http' === $scheme && $local ) ) {
				return $url;
			}
		}
		return self::DEFAULT_URL;
	}

	/**
	 * GET /v1/plan: the key's plan and this month's usage per product.
	 *
	 * @return Response
	 */
	public function plan() {
		return $this->request( 'GET', '/v1/plan', null, self::ADMIN_TIMEOUT );
	}

	/**
	 * GET /v1/profiles: the profiles the key can use, with their teams.
	 *
	 * @return Response
	 */
	public function profiles() {
		return $this->request( 'GET', '/v1/profiles', null, self::ADMIN_TIMEOUT );
	}

	/**
	 * POST /v1/analyze: the selected checks in one request.
	 *
	 * @param array<string, mixed> $body The request (email, ip, message, features, options, profile).
	 * @return Response
	 */
	public function analyze( array $body ) {
		return $this->request( 'POST', '/v1/analyze', $body, self::visitor_timeout() );
	}

	/**
	 * POST /v1/ip/lookup: an address's location (uses the IP product's quota).
	 *
	 * @param string $ip The address.
	 * @return Response
	 */
	public function ip_lookup( $ip ) {
		return $this->request( 'POST', '/v1/ip/lookup', array( 'ip' => (string) $ip ), self::visitor_timeout() );
	}

	/**
	 * POST /v1/feedback: report a domain judged wrongly.
	 *
	 * @param string $domain   The domain.
	 * @param string $expected clean or disposable.
	 * @return Response
	 */
	public function feedback( $domain, $expected ) {
		return $this->request(
			'POST',
			'/v1/feedback',
			array(
				'domain'   => (string) $domain,
				'expected' => (string) $expected,
			),
			self::ADMIN_TIMEOUT
		);
	}

	/**
	 * The visitor time limit, adjustable with classifence_api_timeout (1–10 s).
	 *
	 * @return int
	 */
	public static function visitor_timeout() {
		$seconds = (int) apply_filters( 'classifence_api_timeout', self::VISITOR_TIMEOUT );
		return max( 1, min( 10, $seconds ) );
	}

	/**
	 * Send one request.
	 *
	 * @param string                    $method  GET or POST.
	 * @param string                    $path    The path, from /v1.
	 * @param array<string, mixed>|null $body    JSON body, or null.
	 * @param int                       $timeout Seconds.
	 * @return Response
	 */
	private function request( $method, $path, $body, $timeout ) {
		if ( '' === $this->key ) {
			return Response::no_key();
		}
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			// No site address in the user agent: the API does not need it.
			'user-agent'  => 'Classifence-WordPress/' . CLASSIFENCE_VERSION,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $this->key,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = (string) wp_json_encode( $body );
		}
		return Response::from_http( wp_remote_request( $this->base_url . $path, $args ) );
	}
}
