<?php
/**
 * The Dashboard widget.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Connection;
use Classifence\Log\Reasons;
use Classifence\Reports\Summary;

defined( 'ABSPATH' ) || exit;

/**
 * A small Classifence box on the Dashboard for administrators: what was
 * stopped this week, by group, and this month's use of the plan. It adds a
 * box; it never removes WordPress's own.
 */
class Dashboard {

	/**
	 * Register with WordPress.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_dashboard_setup', array( $this, 'add' ) );
	}

	/**
	 * Add the box for administrators.
	 *
	 * @return void
	 */
	public function add() {
		if ( current_user_can( 'manage_options' ) ) {
			wp_add_dashboard_widget( 'classifence_dashboard', __( 'Classifence', 'classifence' ), array( $this, 'render' ) );
		}
	}

	/**
	 * The box's content.
	 *
	 * @return void
	 */
	public function render() {
		$summary = Summary::build( 7 );
		echo '<div class="classifence-widget">';
		echo '<p class="classifence-widget-total"><strong>' . esc_html( number_format_i18n( $summary['total'] ) ) . '</strong> ' . esc_html__( 'submissions stopped in the last 7 days', 'classifence' ) . '</p>';
		if ( $summary['monitored'] > 0 ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %d: count. */
					_n( '%d of them in monitor mode: logged, let through.', '%d of them in monitor mode: logged, let through.', $summary['monitored'], 'classifence' ),
					$summary['monitored']
				)
			) . '</p>';
		}
		$groups = Reasons::groups();
		$max    = array() === $summary['groups'] ? 0 : max( $summary['groups'] );
		if ( $max > 0 ) {
			echo '<table class="classifence-bars">';
			foreach ( $summary['groups'] as $group => $count ) {
				printf(
					'<tr><td>%1$s</td><td class="classifence-bar-cell"><span class="classifence-bar" style="width:%2$d%%"></span></td><td class="classifence-bar-count">%3$s</td></tr>',
					esc_html( $groups[ $group ] ),
					(int) Summary::percent( $count, $max ),
					esc_html( number_format_i18n( $count ) )
				);
			}
			echo '</table>';
		}
		foreach ( $summary['usage'] as $product => $usage ) {
			if ( null === $usage['quota'] ) {
				continue;
			}
			printf(
				'<p class="classifence-usage">%1$s: %2$s / %3$s <span class="classifence-meter"><span style="width:%4$d%%"></span></span></p>',
				esc_html( Summary::product_label( $product ) ),
				esc_html( number_format_i18n( $usage['used'] ) ),
				esc_html( number_format_i18n( $usage['quota'] ) ),
				(int) min( 100, $usage['quota'] > 0 ? round( 100 * $usage['used'] / $usage['quota'] ) : 0 )
			);
		}
		$issue = Connection::recent_issue();
		if ( ! empty( $issue ) ) {
			echo '<p class="classifence-hint">' . esc_html( SettingsPage::error_text( (string) $issue['code'], (string) $issue['message'] ) ) . '</p>';
		}
		printf(
			'<p><a href="%1$s">%2$s</a> · <a href="%3$s">%4$s</a></p>',
			esc_url( LogPage::url() ),
			esc_html__( 'Activity log', 'classifence' ),
			esc_url( SettingsPage::url() ),
			esc_html__( 'Settings', 'classifence' )
		);
		echo '</div>';
	}
}
