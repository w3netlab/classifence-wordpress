<?php
/**
 * The plugin's few mentions of paid plans (0.14.0).
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\Dashboard;
use Classifence\Admin\DashboardPage;
use Classifence\Admin\ProtectionTabs;
use Classifence\Admin\SettingsPage;
use Classifence\Admin\ToolsTab;
use Classifence\Admin\Upgrade;
use Classifence\Connection;
use Classifence\Options;
use Classifence\Plugin;
use Classifence\Stats\Visitors;

/**
 * Upgrade links show on the free plan, on Classifence's own screens only, and
 * on the Dashboard only once the month's checks are nearly used up.
 */
class UpgradeTest extends TestCase {

	public function set_up() {
		parent::set_up();
		update_option( Options::OPTION, Options::defaults() );
		Plugin::instance()->options()->flush();
		$this->as_admin();
	}

	public function test_the_relay_setting_says_which_plans_have_it() {
		$this->on_plan( 'free' );
		$note = Upgrade::relay_note( Connection::status() );
		$this->assertStringContainsString( 'Email Pro or Business, or a Bundle', $note );
		$this->assertStringContainsString( Upgrade::PRICING_URL, $note );

		$paid                                = self::status( 'pro' );
		$paid['products']['email']['relays'] = true;
		$this->assertSame( '', Upgrade::relay_note( $paid ) );
		// Last tested by 1.0.4, which did not save this: a paying customer must
		// not read about the free plan until the daily refresh.
		unset( $paid['products']['email']['relays'] );
		$this->assertSame( '', Upgrade::relay_note( $paid ) );
		$free = self::status( 'free' );
		unset( $free['products']['email']['relays'] );
		$this->assertNotSame( '', Upgrade::relay_note( $free ) );
		// Not tested yet: say it rather than promise it.
		$this->assertNotSame( '', Upgrade::relay_note( array() ) );
	}

	public function tear_down() {
		unset( $_GET['tab'], $_GET['range'] );
		delete_option( Options::KEY_OPTION );
		delete_option( Connection::OPTION );
		remove_all_filters( 'classifence_settings_tabs' );
		parent::tear_down();
	}

	/**
	 * A connection test's outcome on a plan.
	 *
	 * @param string $tier The tier of every product.
	 * @param int    $used AI analyses used of 100.
	 * @return array<string, mixed>
	 */
	private static function status( $tier, $used = 10 ) {
		return array(
			'ok'         => true,
			'checked_at' => time(),
			'products'   => array(
				'email'    => array(
					'tier'  => $tier,
					'quota' => 500,
					'used'  => 20,
				),
				'ip'       => array(
					'tier'  => $tier,
					'quota' => 500,
					'used'  => 5,
				),
				'messages' => array(
					'tier'     => $tier,
					'quota'    => 100,
					'used'     => $used,
					'features' => array( 'spam_detection' ),
					'profiles' => 0,
				),
			),
		);
	}

