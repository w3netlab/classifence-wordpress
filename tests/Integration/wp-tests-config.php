<?php
/**
 * The test library's settings: wp-env's, with a table prefix of their own.
 *
 * Wp-env's default test settings use the development site's database and
 * table prefix (wp_), so the test library's install would wipe the local site
 * at http://localhost:8888. With wptests_ the tests get tables of their own.
 *
 * @package Classifence
 */

putenv( 'WORDPRESS_TABLE_PREFIX=wptests_' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- read by wp-env's config below.
require getenv( 'WP_TESTS_DIR' ) . '/wp-tests-config.php';
