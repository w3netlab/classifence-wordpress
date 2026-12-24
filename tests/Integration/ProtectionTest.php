<?php
/**
 * P2's local protection on a real site.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\ProtectionTabs;
use Classifence\Admin\SettingsPage;
use Classifence\Api\Client;
use Classifence\Country\CountryDb;
use Classifence\Country\Updater;
use Classifence\Log\Log;
use Classifence\Options;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Plugin;
use Classifence\Protection\LoginLockout;
use Classifence\Protection\Turnstile;
use Classifence\Tests\Fixtures\Db1Bin;
use Classifence\Uninstaller;

/**
 * Login lockout, the country rule end to end, the download, the tabs and
 * Turnstile's key test. Every HTTP request is answered by the test.
 */
class ProtectionTest extends TestCase {

	/**
	 * $_SERVER before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $server = array();

	public function set_up() {
		parent::set_up();
		$this->server           = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
		delete_option( Options::TURNSTILE_SECRET_OPTION );
	}

	public function tear_down() {
		$_SERVER = $this->server;
		( new Updater() )->remove();
		parent::tear_down();
	}

	/**
	 * Save settings as the settings page would.
	 *
	 * @param array<string, mixed> $values Settings.
	 * @return void
	 */
	private function settings( array $values ) {
		update_option( Options::OPTION, array_merge( Options::defaults(), $values ) );
		Plugin::instance()->options()->flush();
	}

	/**
	 * The log's rows.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function log_rows() {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . Log::table() . ' ORDER BY id', ARRAY_A );
	}

	public function test_the_checks_run_cheapest_first() {
		$this->assertSame(
			array( 'allowlist', 'rate_limit', 'traps', 'country', 'lists', 'content', 'turnstile', 'classifence', 'direct_post' ),
			Plugin::instance()->pipeline()->check_ids()
		);
	}

	public function test_country_rules_work_without_an_account_with_ip2locations_own_file() {
		delete_option( Options::KEY_OPTION );
		delete_option( CountryDb::META_OPTION );
		\Classifence\Tests\Fixtures\Db1Bin::install( CountryDb::default_dir() );
		$this->settings(
			array(
				'country_mode'  => 'allow',
				'countries'     => array( 'IN' ),
				'country_areas' => array( 'form' ),
			)
		);
		$send = static function ( $ip ) {
			return Plugin::instance()->pipeline()->run(
				new \Classifence\Pipeline\Submission(
					array(
						'area'        => 'form',
						'integration' => 'custom',
						'ip'          => $ip,
						'message'     => 'Hello',
					)
				)
			);
		};
		$this->assertSame( 'country', $send( '8.8.8.8' )->reason );
		$this->assertFalse( $send( '49.36.1.1' )->stops(), 'The chosen country is accepted.' );
		Plugin::instance()->daily();
		$this->assertTrue( ( new CountryDb( CountryDb::default_dir() ) )->available(), 'The daily job leaves the file alone.' );
		$this->assertSame( array(), $this->requests, 'Nothing is asked of the API.' );

		$this->as_admin();
		ob_start();
		( new ProtectionTabs( Plugin::instance()->options() ) )->render_countries();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'is in place, so country rules work', $html );
		( new Updater() )->remove();
		ob_start();
		( new ProtectionTabs( Plugin::instance()->options() ) )->render_countries();
		$this->assertStringContainsString( 'put IP2LOCATION-LITE-DB1.IPV6.BIN in wp-content/uploads/classifence', (string) ob_get_clean() );
	}

	public function test_failed_logins_lock_the_address_out_even_with_the_right_password() {
		$this->settings( array( 'login_max_failures' => 3 ) );
		self::factory()->user->create(
			array(
				'user_login' => 'editor1',
				'user_pass'  => 'right-password-fixture',
			)
		);
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertWPError( wp_authenticate( 'editor1', 'wrong' ) );
		}
		$locked = wp_authenticate( 'editor1', 'right-password-fixture' );
		$this->assertWPError( $locked );
		$this->assertSame( LoginLockout::ERROR_CODE, $locked->get_error_code() );
		$this->assertStringContainsString( '30 minutes', $locked->get_error_message() );

		$rows = $this->log_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'login_lockout', $rows[0]['reason'] );
		$this->assertSame( 'editor1', json_decode( $rows[0]['details'], true )['username'] );
		$this->assertSame( '203.0.113.50', $rows[0]['ip'] );

		// Another address is not locked out.
		$_SERVER['REMOTE_ADDR'] = '203.0.113.51';
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( 'editor1', 'right-password-fixture' ) );
	}

	public function test_an_ipv6_network_is_locked_out_as_one_address() {
		$this->settings( array( 'login_max_failures' => 3 ) );
		self::factory()->user->create(
			array(
				'user_login' => 'editor6',
				'user_pass'  => 'right-password-fixture',
			)
		);
		foreach ( array( '2001:db8:1:2::1', '2001:db8:1:2::2', '2001:db8:1:2:3:4:5:6' ) as $ip ) {
			$_SERVER['REMOTE_ADDR'] = $ip;
			$this->assertWPError( wp_authenticate( 'editor6', 'wrong' ) );
		}
		$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2::ffff';
		$this->assertSame( LoginLockout::ERROR_CODE, wp_authenticate( 'editor6', 'right-password-fixture' )->get_error_code() );
		$rows = $this->log_rows();
		$this->assertSame( '2001:db8:1:2:3:4:5:6', $rows[0]['ip'], 'The log keeps the address itself.' );

		$_SERVER['REMOTE_ADDR'] = '2001:db8:1:3::1';
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( 'editor6', 'right-password-fixture' ), 'The network next door is not locked out.' );
	}

	public function test_a_successful_login_clears_the_count() {
		$this->settings( array( 'login_max_failures' => 3 ) );
		self::factory()->user->create(
			array(
				'user_login' => 'author1',
				'user_pass'  => 'right-password-fixture',
			)
		);
		wp_authenticate( 'author1', 'wrong' );
		wp_authenticate( 'author1', 'wrong' );
		do_action( 'wp_login', 'author1', get_user_by( 'login', 'author1' ) );
		wp_authenticate( 'author1', 'wrong' );
		wp_authenticate( 'author1', 'wrong' );
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( 'author1', 'right-password-fixture' ) );
	}

	public function test_monitor_mode_and_the_allowlist_never_lock_anyone_out() {
		self::factory()->user->create(
			array(
				'user_login' => 'admin2',
				'user_pass'  => 'right-password-fixture',
			)
		);
		$this->settings(
			array(
				'login_max_failures' => 2,
				'monitor_mode'       => true,
			)
		);
		wp_authenticate( 'admin2', 'wrong' );
		wp_authenticate( 'admin2', 'wrong' );
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( 'admin2', 'right-password-fixture' ) );
		$this->assertSame( '1', (string) $this->log_rows()[0]['monitored'] );

		$this->settings(
			array(
				'login_max_failures' => 2,
				'allowed_ips'        => '203.0.113.0/24',
			)
		);
		wp_authenticate( 'admin2', 'wrong' );
		wp_authenticate( 'admin2', 'wrong' );
		wp_authenticate( 'admin2', 'wrong' );
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( 'admin2', 'right-password-fixture' ) );
	}

	/**
	 * The zip the fake API hands out at /v1/ip/country-database.
	 *
	 * @var string
	 */
	private $country_zip = '';

