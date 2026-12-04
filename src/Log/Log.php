<?php
/**
 * The activity log.
 *
 * @package Classifence
 */

namespace Classifence\Log;

use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;

defined( 'ABSPATH' ) || exit;

/**
 * Every submission the plugin stopped, or would have stopped in monitor mode,
 * with the reason. Kept for the days set in General (30 by default), then
 * deleted by the daily clean-up. Holds personal data (emails, addresses,
 * messages), so WordPress's privacy tools can export and erase it.
 */
class Log {

	const DB_VERSION        = '1';
	const DB_VERSION_OPTION = 'classifence_db_version';

	/**
	 * Characters of a message kept in the log.
	 */
	const EXCERPT_CHARS = 1000;

	/**
	 * Rows kept at most, whatever the retention: a flood of bots cannot fill
	 * the database.
	 */
	const MAX_ROWS = 100000;

	/**
	 * The table's name, with the site's prefix.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'classifence_log';
	}

	/**
	 * Create or update the table.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				area varchar(32) NOT NULL DEFAULT '',
				integration varchar(32) NOT NULL DEFAULT '',
				form_id varchar(64) NOT NULL DEFAULT '',
				action varchar(10) NOT NULL DEFAULT '',
				reason varchar(48) NOT NULL DEFAULT '',
				check_id varchar(48) NOT NULL DEFAULT '',
				monitored tinyint(1) NOT NULL DEFAULT 0,
				email varchar(254) NOT NULL DEFAULT '',
				ip varchar(45) NOT NULL DEFAULT '',
				subject varchar(255) NOT NULL DEFAULT '',
				excerpt text NOT NULL,
				details text NOT NULL,
				PRIMARY KEY  (id),
				KEY created_at (created_at),
				KEY email (email(100)),
				KEY reason (reason)
			) {$charset};"
		);
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Remove the table (uninstall only).
	 *
	 * @return void
	 */
	public static function drop() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing the plugin's own table on uninstall.
		delete_option( self::DB_VERSION_OPTION );
	}

	/**
	 * Record a decision.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @param Verdict    $verdict    The decision.
	 * @return void
	 */
	public static function record( Submission $submission, Verdict $verdict ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table.
			self::table(),
			array(
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
				'area'        => self::cut( $submission->area, 32 ),
				'integration' => self::cut( $submission->integration, 32 ),
				'form_id'     => self::cut( $submission->form_id, 64 ),
				'action'      => $verdict->action,
				'reason'      => self::cut( $verdict->reason, 48 ),
				'check_id'    => self::cut( $verdict->check, 48 ),
				'monitored'   => $verdict->monitored ? 1 : 0,
				'email'       => self::cut( $submission->email, 254 ),
				'ip'          => self::cut( $submission->ip, 45 ),
				'subject'     => self::cut( $submission->subject, 255 ),
				'excerpt'     => self::cut( $submission->message, self::EXCERPT_CHARS ),
				'details'     => (string) wp_json_encode( $verdict->details ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Delete entries older than the retention, and the oldest beyond MAX_ROWS.
	 *
	 * @param int $days Days to keep.
	 * @return void
	 */
	public static function purge( $days ) {
		global $wpdb;
		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, (int) $days ) * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $table, $cutoff ) );
		$newest_kept = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', $table, self::MAX_ROWS - 1 ) );
		if ( null !== $newest_kept ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id < %d', $table, (int) $newest_kept ) );
		}
		// phpcs:enable
	}

	/**
	 * Entries for an email address, newest first (privacy export).
	 *
	 * @param string $email  The address.
	 * @param int    $limit  Rows per page.
	 * @param int    $offset Rows to skip.
	 * @return array<int, array<string, mixed>>
	 */
	public static function for_email( $email, $limit, $offset ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY id DESC LIMIT %d OFFSET %d', self::table(), $email, $limit, $offset ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Delete every entry for an email address (privacy erasure).
	 *
	 * @param string $email The address.
	 * @return int Rows deleted.
	 */
	public static function erase_email( $email ) {
		global $wpdb;
		$deleted = $wpdb->delete( self::table(), array( 'email' => $email ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * Number of entries.
	 *
	 * @return int
	 */
	public static function count() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
	}

	/**
	 * Text cut to a number of characters.
	 *
	 * @param string $text  The text.
	 * @param int    $chars Characters to keep.
	 * @return string
	 */
	private static function cut( $text, $chars ) {
		$text = (string) $text;
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $chars ) : substr( $text, 0, $chars );
	}
}
