<?php
/**
 * The setup guide (0.17.0): steps saved one by one, the key first but
 * optional, the notice, the card and the dialog.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\DashboardPage;
use Classifence\Admin\Menu;
use Classifence\Admin\SettingsPage;
use Classifence\Admin\Setup;
use Classifence\Options;
use Classifence\Plugin;

/**
 * Each step, where the guide shows, and what it leaves set.
 */
class SetupTest extends TestCase {

	/**
	 * The guide.
	 *
	 * @var Setup
	 */
	private $setup;

	public function set_up() {
		parent::set_up();
		update_option( Options::OPTION, Options::defaults() );
		Plugin::instance()->options()->flush();
		delete_option( Setup::OPTION );
		delete_option( Setup::PROGRESS_OPTION );
		$this->setup = new Setup( Plugin::instance()->options() );
		$this->as_admin();
	}

	public function tear_down() {
		delete_option( Options::KEY_OPTION );
		delete_option( Options::TURNSTILE_SECRET_OPTION );
		delete_option( \Classifence\Connection::OPTION );
		delete_option( Setup::OPTION );
		delete_option( Setup::PROGRESS_OPTION );
		delete_metadata( 'user', 0, Setup::DISMISSED_META, '', true );
		unset( $_GET['setup'], $_GET['step'], $_SERVER['HTTP_CF_CONNECTING_IP'] );
		parent::tear_down();
	}

	public function test_only_the_fields_the_steps_use_are_read_from_the_request() {
		$saved = $_POST;
		$_POST = array(
			'classifence_api_key' => ' clf_live_fixture_setup_key_000000000000000000000000000000 ',
			'classifence_consent' => '1',
			'classifence'         => array(
				'attack_alert' => '1',
				'report_email' => 'owner@example.com<script>',
			),
			'turnstile_secret'    => '0x4AAAAAAAsecret-fixture_x',
			'token'               => array( 'not', 'text' ),
			'anything_else'       => 'ignored',
		);
		$read  = new \ReflectionMethod( Setup::class, 'posted_fields' );
		$read->setAccessible( true );
		$fields = $read->invoke( null );
		$_POST  = $saved;
		$this->assertSame(
			array(
				'classifence_api_key' => 'clf_live_fixture_setup_key_000000000000000000000000000000',
				'classifence_consent' => '1',
				'turnstile_secret'    => '0x4AAAAAAAsecret-fixture_x',
				'token'               => '',
				'classifence'         => array(
					'attack_alert' => '1',
					'report_email' => 'owner@example.com',
				),
			),
			$fields
		);
	}

	/**
	 * Get past the key step with a working fixture key.
	 *
	 * @return void
	 */
	private function pass_the_key() {
		$this->answer = array( 200, $this->plan_json() );
		$result       = $this->setup->save_step( 'key', 'save', array( 'classifence_api_key' => 'clf_live_fixture_setup_key_000000000000000000000000000000' ) );
		$this->assertTrue( $result['ok'], $result['message'] );
	}

	public function test_the_guide_can_be_finished_without_a_key() {
		foreach ( array_keys( Setup::steps() ) as $step ) {
			$this->assertSame( $step, Setup::next_step() );
			$result = Setup::skippable( $step ) ? $this->setup->save_step( $step, 'skip', array() ) : $this->keep( $step );
			$this->assertTrue( $result['ok'], $step );
		}
		$this->assertTrue( Setup::is_done() );
		$this->assertSame( '', Plugin::instance()->options()->api_key() );
		$this->assertSame( array(), $this->requests, 'Nothing is sent anywhere.' );
		$this->assertTrue( (bool) Plugin::instance()->options()->get( 'protect_login' ), 'The site stays protected.' );
	}

