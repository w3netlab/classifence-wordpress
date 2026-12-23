<?php
/**
 * Daily statistics: what was checked and what happened to it.
 *
 * @package Classifence
 */

namespace Classifence\Stats;

use Classifence\Country\CountryDb;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;

defined( 'ABSPATH' ) || exit;

/**
 * Counts behind the Dashboard, kept on the site, with no personal data: no
 * email address, IP address or message text, only how many submissions each
 * form had per day and what happened to them (let through, refused, spam,
 * held, or only logged in monitor mode) and why. Because nothing in them
 * identifies a visitor, they are kept far longer than the activity log
 * (13 months by default).
 *
 * Two tables:
 * - {prefix}classifence_stats: day, area, integration, form, outcome,
 *   reason => hits. One row per combination; each submission adds 1 with one
 *   INSERT ... ON DUPLICATE KEY UPDATE.
 * - {prefix}classifence_stats_dims: day, dimension, value => hits, for the
 *   insights: the country of stopped visitors (from the site's own country
 *   database, never an outside lookup), the domain of refused disposable or
 *   undeliverable addresses, the team and language smart routing found, and
 *   the country, region and city of submissions let through (Visitors).
 *
 * Days are the site's own days (its time zone). Counting never fails a
 * visitor's request: errors are swallowed.
 */
class Stats {

	const DB_VERSION        = '3';
	const DB_VERSION_OPTION = 'classifence_stats_db_version';

	/**
	 * The first day counted, Y-m-d, so the Dashboard can say "since".
	 */
	const SINCE_OPTION = 'classifence_stats_since';

	const ALLOWED   = 'allowed';
	const BLOCKED   = 'blocked';
	const SPAM      = 'spam';
	const HELD      = 'held';
	const MONITORED = 'monitored';

	/**
	 * The dimensions counted, and the longest value kept for each.
	 */
	const DIMENSIONS = array(
		'country'         => 2,
		'domain'          => 100,
		'team'            => 40,
		'language'        => 12,
		// Weekday (1 = Monday) and hour of a stop, "3-14": when attacks come.
		'when'            => 5,
		// Visitor insights (Visitors): where submissions let through came from.
		'visitor_country' => 2,
		'visitor_region'  => 100,
		'visitor_city'    => 191,
	);

	/**
	 * The main table's name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'classifence_stats';
	}

	/**
	 * The dimensions table's name.
	 *
	 * @return string
	 */
	public static function dims_table() {
		global $wpdb;
		return $wpdb->prefix . 'classifence_stats_dims';
	}

