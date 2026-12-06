<?php
/**
 * D4: the activity log's chips, drawer and domain block, the attack alert,
 * the setup guide and "Test a submission".
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\DashboardPage;
use Classifence\Admin\LogPage;
use Classifence\Admin\Setup;
use Classifence\Admin\Tester;
use Classifence\Log\Log;
use Classifence\Options;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Plugin;
use Classifence\Reports\AttackAlert;
use Classifence\Routing\Router;
use Classifence\Stats\Stats;

/**
 * D4 on a real site.
 */
class ExtrasTest extends TestCase {

	/**
	 * Mail WordPress was asked to send.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $mails = array();

	/**
	 * Components the fake /v1/analyze answers with: name => data.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private $components = array();

	public function set_up() {
		parent::set_up();
		global $wpdb;
		Log::install();
		Stats::install();
		Log::clear();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test fixtures in the plugin's own tables.
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', Stats::table() ) );
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', Stats::dims_table() ) );
		// phpcs:enable
		$this->mails      = array();
		$this->components = array();
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
		$this->settings( array() );
		delete_option( Setup::OPTION );
		delete_option( AttackAlert::SENT_OPTION );
		delete_transient( AttackAlert::CHECKED_TRANSIENT );
		wp_clear_scheduled_hook( AttackAlert::SEND_ACTION );
		Router::forget();
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10 );
		unset( $_GET['entry'], $_GET['group'], $_REQUEST['group'] );
		Router::forget();
		parent::tear_down();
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
	 * Save settings over the defaults.
	 *
	 * @param array<string, mixed> $values Settings.
	 * @return void
	 */
	private function settings( array $values ) {
		update_option( Options::OPTION, array_merge( Options::defaults(), $values ) );
		Plugin::instance()->options()->flush();
	}

	/**
	 * Log a stopped submission.
	 *
	 * @param string               $reason  Reason.
	 * @param array<string, mixed> $fields  Submission fields.
	 * @param array<string, mixed> $details Verdict details.
	 * @return int The entry's ID.
	 */
	private function entry( $reason, array $fields = array(), array $details = array() ) {
		Log::record(
			new Submission(
				array_merge(
					array(
						'area'    => 'form',
						'email'   => 'visitor@spam-domain.example',
						'ip'      => '203.0.113.9',
						'subject' => 'Hello',
						'message' => "Line one\nLine two",
					),
					$fields
				)
			),
			Verdict::block( $reason, 'No.', $details )
		);
		return (int) Log::query( array() )['rows'][0]['id'];
	}

	/**
	 * Answer /v1/analyze from $this->components.
	 *
	 * @param false|array<string, mixed> $pre  Short-circuit value.
	 * @param array<string, mixed>       $args Request arguments.
	 * @param string                     $url  URL.
	 * @return array<string, mixed>
	 */
	public function fake_http( $pre, $args, $url ) {
		if ( false !== strpos( $url, '/v1/analyze' ) ) {
			$data = array(
				'schema_version' => '2.0',
				'request_id'     => 'req_fixture',
				'status'         => 'complete',
			);
			foreach ( array( 'disposable_email', 'spam', 'ticket', 'language' ) as $name ) {
				$data[ $name ] = array(
					'status' => isset( $this->components[ $name ] ) ? 'ok' : 'not_requested',
					'data'   => isset( $this->components[ $name ] ) ? $this->components[ $name ] : null,
				);
			}
			$this->answer = array( 200, (string) wp_json_encode( $data ) );
		}
		return parent::fake_http( $pre, $args, $url );
	}