	public function test_the_steps_start_with_the_key() {
		$this->assertSame( array( 'key', 'forms', 'protect', 'visitors', 'turnstile', 'emails' ), array_keys( Setup::steps() ) );
		$this->assertSame( 'Protect from now, or watch first?', Setup::steps()['protect'] );
		$this->assertSame( 'Critical notification emails', Setup::steps()['emails'] );
		$this->assertSame( 'key', Setup::next_step() );

		$later = $this->setup->save_step( 'protect', 'save', array( 'classifence_monitor' => 'protect' ) );
		$this->assertTrue( $later['ok'], 'No step waits for the key.' );
		delete_option( Setup::PROGRESS_OPTION );

		$empty = $this->setup->save_step( 'key', 'save', array() );
		$this->assertFalse( $empty['ok'] );
		$this->assertStringContainsString( 'continue without a key', $empty['message'] );

		$bad = $this->setup->save_step( 'key', 'save', array( 'classifence_api_key' => 'not a key' ) );
		$this->assertFalse( $bad['ok'] );

		$this->answer = array( 401, '{"error":{"code":"unauthorized","message":"Invalid API key."}}' );
		$refused      = $this->setup->save_step( 'key', 'save', array( 'classifence_api_key' => 'clf_live_fixture_refused_key_00000000000000000000000000' ) );
		$this->assertFalse( $refused['ok'], 'A key the API refuses does not pass.' );
		$this->assertStringContainsString( 'The key was refused', $refused['message'] );

		$this->pass_the_key();
		$this->assertSame( 'forms', Setup::next_step() );
		$this->assertSame( array( 'key' ), Setup::completed() );
	}

	public function test_each_step_saves_and_the_last_finishes() {
		$this->pass_the_key();

		$forms = $this->setup->save_step( 'forms', 'save', array( 'classifence' => array( 'protect_comments' => '1' ) ) );
		$this->assertTrue( $forms['ok'] );
		$this->assertSame( 'protect', $forms['next'] );
		$options = Plugin::instance()->options();
		$this->assertTrue( (bool) $options->get( 'protect_comments' ) );
		$this->assertFalse( (bool) $options->get( 'protect_login' ), 'An unticked form is off.' );

		$this->setup->save_step( 'protect', 'save', array( 'classifence_monitor' => 'watch' ) );
		$this->assertTrue( $options->monitor_mode() );
		$this->setup->save_step( 'protect', 'save', array( 'classifence_monitor' => 'protect' ) );
		$this->assertFalse( $options->monitor_mode(), 'Protect from now on.' );

		$this->setup->save_step( 'visitors', 'save', array( 'classifence_proxy' => 'cloudflare' ) );
		$this->assertSame( 'cloudflare', $options->get( 'proxy_mode' ) );
		$this->setup->save_step( 'visitors', 'save', array( 'classifence_proxy' => 'nonsense' ) );
		$this->assertSame( 'cloudflare', $options->get( 'proxy_mode' ), 'An unknown choice changes nothing.' );

		$skipped = $this->setup->save_step( 'turnstile', 'skip', array() );
		$this->assertTrue( $skipped['ok'] );
		$this->assertSame( 'emails', $skipped['next'] );
		$this->assertFalse( Setup::is_done() );

		$done = $this->setup->save_step(
			'emails',
			'save',
			array(
				'classifence' => array(
					'attack_alert'           => '1',
					'quota_email'            => '1',
					'attack_alert_threshold' => '250',
					'report_email'           => 'owner@example.com',
				),
			)
		);
		$this->assertTrue( $done['ok'] );
		$this->assertTrue( $done['done'] );
		$this->assertSame( 'finish', $done['next'] );
		$this->assertTrue( Setup::is_done() );
		$this->assertFalse( (bool) $options->get( 'weekly_report' ), 'Unticked: off.' );
		$this->assertSame( 250, $options->get( 'attack_alert_threshold' ) );
		$this->assertSame( 'owner@example.com', $options->get( 'report_email' ) );
	}

