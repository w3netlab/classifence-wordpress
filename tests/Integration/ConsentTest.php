<?php
/**
 * The site owner's consent to use the Classifence service.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\SettingsPage;
use Classifence\Admin\Setup;
use Classifence\Consent;
use Classifence\Country\Updater;
use Classifence\Options;
use Classifence\Plugin;

/**
 * Nothing is sent before the box is ticked; saving needs it; removing the
 * key or withdrawing ends it; activation contacts no one.
 */
class ConsentTest extends TestCase {

	const KEY = 'clf_live_fixtureConsentFixtureConsentFixtureConsentF_abc123';

	public function set_up() {
		parent::set_up();
		Consent::withdraw();
		wp_clear_scheduled_hook( Updater::UPDATE_ACTION );
		$this->as_admin();
	}

	public function tear_down() {
		delete_option( Options::KEY_OPTION );
		wp_clear_scheduled_hook( Updater::UPDATE_ACTION );
		unset( $_GET['tab'] );
		parent::tear_down();
	}

	/**
	 * The settings page.
	 *
	 * @return SettingsPage
	 */
	private function page() {
		return new SettingsPage( Plugin::instance()->options() );
	}

	/**
	 * The Connection tab's HTML.
	 *
	 * @return string
	 */
	private function connection_tab() {
		$_GET['tab'] = 'connection';
		ob_start();
		$this->page()->render();
		return (string) ob_get_clean();
	}

	public function test_a_key_without_consent_sends_nothing() {
		update_option( Options::KEY_OPTION, self::KEY );
		$options = Plugin::instance()->options();
		$this->assertSame( '', $options->api_key() );
		$this->assertTrue( $options->key_waits_for_consent() );

		Plugin::instance()->client()->plan();
		Plugin::instance()->daily();
		$this->assertSame( array(), $this->requests, 'No request of any kind before the owner agrees.' );
		$this->assertFalse( wp_next_scheduled( Updater::UPDATE_ACTION ), 'No country database either.' );
	}

	public function test_a_result_from_before_consent_is_not_shown_as_connected() {
		update_option( Options::KEY_OPTION, self::KEY );
		update_option(
			\Classifence\Connection::OPTION,
			array(
				'ok'   => true,
				'plan' => array(),
			)
		);
		$this->assertSame( array(), \Classifence\Connection::status() );
		$html = $this->connection_tab();
		$this->assertStringContainsString( 'cf-badge cf-badge-warn', $html, 'The header says it waits, not that it is connected.' );
		$this->assertStringNotContainsString( 'plan · connected', $html );
		delete_option( \Classifence\Connection::OPTION );
	}

	public function test_saving_a_key_needs_the_tick() {
		$this->answer = array( 200, $this->plan_json() );
		$this->assertSame( 'consent_needed', $this->page()->save_key( self::KEY, false ) );
		$this->assertFalse( get_option( Options::KEY_OPTION ), 'The key is not even stored.' );
		$this->assertSame( array(), $this->requests );

		$this->assertSame( 'key_invalid', $this->page()->save_key( 'not a key', true ), 'A bad key is refused first.' );
		$this->assertFalse( Consent::given() );

		$this->assertSame( 'key_saved', $this->page()->save_key( self::KEY, true ) );
		$this->assertTrue( Consent::given() );
		$this->assertSame( get_current_user_id(), (int) get_option( Consent::OPTION )['user'] );
		$this->assertStringContainsString( '/v1/plan', $this->requests[0]['url'] );
		$this->assertIsInt( wp_next_scheduled( Updater::UPDATE_ACTION ), 'The country database comes once agreed.' );

		$this->assertSame( 'key_saved', $this->page()->save_key( self::KEY, false ), 'Once given, replacing the key needs no new tick.' );
	}

	public function test_agreeing_to_a_key_already_set() {
		update_option( Options::KEY_OPTION, self::KEY );
		$this->answer = array( 200, $this->plan_json() );
		$this->assertSame( 'consent_needed', $this->page()->agree( false ) );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( 'agreed', $this->page()->agree( true ) );
		$this->assertTrue( Consent::given() );
		$this->assertSame( self::KEY, Plugin::instance()->options()->api_key() );
		$this->assertNotEmpty( $this->requests );

		delete_option( Options::KEY_OPTION );
		Consent::withdraw();
		$this->assertSame( 'key_invalid', $this->page()->agree( true ), 'Nothing to agree to without a key.' );
		$this->assertFalse( Consent::given() );
	}

