<?php
/**
 * The Tools tab.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Options;
use Classifence\Tools\SecureForm7Import;

defined( 'ABSPATH' ) || exit;

/**
 * Import SecureForm7's settings (when it was used on this site), and move
 * settings between sites as JSON. Exports never hold the API key or the
 * Turnstile secret key.
 */
class ToolsTab {

	const RESULT_TRANSIENT = 'classifence_tools_result';

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the tab.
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
		add_filter( 'classifence_settings_tabs', array( $this, 'add_tab' ), 30 );
		add_action( 'classifence_settings_tab_tools', array( $this, 'render' ) );
		add_action( 'admin_post_classifence_import_secureform7', array( $this, 'handle_secureform7' ) );
		add_action( 'admin_post_classifence_export_settings', array( $this, 'handle_export' ) );
		add_action( 'admin_post_classifence_import_settings', array( $this, 'handle_import' ) );
	}

	/**
	 * Add the tab last.
	 *
	 * @param array<string, string> $tabs The tabs.
	 * @return array<string, string>
	 */
	public function add_tab( $tabs ) {
		$tabs['tools'] = __( 'Tools', 'classifence' );
		return $tabs;
	}

	/**
	 * The tab.
	 *
	 * @return void
	 */
	public function render() {
		$this->render_result();
		if ( SecureForm7Import::available() ) {
			echo '<div class="classifence-card"><h2>' . esc_html__( 'Import from SecureForm7', 'classifence' ) . '</h2>';
			echo '<p>' . esc_html__( 'SecureForm7\'s settings are on this site. Import its blocked domains, addresses and words, country rule, rate limit, email rules and Turnstile keys. Lists are added to yours; SecureForm7 itself is not changed, so deactivate it afterwards to avoid checking forms twice.', 'classifence' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'classifence_import_secureform7' );
			echo '<input type="hidden" name="action" value="classifence_import_secureform7">';
			submit_button( __( 'Import SecureForm7\'s settings', 'classifence' ), 'primary', 'submit', false );
			echo '</form></div>';
		}

		echo '<div class="classifence-card"><h2>' . esc_html__( 'Export settings', 'classifence' ) . '</h2>';
		echo '<p>' . esc_html__( 'Download these settings as a JSON file, to keep or to use on another site. The API key and the Turnstile secret key are never in the file.', 'classifence' ) . '</p>';
		printf(
			'<p><a class="button" href="%1$s">%2$s</a></p></div>',
			esc_url( wp_nonce_url( add_query_arg( 'action', 'classifence_export_settings', admin_url( 'admin-post.php' ) ), 'classifence_export_settings' ) ),
			esc_html__( 'Download settings', 'classifence' )
		);

		echo '<div class="classifence-card"><h2>' . esc_html__( 'Import settings', 'classifence' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'classifence_import_settings' );
		echo '<input type="hidden" name="action" value="classifence_import_settings">';
		printf( '<p><label>%s<br><textarea class="large-text code" rows="8" name="classifence_settings_json"></textarea></label></p>', esc_html__( 'Paste an exported settings file. It replaces the settings it holds; each value is checked as if typed in.', 'classifence' ) );
		submit_button( __( 'Import settings', 'classifence' ), 'secondary', 'submit', false );
		echo '</form></div>';
	}

	/**
	 * What the last import did.
	 *
	 * @return void
	 */
	private function render_result() {
		$result = get_transient( self::RESULT_TRANSIENT );
		if ( ! is_array( $result ) || get_current_user_id() !== (int) $result['user'] ) {
			return;
		}
		delete_transient( self::RESULT_TRANSIENT );
		printf(
			'<div class="notice notice-%1$s"><p>%2$s</p></div>',
			esc_attr( $result['ok'] ? 'success' : 'error' ),
			esc_html( (string) $result['message'] )
		);
	}

	/**
	 * Import SecureForm7's settings.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public function import_secureform7() {
		if ( ! SecureForm7Import::available() ) {
			return array(
				'ok'      => false,
				'message' => __( 'SecureForm7\'s settings are not on this site.', 'classifence' ),
			);
		}
		$result = SecureForm7Import::convert( $this->options->all() );
		// Checked here as well as by the settings API, which may not be registered yet.
		$settings = $result['settings'];
		update_option( Options::OPTION, array_merge( $settings, Options::sanitize_fields( $settings, array_keys( $settings ) ) ) );
		$this->options->flush();
		if ( '' !== $result['secret'] && ! defined( 'CLASSIFENCE_TURNSTILE_SECRET_KEY' ) ) {
			update_option( Options::TURNSTILE_SECRET_OPTION, $result['secret'], false );
		}
		$message = array() === $result['taken']
			? __( 'SecureForm7 had nothing set that Classifence can use.', 'classifence' )
			: sprintf(
				/* translators: %s: a list of settings. */
				__( 'Imported from SecureForm7: %s.', 'classifence' ),
				implode( ', ', $result['taken'] )
			);
		if ( array() !== $result['skipped'] ) {
			$message .= ' ' . sprintf(
				/* translators: %s: a list of settings. */
				__( 'Not imported: %s (no equivalent, or SecureForm7\'s old API key).', 'classifence' ),
				implode( ', ', $result['skipped'] )
			);
		}
		return array(
			'ok'      => true,
			'message' => $message,
		);
	}

	/**
	 * The settings as an export file.
	 *
	 * @return string JSON.
	 */
	public function export_json() {
		return (string) wp_json_encode(
			array(
				'plugin'      => 'classifence',
				'version'     => CLASSIFENCE_VERSION,
				'exported_at' => gmdate( 'c' ),
				'settings'    => $this->options->all(),
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
	}

	/**
	 * Apply an export file.
	 *
	 * @param string $json The file's text.
	 * @return array{ok: bool, message: string}
	 */
	public function import_json( $json ) {
		$data = json_decode( (string) $json, true );
		if ( ! is_array( $data ) || ! isset( $data['plugin'], $data['settings'] ) || 'classifence' !== $data['plugin'] || ! is_array( $data['settings'] ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'That is not a Classifence settings file.', 'classifence' ),
			);
		}
		// Every value is checked as if it had been typed in its tab.
		$known = array_intersect_key( $data['settings'], Options::defaults() );
		update_option( Options::OPTION, array_merge( $this->options->all(), Options::sanitize_fields( $known, array_keys( $known ) ) ) );
		$this->options->flush();
		return array(
			'ok'      => true,
			'message' => sprintf(
				/* translators: %d: number of settings. */
				_n( '%d setting imported.', '%d settings imported.', count( $known ), 'classifence' ),
				count( $known )
			),
		);
	}

	/**
	 * Form handler: import SecureForm7.
	 *
	 * @return void
	 */
	public function handle_secureform7() {
		$this->guard( 'classifence_import_secureform7' );
		$this->back( $this->import_secureform7() );
	}

	/**
	 * Form handler: download the settings.
	 *
	 * @return void
	 */
	public function handle_export() {
		$this->guard( 'classifence_export_settings' );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="classifence-settings-' . gmdate( 'Y-m-d' ) . '.json"' );
		echo $this->export_json(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a JSON download, not HTML.
		exit;
	}

	/**
	 * Form handler: import settings.
	 *
	 * @return void
	 */
	public function handle_import() {
		$this->guard( 'classifence_import_settings' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() checked the nonce; every value is checked by Options::sanitize() on saving.
		$json = isset( $_POST['classifence_settings_json'] ) ? (string) wp_unslash( $_POST['classifence_settings_json'] ) : '';
		$this->back( $this->import_json( $json ) );
	}

	/**
	 * Stop unless an administrator sent the form from this site.
	 *
	 * @param string $action The nonce action.
	 * @return void
	 */
	private function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage Classifence.', 'classifence' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Back to the tab with the result.
	 *
	 * @param array{ok: bool, message: string} $result What happened.
	 * @return void
	 */
	private function back( array $result ) {
		set_transient( self::RESULT_TRANSIENT, array_merge( $result, array( 'user' => get_current_user_id() ) ), MINUTE_IN_SECONDS );
		wp_safe_redirect( SettingsPage::url( 'tools' ) );
		exit;
	}
}