	public function test_turnstile_turns_on_only_after_a_check_passes() {
		$this->pass_the_key();
		$options = Plugin::instance()->options();

		$this->answer = array( 200, '{"success":false,"error-codes":["invalid-input-secret"]}' );
		$wrong        = $this->setup->save_step(
			'turnstile',
			'save',
			array(
				'turnstile_site_key' => '0x4AAAAAAAsite-fixture',
				'turnstile_secret'   => '0x4AAAAAAAwrong-secret',
			)
		);
		$this->assertFalse( $wrong['ok'] );
		$this->assertStringContainsString( 'Cloudflare does not know that secret key', $wrong['message'] );

		$this->answer = array( 200, '{"success":false,"error-codes":["invalid-input-response"]}' );
		$saved        = $this->setup->save_step(
			'turnstile',
			'save',
			array(
				'turnstile_site_key' => '0x4AAAAAAAsite-fixture',
				'turnstile_secret'   => '0x4AAAAAAAgood-secret',
			)
		);
		$this->assertTrue( $saved['ok'] );
		$this->assertSame( '0x4AAAAAAAsite-fixture', $saved['sitekey'], 'The dialog renders a check with it.' );
		$this->assertSame( array(), $options->strings( 'turnstile_areas' ), 'With a wrong site key every form would refuse its visitors.' );
		$this->assertStringNotContainsString( 'classifence-turnstile', classifence_form_fields( 'fixture' ) );
		$this->assertSame( '', Setup::status( 'turnstile' ) );
		$this->assertNotContains( 'turnstile', Setup::completed() );

		$this->answer = array( 200, '{"success":false,"error-codes":["invalid-input-response"]}' );
		$this->assertFalse( $this->setup->save_step( 'turnstile', 'verify', array( 'token' => 'token-fixture' ) )['ok'] );
		$this->assertSame( array(), $options->strings( 'turnstile_areas' ) );

		$this->answer = array( 200, '{"success":true}' );
		$passed       = $this->setup->save_step( 'turnstile', 'verify', array( 'token' => 'token-fixture' ) );
		$this->assertTrue( $passed['ok'] );
		$this->assertContains( 'login', $options->strings( 'turnstile_areas' ), 'Login is on once the check passed.' );
		$this->assertContains( 'comment', $options->strings( 'turnstile_areas' ) );
		$this->assertContains( 'turnstile', Setup::completed() );

		// Opened again: the same keys, or Skip, leave what works alone; a new key waits again.
		$before = $options->strings( 'turnstile_areas' );
		$this->setup->save_step( 'turnstile', 'save', array( 'turnstile_site_key' => '0x4AAAAAAAsite-fixture' ) );
		$this->assertSame( $before, $options->strings( 'turnstile_areas' ) );
		$this->setup->save_step( 'turnstile', 'skip', array() );
		$this->assertSame( $before, $options->strings( 'turnstile_areas' ) );
		$this->setup->save_step( 'turnstile', 'save', array( 'turnstile_site_key' => '0x4AAAAAAAother-fixture' ) );
		$this->assertSame( array(), $options->strings( 'turnstile_areas' ) );
		$this->setup->save_step( 'turnstile', 'skip', array() );
		$this->assertSame( array(), $options->strings( 'turnstile_areas' ), 'Skipping never turns untested keys on.' );

		$this->answer = array( 200, '{"success":false,"error-codes":["internal-error"]}' );
		$down         = $this->setup->save_step( 'turnstile', 'verify', array( 'token' => 'token-fixture' ) );
		$this->assertTrue( $down['ok'] );
		$this->assertContains( 'comment', $options->strings( 'turnstile_areas' ) );
		$this->assertNotContains( 'login', $options->strings( 'turnstile_areas' ), 'Not without a passed check.' );
	}

