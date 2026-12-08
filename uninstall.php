<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * The plugin's main file is not loaded here, so the class loader is: a list
 * of files went stale once (0.13.0 deleted one it named, and deleting the
 * plugin failed).
 *
 * @package Classifence
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/autoload.php';

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $classifence_site_id ) {
		switch_to_blog( (int) $classifence_site_id );
		Classifence\Uninstaller::run();
		restore_current_blog();
	}
} else {
	Classifence\Uninstaller::run();
}
