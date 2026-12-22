<?php
/**
 * The activity log screen, the dashboard, the weekly report and the tools.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\Dashboard;
use Classifence\Admin\LogPage;
use Classifence\Admin\LogTable;
use Classifence\Admin\ToolsTab;
use Classifence\Log\Log;
use Classifence\Options;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Plugin;
use Classifence\Reports\WeeklyReport;
use Classifence\Stats\Stats;

/**
 * P6 on a real site.
 */
class AdminTest extends TestCase {

	/**
	 * Mail WordPress was asked to send.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $mails = array();

	public function set_up() {
		parent::set_up();
		$this->mails = array();
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
		update_option( Options::OPTION, Options::defaults() );
		Plugin::instance()->options()->flush();
		delete_option( WeeklyReport::SENT_OPTION );
		// The statistics, as the box and the report read them (a TRUNCATE in another test commits).
		global $wpdb;
		Stats::install();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test fixtures in the plugin's own tables.
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', Stats::table() ) );
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', Stats::dims_table() ) );
		// phpcs:enable
	}

	/**
	 * Keep mail instead of sending it.
	 *
	 * @param null|bool            $short Short-circuit.
	 * @param array<string, mixed> $atts  to, subject, message, headers.
	 * @return bool
	 */
	public function catch_mail( $short, $atts ) {
		unset( $short );
		$this->mails[] = $atts;
		return true;
	}

	/**
	 * Log an entry.
	 *
	 * @param string               $reason  Reason.
	 * @param array<string, mixed> $fields  Submission fields.
	 * @param bool                 $monitor Monitored.
	 * @return void
	 */
	private function entry( $reason, array $fields = array(), $monitor = false ) {
		$verdict            = Verdict::block( $reason, 'No.' );
		$verdict->monitored = $monitor;
		$submission         = new Submission(
			array_merge(
				array(
					'area'    => 'form',
					'email'   => 'visitor@example.com',
					'ip'      => '203.0.113.9',
					'subject' => 'Hello',
					'message' => 'A message',
				),
				$fields
			)
		);
		Log::record( $submission, $verdict );
		Stats::record( $submission, $verdict );
	}

	public function test_the_log_filters_searches_and_pages() {
		$this->entry( 'honeypot' );
		$this->entry(
			'ai_spam',
			array(
				'area'  => 'comment',
				'email' => 'spammer@spam.example',
			)
		);
		$this->entry( 'country', array(), true );
		for ( $i = 0; $i < 22; $i++ ) {
			$this->entry( 'rate_limit', array( 'ip' => '198.51.100.' . $i ) );
		}
		$this->assertSame( 25, Log::query( array() )['total'] );
		$this->assertCount( 20, Log::query( array(), 20, 1 )['rows'] );
		$this->assertCount( 5, Log::query( array(), 20, 2 )['rows'] );
		$this->assertSame( 1, Log::query( array( 'reason' => 'ai_spam' ) )['total'] );
		$this->assertSame( 1, Log::query( array( 'area' => 'comment' ) )['total'] );
		$this->assertSame( 1, Log::query( array( 'monitored' => '1' ) )['total'] );
		$this->assertSame( 1, Log::query( array( 'search' => 'spam.example' ) )['total'] );
		$this->assertSame( 1, Log::query( array( 'search' => '198.51.100.21' ) )['total'] );
		$this->assertSame( 0, Log::query( array( 'search' => "x' OR '1'='1" ) )['total'], 'Searches are values, never SQL.' );

		$counts = Log::counts_since( time() - DAY_IN_SECONDS );
		$this->assertSame( 25, $counts['total'] );
		$this->assertSame( 1, $counts['monitored'] );
		$this->assertSame( 22, $counts['reasons']['rate_limit'] );

		$ids = wp_list_pluck( Log::query( array( 'reason' => 'rate_limit' ), 5 )['rows'], 'id' );
		$this->assertSame( 5, Log::delete( $ids ) );
		$this->assertSame( 20, Log::count() );
		Log::clear();
		$this->assertSame( 0, Log::count() );
	}

