<?php
/**
 * Keeps the country database up to date.
 *
 * @package Classifence
 */

namespace Classifence\Country;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads DB-IP Lite's country file once a month (DB-IP publishes early in
 * the month; until then last month's is used) and builds the database from
 * it. Runs from the daily job only while country rules are on, so a site
 * that does not use them never downloads anything.
 *
 * IP Geolocation by DB-IP (https://db-ip.com), licensed under CC BY 4.0.
 */
class Updater {

	const URL           = 'https://download.db-ip.com/free/dbip-country-lite-%s.csv.gz';
	const UPDATE_ACTION = 'classifence_country_update';

	/**
	 * Hours between attempts after a failure.
	 */
	const RETRY_HOURS = 20;

	/**
	 * The database folder.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Downloads a URL to a temporary file: function ( string $url ): string|\WP_Error.
	 *
	 * @var callable
	 */
	private $fetch;

	/**
	 * Builds the files.
	 *
	 * @var Builder
	 */
	private $builder;

	/**
	 * Create an updater.
	 *
	 * @param string        $dir     The database folder; the site's by default.
	 * @param callable|null $fetch   The downloader; WordPress's download_url() by default.
	 * @param Builder|null  $builder The builder.
	 */
	public function __construct( $dir = '', $fetch = null, $builder = null ) {
		$this->dir   = '' === $dir ? CountryDb::default_dir() : $dir;
		$this->fetch = null === $fetch ? array( $this, 'download' ) : $fetch;
		/**
		 * The fewest ranges a real country file has per family; fewer means a
		 * broken download, which never replaces a working database.
		 *
		 * @param int $min Ranges.
		 */
		$this->builder = null === $builder ? new Builder( (int) apply_filters( 'classifence_country_min_ranges', 10000 ) ) : $builder;
	}

	/**
	 * The database this updater keeps.
	 *
	 * @return CountryDb
	 */
	public function db() {
		return new CountryDb( $this->dir );
	}

	/**
	 * The releases to try: this month's, then last month's.
	 *
	 * @param int $now A Unix time.
	 * @return string[] YYYY-MM.
	 */
	public static function months( $now ) {
		$year  = (int) gmdate( 'Y', $now );
		$month = (int) gmdate( 'n', $now );
		$last  = 1 === $month ? sprintf( '%04d-12', $year - 1 ) : sprintf( '%04d-%02d', $year, $month - 1 );
		return array( gmdate( 'Y-m', $now ), $last );
	}

	/**
	 * Whether it is time to try: the files are missing or older than this
	 * month's release, and no attempt failed in the last RETRY_HOURS.
	 *
	 * @param int $now A Unix time.
	 * @return bool
	 */
	public function due( $now ) {
		$meta = CountryDb::meta();
		if ( $this->db()->available() && isset( $meta['release'] ) && gmdate( 'Y-m', $now ) === $meta['release'] ) {
			return false;
		}
		$last_try = isset( $meta['attempted_at'] ) ? (int) $meta['attempted_at'] : 0;
		return $now - $last_try >= self::RETRY_HOURS * HOUR_IN_SECONDS;
	}

	/**
	 * Download and build this month's database, or last month's.
	 *
	 * @param int $now A Unix time.
	 * @return array<string, mixed> The new meta: ok, release, ranges, or the error.
	 */
	public function update( $now ) {
		// Downloading and building can outlast a page request's usual 30 s on a
		// slow host; the old files stay in use until the new ones are complete.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a monthly download and build, not a page.
		}
		$meta                 = CountryDb::meta();
		$meta['attempted_at'] = $now;
		$errors               = array();
		foreach ( self::months( $now ) as $month ) {
			// Already the newest release there is.
			if ( isset( $meta['release'] ) && $meta['release'] === $month && $this->db()->available() ) {
				break;
			}
			$url  = sprintf( self::URL, $month );
			$file = call_user_func( $this->fetch, $url );
			if ( ! is_string( $file ) ) {
				$errors[] = $month . ': ' . ( $file instanceof \WP_Error ? $file->get_error_message() : 'download failed' );
				continue;
			}
			try {
				$counts = $this->builder->build( $file, $this->dir );
			} catch ( \RuntimeException $e ) {
				$errors[] = $month . ': ' . $e->getMessage();
				wp_delete_file( $file );
				continue;
			}
			wp_delete_file( $file );
			$meta = array(
				'release'      => $month,
				'source'       => $url,
				'ipv4_ranges'  => $counts[4],
				'ipv6_ranges'  => $counts[6],
				'built_at'     => $now,
				'attempted_at' => $now,
				'error'        => '',
			);
			update_option( CountryDb::META_OPTION, $meta, false );
			return $meta;
		}//end foreach
		$meta['error'] = implode( '; ', $errors );
		update_option( CountryDb::META_OPTION, $meta, false );
		return $meta;
	}

	/**
	 * WordPress's downloader, with a two-minute limit.
	 *
	 * @param string $url The URL.
	 * @return string|\WP_Error A temporary file, or why not.
	 */
	public function download( $url ) {
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return download_url( $url, 120 );
	}

	/**
	 * Delete the files and what is known about them.
	 *
	 * @return void
	 */
	public function remove() {
		foreach ( array( 4, 6 ) as $family ) {
			wp_delete_file( $this->db()->path( $family ) );
		}
		delete_option( CountryDb::META_OPTION );
	}
}
