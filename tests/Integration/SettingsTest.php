<?php
/**
 * The General tab and who may use the settings page.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\SettingsPage;
use Classifence\Options;
use Classifence\Plugin;

/**
 * Settings saved through WordPress's settings API, and access.
 */
class SettingsTest extends TestCase {

	/**
	 * The settings page, registered as in the admin.
	 *
	 * @var SettingsPage
	 */
	private $page;

	public function set_up() {
		parent::set_up();
		$this->page = new SettingsPage( Plugin::instance()->options() );
		$this->page->register_settings();
	}

	public function tear_down() {
		unregister_setting( SettingsPage::GROUP, Options::OPTION );
		parent::tear_down();
	}

	public function test_saving_the_general_tab_goes_through_the_checks() {
		update_option(
			Options::OPTION,
			array(
				'_tab'               => 'general',
				'monitor_mode'       => '1',
				'proxy_mode'         => 'custom',
				'proxy_header'       => 'X-Real-IP',
				'trusted_proxies'    => "10.0.0.0/8\nnonsense",
				'log_retention_days' => '0',
			)
		);
		$options = Plugin::instance()->options();
		$this->assertTrue( $options->monitor_mode() );
		$this->assertSame( 'custom', $options->get( 'proxy_mode' ) );
		$this->assertSame( 'X-Real-IP', $options->get( 'proxy_header' ) );
		$this->assertSame( array( '10.0.0.0/8' ), $options->trusted_proxies() );
		$this->assertSame( 1, $options->get( 'log_retention_days' ) );
		$this->assertArrayNotHasKey( '_tab', get_option( Options::OPTION ) );

		// Saving again with the box unticked turns monitor mode off.
		update_option(
			Options::OPTION,
			array(
				'_tab'       => 'general',
				'proxy_mode' => 'custom',
			)
		);
		$this->assertFalse( Plugin::instance()->options()->monitor_mode() );
	}

	public function test_the_general_tab_renders() {
		$this->as_admin();
		$_GET['tab'] = 'general';
		ob_start();
		( new SettingsPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		$this->assertStringContainsString( 'name="classifence_settings[monitor_mode]"', $html );
		$this->assertStringContainsString( 'value="cloudflare"', $html );
		$this->assertStringContainsString( 'name="classifence_settings[log_retention_days]"', $html );
		$this->assertStringContainsString( 'name="classifence_settings[_tab]" value="general"', $html );
	}

	public function test_a_subscriber_cannot_open_the_page() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->expectException( \WPDieException::class );
		( new SettingsPage( Plugin::instance()->options() ) )->render();
	}

	public function test_the_key_forms_refuse_a_subscriber() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_POST['classifence_api_key'] = 'clf_live_fixture_key_value';
		$_REQUEST['_wpnonce']         = wp_create_nonce( 'classifence_save_key' );
		try {
			( new SettingsPage( Plugin::instance()->options() ) )->handle_save_key();
			$this->fail( 'A subscriber saved a key.' );
		} catch ( \WPDieException $e ) {
			$this->assertFalse( get_option( Options::KEY_OPTION ) );
		} finally {
			unset( $_POST['classifence_api_key'], $_REQUEST['_wpnonce'] );
		}
	}

	public function test_the_key_forms_need_a_nonce() {
		$this->as_admin();
		$_POST['classifence_api_key'] = 'clf_live_fixture_key_value';
		try {
			( new SettingsPage( Plugin::instance()->options() ) )->handle_save_key();
			$this->fail( 'A key was saved without a nonce.' );
		} catch ( \WPDieException $e ) {
			$this->assertFalse( get_option( Options::KEY_OPTION ) );
		} finally {
			unset( $_POST['classifence_api_key'] );
		}
	}
}
