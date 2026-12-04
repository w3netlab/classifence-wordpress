<?php
/**
 * Integration tests: a real WordPress, in wp-env (npm run test:integration).
 *
 * @package Classifence
 */

$classifence_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $classifence_tests_dir || ! is_readable( $classifence_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress's test library was not found. Run the integration tests in wp-env: npm run test:integration\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- test runner output.
	exit( 1 );
}

// Tables of their own (wptests_), never the development site's.
define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' );

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require $classifence_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__, 2 ) . '/classifence.php';
	}
);

require $classifence_tests_dir . '/includes/bootstrap.php';
