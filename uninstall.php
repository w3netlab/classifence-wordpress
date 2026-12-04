<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * @package Classifence
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Options.php';
require_once __DIR__ . '/src/Connection.php';
require_once __DIR__ . '/src/Plugin.php';
require_once __DIR__ . '/src/Log/Log.php';
require_once __DIR__ . '/src/Net/IpRange.php';
require_once __DIR__ . '/src/Country/CountryDb.php';
require_once __DIR__ . '/src/Country/Builder.php';
require_once __DIR__ . '/src/Country/Updater.php';
require_once __DIR__ . '/src/Uninstaller.php';

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $classifence_site_id ) {
		switch_to_blog( (int) $classifence_site_id );
		Classifence\Uninstaller::run();
		restore_current_blog();
	}
} else {
	Classifence\Uninstaller::run();
}