	public function test_the_notice_shows_elsewhere_until_dismissed_or_done() {
		set_current_screen( 'plugins' );
		$this->assertTrue( Setup::notice_due() );
		ob_start();
		$this->setup->notice();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="classifence-setup-notice"', $html );
		$this->assertStringContainsString( 'is-dismissible', $html );
		$this->assertStringContainsString( Setup::OPEN_ARG . '=open', $html, 'Its button opens the guide.' );

		update_user_meta( get_current_user_id(), Setup::DISMISSED_META, time() );
		$this->assertFalse( Setup::notice_due(), 'Dismissed for good by this administrator.' );
		delete_user_meta( get_current_user_id(), Setup::DISMISSED_META );

		( new Menu( Plugin::instance()->options() ) )->add_menu();
		set_current_screen( Menu::hook( DashboardPage::SLUG ) );
		$this->assertFalse( Setup::notice_due(), 'Classifence\'s own screens have the card instead.' );

		set_current_screen( 'plugins' );
		update_option( Setup::OPTION, 'done' );
		$this->assertFalse( Setup::notice_due(), 'Gone once setup is done.' );
		delete_option( Setup::OPTION );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( Setup::notice_due(), 'Administrators only.' );
	}

	public function test_classifence_screens_show_the_card_and_the_dialog_until_done() {
		( new Menu( Plugin::instance()->options() ) )->add_menu();
		set_current_screen( Menu::hook( DashboardPage::SLUG ) );
		ob_start();
		( new SettingsPage( Plugin::instance()->options() ) )->render();
		$settings = (string) ob_get_clean();
		$this->assertStringContainsString( 'cf-setup-card', $settings, 'On every Classifence screen.' );
		$this->assertStringContainsString( 'data-cf-setup-open', $settings );
		$card = substr( $settings, (int) strpos( $settings, 'cf-setup-card' ), (int) strpos( $settings, '</section>', (int) strpos( $settings, 'cf-setup-card' ) ) - (int) strpos( $settings, 'cf-setup-card' ) );
		$this->assertStringNotContainsString( 'dismiss', $card, 'The card cannot be dismissed: it goes once every step is done.' );
		$this->assertStringNotContainsString( 'value="skip"', $card );
		$this->assertStringContainsString( 'class="cf-stepper"', $card, 'The guide\'s progress bar.' );
		$this->assertStringContainsString( '<span class="cf-st-now">Next</span>', $card );

		ob_start();
		$this->setup->dialog();
		$dialog = (string) ob_get_clean();
		$this->assertStringContainsString( '<dialog id="cf-setup-dialog"', $dialog );
		foreach ( array( 'Add your free Classifence key', 'Without a key', 'With a free key', 'Protect from now on (recommended)', 'How visitors reach your site', 'Highly recommended', 'Critical notification emails', 'Classifence is set up' ) as $needle ) {
			$this->assertStringContainsString( $needle, $dialog, $needle );
		}
		$this->assertStringContainsString( 'value="' . get_option( 'admin_email' ) . '"', $dialog, 'The admin email is filled in.' );
		$this->assertStringContainsString( 'data-cf-confirm', $dialog, 'Skipping Turnstile asks first.' );
		$this->assertSame( 2, substr_count( $dialog, 'name="op" value="skip"' ), 'The key and Turnstile can be skipped.' );
		$this->assertStringContainsString( '>Continue without a key</button>', $dialog );

		update_option( Setup::OPTION, 'done' );
		ob_start();
		$this->setup->dialog();
		$this->assertSame( '', (string) ob_get_clean() );
		ob_start();
		( new DashboardPage( Plugin::instance()->options() ) )->render();
		$this->assertStringNotContainsString( 'cf-setup-card', (string) ob_get_clean() );
	}

