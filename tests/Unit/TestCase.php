<?php
/**
 * Base class for unit tests.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Yoast\PHPUnitPolyfills\TestCases\TestCase as PolyfillTestCase;

/**
 * Sets Brain Monkey up and down around each test, with simple stand-ins for
 * the WordPress helpers most code calls, and transients kept in memory.
 */
abstract class TestCase extends PolyfillTestCase {

	/**
	 * Transients set during the test: name => value.
	 *
	 * @var array<string, mixed>
	 */
	protected $transients = array();

	/**
	 * Start faking WordPress.
	 *
	 * @return void
	 */
	protected function set_up() {
		parent::set_up();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( $text ) {
				return trim( (string) preg_replace( '/\s+/', ' ', wp_strip_tags_stub( (string) $text ) ) );
			}
		);
		Functions\when( 'sanitize_textarea_field' )->alias(
			static function ( $text ) {
				return trim( wp_strip_tags_stub( (string) $text ) );
			}
		);
		Functions\when( 'is_email' )->alias(
			static function ( $email ) {
				return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
			}
		);
		Functions\when( 'wp_unslash' )->alias( __NAMESPACE__ . '\stripslashes_deep_stub' );
		Functions\when( 'wp_salt' )->justReturn( 'unit-test-salt' );
		Functions\when( 'sanitize_email' )->alias(
			static function ( $email ) {
				return (string) preg_replace( '/[^a-zA-Z0-9.!#$%&\'*+\/=?^_`{|}~@-]/', '', (string) $email );
			}
		);
		$this->transients = array();
		Functions\when( 'get_transient' )->alias(
			function ( $name ) {
				return array_key_exists( $name, $this->transients ) ? $this->transients[ $name ] : false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value ) {
				$this->transients[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $name ) {
				unset( $this->transients[ $name ] );
				return true;
			}
		);
	}

	/**
	 * Stop faking WordPress.
	 *
	 * @return void
	 */
	protected function tear_down() {
		Monkey\tearDown();
		parent::tear_down();
	}
}
