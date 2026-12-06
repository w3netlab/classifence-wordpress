<?php
/**
 * Local wp-env only (mapped in by .wp-env.json, never shipped): the
 * development site has Elementor and PRO Elements installed for testing,
 * which take wp-cli past PHP's default 128 MB.
 *
 * @package Classifence
 */

defined( 'ABSPATH' ) || exit;

if ( wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) < 256 * MB_IN_BYTES ) {
	ini_set( 'memory_limit', '256M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- local test site only.
}
