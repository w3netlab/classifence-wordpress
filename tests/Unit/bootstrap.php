<?php
/**
 * Unit tests: plain PHP, WordPress functions faked with Brain Monkey.
 *
 * @package Classifence
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'CLASSIFENCE_VERSION', '0.1.0-test' );
define( 'CLASSIFENCE_FILE', dirname( __DIR__, 2 ) . '/classifence.php' );
define( 'CLASSIFENCE_DIR', dirname( __DIR__, 2 ) . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Classifence\\';
		if ( 0 !== strpos( $class_name, $prefix ) || 0 === strpos( $class_name, 'Classifence\\Tests\\' ) ) {
			return;
		}
		$file = CLASSIFENCE_DIR . 'src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

require __DIR__ . '/WpError.php';
require __DIR__ . '/stubs.php';
