<?php
/**
 * The Dashboard (D3): spans, numbers, charts, forms, checklist and CSV.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\Charts;
use Classifence\Admin\DashboardPage;
use Classifence\Options;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Plugin;
use Classifence\Stats\Stats;

/**
 * The Dashboard on a real site.
 */
class DashboardTest extends TestCase {

	public function set_up() {
		parent::set_up();
		global $wpdb;
		Stats::install();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test fixtures in the plugin's own tables.
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', Stats::table() ) );
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', Stats::dims_table() ) );
		// phpcs:enable
		update_option( Options::OPTION, Options::defaults() );
		Plugin::instance()->options()->flush();
		$this->as_admin();
	}

	public function tear_down() {
		unset( $_GET['range'] );
		parent::tear_down();
	}

	public function test_spans() {
		$now  = strtotime( '2026-12-06 10:00:00' );
		$week = DashboardPage::span( 7, $now );
		$this->assertSame( '2026-11-30', $week['from'] );
		$this->assertSame( '2026-12-06', $week['to'] );
		$this->assertSame( '2026-11-23', $week['previous_from'] );
		$this->assertSame( '2026-11-29', $week['previous_to'] );

		$year = DashboardPage::span( 365, $now );
		$this->assertSame( '2026-01-01', $year['from'], '12 whole months.' );
		$this->assertSame( '2025-01-01', $year['previous_from'] );
		$this->assertSame( '2025-12-31', $year['previous_to'] );

		$_GET['range'] = '90';
		$this->assertSame( 90, DashboardPage::range() );
		$_GET['range'] = '1000';
		$this->assertSame( DashboardPage::DEFAULT_RANGE, DashboardPage::range() );
	}

	public function test_change_and_pace_in_words() {
		$this->assertSame( 'nothing yet', DashboardPage::change( 0, 0, 7 ) );
		$this->assertSame( 'none in the span before', DashboardPage::change( 5, 0, 7 ) );
		$this->assertSame( '▲ 50% on the span before', DashboardPage::change( 15, 10, 30 ) );
		$this->assertSame( '▼ 25% on the 12 months before', DashboardPage::change( 30, 40, 365 ) );
		$this->assertSame( 'same as the span before', DashboardPage::change( 10, 10, 7 ) );

		$now = strtotime( '2026-12-10 12:00:00' );
		$this->assertStringContainsString( 'December', DashboardPage::pace( 50, 100, $now ), '50 in 10 days runs out on day 20.' );
		$this->assertSame( '', DashboardPage::pace( 10, 100, $now ), 'At this pace it lasts the month.' );
		$this->assertStringContainsString( 'used up', DashboardPage::pace( 100, 100, $now ) );
		$this->assertSame( '', DashboardPage::pace( 10, null, $now ) );
	}

	public function test_buckets_per_day_and_per_month() {
		$form = new Submission( array( 'area' => 'form' ) );
		Stats::record( $form, Verdict::allow() );
		Stats::record( $form, Verdict::block( 'honeypot', 'No.' ) );
		$monitored            = Verdict::block( 'country', 'No.' );
		$monitored->monitored = true;
		Stats::record( $form, $monitored );

		$days = DashboardPage::buckets( 7 );
		$this->assertCount( 7, $days );
		$today = end( $days );
		$this->assertSame( 1, $today['allowed'] );
		$this->assertSame( 1, $today['stopped'] );
		$this->assertSame( 1, $today['monitored'] );

		$months = DashboardPage::buckets( 365 );
		$this->assertCount( 12, $months );
		$this->assertSame( 1, end( $months )['stopped'] );
	}

	public function test_forms_get_readable_names() {
		$cf7 = self::factory()->post->create(
			array(
				'post_type'  => 'post',
				'post_title' => 'Contact us',
			)
		);
		$this->assertSame( 'Contact Form 7: Contact us', DashboardPage::form_name( 'form', 'cf7', (string) $cf7 ) );
		$this->assertSame( 'Fluent Forms #3', DashboardPage::form_name( 'form', 'fluentforms', '3' ) );
		$this->assertSame( 'Elementor Pro #6982f29', DashboardPage::form_name( 'form', 'elementor', '6982f29' ) );
		$this->assertSame( 'Registration (WooCommerce)', DashboardPage::form_name( 'register', 'woocommerce', '' ) );

		foreach ( array( '1', '2', '3' ) as $post ) {
			Stats::record(
				new Submission(
					array(
						'area'        => 'comment',
						'integration' => 'core',
						'form_id'     => $post,
					)
				),
				Verdict::allow()
			);
		}
		$forms = DashboardPage::forms( Stats::today(), Stats::today() );
		$this->assertCount( 1, $forms, 'Comments on every post are one row.' );
		$this->assertSame( 'Comments', $forms[0]['name'] );
		$this->assertSame( 3, $forms[0]['checked'] );
	}

