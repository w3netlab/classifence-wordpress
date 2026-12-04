<?php
/**
 * What deleting the plugin removes.
 *
 * @package Classifence
 */

namespace Classifence;

use Classifence\Log\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Deleting the plugin removes its settings, key and log only when General's
 * "Also delete its settings, API key and log" is ticked; otherwise they stay,
 * so reinstalling picks up where the site left off.
 */
class Uninstaller {

	/**
	 * Clean up the current site, if asked to.
	 *
	 * @return bool Whether anything was deleted.
	 */
	public static function run() {
		$settings = get_option( Options::OPTION, array() );
		if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
			return false;
		}
		Log::drop();
		delete_option( Options::OPTION );
		delete_option( Options::KEY_OPTION );
		delete_option( Connection::OPTION );
		wp_clear_scheduled_hook( Plugin::CRON_DAILY );
		return true;
	}
}