	/**
	 * Create or update both tables.
	 *
	 * A row is found by `entry_key`, the MD5 of the columns that make it
	 * (`key()`), not by an index over those columns: in utf8mb4 such an index
	 * would pass 767 bytes, the limit of older MySQL and MariaDB set-ups. Every
	 * index here stays under 200 bytes. The database version is remembered only
	 * when both tables are really there; otherwise the next page load tries again.
	 *
	 * @return bool Whether both tables are ready.
	 */
	public static function install() {
		global $wpdb;
		$table   = self::table();
		$dims    = self::dims_table();
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$suppress = $wpdb->suppress_errors( true );
		self::migrate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				entry_key char(32) NOT NULL DEFAULT '',
				day date NOT NULL,
				area varchar(32) NOT NULL DEFAULT '',
				integration varchar(32) NOT NULL DEFAULT '',
				form_id varchar(64) NOT NULL DEFAULT '',
				outcome varchar(12) NOT NULL DEFAULT '',
				reason varchar(48) NOT NULL DEFAULT '',
				hits int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY entry_key (entry_key),
				KEY day (day),
				KEY outcome_day (outcome,day)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$dims} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				entry_key char(32) NOT NULL DEFAULT '',
				day date NOT NULL,
				dimension varchar(16) NOT NULL DEFAULT '',
				value varchar(191) NOT NULL DEFAULT '',
				hits int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY entry_key (entry_key),
				KEY day (day),
				KEY dimension_day (dimension,day)
			) {$charset};"
		);
		$wpdb->suppress_errors( $suppress );
		if ( ! self::has_index( $table, 'entry_key' ) || ! self::has_index( $dims, 'entry_key' ) ) {
			return false;
		}
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
		if ( false === get_option( self::SINCE_OPTION ) ) {
			add_option( self::SINCE_OPTION, self::today(), '', false );
		}
		return true;
	}

	/**
	 * Bring tables made before version 3 to the `entry_key` layout: add the
	 * column, fill it for the rows already there (the same MD5 `key()` makes),
	 * and swap the old wide index for the new one. Rows stay as they are.
	 *
	 * @return void
	 */
	private static function migrate() {
		global $wpdb;
		$table = self::table();
		$dims  = self::dims_table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own tables, once, on upgrade.
		if ( self::has_index( $table, 'entry' ) ) {
			if ( ! self::has_column( $table, 'entry_key' ) ) {
				$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN entry_key char(32) NOT NULL DEFAULT '' AFTER id", $table ) );
			}
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET entry_key = MD5(CONCAT_WS(CHAR(31), day, area, integration, form_id, outcome, reason))', $table ) );
			// One statement: if it fails, the old index still keeps rows unique.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX entry, ADD UNIQUE KEY entry_key (entry_key)', $table ) );
		}
		if ( self::has_index( $dims, 'entry' ) ) {
			if ( ! self::has_column( $dims, 'entry_key' ) ) {
				$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN entry_key char(32) NOT NULL DEFAULT '' AFTER id", $dims ) );
			}
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET entry_key = MD5(CONCAT_WS(CHAR(31), day, dimension, value))', $dims ) );
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX entry, ADD UNIQUE KEY entry_key (entry_key)', $dims ) );
		}
		// phpcs:enable
	}

	/**
	 * Whether a table has an index (false when the table is missing).
	 *
	 * @param string $table The table.
	 * @param string $index The index's name.
	 * @return bool
	 */
	private static function has_index( $table, $index ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, read on install.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index ) );
		return is_array( $rows ) && array() !== $rows;
	}

	/**
	 * Whether a table has a column (false when the table is missing).
	 *
	 * @param string $table  The table.
	 * @param string $column The column.
	 * @return bool
	 */
	private static function has_column( $table, $column ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, read on install.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ) );
		return is_array( $rows ) && array() !== $rows;
	}

	/**
	 * The `entry_key` of a row: the MD5 of the columns that make it, joined by
	 * the unit separator (the same as MD5(CONCAT_WS(CHAR(31), ...)) in SQL).
	 *
	 * @param array<int, string> $parts The columns, in table order.
	 * @return string
	 */
	public static function key( array $parts ) {
		return md5( implode( "\x1f", $parts ) );
	}

	/**
	 * Remove both tables and their options (uninstall).
	 *
	 * @return void
	 */
	public static function drop() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own tables, on uninstall.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::dims_table() ) );
		// phpcs:enable
		delete_option( self::DB_VERSION_OPTION );
		delete_option( self::SINCE_OPTION );
	}

	/**
	 * Today, in the site's time zone.
	 *
	 * @param int $time A Unix time; now when 0.
	 * @return string Y-m-d.
	 */
	public static function today( $time = 0 ) {
		return (string) wp_date( 'Y-m-d', $time > 0 ? (int) $time : null );
	}

	/**
	 * The outcome a decision counts as.
	 *
	 * @param Verdict $verdict The decision (a stopping one keeps its action when monitored).
	 * @return string One of the outcome constants.
	 */
	public static function outcome( Verdict $verdict ) {
		if ( $verdict->monitored ) {
			return self::MONITORED;
		}
		switch ( $verdict->action ) {
			case Verdict::BLOCK:
				return self::BLOCKED;
			case Verdict::SPAM:
				return self::SPAM;
			case Verdict::HOLD:
				return self::HELD;
		}
		return self::ALLOWED;
	}

	/**
	 * Count one checked submission.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @param Verdict    $verdict    What happened: the stopping decision, or the allow.
	 * @param int        $time       A Unix time; now when 0.
	 * @return void
	 */
	public static function record( Submission $submission, Verdict $verdict, $time = 0 ) {
		if ( ! self::ready() ) {
			return;
		}
		$day     = self::today( $time );
		$outcome = self::outcome( $verdict );
		// An allow only matters for its reason when a rule decided it (the allowlist).
		$reason = mb_substr( (string) $verdict->reason, 0, 48 );
		self::add(
			$day,
			mb_substr( $submission->area, 0, 32 ),
			mb_substr( $submission->integration, 0, 32 ),
			mb_substr( $submission->form_id, 0, 64 ),
			$outcome,
			$reason
		);
		if ( self::ALLOWED === $outcome ) {
			return;
		}
		self::dimension( 'when', (string) wp_date( 'N-G', $time > 0 ? (int) $time : null ), $time );
		$country = isset( $verdict->details['country'] ) && is_string( $verdict->details['country'] ) ? $verdict->details['country'] : self::local_country( $submission->ip );
		if ( '' !== $country ) {
			self::dimension( 'country', $country, $time );
		}
		if ( in_array( $verdict->reason, array( 'disposable_email', 'undeliverable_email' ), true ) ) {
			$domain = isset( $verdict->details['domain'] ) && is_string( $verdict->details['domain'] ) && '' !== $verdict->details['domain'] ? $verdict->details['domain'] : $submission->email_domain();
			if ( '' !== $domain ) {
				self::dimension( 'domain', strtolower( $domain ), $time );
			}
		}
	}

	/**
	 * Count a value of a dimension (country, domain, team, language).
	 *
	 * @param string $dimension One of DIMENSIONS.
	 * @param string $value     The value.
	 * @param int    $time      A Unix time; now when 0.
	 * @return void
	 */
	public static function dimension( $dimension, $value, $time = 0 ) {
		if ( ! isset( self::DIMENSIONS[ $dimension ] ) || ! self::ready() ) {
			return;
		}
		$value = mb_substr( trim( (string) $value ), 0, self::DIMENSIONS[ $dimension ] );
		if ( '' === $value ) {
			return;
		}
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$day      = self::today( $time );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; one row per day and value.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (entry_key, day, dimension, value, hits) VALUES (%s, %s, %s, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1', self::dims_table(), self::key( array( $day, $dimension, $value ) ), $day, $dimension, $value ) );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Whether there is a database to count in (not in unit tests, or before
	 * WordPress has loaded it).
	 *
	 * @return bool
	 */
	private static function ready() {
		global $wpdb;
		return is_object( $wpdb ) && function_exists( 'wp_date' );
	}

	/**
	 * Add 1 to a row of the main table.
	 *
	 * @param string $day         Y-m-d.
	 * @param string $area        The area.
	 * @param string $integration The integration.
	 * @param string $form_id     The form.
	 * @param string $outcome     The outcome.
	 * @param string $reason      The reason.
	 * @return void
	 */
	private static function add( $day, $area, $integration, $form_id, $outcome, $reason ) {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; one row per day, form, outcome and reason.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (entry_key, day, area, integration, form_id, outcome, reason, hits) VALUES (%s, %s, %s, %s, %s, %s, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1', self::table(), self::key( array( $day, $area, $integration, $form_id, $outcome, $reason ) ), $day, $area, $integration, $form_id, $outcome, $reason ) );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * The country of an address from the site's own database, or empty when
	 * it is not downloaded: statistics never cause an outside lookup.
	 *
	 * @param string $ip The address.
	 * @return string
	 */
	private static function local_country( $ip ) {
		if ( '' === (string) $ip ) {
			return '';
		}
		$db = new CountryDb( CountryDb::default_dir() );
		return $db->available() ? (string) $db->lookup( (string) $ip ) : '';
	}

	/**
	 * Delete days older than the retention.
	 *
	 * @param int $months Months to keep.
	 * @param int $time   A Unix time; now when 0.
	 * @return void
	 */
	public static function purge( $months, $time = 0 ) {
		global $wpdb;
		$months = max( 1, (int) $months );
		$cutoff = strtotime( '-' . $months . ' months', $time > 0 ? (int) $time : time() );
		if ( false === $cutoff ) {
			return;
		}
		$before = self::today( $cutoff );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own tables.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', self::table(), $before ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', self::dims_table(), $before ) );
		// phpcs:enable
	}

	/**
	 * Hits per outcome between two days (inclusive).
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array<string, int> Outcome => hits, every outcome present.
	 */
	public static function totals( $from, $to ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT outcome, SUM(hits) AS n FROM %i WHERE day BETWEEN %s AND %s GROUP BY outcome', self::table(), $from, $to ), ARRAY_A );
		$out  = array_fill_keys( array( self::ALLOWED, self::BLOCKED, self::SPAM, self::HELD, self::MONITORED ), 0 );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['outcome'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Hits per day and outcome between two days, every day present.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array<string, array<string, int>> Y-m-d => outcome => hits.
	 */
	public static function by_day( $from, $to ) {
		global $wpdb;
		$out  = array();
		$day  = $from;
		$zero = array_fill_keys( array( self::ALLOWED, self::BLOCKED, self::SPAM, self::HELD, self::MONITORED ), 0 );
		for ( $i = 0; $day <= $to && $i < 400; $i++ ) {
			$out[ $day ] = $zero;
			$day         = gmdate( 'Y-m-d', (int) strtotime( $day . ' +1 day' ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT day, outcome, SUM(hits) AS n FROM %i WHERE day BETWEEN %s AND %s GROUP BY day, outcome', self::table(), $from, $to ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( isset( $out[ (string) $row['day'] ] ) ) {
				$out[ (string) $row['day'] ][ (string) $row['outcome'] ] = (int) $row['n'];
			}
		}
		return $out;
	}

	/**
	 * Stopped hits per reason (monitored ones included), most first.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array<string, int> Reason => hits.
	 */
	public static function by_reason( $from, $to ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT reason, SUM(hits) AS n FROM %i WHERE day BETWEEN %s AND %s AND outcome <> %s GROUP BY reason ORDER BY n DESC, reason', self::table(), $from, $to, self::ALLOWED ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['reason'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * What was stopped, or only logged in monitor mode, per area between two days.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array<string, array{stopped: int, monitored: int}> Area => hits; areas with neither are left out.
	 */
	public static function by_area( $from, $to ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT area, outcome, SUM(hits) AS n FROM %i WHERE day BETWEEN %s AND %s AND outcome <> %s GROUP BY area, outcome ORDER BY area, outcome', self::table(), $from, $to, self::ALLOWED ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$area = (string) $row['area'];
			if ( ! isset( $out[ $area ] ) ) {
				$out[ $area ] = array(
					'stopped'   => 0,
					'monitored' => 0,
				);
			}
			$out[ $area ][ self::MONITORED === $row['outcome'] ? 'monitored' : 'stopped' ] += (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Each form's checked and stopped hits, most checked first.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array<int, array{area: string, integration: string, form_id: string, checked: int, stopped: int}>
	 */
	public static function by_form( $from, $to ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT area, integration, form_id, SUM(hits) AS checked, SUM(CASE WHEN outcome IN (%s, %s, %s) THEN hits ELSE 0 END) AS stopped FROM %i WHERE day BETWEEN %s AND %s GROUP BY area, integration, form_id ORDER BY checked DESC, area, integration, form_id', self::BLOCKED, self::SPAM, self::HELD, self::table(), $from, $to ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'area'        => (string) $row['area'],
				'integration' => (string) $row['integration'],
				'form_id'     => (string) $row['form_id'],
				'checked'     => (int) $row['checked'],
				'stopped'     => (int) $row['stopped'],
			);
		}
		return $out;
	}

	/**
	 * The most frequent values of a dimension.
	 *
	 * @param string $dimension One of DIMENSIONS.
	 * @param string $from      Y-m-d.
	 * @param string $to        Y-m-d.
	 * @param int    $limit     Values at most.
	 * @return array<string, int> Value => hits.
	 */
	public static function top( $dimension, $from, $to, $limit = 10 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT value, SUM(hits) AS n FROM %i WHERE dimension = %s AND day BETWEEN %s AND %s GROUP BY value ORDER BY n DESC, value LIMIT %d', self::dims_table(), (string) $dimension, $from, $to, max( 1, (int) $limit ) ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['value'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * The first day counted.
	 *
	 * @return string Y-m-d, or empty before the tables exist.
	 */
	public static function since() {
		return (string) get_option( self::SINCE_OPTION, '' );
	}

	/**
	 * Every row of the main table between two days, oldest first (CSV).
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array<int, array{day: string, area: string, integration: string, form_id: string, outcome: string, reason: string, hits: int}>
	 */
	public static function rows( $from, $to ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT day, area, integration, form_id, outcome, reason, hits FROM %i WHERE day BETWEEN %s AND %s ORDER BY day, area, integration, form_id, outcome, reason', self::table(), $from, $to ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'day'         => (string) $row['day'],
				'area'        => (string) $row['area'],
				'integration' => (string) $row['integration'],
				'form_id'     => (string) $row['form_id'],
				'outcome'     => (string) $row['outcome'],
				'reason'      => (string) $row['reason'],
				'hits'        => (int) $row['hits'],
			);
		}
		return $out;
	}

	/**
	 * Stops per weekday and hour, every cell present.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array<int, array<int, int>> Weekday (1 = Monday … 7) => hour (0-23) => hits.
	 */
	public static function heatmap( $from, $to ) {
		$out = array();
		for ( $day = 1; $day <= 7; $day++ ) {
			$out[ $day ] = array_fill( 0, 24, 0 );
		}
		foreach ( self::top( 'when', $from, $to, 168 ) as $value => $hits ) {
			if ( preg_match( '/^([1-7])-(\d{1,2})$/', (string) $value, $m ) && (int) $m[2] < 24 ) {
				$out[ (int) $m[1] ][ (int) $m[2] ] += $hits;
			}
		}
		return $out;
	}
}
