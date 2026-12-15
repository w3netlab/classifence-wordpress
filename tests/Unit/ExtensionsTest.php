<?php
/**
 * Nothing in the plugin needs a PHP extension WordPress does not require.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Classifence\Text;

/**
 * The Text helpers, and a scan of src/ for functions from mbstring and ctype
 * beyond the two WordPress stands in for.
 */
class ExtensionsTest extends TestCase {

	public function test_lower_case() {
		$this->assertSame( 'casino', Text::lower( 'CaSiNo' ) );
		$this->assertSame( 'café', Text::lower( 'CAFÉ' ) );
	}

	public function test_contains_ignores_case_in_any_alphabet() {
		$this->assertTrue( Text::contains( 'Cheap CASINO bonus', 'casino' ) );
		$this->assertTrue( Text::contains( 'ÜBER günstig', 'über' ) );
		$this->assertTrue( Text::contains( 'Купить СЕЙЧАС', 'сейчас' ) );
		$this->assertTrue( Text::contains( 'a/b (c) [d]', '(c) [d]' ), 'The word is matched as typed, not as a pattern.' );
		$this->assertFalse( Text::contains( 'Hello there', 'casino' ) );
		$this->assertFalse( Text::contains( 'Anything', '' ) );
	}

	public function test_contains_with_text_that_is_not_utf8() {
		$latin1 = "Cheap CASINO \xE9t\xE9";
		$this->assertTrue( Text::contains( $latin1, 'casino' ) );
		$this->assertFalse( Text::contains( $latin1, 'poker' ) );
		// A word that is not valid UTF-8: no warning (PHPUnit would fail on one), compared byte by byte.
		$this->assertTrue( Text::contains( $latin1, "\xE9t\xE9" ) );
		$this->assertFalse( Text::contains( 'plain text', "\xE9t\xE9" ) );
	}

	public function test_digits() {
		$this->assertTrue( Text::is_digits( '12' ) );
		$this->assertFalse( Text::is_digits( '' ) );
		$this->assertFalse( Text::is_digits( '12a' ) );
		$this->assertFalse( Text::is_digits( "12\n" ) );
		$this->assertFalse( Text::is_digits( '-1' ) );
		$this->assertFalse( Text::is_digits( '١٢' ), 'Other scripts\' digits are not form IDs.' );
	}

	public function test_no_mysql_only_function_in_the_sql() {
		// WordPress Playground (and so the plugin reviewers) runs SQLite, which has neither.
		$found = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension() && preg_match( '/\b(FIND_IN_SET|GROUP_CONCAT)\s*\(/i', (string) file_get_contents( $file->getPathname() ) ) ) {
				$found[] = basename( $file->getPathname() );
			}
		}
		$this->assertSame( array(), $found );
	}

	public function test_no_function_from_mbstring_or_ctype_beyond_what_wordpress_provides() {
		// WordPress defines these two when mbstring is missing (wp-includes/compat.php).
		$provided = array( 'mb_substr', 'mb_strlen' );
		$found    = array();
		$files    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			// Text.php itself calls mb_strtolower() only after function_exists().
			if ( 'php' !== $file->getExtension() || 'Text.php' === $file->getFilename() ) {
				continue;
			}
			foreach ( token_get_all( (string) file_get_contents( $file->getPathname() ) ) as $token ) {
				if ( ! is_array( $token ) || T_STRING !== $token[0] ) {
					continue;
				}
				$name = strtolower( $token[1] );
				if ( ( 0 === strpos( $name, 'mb_' ) && ! in_array( $name, $provided, true ) ) || 0 === strpos( $name, 'ctype_' ) ) {
					$found[] = basename( $file->getPathname() ) . ': ' . $name;
				}
			}
		}
		$this->assertSame( array(), $found, 'Use Classifence\Text instead.' );
	}
}
