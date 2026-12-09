<?php
/**
 * The frame around the Classifence screens (D2).
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\Chrome;
use Classifence\Admin\DashboardPage;
use Classifence\Admin\Menu;
use Classifence\Admin\ProtectionTabs;
use Classifence\Admin\SettingsPage;
use Classifence\Admin\ToolsTab;
use Classifence\Options;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Plugin;
use Classifence\Stats\Stats;

/**
 * Brand header, navigation, sections, the Dashboard and switches.
 */
class DesignTest extends TestCase {

	public function set_up() {
		parent::set_up();
		update_option( Options::OPTION, Options::defaults() );
		Plugin::instance()->options()->flush();
		$this->as_admin();
	}

	public function tear_down() {
		unset( $_GET['tab'] );
		remove_all_filters( 'classifence_settings_tabs' );
		parent::tear_down();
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

	public function test_tabs_are_grouped_into_sections() {
		$this->assertSame( 'protection', Chrome::section_for_tab( 'countries' ) );
		$this->assertSame( 'protection', Chrome::section_for_tab( 'turnstile' ) );
		$this->assertSame( 'settings', Chrome::section_for_tab( 'tools' ) );
		$this->assertSame( 'cloud', Chrome::section_for_tab( 'cloud' ) );
		$this->assertSame( 'rules', Chrome::section_for_tab( 'rules' ) );
		$this->assertSame( 'settings', Chrome::section_for_tab( 'from-an-extension' ), 'Tabs other plugins add sit under Settings.' );
		$this->assertSame(
			array( 'connection', 'general', 'tools', 'extra' ),
			array_keys(
				Chrome::subnav(
					'settings',
					array(
						'extra'      => 'Extra',
						'tools'      => 'Tools',
						'connection' => 'Connection',
						'general'    => 'General',
					)
				)
			)
		);
		$this->assertSame( array(), Chrome::subnav( 'rules', array( 'rules' => 'Rules' ) ), 'A section of one tab has no pills.' );
	}

	public function test_the_frame_on_a_settings_tab() {
		$html = $this->settings_tab( 'countries' );
		$this->assertStringContainsString( 'class="wrap classifence cf-app"', $html );
		$this->assertStringContainsString( 'cf-nav-item cf-icon-shield is-current', $html, 'Protection is the current section.' );
		$this->assertStringContainsString( '<h1 class="cf-title">Protection</h1>', $html );
		$this->assertStringContainsString( 'cf-pill is-current', $html );
		$this->assertStringContainsString( 'tab=turnstile', $html );
		$this->assertStringContainsString( 'wp-header-end', $html );
		$this->assertStringContainsString( 'Local protection · no key', $html );
		$this->assertStringContainsStringIgnoringCase( 'linearGradient', $html, 'The logo survives wp_kses (WordPress 7.2 lowercases SVG tag names; browsers restore them).' );
		$this->assertStringContainsString( 'https://app.classifence.com/', $html );
	}

	public function test_switches_keep_their_names() {
		$html = $this->settings_tab( 'forms' );
		$this->assertStringContainsString( 'class="cf-switch" role="switch" name="classifence_settings[protect_comments]"', $html );
		$general = $this->settings_tab( 'general' );
		$this->assertStringContainsString( 'name="classifence_settings[monitor_mode]"', $general );
		$this->assertStringContainsString( 'name="classifence_settings[stats_retention_months]"', $general );
	}

	public function test_the_dashboard_counts_from_the_statistics() {
		global $wpdb;
		Stats::install();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture in the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', Stats::table() ) );
		$form = new Submission(
			array(
				'area'        => 'form',
				'integration' => 'cf7',
			)
		);
		for ( $i = 0; $i < 6; $i++ ) {
			Stats::record( $form, Verdict::allow() );
		}
		Stats::record( $form, Verdict::block( 'honeypot', 'No.' ) );
		Stats::record( $form, Verdict::block( 'rate_limit', 'No.' ) );
		Stats::record( $form, new Verdict( Verdict::SPAM, 'ai_spam' ) );
		Stats::record( $form, Verdict::block( 'disposable_email', 'No.' ) );

		$data = DashboardPage::overview( 7 );
		$this->assertSame( 10, $data['checked'] );
		$this->assertSame( 4, $data['stopped'] );
		$this->assertSame( 40.0, $data['rate'] );
		$this->assertSame( 2, $data['local'], 'Traps and limits are caught on the site; AI and disposable checks are not.' );

		ob_start();
		( new DashboardPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'cf-nav-item cf-icon-dashboard is-current', $html );
		$this->assertStringContainsString( '40.0% of submissions', $html );
		$this->assertStringContainsString( 'Bots caught by the traps', $html );
		$this->assertStringContainsString( 'Add your key', $html );
	}

	public function test_styles_load_on_classifence_screens_only() {
		( new Menu( Plugin::instance()->options() ) )->add_menu();
		$menu = new Menu( Plugin::instance()->options() );
		wp_dequeue_style( 'classifence-admin' );
		$menu->enqueue( 'edit.php' );
		$this->assertFalse( wp_style_is( 'classifence-admin', 'enqueued' ) );
		$menu->enqueue( Menu::hook( DashboardPage::SLUG ) );
		$this->assertTrue( wp_style_is( 'classifence-admin', 'enqueued' ) );
		$this->assertStringStartsWith( 'data:image/svg+xml;base64,', Chrome::menu_icon() );
	}
}
