<?php
/**
 * Builds the country database from DB-IP Lite's CSV.
 *
 * @package Classifence
 */

namespace Classifence\Country;

use Classifence\Net\IpRange;

defined( 'ABSPATH' ) || exit;

/**
 * Reads dbip-country-lite-YYYY-MM.csv.gz (start,end,code per line, sorted)
 * as a stream and writes CountryDb's two files. Ranges that follow each
 * other with the same country are merged; unknown ranges (ZZ) are left out.
 * The new files replace the old ones only once both are complete, so a
 * failed build never leaves the site without a database.
 */
class Builder {

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are for the log and the settings page, which escapes them.

	/**
	 * Bytes gathered before each write: a few hundred writes for the whole
	 * database instead of hundreds of thousands, which matters on slow or
	 * network disks.
	 */
	const BUFFER_BYTES = 65536;

	/**
	 * Ranges each family must have at least: fewer means a broken download.
	 *
	 * @var int
	 */
	private $min_ranges;

	/**
	 * Bytes waiting to be written, by file.
	 *
	 * @var array<int, string>
	 */
	private $buffers = array();

	/**
	 * Create a builder.
	 *
	 * @param int $min_ranges Ranges each family must have at least.
	 */
	public function __construct( $min_ranges = 10000 ) {
		$this->min_ranges = max( 1, (int) $min_ranges );
	}