	public function test_done_and_skipped_steps_are_told_apart() {
		$skipped = $this->setup->save_step( 'key', 'skip', array() );
		$this->assertSame( Setup::SKIPPED, $skipped['status'] );
		$saved = $this->setup->save_step( 'forms', 'save', array( 'classifence' => array( 'protect_comments' => '1' ) ) );
		$this->assertSame( Setup::DONE, $saved['status'] );
		$this->assertSame(
			array(
				'key'   => Setup::SKIPPED,
				'forms' => Setup::DONE,
			),
			Setup::progress()
		);
		$this->assertSame( array( 'key', 'forms' ), Setup::completed() );
		$this->assertSame( 'protect', Setup::next_step() );

		$this->setup->save_step( 'turnstile', 'save', array() );
		$this->setup->save_step( 'key', 'skip', array() );
		$this->assertSame( Setup::SKIPPED, Setup::status( 'key' ) );

		$this->assertSame( '', Setup::status( 'emails' ), 'Not reached yet.' );
	}

	public function test_progress_saved_before_1_0_3_reads_as_done() {
		update_option( Setup::PROGRESS_OPTION, array( 'forms', 'key', 'unknown' ) );
		$this->assertSame(
			array(
				'key'   => Setup::DONE,
				'forms' => Setup::DONE,
			),
			Setup::progress()
		);
	}

	public function test_a_skipped_key_or_turnstile_turns_green_once_set_up_elsewhere() {
		$this->setup->save_step( 'key', 'skip', array() );
		$this->setup->save_step( 'turnstile', 'skip', array() );
		$this->assertSame( Setup::SKIPPED, Setup::status( 'key' ) );

		update_option( Options::KEY_OPTION, 'clf_live_fixture_setup_key_000000000000000000000000000000' );
		$this->assertSame( Setup::DONE, Setup::status( 'key' ), 'A key with consent.' );
		\Classifence\Consent::withdraw();
		$this->assertSame( Setup::SKIPPED, Setup::status( 'key' ), 'A key without consent does not count.' );

		$values                       = Options::defaults();
		$values['turnstile_site_key'] = '0x4AAAAAAAsite-fixture';
		update_option( Options::OPTION, $values );
		update_option( Options::TURNSTILE_SECRET_OPTION, '0x4AAAAAAAsecret-fixture_x' );
		Plugin::instance()->options()->flush();
		$this->assertSame( Setup::DONE, Setup::status( 'turnstile' ) );
	}

	public function test_the_dialog_has_the_progress_bar_and_the_summary() {
		$this->setup->save_step( 'key', 'skip', array() );
		$this->setup->save_step( 'forms', 'save', array( 'classifence' => array( 'protect_comments' => '1' ) ) );
		$this->on_our_screen();
		ob_start();
		$this->setup->dialog();
		$dialog = (string) ob_get_clean();

		$this->assertStringContainsString( 'About 2 minutes', $dialog );
		$this->assertSame( 6, substr_count( $dialog, 'class="cf-stepper-item' ) );
		foreach ( array( 'Key', 'Forms', 'Protection', 'Your host', 'Turnstile', 'Alerts' ) as $label ) {
			$this->assertStringContainsString( '<span class="cf-stepper-label" aria-hidden="true">' . $label . '</span>', $dialog, $label );
		}
		$this->assertMatchesRegularExpression( '/class="cf-stepper-item is-skipped" data-step="key"/', $dialog );
		$this->assertMatchesRegularExpression( '/class="cf-stepper-item is-done" data-step="forms"/', $dialog );
		$this->assertMatchesRegularExpression( '/class="cf-stepper-item is-current" data-step="protect"><a[^>]*aria-current="step"/', $dialog );
		$this->assertStringContainsString( '--cf-progress: 0.4000', $dialog, 'The line runs to the current step, the third of six.' );
		$this->assertSame( 6, substr_count( $dialog, 'class="cf-summary-item' ) );
		$this->assertStringContainsString( 'Finish this step', $dialog );
		$this->assertStringContainsString( 'Key: skipped', $dialog, 'Screen readers hear each state.' );
	}

