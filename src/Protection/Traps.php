<?php
/**
 * Traps for bots: a hidden field, and a time stamp.
 *
 * @package Classifence
 */

namespace Classifence\Protection;

defined( 'ABSPATH' ) || exit;

/**
 * Two fields that integrations add to each protected form. People never see
 * the first, so only a bot fills it in. The second holds the time the form
 * was shown, signed so it cannot be made up; a form sent back within a few
 * seconds was not filled in by a person. A page cache that serves an old
 * time stamp only makes the form look slower, never faster, so caching
 * never blocks anyone.
 */
class Traps {

	const HONEYPOT  = 'classifence_hp';
	const TIMESTAMP = 'classifence_ts';

	/**
	 * The fields' HTML.
	 *
	 * @param int $now A Unix time.
	 * @return string
	 */
	public static function fields( $now = 0 ) {
		$now = $now > 0 ? (int) $now : time();
		return sprintf(
			'<div class="classifence-hp" aria-hidden="true" style="position:absolute!important;left:-10000px!important;top:auto!important;width:1px!important;height:1px!important;overflow:hidden!important;"><label>%1$s<input type="text" name="%2$s" value="" tabindex="-1" autocomplete="off"></label></div><input type="hidden" name="%3$s" value="%4$s">',
			esc_html__( 'Leave this field empty', 'classifence' ),
			esc_attr( self::HONEYPOT ),
			esc_attr( self::TIMESTAMP ),
			esc_attr( self::stamp( $now ) )
		);
	}

	/**
	 * A signed time stamp: time.signature.
	 *
	 * @param int $time A Unix time.
	 * @return string
	 */
	public static function stamp( $time ) {
		return (int) $time . '.' . self::sign( (int) $time );
	}

	/**
	 * The time in a signed stamp.
	 *
	 * @param string $stamp The posted stamp.
	 * @return int|null The time, or null when it was not signed by this site.
	 */
	public static function read_stamp( $stamp ) {
		if ( ! is_string( $stamp ) || ! preg_match( '/^(\d{9,11})\.([a-f0-9]{20})$/', $stamp, $m ) ) {
			return null;
		}
		return hash_equals( self::sign( (int) $m[1] ), $m[2] ) ? (int) $m[1] : null;
	}

	/**
	 * The fields' values from a request, for a Submission's tokens.
	 *
	 * @param array<string, mixed> $post The posted values ($_POST).
	 * @return array<string, string>
	 */
	public static function tokens( array $post ) {
		$tokens = array();
		foreach ( array( self::HONEYPOT, self::TIMESTAMP ) as $name ) {
			if ( isset( $post[ $name ] ) && is_string( $post[ $name ] ) ) {
				$tokens[ $name ] = substr( wp_unslash( $post[ $name ] ), 0, 200 );
			}
		}
		return $tokens;
	}

	/**
	 * A short signature of a time, with the site's secret salt.
	 *
	 * @param int $time A Unix time.
	 * @return string
	 */
	private static function sign( $time ) {
		return substr( hash_hmac( 'sha256', 'classifence-ts|' . $time, wp_salt( 'nonce' ) ), 0, 20 );
	}
}