	/**
	 * Build the files in a folder from a CSV, gzipped or not.
	 *
	 * @param string $source The CSV file.
	 * @param string $dir    The folder for country-v4.bin and country-v6.bin.
	 * @return array{4: int, 6: int} Ranges written per family.
	 * @throws \RuntimeException When the source is unreadable or not DB-IP's CSV.
	 */
	public function build( $source, $dir ) {
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			throw new \RuntimeException( 'Cannot create the folder for the country database.' );
		}
		self::protect( $dir );
		$db  = new CountryDb( $dir );
		$in  = gzopen( $source, 'rb' );
		$out = array();
		if ( false === $in ) {
			throw new \RuntimeException( 'Cannot read the downloaded country file.' );
		}
		try {
			foreach ( array( 4, 6 ) as $family ) {
				$out[ $family ] = $this->open( $db->path( $family ) . '.tmp' );
			}
			$counts = $this->convert( $in, $out );
		} catch ( \Throwable $e ) {
			$this->close_all( $out );
			gzclose( $in );
			foreach ( array( 4, 6 ) as $family ) {
				wp_delete_file( $db->path( $family ) . '.tmp' );
			}
			throw new \RuntimeException( $e->getMessage(), 0, $e );
		}
		gzclose( $in );
		foreach ( array( 4, 6 ) as $family ) {
			$this->finish( $out[ $family ], $counts[ $family ] );
		}
		foreach ( array( 4, 6 ) as $family ) {
			if ( ! rename( $db->path( $family ) . '.tmp', $db->path( $family ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- an atomic replace in our own folder.
				throw new \RuntimeException( 'Cannot replace the country database files.' );
			}
		}
		return $counts;
	}

	/**
	 * Read every line and write the merged ranges.
	 *
	 * @param resource             $in  The CSV stream.
	 * @param array<int, resource> $out The files, by family.
	 * @return array{4: int, 6: int}
	 * @throws \RuntimeException On a line that is not start,end,code or out of order.
	 */
	private function convert( $in, array $out ) {
		$counts  = array(
			4 => 0,
			6 => 0,
		);
		$pending = array(
			4 => null,
			6 => null,
		);
		$last    = array(
			4 => '',
			6 => '',
		);
		$line_no = 0;
		while ( false !== ( $line = gzgets( $in, 512 ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			++$line_no;
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$parts = explode( ',', $line );
			if ( 3 !== count( $parts ) ) {
				throw new \RuntimeException( sprintf( 'Line %d of the country file is not start,end,country.', $line_no ) );
			}
			$start = IpRange::pack( $parts[0] );
			$end   = IpRange::pack( $parts[1] );
			$code  = strtoupper( trim( $parts[2], " \"\t" ) );
			if ( null === $start || null === $end || strlen( $start ) !== strlen( $end ) || strcmp( $start, $end ) > 0 || ! preg_match( '/^[A-Z]{2}$/', $code ) ) {
				throw new \RuntimeException( sprintf( 'Line %d of the country file is not a valid range.', $line_no ) );
			}
			$family = 4 === strlen( $start ) ? 4 : 6;
			if ( '' !== $last[ $family ] && strcmp( $start, $last[ $family ] ) <= 0 ) {
				throw new \RuntimeException( sprintf( 'Line %d of the country file is out of order.', $line_no ) );
			}
			$last[ $family ] = $end;
			if ( 'ZZ' === $code ) {
				continue;
			}
			$prev = $pending[ $family ];
			if ( null !== $prev && $prev[2] === $code && self::next( $prev[1] ) === $start ) {
				$pending[ $family ][1] = $end;
				continue;
			}
			if ( null !== $prev ) {
				$this->write( $out[ $family ], $prev );
				++$counts[ $family ];
			}
			$pending[ $family ] = array( $start, $end, $code );
		}//end while
		foreach ( array( 4, 6 ) as $family ) {
			if ( null !== $pending[ $family ] ) {
				$this->write( $out[ $family ], $pending[ $family ] );
				++$counts[ $family ];
			}
			if ( $counts[ $family ] < $this->min_ranges ) {
				throw new \RuntimeException( sprintf( 'The country file has only %1$d IPv%2$d ranges; it looks incomplete.', $counts[ $family ], $family ) );
			}
		}
		return $counts;
	}

	/**
	 * The address after an address, as bytes; null after the last one.
	 *
	 * @param string $packed The address as bytes.
	 * @return string|null
	 */
	public static function next( $packed ) {
		$bytes = $packed;
		for ( $i = strlen( $bytes ) - 1; $i >= 0; $i-- ) {
			$value = ord( $bytes[ $i ] );
			if ( $value < 255 ) {
				$bytes[ $i ] = chr( $value + 1 );
				return $bytes;
			}
			$bytes[ $i ] = "\0";
		}
		return null;
	}

	/**
	 * Open a file and leave room for the header.
	 *
	 * @param string $path The file.
	 * @return resource
	 * @throws \RuntimeException When it cannot be written.
	 */
	private function open( $path ) {
		$handle = fopen( $path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a binary file written in a stream; WP_Filesystem has no streaming writes.
		if ( false === $handle ) {
			throw new \RuntimeException( 'Cannot write the country database.' );
		}
		fwrite( $handle, str_repeat( "\0", CountryDb::HEADER_SIZE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		return $handle;
	}

	/**
	 * Write one range.
	 *
	 * @param resource                               $handle The file.
	 * @param array{0: string, 1: string, 2: string} $range Start, end, code.
	 * @return void
	 */
	private function write( $handle, array $range ) {
		$id                   = (int) $handle;
		$this->buffers[ $id ] = ( isset( $this->buffers[ $id ] ) ? $this->buffers[ $id ] : '' ) . $range[0] . $range[1] . $range[2];
		if ( strlen( $this->buffers[ $id ] ) >= self::BUFFER_BYTES ) {
			$this->flush( $handle );
		}
	}

	/**
	 * Write out what is buffered for a file.
	 *
	 * @param resource $handle The file.
	 * @return void
	 * @throws \RuntimeException When the disk refuses it.
	 */
	private function flush( $handle ) {
		$id = (int) $handle;
		if ( ! empty( $this->buffers[ $id ] ) ) {
			$written = fwrite( $handle, $this->buffers[ $id ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			if ( strlen( $this->buffers[ $id ] ) !== $written ) {
				throw new \RuntimeException( 'Cannot write the country database (is the disk full?).' );
			}
		}
		$this->buffers[ $id ] = '';
	}

	/**
	 * Write the header and close.
	 *
	 * @param resource $handle The file.
	 * @param int      $count  Ranges written.
	 * @return void
	 */
	private function finish( $handle, $count ) {
		$this->flush( $handle );
		fseek( $handle, 0 );
		fwrite( $handle, CountryDb::MAGIC . pack( 'N', $count ) . "\0\0\0\0" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/**
	 * Close whatever is open.
	 *
	 * @param array<int, resource> $handles The files.
	 * @return void
	 */
	private function close_all( array $handles ) {
		foreach ( $handles as $handle ) {
			if ( is_resource( $handle ) ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
	}

	/**
	 * Keep the folder from being listed by the web server.
	 *
	 * @param string $dir The folder.
	 * @return void
	 */
	private static function protect( $dir ) {
		$index = trailingslashit( $dir ) . 'index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}
}
