<?php
/**
 * The plugin.
 *
 * @package Classifence
 */

namespace Classifence;

// Before the imports: Plugin Check looks for this near the top of the file.
defined( 'ABSPATH' ) || exit;

use Classifence\Admin\Dashboard;
use Classifence\Admin\DashboardPage;
use Classifence\Admin\LogPage;
use Classifence\Admin\Menu;
use Classifence\Admin\ProtectionTabs;
use Classifence\Admin\ReviewNotice;
use Classifence\Admin\RoutingSettings;
use Classifence\Admin\SettingsPage;
use Classifence\Admin\Setup;
use Classifence\Admin\SiteHealth;
use Classifence\Admin\Tester;
use Classifence\Admin\ToolsTab;
use Classifence\Reports\AttackAlert;
use Classifence\Reports\ProfileNotice;
use Classifence\Reports\QuotaEmail;
use Classifence\Reports\WeeklyReport;
use Classifence\Api\Client;
use Classifence\Checks\AllowlistCheck;
use Classifence\Checks\ClassifenceCheck;
use Classifence\Checks\ContentCheck;
use Classifence\Checks\CountryCheck;
use Classifence\Checks\DirectPostCheck;
use Classifence\Checks\ListCheck;
use Classifence\Checks\RateLimitCheck;
use Classifence\Checks\TrapCheck;
use Classifence\Checks\TurnstileCheck;
use Classifence\Country\CountryDb;
use Classifence\Country\Resolver;
use Classifence\Country\Updater;
use Classifence\Integrations\Comments;
use Classifence\Integrations\ContactForm7;
use Classifence\Integrations\Elementor;
use Classifence\Integrations\FluentForms;
use Classifence\Integrations\Forminator;
use Classifence\Integrations\Login;
use Classifence\Integrations\LostPassword;
use Classifence\Integrations\Registration;
use Classifence\Integrations\WPForms;
use Classifence\Log\Log;
use Classifence\Net\ClientIp;
use Classifence\Pipeline\Check;
use Classifence\Pipeline\Pipeline;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Protection\LoginLockout;
use Classifence\Protection\Traps;
use Classifence\Protection\Turnstile;
use Classifence\Routing\Profiles;
use Classifence\Stats\Stats;
use Classifence\Stats\Visitors;

/**
 * Wires the plugin into WordPress and gives its parts what they need.
 */
class Plugin {

	const CRON_DAILY = 'classifence_daily';

	/**
	 * Set for an hour when a table could not be made, so a database that
	 * refuses it is not asked again on every page load.
	 */
	const DB_RETRY = 'classifence_db_retry';

	/**
	 * The one instance.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Whether boot() ran.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Create the plugin.
	 */
	private function __construct() {
		$this->options = new Options();
	}

	/**
	 * The one instance.
	 *
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register the plugin's hooks.
	 *
	 * @return void
	 */
	public function boot() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		add_action( 'plugins_loaded', array( $this, 'maybe_upgrade' ) );
		add_action( self::CRON_DAILY, array( $this, 'daily' ) );
		add_action( Updater::UPDATE_ACTION, array( $this, 'update_countries' ) );
		add_filter( 'classifence_checks', array( $this, 'default_checks' ), 5 );
		add_action( 'update_option_' . Options::OPTION, array( $this->options, 'flush' ) );
		add_action( 'add_option_' . Options::OPTION, array( $this->options, 'flush' ) );