	public function test_row_actions_correct_mistakes() {
		$this->entry(
			'disposable_email',
			array(
				'email' => 'Real.Person@newmail.example',
				'ip'    => '203.0.113.77',
			)
		);
		$id   = (int) Log::query( array() )['rows'][0]['id'];
		$page = new LogPage( Plugin::instance()->options() );

		$this->assertSame( 'allowed_email', $page->apply( 'allow_email', $id ) );
		$this->assertContains( 'real.person@newmail.example', Plugin::instance()->options()->list_of( 'allowed_emails' ) );
		$this->assertSame( 'allowed_ip', $page->apply( 'allow_ip', $id ) );
		$this->assertSame( array( '203.0.113.77' ), Plugin::instance()->options()->list_of( 'allowed_ips' ) );

		update_option( Options::KEY_OPTION, 'clf_live_fixture_key' );
		$this->answer = array( 202, '{"status":"accepted"}' );
		$this->assertSame( 'reported', ( new LogPage( Plugin::instance()->options() ) )->apply( 'report', $id ) );
		$sent = end( $this->requests );
		$this->assertStringEndsWith( '/v1/feedback', $sent['url'] );
		$this->assertSame(
			array(
				'domain'   => 'newmail.example',
				'expected' => 'clean',
			),
			json_decode( (string) $sent['args']['body'], true ),
			'Only the domain is reported, never the address.'
		);

		$this->assertSame( 'deleted', $page->apply( 'delete', $id ) );
		$this->assertSame( 'missing', $page->apply( 'delete', $id ) );
	}

	public function test_the_csv_export_defuses_formulas() {
		$this->entry(
			'blocked_keyword',
			array(
				'subject' => '=HYPERLINK("http://evil.example","x")',
				'message' => '+1 offer',
			)
		);
		$out = fopen( 'php://memory', 'w+' );
		$this->assertSame( 1, LogPage::write_csv( $out, array() ) );
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		fclose( $out );
		$this->assertStringContainsString( '"Date (UTC)",Decision,Reason', $csv );
		$this->assertStringContainsString( 'Blocked word', $csv );
		$this->assertStringContainsString( "\"'=HYPERLINK", $csv );
		$this->assertStringContainsString( "'+1 offer", $csv );
	}

	public function test_a_message_cannot_leave_its_csv_cell() {
		$message = 'Hello \\",=1+1,"';
		$this->entry( 'blocked_word', array( 'message' => $message ) );
		$out = fopen( 'php://memory', 'w+' );
		LogPage::write_csv( $out, array() );
		rewind( $out );
		// As a spreadsheet reads it: only a doubled quote stands for a quote.
		fgetcsv( $out, 0, ',', '"', '' );
		$cells = (array) fgetcsv( $out, 0, ',', '"', '' );
		fclose( $out );
		$this->assertCount( 11, $cells );
		$this->assertSame( $message, end( $cells ) );
	}

	public function test_the_log_page_renders() {
		$this->as_admin();
		set_current_screen( 'classifence_page_classifence-log' );
		$this->entry( 'ai_spam', array( 'area' => 'comment' ) );
		$this->entry( 'country', array(), true );
		ob_start();
		( new LogPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'AI spam detection', $html );
		$this->assertStringContainsString( 'monitor mode: let through', $html );
		$this->assertStringContainsString( 'Always allow this email', $html );
		$this->assertStringContainsString( 'Export as CSV', $html );
		$this->assertStringContainsString( 'edit-comments.php?comment_status=spam', $html );
	}

