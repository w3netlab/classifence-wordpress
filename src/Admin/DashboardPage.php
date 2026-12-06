<?php
/**
 * The Dashboard screen.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Connection;
use Classifence\Log\Reasons;
use Classifence\Options;
use Classifence\Reports\Summary;
use Classifence\Stats\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * Where Classifence opens: the last 7 days at a glance, from the daily
 * statistics (Stats), and this month's use of the plan.
 */
class DashboardPage {

	const SLUG = 'classifence-dashboard';

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the page.
	 *
	 * @param Options $options The settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * The numbers for a span of days, ending today.
	 *
	 * @param int $days Days, today included.
	 * @return array{checked: int, stopped: int, monitored: int, local: int, rate: float, groups: array<string, int>}
	 */
	public static function overview( $days = 7 ) {
		$to      = Stats::today();
		$from    = Stats::today( (int) strtotime( '-' . ( max( 1, (int) $days ) - 1 ) . ' days' ) );
		$totals  = Stats::totals( $from, $to );
		$reasons = Stats::by_reason( $from, $to );
		$checked = array_sum( $totals );
		$stopped = $totals[ Stats::BLOCKED ] + $totals[ Stats::SPAM ] + $totals[ Stats::HELD ];
		$local   = 0;
		foreach ( $reasons as $reason => $hits ) {
			// Stopped on the site, before any call to Classifence: no quota used.
			if ( ! in_array( Reasons::group( $reason ), array( 'email', 'ai' ), true ) ) {
				$local += $hits;
			}
		}
		return array(
			'checked'   => $checked,
			'stopped'   => $stopped,
			'monitored' => $totals[ Stats::MONITORED ],
			'local'     => $local,
			'rate'      => $checked > 0 ? round( 100 * $stopped / $checked, 1 ) : 0.0,
			'groups'    => Reasons::by_group( $reasons ),
		);
	}

