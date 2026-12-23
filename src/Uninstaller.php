<?php
/**
 * What deleting the plugin removes.
 *
 * @package Classifence
 */

namespace Classifence;

use Classifence\Country\CountryDb;
use Classifence\Country\Updater;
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
		Stats\Stats::drop();
		delete_option( Options::OPTION );
		delete_option( Options::KEY_OPTION );
		delete_option( Connection::OPTION );
		delete_option( Connection::ISSUE_OPTION );
		delete_option( Options::TURNSTILE_SECRET_OPTION );
		delete_option( Protection\Turnstile::PROBLEM_OPTION );
		delete_option( Integrations\Elementor::CACHE_CLEARED_OPTION );
		delete_option( Reports\WeeklyReport::SENT_OPTION );
		delete_option( Reports\AttackAlert::SENT_OPTION );
		delete_transient( Reports\AttackAlert::CHECKED_TRANSIENT );
		delete_option( Reports\QuotaEmail::SENT_OPTION );
		delete_option( Admin\Setup::OPTION );
		delete_option( Admin\Setup::PROGRESS_OPTION );
		delete_metadata( 'user', 0, Admin\Setup::DISMISSED_META, '', true );
		delete_option( Admin\ReviewNotice::DONE_OPTION );
		delete_metadata( 'user', 0, Admin\ReviewNotice::LATER_META, '', true );
		delete_option( Routing\Profiles::OPTION );
		delete_option( Routing\Profiles::NOTIFIED_OPTION );
		delete_transient( Routing\Profiles::SOON_TRANSIENT );
		delete_transient( Plugin::DB_RETRY );
		delete_option( Consent::OPTION );
		( new Updater() )->remove();
		delete_option( Stats\Visitors::PAUSE_OPTION );
		// Remembered places and countries: transients under salted hashes.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transients of our own, by prefix, on uninstall.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_' . Stats\Visitors::CACHE_PREFIX ) . '%', $wpdb->esc_like( '_transient_timeout_' . Stats\Visitors::CACHE_PREFIX ) . '%', $wpdb->esc_like( '_transient_' . Country\Resolver::CACHE_PREFIX ) . '%', $wpdb->esc_like( '_transient_timeout_' . Country\Resolver::CACHE_PREFIX ) . '%' ) );
		$dir = CountryDb::default_dir();
		wp_delete_file( $dir . '/index.php' );
		if ( is_dir( $dir ) ) {
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- only an empty folder of our own; anything else left in it stays.
		}
		wp_clear_scheduled_hook( Updater::UPDATE_ACTION );
		wp_clear_scheduled_hook( Plugin::CRON_DAILY );
		wp_clear_scheduled_hook( Reports\AttackAlert::SEND_ACTION );
		wp_clear_scheduled_hook( Reports\QuotaEmail::CHECK_ACTION );
		wp_clear_scheduled_hook( Routing\Profiles::REFRESH_ACTION );
		return true;
	}
}
