<?php
/**
 * The class loader, shared by classifence.php and uninstall.php.
 *
 * @package Classifence
 */

defined( 'ABSPATH' ) || exit;

// Classes live in src/ by namespace: Classifence\Api\Client is src/Api/Client.php.
// uninstall.php runs without the main file, so it loads classes this way too,
// never from a list of files that can go stale.
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Classifence\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$file = __DIR__ . '/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);