	public function test_chips_filter_the_log_by_kind() {
		$this->entry( 'honeypot' );
		$this->entry( 'too_fast' );
		$this->entry( 'disposable_email' );
		$this->assertSame( 2, Log::query( array( 'group' => 'bots' ) )['total'] );
		$this->assertSame( 1, Log::query( array( 'group' => 'email' ) )['total'] );
		$this->assertSame( 3, Log::query( array( 'group' => 'nonsense' ) )['total'], 'An unknown kind filters nothing.' );

		$this->as_admin();
		set_current_screen( 'classifence_page_classifence-log' );
		$_GET['group']     = 'bots';
		$_REQUEST['group'] = 'bots';
		ob_start();
		( new LogPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'class="cf-chips"', $html );
		$this->assertMatchesRegularExpression( '/cf-chip cf-chip-bots is-current[^>]*>Bots caught by the traps <span class="cf-chip-count">2/', $html );
		$this->assertStringContainsString( 'name="group" value="bots"', $html, 'Search keeps the chosen kind.' );
		$this->assertStringContainsString( '<span class="cf-chip cf-chip-bots">Bot trap: sent too fast</span>', $html, 'Reasons show as chips.' );
	}

	public function test_the_drawer_explains_an_entry_and_offers_fixes() {
		$this->as_admin();
		set_current_screen( 'classifence_page_classifence-log' );
		$id            = $this->entry( 'country', array(), array( 'country' => 'RU' ) );
		$_GET['entry'] = (string) $id;
		ob_start();
		( new LogPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'class="cf-drawer"', $html );
		$this->assertStringContainsString( 'not accepted by your country rule', $html );
		$this->assertStringContainsString( '203.0.113.9 · Russia', $html );
		$this->assertStringContainsString( "Line one\nLine two", $html, 'The whole message, as typed.' );
		$this->assertStringContainsString( 'Block spam-domain.example', $html );
		$this->assertStringContainsString( 'stay=1', $html, 'Actions come back to the entry.' );
		$this->assertStringNotContainsString( '<script', $html, 'The drawer runs no script.' );

		$gmail         = $this->entry( 'ai_spam', array( 'email' => 'someone@gmail.com' ) );
		$_GET['entry'] = (string) $gmail;
		ob_start();
		( new LogPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'Block gmail.com', $html );
		$this->assertStringContainsString( 'Shared mail services such as Gmail cannot be blocked', $html );
	}

	public function test_blocking_a_domain_from_the_log() {
		$page = new LogPage( Plugin::instance()->options() );
		$this->assertSame( 'blocked', $page->apply( 'block_domain', $this->entry( 'ai_spam', array( 'email' => 'Bot@Spam-Domain.Example' ) ) ) );
		$this->assertSame( array( 'spam-domain.example' ), Plugin::instance()->options()->list_of( 'blocked_domains' ) );

		$this->assertSame( 'not_blocked', $page->apply( 'block_domain', $this->entry( 'ai_spam', array( 'email' => 'someone@outlook.com' ) ) ) );
		$this->assertSame( 'not_blocked', $page->apply( 'block_domain', $this->entry( 'ai_spam', array( 'email' => 'no-at-sign' ) ) ) );
		$own = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$this->assertFalse( LogPage::can_block_domain( $own ), 'Never the site\'s own domain.' );
		$this->assertSame( array( 'spam-domain.example' ), Plugin::instance()->options()->list_of( 'blocked_domains' ) );

		// The block works on the next submission.
		$verdict = Plugin::instance()->pipeline()->run(
			new Submission(
				array(
					'area'  => 'form',
					'email' => 'other@spam-domain.example',
				)
			)
		);
		$this->assertSame( 'blocked_domain', $verdict->reason );
	}

