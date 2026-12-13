<?php
/**
 * The daily statistics behind the Dashboard.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Log\Log;
use Classifence\Options;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Plugin;
use Classifence\Protection\Traps;
use Classifence\Stats\Stats;
use Classifence\Uninstaller;

/**
 * Counting, queries, retention, the pipeline's counting and uninstall.
 */
class StatsTest extends TestCase {

	public function set_up() {
		parent::set_up();
		global $wpdb;
		Stats::install();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test fixtures in the plugin's own tables.
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', Stats::table() ) );
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', Stats::dims_table() ) );
		// phpcs:enable
		update_option( Options::OPTION, Options::defaults() );
		Plugin::instance()->options()->flush();
	}

	/**
	 * A submission.
	 *
	 * @param array<string, mixed> $fields Over the defaults.
	 * @return Submission
	 */
	private function submission( array $fields = array() ) {
		return new Submission(
			array_merge(
				array(
					'area'        => 'form',
					'integration' => 'cf7',
					'form_id'     => '12',
					'email'       => 'visitor@example.com',
					'ip'          => '203.0.113.9',
				),
				$fields
			)
		);
	}

	public function test_install_creates_both_tables_and_remembers_the_first_day() {
		global $wpdb;
		$this->assertSame( Stats::table(), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Stats::table() ) ) );
		$this->assertSame( Stats::dims_table(), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Stats::dims_table() ) ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}$/', Stats::since() );
		$this->assertSame( Stats::DB_VERSION, get_option( Stats::DB_VERSION_OPTION ) );
	}

	public function test_every_index_fits_767_bytes_in_utf8mb4() {
		global $wpdb;
		Log::install();
		foreach ( array( Log::table(), Stats::table(), Stats::dims_table() ) as $table ) {
			$bytes = array();
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reading the plugin's own tables' layout.
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i', $table ), ARRAY_A ) as $column ) {
				$type = strtolower( (string) $column['Type'] );
				if ( preg_match( '/^(?:var)?char\((\d+)\)/', $type, $m ) ) {
					$bytes[ $column['Field'] ] = 4 * (int) $m[1];
				} elseif ( 0 === strpos( $type, 'bigint' ) || 0 === strpos( $type, 'datetime' ) ) {
					$bytes[ $column['Field'] ] = 8;
				} elseif ( 0 === strpos( $type, 'int' ) ) {
					$bytes[ $column['Field'] ] = 4;
				} elseif ( 0 === strpos( $type, 'date' ) ) {
					$bytes[ $column['Field'] ] = 3;
				} else {
					$bytes[ $column['Field'] ] = 1;
				}
			}
			$indexes = array();
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A ) as $part ) {
				$size = null === $part['Sub_part'] ? $bytes[ $part['Column_name'] ] : 4 * (int) $part['Sub_part'];
				$name = (string) $part['Key_name'];

				$indexes[ $name ] = ( isset( $indexes[ $name ] ) ? $indexes[ $name ] : 0 ) + $size;
			}
			// phpcs:enable
			$this->assertNotEmpty( $indexes, $table );
			foreach ( $indexes as $name => $size ) {
				$this->assertLessThanOrEqual( 767, $size, "{$table} index {$name}" );
			}
		}
	}

	/**
	 * Put the tables back in their version 2 layout (a wide unique index,
	 * no entry_key), with a row in each.
	 *
	 * @return void
	 */
	private function make_version_2_tables() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- test fixtures in the plugin's own tables.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX entry_key, DROP INDEX day, DROP COLUMN entry_key, ADD UNIQUE KEY entry (day,area,integration,form_id,outcome,reason)', Stats::table() ) );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX entry_key, DROP INDEX day, DROP COLUMN entry_key, ADD UNIQUE KEY entry (day,dimension,value)', Stats::dims_table() ) );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (day, area, integration, form_id, outcome, reason, hits) VALUES (%s, %s, %s, %s, %s, %s, 5)', Stats::table(), Stats::today(), 'form', 'cf7', '12', Stats::BLOCKED, 'honeypot' ) );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (day, dimension, value, hits) VALUES (%s, %s, %s, 3)', Stats::dims_table(), Stats::today(), 'visitor_city', 'CH|Zürich|Zürich' ) );
		// phpcs:enable
		update_option( Stats::DB_VERSION_OPTION, '2' );
		delete_transient( Plugin::DB_RETRY );
	}

	/**
	 * Hits in a table's rows, and how many rows.
	 *
	 * @param string $table The table.
	 * @return array{0: int, 1: int}
	 */
	private function hits_and_rows( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading the plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COALESCE(SUM(hits), 0) AS hits, COUNT(*) AS n FROM %i', $table ), ARRAY_A );
		return array( (int) $row['hits'], (int) $row['n'] );
	}

	public function test_an_update_from_version_2_keeps_the_counts() {
		$this->make_version_2_tables();
		ob_start();
		Plugin::instance()->maybe_upgrade();
		$this->assertSame( '', ob_get_clean(), 'The upgrade prints nothing.' );
		$this->assertSame( Stats::DB_VERSION, get_option( Stats::DB_VERSION_OPTION ) );

		// The same entries count on in the rows already there: the SQL and PHP keys match.
		Stats::record( $this->submission(), Verdict::block( 'honeypot', 'No.' ) );
		Stats::dimension( 'visitor_city', 'CH|Zürich|Zürich' );
		$this->assertSame( array( 6, 1 ), $this->hits_and_rows( Stats::table() ) );
		$this->assertSame( array( 'CH|Zürich|Zürich' => 4 ), Stats::top( 'visitor_city', Stats::today(), Stats::today() ) );
	}

	public function test_a_table_that_cannot_be_made_is_not_marked_current() {
		$this->make_version_2_tables();
		$refuse = static function ( $query ) {
			return preg_match( '/ADD UNIQUE KEY `?entry_key`?/i', (string) $query ) ? 'SELECT * FROM classifence_refused_for_the_test' : $query;
		};
		add_filter( 'query', $refuse );
		ob_start();
		Plugin::activate();
		$printed = ob_get_clean();
		remove_filter( 'query', $refuse );

		$this->assertSame( '', $printed, 'Activation prints nothing, even when the database refuses.' );
		$this->assertSame( '2', get_option( Stats::DB_VERSION_OPTION ), 'The version stays old, so it is tried again.' );
		$this->assertNotFalse( get_transient( Plugin::DB_RETRY ), 'Not on every page load: in an hour.' );
		Stats::record( $this->submission(), Verdict::block( 'honeypot', 'No.' ) );
		$this->assertSame( array( 6, 1 ), $this->hits_and_rows( Stats::table() ), 'Meanwhile the old index still keeps counting right.' );

		Plugin::instance()->maybe_upgrade();
		$this->assertSame( '2', get_option( Stats::DB_VERSION_OPTION ), 'Waits for the hour.' );
		delete_transient( Plugin::DB_RETRY );
		Plugin::instance()->maybe_upgrade();
		$this->assertSame( Stats::DB_VERSION, get_option( Stats::DB_VERSION_OPTION ) );
		$this->assertFalse( get_transient( Plugin::DB_RETRY ) );
		Stats::record( $this->submission(), Verdict::block( 'honeypot', 'No.' ) );
		$this->assertSame( array( 7, 1 ), $this->hits_and_rows( Stats::table() ) );
	}

	public function test_outcomes_are_counted_per_day_and_form() {
		$monitored            = Verdict::block( 'country', 'No.', array( 'country' => 'RU' ) );
		$monitored->monitored = true;
		for ( $i = 0; $i < 3; $i++ ) {
			Stats::record( $this->submission(), Verdict::allow() );
		}
		Stats::record( $this->submission(), Verdict::block( 'honeypot', 'No.' ) );
		Stats::record(
			$this->submission(
				array(
					'area'        => 'comment',
					'integration' => 'core',
					'form_id'     => '1',
				)
			),
			new Verdict( Verdict::SPAM, 'ai_spam' )
		);
		Stats::record( $this->submission(), $monitored );
		Stats::record( $this->submission(), Verdict::allow( 'allowlist' ) );

		$today = Stats::today();
		$this->assertSame(
			array(
				Stats::ALLOWED   => 4,
				Stats::BLOCKED   => 1,
				Stats::SPAM      => 1,
				Stats::HELD      => 0,
				Stats::MONITORED => 1,
			),
			Stats::totals( $today, $today )
		);
		$this->assertEquals(
			array(
				'honeypot' => 1,
				'ai_spam'  => 1,
				'country'  => 1,
			),
			array_intersect_key( Stats::by_reason( $today, $today ), array_flip( array( 'honeypot', 'ai_spam', 'country' ) ) )
		);
		$this->assertArrayNotHasKey( '', Stats::by_reason( $today, $today ), 'Allowed submissions are not a reason to stop.' );

		$forms = Stats::by_form( $today, $today );
		$this->assertSame( 'cf7', $forms[0]['integration'] );
		$this->assertSame( 6, $forms[0]['checked'] );
		$this->assertSame( 1, $forms[0]['stopped'], 'Monitored submissions were let through, so they are not counted as stopped.' );
		$this->assertSame( array( 'RU' => 1 ), Stats::top( 'country', $today, $today ) );
	}

	public function test_days_without_data_are_present_and_old_days_are_purged() {
		$long_ago = strtotime( '-14 months' );
		Stats::record( $this->submission(), Verdict::block( 'honeypot', 'No.' ), $long_ago );
		Stats::record( $this->submission(), Verdict::block( 'honeypot', 'No.' ) );
		$from = Stats::today( strtotime( '-6 days' ) );
		$days = Stats::by_day( $from, Stats::today() );
		$this->assertCount( 7, $days );
		$this->assertSame( 1, end( $days )[ Stats::BLOCKED ] );
		$this->assertSame( 0, reset( $days )[ Stats::BLOCKED ] );

		Stats::purge( 13 );
		$all = Stats::totals( '2000-01-01', Stats::today() );
		$this->assertSame( 1, $all[ Stats::BLOCKED ], 'Only the day older than 13 months is gone.' );
	}

	public function test_dimensions() {
		$today = Stats::today();
		Stats::record( $this->submission( array( 'email' => 'a@Mailinator.com' ) ), Verdict::block( 'disposable_email', 'No.' ) );
		Stats::record( $this->submission(), Verdict::block( 'undeliverable_email', 'No.', array( 'domain' => 'no-mx.example' ) ) );
		Stats::dimension( 'team', 'billing' );
		Stats::dimension( 'team', 'billing' );
		Stats::dimension( 'language', 'es' );
		Stats::dimension( 'unknown', 'x' );
		Stats::dimension( 'team', '   ' );
		$this->assertEquals(
			array(
				'mailinator.com' => 1,
				'no-mx.example'  => 1,
			),
			Stats::top( 'domain', $today, $today )
		);
		$this->assertSame( array( 'billing' => 2 ), Stats::top( 'team', $today, $today ) );
		$this->assertSame( array( 'es' => 1 ), Stats::top( 'language', $today, $today ) );
		$this->assertSame( array(), Stats::top( 'unknown', $today, $today ) );
	}

	public function test_the_plugin_counts_real_comments() {
		$server                    = $_SERVER;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REMOTE_ADDR']    = '198.51.100.' . wp_rand( 1, 254 );
		add_filter( 'comment_flood_filter', '__return_false' );
		$post    = self::factory()->post->create();
		$comment = static function ( $honeypot, $text ) use ( $post ) {
			$_POST = array(
				'comment_post_ID' => (string) $post,
				Traps::TIMESTAMP  => Traps::stamp( time() - 30 ),
				Traps::HONEYPOT   => $honeypot,
			);
			return wp_new_comment(
				array(
					'comment_post_ID'      => $post,
					'comment_author'       => 'A Reader',
					'comment_author_email' => 'reader@example.com',
					'comment_author_url'   => '',
					'comment_content'      => $text,
					'comment_type'         => 'comment',
				),
				true
			);
		};
		$comment( '', 'Thanks for the article.' );
		$comment( 'https://spam.example', 'Nice post' );
		$_POST   = array();
		$_SERVER = $server;
		remove_filter( 'comment_flood_filter', '__return_false' );

		$today  = Stats::today();
		$totals = Stats::totals( $today, $today );
		$this->assertSame( 1, $totals[ Stats::ALLOWED ], 'The clean comment is counted once, though WordPress checks it twice.' );
		$this->assertSame( 1, $totals[ Stats::SPAM ], 'The trapped comment is counted as spam, as it was kept.' );
	}

	public function test_retention_setting_and_uninstall() {
		$clean = Options::sanitize_fields( array( 'stats_retention_months' => '99' ), array( 'stats_retention_months' ) );
		$this->assertSame( 36, $clean['stats_retention_months'] );
		$this->assertSame( 13, Options::defaults()['stats_retention_months'] );

		global $wpdb;
		update_option( Options::OPTION, array_merge( Options::defaults(), array( 'delete_data_on_uninstall' => true ) ) );
		Uninstaller::run();
		$this->assertFalse( get_option( Stats::DB_VERSION_OPTION ), 'Tables are dropped (the test framework keeps real tables, so the options show it).' );
		$this->assertFalse( get_option( Stats::SINCE_OPTION ) );
		Plugin::activate();
		$this->assertSame( Stats::table(), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Stats::table() ) ) );
	}
}
