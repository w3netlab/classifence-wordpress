<?php
/**
 * The activity log.
 *
 * @package Classifence
 */

namespace Classifence\Log;

use Classifence\Country\CountryDb;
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
	 * Create or update the table. Its version is remembered only when the
	 * table is really there; otherwise the next page load tries again.
	 *
	 * @return bool Whether the table is ready.
	 */
	public static function install() {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$suppress = $wpdb->suppress_errors( true );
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
		$wpdb->suppress_errors( $suppress );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, read on install.
		$primary = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'PRIMARY' ) );
		if ( ! is_array( $primary ) || array() === $primary ) {
			return false;
		}
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
		return true;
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
		// The country from the site's own database, when no check found it.
		$details = $verdict->details;
		if ( ! isset( $details['country'] ) || ! is_string( $details['country'] ) || '' === $details['country'] ) {
			$country = ( new CountryDb( CountryDb::default_dir() ) )->lookup( $submission->ip );
			if ( '' !== $country ) {
				$details['country'] = $country;
			}
		}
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
				'details'     => (string) wp_json_encode( $details ),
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
	 * A page of entries, newest first, with the total that match.
	 *
	 * @param array<string, mixed> $filters reason, group (of reasons), area, monitored ('1' or '0'), search (in email, IP, subject, excerpt).
	 * @param int                  $per_page Rows per page.
	 * @param int                  $page     Page number, from 1.
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public static function query( array $filters, $per_page = 20, $page = 1 ) {
		global $wpdb;
		list( $reason, $grouped, $reasons, $area, $monitored, $like ) = self::filter_values( $filters );
		$table    = self::table();
		$per_page = max( 1, min( 500, (int) $per_page ) );
		$offset   = ( max( 1, (int) $page ) - 1 ) * $per_page;
		// Every filter is always in the SQL; an empty one is '' (or -1) and matches everything.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$where = array_merge( array( $table, $reason, $reason, $grouped ), $reasons, array( $area, $area, $monitored, $monitored, $like, $like, $like, $like, $like ) );
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE (%s = '' OR reason = %s) AND (%d = 0 OR reason IN (" . implode( ', ', array_fill( 0, count( $reasons ), '%s' ) ) . ")) AND (%s = '' OR area = %s) AND (%d < 0 OR monitored = %d) AND (%s = '' OR email LIKE %s OR ip LIKE %s OR subject LIKE %s OR excerpt LIKE %s)", $where ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE (%s = '' OR reason = %s) AND (%d = 0 OR reason IN (" . implode( ', ', array_fill( 0, count( $reasons ), '%s' ) ) . ")) AND (%s = '' OR area = %s) AND (%d < 0 OR monitored = %d) AND (%s = '' OR email LIKE %s OR ip LIKE %s OR subject LIKE %s OR excerpt LIKE %s) ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $where, array( $per_page, $offset ) ) ), ARRAY_A );
		// phpcs:enable
		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Entries matching filters, oldest first, in batches (CSV export).
	 *
	 * @param array<string, mixed> $filters  As for query().
	 * @param callable             $callback Called with each row.
	 * @return int Rows passed on.
	 */
	public static function each( array $filters, $callback ) {
		global $wpdb;
		list( $reason, $grouped, $reasons, $area, $monitored, $like ) = self::filter_values( $filters );
		$table = self::table();
		$after = 0;
		$count = 0;
		do {
			$values = array_merge( array( $table, $reason, $reason, $grouped ), $reasons, array( $area, $area, $monitored, $monitored, $like, $like, $like, $like, $like, $after ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; filters as in query().
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE (%s = '' OR reason = %s) AND (%d = 0 OR reason IN (" . implode( ', ', array_fill( 0, count( $reasons ), '%s' ) ) . ")) AND (%s = '' OR area = %s) AND (%d < 0 OR monitored = %d) AND (%s = '' OR email LIKE %s OR ip LIKE %s OR subject LIKE %s OR excerpt LIKE %s) AND id > %d ORDER BY id ASC LIMIT 500", $values ), ARRAY_A );
			$rows = is_array( $rows ) ? $rows : array();
			foreach ( $rows as $row ) {
				call_user_func( $callback, $row );
				$after = (int) $row['id'];
				++$count;
			}
			$batch = count( $rows );
		} while ( 500 === $batch );
		return $count;
	}

	/**
	 * Entries per reason since a time, and how many were monitored only.
	 *
	 * @param int $since A Unix time.
	 * @return array{reasons: array<string, int>, total: int, monitored: int}
	 */
	public static function counts_since( $since ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows      = $wpdb->get_results( $wpdb->prepare( 'SELECT reason, monitored, COUNT(*) AS n FROM %i WHERE created_at >= %s GROUP BY reason, monitored', self::table(), gmdate( 'Y-m-d H:i:s', (int) $since ) ), ARRAY_A );
		$out       = array();
		$total     = 0;
		$monitored = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$reason         = (string) $row['reason'];
			$out[ $reason ] = ( isset( $out[ $reason ] ) ? $out[ $reason ] : 0 ) + (int) $row['n'];
			$total         += (int) $row['n'];
			$monitored     += $row['monitored'] ? (int) $row['n'] : 0;
		}
		arsort( $out );
		return array(
			'reasons'   => $out,
			'total'     => $total,
			'monitored' => $monitored,
		);
	}

	/**
	 * Where entries since a time came from: per form and per country (as a check
	 * recorded it, else from the site's own country database), most first. Reads the newest 2,000 at most.
	 *
	 * @param int $since A Unix time.
	 * @return array{forms: array<string, int>, countries: array<string, int>} Form key (area|integration|form_id) => count, country code => count.
	 */
	public static function sources_since( $since ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows      = $wpdb->get_results( $wpdb->prepare( 'SELECT area, integration, form_id, ip, details FROM %i WHERE created_at >= %s ORDER BY id DESC LIMIT 2000', self::table(), gmdate( 'Y-m-d H:i:s', (int) $since ) ), ARRAY_A );
		$forms     = array();
		$countries = array();
		$db        = new CountryDb( CountryDb::default_dir() );
		$local     = $db->available();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$form           = $row['area'] . '|' . $row['integration'] . '|' . $row['form_id'];
			$forms[ $form ] = ( isset( $forms[ $form ] ) ? $forms[ $form ] : 0 ) + 1;
			$details        = json_decode( (string) $row['details'], true );
			$code           = is_array( $details ) && isset( $details['country'] ) && is_string( $details['country'] ) ? strtoupper( $details['country'] ) : '';
			if ( '' === $code && $local && '' !== (string) $row['ip'] ) {
				$code = strtoupper( (string) $db->lookup( (string) $row['ip'] ) );
			}
			if ( '' !== $code ) {
				$countries[ $code ] = ( isset( $countries[ $code ] ) ? $countries[ $code ] : 0 ) + 1;
			}
		}
		arsort( $forms );
		arsort( $countries );
		return array(
			'forms'     => $forms,
			'countries' => $countries,
		);
	}

	/**
	 * One entry.
	 *
	 * @param int $id The entry's ID.
	 * @return array<string, mixed>|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Delete entries.
	 *
	 * @param int[] $ids The entries' IDs.
	 * @return int Rows deleted.
	 */
	public static function delete( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return 0;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; $placeholders holds only %d.
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ({$placeholders})", array_merge( array( self::table() ), $ids ) ) );
	}

	/**
	 * Delete every entry.
	 *
	 * @return void
	 */
	public static function clear() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
	}

	/**
	 * The filters' values for the queries' placeholders. An empty filter is ''
	 * (or -1 for monitored), which turns its condition off.
	 *
	 * @param array<string, mixed> $filters As for query().
	 * @return array{0: string, 1: int, 2: non-empty-array<int, string>, 3: string, 4: int, 5: string} reason, whether a group applies (1) or not (0), its reasons for IN () (never empty), area, monitored, search LIKE pattern.
	 */
	private static function filter_values( array $filters ) {
		global $wpdb;
		$text      = static function ( $key ) use ( $filters ) {
			return isset( $filters[ $key ] ) && is_string( $filters[ $key ] ) ? trim( $filters[ $key ] ) : '';
		};
		$monitored = isset( $filters['monitored'] ) && in_array( (string) $filters['monitored'], array( '0', '1' ), true ) ? (int) $filters['monitored'] : -1;
		$search    = $text( 'search' );
		$like      = '' === $search ? '' : '%' . $wpdb->esc_like( $search ) . '%';
		$reasons   = Reasons::in_group( $text( 'group' ) );
		// IN () needs at least one value; with no group it is not applied.
		$grouped = array() === $reasons ? 0 : 1;
		return array( $text( 'reason' ), $grouped, array() === $reasons ? array( '' ) : $reasons, $text( 'area' ), $monitored, $like );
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
