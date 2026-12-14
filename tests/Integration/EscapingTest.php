<?php
/**
 * The helpers' HTML survives being escaped on output.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\Charts;
use Classifence\Admin\LogPage;
use Classifence\Admin\Upgrade;
use Classifence\Consent;
use Classifence\Html;
use Classifence\Options;
use Classifence\Plugin;

/**
 * Everything the plugin prints through wp_kses( …, Html::allowed() ) comes out
 * whole: no tag or attribute is lost, so escaping late changes nothing on
 * screen or in the forms.
 */
class EscapingTest extends TestCase {

	/**
	 * Every tag and attribute in some HTML, as a wp_kses() list that keeps
	 * them all: the same HTML, normalised the way wp_kses() normalises it.
	 *
	 * @param string $html The HTML.
	 * @return array<string, array<string, bool>>
	 */
	private static function everything_in( $html ) {
		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?><div>' . $html . '</div>' );
		libxml_clear_errors();
		$tags = array();
		foreach ( $doc->getElementsByTagName( '*' ) as $node ) {
			$name = strtolower( $node->nodeName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP's DOMNode property.
			if ( ! isset( $tags[ $name ] ) ) {
				$tags[ $name ] = array();
			}
			foreach ( $node->attributes as $attribute ) {
				$tags[ $name ][ strtolower( $attribute->nodeName ) ] = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP's DOMNode property.
			}
		}
		return $tags;
	}

	/**
	 * Assert that wp_kses() with the plugin's list keeps all of some HTML.
	 *
	 * @param string $html The helper's output.
	 * @param string $what Which helper.
	 * @return void
	 */
	private function assert_kept( $html, $what ) {
		$this->assertNotSame( '', $html, $what . ' printed something' );
		$this->assertSame( wp_kses( $html, self::everything_in( $html ) ), wp_kses( $html, Html::allowed() ), $what . ' loses nothing' );
	}

	public function test_charts_are_kept_whole() {
		$buckets = array(
			array(
				'label'     => 'Mon',
				'title'     => 'Monday 8 December',
				'allowed'   => 12,
				'stopped'   => 5,
				'monitored' => 1,
			),
			array(
				'label'     => 'Tue',
				'title'     => 'Tuesday 9 December',
				'allowed'   => 3,
				'stopped'   => 9,
				'monitored' => 0,
			),
		);
		$this->assert_kept( Charts::stacked_bars( $buckets, 'Let through and stopped.' ), 'stacked_bars' );
		$this->assert_kept(
			Charts::bar_list(
				array(
					'Bot trap'     => 40,
					'AI spam <b>!' => 12,
				),
				'warn'
			),
			'bar_list'
		);
		$this->assert_kept( Charts::table( array( 'When', 'Stopped' ), array( array( 'Monday', 5 ), array( 'Tuesday', 9 ) ) ), 'table' );
		$grid = array();
		for ( $day = 1; $day <= 7; $day++ ) {
			$grid[ $day ] = array_fill( 0, 24, $day );
		}
		$this->assert_kept( Charts::heatmap( $grid, 'Stops by weekday and hour.' ), 'heatmap' );
	}

	public function test_links_buttons_and_the_consent_box_are_kept_whole() {
		$this->assert_kept( Upgrade::link( Upgrade::PRICING_URL, 'Plans', 'cf-link cf-icon-external' ), 'Upgrade::link' );
		$this->assert_kept( Upgrade::panel(), 'Upgrade::panel' );
		$this->assert_kept( Upgrade::header_link( array(), false ), 'Upgrade::header_link' );
		$this->assert_kept( Consent::checkbox( 'classifence-consent' ), 'Consent::checkbox' );
		$button = new \ReflectionMethod( LogPage::class, 'action_button' );
		$button->setAccessible( true );
		$this->assert_kept( (string) $button->invoke( null, 'block_domain', 7, 'Block example.test', true, 'cf-button-danger' ), 'LogPage::action_button' );
	}

	public function test_the_form_fields_visitors_get_are_kept_whole() {
		$values                       = Options::defaults();
		$values['traps_enabled']      = true;
		$values['turnstile_site_key'] = '0x4AAAAAAAsite-fixture';
		$values['turnstile_areas']    = array( 'comment', 'form' );
		update_option( Options::OPTION, $values );
		update_option( Options::TURNSTILE_SECRET_OPTION, '0x4AAAAAAAsecret-fixture_x' );
		Plugin::instance()->options()->flush();
		$html = Plugin::instance()->form_fields( 'comment', 'comment' );
		$this->assertStringContainsString( 'classifence_hp', $html, 'The trap field.' );
		$this->assertStringContainsString( 'data-sitekey', $html, 'The Turnstile widget.' );
		$this->assert_kept( $html, 'form_fields' );
		$kept = wp_kses( $html, Html::allowed() );
		$this->assertStringContainsString( 'position:absolute!important', $kept, 'The trap field stays hidden from people.' );
		delete_option( Options::TURNSTILE_SECRET_OPTION );
	}
}
