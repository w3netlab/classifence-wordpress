<?php
/**
 * The plugin.
 *
 * @package Classifence
 */

namespace Classifence;

use Classifence\Admin\SettingsPage;
use Classifence\Admin\SiteHealth;
use Classifence\Api\Client;
use Classifence\Log\Log;
use Classifence\Net\ClientIp;
use Classifence\Pipeline\Check;
use Classifence\Pipeline\Pipeline;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin into WordPress and gives its parts what they need.
 */
class Plugin {

	const CRON_DAILY = 'classifence_daily';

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
		add_action( 'update_option_' . Options::OPTION, array( $this->options, 'flush' ) );
		add_action( 'add_option_' . Options::OPTION, array( $this->options, 'flush' ) );

		( new Privacy() )->register();
		( new SiteHealth( $this->options ) )->register();
		if ( is_admin() ) {
			( new SettingsPage( $this->options ) )->register();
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
		$checks = (array) apply_filters( 'classifence_checks', array() );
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
			}
		);
	}

	/**
	 * Create the table and the daily job when the plugin is activated.
	 *
	 * @return void
	 */
	public static function activate() {
		Log::install();
		if ( ! wp_next_scheduled( self::CRON_DAILY ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_DAILY );
		}
	}

	/**
	 * Stop the daily job when the plugin is deactivated. Settings and the log
	 * stay until the plugin is deleted.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_DAILY );
	}

	/**
	 * Bring the table up to date after an update (activation does not run then).
	 *
	 * @return void
	 */
	public function maybe_upgrade() {
		if ( get_option( Log::DB_VERSION_OPTION ) !== Log::DB_VERSION ) {
			self::activate();
		}
	}

	/**
	 * The daily job: delete log entries older than the retention.
	 *
	 * @return void
	 */
	public function daily() {
		Log::purge( (int) $this->options->get( 'log_retention_days' ) );
	}
}