	public function test_the_dashboard_box() {
		$this->as_admin();
		$this->entry( 'honeypot' );
		$this->entry( 'too_fast' );
		$this->entry( 'ai_spam' );
		Stats::record( new Submission( array( 'area' => 'form' ) ), Verdict::allow() );
		ob_start();
		( new Dashboard( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<span class="cf-tile-value">4</span>', $html, 'Checked.' );
		$this->assertStringContainsString( '<span class="cf-tile-value">3</span>', $html, 'Stopped.' );
		$this->assertStringContainsString( 'class="cf-chart"', $html, 'A bar per day.' );
		$this->assertStringContainsString( 'Bots caught by the traps', $html );
		$this->assertStringContainsString( 'AI spam', $html );
		$this->assertStringContainsString( 'Finish setting up Classifence', $html );
		$this->assertStringContainsString( 'Open the dashboard', $html );
	}

	public function test_the_weekly_report() {
		$report = new WeeklyReport( Plugin::instance()->options() );
		$this->assertTrue( (bool) Plugin::instance()->options()->get( 'weekly_report' ), 'On by default (0.16.0).' );
		update_option( Options::OPTION, array_merge( Options::defaults(), array( 'weekly_report' => false ) ) );
		Plugin::instance()->options()->flush();
		$this->assertFalse( $report->maybe_send( time() ), 'Switched off: nothing sent.' );

		update_option(
			Options::OPTION,
			array_merge(
				Options::defaults(),
				array(
					'weekly_report' => true,
					'report_email'  => 'owner@example.com',
				)
			)
		);
		Plugin::instance()->options()->flush();
		$this->entry( 'honeypot' );
		$this->entry( 'disposable_email' );
		$this->assertTrue( $report->maybe_send( time() ) );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'owner@example.com', $this->mails[0]['to'] );
		$this->assertStringContainsString( 'stopped 2 submissions this week', $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'Disposable email', $this->mails[0]['message'] );
		$this->assertStringContainsString( '#087d75', $this->mails[0]['message'], 'In the Classifence colours.' );
		$this->assertStringContainsString( 'page=classifence-dashboard', $this->mails[0]['message'] );
		$this->assertStringNotContainsString( 'quickchart', $this->mails[0]['message'] );
		$this->assertStringNotContainsString( '<img', $this->mails[0]['message'], 'Nothing loaded from outside.' );
		$this->assertStringNotContainsString( 'visitor@example.com', $this->mails[0]['message'], 'No personal data in the report.' );

		$this->assertFalse( $report->maybe_send( time() + DAY_IN_SECONDS ), 'Once a week.' );
		$this->assertTrue( $report->maybe_send( time() + 7 * DAY_IN_SECONDS ) );
	}

	public function test_settings_export_and_import() {
		update_option( Options::KEY_OPTION, 'clf_live_secret_fixture' );
		update_option( Options::TURNSTILE_SECRET_OPTION, '0x4AAAAAAAsecret-fixture' );
		update_option(
			Options::OPTION,
			array_merge(
				Options::defaults(),
				array(
					'blocked_domains' => 'spam.example',
					'country_mode'    => 'block',
					'countries'       => array( 'RU' ),
				)
			)
		);
		Plugin::instance()->options()->flush();
		$tools = new ToolsTab( Plugin::instance()->options() );
		$json  = $tools->export_json();
		$this->assertStringNotContainsString( 'secret_fixture', $json );
		$this->assertStringNotContainsString( 'secret-fixture', $json );
		$this->assertSame( 'classifence', json_decode( $json, true )['plugin'] );

		update_option( Options::OPTION, Options::defaults() );
		Plugin::instance()->options()->flush();
		$result = $tools->import_json( $json );
		$this->assertTrue( $result['ok'] );
		$this->assertSame( array( 'spam.example' ), Plugin::instance()->options()->list_of( 'blocked_domains' ) );
		$this->assertSame( array( 'RU' ), Plugin::instance()->options()->strings( 'countries' ) );

		$this->assertFalse( $tools->import_json( '{"plugin":"other","settings":{}}' )['ok'] );
		$this->assertFalse( $tools->import_json( 'not json' )['ok'] );
		$tools->import_json( '{"plugin":"classifence","settings":{"country_mode":"everything","evil":"x","rate_limit_max":"9999"}}' );
		$this->assertSame( 'off', Plugin::instance()->options()->get( 'country_mode' ), 'Imported values are checked like typed ones.' );
		$this->assertSame( 100, Plugin::instance()->options()->get( 'rate_limit_max' ) );
		$this->assertArrayNotHasKey( 'evil', get_option( Options::OPTION ) );
	}
}
