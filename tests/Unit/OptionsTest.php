<?php
/**
 * Options tests.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Brain\Monkey\Functions;
use Classifence\Consent;
use Classifence\Options;

/**
 * Saving settings by tab, checking each field, and the API key.
 */
class OptionsTest extends TestCase {

	/**
	 * Options with a stored value.
	 *
	 * @param mixed $stored What get_option returns.
	 * @return Options
	 */
	private function options( $stored ) {
		Functions\when( 'get_option' )->alias(
			static function ( $name, $fallback = false ) use ( $stored ) {
				return Options::OPTION === $name ? $stored : $fallback;
			}
		);
		return new Options();
	}

	public function test_defaults_fill_in_missing_settings() {
		$options = $this->options( array( 'monitor_mode' => true ) );
		$this->assertTrue( $options->monitor_mode() );
		$this->assertSame( 'direct', $options->get( 'proxy_mode' ) );
		$this->assertSame( 30, $options->get( 'log_retention_days' ) );
		$this->assertNull( $options->get( 'no_such_setting' ) );

		$this->assertSame( Options::defaults(), $this->options( 'corrupted' )->all() );
	}

	public function test_a_tab_saves_only_its_own_fields_and_unticked_boxes_are_off() {
		$options = $this->options(
			array(
				'monitor_mode'             => true,
				'delete_data_on_uninstall' => true,
				'future_tab_setting'       => 'kept?',
			)
		);
		$saved   = $options->sanitize(
			array(
				'_tab'               => 'general',
				'proxy_mode'         => 'cloudflare',
				'log_retention_days' => '7',
			)
		);
		$this->assertFalse( $saved['monitor_mode'] );
		$this->assertFalse( $saved['delete_data_on_uninstall'] );
		$this->assertSame( 'cloudflare', $saved['proxy_mode'] );
		$this->assertSame( 7, $saved['log_retention_days'] );
		// Unknown keys are dropped, and _tab is never stored.
		$this->assertArrayNotHasKey( 'future_tab_setting', $saved );
		$this->assertArrayNotHasKey( '_tab', $saved );
	}

	public function test_an_unknown_tab_changes_nothing() {
		$options = $this->options( array( 'monitor_mode' => true ) );
		$this->assertTrue( $options->sanitize( array( '_tab' => 'nope' ) )['monitor_mode'] );
	}

	public function test_a_whole_array_is_checked_field_by_field() {
		// WordPress sanitizes a second time when it first adds the option.
		$options = $this->options( false );
		$first   = $options->sanitize(
			array(
				'_tab'         => 'general',
				'monitor_mode' => '1',
				'proxy_mode'   => 'custom',
			)
		);
		$this->assertSame( $first, $options->sanitize( $first ) );
	}

	public function test_fields_are_checked() {
		$clean = Options::sanitize_fields(
			array(
				'proxy_mode'         => 'something-else',
				'proxy_header'       => 'X-Real-IP: evil',
				'trusted_proxies'    => "10.0.0.0/8\nnot-an-ip\n\n 192.0.2.1 \n10.0.0.0/8\n2001:DB8::/32",
				'log_retention_days' => '9999',
			),
			array( 'proxy_mode', 'proxy_header', 'trusted_proxies', 'log_retention_days' )
		);
		$this->assertSame( 'direct', $clean['proxy_mode'] );
		$this->assertSame( 'X-Forwarded-For', $clean['proxy_header'] );
		$this->assertSame( "10.0.0.0/8\n192.0.2.1\n2001:db8::/32", $clean['trusted_proxies'] );
		$this->assertSame( Options::MAX_RETENTION_DAYS, $clean['log_retention_days'] );

		$low = Options::sanitize_fields( array( 'log_retention_days' => '0' ), array( 'log_retention_days' ) );
		$this->assertSame( Options::MIN_RETENTION_DAYS, $low['log_retention_days'] );
		$this->assertSame( 'X-Real-IP', Options::clean_header( 'X-Real-IP' ) );
	}

	public function test_keys_are_checked_and_masked() {
		$key = 'clf_live_' . str_repeat( 'a', 43 ) . '_abc123';
		$this->assertSame( $key, Options::clean_key( "  {$key}\n" ) );
		$this->assertSame( '', Options::clean_key( 'short' ) );
		$this->assertSame( '', Options::clean_key( 'has a space inside it' ) );
		$this->assertSame( '', Options::clean_key( str_repeat( 'x', 201 ) ) );
		$this->assertSame( 'clf_live_••••••••c123', Options::mask_key( $key ) );
		$this->assertSame( '••••••••', Options::mask_key( 'tiny' ) );
		$this->assertStringNotContainsString( 'aaaa', Options::mask_key( $key ) );
	}

	public function test_the_saved_key_is_used_without_the_constant() {
		Functions\when( 'get_option' )->alias(
			static function ( $name, $fallback = false ) {
				if ( Consent::OPTION === $name ) {
					return array(
						'at'   => 1765000000,
						'user' => 1,
					);
				}
				return Options::KEY_OPTION === $name ? 'clf_live_saved_fixture' : $fallback;
			}
		);
		$options = new Options();
		$this->assertSame( 'clf_live_saved_fixture', $options->api_key() );
		$this->assertSame( 'settings', $options->api_key_source() );
		$this->assertFalse( $options->key_waits_for_consent() );
	}

	public function test_a_key_without_consent_is_not_used() {
		Functions\when( 'get_option' )->alias(
			static function ( $name, $fallback = false ) {
				return Options::KEY_OPTION === $name ? 'clf_live_saved_fixture' : $fallback;
			}
		);
		$options = new Options();
		$this->assertSame( '', $options->api_key(), 'Nothing may be sent before the owner agrees.' );
		$this->assertSame( 'clf_live_saved_fixture', $options->stored_api_key() );
		$this->assertSame( 'settings', $options->api_key_source() );
		$this->assertTrue( $options->key_waits_for_consent() );
	}

	public function test_lines() {
		$this->assertSame( array( 'a', 'b', 'c' ), Options::lines( "a\r\n\r\n b \rc\n" ) );
	}
}
