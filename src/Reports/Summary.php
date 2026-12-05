<?php
/**
 * What Classifence did lately.
 *
 * @package Classifence
 */

namespace Classifence\Reports;

use Classifence\Connection;
use Classifence\Log\Log;
use Classifence\Log\Reasons;

defined( 'ABSPATH' ) || exit;

/**
 * The numbers behind the dashboard widget and the weekly email: submissions
 * stopped in the last days by group, how many only in monitor mode, the top
 * reasons, and this month's use of the plan (from the last connection test).
 */
class Summary {

	/**
	 * The summary for the days up to now.
	 *
	 * @param int $days Days back.
	 * @param int $now  A Unix time.
	 * @return array{days: int, total: int, monitored: int, groups: array<string, int>, reasons: array<string, int>, usage: array<string, array{used: int, quota: int|null, tier: string}>}
	 */
	public static function build( $days = 7, $now = 0 ) {
		$now    = $now > 0 ? (int) $now : time();
		$counts = Log::counts_since( $now - (int) $days * DAY_IN_SECONDS );
		$status = Connection::status();
		$usage  = array();
		if ( ! empty( $status['ok'] ) && isset( $status['products'] ) && is_array( $status['products'] ) ) {
			foreach ( array( 'email', 'messages' ) as $product ) {
				if ( isset( $status['products'][ $product ] ) ) {
					$item              = $status['products'][ $product ];
					$usage[ $product ] = array(
						'used'  => isset( $item['used'] ) ? (int) $item['used'] : 0,
						'quota' => isset( $item['quota'] ) ? (int) $item['quota'] : null,
						'tier'  => isset( $item['tier'] ) ? (string) $item['tier'] : '',
					);
				}
			}
		}
		return array(
			'days'      => (int) $days,
			'total'     => $counts['total'],
			'monitored' => $counts['monitored'],
			'groups'    => Reasons::by_group( $counts['reasons'] ),
			'reasons'   => array_slice( $counts['reasons'], 0, 5, true ),
			'usage'     => $usage,
		);
	}

	/**
	 * A product's name.
	 *
	 * @param string $product email or messages.
	 * @return string
	 */
	public static function product_label( $product ) {
		return 'email' === $product ? __( 'Disposable email checks', 'classifence' ) : __( 'AI analyses', 'classifence' );
	}

	/**
	 * A bar's width, 0-100, for a value against the largest.
	 *
	 * @param int $value The value.
	 * @param int $max   The largest value.
	 * @return int
	 */
	public static function percent( $value, $max ) {
		return $max > 0 ? (int) max( 2, min( 100, round( 100 * $value / $max ) ) ) : 0;
	}
}