	/**
	 * The site has a key and this plan.
	 *
	 * @param string $tier The tier.
	 * @param int    $used AI analyses used of 100.
	 * @return void
	 */
	private function on_plan( $tier, $used = 10 ) {
		update_option( Options::KEY_OPTION, 'clf_live_fixture_upgrade_key_0000000000000000000000000000' );
		update_option( Connection::OPTION, self::status( $tier, $used ) );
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
	 * The Classifence Dashboard's HTML.
	 *
	 * @return string
	 */
	private function dashboard() {
		$_GET['range'] = '7';
		ob_start();
		( new DashboardPage( Plugin::instance()->options() ) )->render();
		return (string) ob_get_clean();
	}

	public function test_the_plan_and_the_limit() {
		$this->assertSame( '', Upgrade::tier( array() ) );
		$this->assertSame( '', Upgrade::tier( array( 'ok' => false ) ) );
		$this->assertSame( 'free', Upgrade::tier( self::status( 'free' ) ) );
		$this->assertTrue( Upgrade::is_free( self::status( 'free' ) ) );
		$this->assertFalse( Upgrade::is_free( self::status( 'pro' ) ) );
		$status                                 = self::status( 'pro' );
		$status['products']['messages']['tier'] = '';
		$this->assertSame( 'pro', Upgrade::tier( $status ), 'Without a Messages tier, the Email tier is the plan.' );

		$this->assertFalse( Upgrade::near_limit( array() ) );
		$this->assertFalse(
			Upgrade::near_limit(
				array(
					'messages' => array(
						'used'  => 79,
						'quota' => 100,
					),
				)
			)
		);
		$this->assertTrue(
			Upgrade::near_limit(
				array(
					'messages' => array(
						'used'  => 80,
						'quota' => 100,
					),
				)
			)
		);
		$this->assertTrue(
			Upgrade::near_limit(
				array(
					'email' => array(
						'used'  => 600,
						'quota' => 500,
					),
				)
			)
		);
		$this->assertFalse(
			Upgrade::near_limit(
				array(
					'messages' => array(
						'used'  => 9000,
						'quota' => null,
					),
				)
			),
			'No cap, nothing to upgrade.'
		);
		$this->assertFalse(
			Upgrade::near_limit(
				array(
					'messages' => array(
						'used'  => 5,
						'quota' => 0,
					),
				)
			)
		);
	}

	public function test_the_header_without_a_key_offers_a_free_key() {
		$html = $this->settings_tab( 'forms' );
		$this->assertStringContainsString( 'Local protection · no key', $html );
		$this->assertStringContainsString( 'Get a free key', $html );
		$this->assertStringContainsString( SettingsPage::SIGNUP_URL, $html );
		$this->assertStringNotContainsString( Upgrade::BILLING_URL, $html );
	}

	public function test_the_free_plan_gets_upgrade_in_the_header_and_the_panel() {
		$this->on_plan( 'free' );
		$html = $this->settings_tab( 'connection' );
		$this->assertStringContainsString( 'Free plan · connected', $html );
		// Attributes in any order: wp_kses() sorts them when the header is printed.
		$this->assertMatchesRegularExpression( '#<a class="cf-upgrade" href="' . preg_quote( Upgrade::BILLING_URL, '#' ) . '"[^>]*>Upgrade<span class="screen-reader-text"> \(opens in a new tab\)</span></a>#', $html );
		$this->assertMatchesRegularExpression( '#<a class="cf-upgrade"[^>]* target="_blank"[^>]*>Upgrade<#', $html );
		$this->assertMatchesRegularExpression( '#<a class="cf-upgrade"[^>]* rel="noopener noreferrer"[^>]*>Upgrade<#', $html );
		$this->assertStringContainsString( 'Need more?', $html );
		$this->assertStringContainsString( 'everything that runs on your site stays free', $html );
		$this->assertStringContainsString( Upgrade::PRICING_URL, $html );
		$this->assertStringNotContainsString( 'Change your plan', $html, 'The panel replaces the plain link.' );
		$this->assertStringNotContainsString( 'Get a free key', $html );

		$forms = $this->settings_tab( 'forms' );
		$this->assertStringContainsString( 'class="cf-upgrade"', $forms, 'The header link is on every Classifence screen.' );
		$this->assertStringNotContainsString( 'Need more?', $forms, 'The panel is on the Connection tab only.' );
	}

	public function test_the_connection_tab_shows_the_key_state_and_meters() {
		$html = $this->settings_tab( 'connection' );
		$this->assertStringContainsString( '<span class="cf-badge cf-badge-muted">No key</span>', $html );
		$this->assertStringContainsString( 'Save and test', $html );
		$this->assertStringNotContainsString( 'wp-config', $html, 'File edits are explained on classifence.com only.' );
		$this->assertStringNotContainsString( 'This month', $html, 'No usage without a key.' );

		$this->on_plan( 'free', 85 );
		$html = $this->settings_tab( 'connection' );
		$this->assertStringContainsString( 'Connected · Free plan', $html );
		$this->assertStringContainsString( 'Connected. Tested', $html );
		$this->assertStringContainsString( 'This month', $html );
		foreach ( array( 'Disposable email checks', 'IP lookups', 'AI analyses' ) as $tile ) {
			$this->assertStringContainsString( $tile, $html, $tile );
		}
		$this->assertStringContainsString( '<strong>85</strong> of 100', $html );
		$this->assertSame( 1, substr_count( $html, 'cf-usage-tile is-high' ), 'Only AI analyses is past 80%.' );
		$this->assertLessThan( strpos( $html, 'Need more?' ), strpos( $html, 'This month' ), 'The panel comes after the meters.' );
	}

	public function test_a_paid_plan_sees_no_upgrade_prompts() {
		$this->on_plan( 'pro' );
		$html = $this->settings_tab( 'connection' );
		$this->assertStringContainsString( 'Pro plan · connected', $html );
		$this->assertStringContainsString( 'Connected · Pro plan', $html );
		$this->assertStringNotContainsString( 'cf-upgrade', $html );
		$this->assertStringNotContainsString( 'Need more?', $html );
		$this->assertStringContainsString( 'Change your plan', $html );
		$this->assertStringNotContainsString( 'Upgrade for more checks', $this->dashboard() );
	}

	public function test_a_broken_key_gets_no_upgrade_link() {
		update_option( Options::KEY_OPTION, 'clf_live_fixture_upgrade_key_0000000000000000000000000000' );
		update_option(
			Connection::OPTION,
			array(
				'ok'            => false,
				'checked_at'    => time(),
				'error_code'    => 'unauthorized',
				'error_message' => '',
				'request_id'    => '',
			)
		);
		$html = $this->settings_tab( 'connection' );
		$this->assertStringContainsString( 'Key not working', $html );
		$this->assertStringContainsString( '<span class="cf-badge cf-badge-danger">Key not working</span>', $html, 'The card says so too.' );
		$this->assertStringContainsString( 'The key was refused.', $html );
		$this->assertStringNotContainsString( 'This month', $html, 'No meters for a key that does not work.' );
		$this->assertStringNotContainsString( 'cf-upgrade', $html );
	}

	public function test_the_dashboard_offers_more_only_near_the_limit() {
		$this->on_plan( 'free', 10 );
		$this->assertStringNotContainsString( 'Upgrade for more checks', $this->dashboard() );
		$this->on_plan( 'free', 85 );
		$this->assertStringContainsString( 'Upgrade for more checks', $this->dashboard() );
		$this->on_plan( 'pro', 100 );
		$this->assertStringContainsString( 'Upgrade for more checks', $this->dashboard(), 'Any plan that runs out may want more.' );
	}

	public function test_used_up_ip_lookups_name_the_plans() {
		$this->on_plan( 'free' );
		$this->assertStringNotContainsString( 'Plans with more lookups', $this->dashboard() );
		update_option( Visitors::PAUSE_OPTION, time() + DAY_IN_SECONDS );
		$html = $this->dashboard();
		delete_option( Visitors::PAUSE_OPTION );
		$this->assertStringContainsString( 'counted by country only', $html );
		$this->assertStringContainsString( 'Plans with more lookups', $html );
	}

	public function test_wordpress_own_dashboard_box_stays_free_of_prompts() {
		$this->on_plan( 'free', 95 );
		ob_start();
		( new Dashboard( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( Upgrade::BILLING_URL, $html );
		$this->assertStringNotContainsString( Upgrade::PRICING_URL, $html );
		$this->assertStringNotContainsString( 'Upgrade', $html );
	}
}
