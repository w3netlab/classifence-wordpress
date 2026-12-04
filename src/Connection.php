<?php
/**
 * The connection to Classifence and the key's plan.
 *
 * @package Classifence
 */

namespace Classifence;

use Classifence\Api\Client;
use Classifence\Api\Response;

defined( 'ABSPATH' ) || exit;

/**
 * Tests the key against GET /v1/plan and remembers the outcome (never the
 * key): the settings page and Site Health show it without calling the API
 * on every page load.
 */
class Connection {

	const OPTION = 'classifence_connection';

	const PRODUCTS = array( 'email', 'ip', 'messages' );

	/**
	 * Call the API with the key and remember the outcome.
	 *
	 * @param Client $client A client with the key to test.
	 * @return array<string, mixed> The outcome, as status() returns it.
	 */
	public static function test( Client $client ) {
		$status = self::summarize( $client->plan() );
		update_option( self::OPTION, $status, false );
		return $status;
	}

	/**
	 * The last outcome, or an empty array when the key was never tested.
	 *
	 * @return array<string, mixed>
	 */
	public static function status() {
		$status = get_option( self::OPTION, array() );
		return is_array( $status ) ? $status : array();
	}

	/**
	 * Forget the outcome (the key changed or was removed).
	 *
	 * @return void
	 */
	public static function forget() {
		delete_option( self::OPTION );
	}

	/**
	 * What to remember of a /v1/plan response: each product's tier, quota and
	 * usage, and the Messages AI features.
	 *
	 * @param Response $response The response.
	 * @return array<string, mixed>
	 */
	public static function summarize( Response $response ) {
		$status = array(
			'ok'            => $response->ok(),
			'checked_at'    => time(),
			'http_status'   => $response->status(),
			'error_code'    => $response->error_code(),
			'error_message' => $response->error_message(),
			'request_id'    => $response->request_id(),
			'products'      => array(),
		);
		if ( ! $response->ok() ) {
			return $status;
		}
		$data     = $response->data();
		$products = isset( $data['products'] ) && is_array( $data['products'] ) ? $data['products'] : array();
		foreach ( self::PRODUCTS as $name ) {
			$plan = isset( $products[ $name ] ) && is_array( $products[ $name ] ) ? $products[ $name ] : array();
			$item = array(
				'tier'  => isset( $plan['tier'] ) && is_string( $plan['tier'] ) ? $plan['tier'] : '',
				'quota' => isset( $plan['quota_per_month'] ) && is_numeric( $plan['quota_per_month'] ) ? (int) $plan['quota_per_month'] : null,
				'used'  => isset( $plan['used_this_month'] ) && is_numeric( $plan['used_this_month'] ) ? (int) $plan['used_this_month'] : 0,
			);
			if ( 'messages' === $name ) {
				$ai               = isset( $plan['ai'] ) && is_array( $plan['ai'] ) ? $plan['ai'] : array();
				$item['features'] = isset( $ai['features'] ) && is_array( $ai['features'] ) ? array_values( array_filter( $ai['features'], 'is_string' ) ) : array();
				$profiles         = isset( $ai['profiles'] ) && is_array( $ai['profiles'] ) ? $ai['profiles'] : array();
				$item['profiles'] = isset( $profiles['profiles'] ) ? (int) $profiles['profiles'] : 0;
			}
			$status['products'][ $name ] = $item;
		}
		$period               = isset( $data['period'] ) && is_array( $data['period'] ) ? $data['period'] : array();
		$status['period_end'] = isset( $period['end'] ) && is_string( $period['end'] ) ? $period['end'] : '';
		return $status;
	}
}
