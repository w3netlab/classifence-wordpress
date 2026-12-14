<?php
/**
 * Keeps the country database up to date.
 *
 * @package Classifence
 */

namespace Classifence\Country;

use Classifence\Api\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches IP2Location's LITE DB1 country database from the Classifence API
 * (GET /v1/ip/country-database, with the site's key: IP2Location's own
 * download needs a token that cannot ship in a plugin) and keeps it in
 * uploads/classifence with its licence.
 *
 * Once a month the daily job asks GET /v1/ip/country-database/info, which is
 * free; only when the file's SHA-256 differs from the copy on the site is the
 * zip (about 2.2 MB) downloaded, checked against its ETag (the same SHA-256),
 * unpacked, checked again, and swapped in. Never a HEAD: the proxy in front of
 * the API turns it into a full download that counts against the API's limit
 * of a few downloads a key a day. A failure keeps the copy already there and
 * waits RETRY_HOURS. Nothing about the site's visitors is sent; only the key.
 *
 * Uses the IP2Location LITE database for IP geolocation
 * (https://www.ip2location.com), licensed under CC BY-SA 4.0.
 */
class Updater {

	const UPDATE_ACTION = 'classifence_country_update';

	/**
	 * Days between checks for a new file.
	 */
	const CHECK_DAYS = 30;

	/**
	 * Hours between attempts after a failure.
	 */
	const RETRY_HOURS = 20;

	/**
	 * The files kept from the zip, the database and its licence first.
	 */
	const KEPT = array( CountryDb::FILE, CountryDb::LICENSE, 'README_LITE.TXT' );

	/**
	 * The largest database file accepted from the zip (DB1 is about 12 MB).
	 */
	const MAX_FILE_BYTES = 64 * 1024 * 1024;

	/**
	 * The database folder.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * The API, or null without a key.
	 *
	 * @var Client|null
	 */
	private $client;

	/**
	 * Create an updater.
	 *
	 * @param string      $dir    The database folder; the site's by default.
	 * @param Client|null $client The API with the site's key; null without one.
	 */
	public function __construct( $dir = '', $client = null ) {
		$this->dir    = '' === $dir ? CountryDb::default_dir() : rtrim( $dir, '/\\' );
		$this->client = $client;
	}

	/**
	 * Fetch the database in the background soon (a key was saved, or the
	 * plugin was updated), unless that is already planned.
	 *
	 * @return void
	 */
	public static function schedule_soon() {
		if ( ! wp_next_scheduled( self::UPDATE_ACTION ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::UPDATE_ACTION );
		}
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
	 * Whether it is time to ask: there is a key, and the file is missing or was
	 * last checked CHECK_DAYS ago, and no attempt failed in the last RETRY_HOURS.
	 *
	 * @param int $now A Unix time.
	 * @return bool
	 */
	public function due( $now ) {
		if ( null === $this->client ) {
			return false;
		}
		$meta    = CountryDb::meta();
		$checked = isset( $meta['checked_at'] ) ? (int) $meta['checked_at'] : 0;
		if ( $this->db()->available() && $now - $checked < self::CHECK_DAYS * DAY_IN_SECONDS ) {
			return false;
		}
		$last_try = isset( $meta['attempted_at'] ) ? (int) $meta['attempted_at'] : 0;
		return empty( $meta['error'] ) || $now - $last_try >= self::RETRY_HOURS * HOUR_IN_SECONDS;
	}

	/**
	 * Ask for the current file, and download it when it is new.
	 *
	 * @param int $now A Unix time.
	 * @return array<string, mixed> The new meta; its error is empty on success.
	 */
	public function update( $now ) {
		$meta                 = CountryDb::meta();
		$meta['attempted_at'] = $now;
		$fail                 = function ( $error ) use ( &$meta ) {
			$meta['error'] = $error;
			update_option( CountryDb::META_OPTION, $meta, false );
			return $meta;
		};
		if ( null === $this->client ) {
			return $fail( 'no_key' );
		}
		$info = $this->client->country_database_info();
		if ( ! $info->ok() ) {
			return $fail( $info->error_code() );
		}
		$data   = $info->data();
		$latest = isset( $data['sha256'] ) && is_string( $data['sha256'] ) ? strtolower( $data['sha256'] ) : '';
		if ( ! preg_match( '/^[0-9a-f]{64}$/', $latest ) ) {
			return $fail( 'bad_headers' );
		}
		$available = $this->db()->available();
		if ( $available && isset( $meta['sha256'] ) && $meta['sha256'] === $latest ) {
			$meta['checked_at'] = $now;
			$meta['error']      = '';
			update_option( CountryDb::META_OPTION, $meta, false );
			return $meta;
		}
		// A monthly download and unpack, not a page: give a slow host time.
		// Only this request, which is the daily job or the owner's own
		// "Download now"; no visitor's page and no other setting changes.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- this one background download only, see above.
		}
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$zip  = wp_tempnam( 'classifence-db1.zip' );
		$got  = $this->client->country_database_download( $zip );
		$hash = '' === $got['error'] && is_readable( $zip ) ? (string) hash_file( 'sha256', $zip ) : '';
		if ( '' !== $got['error'] ) {
			wp_delete_file( $zip );
			return $fail( $got['error'] );
		}
		if ( ! hash_equals( $got['etag'], $hash ) ) {
			wp_delete_file( $zip );
			return $fail( 'checksum_mismatch' );
		}
		$files = self::unzip( $zip );
		wp_delete_file( $zip );
		if ( ! isset( $files[ CountryDb::FILE ], $files[ CountryDb::LICENSE ] ) ) {
			return $fail( 'incomplete_zip' );
		}
		$error = $this->install( $files );
		if ( '' !== $error ) {
			return $fail( $error );
		}
		$header = (array) $this->db()->header();
		$meta   = array(
			'release'       => $this->db()->release(),
			'sha256'        => $got['etag'],
			'bytes'         => strlen( $files[ CountryDb::FILE ] ),
			'ipv4_rows'     => isset( $header['v4_count'] ) ? (int) $header['v4_count'] : 0,
			'ipv6_rows'     => isset( $header['v6_count'] ) ? (int) $header['v6_count'] : 0,
			'downloaded_at' => $now,
			'checked_at'    => $now,
			'attempted_at'  => $now,
			'error'         => '',
		);
		update_option( CountryDb::META_OPTION, $meta, false );
		return $meta;
	}

	/**
	 * The files of the zip this plugin keeps, by name.
	 *
	 * @param string $zip The zip's path.
	 * @return array<string, string>
	 */
	public static function unzip( $zip ) {
		$out = array();
		if ( class_exists( 'ZipArchive' ) ) {
			$archive = new \ZipArchive();
			if ( true !== $archive->open( $zip ) ) {
				return $out;
			}
			foreach ( self::KEPT as $name ) {
				$stat = $archive->statName( $name );
				if ( is_array( $stat ) && $stat['size'] <= self::MAX_FILE_BYTES ) {
					$data = $archive->getFromName( $name );
					if ( is_string( $data ) ) {
						$out[ $name ] = $data;
					}
				}
			}
			$archive->close();
			return $out;
		}
		return self::unzip_without_extension( $zip );
	}

	/**
	 * The same for hosts without PHP's zip extension, with the zip library that
	 * comes with WordPress. Only the files in KEPT are read, into memory: nothing
	 * from the zip is written to disk here, whatever else it holds.
	 *
	 * @param string $zip The zip's path.
	 * @return array<string, string>
	 */
	public static function unzip_without_extension( $zip ) {
		$out = array();
		// Without zlib, PclZip would end the whole request.
		if ( ! function_exists( 'gzopen' ) ) {
			return $out;
		}
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$archive = new \PclZip( $zip );
		$entries = $archive->listContent();
		$names   = array();
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( in_array( $entry['stored_filename'], self::KEPT, true ) && $entry['size'] <= self::MAX_FILE_BYTES ) {
				$names[] = $entry['stored_filename'];
			}
		}
		if ( array() === $names ) {
			return $out;
		}
		$files = $archive->extract( PCLZIP_OPT_BY_NAME, $names, PCLZIP_OPT_EXTRACT_AS_STRING );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			if ( 'ok' === $file['status'] && in_array( $file['stored_filename'], $names, true ) && is_string( $file['content'] ) ) {
				$out[ $file['stored_filename'] ] = $file['content'];
			}
		}
		return $out;
	}

	/**
	 * Check the new database in a folder of its own, then move it, its licence
	 * and readme into place. The copy already there stays until this succeeds.
	 *
	 * @param array<string, string> $files The zip's files, by name.
	 * @return string An error code, or empty.
	 */
	private function install( array $files ) {
		$stage = $this->dir . '/.new';
		if ( ! wp_mkdir_p( $stage ) ) {
			return 'cannot_write';
		}
		self::protect( $this->dir );
		foreach ( $files as $name => $data ) {
			if ( ! self::write( $stage . '/' . $name, $data ) ) {
				$this->clear( $stage );
				return 'cannot_write';
			}
		}
		// Known answers: Google's DNS is somewhere, a private address nowhere.
		$fresh = new CountryDb( $stage );
		if ( ! $fresh->available() || '' === $fresh->lookup( '8.8.8.8' ) || '' !== $fresh->lookup( '10.0.0.1' ) ) {
			$this->clear( $stage );
			return 'not_a_country_database';
		}
		foreach ( array_keys( $files ) as $name ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- an atomic replace in our own folder.
			if ( ! rename( $stage . '/' . $name, $this->dir . '/' . $name ) ) {
				$this->clear( $stage );
				return 'cannot_write';
			}
		}
		$this->clear( $stage );
		return '';
	}

	/**
	 * Write a file whole.
	 *
	 * @param string $path The path.
	 * @param string $data The bytes.
	 * @return bool
	 */
	private static function write( $path, $data ) {
		$handle = fopen( $path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- our own folder in uploads.
		if ( false === $handle ) {
			return false;
		}
		$written = fwrite( $handle, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return strlen( $data ) === $written;
	}

	/**
	 * Delete a staging folder.
	 *
	 * @param string $stage The folder.
	 * @return void
	 */
	private function clear( $stage ) {
		foreach ( (array) glob( $stage . '/*' ) as $file ) {
			wp_delete_file( (string) $file );
		}
		@rmdir( $stage ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- gone or not, nothing to do.
	}

	/**
	 * Keep the folder from being listed by the web server.
	 *
	 * @param string $dir The folder.
	 * @return void
	 */
	private static function protect( $dir ) {
		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			self::write( $index, "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * Delete the files and what is known about them, and the files of the
	 * DB-IP database the plugin kept before 0.13.0.
	 *
	 * @return void
	 */
	public function remove() {
		foreach ( array_merge( self::KEPT, self::LEGACY ) as $name ) {
			wp_delete_file( $this->dir . '/' . $name );
		}
		$this->clear( $this->dir . '/.new' );
		delete_option( CountryDb::META_OPTION );
	}

	/**
	 * The DB-IP files of 0.12 and earlier.
	 */
	const LEGACY = array( 'country-v4.bin', 'country-v6.bin', 'country-v4.bin.tmp', 'country-v6.bin.tmp' );

	/**
	 * Delete the DB-IP files of 0.12 and earlier, and their meta, once.
	 *
	 * @return bool Whether there was anything to delete.
	 */
	public function remove_legacy() {
		$meta  = CountryDb::meta();
		$found = isset( $meta['ipv4_ranges'] ) || isset( $meta['built_at'] );
		foreach ( self::LEGACY as $name ) {
			if ( file_exists( $this->dir . '/' . $name ) ) {
				wp_delete_file( $this->dir . '/' . $name );
				$found = true;
			}
		}
		if ( isset( $meta['ipv4_ranges'] ) || isset( $meta['built_at'] ) ) {
			delete_option( CountryDb::META_OPTION );
		}
		return $found;
	}
}