	public function test_the_checklist() {
		$states = array();
		foreach ( ( new DashboardPage( Plugin::instance()->options() ) )->checklist() as $item ) {
			$states[ $item['text'] ] = $item['state'];
		}
		$this->assertSame( 'off', $states['No Classifence key: disposable email and AI spam detection are off'] );
		$this->assertSame( 'ok', $states['Bot traps are on'] );
		$this->assertSame( 'info', $states['Turnstile is not set up (optional)'] );

		update_option( Options::OPTION, array_merge( Options::defaults(), array( 'monitor_mode' => true ) ) );
		Plugin::instance()->options()->flush();
		$texts = wp_list_pluck( ( new DashboardPage( Plugin::instance()->options() ) )->checklist(), 'state', 'text' );
		$this->assertSame( 'warn', $texts['Monitor mode is on: nothing is stopped, only logged'] );
	}

	public function test_the_page_renders_every_card() {
		$form = new Submission(
			array(
				'area'        => 'form',
				'integration' => 'cf7',
				'form_id'     => '12',
				'email'       => 'x@mailinator.com',
			)
		);
		Stats::record( $form, Verdict::allow() );
		Stats::record( $form, Verdict::block( 'disposable_email', 'No.', array( 'country' => 'RU' ) ) );
		Stats::dimension( 'team', 'billing' );
		$_GET['range'] = '7';
		ob_start();
		( new DashboardPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		foreach ( array( 'cf-pill is-current', 'Submissions per day', 'What was stopped', 'Top reasons', 'Forms', 'Protection checklist', 'When attacks come', 'Russia', 'mailinator.com', 'Smart routing', 'Billing', 'Latest stopped', 'Download CSV', 'Show as a table' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html, $needle );
		}
		$this->assertStringNotContainsString( '<script', $html, 'The Dashboard runs no script.' );
	}

	public function test_csv() {
		Stats::record(
			new Submission(
				array(
					'area'        => 'form',
					'integration' => 'custom',
					'form_id'     => '=HYPERLINK("x")',
				)
			),
			Verdict::block( 'honeypot', 'No.' )
		);
		$out = fopen( 'php://memory', 'w+' );
		$this->assertSame( 1, DashboardPage::write_csv( $out, Stats::today(), Stats::today() ) );
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		fclose( $out );
		$this->assertStringContainsString( 'Date,Place,Form,Outcome,Reason,Count', $csv );
		$this->assertStringContainsString( 'Bot trap: hidden field filled in', $csv );
		$this->assertStringNotContainsString( ',=HYPERLINK', $csv, 'Formula cells are defused.' );
	}

	public function test_heatmap_and_chart_markup() {
		$form = new Submission( array( 'area' => 'form' ) );
		$time = strtotime( 'next monday 14:30' );
		Stats::record( $form, Verdict::block( 'honeypot', 'No.' ), $time );
		$grid = Stats::heatmap( Stats::today( $time ), Stats::today( $time ) );
		$this->assertSame( 1, $grid[1][ (int) wp_date( 'G', $time ) ] );
		$this->assertCount( 7, $grid );
		$this->assertCount( 24, $grid[7] );

		$svg = Charts::heatmap( $grid, 'Summary' );
		$this->assertStringContainsString( 'class="cf-heat-4"', $svg, 'The busiest cell is darkest.' );
		$this->assertSame( 4, Charts::nice_max( 3 ) );
		$this->assertSame( 50, Charts::nice_max( 43 ) );
		$this->assertSame( 200, Charts::nice_max( 120 ) );

		$bars = Charts::stacked_bars(
			array(
				array(
					'label'     => '<b>Dec 6</b>',
					'title'     => 'December "6"',
					'allowed'   => 3,
					'stopped'   => 1,
					'monitored' => 0,
				),
			),
			'A <summary>'
		);
		$this->assertStringNotContainsString( '<b>', $bars, 'Labels are escaped.' );
		$this->assertStringContainsString( 'aria-label="A &lt;summary&gt;"', $bars );
		$this->assertStringContainsString( 'class="cf-chart-stopped"', $bars );
		$this->assertStringNotContainsString( 'class="cf-chart-monitored"', $bars, 'Empty parts draw nothing.' );
	}
}