	public function test_the_card_stays_until_every_skipped_step_is_done() {
		// A site that skipped these before only the key and Turnstile could be.
		update_option(
			Setup::PROGRESS_OPTION,
			array(
				'key'       => Setup::SKIPPED,
				'forms'     => Setup::DONE,
				'protect'   => Setup::SKIPPED,
				'visitors'  => Setup::SKIPPED,
				'turnstile' => Setup::SKIPPED,
				'emails'    => Setup::DONE,
			)
		);
		update_option( Setup::OPTION, 'done' );
		$this->assertTrue( Setup::is_done(), 'The guide is finished.' );
		$this->assertSame( array( 'key', 'protect', 'visitors', 'turnstile' ), Setup::skipped() );
		$this->assertFalse( Setup::is_complete() );
		$this->assertSame( 'key', Setup::next_step(), 'The guide opens at the first skipped step.' );

		$this->on_our_screen();
		ob_start();
		( new SettingsPage( Plugin::instance()->options() ) )->render();
		$settings = (string) ob_get_clean();
		$this->assertStringContainsString( 'cf-setup-card is-remaining', $settings, 'On every Classifence screen.' );
		$this->assertStringContainsString( '4 setup steps skipped', $settings );
		$this->assertStringContainsString( '>Finish 4 steps</a>', $settings );
		$this->assertStringContainsString( 'Your free key turns on AI spam detection', $settings );
		$this->assertStringContainsString( 'Turnstile stops bots', $settings );
		$this->assertStringContainsString( '--cf-progress: 1.0000', $settings, 'Every step reached: the line runs to the end.' );
		ob_start();
		$this->setup->dialog();
		$this->assertStringContainsString( 'data-next="key"', (string) ob_get_clean(), 'The guide is there to finish them.' );

		ob_start();
		$this->setup->notice();
		$this->assertSame( '', (string) ob_get_clean(), 'Never a notice outside Classifence once the guide is finished.' );

		$this->setup->save_step( 'protect', 'save', array( 'classifence_monitor' => 'protect' ) );
		$this->setup->save_step( 'visitors', 'save', array( 'classifence_proxy' => 'direct' ) );
		$this->assertSame( array( 'key', 'turnstile' ), Setup::skipped() );
		$this->assertSame( 'key', Setup::next_step() );

		// The key and Turnstile set up in Settings instead.
		update_option( Options::KEY_OPTION, 'clf_live_fixture_setup_key_000000000000000000000000000000' );
		$values                       = Options::defaults();
		$values['turnstile_site_key'] = '0x4AAAAAAAsite-fixture';
		update_option( Options::OPTION, $values );
		update_option( Options::TURNSTILE_SECRET_OPTION, '0x4AAAAAAAsecret-fixture_x' );
		Plugin::instance()->options()->flush();
		$this->assertTrue( Setup::is_complete() );
		ob_start();
		( new SettingsPage( Plugin::instance()->options() ) )->render();
		$this->assertStringNotContainsString( 'cf-setup-card', (string) ob_get_clean(), 'Every step done: the card goes.' );
		ob_start();
		$this->setup->dialog();
		$this->assertSame( '', (string) ob_get_clean() );
	}

	public function test_the_tick_reaches_the_key_step_through_the_request() {
		\Classifence\Consent::withdraw();
		$saved = $_POST;
		$_POST = array(
			'classifence_api_key' => 'clf_live_fixture_setup_key_000000000000000000000000000000',
			'classifence_consent' => '1',
		);
		$read  = new \ReflectionMethod( Setup::class, 'posted_fields' );
		$read->setAccessible( true );
		$fields = $read->invoke( null );
		$_POST  = $saved;

		$this->answer = array( 200, $this->plan_json() );
		$result       = $this->setup->save_step( 'key', 'save', $fields );
		$this->assertTrue( $result['ok'], 'The guide reads the box as the browser sends it: ' . $result['message'] );
		$this->assertTrue( \Classifence\Consent::given() );
	}

