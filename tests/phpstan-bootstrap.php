<?php
/**
 * Constants the plugin file defines, so PHPStan knows them.
 *
 * @package Classifence
 */

define( 'CLASSIFENCE_VERSION', '1.0.3' );
define( 'CLASSIFENCE_FILE', __DIR__ . '/../classifence.php' );
define( 'CLASSIFENCE_DIR', __DIR__ . '/../' );

// From wp-admin/includes/class-pclzip.php; the WordPress stubs leave them out.
define( 'PCLZIP_OPT_EXTRACT_AS_STRING', 77006 );
define( 'PCLZIP_OPT_BY_NAME', 77008 );
