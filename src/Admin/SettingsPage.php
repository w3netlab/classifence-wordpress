<?php
/**
 * The settings page.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Api\Client;
use Classifence\Connection;
use Classifence\Country\Updater;
use Classifence\Net\ClientIp;
use Classifence\Options;
use Classifence\Reports\ProfileNotice;
use Classifence\Routing\Profiles;
use Classifence\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Classifence in the admin menu: a page of tabs. Connection holds the API key
 * and its plan; General holds monitor mode, how visitors' addresses are found,
 * and how long the log is kept. Later tabs register with
 * classifence_settings_tabs.
 */
class SettingsPage {

	const SLUG  = 'classifence';
	const GROUP = 'classifence_general';

	const SIGNUP_URL = 'https://app.classifence.com/signup';
	const KEYS_URL   = 'https://app.classifence.com/keys';

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the page.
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
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_classifence_save_key', array( $this, 'handle_save_key' ) );
		add_action( 'admin_post_classifence_remove_key', array( $this, 'handle_remove_key' ) );
		add_action( 'admin_post_classifence_test_connection', array( $this, 'handle_test_connection' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CLASSIFENCE_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * The page's URL.
	 *
	 * @param string                $tab  A tab.
	 * @param array<string, string> $args More query arguments.
	 * @return string
	 */
	public static function url( $tab = 'connection', array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::SLUG,
					'tab'  => $tab,
				),
				$args
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Register the settings with the settings API.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			self::GROUP,
			Options::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->options, 'sanitize' ),
				'default'           => Options::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * A Settings link on the Plugins screen.
	 *
	 * @param string[] $links The plugin's links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'classifence' ) . '</a>' );
		return $links;
	}

	/**
	 * The tabs, in order: slug => title.
	 *
	 * @return array<string, string>
	 */
	public static function tabs() {
		$tabs = array(
			'connection' => __( 'Connection', 'classifence' ),
			'general'    => __( 'General', 'classifence' ),
		);
		/**
		 * The settings page's tabs: slug => title. Render a new tab on the
		 * classifence_settings_tab_{slug} action.
		 *
		 * @param array<string, string> $tabs The tabs.
		 */
		return (array) apply_filters( 'classifence_settings_tabs', $tabs );
	}

