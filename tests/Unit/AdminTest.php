<?php
/**
 * The pure parts of the admin screens and the report.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Classifence\Admin\LogPage;
use Classifence\Log\Reasons;
use Classifence\Options;
use Classifence\Reports\Summary;

/**
 * Grouping, bars, CSV cells and the email setting.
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
			$this->assertNotSame( Reasons::explain( 'from_future' )[0], Reasons::explain( $code )[0], $code . ' is explained.' );
		}
		$this->assertSame( array( 'honeypot', 'too_fast', 'trap_tampered', 'trap_missing' ), Reasons::in_group( 'bots' ) );
		$this->assertSame( array(), Reasons::in_group( 'nonsense' ) );
	}

	public function test_only_a_comment_is_marked_as_spam() {
		$this->assertSame( 'Marked as spam', Reasons::decision( 'spam', 'comment' ) );
		$this->assertSame( 'Refused', Reasons::decision( 'spam', 'form' ), 'a form has no Spam folder' );
		$this->assertSame( 'Refused', Reasons::decision( 'block', 'comment' ) );
		$this->assertSame( 'Held for review', Reasons::decision( 'hold', 'comment' ) );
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
}
