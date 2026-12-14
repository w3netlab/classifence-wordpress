<?php
/**
 * The settings page.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Api\Client;
use Classifence\Connection;
use Classifence\Consent;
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
		add_action( 'admin_post_classifence_agree', array( $this, 'handle_agree' ) );
		add_action( 'admin_post_classifence_withdraw', array( $this, 'handle_withdraw' ) );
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
			'key_saved'         => array( 'success', __( 'The key is saved. The result of the connection test is below.', 'classifence' ) ),
			'key_invalid'       => array( 'error', __( 'That does not look like an API key. Copy it again from your Classifence account.', 'classifence' ) ),
			'key_removed'       => array( 'success', __( 'The key is removed. Local protection keeps working; disposable email and AI spam detection are off.', 'classifence' ) ),
			'key_locked'        => array( 'error', __( 'The key is set in your site\'s configuration, so it cannot be changed here.', 'classifence' ) ),
			'tested'            => array( 'info', __( 'Connection tested. The result is below.', 'classifence' ) ),
			'consent_needed'    => array( 'error', Consent::needed_text() ),
			'agreed'            => array( 'success', __( 'Thank you. Classifence\'s online checks are on; the connection test is below.', 'classifence' ) ),
			'consent_withdrawn' => array( 'success', __( 'Consent withdrawn. Nothing is sent to Classifence until you agree again; local protection keeps working.', 'classifence' ) ),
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
	 * The Connection tab: the key, this month's use, and (free plan) what a
	 * paid plan adds.
	 *
	 * @return void
	 */
	private function render_connection() {
		$source  = $this->options->api_key_source();
		$key     = $this->options->stored_api_key();
		$waiting = $this->options->key_waits_for_consent();
		$status  = 'none' === $source || $waiting ? array() : Connection::status();

		echo '<div class="classifence-card cf-key-card">';
		echo '<div class="cf-card-head"><h2>' . esc_html__( 'Classifence API key', 'classifence' ) . '</h2>';
		self::status_pill( $source, $status, $waiting );
		echo '<span class="cf-card-links">';
		echo Upgrade::link( self::SIGNUP_URL, __( 'Create a free account', 'classifence' ), 'cf-link cf-icon-external' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Upgrade::link().
		echo Upgrade::link( self::KEYS_URL, __( 'Your API keys', 'classifence' ), 'cf-link cf-icon-external' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Upgrade::link().
		echo '</span></div>';
		echo '<p class="cf-card-note">' . esc_html__( 'Turnstile, bot traps, rate limits, login protection and your own block lists work without a key. A free Classifence key adds country rules (the country database comes through it), disposable email detection, AI spam detection and lead locations; paid plans add more checks a month and Custom profiles.', 'classifence' ) . '</p>';

		if ( 'constant' === $source ) {
			echo '<p class="cf-key-constant">' . sprintf(
				/* translators: %s: the masked API key. */
				esc_html__( 'The key is set in your site\'s configuration: %s', 'classifence' ),
				'<code>' . esc_html( Options::mask_key( $key ) ) . '</code>'
			) . '</p>';
		} elseif ( ! $waiting ) {
			echo '<form class="cf-key-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'classifence_save_key' );
			echo '<input type="hidden" name="action" value="classifence_save_key">';
			echo '<label for="classifence-api-key">' . esc_html__( 'API key', 'classifence' ) . '</label>';
			echo '<div class="cf-key-row">';
			printf(
				'<input type="password" id="classifence-api-key" name="classifence_api_key" class="regular-text code" autocomplete="off" spellcheck="false" placeholder="%s">',
				esc_attr( 'none' === $source ? 'clf_live_…' : Options::mask_key( $key ) )
			);
			submit_button( 'none' === $source ? __( 'Save and test', 'classifence' ) : __( 'Replace the key', 'classifence' ), 'primary', 'submit', false );
			echo '</div>';
			if ( ! Consent::given() ) {
				echo Consent::checkbox( 'classifence-consent' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Consent::checkbox().
			}
			echo '</form>';
		}//end if

		if ( $waiting ) {
			echo '<div class="cf-consent-box">';
			echo '<p><strong>' . esc_html__( 'A key is set, but nothing is sent to Classifence until you agree.', 'classifence' ) . '</strong> ' . esc_html__( 'Local protection keeps working meanwhile.', 'classifence' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'classifence_agree' );
			echo '<input type="hidden" name="action" value="classifence_agree">';
			echo Consent::checkbox( 'classifence-consent' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Consent::checkbox().
			submit_button( __( 'Agree and test', 'classifence' ), 'primary', 'submit', false );
			echo '</form>';
			if ( 'settings' === $source ) {
				$this->remove_key_form();
			}
			echo '</div>';
		} elseif ( 'none' !== $source ) {
			echo '<div class="cf-key-tools">';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'classifence_test_connection' );
			echo '<input type="hidden" name="action" value="classifence_test_connection">';
			submit_button( __( 'Test connection', 'classifence' ), 'secondary', 'submit', false );
			echo '</form>';
			if ( 'settings' === $source ) {
				$this->remove_key_form();
			}
			echo '<span class="cf-key-when">' . esc_html( self::tested_text( $status ) ) . '</span>';
			echo '</div>';
			$this->render_problems( $status );
			echo '<form class="cf-consent-given" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'classifence_withdraw' );
			echo '<input type="hidden" name="action" value="classifence_withdraw">';
			printf(
				'%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a> <button type="submit" class="button-link">%4$s</button>',
				esc_html( Consent::given_text() ),
				esc_url( Consent::PRIVACY_URL ),
				esc_html__( 'Privacy policy', 'classifence' ),
				esc_html__( 'Withdraw', 'classifence' )
			);
			echo '</form>';
		}//end if

		echo '</div>';

		if ( ! empty( $status['ok'] ) ) {
			$this->render_usage( $status );
		}
		if ( 'none' !== $source && Upgrade::is_free( $status ) ) {
			echo Upgrade::panel(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Upgrade::panel().
		}
	}

	/**
	 * The button that removes the saved key (and the consent with it).
	 *
	 * @return void
	 */
	private function remove_key_form() {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'classifence_remove_key' );
		echo '<input type="hidden" name="action" value="classifence_remove_key">';
		submit_button( __( 'Remove the key', 'classifence' ), 'delete', 'submit', false );
		echo '</form>';
	}

	/**
	 * The key's state beside the card's title.
	 *
	 * @param string               $source  Where the key comes from.
	 * @param array<string, mixed> $status  The last connection test.
	 * @param bool                 $waiting Whether the key waits for consent.
	 * @return void
	 */
	private static function status_pill( $source, array $status, $waiting = false ) {
		if ( 'none' === $source ) {
			$class = ' cf-badge-muted';
			$text  = __( 'No key', 'classifence' );
		} elseif ( $waiting ) {
			$class = ' cf-badge-warn';
			$text  = __( 'Waiting for your agreement', 'classifence' );
		} elseif ( array() === $status ) {
			$class = ' cf-badge-muted';
			$text  = __( 'Not tested yet', 'classifence' );
		} elseif ( empty( $status['ok'] ) ) {
			$class = ' cf-badge-danger';
			$text  = __( 'Key not working', 'classifence' );
		} else {
			$class = '';
			$tier  = Upgrade::tier( $status );
			$text  = __( 'Connected', 'classifence' );
			if ( '' !== $tier ) {
				/* translators: %s: plan name, such as Free or Pro. */
				$text = sprintf( __( 'Connected · %s plan', 'classifence' ), ucfirst( $tier ) );
			}
		}//end if
		echo '<span class="cf-badge' . esc_attr( $class ) . '">' . esc_html( $text ) . '</span>';
	}

	/**
	 * When the key was last tested, in words.
	 *
	 * @param array<string, mixed> $status The last connection test.
	 * @return string
	 */
	private static function tested_text( array $status ) {
		if ( ! isset( $status['checked_at'] ) ) {
			return __( 'Not tested yet.', 'classifence' );
		}
		/* translators: %s: how long ago, such as "5 minutes". */
		$when = sprintf( __( 'Tested %s ago.', 'classifence' ), human_time_diff( (int) $status['checked_at'] ) );
		return empty( $status['ok'] ) ? $when : __( 'Connected.', 'classifence' ) . ' ' . $when;
	}

	/**
	 * A recent problem with real visitors' checks, and a failed test.
	 *
	 * @param array<string, mixed> $status The last connection test.
	 * @return void
	 */
	private function render_problems( array $status ) {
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
		if ( array() === $status || ! empty( $status['ok'] ) ) {
			return;
		}
		echo '<div class="classifence-status classifence-status-error"><p><strong>' . esc_html( self::error_text( (string) $status['error_code'], (string) $status['error_message'] ) ) . '</strong></p>';
		if ( ! empty( $status['request_id'] ) ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: the API's request ID. */
					__( 'Request ID for support: %s', 'classifence' ),
					$status['request_id']
				)
			) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * This month's use of each product, as meters.
	 *
	 * @param array<string, mixed> $status The last connection test (a working key).
	 * @return void
	 */
	private function render_usage( array $status ) {
		$names = array(
			'email'    => __( 'Disposable email checks', 'classifence' ),
			'ip'       => __( 'IP lookups', 'classifence' ),
			'messages' => __( 'AI analyses', 'classifence' ),
		);
		echo '<div class="classifence-card cf-usage-card"><div class="cf-card-head"><h2>' . esc_html__( 'This month', 'classifence' ) . '</h2>';
		// The free plan gets the "Need more?" panel below instead.
		if ( ! Upgrade::is_free( $status ) ) {
			echo '<span class="cf-card-links">' . Upgrade::link( Upgrade::BILLING_URL, __( 'Change your plan', 'classifence' ), 'cf-link cf-icon-external' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Upgrade::link().
		}
		echo '</div><div class="cf-usage-grid">';
		foreach ( $names as $product => $label ) {
			$item  = isset( $status['products'][ $product ] ) && is_array( $status['products'][ $product ] ) ? $status['products'][ $product ] : array();
			$used  = isset( $item['used'] ) ? (int) $item['used'] : 0;
			$quota = isset( $item['quota'] ) ? (int) $item['quota'] : null;
			$share = null === $quota || $quota <= 0 ? 0 : (int) min( 100, round( 100 * $used / $quota ) );
			if ( null === $quota ) {
				/* translators: %s: checks used this month. */
				$value = sprintf( __( '%s used, no cap', 'classifence' ), '<strong>' . esc_html( number_format_i18n( $used ) ) . '</strong>' );
			} else {
				/* translators: 1: checks used this month, 2: the monthly quota. */
				$value = sprintf( __( '%1$s of %2$s', 'classifence' ), '<strong>' . esc_html( number_format_i18n( $used ) ) . '</strong>', esc_html( number_format_i18n( $quota ) ) );
			}
			printf(
				'<div class="cf-usage-tile%1$s"><div class="cf-usage-head"><span>%2$s</span><span class="cf-badge cf-badge-muted">%3$s</span></div><div class="cf-usage-value">%4$s</div><span class="cf-meter-track"><span class="cf-meter-fill%1$s" style="width:%5$d%%"></span></span></div>',
				$share >= 80 ? ' is-high' : '',
				esc_html( $label ),
				esc_html( isset( $item['tier'] ) && '' !== $item['tier'] ? ucfirst( (string) $item['tier'] ) : '—' ),
				wp_kses( $value, array( 'strong' => array() ) ),
				(int) $share
			);
		}//end foreach
		echo '</div>';
		if ( ! empty( $status['period_end'] ) && false !== strtotime( (string) $status['period_end'] ) ) {
			/* translators: %s: a date. */
			echo '<p class="cf-card-note">' . esc_html( sprintf( __( 'Counts start again on %s.', 'classifence' ), date_i18n( get_option( 'date_format' ), (int) strtotime( (string) $status['period_end'] ) ) ) ) . '</p>';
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
				return __( 'This month\'s checks are used up, so disposable email and AI spam detection are paused until next month. Upgrade your plan for more checks.', 'classifence' );
			case 'feature_not_in_plan':
				return __( 'A check switched on here is not in your plan (or the chosen Custom profile needs a paid Messages plan). Switch it off on the AI and email tab, or upgrade.', 'classifence' );
			case 'profile_not_found':
				return __( 'A Custom profile named on the AI and email tab does not exist in your Classifence account. Check its spelling.', 'classifence' );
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
		echo '<tr id="cf-visitor-addresses"><th scope="row">' . esc_html__( 'How visitors reach your site', 'classifence' ) . '</th><td>';
		echo '<p class="cf-setting-why">' . esc_html__( 'Rate limits, login lockout, country rules, lead locations and the activity log all go by each visitor\'s own address. Choose how requests reach this server: if a CDN or proxy sits in front and this says "directly", every visitor looks like the proxy, so one spammer can get everyone paused; the wrong proxy setting lets attackers fake their address.', 'classifence' ) . '</p>';
		$seen = ClientIp::detect( $_SERVER ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only checks which headers exist.
		if ( '' !== $seen ) {
			echo '<p class="cf-detected">' . esc_html( 'cloudflare' === $seen ? __( 'Detected: your own request came through Cloudflare.', 'classifence' ) : __( 'Detected: your own request came through a proxy (it carries a forwarded-address header).', 'classifence' ) ) . '</p>';
		}
		echo '<fieldset>';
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

		echo '<tr><th scope="row">' . esc_html__( 'Lead locations', 'classifence' ) . '</th><td>';
		printf(
			'<label class="cf-switch-label"><input type="checkbox" class="cf-switch" role="switch" name="%1$s[visitor_insights]" value="1"%2$s> <span>%3$s</span></label>',
			esc_attr( $name ),
			checked( ! empty( $values['visitor_insights'] ), true, false ),
			esc_html__( 'Count where your leads come from, by country, region and city', 'classifence' )
		);
		echo '<p class="description">' . esc_html__( 'For each contact form, registration or comment that the checks let through, the sender\'s IP address is looked up once a day with Classifence (one IP lookup from your plan) and only the place is counted, for the Dashboard\'s "Where your leads come from". Needs an API key. When the month\'s IP lookups run out, leads are counted by country only, from the country database.', 'classifence' ) . '</p>';
		echo '</td></tr>';

		// The emails: weekly report and attack alert.
		echo '<tr id="cf-emails"><th scope="row">' . esc_html__( 'Critical notification emails', 'classifence' ) . '</th><td>';
		echo '<p class="cf-setting-why">' . esc_html__( 'These are how you hear that something needs you: an attack under way, the month\'s Classifence checks running out, or a week that looked different. Keep them on unless someone else watches this site.', 'classifence' ) . '</p>';
		printf(
			'<p class="cf-switch-row"><label class="cf-switch-label"><input type="checkbox" class="cf-switch" role="switch" name="%1$s[weekly_report]" value="1"%2$s> <span>%3$s</span></label></p>',
			esc_attr( $name ),
			checked( ! empty( $values['weekly_report'] ), true, false ),
			esc_html__( 'Weekly report: what was stopped, by reason, and this month\'s use of your plan', 'classifence' )
		);
		printf(
			'<p class="cf-switch-row"><label class="cf-switch-label"><input type="checkbox" class="cf-switch" role="switch" name="%1$s[quota_email]" value="1"%2$s> <span>%3$s</span></label></p>',
			esc_attr( $name ),
			checked( ! empty( $values['quota_email'] ), true, false ),
			esc_html__( 'Checks used up: email me when this month\'s Classifence checks run out, with how to get more', 'classifence' )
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
			// Filled with the site's admin email until another is saved.
			esc_attr( '' !== (string) $values['report_email'] ? (string) $values['report_email'] : (string) get_option( 'admin_email' ) ),
			esc_attr( (string) get_option( 'admin_email' ) )
		);
		echo '<p class="description">' . esc_html__( 'Attack alerts come at most once every 6 hours, and an email about used-up checks at most once a month for each kind. None holds a visitor\'s email, address or message.', 'classifence' ) . '</p>';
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
	 * Save a typed key, then test it. Needs consent: already given, or the
	 * box ticked now.
	 *
	 * @param string $raw    The posted key.
	 * @param bool   $agreed Whether the consent box was ticked.
	 * @return string The notice code to show.
	 */
	public function save_key( $raw, $agreed = false ) {
		if ( 'constant' === $this->options->api_key_source() ) {
			return 'key_locked';
		}
		$key = Options::clean_key( $raw );
		if ( '' === $key ) {
			return 'key_invalid';
		}
		if ( ! Consent::given() && ! $agreed ) {
			return 'consent_needed';
		}
		$this->options->save_api_key( $key );
		// Another key may belong to another account: its own profiles.
		Profiles::forget();
		$this->start( $agreed );
		return 'key_saved';
	}

	/**
	 * Agree to use the key already set (wp-config.php's, or one saved before
	 * consent was asked), then test it.
	 *
	 * @param bool $agreed Whether the consent box was ticked.
	 * @return string The notice code to show.
	 */
	public function agree( $agreed ) {
		if ( 'none' === $this->options->api_key_source() ) {
			return 'key_invalid';
		}
		if ( ! $agreed ) {
			return 'consent_needed';
		}
		$this->start( true );
		return 'agreed';
	}

	/**
	 * Record consent when given now, then use the key: test it, read its
	 * profiles and fetch the country database in the background.
	 *
	 * @param bool $agreed Whether the consent box was ticked.
	 * @return void
	 */
	private function start( $agreed ) {
		if ( $agreed && ! Consent::given() ) {
			Consent::record( get_current_user_id(), time() );
		}
		Connection::test( new Client( $this->options->api_key() ) );
		( new ProfileNotice( $this->options ) )->refresh();
		Updater::schedule_soon();
	}

	/**
	 * Withdraw consent: the key stays, nothing is sent until consent is given again.
	 *
	 * @return string The notice code to show.
	 */
	public function withdraw() {
		Consent::withdraw();
		Connection::forget();
		wp_clear_scheduled_hook( Updater::UPDATE_ACTION );
		return 'consent_withdrawn';
	}

	/**
	 * Remove the saved key, and with it the consent.
	 *
	 * @return string The notice code to show.
	 */
	public function remove_key() {
		if ( 'constant' === $this->options->api_key_source() ) {
			return 'key_locked';
		}
		$this->options->delete_api_key();
		Consent::withdraw();
		Connection::forget();
		Profiles::forget();
		wp_clear_scheduled_hook( Updater::UPDATE_ACTION );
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
		$this->back( $this->save_key( $raw, Consent::posted( wp_unslash( $_POST ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() checked the nonce; posted() only compares one field with '1'.
	}

	/**
	 * Form handler: agree to use the key already set.
	 *
	 * @return void
	 */
	public function handle_agree() {
		$this->guard( 'classifence_agree' );
		$this->back( $this->agree( Consent::posted( wp_unslash( $_POST ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() checked the nonce; posted() only compares one field with '1'.
	}

	/**
	 * Form handler: withdraw consent.
	 *
	 * @return void
	 */
	public function handle_withdraw() {
		$this->guard( 'classifence_withdraw' );
		$this->back( $this->withdraw() );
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