	/**
	 * Show the page.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage Classifence.', 'classifence' ) );
		}
		$tabs = self::tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing a tab changes nothing.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connection';
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'connection';
		}
		$section = Chrome::section_for_tab( $tab );
		$heads   = self::section_heads();
		Chrome::open( $section, $heads[ $section ][0], $heads[ $section ][1] );
		$this->render_notice();
		settings_errors();
		Chrome::pills( Chrome::subnav( $section, $tabs ), $tab );
		if ( 'connection' === $tab ) {
			$this->render_connection();
		} elseif ( 'general' === $tab ) {
			$this->render_general();
		} else {
			/**
			 * Show a tab added with classifence_settings_tabs.
			 *
			 * @param Options $options The settings.
			 */
			do_action( 'classifence_settings_tab_' . $tab, $this->options );
		}
		Chrome::close();
	}

	/**
	 * Each section's heading and the line under it.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function section_heads() {
		return array(
			'protection' => array( __( 'Protection', 'classifence' ), __( 'Which forms are protected, and the checks that run on your site.', 'classifence' ) ),
			'cloud'      => array( __( 'AI and email', 'classifence' ), __( 'Classifence\'s own checks: disposable email, AI spam detection and smart routing.', 'classifence' ) ),
			'rules'      => array( __( 'Rules', 'classifence' ), __( 'Your own block lists and allowlists, and what visitors are told.', 'classifence' ) ),
			'settings'   => array( __( 'Settings', 'classifence' ), __( 'Your Classifence key, how the plugin works on this site, and tools.', 'classifence' ) ),
		);
	}

	/**
	 * The notice after an action, by code (never text from the address bar).
	 *
	 * @return void
	 */
	private function render_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects one of our fixed messages.
		$code     = isset( $_GET['classifence_notice'] ) ? sanitize_key( wp_unslash( $_GET['classifence_notice'] ) ) : '';
		$messages = array(
			'key_saved'   => array( 'success', __( 'The key is saved. The result of the connection test is below.', 'classifence' ) ),
			'key_invalid' => array( 'error', __( 'That does not look like an API key. Copy it again from your Classifence account.', 'classifence' ) ),
			'key_removed' => array( 'success', __( 'The key is removed. Local protection keeps working; disposable email and AI spam detection are off.', 'classifence' ) ),
			'key_locked'  => array( 'error', __( 'The key is set in wp-config.php (CLASSIFENCE_API_KEY); change it there.', 'classifence' ) ),
			'tested'      => array( 'info', __( 'Connection tested. The result is below.', 'classifence' ) ),
		);
		/**
		 * More notices for the settings page: code => array( type, text ).
		 *
		 * @param array<string, array{0: string, 1: string}> $messages The notices.
		 */
		$messages = (array) apply_filters( 'classifence_settings_notices', $messages );
		if ( isset( $messages[ $code ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $messages[ $code ][0] ), esc_html( $messages[ $code ][1] ) );
		}
	}

	/**
	 * The Connection tab.
	 *
	 * @return void
	 */
	private function render_connection() {
		$source = $this->options->api_key_source();
		$key    = $this->options->api_key();

		echo '<div class="classifence-card">';
		echo '<h2>' . esc_html__( 'Classifence API key', 'classifence' ) . '</h2>';
		echo '<p>' . esc_html__( 'Turnstile, bot traps, rate limits, login protection and your own block lists work without a key. A free Classifence key adds country rules (the country database comes through it), disposable email detection, AI spam detection and visitor insights; paid plans add more checks a month and Custom profiles.', 'classifence' ) . '</p>';
		printf(
			'<p><a class="button" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a> <a href="%3$s" target="_blank" rel="noopener noreferrer">%4$s</a></p>',
			esc_url( self::SIGNUP_URL ),
			esc_html__( 'Create a free account', 'classifence' ),
			esc_url( self::KEYS_URL ),
			esc_html__( 'Your API keys', 'classifence' )
		);

		if ( 'constant' === $source ) {
			echo '<p>' . sprintf(
				/* translators: %s: the masked API key. */
				esc_html__( 'The key is set in wp-config.php: %s', 'classifence' ),
				'<code>' . esc_html( Options::mask_key( $key ) ) . '</code>'
			) . '</p>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'classifence_save_key' );
			echo '<input type="hidden" name="action" value="classifence_save_key">';
			echo '<p><label for="classifence-api-key">' . esc_html__( 'API key', 'classifence' ) . '</label><br>';
			printf(
				'<input type="password" id="classifence-api-key" name="classifence_api_key" class="regular-text code" autocomplete="off" spellcheck="false" placeholder="%s"></p>',
				esc_attr( 'none' === $source ? 'clf_live_…' : Options::mask_key( $key ) )
			);
			submit_button( 'none' === $source ? __( 'Save and test', 'classifence' ) : __( 'Replace the key', 'classifence' ), 'primary', 'submit', false );
			echo '</form>';
		}

		if ( 'none' !== $source ) {
			echo '<div class="classifence-actions">';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'classifence_test_connection' );
			echo '<input type="hidden" name="action" value="classifence_test_connection">';
			submit_button( __( 'Test connection', 'classifence' ), 'secondary', 'submit', false );
			echo '</form>';
			if ( 'settings' === $source ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( 'classifence_remove_key' );
				echo '<input type="hidden" name="action" value="classifence_remove_key">';
				submit_button( __( 'Remove the key', 'classifence' ), 'delete', 'submit', false );
				echo '</form>';
			}
			echo '</div>';
			$this->render_status();
		}

		if ( 'settings' === $source || 'none' === $source ) {
			echo '<p class="description">' . sprintf(
				/* translators: %s: a line of PHP to add to wp-config.php. */
				esc_html__( 'To keep the key out of the database, add it to wp-config.php instead: %s', 'classifence' ),
				'<code>define( \'CLASSIFENCE_API_KEY\', \'clf_live_…\' );</code>'
			) . '</p>';
		}
		echo '</div>';
		if ( 'none' !== $source && Upgrade::is_free( Connection::status() ) ) {
			echo Upgrade::panel(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Upgrade::panel().
		}
	}

	/**
	 * The last connection test: the plan and usage, or why it failed.
	 *
	 * @return void
	 */
	private function render_status() {
		$issue = Connection::recent_issue();
		if ( ! empty( $issue ) ) {
			printf(
				'<div class="classifence-status classifence-status-error"><p><strong>%1$s</strong></p><p>%2$s %3$s</p></div>',
				esc_html__( 'A problem while checking visitors:', 'classifence' ),
				esc_html( self::error_text( (string) $issue['code'], (string) $issue['message'] ) ),
				esc_html(
					sprintf(
						/* translators: %s: how long ago, such as "5 minutes". */
						__( '(%s ago; visitors were let through.)', 'classifence' ),
						human_time_diff( (int) $issue['at'] )
					)
				)
			);
		}
		$status = Connection::status();
		if ( empty( $status ) ) {
			echo '<p>' . esc_html__( 'Not tested yet.', 'classifence' ) . '</p>';
			return;
		}
		$when = sprintf(
			/* translators: %s: how long ago, such as "5 minutes". */
			__( 'Tested %s ago.', 'classifence' ),
			human_time_diff( (int) $status['checked_at'] )
		);
		if ( empty( $status['ok'] ) ) {
			echo '<div class="classifence-status classifence-status-error"><p><strong>' . esc_html( self::error_text( (string) $status['error_code'], (string) $status['error_message'] ) ) . '</strong></p>';
			echo '<p>' . esc_html( $when );
			if ( ! empty( $status['request_id'] ) ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: %s: the API's request ID. */
						__( 'Request ID for support: %s', 'classifence' ),
						$status['request_id']
					)
				);
			}
			echo '</p></div>';
			return;
		}
		$names = array(
			'email'    => __( 'Email (disposable detection)', 'classifence' ),
			'ip'       => __( 'IP geolocation', 'classifence' ),
			'messages' => __( 'Messages (AI spam detection)', 'classifence' ),
		);
		echo '<div class="classifence-status classifence-status-ok"><p><strong>' . esc_html__( 'Connected.', 'classifence' ) . '</strong> ' . esc_html( $when ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Product', 'classifence' ) . '</th><th>' . esc_html__( 'Plan', 'classifence' ) . '</th><th>' . esc_html__( 'Used this month', 'classifence' ) . '</th><th>' . esc_html__( 'Monthly quota', 'classifence' ) . '</th></tr></thead><tbody>';
		foreach ( $names as $product => $label ) {
			$item = isset( $status['products'][ $product ] ) ? $status['products'][ $product ] : array();
			printf(
				'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td></tr>',
				esc_html( $label ),
				esc_html( isset( $item['tier'] ) ? ucfirst( (string) $item['tier'] ) : '—' ),
				esc_html( number_format_i18n( isset( $item['used'] ) ? (int) $item['used'] : 0 ) ),
				// A null quota (isset() is false) means no monthly cap.
				esc_html( isset( $item['quota'] ) ? number_format_i18n( (int) $item['quota'] ) : __( 'No cap', 'classifence' ) )
			);
		}
		echo '</tbody></table>';
		// The free plan gets the "Need more?" panel below the card instead.
		if ( ! Upgrade::is_free( $status ) ) {
			echo '<p>' . Upgrade::link( Upgrade::BILLING_URL, __( 'Change your plan', 'classifence' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Upgrade::link().
		}
		echo '</div>';
	}

	/**
	 * A failed test in plain words.
	 *
	 * @param string $code    The error code.
	 * @param string $message The API's message.
	 * @return string
	 */
	public static function error_text( $code, $message ) {
		switch ( $code ) {
			case 'unauthorized':
				return __( 'The key was refused. Check that it is copied whole and not revoked, in your Classifence account.', 'classifence' );
			case 'unavailable':
				return __( 'Classifence could not be reached from this site. Your site stays protected by its local rules; try again in a few minutes, and check that the server may make outgoing HTTPS requests.', 'classifence' );
			case 'rate_limited':
				return __( 'Too many requests for a moment. Try again in a minute.', 'classifence' );
			case 'no_api_key':
				return __( 'No API key is set.', 'classifence' );
			case 'quota_exceeded':
				return __( 'This month\'s quota is used up, so disposable email and AI spam detection are paused until next month. Upgrade your plan for more checks.', 'classifence' );
			case 'feature_not_in_plan':
				return __( 'A check switched on here is not in your plan (or the chosen Custom profile needs a paid Messages plan). Switch it off on the AI & email tab, or upgrade.', 'classifence' );
			case 'profile_not_found':
				return __( 'A Custom profile named on the AI & email tab does not exist in your Classifence account. Check its spelling.', 'classifence' );
			case 'plan_required':
				return __( 'The chosen Custom profile needs a paid Messages plan, so the Default profile was used.', 'classifence' );
			default:
				return sprintf(
					/* translators: 1: error code, 2: the API's message. */
					__( 'Classifence answered with an error (%1$s). %2$s', 'classifence' ),
					$code,
					$message
				);
		}//end switch
	}

	/**
	 * The General tab.
	 *
	 * @return void
	 */
	private function render_general() {
		$name   = Options::OPTION;
		$values = $this->options->all();
		$seen   = ClientIp::detect( $_SERVER ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only checks which headers exist.
		$mine   = Plugin::instance()->client_ip();

		echo '<form method="post" action="options.php" class="classifence-card">';
		settings_fields( self::GROUP );
		printf( '<input type="hidden" name="%s[_tab]" value="general">', esc_attr( $name ) );
		echo '<table class="form-table" role="presentation">';

		// Monitor mode.
		echo '<tr><th scope="row">' . esc_html__( 'Monitor mode', 'classifence' ) . '</th><td>';
		printf(
			'<label class="cf-switch-label"><input type="checkbox" class="cf-switch" role="switch" name="%1$s[monitor_mode]" value="1"%2$s> <span>%3$s</span></label>',
			esc_attr( $name ),
			checked( ! empty( $values['monitor_mode'] ), true, false ),
			esc_html__( 'Log what would be stopped, but stop nothing', 'classifence' )
		);
		echo '<p class="description">' . esc_html__( 'Try new rules safely: for a week, see in the log what they would have blocked, then turn this off.', 'classifence' ) . '</p>';
		echo '</td></tr>';

		// How visitors' addresses are found.
		echo '<tr><th scope="row">' . esc_html__( 'Visitor addresses', 'classifence' ) . '</th><td><fieldset>';
		$modes = array(
			'direct'     => array( __( 'Visitors reach this server directly', 'classifence' ), __( 'The usual case without a CDN or proxy in front of the site.', 'classifence' ) ),
			'cloudflare' => array( __( 'Behind Cloudflare', 'classifence' ), __( 'The visitor\'s address comes from Cloudflare, and only when the request really came through Cloudflare.', 'classifence' ) ),
			'custom'     => array( __( 'Behind another proxy or load balancer', 'classifence' ), __( 'The visitor\'s address comes from a header, and only when the request came from one of your proxies.', 'classifence' ) ),
		);
		foreach ( $modes as $mode => $text ) {
			printf(
				'<label><input type="radio" name="%1$s[proxy_mode]" value="%2$s"%3$s> %4$s</label><p class="description">%5$s</p>',
				esc_attr( $name ),
				esc_attr( $mode ),
				checked( $values['proxy_mode'], $mode, false ),
				esc_html( $text[0] ),
				esc_html( $text[1] )
			);
		}
		echo '<div class="classifence-indent">';
		printf(
			'<p><label>%1$s<br><input type="text" class="regular-text code" name="%2$s[proxy_header]" value="%3$s"></label></p>',
			esc_html__( 'Header with the visitor\'s address (for another proxy)', 'classifence' ),
			esc_attr( $name ),
			esc_attr( (string) $values['proxy_header'] )
		);
		printf(
			'<p><label>%1$s<br><textarea class="large-text code" rows="3" name="%2$s[trusted_proxies]">%3$s</textarea></label></p>',
			esc_html__( 'Your proxies\' addresses or networks, one per line (for another proxy)', 'classifence' ),
			esc_attr( $name ),
			esc_textarea( (string) $values['trusted_proxies'] )
		);
		echo '</div>';
		if ( 'cloudflare' === $seen && 'cloudflare' !== $values['proxy_mode'] ) {
			echo '<p class="classifence-hint">' . esc_html__( 'This request came with a Cloudflare header: if the site is behind Cloudflare, choose "Behind Cloudflare", or every visitor will seem to share a few Cloudflare addresses.', 'classifence' ) . '</p>';
		} elseif ( 'proxy' === $seen && 'direct' === $values['proxy_mode'] ) {
			echo '<p class="classifence-hint">' . esc_html__( 'This request came with a proxy header: if the site is behind a proxy or load balancer, set it up above.', 'classifence' ) . '</p>';
		}
		printf(
			'<p class="description">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: an IP address. */
					__( 'Your address, as Classifence sees it now: %s', 'classifence' ),
					'' === $mine ? __( 'unknown', 'classifence' ) : $mine
				)
			)
		);
		echo '</fieldset></td></tr>';

		// The log.
		echo '<tr><th scope="row"><label for="classifence-retention">' . esc_html__( 'Keep the log for', 'classifence' ) . '</label></th><td>';
		printf(
			'<input type="number" id="classifence-retention" class="small-text" min="%1$d" max="%2$d" name="%3$s[log_retention_days]" value="%4$d"> %5$s',
			(int) Options::MIN_RETENTION_DAYS,
			(int) Options::MAX_RETENTION_DAYS,
			esc_attr( $name ),
			(int) $values['log_retention_days'],
			esc_html__( 'days', 'classifence' )
		);
		echo '<p class="description">' . esc_html__( 'The log holds email addresses, IP addresses and message excerpts: keep it only as long as you need it.', 'classifence' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="classifence-stats-retention">' . esc_html__( 'Keep statistics for', 'classifence' ) . '</label></th><td>';
		printf(
			'<input type="number" id="classifence-stats-retention" class="small-text" min="1" max="36" name="%1$s[stats_retention_months]" value="%2$d"> %3$s',
			esc_attr( $name ),
			(int) $values['stats_retention_months'],
			esc_html__( 'months', 'classifence' )
		);
		echo '<p class="description">' . esc_html__( 'Daily counts for the Dashboard: how many submissions each form had and what happened to them. No email addresses, IP addresses or messages.', 'classifence' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Visitor insights', 'classifence' ) . '</th><td>';
		printf(
			'<label class="cf-switch-label"><input type="checkbox" class="cf-switch" role="switch" name="%1$s[visitor_insights]" value="1"%2$s> <span>%3$s</span></label>',
			esc_attr( $name ),
			checked( ! empty( $values['visitor_insights'] ), true, false ),
			esc_html__( 'Count where your real visitors are, by country, region and city', 'classifence' )
		);
		echo '<p class="description">' . esc_html__( 'For each comment, registration or contact form that the checks let through, the visitor\'s IP address is looked up once a day with Classifence (one IP lookup from your plan) and only the place is counted, for the Dashboard. Needs an API key. When the month\'s IP lookups run out, visitors are counted by country only, from the country database.', 'classifence' ) . '</p>';
		echo '</td></tr>';

		// The emails: weekly report and attack alert.
		echo '<tr><th scope="row">' . esc_html__( 'Emails', 'classifence' ) . '</th><td>';
		printf(
			'<label class="cf-switch-label"><input type="checkbox" class="cf-switch" role="switch" name="%1$s[weekly_report]" value="1"%2$s> <span>%3$s</span></label>',
			esc_attr( $name ),
			checked( ! empty( $values['weekly_report'] ), true, false ),
			esc_html__( 'Weekly report: what was stopped, by reason, and this month\'s use of your plan', 'classifence' )
		);
		printf(
			'<p class="cf-switch-row"><label class="cf-switch-label"><input type="checkbox" class="cf-switch" role="switch" name="%1$s[attack_alert]" value="1"%2$s> <span>%3$s</span></label> <input type="number" class="small-text" min="10" max="10000" name="%1$s[attack_alert_threshold]" value="%4$d" aria-label="%5$s"> %6$s</p>',
			esc_attr( $name ),
			checked( ! empty( $values['attack_alert'] ), true, false ),
			esc_html__( 'Attack alert: email me when more than', 'classifence' ),
			(int) $values['attack_alert_threshold'],
			esc_attr__( 'Submissions stopped in an hour', 'classifence' ),
			esc_html__( 'submissions are stopped in an hour', 'classifence' )
		);
		printf(
			'<p><label>%1$s<br><input type="email" class="regular-text" name="%2$s[report_email]" value="%3$s" placeholder="%4$s"></label></p>',
			esc_html__( 'Send them to', 'classifence' ),
			esc_attr( $name ),
			esc_attr( (string) $values['report_email'] ),
			esc_attr( (string) get_option( 'admin_email' ) )
		);
		echo '<p class="description">' . esc_html__( 'Leave the address empty for the site\'s admin email. Attack alerts come at most once every 6 hours and hold no visitor\'s email, address or message.', 'classifence' ) . '</p>';
		echo '</td></tr>';

		// Uninstall.
		echo '<tr><th scope="row">' . esc_html__( 'When the plugin is deleted', 'classifence' ) . '</th><td>';
		printf(
			'<label class="cf-switch-label"><input type="checkbox" class="cf-switch" role="switch" name="%1$s[delete_data_on_uninstall]" value="1"%2$s> <span>%3$s</span></label>',
			esc_attr( $name ),
			checked( ! empty( $values['delete_data_on_uninstall'] ), true, false ),
			esc_html__( 'Also delete its settings, API key and log', 'classifence' )
		);
		echo '</td></tr>';

		echo '</table>';
		submit_button();
		echo '</form>';
	}

	/**
	 * Save a typed key, then test it.
	 *
	 * @param string $raw The posted key.
	 * @return string The notice code to show.
	 */
	public function save_key( $raw ) {
		if ( 'constant' === $this->options->api_key_source() ) {
			return 'key_locked';
		}
		$key = Options::clean_key( $raw );
		if ( '' === $key ) {
			return 'key_invalid';
		}
		$this->options->save_api_key( $key );
		Connection::test( new Client( $key ) );
		// Another key may belong to another account: its own profiles.
		Profiles::forget();
		( new ProfileNotice( $this->options ) )->refresh();
		// The country database comes with a key: fetch it in the background.
		Updater::schedule_soon();
		return 'key_saved';
	}

	/**
	 * Remove the saved key.
	 *
	 * @return string The notice code to show.
	 */
	public function remove_key() {
		if ( 'constant' === $this->options->api_key_source() ) {
			return 'key_locked';
		}
		$this->options->delete_api_key();
		Connection::forget();
		Profiles::forget();
		return 'key_removed';
	}

	/**
	 * Test the key in use.
	 *
	 * @return string The notice code to show.
	 */
	public function test_connection() {
		Connection::test( new Client( $this->options->api_key() ) );
		return 'tested';
	}

	/**
	 * Form handler: save the key.
	 *
	 * @return void
	 */
	public function handle_save_key() {
		$this->guard( 'classifence_save_key' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() checked the nonce; Options::clean_key() checks the key, which sanitize_text_field() could alter.
		$raw = isset( $_POST['classifence_api_key'] ) ? (string) wp_unslash( $_POST['classifence_api_key'] ) : '';
		$this->back( $this->save_key( $raw ) );
	}

	/**
	 * Form handler: remove the key.
	 *
	 * @return void
	 */
	public function handle_remove_key() {
		$this->guard( 'classifence_remove_key' );
		$this->back( $this->remove_key() );
	}

	/**
	 * Form handler: test the connection.
	 *
	 * @return void
	 */
	public function handle_test_connection() {
		$this->guard( 'classifence_test_connection' );
		$this->back( $this->test_connection() );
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
	 * Back to the Connection tab with a notice.
	 *
	 * @param string $notice The notice code.
	 * @return void
	 */
	private function back( $notice ) {
		wp_safe_redirect( self::url( 'connection', array( 'classifence_notice' => $notice ) ) );
		exit;
	}
}