		( new LoginLockout( $this->options, array( $this, 'client_ip' ) ) )->register();
		$integrations = array(
			new Comments( $this ),
			new Login( $this ),
			new Registration( $this ),
			new LostPassword( $this ),
			new ContactForm7( $this ),
			new WPForms( $this ),
			new Elementor( $this ),
			new FluentForms( $this ),
			new Forminator( $this ),
		);
		foreach ( $integrations as $integration ) {
			$integration->register();
		}
		( new Privacy() )->register();
		( new SiteHealth( $this->options ) )->register();
		( new AttackAlert( $this->options ) )->register();
		( new QuotaEmail( $this->options ) )->register();
		( new ProfileNotice( $this->options ) )->register();
		if ( is_admin() ) {
			( new Menu( $this->options ) )->register();
			( new DashboardPage( $this->options ) )->register();
			( new SettingsPage( $this->options ) )->register();
			( new ProtectionTabs( $this->options ) )->register();
			( new RoutingSettings( $this->options ) )->register();
			( new LogPage( $this->options ) )->register();
			( new ToolsTab( $this->options ) )->register();
			( new Tester( $this->options ) )->register();
			( new Setup( $this->options ) )->register();
			( new Dashboard( $this->options ) )->register();
			( new ReviewNotice( $this->options ) )->register();
		}
	}

	/**
	 * The settings.
	 *
	 * @return Options
	 */
	public function options() {
		return $this->options;
	}

	/**
	 * An API client with the site's key.
	 *
	 * @return Client
	 */
	public function client() {
		return new Client( $this->options->api_key() );
	}

	/**
	 * The visitor's address, as the proxy setting says to find it.
	 *
	 * @return string
	 */
	public function client_ip() {
		return ClientIp::resolve(
			$_SERVER, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ClientIp validates every address it returns.
			(string) $this->options->get( 'proxy_mode' ),
			(string) $this->options->get( 'proxy_header' ),
			$this->options->trusted_proxies(),
			(array) apply_filters( 'classifence_cloudflare_networks', ClientIp::CLOUDFLARE_NETWORKS )
		);
	}

	/**
	 * Turnstile, with the site's keys.
	 *
	 * @return Turnstile
	 */
	public function turnstile() {
		return new Turnstile( $this->options );
	}

	/**
	 * The fields every protected form adds: the traps, and Turnstile's widget
	 * when it is on for the area. Integrations print this inside the form.
	 *
	 * @param string $area      An area.
	 * @param string $action    Turnstile's action name.
	 * @param bool   $turnstile False when the form has its own Turnstile or CAPTCHA.
	 * @return string HTML.
	 */
	public function form_fields( $area, $action = '', $turnstile = true ) {
		$html = $this->options->get( 'traps_enabled' ) ? Traps::fields() : '';
		return $html . ( $turnstile ? $this->turnstile()->widget( $area, $action ) : '' );
	}

	/**
	 * The protection fields a form sent back, for a Submission's tokens.
	 *
	 * @param array<string, mixed> $post The posted values ($_POST).
	 * @return array<string, string>
	 */
	public static function request_tokens( array $post ) {
		return array_merge( Traps::tokens( $post ), Turnstile::tokens( $post ) );
	}

	/**
	 * The built-in checks, cheapest first: allowlist, rate limit, traps,
	 * country, lists, content, then Turnstile (it calls Cloudflare). Later
	 * steps add the Classifence API's checks after them.
	 *
	 * @param Check[] $checks Checks added before (none, normally).
	 * @return Check[]
	 */
	public function default_checks( $checks ) {
		$client = '' === $this->options->api_key() ? null : $this->client();
		$own    = array(
			new AllowlistCheck( $this->options ),
			new RateLimitCheck( $this->options ),
			new TrapCheck( $this->options ),
			new CountryCheck( $this->options, new Resolver( new CountryDb( CountryDb::default_dir() ), $client ) ),
			new ListCheck( $this->options ),
			new ContentCheck( $this->options ),
			new TurnstileCheck( $this->options, $this->turnstile() ),
			new ClassifenceCheck( $this->options, $client ),
			new DirectPostCheck( $this->options ),
		);
		return array_merge( $own, is_array( $checks ) ? $checks : array() );
	}

	/**
	 * Fetch the country database now (scheduled when a key is saved or the
	 * plugin is updated).
	 *
	 * @return void
	 */
	public function update_countries() {
		$this->updater()->update( time() );
	}

	/**
	 * The pipeline with every check, in order. Add or reorder checks with the
	 * classifence_checks filter.
	 *
	 * @return Pipeline
	 */
	public function pipeline() {
		/**
		 * The checks every submission goes through, in order.
		 *
		 * @param Check[] $checks The checks.
		 */
		$checks  = (array) apply_filters( 'classifence_checks', array() );
		$options = $this->options;
		return new Pipeline(
			$checks,
			$this->options->monitor_mode(),
			static function ( Submission $submission, Verdict $verdict ) {
				Log::record( $submission, $verdict );
				/**
				 * A submission was stopped, or would have been in monitor mode.
				 *
				 * @param Submission $submission What the visitor sent.
				 * @param Verdict    $verdict    The decision.
				 */
				do_action( 'classifence_stopped', $submission, $verdict );
			},
			static function ( Submission $submission, Verdict $verdict ) use ( $options ) {
				Stats::record( $submission, $verdict );
				Visitors::observe( $submission, $verdict, $options );
			}
		);
	}

	/**
	 * Create the table and the daily job when the plugin is activated.
	 *
	 * @return void
	 */
	public static function activate() {
		$log   = Log::install();
		$stats = Stats::install();
		if ( $log && $stats ) {
			delete_transient( self::DB_RETRY );
		} else {
			// A table could not be made: maybe_upgrade tries again in an hour.
			set_transient( self::DB_RETRY, 1, HOUR_IN_SECONDS );
		}
		if ( ! wp_next_scheduled( self::CRON_DAILY ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_DAILY );
		}
		// 0.13.0 replaced DB-IP's files with IP2Location's: delete the old ones.
		// Activation contacts no one (WordPress.org guideline 7): the country
		// database comes when a key is saved with consent, or from the daily job.
		( new Updater() )->remove_legacy();
	}

	/**
	 * Stop the daily job when the plugin is deactivated. Settings and the log
	 * stay until the plugin is deleted.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_DAILY );
		wp_clear_scheduled_hook( QuotaEmail::CHECK_ACTION );
		wp_clear_scheduled_hook( AttackAlert::SEND_ACTION );
		wp_clear_scheduled_hook( Profiles::REFRESH_ACTION );
	}

	/**
	 * Bring the table up to date after an update (activation does not run then).
	 *
	 * @return void
	 */
	public function maybe_upgrade() {
		if ( ( get_option( Log::DB_VERSION_OPTION ) !== Log::DB_VERSION || get_option( Stats::DB_VERSION_OPTION ) !== Stats::DB_VERSION ) && ! get_transient( self::DB_RETRY ) ) {
			self::activate();
		}
	}

	/**
	 * The daily job: delete log entries older than the retention, and check
	 * monthly for a new country database (with a key).
	 *
	 * @return void
	 */
	public function daily() {
		Log::purge( (int) $this->options->get( 'log_retention_days' ) );
		Stats::purge( (int) $this->options->get( 'stats_retention_months' ) );
		// This month's usage for the Connection tab, the dashboard box and the report.
		if ( '' !== $this->options->api_key() ) {
			Connection::refresh( $this->client() );
			// The profiles, to notice one that was deleted or left the plan.
			( new ProfileNotice( $this->options ) )->refresh();
			( new QuotaEmail( $this->options ) )->maybe_send( time() );
		}
		( new WeeklyReport( $this->options ) )->maybe_send( time() );
		$updater = $this->updater();
		if ( $updater->due( time() ) ) {
			$updater->update( time() );
		}
	}

	/**
	 * The country database's updater, with the site's key (none: it does nothing).
	 *
	 * @return Updater
	 */
	public function updater() {
		return new Updater( '', '' === $this->options->api_key() ? null : $this->client() );
	}
}
