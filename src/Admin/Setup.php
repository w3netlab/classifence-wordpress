<?php
/**
 * The first-run setup guide.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Connection;
use Classifence\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Four choices on one page, shown from the Classifence Dashboard until they
 * are made or skipped: which forms to protect, a Classifence key (optional),
 * whether to watch in monitor mode first, and the emails. Everything it sets
 * can be changed later in Protection and Settings. It never redirects on
 * activation: a notice on the Plugins screen and WordPress's Dashboard
 * points to it instead.
 */
class Setup {

	const OPTION = 'classifence_setup';

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the guide.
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
		add_action( 'admin_post_classifence_setup', array( $this, 'handle_save' ) );
		add_action( 'admin_post_classifence_setup_skip', array( $this, 'handle_skip' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Whether the guide was finished or skipped.
	 *
	 * @return bool
	 */
	public static function is_done() {
		return in_array( get_option( self::OPTION, '' ), array( 'done', 'skipped' ), true );
	}

	/**
	 * The guide's URL.
	 *
	 * @return string
	 */
	public static function url() {
		return add_query_arg(
			array(
				'page'  => DashboardPage::SLUG,
				'setup' => '1',
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * The skip link's URL, with its nonce.
	 *
	 * @return string
	 */
	public static function skip_url() {
		return wp_nonce_url( add_query_arg( 'action', 'classifence_setup_skip', admin_url( 'admin-post.php' ) ), 'classifence_setup_skip' );
	}

	/**
	 * Whether the Dashboard was asked to show the guide.
	 *
	 * @return bool
	 */
	public static function requested() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- showing the guide changes nothing.
		return ! empty( $_GET['setup'] );
	}

	/**
	 * The forms the guide offers: setting => label and note, for WordPress's
	 * own forms and the form plugins active on this site.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function forms() {
		$forms   = array(
			'protect_comments'      => array( __( 'Comments', 'classifence' ), __( 'Caught comments go to the Spam folder.', 'classifence' ) ),
			'protect_register'      => array( __( 'Registration', 'classifence' ), __( 'Stops fake accounts.', 'classifence' ) ),
			'protect_login'         => array( __( 'Login', 'classifence' ), __( 'Locks out password guessing. Never sent to Classifence.', 'classifence' ) ),
			'protect_lost_password' => array( __( 'Lost password', 'classifence' ), __( 'Stops reset-email floods.', 'classifence' ) ),
		);
		$plugins = array(
			'protect_woocommerce' => array( class_exists( 'WooCommerce' ), 'WooCommerce', __( 'My Account login, registration and lost password.', 'classifence' ) ),
			'protect_cf7'         => array( defined( 'WPCF7_VERSION' ), 'Contact Form 7', __( 'Every form.', 'classifence' ) ),
			'protect_wpforms'     => array( defined( 'WPFORMS_VERSION' ), 'WPForms', __( 'Every form.', 'classifence' ) ),
			'protect_elementor'   => array( defined( 'ELEMENTOR_PRO_VERSION' ), 'Elementor Pro', __( 'Every Form widget.', 'classifence' ) ),
			'protect_fluentforms' => array( defined( 'FLUENTFORM' ) || defined( 'FLUENTFORM_VERSION' ), 'Fluent Forms', __( 'Every form.', 'classifence' ) ),
			'protect_forminator'  => array( class_exists( 'Forminator' ), 'Forminator', __( 'Every form.', 'classifence' ) ),
		);
		foreach ( $plugins as $field => $plugin ) {
			if ( $plugin[0] ) {
				$forms[ $field ] = array( $plugin[1], $plugin[2] );
			}
		}
		return $forms;
	}

	/**
	 * The notice that points to the guide, on the Plugins screen and
	 * WordPress's Dashboard, until it is finished or skipped.
	 *
	 * @return void
	 */
	public function notice() {
		if ( self::is_done() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! in_array( (string) $screen->id, array( 'plugins', 'dashboard' ), true ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p><strong>%1$s</strong> %2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a> <a class="button-link" href="%5$s">%6$s</a></p></div>',
			esc_html__( 'Classifence is protecting your forms.', 'classifence' ),
			esc_html__( 'Take two minutes to choose what it protects and how.', 'classifence' ),
			esc_url( self::url() ),
			esc_html__( 'Set up Classifence', 'classifence' ),
			esc_url( self::skip_url() ),
			esc_html__( 'Skip, keep the defaults', 'classifence' )
		);
	}

	/**
	 * The card on the Classifence Dashboard that points to the guide.
	 *
	 * @return void
	 */
	public static function card() {
		echo '<section class="classifence-card cf-card cf-setup-card">';
		echo '<div><h2 class="cf-card-title">' . esc_html__( 'Set up Classifence', 'classifence' ) . '</h2>';
		echo '<p>' . esc_html__( 'Your forms are already protected with safe defaults. Two minutes here fits Classifence to your site: which forms, a free key for AI spam detection, monitor mode, and emails.', 'classifence' ) . '</p></div>';
		printf(
			'<p class="cf-setup-card-actions"><a class="button button-primary" href="%1$s">%2$s</a> <a class="button cf-button-quiet" href="%3$s">%4$s</a></p>',
			esc_url( self::url() ),
			esc_html__( 'Start setup', 'classifence' ),
			esc_url( self::skip_url() ),
			esc_html__( 'Skip', 'classifence' )
		);
		echo '</section>';
	}

	/**
	 * The guide.
	 *
	 * @return void
	 */
	public function render() {
		$values = $this->options->all();
		$name   = 'classifence';
		Chrome::open( 'dashboard', __( 'Set up Classifence', 'classifence' ), __( 'Four choices; each can be changed later in Protection and Settings.', 'classifence' ) );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cf-setup">';
		wp_nonce_field( 'classifence_setup' );
		echo '<input type="hidden" name="action" value="classifence_setup">';

		// 1. Forms.
		self::step_open( 1, __( 'Which forms should Classifence protect?', 'classifence' ), __( 'The form plugins found on this site are listed. Classifence adds hidden bot traps and its checks to each.', 'classifence' ) );
		echo '<div class="cf-setup-forms">';
		foreach ( self::forms() as $field => $form ) {
			printf(
				'<label class="cf-setup-form"><input type="checkbox" class="cf-switch" role="switch" name="%1$s[%2$s]" value="1"%3$s> <span><strong>%4$s</strong><span class="description">%5$s</span></span></label>',
				esc_attr( $name ),
				esc_attr( $field ),
				checked( ! empty( $values[ $field ] ), true, false ),
				esc_html( $form[0] ),
				esc_html( $form[1] )
			);
		}
		echo '</div>';
		self::step_close();

		// 2. Key.
		self::step_open( 2, __( 'Add a free Classifence key (optional)', 'classifence' ), __( 'Without a key, everything runs on your site. A free key adds country rules (the country database comes through it), and disposable email and AI spam detection, used only after your site\'s own checks pass.', 'classifence' ) );
		$source = $this->options->api_key_source();
		if ( 'constant' === $source ) {
			echo '<p>' . esc_html__( 'Your key is set in wp-config.php. Nothing to do here.', 'classifence' ) . '</p>';
		} else {
			$status = Connection::status();
			if ( 'settings' === $source && ! empty( $status['ok'] ) ) {
				echo '<p class="cf-setup-ok">' . esc_html__( 'A key is saved and working. Paste another only to replace it.', 'classifence' ) . '</p>';
			}
			printf(
				'<p><label for="classifence-setup-key">%1$s</label><br><input type="password" id="classifence-setup-key" name="classifence_api_key" class="regular-text code" autocomplete="off" spellcheck="false" placeholder="clf_live_…"></p>',
				esc_html__( 'API key', 'classifence' )
			);
			printf(
				'<p><a class="button" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a> <a href="%3$s" target="_blank" rel="noopener noreferrer">%4$s</a></p>',
				esc_url( SettingsPage::SIGNUP_URL ),
				esc_html__( 'Create a free account', 'classifence' ),
				esc_url( SettingsPage::KEYS_URL ),
				esc_html__( 'Find your key', 'classifence' )
			);
		}
		self::step_close();

		// 3. Monitor mode.
		self::step_open( 3, __( 'Watch first, or protect from now?', 'classifence' ), __( 'Monitor mode logs what would be stopped without stopping anyone, so you can check the rules fit your visitors.', 'classifence' ) );
		$watch = ! empty( $values['monitor_mode'] ) || ! self::is_done();
		printf(
			'<label class="cf-setup-choice"><input type="radio" name="classifence_monitor" value="on"%1$s> <span><strong>%2$s</strong><span class="description">%3$s</span></span></label>',
			checked( $watch, true, false ),
			esc_html__( 'Watch for a few days first (recommended)', 'classifence' ),
			esc_html__( 'Read the activity log, then turn monitor mode off in Settings, General. The Dashboard reminds you while it is on.', 'classifence' )
		);
		printf(
			'<label class="cf-setup-choice"><input type="radio" name="classifence_monitor" value="off"%1$s> <span><strong>%2$s</strong><span class="description">%3$s</span></span></label>',
			checked( $watch, false, false ),
			esc_html__( 'Protect from now on', 'classifence' ),
			esc_html__( 'Stop spam and bots straight away.', 'classifence' )
		);
		self::step_close();

		// 4. Emails.
		self::step_open( 4, __( 'Emails', 'classifence' ), __( 'Neither holds a visitor\'s email, address or message.', 'classifence' ) );
		printf(
			'<label class="cf-switch-label cf-setup-line"><input type="checkbox" class="cf-switch" role="switch" name="%1$s[weekly_report]" value="1"%2$s> <span>%3$s</span></label>',
			esc_attr( $name ),
			checked( ! empty( $values['weekly_report'] ), true, false ),
			esc_html__( 'A weekly report of what was stopped', 'classifence' )
		);
		printf(
			'<label class="cf-switch-label cf-setup-line"><input type="checkbox" class="cf-switch" role="switch" name="%1$s[attack_alert]" value="1"%2$s> <span>%3$s</span></label>',
			esc_attr( $name ),
			checked( ! empty( $values['attack_alert'] ) || ! self::is_done(), true, false ),
			/* translators: %d: number of submissions. */
			esc_html( sprintf( __( 'An alert when more than %d submissions are stopped in an hour', 'classifence' ), (int) $values['attack_alert_threshold'] ) )
		);
		printf(
			'<p><label>%1$s<br><input type="email" class="regular-text" name="%2$s[report_email]" value="%3$s" placeholder="%4$s"></label></p>',
			esc_html__( 'Send them to', 'classifence' ),
			esc_attr( $name ),
			esc_attr( (string) $values['report_email'] ),
			esc_attr( (string) get_option( 'admin_email' ) )
		);
		self::step_close();

		echo '<p class="cf-setup-submit">';
		submit_button( __( 'Finish setup', 'classifence' ), 'primary', 'submit', false );
		printf( ' <a class="button cf-button-quiet" href="%1$s">%2$s</a>', esc_url( self::skip_url() ), esc_html__( 'Skip, keep the defaults', 'classifence' ) );
		echo '</p></form>';
		Chrome::close();
	}

	/**
	 * Open a numbered step.
	 *
	 * @param int    $number The step's number.
	 * @param string $title  Its question.
	 * @param string $intro  A line under it.
	 * @return void
	 */
	private static function step_open( $number, $title, $intro ) {
		printf(
			'<section class="classifence-card cf-card cf-step"><span class="cf-step-number" aria-hidden="true">%1$d</span><div class="cf-step-body"><h2 class="cf-card-title">%2$s</h2><p class="cf-card-note">%3$s</p>',
			(int) $number,
			esc_html( $title ),
			esc_html( $intro )
		);
	}

	/**
	 * Close a step.
	 *
	 * @return void
	 */
	private static function step_close() {
		echo '</div></section>';
	}

	/**
	 * Save the choices.
	 *
	 * @param array<string, mixed> $post The posted values ($_POST, unslashed).
	 * @return string The notice code: setup_done, or key_invalid when the key was not one.
	 */
	public function save( array $post ) {
		$input  = isset( $post['classifence'] ) && is_array( $post['classifence'] ) ? $post['classifence'] : array();
		$fields = array_merge( array_keys( self::forms() ), array( 'weekly_report', 'attack_alert', 'report_email' ) );
		$clean  = Options::sanitize_fields( $input, $fields );

		$clean['monitor_mode'] = isset( $post['classifence_monitor'] ) && 'on' === $post['classifence_monitor'];
		update_option( Options::OPTION, array_merge( $this->options->all(), $clean ) );
		$this->options->flush();
		update_option( self::OPTION, 'done' );

		$key = isset( $post['classifence_api_key'] ) && is_string( $post['classifence_api_key'] ) ? trim( $post['classifence_api_key'] ) : '';
		if ( '' !== $key && 'constant' !== $this->options->api_key_source() ) {
			return 'key_invalid' === ( new SettingsPage( $this->options ) )->save_key( $key ) ? 'setup_key_invalid' : 'setup_done';
		}
		return 'setup_done';
	}

	/**
	 * Form handler: save the choices.
	 *
	 * @return void
	 */
	public function handle_save() {
		$this->guard( 'classifence_setup' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() checked the nonce; save() checks every value (Options::sanitize_fields, Options::clean_key).
		$post = wp_unslash( $_POST );
		wp_safe_redirect( add_query_arg( 'classifence_notice', $this->save( is_array( $post ) ? $post : array() ), DashboardPage::url() ) );
		exit;
	}

	/**
	 * Form handler: skip the guide.
	 *
	 * @return void
	 */
	public function handle_skip() {
		$this->guard( 'classifence_setup_skip' );
		update_option( self::OPTION, 'skipped' );
		wp_safe_redirect( DashboardPage::url() );
		exit;
	}

	/**
	 * Stop unless an administrator sent the request from this site.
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
}
