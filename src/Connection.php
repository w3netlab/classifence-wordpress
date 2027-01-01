<?php
/**
 * The connection to Classifence and the key's plan.
 *
 * @package Classifence
 */

namespace Classifence;

use Classifence\Api\Client;
use Classifence\Api\Response;
use Classifence\Stats\Visitors;

defined( 'ABSPATH' ) || exit;

/**
 * Tests the key against GET /v1/plan and remembers the outcome (never the
 * key): the settings page and Site Health show it without calling the API
 * on every page load.
 */
class Connection {

	const OPTION       = 'classifence_connection';
	const ISSUE_OPTION = 'classifence_api_issue';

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
		self::settle( $status, true );
		return $status;
	}

	/**
	 * Refresh the plan and this month's usage (the daily task). Unlike
	 * test(), a failed call keeps the last good outcome: a short outage
	 * should not turn the Connection tab and Site Health red for a day.
	 *
	 * @param Client $client A client with the site's key.
	 * @return bool Whether the outcome was refreshed.
	 */
	public static function refresh( Client $client ) {
		$status = self::summarize( $client->plan() );
		if ( empty( $status['ok'] ) ) {
			return false;
		}
		update_option( self::OPTION, $status, false );
		self::settle( $status, false );
		return true;
	}

	/**
	 * After an answer that shows the key working: forget the warning it
	 * disproves, and look places up again once there are lookups left (a new
	 * month, or a bigger plan).
	 *
	 * @param array<string, mixed> $status The outcome, as summarize() returns it.
	 * @param bool                 $tested Whether the owner asked (Test connection, a saved key), after
	 *                                     acting on a warning; the daily refresh ends only those it can judge.
	 * @return void
	 */
	private static function settle( array $status, $tested ) {
		if ( empty( $status['ok'] ) ) {
			return;
		}
		$issue = self::issue();
		$code  = isset( $issue['code'] ) ? (string) $issue['code'] : '';
		if ( 'quota_exceeded' === $code ) {
			$over = ! self::used_up( $status, 'email' ) && ! self::used_up( $status, 'messages' );
		} else {
			$over = $tested || 'unauthorized' === $code;
		}
		if ( '' !== $code && $over ) {
			delete_option( self::ISSUE_OPTION );
		}
		if ( ! self::used_up( $status, 'ip' ) ) {
			Visitors::resume();
		}
	}

	/**
	 * Whether a product's checks for this month are used up.
	 *
	 * @param array<string, mixed> $status  An outcome, as status() returns it.
	 * @param string               $product One of PRODUCTS.
	 * @return bool
	 */
	private static function used_up( array $status, $product ) {
		$item = isset( $status['products'][ $product ] ) && is_array( $status['products'][ $product ] ) ? $status['products'][ $product ] : array();
		return isset( $item['quota'], $item['used'] ) && (int) $item['quota'] > 0 && (int) $item['used'] >= (int) $item['quota'];
	}

	/**
	 * The last outcome, or an empty array when the key was never tested.
	 *
	 * @return array<string, mixed>
	 */
	public static function status() {
		// Without consent nothing is sent, so an outcome from before it was
		// withdrawn says nothing about now.
		if ( ! Consent::given() ) {
			return array();
		}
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
		delete_option( self::ISSUE_OPTION );
	}

	/**
	 * Remember a problem the API reported while checking a visitor's
	 * submission (quota used up, a feature or profile beyond the plan, a
	 * refused key, no answer), for the settings page and Site Health. The
	 * visitor was let through. Written at most once a minute per code, so a
	 * flood of submissions costs no database writes.
	 *
	 * @param string $code    The error code.
	 * @param string $message The API's message.
	 * @return void
	 */
	public static function record_issue( $code, $message ) {
		$code  = (string) $code;
		$issue = self::issue();
		if ( isset( $issue['code'], $issue['at'] ) && $issue['code'] === $code && time() - (int) $issue['at'] < MINUTE_IN_SECONDS ) {
			return;
		}
		update_option(
			self::ISSUE_OPTION,
			array(
				'code'    => $code,
				'message' => mb_substr( (string) $message, 0, 300 ),
				'at'      => time(),
			),
			false
		);
		if ( 'quota_exceeded' === $code ) {
			// Check usage and email the site owner a minute later, outside the visitor's request.
			Reports\QuotaEmail::schedule();
		}
	}

	/**
	 * The last problem recorded, or an empty array.
	 *
	 * @return array<string, mixed>
	 */
	public static function issue() {
		$issue = get_option( self::ISSUE_OPTION, array() );
		return is_array( $issue ) ? $issue : array();
	}

	/**
	 * The last problem, if it was recorded within a day.
	 *
	 * @return array<string, mixed>
	 */
	public static function recent_issue() {
		$issue = self::issue();
		return isset( $issue['at'] ) && time() - (int) $issue['at'] < DAY_IN_SECONDS ? $issue : array();
	}

	/**
	 * What to remember of a /v1/plan response: each product's tier, quota and
	 * usage, relay detection (Email) and the Messages AI features.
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
			if ( 'email' === $name ) {
				$item['relays'] = ! empty( $plan['relay_detection'] );
			}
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
