<?php
/**
 * What Classifence did lately.
 *
 * @package Classifence
 */

namespace Classifence\Reports;

use Classifence\Admin\DashboardPage;
use Classifence\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * The numbers behind the Dashboard box and the weekly email, from the
 * statistics (Stats): submissions checked and stopped in the last days, the
 * change against the days before, a bar per day, the groups and top reasons,
 * and this month's use of the plan (from the last connection test).
 */
class Summary {

	/**
	 * The summary for the days up to now.
	 *
	 * @param int $days Days back, today included.
	 * @param int $now  A Unix time; now when 0.
	 * @return array{days: int, checked: int, stopped: int, monitored: int, total: int, rate: float, previous_stopped: int, groups: array<string, int>, reasons: array<string, int>, buckets: array<int, array{label: string, title: string, allowed: int, stopped: int, monitored: int}>, usage: array<string, array{used: int, quota: int|null, tier: string}>}
	 */
	public static function build( $days = 7, $now = 0 ) {
		$now      = $now > 0 ? (int) $now : time();
		$overview = DashboardPage::overview( $days, $now );
		return array(
			'days'             => (int) $days,
			'checked'          => $overview['checked'],
			'stopped'          => $overview['stopped'],
			'monitored'        => $overview['monitored'],
			// Everything the checks caught, applied or only logged in monitor mode.
			'total'            => $overview['stopped'] + $overview['monitored'],
			'rate'             => $overview['rate'],
			'previous_stopped' => $overview['previous_stopped'],
			'groups'           => $overview['groups'],
			'reasons'          => array_slice( $overview['reasons'], 0, 5, true ),
			'buckets'          => DashboardPage::buckets( $days, $now ),
			'usage'            => self::usage(),
		);
	}

	/**
	 * This month's use of each product, from the last connection test.
	 *
	 * @return array<string, array{used: int, quota: int|null, tier: string}>
	 */
	public static function usage() {
		$status = Connection::status();
		$usage  = array();
		if ( empty( $status['ok'] ) || ! isset( $status['products'] ) || ! is_array( $status['products'] ) ) {
			return $usage;
		}
		foreach ( array( 'email', 'messages' ) as $product ) {
			if ( isset( $status['products'][ $product ] ) && is_array( $status['products'][ $product ] ) ) {
				$item              = $status['products'][ $product ];
				$usage[ $product ] = array(
					'used'  => isset( $item['used'] ) ? (int) $item['used'] : 0,
					'quota' => isset( $item['quota'] ) ? (int) $item['quota'] : null,
					'tier'  => isset( $item['tier'] ) ? (string) $item['tier'] : '',
				);
			}
		}
		return $usage;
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

	/**
	 * A quota's use, 0-100.
	 *
	 * @param int      $used  Used.
	 * @param int|null $quota The quota; null for none.
	 * @return int
	 */
	public static function used_percent( $used, $quota ) {
		return null === $quota || $quota <= 0 ? 0 : (int) min( 100, round( 100 * $used / $quota ) );
	}
}