	public function test_the_attack_alert() {
		$alert = new AttackAlert( Plugin::instance()->options() );
		for ( $i = 0; $i < 12; $i++ ) {
			$this->entry( 0 === $i % 2 ? 'honeypot' : 'rate_limit', array( 'integration' => 'cf7' ), array( 'country' => 'RU' ) );
		}
		$now = time();
		$this->assertFalse( $alert->maybe_schedule( $now ), 'Off by default.' );

		$this->settings(
			array(
				'attack_alert'           => true,
				'attack_alert_threshold' => 20,
				'report_email'           => 'owner@example.com',
			)
		);
		$this->assertFalse( $alert->maybe_schedule( $now ), '12 is under the limit.' );
		$this->assertFalse( wp_next_scheduled( AttackAlert::SEND_ACTION ) );

		$this->settings(
			array(
				'attack_alert'           => true,
				'attack_alert_threshold' => 10,
				'report_email'           => 'owner@example.com',
			)
		);
		$this->assertFalse( $alert->maybe_schedule( $now ), 'Looked at most every 5 minutes.' );
		delete_transient( AttackAlert::CHECKED_TRANSIENT );
		$this->assertTrue( $alert->maybe_schedule( $now ) );
		$this->assertNotFalse( wp_next_scheduled( AttackAlert::SEND_ACTION ), 'Sent by the scheduler, not in the visitor\'s request.' );
		$this->assertCount( 0, $this->mails );

		$this->assertTrue( $alert->send( $now ) );
		$this->assertCount( 1, $this->mails );
		$mail = $this->mails[0];
		$this->assertSame( 'owner@example.com', $mail['to'] );
		$this->assertStringContainsString( '12 submissions stopped in the last hour', $mail['subject'] );
		$this->assertStringContainsString( 'Bot trap: hidden field filled in', $mail['message'] );
		$this->assertStringContainsString( 'Contact Form 7', $mail['message'] );
		$this->assertStringContainsString( 'Russia', $mail['message'] );
		$this->assertStringContainsString( 'Cloudflare Turnstile (free)', $mail['message'], 'A tip for what is not on yet.' );
		$this->assertStringNotContainsString( 'visitor@spam-domain.example', $mail['message'], 'No visitor\'s email.' );
		$this->assertStringNotContainsString( '203.0.113.9', $mail['message'], 'No visitor\'s address.' );

		$this->assertFalse( $alert->send( $now + HOUR_IN_SECONDS ), 'At most one every 6 hours.' );
	}

	public function test_the_setup_guide() {
		$this->as_admin();
		$this->assertFalse( Setup::is_done() );
		set_current_screen( 'plugins' );
		ob_start();
		( new Setup( Plugin::instance()->options() ) )->notice();
		$this->assertStringContainsString( 'Set up Classifence', (string) ob_get_clean(), 'Pointed to from the Plugins screen.' );

		ob_start();
		( new Setup( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		foreach ( array( 'Which forms should Classifence protect?', 'Add a free Classifence key', 'Watch first, or protect from now?', 'Emails', 'Finish setup' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html, $needle );
		}
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			$this->assertStringNotContainsString( 'Contact Form 7', $html, 'Only form plugins that are active.' );
		}

		$this->answer = array( 200, '{"products":{"messages":{"tier":"free","used":1,"quota":100}}}' );
		$code         = ( new Setup( Plugin::instance()->options() ) )->save(
			array(
				'classifence'         => array(
					'protect_comments' => '1',
					'protect_register' => '1',
					'weekly_report'    => '1',
					'report_email'     => 'owner@example.com',
				),
				'classifence_monitor' => 'on',
				'classifence_api_key' => 'clf_live_fixture_setup_key_000000000000000000000000000000',
			)
		);
		$this->assertSame( 'setup_done', $code );
		$this->assertTrue( Setup::is_done() );
		$options = Plugin::instance()->options();
		$this->assertTrue( $options->monitor_mode() );
		$this->assertTrue( (bool) $options->get( 'protect_comments' ) );
		$this->assertFalse( (bool) $options->get( 'protect_login' ), 'An unticked form is off.' );
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			$this->assertTrue( (bool) $options->get( 'protect_cf7' ), 'Forms the guide did not show keep their setting.' );
		}
		$this->assertTrue( (bool) $options->get( 'weekly_report' ) );
		$this->assertFalse( (bool) $options->get( 'attack_alert' ) );
		$this->assertSame( 'owner@example.com', $options->get( 'report_email' ) );
		$this->assertSame( 'clf_live_fixture_setup_key_000000000000000000000000000000', $options->api_key() );

		$this->assertSame( 'setup_key_invalid', ( new Setup( $options ) )->save( array( 'classifence_api_key' => 'not a key' ) ) );

		ob_start();
		( new Setup( $options ) )->notice();
		$this->assertSame( '', (string) ob_get_clean(), 'No notice once done.' );
	}

