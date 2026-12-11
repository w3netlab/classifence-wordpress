<?php
/**
 * 0.16.0: stronger defaults, the Turnstile keys in one form, the General
 * tab's two sections, and the quota email.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\DashboardPage;
use Classifence\Admin\ProtectionTabs;
use Classifence\Admin\SettingsPage;
use Classifence\Admin\ToolsTab;
use Classifence\Admin\Upgrade;
use Classifence\Connection;
use Classifence\Options;
use Classifence\Plugin;
use Classifence\Protection\Turnstile;
use Classifence\Reports\QuotaEmail;

/**
 * What a new site starts with, and the settings screens and email behind it.
 */
class DefaultsTest extends TestCase {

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
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10 );
		unset( $_GET['tab'], $_POST['classifence_turnstile_secret'], $_POST['classifence_turnstile_secret_remove'], $_SERVER['HTTP_CF_CONNECTING_IP'] );
		remove_all_filters( 'classifence_settings_tabs' );
		delete_option( Options::KEY_OPTION );
		delete_option( Options::TURNSTILE_SECRET_OPTION );
		delete_option( Connection::OPTION );
		delete_option( QuotaEmail::SENT_OPTION );
		global $wp_settings_errors;
		$wp_settings_errors = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reset between tests.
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
	 * A settings tab's HTML.
	 *
	 * @param string $tab The tab.
	 * @return string
	 */
	private function settings_tab( $tab ) {
		( new ProtectionTabs( Plugin::instance()->options() ) )->register();
		( new ToolsTab( Plugin::instance()->options() ) )->register();
		$_GET['tab'] = $tab;
		ob_start();
		( new SettingsPage( Plugin::instance()->options() ) )->render();
		return (string) ob_get_clean();
	}

	/**
	 * A working key on a plan whose products have used this much.
	 *
	 * @param int $messages AI analyses used of 100.
	 * @param int $email    Email checks used of 500.
	 * @return void
	 */
	private function usage( $messages, $email ) {
		update_option( Options::KEY_OPTION, 'clf_live_fixture_defaults_key_00000000000000000000000000' );
		update_option(
			Connection::OPTION,
			array(
				'ok'         => true,
				'checked_at' => time(),
				'period_end' => gmdate( 'Y-m-01', strtotime( 'first day of next month' ) ),
				'products'   => array(
					'email'    => array(
						'tier'  => 'free',
						'quota' => 500,
						'used'  => $email,
					),
					'ip'       => array(
						'tier'  => 'free',
						'quota' => 500,
						'used'  => 3,
					),
					'messages' => array(
						'tier'  => 'free',
						'quota' => 100,
						'used'  => $messages,
					),
				),
			)
		);
	}

	public function test_a_new_site_starts_with_the_stronger_defaults() {
		$defaults = Options::defaults();
		$this->assertTrue( $defaults['cloud_check_dns'] );
		$this->assertTrue( $defaults['subject_tags'] );
		$this->assertTrue( $defaults['weekly_report'] );
		$this->assertTrue( $defaults['attack_alert'] );
		$this->assertSame( 100, $defaults['attack_alert_threshold'] );
		$this->assertTrue( $defaults['quota_email'] );
		$this->assertContains( 'login', $defaults['turnstile_areas'] );
		$this->assertTrue( $defaults['cloud_spam'] );
	}

	public function test_ai_spam_detection_always_covers_comments_and_contact_forms() {
		update_option( Options::OPTION, array_merge( Options::defaults(), array( 'cloud_spam_areas' => array( 'register' ) ) ) );
		Plugin::instance()->options()->flush();
		$this->assertSame( array( 'register', 'comment', 'form' ), Plugin::instance()->options()->strings( 'cloud_spam_areas' ), 'Even a setting saved before 0.16.0 includes them.' );

		$this->as_admin();
		$html = $this->settings_tab( 'cloud' );
		$this->assertSame( 2, substr_count( $html, 'classifence-area is-locked' ), 'Comments and contact forms are shown fixed.' );
		$this->assertStringContainsString( 'name="classifence_settings[cloud_spam_areas][]" value="register"', $html, 'Registration stays a choice.' );
		$this->assertStringNotContainsString( 'name="classifence_settings[cloud_spam_areas][]" value="comment"', $html );
	}

	public function test_the_turnstile_keys_are_one_form_and_the_secret_is_checked_with_cloudflare() {
		$this->as_admin();
		$html = $this->settings_tab( 'turnstile' );
		$form = substr( $html, (int) strpos( $html, 'action="options.php"' ) );
		$form = substr( $form, 0, (int) strpos( $form, '</form>' ) );
		$this->assertStringContainsString( '[turnstile_site_key]', $form );
		$this->assertStringContainsString( 'name="classifence_turnstile_secret"', $form, 'Both keys are in the one form.' );
		$this->assertStringContainsString( 'Login is included', $html );
		$this->assertStringNotContainsString( 'wp-config', $html, 'File edits are explained on classifence.com only.' );
		$this->assertFalse( Turnstile::switched_off() );

		$tabs = new ProtectionTabs( Plugin::instance()->options() );
		// A wrong secret: Cloudflare names it, and it is not saved.
		$this->answer                          = array( 200, '{"success":false,"error-codes":["invalid-input-secret"]}' );
		$_POST['classifence_turnstile_secret'] = '0x4AAAAAAAwrong-secret-fixture';
		$tabs->save_posted_secret( array( '_tab' => 'turnstile' ) );
		$this->assertSame( '', (string) get_option( Options::TURNSTILE_SECRET_OPTION, '' ) );
		$this->assertSame( 'secret_wrong', get_settings_errors( 'classifence' )[0]['code'] );
		$this->assertSame( Turnstile::VERIFY_URL, end( $this->requests )['url'] );

		// A known secret: the dummy token is refused, the secret is not.
		$this->answer = array( 200, '{"success":false,"error-codes":["invalid-input-response"]}' );
		$this->assertSame( 'valid', ( new Turnstile( Plugin::instance()->options() ) )->check_secret( '0x4AAAAAAAgood-secret-fixture' ) );
		$this->assertSame( 'secret_saved', $tabs->save_secret( '0x4AAAAAAAgood-secret-fixture' ) );
		$this->assertSame( '0x4AAAAAAAgood-secret-fixture', get_option( Options::TURNSTILE_SECRET_OPTION ) );

		// Cloudflare unreachable: saved, with a warning to test it.
		$this->answer = array( 500, 'not json' );
		$this->assertSame( 'secret_unchecked', $tabs->save_secret( '0x4AAAAAAAother-secret-fixture' ) );

		// Another tab's form never touches the secret.
		$_POST['classifence_turnstile_secret_remove'] = '1';
		$tabs->save_posted_secret( array( '_tab' => 'general' ) );
		$this->assertSame( '0x4AAAAAAAother-secret-fixture', get_option( Options::TURNSTILE_SECRET_OPTION ) );
		$this->assertSame( 'secret_removed', $tabs->remove_secret() );
		$this->assertFalse( get_option( Options::TURNSTILE_SECRET_OPTION ) );
	}

	public function test_the_general_tab_explains_visitor_addresses_and_critical_emails() {
		$this->as_admin();
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.9';
		$html                             = $this->settings_tab( 'general' );
		$this->assertStringContainsString( 'How visitors reach your site', $html );
		$this->assertStringContainsString( 'Detected: your own request came through Cloudflare.', $html );
		$this->assertStringContainsString( 'Critical notification emails', $html );
		$this->assertStringContainsString( 'name="classifence_settings[quota_email]" value="1" checked', $html );
		$this->assertStringContainsString( 'name="classifence_settings[report_email]" value="' . get_option( 'admin_email' ) . '"', $html, 'Filled with the admin email.' );
		$this->assertStringContainsString( 'name="classifence_settings[attack_alert_threshold]" value="100"', $html );
		$this->assertStringNotContainsString( '>Visitor addresses<', $html );
	}

	public function test_the_quota_email_goes_once_a_month_per_product() {
		$email = new QuotaEmail( Plugin::instance()->options() );
		$now   = time();
		$this->usage( 50, 20 );
		$this->assertSame( array(), $email->maybe_send( $now ), 'Nothing used up.' );

		$this->usage( 100, 20 );
		$this->assertSame( array( 'messages' ), $email->maybe_send( $now ) );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'AI analyses are used up', $this->mails[0]['subject'] );
		$this->assertStringContainsString( Upgrade::BILLING_URL, $this->mails[0]['message'] );
		$this->assertStringContainsString( '100 of 100 used', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'site\'s own checks keep working', $this->mails[0]['message'] );
		$this->assertSame( get_option( 'admin_email' ), $this->mails[0]['to'] );

		$this->assertSame( array(), $email->maybe_send( $now ), 'Once a month.' );
		$this->usage( 100, 500 );
		$this->assertSame( array( 'email' ), $email->maybe_send( $now ), 'Another product has its own email.' );
		$this->assertSame( array(), $email->due( Connection::status(), $now ) );
		$this->assertSame( array( 'messages', 'email' ), $email->due( Connection::status(), strtotime( '+1 month', $now ) ), 'Next month counts again.' );

		delete_option( QuotaEmail::SENT_OPTION );
		update_option( Options::OPTION, array_merge( Options::defaults(), array( 'quota_email' => false ) ) );
		Plugin::instance()->options()->flush();
		$this->assertSame( array(), $email->maybe_send( $now ), 'Switched off.' );
	}

	public function test_a_used_up_quota_from_the_api_schedules_the_check() {
		wp_clear_scheduled_hook( QuotaEmail::CHECK_ACTION );
		Connection::record_issue( 'rate_limited', 'Slow down.' );
		$this->assertFalse( wp_next_scheduled( QuotaEmail::CHECK_ACTION ) );
		Connection::record_issue( 'quota_exceeded', 'Messages quota used.' );
		$this->assertNotFalse( wp_next_scheduled( QuotaEmail::CHECK_ACTION ) );
		wp_clear_scheduled_hook( QuotaEmail::CHECK_ACTION );
	}

	public function test_the_plan_card_without_a_key_links_to_a_free_key() {
		$this->as_admin();
		$_GET['range'] = '7';
		ob_start();
		( new DashboardPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		unset( $_GET['range'] );
		$this->assertStringContainsString( 'Get a free key', $html );
		$this->assertStringContainsString( SettingsPage::SIGNUP_URL, $html );
		$this->assertStringContainsString( 'Add your key', $html );
	}
}
