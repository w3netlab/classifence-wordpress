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
	 * The largest country database zip accepted (it is about 2.2 MB).
	 */
	const COUNTRY_DATABASE_MAX_BYTES = 32 * 1024 * 1024;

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
	 * HEAD /v1/ip/country-database: the current country database's ETag (its
	 * SHA-256) and release, without the file. Free, and how a new file is
	 * noticed: the proxy in front of the API drops If-None-Match.
	 *
	 * @return array{status: int, etag: string, release: string, error: string}
	 */
	public function country_database_head() {
		return $this->file_request( 'HEAD', array( 'timeout' => self::ADMIN_TIMEOUT ) );
	}

	/**
	 * GET /v1/ip/country-database into a file: IP2Location's LITE DB1 zip (about
	 * 2.2 MB). Limited by the API to a few downloads a key a day.
	 *
	 * @param string $filename Where to write it.
	 * @return array{status: int, etag: string, release: string, error: string}
	 */
	public function country_database_download( $filename ) {
		return $this->file_request(
			'GET',
			array(
				'timeout'             => 120,
				'stream'              => true,
				'filename'            => (string) $filename,
				'limit_response_size' => self::COUNTRY_DATABASE_MAX_BYTES,
			)
		);
	}

	/**
	 * The country database at /v1/ip/country-database, by HEAD or GET.
	 *
	 * @param string               $method HEAD or GET.
	 * @param array<string, mixed> $args   More wp_remote_request() arguments.
	 * @return array{status: int, etag: string, release: string, error: string}
	 */
	private function file_request( $method, array $args ) {
		$out = array(
			'status'  => 0,
			'etag'    => '',
			'release' => '',
			'error'   => '',
		);
		if ( '' === $this->key ) {
			$out['error'] = 'no_key';
			return $out;
		}
		$raw = wp_remote_request(
			$this->base_url . '/v1/ip/country-database',
			array_merge(
				array(
					'method'      => $method,
					'redirection' => 0,
					'user-agent'  => 'Classifence-WordPress/' . CLASSIFENCE_VERSION,
					'headers'     => array( 'Authorization' => 'Bearer ' . $this->key ),
				),
				$args
			)
		);
		if ( is_wp_error( $raw ) ) {
			$out['error'] = 'unavailable';
			return $out;
		}
		$out['status']  = (int) wp_remote_retrieve_response_code( $raw );
		$out['etag']    = strtolower( trim( self::header( $raw, 'etag' ), "\" \t" ) );
		$out['release'] = self::header( $raw, 'x-data-release' );
		if ( 200 !== $out['status'] ) {
			// The error code is in the JSON body of a GET; a HEAD has only the status.
			$body           = 'HEAD' === $method || ! empty( $args['stream'] ) ? '' : (string) wp_remote_retrieve_body( $raw );
			$data           = json_decode( $body, true );
			$code           = is_array( $data ) && isset( $data['error']['code'] ) && is_string( $data['error']['code'] ) ? $data['error']['code'] : '';
			$out['error']   = '' !== $code ? $code : 'http_' . $out['status'];
			$out['etag']    = preg_match( '/^[0-9a-f]{64}$/', $out['etag'] ) ? $out['etag'] : '';
			$out['release'] = '';
			return $out;
		}
		if ( ! preg_match( '/^[0-9a-f]{64}$/', $out['etag'] ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $out['release'] ) ) {
			$out['error'] = 'bad_headers';
		}
		return $out;
	}

	/**
	 * One response header as text (the first, if it came more than once).
	 *
	 * @param array<string, mixed> $raw  wp_remote_request()'s response.
	 * @param string               $name The header's name.
	 * @return string
	 */
	private static function header( array $raw, $name ) {
		$value = wp_remote_retrieve_header( $raw, $name );
		if ( is_array( $value ) ) {
			$value = (string) reset( $value );
		}
		return $value;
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
