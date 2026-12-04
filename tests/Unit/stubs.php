<?php
/**
 * Plain-PHP stand-ins for WordPress helpers, used by TestCase.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

/**
 * Tags removed, as WordPress's sanitizers do.
 *
 * @param string $text Text.
 * @return string
 */
function wp_strip_tags_stub( $text ) {
	return strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
}

/**
 * Slashes removed from a value or an array of values.
 *
 * @param mixed $value Value.
 * @return mixed
 */
function stripslashes_deep_stub( $value ) {
	return is_array( $value ) ? array_map( __NAMESPACE__ . '\\stripslashes_deep_stub', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
}