	public function test_the_dashboard_shows_the_setup_card_until_done() {
		$this->as_admin();
		ob_start();
		( new DashboardPage( Plugin::instance()->options() ) )->render();
		$this->assertStringContainsString( 'cf-setup-card', (string) ob_get_clean() );
		update_option( Setup::OPTION, 'skipped' );
		ob_start();
		( new DashboardPage( Plugin::instance()->options() ) )->render();
		$this->assertStringNotContainsString( 'cf-setup-card', (string) ob_get_clean() );
	}

	public function test_a_test_submission_shows_each_check_and_leaves_no_trace() {
		$this->settings( array( 'blocked_domains' => 'spam-domain.example' ) );
		$tester = new Tester( Plugin::instance()->options() );
		$result = $tester->run(
			array(
				'area'  => 'form',
				'email' => 'x@spam-domain.example',
			),
			false
		);
		$this->assertSame( Verdict::BLOCK, $result['outcome'] );
		$this->assertSame( 'blocked_domain', $result['reason'] );
		$this->assertNotSame( '', $result['message'], 'What the visitor would see.' );
		$states = wp_list_pluck( $result['steps'], 'state', 'name' );
		$this->assertSame( 'pass', $states['Your allowlists'] );
		$this->assertSame( 'skip', $states['Rate limit'] );
		$this->assertSame( 'stop', $states['Your block lists and email rules'] );
		$this->assertSame( 'skip', $states['Links and blocked words'], 'Not reached.' );

		$this->settings(
			array(
				'blocked_domains' => 'spam-domain.example',
				'allowed_emails'  => 'x@spam-domain.example',
			)
		);
		$allowed = ( new Tester( Plugin::instance()->options() ) )->run( array( 'email' => 'x@spam-domain.example' ), false );
		$this->assertSame( 'allowed', $allowed['outcome'] );
		$this->assertSame( 'allowlist', $allowed['reason'] );

		$this->assertSame( 0, Log::count(), 'Nothing logged.' );
		$this->assertSame( array_fill_keys( array( Stats::ALLOWED, Stats::BLOCKED, Stats::SPAM, Stats::HELD, Stats::MONITORED ), 0 ), Stats::totals( Stats::today(), Stats::today() ), 'Nothing counted.' );
		$this->assertCount( 0, $this->requests, 'Classifence is not asked unless chosen.' );
	}

	public function test_a_test_submission_can_ask_classifence() {
		update_option( Options::KEY_OPTION, 'clf_live_fixture_key' );
		$this->settings(
			array(
				'routing_enabled'   => true,
				'routing_addresses' => array( 'default' => array( 'billing' => 'accounts@example.com' ) ),
				'subject_tags'      => true,
			)
		);
		$this->components = array(
			'disposable_email' => array(
				'verdict'    => 'clean',
				'disposable' => false,
			),
			'spam'             => array( 'is_spam' => 0 ),
			'ticket'           => array(
				'team'   => 'billing',
				'urgent' => true,
			),
			'language'         => array( 'code' => 'es' ),
		);
		$result           = ( new Tester( Plugin::instance()->options() ) )->run(
			array(
				'area'    => 'form',
				'email'   => 'cliente@example.com',
				'subject' => 'Factura',
				'message' => 'No puedo pagar la factura.',
			),
			true
		);
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'allowed', $result['outcome'] );
		$this->assertSame( 'Billing', $result['routing']['team'] );
		$this->assertSame( 'accounts@example.com', $result['routing']['to'] );
		$this->assertSame( '[Billing · Urgent · ES] Factura', $result['routing']['subject'] );
		$this->assertNull( Router::current(), 'Nothing is left for a real email to pick up.' );
		$this->assertSame( array(), Stats::top( 'team', Stats::today(), Stats::today() ), 'Nothing counted.' );

		$this->components = array(
			'disposable_email' => array(
				'verdict'    => 'disposable',
				'disposable' => true,
				'domain'     => 'mailinator.com',
			),
		);
		$refused          = ( new Tester( Plugin::instance()->options() ) )->run(
			array(
				'area'  => 'register',
				'email' => 'x@mailinator.com',
			),
			true
		);
		$this->assertSame( 'disposable_email', $refused['reason'] );

		ob_start();
		Tester::render_result( $refused );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Refused', $html );
		$this->assertStringContainsString( 'The visitor would see:', $html );
	}
}
