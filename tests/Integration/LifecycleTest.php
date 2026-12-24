<?php
/**
 * Activation, upgrade, the daily job and uninstall.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\SettingsPage;
use Classifence\Connection;
use Classifence\Log\Log;
use Classifence\Options;
use Classifence\Plugin;
use Classifence\Uninstaller;

/**
 * The plugin's life on a real site.
 */
class LifecycleTest extends TestCase {

	public function test_the_plugin_is_loaded_and_its_table_exists() {
		$this->assertTrue( class_exists( Plugin::class ) );
		$this->assertSame( Log::DB_VERSION, get_option( Log::DB_VERSION_OPTION ) );
		global $wpdb;
		$this->assertSame( '0', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Log::table() ) );
		$this->assertSame( '', $wpdb->last_error );
	}

	public function test_activation_schedules_the_daily_job_and_deactivation_stops_it() {
		Plugin::deactivate();
		$this->assertFalse( wp_next_scheduled( Plugin::CRON_DAILY ) );
		Plugin::activate();
		$this->assertIsInt( wp_next_scheduled( Plugin::CRON_DAILY ) );
		Plugin::deactivate();
		$this->assertFalse( wp_next_scheduled( Plugin::CRON_DAILY ) );
	}

	public function test_the_tables_are_made_where_activation_did_not_run() {
		delete_option( Log::DB_VERSION_OPTION );
		Plugin::instance()->maybe_install();
		$this->assertSame( Log::DB_VERSION, get_option( Log::DB_VERSION_OPTION ) );
	}

	public function test_uninstall_keeps_everything_unless_asked() {
		update_option( Options::KEY_OPTION, 'clf_live_fixture_key' );
		$this->assertFalse( Uninstaller::run() );
		$this->assertSame( 'clf_live_fixture_key', get_option( Options::KEY_OPTION ) );
	}

	public function test_uninstall_deletes_settings_key_and_log_when_asked() {
		update_option( Options::OPTION, array( 'delete_data_on_uninstall' => true ) );
		update_option( Options::KEY_OPTION, 'clf_live_fixture_key' );
		update_option( Connection::OPTION, array( 'ok' => true ) );
		$this->assertTrue( Uninstaller::run() );
		$this->assertFalse( get_option( Options::OPTION ) );
		$this->assertFalse( get_option( Options::KEY_OPTION ) );
		$this->assertFalse( get_option( Connection::OPTION ) );
		$this->assertFalse( get_option( \Classifence\Consent::OPTION ) );
		$this->assertFalse( get_option( Log::DB_VERSION_OPTION ) );
		// Put the table back for the other tests.
		Log::install();
	}

	public function test_the_settings_link_and_menu() {
		$this->as_admin();
		$page = new SettingsPage( Plugin::instance()->options() );
		( new \Classifence\Admin\Menu( Plugin::instance()->options() ) )->add_menu();
		$this->assertNotEmpty( menu_page_url( 'classifence-dashboard', false ), 'Classifence opens on its Dashboard.' );
		$this->assertNotEmpty( menu_page_url( 'classifence', false ) );
		$this->assertNotEmpty( menu_page_url( 'classifence-log', false ) );
		$this->assertTrue( \Classifence\Admin\Menu::is_ours( \Classifence\Admin\Menu::hook( 'classifence' ) ) );
		$links = $page->action_links( array( 'deactivate' ) );
		$this->assertStringContainsString( 'page=classifence', $links[0] );
		$this->assertSame( 'deactivate', $links[1] );
	}
}
