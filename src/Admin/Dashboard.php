<?php
/**
 * The Dashboard widget.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Connection;
use Classifence\Log\Reasons;
use Classifence\Options;
use Classifence\Reports\ProfileNotice;
use Classifence\Reports\Summary;

defined( 'ABSPATH' ) || exit;

/**
 * A Classifence box on WordPress's Dashboard for administrators, in the
 * Classifence look: the last 7 days checked and stopped, a bar per day, the
 * main kinds stopped, this month's use of the plan, and anything that needs
 * attention. It adds a box; it never removes WordPress's own.
 */
class Dashboard {

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the box.
	 *
	 * @param Options $options The settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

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
		echo '<div class="cfw-head">' . wp_kses( Chrome::logo_svg(), Chrome::svg_tags() ) . '<span class="cfw-title">' . esc_html__( 'Last 7 days', 'classifence' ) . '</span></div>';

		echo '<div class="cfw-tiles">';
		self::tile( __( 'Checked', 'classifence' ), number_format_i18n( $summary['checked'] ), '' );
		/* translators: %s: a percentage. */
		self::tile( __( 'Stopped', 'classifence' ), number_format_i18n( $summary['stopped'] ), sprintf( __( '%s%% of submissions', 'classifence' ), number_format_i18n( $summary['rate'], 1 ) ), 'accent' );
		if ( $summary['monitored'] > 0 ) {
			self::tile( __( 'Monitor mode', 'classifence' ), number_format_i18n( $summary['monitored'] ), __( 'would have been stopped', 'classifence' ), 'warn' );
		}
		echo '</div>';

		if ( $summary['checked'] > 0 ) {
			echo Charts::stacked_bars( $summary['buckets'], __( 'Submissions let through and stopped in the last 7 days.', 'classifence' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Charts escapes every value it writes.
		} else {
			echo '<p class="cf-empty">' . esc_html__( 'Nothing checked yet. Numbers appear here once visitors send your protected forms.', 'classifence' ) . '</p>';
		}

		$groups = Reasons::groups();
		$named  = array();
		foreach ( array_slice( $summary['groups'], 0, 4, true ) as $group => $count ) {
			$named[ $groups[ $group ] ] = $count;
		}
		if ( array() !== $named ) {
			echo '<h3 class="cfw-sub">' . esc_html__( 'What was stopped', 'classifence' ) . '</h3>';
			echo Charts::bar_list( $named ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Charts escapes every value it writes.
		}

		foreach ( $summary['usage'] as $product => $usage ) {
			if ( null === $usage['quota'] ) {
				continue;
			}
			$percent = Summary::used_percent( $usage['used'], $usage['quota'] );
			printf(
				'<div class="cf-meter"><div class="cf-meter-head"><span>%1$s</span><span class="cf-meter-value">%2$s</span></div><span class="cf-meter-track"><span class="cf-meter-fill%3$s" style="width:%4$d%%"></span></span></div>',
				esc_html( Summary::product_label( $product ) ),
				/* translators: 1: checks used this month, 2: the monthly quota. */
				esc_html( sprintf( __( '%1$s of %2$s', 'classifence' ), number_format_i18n( $usage['used'] ), number_format_i18n( $usage['quota'] ) ) ),
				$percent >= 80 ? ' is-high' : '',
				(int) $percent
			);
		}

		foreach ( $this->attention() as $note ) {
			printf( '<p class="cfw-note"><a href="%1$s">%2$s</a></p>', esc_url( $note[1] ), esc_html( $note[0] ) );
		}

		printf(
			'<p class="cfw-foot"><a class="button button-primary" href="%1$s">%2$s</a> <a href="%3$s">%4$s</a></p>',
			esc_url( DashboardPage::url() ),
			esc_html__( 'Open the dashboard', 'classifence' ),
			esc_url( LogPage::url() ),
			esc_html__( 'Activity log', 'classifence' )
		);
		echo '</div>';
	}

	/**
	 * What needs the owner's attention: setup, monitor mode, the key.
	 *
	 * @return array<int, array{0: string, 1: string}> Text and link.
	 */
	public function attention() {
		$notes = array();
		if ( ! Setup::is_done() ) {
			$notes[] = array( __( 'Finish setting up Classifence (2 minutes)', 'classifence' ), Setup::open_url() );
		}
		if ( $this->options->monitor_mode() ) {
			$notes[] = array( __( 'Monitor mode is on: nothing is stopped, only logged', 'classifence' ), SettingsPage::url( 'general' ) );
		}
		if ( array() !== ( new ProfileNotice( $this->options ) )->missing() ) {
			$notes[] = array( __( 'A profile your forms use is gone: they use Default until you choose another', 'classifence' ), SettingsPage::url( 'cloud' ) );
		}
		$issue = Connection::recent_issue();
		if ( ! empty( $issue ) ) {
			$notes[] = array( SettingsPage::error_text( (string) $issue['code'], (string) $issue['message'] ), SettingsPage::url( 'connection' ) );
		}
		return $notes;
	}

	/**
	 * A small number tile.
	 *
	 * @param string $label The label.
	 * @param string $value The number, formatted.
	 * @param string $note  A line under it.
	 * @param string $tone  accent, warn or empty.
	 * @return void
	 */
	private static function tile( $label, $value, $note, $tone = '' ) {
		printf(
			'<div class="cf-tile%1$s"><span class="cf-tile-label">%2$s</span><span class="cf-tile-value">%3$s</span>%4$s</div>',
			'' !== $tone ? ' cf-tile-' . esc_attr( $tone ) : '',
			esc_html( $label ),
			esc_html( $value ),
			'' !== $note ? '<span class="cf-tile-note">' . esc_html( $note ) . '</span>' : ''
		);
	}
}