	/**
	 * Show the page.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage Classifence.', 'classifence' ) );
		}
		$since    = Stats::since();
		$subtitle = __( 'The last 7 days on this site.', 'classifence' );
		if ( '' !== $since ) {
			/* translators: %s: a date. */
			$subtitle = sprintf( __( 'The last 7 days on this site. Counting since %s.', 'classifence' ), date_i18n( get_option( 'date_format' ), (int) strtotime( $since ) ) );
		}
		Chrome::open( 'dashboard', __( 'Dashboard', 'classifence' ), $subtitle );
		$data = self::overview( 7 );

		echo '<div class="cf-tiles">';
		self::tile( __( 'Checked', 'classifence' ), number_format_i18n( $data['checked'] ), __( 'submissions on protected forms', 'classifence' ) );
		self::tile(
			__( 'Stopped', 'classifence' ),
			number_format_i18n( $data['stopped'] ),
			/* translators: %s: a percentage. */
			sprintf( __( '%s%% of submissions', 'classifence' ), number_format_i18n( $data['rate'], 1 ) ),
			'accent'
		);
		self::tile( __( 'Caught on your site', 'classifence' ), number_format_i18n( $data['local'] ), __( 'traps, limits, rules: no quota used', 'classifence' ) );
		if ( $data['monitored'] > 0 || $this->options->monitor_mode() ) {
			self::tile( __( 'Monitor mode', 'classifence' ), number_format_i18n( $data['monitored'] ), __( 'would have been stopped', 'classifence' ), 'warn' );
		} else {
			self::usage_tile();
		}
		echo '</div>';

		echo '<div class="cf-grid">';
		echo '<section class="classifence-card cf-card"><h2 class="cf-card-title">' . esc_html__( 'What was stopped', 'classifence' ) . '</h2>';
		$groups = array_filter( $data['groups'] );
		if ( array() === $groups ) {
			echo '<p class="cf-empty">' . esc_html__( 'Nothing stopped in the last 7 days. Submissions appear here as protected forms are used.', 'classifence' ) . '</p>';
		} else {
			$max   = max( $groups );
			$names = Reasons::groups();
			echo '<div class="cf-bars">';
			foreach ( $groups as $group => $hits ) {
				printf(
					'<span class="cf-bar-label">%1$s</span><span class="cf-bar-track"><span class="cf-bar" style="width:%2$d%%"></span></span><span class="cf-bar-value">%3$s</span>',
					esc_html( isset( $names[ $group ] ) ? $names[ $group ] : $group ),
					(int) Summary::percent( $hits, $max ),
					esc_html( number_format_i18n( $hits ) )
				);
			}
			echo '</div>';
		}
		printf( '<p class="cf-card-foot"><a href="%1$s">%2$s</a></p>', esc_url( admin_url( 'admin.php?page=' . LogPage::SLUG ) ), esc_html__( 'See every entry in the activity log', 'classifence' ) );
		echo '</section>';

		echo '<section class="classifence-card cf-card"><h2 class="cf-card-title">' . esc_html__( 'Your plan this month', 'classifence' ) . '</h2>';
		$this->plan_meters();
		echo '</section>';
		echo '</div>';
		Chrome::close();
	}

	/**
	 * A number tile.
	 *
	 * @param string $label The label.
	 * @param string $value The number, formatted.
	 * @param string $note  A line under it.
	 * @param string $tone  accent, warn or empty.
	 * @return void
	 */
	private static function tile( $label, $value, $note, $tone = '' ) {
		printf(
			'<div class="cf-tile%1$s"><span class="cf-tile-label">%2$s</span><span class="cf-tile-value">%3$s</span><span class="cf-tile-note">%4$s</span></div>',
			'' !== $tone ? ' cf-tile-' . esc_attr( $tone ) : '',
			esc_html( $label ),
			esc_html( $value ),
			esc_html( $note )
		);
	}

	/**
	 * The AI analyses tile, from the last connection test.
	 *
	 * @return void
	 */
	private function usage_tile() {
		$usage = $this->usage();
		if ( ! isset( $usage['messages'] ) ) {
			self::tile( __( 'AI spam detection', 'classifence' ), __( 'Off', 'classifence' ), __( 'add a free key in Settings', 'classifence' ) );
			return;
		}
		$item  = $usage['messages'];
		$value = number_format_i18n( $item['used'] );
		if ( null !== $item['quota'] ) {
			/* translators: 1: analyses used, 2: monthly quota. */
			$value = sprintf( __( '%1$s / %2$s', 'classifence' ), number_format_i18n( $item['used'] ), number_format_i18n( $item['quota'] ) );
		}
		self::tile( __( 'AI analyses', 'classifence' ), $value, __( 'this month', 'classifence' ) );
	}

	/**
	 * This month's use of each product, from the last connection test.
	 *
	 * @return array<string, array{used: int, quota: int|null}>
	 */
	private function usage() {
		$status = Connection::status();
		$out    = array();
		if ( empty( $status['ok'] ) || ! isset( $status['products'] ) || ! is_array( $status['products'] ) ) {
			return $out;
		}
		foreach ( array( 'email', 'messages' ) as $product ) {
			if ( isset( $status['products'][ $product ] ) && is_array( $status['products'][ $product ] ) ) {
				$item            = $status['products'][ $product ];
				$out[ $product ] = array(
					'used'  => isset( $item['used'] ) ? (int) $item['used'] : 0,
					'quota' => isset( $item['quota'] ) ? (int) $item['quota'] : null,
				);
			}
		}
		return $out;
	}

	/**
	 * A meter per product.
	 *
	 * @return void
	 */
	private function plan_meters() {
		$usage = $this->usage();
		if ( array() === $usage ) {
			printf(
				'<p class="cf-empty">%1$s</p><p><a class="button button-primary" href="%2$s">%3$s</a></p>',
				esc_html__( 'Without a key, protection runs on your site only. A free Classifence key adds disposable email and AI spam detection.', 'classifence' ),
				esc_url( SettingsPage::url( 'connection' ) ),
				esc_html__( 'Add a key', 'classifence' )
			);
			return;
		}
		foreach ( $usage as $product => $item ) {
			$percent = null === $item['quota'] || $item['quota'] <= 0 ? 0 : (int) min( 100, round( 100 * $item['used'] / $item['quota'] ) );
			$value   = number_format_i18n( $item['used'] );
			if ( null !== $item['quota'] ) {
				/* translators: 1: checks used, 2: monthly quota. */
				$value = sprintf( __( '%1$s of %2$s', 'classifence' ), number_format_i18n( $item['used'] ), number_format_i18n( $item['quota'] ) );
			}
			printf(
				'<div class="cf-meter"><div class="cf-meter-head"><span>%1$s</span><span class="cf-meter-value">%2$s</span></div><span class="cf-meter-track"><span class="cf-meter-fill%3$s" style="width:%4$d%%"></span></span></div>',
				esc_html( Summary::product_label( $product ) ),
				esc_html( $value ),
				$percent >= 80 ? ' is-high' : '',
				(int) $percent
			);
		}
		printf( '<p class="cf-card-foot"><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></p>', esc_url( Chrome::ACCOUNT_URL . 'usage' ), esc_html__( 'Usage and plans in your account', 'classifence' ) );
	}
}
