<?php
/**
 * An answer from the Classifence API.
 *
 * @package Classifence
 */

namespace Classifence\Api;

defined( 'ABSPATH' ) || exit;

/**
 * The outcome of one API request: the decoded body, or why there is none.
 *
 * Error codes are the API's (invalid_api_key, quota_exceeded, rate_limited, …)
 * plus the plugin's own: no_api_key, unavailable (no connection or a timeout)
 * and bad_response (not the API's JSON).
 */
class Response {

	/**
	 * HTTP status; 0 when the request never got an answer.
	 *
	 * @var int
	 */
	private $status;

	/**
	 * The decoded JSON body.
	 *
	 * @var array<string, mixed>
	 */
	private $data;

	/**
	 * Error code, empty on success.
	 *
	 * @var string
	 */
	private $error_code;

	/**
	 * Error message for people (the API's, or the plugin's).
	 *
	 * @var string
	 */
	private $error_message;

	/**
	 * Create a response.
	 *
	 * @param int                  $status        HTTP status, 0 for none.
	 * @param array<string, mixed> $data          Decoded body.
	 * @param string               $error_code    Error code, empty on success.
	 * @param string               $error_message Error message.
	 */
	public function __construct( $status, array $data, $error_code = '', $error_message = '' ) {
		$this->status        = (int) $status;
		$this->data          = $data;
		$this->error_code    = (string) $error_code;
		$this->error_message = (string) $error_message;
	}

	/**
	 * A response from what wp_remote_request() returned.
	 *
	 * @param array<string, mixed>|\WP_Error $raw The HTTP API's result.
	 * @return self
	 */
	public static function from_http( $raw ) {
		if ( $raw instanceof \WP_Error ) {
			return new self( 0, array(), 'unavailable', $raw->get_error_message() );
		}
		$status = isset( $raw['response']['code'] ) ? (int) $raw['response']['code'] : 0;
		$body   = isset( $raw['body'] ) && is_string( $raw['body'] ) ? $raw['body'] : '';
		$data   = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			$code = $status >= 500 || 0 === $status ? 'unavailable' : 'bad_response';
			return new self( $status, array(), $code, sprintf( 'HTTP %d without the API\'s JSON.', $status ) );
		}
		if ( $status >= 200 && $status < 300 ) {
			return new self( $status, $data );
		}
		$error   = isset( $data['error'] ) && is_array( $data['error'] ) ? $data['error'] : array();
		$code    = isset( $error['code'] ) && is_string( $error['code'] ) ? $error['code'] : ( $status >= 500 ? 'unavailable' : 'http_' . $status );
		$message = isset( $error['message'] ) && is_string( $error['message'] ) ? $error['message'] : '';
		return new self( $status, $data, $code, $message );
	}

	/**
	 * A response for a request that was never sent because no key is set.
	 *
	 * @return self
	 */
	public static function no_key() {
		return new self( 0, array(), 'no_api_key', 'No Classifence API key is set.' );
	}

	/**
	 * Whether the request succeeded.
	 *
	 * @return bool
	 */
	public function ok() {
		return '' === $this->error_code;
	}

	/**
	 * HTTP status, 0 when there was no answer.
	 *
	 * @return int
	 */
	public function status() {
		return $this->status;
	}

	/**
	 * The decoded body.
	 *
	 * @return array<string, mixed>
	 */
	public function data() {
		return $this->data;
	}

	/**
	 * The error code, empty on success.
	 *
	 * @return string
	 */
	public function error_code() {
		return $this->error_code;
	}

	/**
	 * The error message, empty on success.
	 *
	 * @return string
	 */
	public function error_message() {
		return $this->error_message;
	}

	/**
	 * The API's request ID, for support.
	 *
	 * @return string
	 */
	public function request_id() {
		return isset( $this->data['request_id'] ) && is_string( $this->data['request_id'] ) ? $this->data['request_id'] : '';
	}

	/**
	 * Whether the failure is the service's or the connection's, not the request's:
	 * the plugin then lets the visitor through instead of blocking them.
	 *
	 * @return bool
	 */
	public function is_unavailable() {
		return in_array( $this->error_code, array( 'unavailable', 'bad_response', 'rate_limited', 'quota_exceeded', 'no_api_key' ), true )
			|| $this->status >= 500;
	}
}
