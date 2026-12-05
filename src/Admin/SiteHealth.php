<?php
/**
 * Site Health.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Connection;
use Classifence\Country\CountryDb;
use Classifence\Protection\Turnstile;
use Classifence\Log\Log;
use Classifence\Net\ClientIp;
use Classifence\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Two tests in Tools → Site Health (the connection, and how visitors'
 * addresses are found) and a Classifence section in its Info tab, for
 * support. Neither shows the key.
 */
class SiteHealth {

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the tests.
	 *
	 * @param Options $options The settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * Register with WordPress.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'site_status_tests', array( $this, 'add_tests' ) );
		add_filter( 'debug_information', array( $this, 'add_info' ) );
	}

	/**
	 * Add the tests.
	 *
	 * @param array<string, mixed> $tests The tests.
	 * @return array<string, mixed>
	 */
	public function add_tests( $tests ) {
		$tests['direct']['classifence_connection'] = array(
			'label' => __( 'Classifence connection', 'classifence' ),
			'test'  => array( $this, 'test_connection' ),
		);
		$tests['direct']['classifence_proxy']      = array(
			'label' => __( 'Classifence visitor addresses', 'classifence' ),
			'test'  => array( $this, 'test_proxy' ),
		);
		return $tests;
	}

	/**
	 * Is the key set, and did it work at the last test?
	 *
	 * @return array<string, mixed>
	 */
	public function test_connection() {
		$source = $this->options->api_key_source();
		$status = Connection::status();
		if ( 'none' === $source ) {
			return $this->result(
				'classifence_connection',
				'recommended',
				__( 'Classifence protects this site with local rules only', 'classifence' ),
				__( 'Without an API key, disposable email detection and AI spam detection are off. A free key turns them on.', 'classifence' )
			);
		}
		// A problem with real visitors' checks matters more than the last test.
		$issue = Connection::recent_issue();
		if ( ! empty( $issue ) ) {
			return $this->result(
				'classifence_connection',
				'unauthorized' === $issue['code'] ? 'critical' : 'recommended',
				__( 'Classifence reported a problem while checking visitors', 'classifence' ),
				SettingsPage::error_text( (string) $issue['code'], (string) $issue['message'] )
			);
		}
		if ( empty( $status ) ) {
			return $this->result(
				'classifence_connection',
				'recommended',
				__( 'The Classifence API key has not been tested', 'classifence' ),
				__( 'Test the connection on the Classifence settings page.', 'classifence' )
			);
		}
		if ( ! empty( $status['ok'] ) ) {
			return $this->result(
				'classifence_connection',
				'good',
				__( 'Classifence is connected', 'classifence' ),
				__( 'The API key worked at the last connection test.', 'classifence' )
			);
		}
		$critical = 'unauthorized' === $status['error_code'];
		return $this->result(
			'classifence_connection',
			$critical ? 'critical' : 'recommended',
			$critical ? __( 'Classifence refused the API key', 'classifence' ) : __( 'Classifence could not be reached at the last test', 'classifence' ),
			SettingsPage::error_text( (string) $status['error_code'], (string) $status['error_message'] )
		);
	}

	/**
	 * Does the proxy setting match how this request arrived?
	 *
	 * @return array<string, mixed>
	 */
	public function test_proxy() {
		$mode = (string) $this->options->get( 'proxy_mode' );
		$seen = ClientIp::detect( $_SERVER ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only checks which headers exist.
		if ( 'cloudflare' === $seen && 'cloudflare' !== $mode ) {
			return $this->result(
				'classifence_proxy',
				'recommended',
				__( 'This site seems to be behind Cloudflare', 'classifence' ),
				__( 'Requests arrive with a Cloudflare header, but Classifence is set for visitors who reach the server directly, so every visitor seems to come from a few Cloudflare addresses. Choose "Behind Cloudflare" in Classifence → General.', 'classifence' )
			);
		}
		if ( 'proxy' === $seen && 'direct' === $mode ) {
			return $this->result(
				'classifence_proxy',
				'recommended',
				__( 'This site may be behind a proxy', 'classifence' ),
				__( 'Requests arrive with a proxy header. If a proxy or load balancer is in front of the site, set it up in Classifence → General, so visitors are told apart by their own addresses.', 'classifence' )
			);
		}
		return $this->result(
			'classifence_proxy',
			'good',
			__( 'Classifence finds visitors\' addresses correctly', 'classifence' ),
			__( 'The visitor address setting matches how requests reach this site.', 'classifence' )
		);
	}

	/**
	 * The Classifence section of Site Health's Info tab.
	 *
	 * @param array<string, mixed> $info The sections.
	 * @return array<string, mixed>
	 */
	public function add_info( $info ) {
		$status  = Connection::status();
		$country = CountryDb::meta();
		$plans   = array();
		foreach ( isset( $status['products'] ) && is_array( $status['products'] ) ? $status['products'] : array() as $product => $item ) {
			$plans[] = $product . ': ' . ( isset( $item['tier'] ) ? $item['tier'] : '?' );
		}
		$info['classifence'] = array(
			'label'  => __( 'Classifence', 'classifence' ),
			'fields' => array(
				'version'    => array(
					'label' => __( 'Version', 'classifence' ),
					'value' => CLASSIFENCE_VERSION,
				),
				'key'        => array(
					'label' => __( 'API key', 'classifence' ),
					'value' => $this->options->api_key_source(),
				),
				'connection' => array(
					'label' => __( 'Last connection test', 'classifence' ),
					'value' => empty( $status ) ? 'never' : ( ! empty( $status['ok'] ) ? 'ok' : (string) $status['error_code'] ),
				),
				'plans'      => array(
					'label' => __( 'Plans', 'classifence' ),
					'value' => implode( ', ', $plans ),
				),
				'monitor'    => array(
					'label' => __( 'Monitor mode', 'classifence' ),
					'value' => $this->options->monitor_mode() ? 'on' : 'off',
				),
				'proxy'      => array(
					'label' => __( 'Visitor addresses', 'classifence' ),
					'value' => (string) $this->options->get( 'proxy_mode' ),
				),
				'log'        => array(
					'label' => __( 'Log entries', 'classifence' ),
					'value' => Log::count(),
				),
				'db'         => array(
					'label' => __( 'Database version', 'classifence' ),
					'value' => (string) get_option( Log::DB_VERSION_OPTION, '' ),
				),
				'countries'  => array(
					'label' => __( 'Country rule and database', 'classifence' ),
					'value' => (string) $this->options->get( 'country_mode' ) . ', ' . ( isset( $country['release'] ) ? 'DB-IP Lite ' . $country['release'] : 'not downloaded' ) . ( empty( $country['error'] ) ? '' : ' (last download failed)' ),
				),
				'turnstile'  => array(
					'label' => __( 'Turnstile', 'classifence' ),
					'value' => ( new Turnstile( $this->options ) )->configured() ? 'on: ' . implode( ', ', $this->options->strings( 'turnstile_areas' ) ) : 'off',
				),
			),
		);
		return $info;
	}

	/**
	 * A Site Health result.
	 *
	 * @param string $test        Test ID.
	 * @param string $status      good, recommended or critical.
	 * @param string $label       Title.
	 * @param string $description Explanation.
	 * @return array<string, mixed>
	 */
	private function result( $test, $status, $label, $description ) {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Security', 'classifence' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => sprintf(
				'<p><a href="%1$s">%2$s</a></p>',
				esc_url( SettingsPage::url( 'classifence_proxy' === $test ? 'general' : 'connection' ) ),
				esc_html__( 'Classifence settings', 'classifence' )
			),
			'test'        => $test,
		);
	}
}
