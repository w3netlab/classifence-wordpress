<?php
/**
 * The pure parts of the admin screens, the report and the import.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Brain\Monkey\Functions;
use Classifence\Admin\LogPage;
use Classifence\Log\Reasons;
use Classifence\Options;
use Classifence\Reports\Summary;
use Classifence\Tools\SecureForm7Import;

/**
 * Grouping, bars, CSV cells, the email setting and SecureForm7's secrets.
 */
class AdminTest extends TestCase {

	public function test_reasons_are_grouped() {
		$this->assertSame(
			array(
				'bots'  => 5,
				'ai'    => 2,
				'other' => 1,
			),
			Reasons::by_group(
				array(
					'honeypot'    => 3,
					'too_fast'    => 2,
					'ai_spam'     => 2,
					'from_future' => 1,
				)
			)
		);
		$this->assertSame( 'from_future', Reasons::label( 'from_future' ), 'An unknown reason shows its code.' );
		foreach ( Reasons::all() as $code => $reason ) {
			$this->assertArrayHasKey( $reason[1], Reasons::groups(), $code . ' has a known group.' );
		}
	}

	public function test_bars() {
		$this->assertSame( 0, Summary::percent( 0, 0 ) );
		$this->assertSame( 100, Summary::percent( 10, 10 ) );
		$this->assertSame( 50, Summary::percent( 5, 10 ) );
		$this->assertSame( 2, Summary::percent( 1, 1000 ), 'A small count still shows.' );
		$this->assertSame( 100, Summary::percent( 20, 10 ) );
	}

	public function test_csv_cells_cannot_be_formulas() {
		foreach ( array( '=1+1', '+1', '-1', '@SUM(A1)', "\tx", "\rx" ) as $value ) {
			$this->assertSame( "'" . $value, LogPage::csv_cell( $value ) );
		}
		$this->assertSame( 'hello = world', LogPage::csv_cell( 'hello = world' ) );
		$this->assertSame( '', LogPage::csv_cell( '' ) );
	}

	public function test_the_report_address_is_checked() {
		$clean = Options::sanitize_fields(
			array(
				'weekly_report' => '1',
				'report_email'  => ' owner@example.com ',
			),
			array( 'weekly_report', 'report_email' )
		);
		$this->assertTrue( $clean['weekly_report'] );
		$this->assertSame( 'owner@example.com', $clean['report_email'] );
		$this->assertSame( '', Options::sanitize_fields( array( 'report_email' => 'not an address' ), array( 'report_email' ) )['report_email'] );
	}

	public function test_secureform7_secrets_are_decrypted() {
		$key = random_bytes( 32 );
		Functions\when( 'get_option' )->alias(
			static function ( $name, $fallback = false ) use ( $key ) {
				return SecureForm7Import::CRYPT_OPTION === $name ? base64_encode( $key ) : $fallback;
			}
		);
		$iv = random_bytes( 16 );
		$this->assertSame( '0x4AAAAAAAsite', SecureForm7Import::decrypt( 'secureform7:' . base64_encode( $iv . openssl_encrypt( '0x4AAAAAAAsite', 'AES-256-CBC', $key, 0, $iv ) ) ) );
		$this->assertSame( 'plain-value', SecureForm7Import::decrypt( 'plain-value' ), 'Values saved before encryption are kept.' );
		$this->assertSame( '', SecureForm7Import::decrypt( 'secureform7:short' ) );
		$this->assertSame( '', SecureForm7Import::decrypt( 'secureform7:' . base64_encode( random_bytes( 48 ) ) ), 'A wrong key gives nothing, never garbage.' );
	}

	public function test_secureform7_without_its_key() {
		Functions\when( 'get_option' )->justReturn( '' );
		$this->assertSame( '', SecureForm7Import::decrypt( 'secureform7:' . base64_encode( random_bytes( 48 ) ) ) );
		$this->assertSame( 'kept', SecureForm7Import::decrypt( 'kept' ) );
	}
}