	/**
	 * Answer /v1/ip/country-database with the DB1 fixture: HEAD with the
	 * headers, GET written where WordPress streams it.
	 *
	 * @param false|array<string, mixed> $pre  Short-circuit value.
	 * @param array<string, mixed>       $args Request arguments.
	 * @param string                     $url  URL.
	 * @return array<string, mixed>
	 */
	public function fake_http( $pre, $args, $url ) {
		if ( false !== strpos( $url, '/v1/ip/country-database' ) ) {
			$zip              = '' === $this->country_zip ? Db1Bin::zip() : $this->country_zip;
			$this->requests[] = array(
				'url'  => $url,
				'args' => $args,
			);
			if ( '/info' === substr( $url, -5 ) ) {
				return array(
					'headers'  => array(),
					'body'     => (string) wp_json_encode(
						array(
							'release'    => '2026-12-01',
							'sha256'     => hash( 'sha256', $zip ),
							'bytes'      => strlen( $zip ),
							'request_id' => 'req_fixture',
						)
					),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
			if ( ! empty( $args['filename'] ) ) {
				file_put_contents( $args['filename'], $zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- where WordPress streams the download.
			}
			return array(
				'headers'  => array(
					'etag'           => '"' . hash( 'sha256', $zip ) . '"',
					'x-data-release' => '2026-12-01',
				),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => isset( $args['filename'] ) ? $args['filename'] : null,
			);
		}
		return parent::fake_http( $pre, $args, $url );
	}

	/**
	 * An updater for the site's folder, with a fixture key.
	 *
	 * @return Updater
	 */
	private function updater() {
		return new Updater( '', new Client( 'clf_live_fixture' ) );
	}

	public function test_the_country_database_downloads_and_the_rule_blocks_end_to_end() {
		$meta = $this->updater()->update( time() );
		$this->assertSame( '', $meta['error'] );
		$this->assertSame( '2026-12-01', $meta['release'] );
		// The free check, then the file; never a HEAD.
		$this->assertSame( array( 'GET', 'GET' ), wp_list_pluck( wp_list_pluck( $this->requests, 'args' ), 'method' ) );
		$this->assertStringEndsWith( '/v1/ip/country-database/info', $this->requests[0]['url'] );
		$this->assertStringEndsWith( '/v1/ip/country-database', $this->requests[1]['url'] );
		$this->assertTrue( ( new CountryDb( CountryDb::default_dir() ) )->available() );
		$this->assertFileExists( CountryDb::default_dir() . '/index.php' );
		$this->assertFileExists( CountryDb::default_dir() . '/' . CountryDb::LICENSE );

		$this->settings(
			array(
				'country_mode' => 'allow',
				'countries'    => array( 'IN' ),
			)
		);
		$usa     = new Submission(
			array(
				'area'  => 'form',
				'ip'    => '8.8.8.8',
				'email' => 'someone@example.com',
			)
		);
		$verdict = Plugin::instance()->pipeline()->run( $usa );
		$this->assertSame( Verdict::BLOCK, $verdict->action );
		$this->assertSame( 'country', $verdict->reason );
		$this->assertSame( array( 'country' => 'US' ), json_decode( $this->log_rows()[0]['details'], true ) );

		$india = new Submission(
			array(
				'area' => 'form',
				'ip'   => '49.36.0.9',
			)
		);
		$this->assertSame( Verdict::ALLOW, Plugin::instance()->pipeline()->run( $india )->action );
	}

	public function test_switching_country_rules_on_schedules_the_download_with_a_key() {
		wp_clear_scheduled_hook( Updater::UPDATE_ACTION );
		( new ProtectionTabs( Plugin::instance()->options() ) )->register();
		$this->settings( array( 'country_mode' => 'allow' ) );
		$this->assertFalse( wp_next_scheduled( Updater::UPDATE_ACTION ), 'no key, nothing to fetch with' );
		update_option( Options::KEY_OPTION, 'clf_live_fixture', false );
		Plugin::instance()->options()->flush();
		$this->settings( array( 'country_mode' => 'block' ) );
		$this->assertIsInt( wp_next_scheduled( Updater::UPDATE_ACTION ) );
		wp_clear_scheduled_hook( Updater::UPDATE_ACTION );
		delete_option( Options::KEY_OPTION );
	}

	public function test_the_tabs_render_for_an_administrator() {
		$this->as_admin();
		$tabs = new ProtectionTabs( Plugin::instance()->options() );
		$tabs->register();
		$page = new SettingsPage( Plugin::instance()->options() );
		$want = array(
			'protection' => array( '[rate_limit_max]', '[login_max_failures]', '[traps_enabled]', '[bypass_users]' ),
			'countries'  => array( 'value="IN"', 'value="XK"', 'classifence-country-filter', 'comes with a Classifence API key', 'IP2Location LITE database', 'CC BY-SA 4.0' ),
			'rules'      => array( '[blocked_domains]', '[allowed_ips]', '[msg_country]', '[block_plus_alias]' ),
			'turnstile'  => array( '[turnstile_site_key]', 'classifence_turnstile_secret', 'Save both keys first' ),
		);
		foreach ( $want as $tab => $needles ) {
			$_GET['tab'] = $tab;
			ob_start();
			$page->render();
			$html = (string) ob_get_clean();
			foreach ( $needles as $needle ) {
				$this->assertStringContainsString( $needle, $html, "{$tab}: {$needle}" );
			}
			$this->assertStringContainsString( 'name="classifence_settings[_tab]" value="' . $tab . '"', $html );
		}
		unset( $_GET['tab'] );
		remove_all_filters( 'classifence_settings_tabs' );
	}

	public function test_the_turnstile_secret_is_checked_kept_private_and_tested() {
		$this->as_admin();
		$tabs = new ProtectionTabs( Plugin::instance()->options() );
		$this->assertSame( 'secret_invalid', $tabs->save_secret( 'short' ) );
		$this->assertSame( 'secret_saved', $tabs->save_secret( ' 0x4AAAAAAAsecret-fixture ' ) );
		global $wpdb;
		$this->assertContains( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Options::TURNSTILE_SECRET_OPTION ) ), array( 'no', 'off' ) );

		$this->settings( array( 'turnstile_site_key' => '0x4AAAAAAAsite-fixture' ) );
		$this->assertTrue( ( new Turnstile( Plugin::instance()->options() ) )->configured() );

		$this->answer = array( 200, '{"success":true}' );
		$this->assertSame( 'turnstile_passed', $tabs->test_turnstile( 'token-fixture' ) );
		$this->assertSame( Turnstile::VERIFY_URL, end( $this->requests )['url'] );
		$this->assertSame( '0x4AAAAAAAsecret-fixture', end( $this->requests )['args']['body']['secret'] );

		$this->answer = array( 200, '{"success":false,"error-codes":["invalid-input-secret"]}' );
		$this->assertSame( 'turnstile_secret', $tabs->test_turnstile( 'token-fixture' ), 'A refused secret key is named.' );
		$this->assertSame( 'turnstile_missing', $tabs->test_turnstile( '' ) );
	}

	public function test_a_secret_cloudflare_no_longer_knows_lets_visitors_through_and_tells_the_owner() {
		$this->as_admin();
		update_option( Options::TURNSTILE_SECRET_OPTION, '0x4AAAAAAArotated-secret-fixture', false );
		$this->settings( array( 'turnstile_site_key' => '0x4AAAAAAAsite-fixture' ) );
		$options = Plugin::instance()->options();
		$check   = new \Classifence\Checks\TurnstileCheck( $options, new Turnstile( $options ) );
		$login   = new \Classifence\Pipeline\Submission(
			array(
				'area'   => 'login',
				'ip'     => '203.0.113.5',
				'tokens' => array( Turnstile::TOKEN => 'token-fixture' ),
			)
		);
		$health  = new \Classifence\Admin\SiteHealth( $options );
		$warned  = static function () use ( $options ) {
			return false !== strpos( (string) wp_json_encode( ( new \Classifence\Admin\DashboardPage( $options ) )->checklist() ), 'Cloudflare refuses the secret key' );
		};
		$this->assertArrayHasKey( 'classifence_turnstile', $health->add_tests( array( 'direct' => array() ) )['direct'] );
		$this->assertSame( 'good', $health->test_turnstile()['status'] );
		$this->assertFalse( $warned() );

		$this->answer = array( 200, '{"success":false,"error-codes":["invalid-input-secret"]}' );
		$this->assertNull( $check->inspect( $login ), 'The owner can still log in.' );
		$since = Turnstile::problem_since();
		$this->assertGreaterThan( 0, $since );
		Turnstile::record_problem( $since + 100 );
		$this->assertSame( $since, Turnstile::problem_since(), 'Written once.' );
		$this->assertSame( 'critical', $health->test_turnstile()['status'] );
		$this->assertStringContainsString( 'tab=turnstile', $health->test_turnstile()['actions'] );
		$this->assertTrue( $warned() );

		// A bot without any check is still refused.
		$bare = new \Classifence\Pipeline\Submission( array( 'area' => 'login' ) );
		$this->assertSame( 'turnstile_missing', $check->inspect( $bare )->reason );

		// The next check that passes clears it, and so does a new secret key.
		$this->answer = array( 200, '{"success":true}' );
		$this->assertNull( $check->inspect( $login ) );
		$this->assertSame( 0, Turnstile::problem_since() );
		Turnstile::record_problem( time() );
		$this->assertSame( 'secret_saved', ( new ProtectionTabs( $options ) )->save_secret( '0x4AAAAAAAnew-secret-fixture' ) );
		$this->assertSame( 0, Turnstile::problem_since() );

		delete_option( Options::TURNSTILE_SECRET_OPTION );
		$this->assertArrayNotHasKey( 'classifence_turnstile', $health->add_tests( array( 'direct' => array() ) )['direct'], 'Optional: not judged until it is set up.' );
	}

	public function test_form_fields_hold_the_traps_and_the_widget_where_it_is_on() {
		update_option( Options::TURNSTILE_SECRET_OPTION, '0x4AAAAAAAsecret-fixture', false );
		$this->settings( array( 'turnstile_site_key' => '0x4AAAAAAAsite-fixture' ) );
		$html = Plugin::instance()->form_fields( 'comment' );
		$this->assertStringContainsString( 'name="classifence_hp"', $html );
		$this->assertStringContainsString( 'data-sitekey="0x4AAAAAAAsite-fixture"', $html );
		$this->assertTrue( wp_script_is( 'classifence-turnstile', 'enqueued' ) );

		// The lines that hold a form until the files have loaded: once, ahead of them.
		remove_action( 'wp_footer', 'the_block_template_skip_link' ); // Deprecated, and still hooked by WordPress.
		ob_start();
		do_action( 'wp_footer' );
		$footer = (string) ob_get_clean();
		$this->assertSame( 1, substr_count( $footer, 'window.classifenceTurnstileWaiting = ' ) );
		$this->assertLessThan( strpos( $footer, 'turnstile/v0/api.js' ), strpos( $footer, 'window.classifenceTurnstileWaiting = ' ) );

		// A form drawn in the footer itself (a popup), on a page with none before.
		$printed = new \ReflectionProperty( Turnstile::class, 'early_printed' );
		$printed->setAccessible( true );
		$printed->setValue( null, false );
		wp_deregister_script( 'classifence-turnstile-api' );
		Plugin::instance()->form_fields( 'comment' );
		Plugin::instance()->form_fields( 'comment' );
		$this->assertSame( 1, substr_count( implode( '', (array) wp_scripts()->get_data( 'classifence-turnstile-api', 'before' ) ), 'window.classifenceTurnstileWaiting = ' ) );

		$this->assertStringContainsString( 'data-action="login"', Plugin::instance()->form_fields( 'login' ), 'Login is in the default areas (0.16.0).' );

		$tokens = Plugin::request_tokens(
			array(
				'classifence_hp'        => '',
				'classifence_ts'        => '1800000000.abc',
				'cf-turnstile-response' => 'tok',
				'other'                 => 'ignored',
			)
		);
		$this->assertSame( array( 'classifence_hp', 'classifence_ts', 'cf-turnstile-response' ), array_keys( $tokens ) );
	}

	public function test_a_broken_download_never_becomes_the_database() {
		$this->country_zip = Db1Bin::zip( substr( Db1Bin::bytes(), 0, 5000 ) );
		$meta              = $this->updater()->update( time() );
		$this->assertSame( 'not_a_country_database', $meta['error'] );
		$this->assertFalse( ( new CountryDb( CountryDb::default_dir() ) )->available() );
	}

	public function test_without_the_zip_extension_only_the_expected_files_are_read() {
		$path = wp_tempnam( 'db1-test.zip' );
		file_put_contents( $path, Db1Bin::zip() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$expected = Updater::unzip( $path );
		$this->assertCount( 3, $expected );

		$zip = new \ZipArchive();
		$zip->open( $path );
		foreach ( array( 'evil.php', 'sub/evil.php', '../evil.php', 'sub/README_LITE.TXT' ) as $name ) {
			$zip->addFromString( $name, '<?php echo 1;' );
		}
		$zip->close();

		$dirs   = array( get_temp_dir(), dirname( rtrim( get_temp_dir(), '/' ) ), getcwd(), wp_upload_dir()['basedir'] );
		$before = array_map( 'scandir', $dirs );
		$files  = Updater::unzip_without_extension( $path );
		$this->assertSame( $before, array_map( 'scandir', $dirs ), 'Nothing is written to disk.' );
		ksort( $files );
		ksort( $expected );
		$this->assertSame( $expected, $files );

		file_put_contents( $path, 'not a zip' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( array(), Updater::unzip_without_extension( $path ) );
		wp_delete_file( $path );
	}

	public function test_uninstall_also_removes_the_secret_and_the_country_files() {
		$this->updater()->update( time() );
		$this->assertTrue( ( new CountryDb( CountryDb::default_dir() ) )->available() );
		update_option( Options::TURNSTILE_SECRET_OPTION, '0x4AAAAAAAsecret-fixture', false );
		update_option( Options::OPTION, array( 'delete_data_on_uninstall' => true ) );
		$this->assertTrue( Uninstaller::run() );
		$this->assertFalse( get_option( Options::TURNSTILE_SECRET_OPTION ) );
		$this->assertFalse( ( new CountryDb( CountryDb::default_dir() ) )->available() );
		$this->assertSame( array(), CountryDb::meta() );
		$this->assertDirectoryDoesNotExist( CountryDb::default_dir() );
		Log::install();
	}
}