	public function test_withdrawing_keeps_the_key_and_stops_everything() {
		$this->answer = array( 200, $this->plan_json() );
		$this->page()->save_key( self::KEY, true );
		$this->assertSame( 'consent_withdrawn', $this->page()->withdraw() );
		$this->assertFalse( Consent::given() );
		$this->assertSame( self::KEY, get_option( Options::KEY_OPTION ) );
		$this->assertSame( '', Plugin::instance()->options()->api_key() );
		$this->assertFalse( wp_next_scheduled( Updater::UPDATE_ACTION ) );
	}

	public function test_removing_the_key_ends_the_consent() {
		$this->answer = array( 200, $this->plan_json() );
		$this->page()->save_key( self::KEY, true );
		$this->assertSame( 'key_removed', $this->page()->remove_key() );
		$this->assertFalse( Consent::given() );
		$this->assertFalse( wp_next_scheduled( Updater::UPDATE_ACTION ) );
	}

	public function test_the_connection_tab_asks_shows_and_withdraws() {
		$html = $this->connection_tab();
		$this->assertStringContainsString( 'name="classifence_consent"', $html, 'The box is beside a new key.' );
		$this->assertStringContainsString( 'https://classifence.com/privacy', $html );

		update_option( Options::KEY_OPTION, self::KEY );
		$html = $this->connection_tab();
		$this->assertStringContainsString( 'Waiting for your agreement', $html );
		$this->assertStringContainsString( 'value="classifence_agree"', $html );
		$this->assertStringContainsString( 'Agree and test', $html );
		$this->assertStringNotContainsString( 'value="classifence_save_key"', $html, 'Agree first; replace afterwards.' );

		$this->answer = array( 200, $this->plan_json() );
		$this->page()->agree( true );
		$html = $this->connection_tab();
		$this->assertStringContainsString( 'You agreed on', $html );
		$this->assertStringContainsString( 'value="classifence_withdraw"', $html );
		$this->assertStringNotContainsString( 'name="classifence_consent"', $html, 'No box once agreed.' );
		$this->assertStringNotContainsString( self::KEY, $html );
	}

	public function test_activation_contacts_no_one() {
		Consent::record( 1, time() );
		update_option( Options::KEY_OPTION, self::KEY );
		Plugin::activate();
		$this->assertFalse( wp_next_scheduled( Updater::UPDATE_ACTION ), 'Not even with a key and consent: the daily job or a saved key fetch it.' );
		$this->assertSame( array(), $this->requests );
	}

	public function test_the_setup_guide_asks_for_the_tick_too() {
		$setup        = new Setup( Plugin::instance()->options() );
		$this->answer = array( 200, $this->plan_json() );
		$refused      = $setup->save_step( 'key', 'save', array( 'classifence_api_key' => self::KEY ) );
		$this->assertFalse( $refused['ok'] );
		$this->assertSame( Consent::needed_text(), $refused['message'] );
		$this->assertSame( array(), $this->requests );

		$passed = $setup->save_step(
			'key',
			'save',
			array(
				'classifence_api_key' => self::KEY,
				'classifence_consent' => '1',
			)
		);
		$this->assertTrue( $passed['ok'], $passed['message'] );
		$this->assertSame( Setup::DONE, $passed['status'] );
		$this->assertTrue( Consent::given() );

		$this->on_our_screen();
		ob_start();
		$setup->dialog();
		$dialog = (string) ob_get_clean();
		$this->assertStringContainsString( 'You agreed on', $dialog );
		$this->assertStringNotContainsString( 'name="classifence_consent"', $dialog );
	}

	public function test_a_key_saved_before_consent_is_agreed_to_in_the_guide() {
		update_option( Options::KEY_OPTION, self::KEY );
		$setup = new Setup( Plugin::instance()->options() );
		$this->on_our_screen();
		ob_start();
		$setup->dialog();
		$dialog = (string) ob_get_clean();
		$this->assertStringContainsString( 'A key is saved. Tick the box to agree', $dialog );
		$this->assertStringContainsString( 'name="classifence_consent"', $dialog );

		$this->answer = array( 200, $this->plan_json() );
		$this->assertFalse( $setup->save_step( 'key', 'save', array() )['ok'] );
		$this->assertTrue( $setup->save_step( 'key', 'save', array( 'classifence_consent' => '1' ) )['ok'] );
		$this->assertTrue( Consent::given() );
	}
}