	public function test_after_the_guide_each_step_leads_to_the_next_skipped_one() {
		foreach ( array_keys( Setup::steps() ) as $step ) {
			$this->setup->save_step( $step, in_array( $step, array( 'key', 'turnstile' ), true ) ? 'skip' : 'save', array() );
		}
		$this->assertSame( array( 'key', 'turnstile' ), Setup::skipped() );

		$again = $this->setup->save_step( 'key', 'skip', array() );
		$this->assertFalse( $again['done'], 'Not the summary while Turnstile is still skipped.' );
		$this->assertSame( 'turnstile', $again['next'] );

		$from_done = $this->setup->save_step( 'visitors', 'save', array( 'classifence_proxy' => 'direct' ) );
		$this->assertSame( 'turnstile', $from_done['next'], 'A done step opened again leads on to the next skipped one too.' );

		$last = $this->setup->save_step( 'turnstile', 'skip', array() );
		$this->assertTrue( $last['done'], 'No skipped step after it: the summary, not back to the key.' );
		$this->assertSame( 'finish', $last['next'] );
	}

	/**
	 * Save a step that cannot be skipped with its preselected choices, as
	 * the browser sends them.
	 *
	 * @param string $step The step.
	 * @return array<string, mixed> The result.
	 */
	private function keep( $step ) {
		$posts = array(
			'forms'    => array( 'classifence' => array_fill_keys( array_keys( Setup::forms() ), '1' ) ),
			'protect'  => array( 'classifence_monitor' => 'protect' ),
			'visitors' => array( 'classifence_proxy' => 'direct' ),
			'emails'   => array(
				'classifence' => array(
					'attack_alert'           => '1',
					'quota_email'            => '1',
					'weekly_report'          => '1',
					'attack_alert_threshold' => '100',
					'report_email'           => 'owner@example.com',
				),
			),
		);
		return $this->setup->save_step( $step, 'save', $posts[ $step ] );
	}

	public function test_only_the_key_and_turnstile_can_be_skipped() {
		$this->assertSame( array( 'key', 'turnstile' ), array_values( array_filter( array_keys( Setup::steps() ), array( Setup::class, 'skippable' ) ) ) );
		foreach ( array( 'forms', 'protect', 'visitors', 'emails' ) as $step ) {
			$refused = $this->setup->save_step( $step, 'skip', array() );
			$this->assertFalse( $refused['ok'], $step . ' cannot be skipped, even by a hand-made request.' );
			$this->assertSame( '', Setup::status( $step ) );
		}
		$this->on_our_screen();
		ob_start();
		$this->setup->dialog();
		$dialog = (string) ob_get_clean();
		$this->assertSame( 2, substr_count( $dialog, 'name="op" value="skip"' ), 'Skip shows on the key and Turnstile only.' );
		foreach ( array( 'forms', 'protect', 'visitors', 'emails' ) as $step ) {
			$form = substr( $dialog, (int) strpos( $dialog, 'data-step="' . $step . '" method="post"' ) );
			$form = substr( $form, 0, (int) strpos( $form, '</form>' ) );
			$this->assertStringNotContainsString( 'value="skip"', $form, $step );
		}
	}

	public function test_without_javascript_the_guide_is_one_step_a_page() {
		$_GET['setup'] = '1';
		$_GET['step']  = 'emails';
		ob_start();
		( new DashboardPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Critical notification emails</h2>', $html, 'Any step, with or without a key.' );

		unset( $_GET['step'] );
		ob_start();
		( new DashboardPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Add your free Classifence key (optional)</h2>', $html );
		$this->assertStringContainsString( '>Continue without a key</button>', $html );
		$this->assertStringContainsString( 'class="cf-stepper"', $html, 'The progress bar, its dots as links.' );
		$this->assertStringContainsString( 'step=emails', $html );
	}
}
