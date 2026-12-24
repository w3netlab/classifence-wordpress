<?php
/**
 * The activity log screen, the dashboard, the weekly report and the tools.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\Dashboard;
use Classifence\Admin\LogPage;
use Classifence\Admin\ReviewNotice;
use Classifence\Admin\Setup;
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
		$this->assertStringContainsString( '6 setup steps left.', $html );
		$this->assertStringContainsString( 'Open the dashboard', $html );
	}

	/**
	 * WordPress's Dashboard box.
	 *
	 * @return string
	 */
	private function box() {
		ob_start();
		( new Dashboard( Plugin::instance()->options() ) )->render();
		return (string) ob_get_clean();
	}

	/**
	 * Finish the setup guide.
	 *
	 * @param string[] $skipped Steps skipped.
	 * @return void
	 */
	private function finish_setup( array $skipped = array() ) {
		$progress = array_fill_keys( array_keys( Setup::steps() ), Setup::DONE );
		foreach ( $skipped as $step ) {
			$progress[ $step ] = Setup::SKIPPED;
		}
		update_option( Setup::PROGRESS_OPTION, $progress );
		update_option( Setup::OPTION, 'done' );
	}

	public function test_the_dashboard_box_shows_the_setup_steps_until_all_are_done() {
		$this->as_admin();
		$this->finish_setup( array( 'turnstile' ) );
		$html = $this->box();
		$this->assertStringContainsString( '1 setup step left.</strong> Turnstile stops bots early.', $html );
		$this->assertStringContainsString( '>Finish 1 step</a>', $html );
		$this->assertStringContainsString( 'classifence_setup=open', $html, 'The button opens the guide.' );
		$this->assertSame( 6, substr_count( $html, '<li class="cfw-step' ) );
		$this->assertSame( 5, substr_count( $html, 'cfw-step is-done' ) );
		$this->assertStringContainsString( '<span class="screen-reader-text">Turnstile: skipped</span>', $html );

		$this->finish_setup( array( 'key', 'turnstile' ) );
		$this->assertStringContainsString( '2 setup steps left.</strong> A free key adds AI spam checks.', $this->box() );

		$this->finish_setup();
		$this->assertStringNotContainsString( 'cfw-setup', $this->box() );
	}

	/**
	 * What the review notice prints on a screen.
	 *
	 * @param string $screen A screen's ID.
	 * @return string
	 */
	private function review_notice( $screen = 'dashboard' ) {
		set_current_screen( $screen );
		ob_start();
		( new ReviewNotice( Plugin::instance()->options() ) )->render();
		return (string) ob_get_clean();
	}

	/**
	 * A site that has earned the review notice: setup finished, three weeks
	 * of counting, 120 stops.
	 *
	 * @return int The administrator.
	 */
	private function earned() {
		$admin = $this->as_admin();
		$this->finish_setup( array( 'turnstile' ) );
		update_option( Stats::SINCE_OPTION, Stats::today( time() - 21 * DAY_IN_SECONDS ) );
		for ( $i = 0; $i < 120; $i++ ) {
			$area = $i < 70 ? 'form' : ( $i < 119 ? 'comment' : 'login' );
			Stats::record( new Submission( array( 'area' => $area ) ), Verdict::block( 'honeypot', 'No.' ) );
		}
		return $admin;
	}

	public function test_the_review_notice_speaks_with_the_sites_own_numbers() {
		$this->earned();
		// Not counted: monitor mode let it through.
		$this->entry( 'honeypot', array(), true );
		Stats::dimension( 'team', 'sales' );
		Stats::dimension( 'team', 'none' );
		$html = $this->review_notice();
		$this->assertStringContainsString( 'Classifence has stopped 120 spam and bot submissions here since ', $html );
		$this->assertStringContainsString( 'That is 70 form messages, 49 comments, and 1 login attempt.', $html );
		$this->assertStringNotContainsString( 'sorted', $html, 'Smart routing is off.' );
		$this->assertStringContainsString( 'is-dismissible', $html );
		$this->assertStringContainsString( 'honest review', $html );
		$this->assertStringNotContainsString( '5-star', $html, 'Nobody is pressed for a rating.' );

		update_option( Options::OPTION, array_merge( Options::defaults(), array( 'routing_enabled' => true ) ) );
		Plugin::instance()->options()->flush();
		$this->assertStringContainsString( 'It also sorted 1 message for your teams.', $this->review_notice() );
	}

	public function test_the_review_notice_waits_until_it_is_earned() {
		$this->earned();
		foreach ( array( 'dashboard', 'plugins' ) as $screen ) {
			$this->assertNotSame( '', $this->review_notice( $screen ), $screen );
		}
		foreach ( array( 'edit-post', 'update-core', 'plugins-network' ) as $screen ) {
			$this->assertSame( '', $this->review_notice( $screen ), $screen );
		}

		update_option( Stats::SINCE_OPTION, Stats::today( time() - 5 * DAY_IN_SECONDS ) );
		$this->assertSame( '', $this->review_notice(), 'Too soon.' );
		update_option( Stats::SINCE_OPTION, Stats::today( time() - 21 * DAY_IN_SECONDS ) );

		delete_option( Setup::OPTION );
		$this->assertSame( '', $this->review_notice(), 'Setup is not finished.' );
		update_option( Setup::OPTION, 'done' );

		update_option( Options::OPTION, array_merge( Options::defaults(), array( 'monitor_mode' => true ) ) );
		Plugin::instance()->options()->flush();
		$this->assertSame( '', $this->review_notice(), 'Monitor mode stops nothing.' );
		update_option( Options::OPTION, Options::defaults() );
		Plugin::instance()->options()->flush();

		\Classifence\Connection::record_issue( 'unauthorized', 'Refused.' );
		$this->assertSame( '', $this->review_notice(), 'Something needs fixing first.' );
		delete_option( \Classifence\Connection::ISSUE_OPTION );
		$this->assertNotSame( '', $this->review_notice() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->review_notice(), 'Administrators only.' );
	}

	public function test_the_review_notice_needs_enough_stops() {
		$this->as_admin();
		$this->finish_setup();
		update_option( Stats::SINCE_OPTION, Stats::today( time() - 21 * DAY_IN_SECONDS ) );
		$this->entry( 'honeypot' );
		$this->assertSame( '', $this->review_notice() );
	}

	public function test_the_review_notice_rests_and_ends() {
		$first = $this->earned();
		$now   = time();
		$ask   = new ReviewNotice( Plugin::instance()->options() );
		ReviewNotice::choose( 'later', $first, $now );
		$this->assertFalse( $ask->may_ask( $now + 89 * DAY_IN_SECONDS ) );
		$this->assertTrue( $ask->may_ask( $now + 91 * DAY_IN_SECONDS ) );

		$second = $this->as_admin();
		$this->assertTrue( $ask->may_ask( $now ), 'Later is one person\'s choice.' );

		wp_set_current_user( $first );
		ReviewNotice::choose( 'later', $first, $now + 91 * DAY_IN_SECONDS );
		ReviewNotice::choose( 'later', $first, $now + 182 * DAY_IN_SECONDS );
		$this->assertFalse( $ask->may_ask( $now + 1000 * DAY_IN_SECONDS ), 'Asked three times at most.' );

		wp_set_current_user( $second );
		$this->assertStringStartsWith( 'https://wordpress.org/support/plugin/classifence/reviews/', ReviewNotice::choose( 'review', $second, $now ) );
		$this->assertFalse( $ask->may_ask( $now + 1000 * DAY_IN_SECONDS ), 'Done for the whole site.' );
		add_filter( 'allowed_redirect_hosts', array( ReviewNotice::class, 'allow_wordpress_org' ) );
		$this->assertSame( ReviewNotice::REVIEW_URL, wp_validate_redirect( ReviewNotice::REVIEW_URL, 'refused' ) );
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
		$this->assertStringContainsString( 'Classifence stopped 2 spam and bot submissions this week', $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'Stopped this week: 2 form messages.', $this->mails[0]['message'] );
		$this->assertStringContainsString( '100.0% of everything checked', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Disposable or invalid email', $this->mails[0]['message'] );
		$this->assertStringContainsString( '#087d75', $this->mails[0]['message'], 'In the Classifence colours.' );
		$this->assertStringContainsString( 'page=classifence-dashboard', $this->mails[0]['message'] );
		$this->assertStringNotContainsString( 'quickchart', $this->mails[0]['message'] );
		$this->assertStringNotContainsString( '<img', $this->mails[0]['message'], 'Nothing loaded from outside.' );
		$this->assertStringNotContainsString( 'visitor@example.com', $this->mails[0]['message'], 'No personal data in the report.' );

		$this->assertFalse( $report->maybe_send( time() + DAY_IN_SECONDS ), 'Once a week.' );
		$next = time() + 7 * DAY_IN_SECONDS;
		Stats::record( new Submission( array( 'area' => 'form' ) ), Verdict::block( 'honeypot', 'No.' ), $next );
		$this->assertTrue( $report->maybe_send( $next ) );
	}

	public function test_no_weekly_report_when_nothing_was_stopped() {
		$report = new WeeklyReport( Plugin::instance()->options() );
		Stats::record( new Submission( array( 'area' => 'form' ) ), Verdict::allow() );
		$this->assertFalse( $report->maybe_send( time() ) );
		$this->assertCount( 0, $this->mails );

		// The week still counts as reported: the next look is a week later.
		$next = time() + 7 * DAY_IN_SECONDS;
		Stats::record( new Submission( array( 'area' => 'form' ) ), Verdict::block( 'honeypot', 'No.' ), $next );
		$this->assertFalse( $report->maybe_send( time() + DAY_IN_SECONDS ) );
		$this->assertTrue( $report->maybe_send( $next ) );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'stopped 1 spam or bot submission this week', $this->mails[0]['subject'] );
	}

	public function test_the_weekly_report_in_monitor_mode_claims_nothing() {
		$this->entry( 'honeypot', array(), true );
		$this->entry( 'too_fast', array(), true );
		$this->entry( 'ai_spam', array( 'area' => 'comment' ), true );
		$this->assertTrue( ( new WeeklyReport( Plugin::instance()->options() ) )->send( time() ) );
		$this->assertStringContainsString( 'Classifence would have stopped 3 spam and bot submissions this week', $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'Would have been stopped this week: 2 form messages and 1 comment.', $this->mails[0]['message'] );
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
