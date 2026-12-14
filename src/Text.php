<?php
/**
 * Text helpers that need no optional PHP extension.
 *
 * @package Classifence
 */

namespace Classifence;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress does not require mbstring or ctype, and stands in only for
 * mb_substr() and mb_strlen() when mbstring is missing. Everything else the
 * plugin needs from them goes through here, so a host without them works the
 * same (tests/Unit/ExtensionsTest.php keeps it that way).
 */
class Text {

	/**
	 * Lower case: every alphabet with mbstring, A to Z without it.
	 *
	 * @param string $text The text.
	 * @return string
	 */
	public static function lower( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
	}

	/**
	 * Whether a text holds a word or phrase, in any case. PCRE, part of PHP
	 * itself, folds the case of every alphabet; text that is not valid UTF-8
	 * is compared byte by byte, A to Z in any case.
	 *
	 * @param string $haystack The text.
	 * @param string $needle   The word or phrase.
	 * @return bool
	 */
	public static function contains( $haystack, $needle ) {
		$haystack = (string) $haystack;
		$needle   = (string) $needle;
		if ( '' === $needle ) {
			return false;
		}
		$found = @preg_match( '/' . preg_quote( $needle, '/' ) . '/iu', $haystack ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid UTF-8 is expected from visitors; the fallback below handles it.
		if ( false === $found ) {
			return false !== stripos( $haystack, $needle );
		}
		return 1 === $found;
	}

	/**
	 * Whether a text is a whole number written with the digits 0 to 9.
	 *
	 * @param string $text The text.
	 * @return bool
	 */
	public static function is_digits( $text ) {
		return 1 === preg_match( '/^[0-9]+$/D', (string) $text );
	}
}
