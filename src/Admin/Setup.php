<?php
/**
 * The setup guide: a popup, step by step.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Areas;
use Classifence\Connection;
use Classifence\Consent;
use Classifence\Html;
use Classifence\Net\ClientIp;
use Classifence\Options;
use Classifence\Plugin;
use Classifence\Protection\Turnstile;

defined( 'ABSPATH' ) || exit;

/**
 * Six steps, each saved as it is left: the Classifence key ("Continue
 * without a key"), the forms, protect now or watch first, how visitors reach
 * the site, Turnstile (with a warning) and the critical emails. Only the key
 * and Turnstile can be skipped (skippable()); the others are choices with
 * safe defaults already chosen. Progress is kept, so closing the guide and coming
 * back resumes where it stopped.
 *
 * Where it shows (WordPress.org guideline 11):
 * - a notice on other admin screens, for administrators, until setup is
 *   done; each administrator can dismiss it for good;
 * - a card under the header on Classifence's own screens until it is done,
 *   with no dismiss: setup is the plugin's own business there;
 * - a short bar in Classifence's box on WordPress's Dashboard (which anyone
 *   can hide in Screen Options), until every step is done;
 * - the guide itself in a dialog on Classifence's screens (assets/setup.js),
 *   and as one step per page without JavaScript
 *   (?page=classifence-dashboard&setup=1).
 *
 * Nothing is locked: the plugin's local protection runs before and without
 * the guide, and the dialog can always be closed.
 */
class Setup {

	/**
	 * Set to done once every step is.
	 */
	const OPTION = 'classifence_setup';

	/**
	 * Each step reached so far: step => done or skipped.
	 */
	const PROGRESS_OPTION = 'classifence_setup_progress';

	const DONE    = 'done';
	const SKIPPED = 'skipped';

	/**
	 * User meta: the administrator dismissed the notice.
	 */
	const DISMISSED_META = 'classifence_setup_notice_dismissed';

	/**
	 * The admin-post and admin-ajax action that saves a step.
	 */
	const STEP_ACTION = 'classifence_setup_step';

	/**
	 * The admin-ajax action that dismisses the notice.
	 */
	const DISMISS_ACTION = 'classifence_setup_dismiss';

	/**
	 * The query argument that opens the dialog.
	 */
	const OPEN_ARG = 'classifence_setup';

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
		add_action( 'admin_post_' . self::STEP_ACTION, array( $this, 'handle_step' ) );
		add_action( 'wp_ajax_' . self::STEP_ACTION, array( $this, 'handle_step' ) );
		add_action( 'wp_ajax_' . self::DISMISS_ACTION, array( $this, 'handle_dismiss' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_footer', array( $this, 'dialog' ) );
	}

	/**
	 * The steps in order: id => title.
	 *
	 * @return array<string, string>
	 */
	public static function steps() {
		return array(
			'key'       => __( 'Add your free Classifence key (optional)', 'classifence' ),
			'forms'     => __( 'Which forms should Classifence protect?', 'classifence' ),
			'protect'   => __( 'Protect from now, or watch first?', 'classifence' ),
			'visitors'  => __( 'How visitors reach your site', 'classifence' ),
			'turnstile' => __( 'Cloudflare Turnstile', 'classifence' ),
			'emails'    => __( 'Critical notification emails', 'classifence' ),
		);
	}

	/**
	 * Each step's short name, under its dot in the progress bar.
	 *
	 * @return array<string, string>
	 */
	public static function labels() {
		return array(
			'key'       => __( 'Key', 'classifence' ),
			'forms'     => __( 'Forms', 'classifence' ),
			'protect'   => __( 'Protection', 'classifence' ),
			'visitors'  => __( 'Your host', 'classifence' ),
			'turnstile' => __( 'Turnstile', 'classifence' ),
			'emails'    => __( 'Alerts', 'classifence' ),
		);
	}

	/**
	 * Whether a step can be skipped: the key (the service is optional) and
	 * Turnstile (it needs a Cloudflare account). The others are choices
	 * with safe defaults already chosen, so they are saved, never skipped;
	 * how visitors reach the site matters to every check.
	 *
	 * @param string $step The step.
	 * @return bool
	 */
	public static function skippable( $step ) {
		return in_array( $step, array( 'key', 'turnstile' ), true );
	}

	/**
	 * Whether every step is done.
	 *
	 * @return bool
	 */
	public static function is_done() {
		return 'done' === get_option( self::OPTION, '' );
	}

	/**
	 * Each step reached so far, in the steps' order: step => done or skipped.
	 * Before 1.0.3 the option was a list of steps, read here as done.
	 *
	 * @return array<string, string>
	 */
	public static function progress() {
		$stored = get_option( self::PROGRESS_OPTION, array() );
		$out    = array();
		if ( ! is_array( $stored ) ) {
			return $out;
		}
		foreach ( array_keys( self::steps() ) as $step ) {
			if ( isset( $stored[ $step ] ) && in_array( $stored[ $step ], array( self::DONE, self::SKIPPED ), true ) ) {
				$out[ $step ] = (string) $stored[ $step ];
			} elseif ( in_array( $step, $stored, true ) ) {
				$out[ $step ] = self::DONE;
			}
		}
		return $out;
	}

	/**
	 * The steps reached so far, done or skipped.
	 *
	 * @return string[]
	 */
	public static function completed() {
		return array_keys( self::progress() );
	}

	/**
	 * A step's state for the progress bar: done, skipped, or empty when not
	 * reached. A skipped key or Turnstile step counts as done once that is
	 * set up elsewhere (a key with consent; Turnstile on for some form).
	 *
	 * @param string $step The step.
	 * @return string
	 */
	public static function status( $step ) {
		$options = Plugin::instance()->options();
		if ( 'key' === $step && '' !== $options->api_key() ) {
			return self::DONE;
		}
		if ( 'turnstile' === $step && self::turnstile_on( $options ) ) {
			return self::DONE;
		}
		$progress = self::progress();
		return isset( $progress[ $step ] ) ? $progress[ $step ] : '';
	}

	/**
	 * Whether Turnstile shows anywhere: both keys saved and a place chosen.
	 *
	 * @param Options $options The settings.
	 * @return bool
	 */
	private static function turnstile_on( Options $options ) {
		return ( new Turnstile( $options ) )->configured() && array() !== $options->strings( 'turnstile_areas' );
	}

	/**
	 * The first step not done yet; the last when all are.
	 *
	 * @return string
	 */
	public static function next_step() {
		$done = self::completed();
		foreach ( array_keys( self::steps() ) as $step ) {
			if ( ! in_array( $step, $done, true ) ) {
				return $step;
			}
		}
		// Every step reached: the first one skipped.
		$skipped = self::skipped();
		return array() === $skipped ? 'emails' : $skipped[0];
	}

	/**
	 * The steps skipped and not set up since, in order.
	 *
	 * @return string[]
	 */
	public static function skipped() {
		$out = array();
		foreach ( array_keys( self::steps() ) as $step ) {
			if ( self::SKIPPED === self::status( $step ) ) {
				$out[] = $step;
			}
		}
		return $out;
	}

	/**
	 * Whether setup is complete: the guide finished and every step done, none
	 * skipped. Until then the card stays on Classifence's screens and the
	 * guide can be opened from it.
	 *
	 * @return bool
	 */
	public static function is_complete() {
		return self::is_done() && array() === self::skipped();
	}

	/**
	 * Mark a step done or skipped (a done step stays done); the guide is
	 * finished when every step is one or the other.
	 *
	 * @param string $step  The step.
	 * @param string $state done or skipped.
	 * @return void
	 */
	private static function complete( $step, $state = self::DONE ) {
		$progress = self::progress();
		if ( ! isset( $progress[ $step ] ) || self::DONE === $state ) {
			$progress[ $step ] = $state;
		}
		update_option( self::PROGRESS_OPTION, $progress, false );
		if ( count( $progress ) === count( self::steps() ) ) {
			update_option( self::OPTION, 'done' );
		}
	}

	/**
	 * The one-step-per-page guide (without JavaScript).
	 *
	 * @param string $step A step; the next one by default.
	 * @return string
	 */
	public static function url( $step = '' ) {
		$args = array(
			'page'  => DashboardPage::SLUG,
			'setup' => '1',
		);
		if ( '' !== $step ) {
			$args['step'] = $step;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * The Classifence Dashboard with the guide's dialog open.
	 *
	 * @return string
	 */
	public static function open_url() {
		return add_query_arg( self::OPEN_ARG, 'open', DashboardPage::url() );
	}

	/**
	 * Whether the Dashboard was asked for the one-step-per-page guide.
	 *
	 * @return bool
	 */
	public static function requested() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- showing the guide changes nothing.
		return ! empty( $_GET['setup'] );
	}

	/**
	 * Whether the current screen is one of Classifence's.
	 *
	 * @return bool
	 */
	private static function on_our_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen && Menu::is_ours( (string) $screen->id );
	}

	/**
	 * Whether this administrator should see the notice on this screen.
	 *
	 * @return bool
	 */
	public static function notice_due() {
		if ( self::is_done() || ! current_user_can( 'manage_options' ) || self::on_our_screen() ) {
			return false;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		// Not over WordPress's own update and network screens.
		if ( null !== $screen && ( in_array( (string) $screen->id, array( 'update-core', 'update', 'upgrade' ), true ) || ! empty( $screen->is_network ) ) ) {
			return false;
		}
		return ! get_user_meta( get_current_user_id(), self::DISMISSED_META, true );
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
	 * The notice on other admin screens, until setup is done or this
	 * administrator dismisses it.
	 *
	 * @return void
	 */
	public function notice() {
		if ( ! self::notice_due() ) {
			return;
		}
		printf(
			'<div id="classifence-setup-notice" class="notice notice-info is-dismissible cf-setup-notice"><p><strong>%1$s</strong> %2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a></p></div>',
			esc_html__( 'Classifence is guarding your forms with safe defaults.', 'classifence' ),
			esc_html__( 'Two minutes of setup adds what matters most: a free key for AI spam detection and fake-email checks, the forms to protect, and alerts when something needs you.', 'classifence' ),
			esc_url( self::open_url() ),
			esc_html__( 'Set up Classifence', 'classifence' )
		);
	}

	/**
	 * The card on Classifence's screens until setup is complete, with the
	 * guide's progress bar (each dot opens its step). While the guide is not
	 * finished it invites to start or continue; afterwards, while a step is
	 * skipped, it says how many and opens the first. It is not a notice and
	 * only Classifence's own screens show it, so it has no dismiss: it goes
	 * when every step is done.
	 *
	 * @return void
	 */
	public static function card() {
		$finished = self::is_done();
		$skipped  = self::skipped();
		$reached  = count( self::completed() );
		echo '<section class="classifence-card cf-card cf-setup-card' . ( $finished ? ' is-remaining' : '' ) . '">';
		echo '<div class="cf-setup-card-head"><div class="cf-setup-card-text">';
		if ( $finished ) {
			$count = count( $skipped );
			/* translators: %d: how many setup steps were skipped. */
			echo '<h2 class="cf-card-title">' . esc_html( sprintf( _n( '%d setup step skipped', '%d setup steps skipped', $count, 'classifence' ), $count ) ) . '</h2>';
			$text = __( 'Your forms are protected with safe defaults. Finish the skipped steps to get the most out of Classifence.', 'classifence' );
			if ( in_array( 'key', $skipped, true ) ) {
				$text .= ' ' . __( 'Your free key turns on AI spam detection and fake email checks.', 'classifence' );
			}
			if ( in_array( 'turnstile', $skipped, true ) ) {
				$text .= ' ' . __( 'Turnstile stops bots before they reach any check.', 'classifence' );
			}
			echo '<p>' . esc_html( $text ) . '</p>';
			/* translators: %d: how many setup steps are left. */
			$button = sprintf( _n( 'Finish %d step', 'Finish %d steps', $count, 'classifence' ), $count );
		} else {
			echo '<h2 class="cf-card-title">' . esc_html( 0 === $reached ? __( 'Set up Classifence', 'classifence' ) : __( 'Finish setting up Classifence', 'classifence' ) ) . '</h2>';
			echo '<p>' . esc_html__( 'Your forms are already protected with safe defaults. The guide adds your free key, which forms to guard, Turnstile and the alerts that matter, in about two minutes.', 'classifence' ) . '</p>';
			$button = 0 === $reached ? __( 'Start setup', 'classifence' ) : __( 'Continue setup', 'classifence' );
		}
		echo '</div>';
		printf(
			'<p class="cf-setup-card-actions"><a class="button button-primary" href="%1$s" data-cf-setup-open>%2$s</a></p>',
			esc_url( self::url() ),
			esc_html( $button )
		);
		echo '</div>';
		self::stepper( $finished ? '' : self::next_step(), __( 'Next', 'classifence' ) );
		echo '</section>';
	}

	/**
	 * The setup bar for Classifence's box on WordPress's Dashboard: one short
	 * line, one button and the six steps' states. Nothing once setup is
	 * complete.
	 *
	 * @return void
	 */
	public static function bar() {
		if ( self::is_complete() ) {
			return;
		}
		$steps   = self::labels();
		$skipped = self::skipped();
		$left    = 0;
		foreach ( array_keys( $steps ) as $step ) {
			$left += self::DONE === self::status( $step ) ? 0 : 1;
		}
		$why = __( 'Your forms are already protected.', 'classifence' );
		if ( self::is_done() ) {
			$why = in_array( 'key', $skipped, true ) ? __( 'A free key adds AI spam checks.', 'classifence' ) : __( 'Turnstile stops bots early.', 'classifence' );
		}
		echo '<div class="cfw-setup"><div class="cfw-setup-head"><p><strong>';
		/* translators: %d: how many setup steps are left. */
		echo esc_html( sprintf( _n( '%d setup step left.', '%d setup steps left.', $left, 'classifence' ), $left ) );
		echo '</strong> ' . esc_html( $why ) . '</p>';
		printf(
			'<a class="button" href="%1$s">%2$s</a></div><ol class="cfw-steps">',
			esc_url( self::open_url() ),
			/* translators: %d: how many setup steps are left. */
			esc_html( sprintf( _n( 'Finish %d step', 'Finish %d steps', $left, 'classifence' ), $left ) )
		);
		$number = 0;
		foreach ( $steps as $step => $label ) {
			$state = self::status( $step );
			$words = array(
				/* translators: %s: a setup step's short name, such as Key. */
				self::DONE    => __( '%s: done', 'classifence' ),
				/* translators: %s: a setup step's short name, such as Key. */
				self::SKIPPED => __( '%s: skipped', 'classifence' ),
				/* translators: %s: a setup step's short name, such as Key. */
				''            => __( '%s: not done yet', 'classifence' ),
			);
			++$number;
			printf(
				'<li class="cfw-step%1$s"><span class="cfw-step-dot" aria-hidden="true">%2$s</span><span aria-hidden="true">%3$s</span><span class="screen-reader-text">%4$s</span></li>',
				esc_attr( self::state_classes( $state ) ),
				'' === $state ? esc_html( number_format_i18n( $number ) ) : wp_kses( self::icon( self::DONE === $state ? 'check' : 'skip' ), Chrome::svg_tags() ),
				esc_html( $label ),
				esc_html( sprintf( $words[ $state ], $label ) )
			);
		}
		echo '</ol></div>';
	}

	/**
	 * The guide's script on Classifence's screens; the notice's on others.
	 *
	 * @param string $hook_suffix The admin page.
	 * @return void
	 */
	public function enqueue( $hook_suffix ) {
		if ( self::is_complete() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( Menu::is_ours( $hook_suffix ) ) {
			wp_enqueue_script( 'classifence-setup', plugins_url( 'assets/setup.js', CLASSIFENCE_FILE ), array(), CLASSIFENCE_VERSION, array( 'in_footer' => true ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- opening the guide changes nothing.
			$open = isset( $_GET[ self::OPEN_ARG ] ) && 'open' === sanitize_key( wp_unslash( $_GET[ self::OPEN_ARG ] ) );
			wp_localize_script(
				'classifence-setup',
				'classifenceSetup',
				array(
					'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
					'open'            => $open ? '1' : '',
					'openArg'         => self::OPEN_ARG,
					'turnstileScript' => Turnstile::SCRIPT_URL,
					'saving'          => __( 'Saving…', 'classifence' ),
					'failed'          => __( 'That did not save. Check your connection and try again.', 'classifence' ),
					'skipConfirm'     => __( 'Skip anyway', 'classifence' ),
				)
			);
			return;
		}
		if ( self::notice_due() ) {
			wp_enqueue_script( 'classifence-setup-notice', plugins_url( 'assets/setup-notice.js', CLASSIFENCE_FILE ), array(), CLASSIFENCE_VERSION, array( 'in_footer' => true ) );
			wp_localize_script(
				'classifence-setup-notice',
				'classifenceSetupNotice',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'action'  => self::DISMISS_ACTION,
					'nonce'   => wp_create_nonce( self::DISMISS_ACTION ),
				)
			);
		}
	}

	/**
	 * The guide's dialog, at the foot of Classifence's screens until setup
	 * is done.
	 *
	 * @return void
	 */
	public function dialog() {
		if ( self::is_complete() || ! current_user_can( 'manage_options' ) || ! self::on_our_screen() || self::requested() ) {
			return;
		}
		$steps = self::steps();
		$next  = self::next_step();
		echo '<dialog id="cf-setup-dialog" class="cf-app cf-wizard cf-wizard-dialog" aria-labelledby="cf-wizard-brand" data-next="' . esc_attr( $next ) . '">';
		echo '<div class="cf-wizard-head">';
		echo wp_kses( Chrome::logo_svg(), Chrome::svg_tags() );
		echo '<span id="cf-wizard-brand" class="cf-wizard-brand">' . esc_html__( 'Set up Classifence', 'classifence' ) . '</span>';
		echo '<span class="cf-wizard-time">' . esc_html__( 'About 2 minutes', 'classifence' ) . '</span>';
		printf( '<button type="button" class="cf-wizard-close" data-cf-setup-close aria-label="%1$s">&times;</button></div>', esc_attr__( 'Close: finish later', 'classifence' ) );
		echo '<div class="cf-wizard-progress">';
		self::stepper( $next );
		echo '</div>';
		echo '<div class="cf-wizard-body">';
		foreach ( array_keys( $steps ) as $step ) {
			$this->render_step( $step, $step !== $next );
		}
		echo '<section class="cf-wizard-step cf-wizard-finish" data-step="finish" hidden><div class="cf-wizard-main">';
		echo '<div class="cf-wizard-done-mark" aria-hidden="true">' . wp_kses( self::icon( 'check' ), Chrome::svg_tags() ) . '</div>';
		echo '<h2>' . esc_html__( 'Classifence is set up', 'classifence' ) . '</h2>';
		echo '<p>' . esc_html__( 'Your forms are protected, and you will hear from Classifence when something needs you. Everything you chose can be changed in Protection and Settings.', 'classifence' ) . '</p>';
		echo '<ul class="cf-wizard-summary">';
		foreach ( $steps as $step => $title ) {
			printf(
				'<li class="cf-summary-item%1$s" data-step="%2$s"><span class="cf-summary-icon" aria-hidden="true">%3$s%4$s</span><span class="cf-summary-title">%5$s<span class="screen-reader-text cf-sr-skipped">: %6$s</span></span><a class="cf-link" href="%7$s" data-cf-setup-go="%2$s">%8$s</a></li>',
				esc_attr( self::state_classes( self::status( $step ) ) ),
				esc_attr( $step ),
				wp_kses( self::icon( 'check' ), Chrome::svg_tags() ),
				wp_kses( self::icon( 'skip' ), Chrome::svg_tags() ),
				esc_html( $title ),
				esc_html__( 'skipped', 'classifence' ),
				esc_url( self::url( $step ) ),
				esc_html__( 'Finish this step', 'classifence' )
			);
		}
		echo '</ul></div>';
		printf( '<div class="cf-wizard-actions cf-wizard-actions-center"><a class="button button-primary" href="%1$s">%2$s</a></div>', esc_url( DashboardPage::url() ), esc_html__( 'Open the Dashboard', 'classifence' ) );
		echo '</section></div></dialog>';
	}

	/**
	 * The progress bar: a dot per step, joined by a line that fills up to
	 * the furthest step reached. Done steps are green with a check, skipped
	 * ones amber, the current one ringed. Each dot links to its step (one per
	 * page without JavaScript; setup.js shows it in the dialog). Every state's
	 * words are in the markup, and the classes choose which shows, so the
	 * script only switches classes.
	 *
	 * @param string $current The step shown, or none.
	 * @param string $now     The word under the current step: Now in the guide, Next on the card.
	 * @return void
	 */
	private static function stepper( $current, $now = '' ) {
		$steps   = self::steps();
		$labels  = self::labels();
		$keys    = array_keys( $steps );
		$current = in_array( $current, $keys, true ) ? $current : '';
		$far     = '' === $current ? count( $keys ) - 1 : (int) array_search( $current, $keys, true );
		foreach ( $keys as $i => $step ) {
			if ( '' !== self::status( $step ) ) {
				$far = max( $far, $i );
			}
		}
		printf(
			'<nav class="cf-stepper" aria-label="%1$s" style="--cf-steps: %2$d; --cf-progress: %3$s;"><div class="cf-stepper-track" aria-hidden="true"><span class="cf-stepper-fill"></span></div><ol class="cf-stepper-list">',
			esc_attr__( 'Setup steps', 'classifence' ),
			count( $keys ),
			esc_attr( number_format( $far / max( 1, count( $keys ) - 1 ), 4, '.', '' ) )
		);
		foreach ( $keys as $i => $step ) {
			$is_current = $step === $current;
			printf(
				'<li class="cf-stepper-item%1$s" data-step="%2$s"><a class="cf-stepper-link" href="%3$s" data-cf-setup-go="%2$s"%4$s>'
				. '<span class="cf-stepper-dot" aria-hidden="true"><span class="cf-stepper-num">%5$d</span>%6$s%7$s</span>'
				. '<span class="cf-stepper-label" aria-hidden="true">%8$s</span>'
				. '<span class="cf-stepper-state" aria-hidden="true"><span class="cf-st-done">%9$s</span><span class="cf-st-skipped">%10$s</span><span class="cf-st-now">%11$s</span></span>'
				. '<span class="screen-reader-text"><span class="cf-sr-todo">%12$s</span><span class="cf-sr-done">%13$s</span><span class="cf-sr-skipped">%14$s</span></span>'
				. '</a></li>',
				esc_attr( self::state_classes( self::status( $step ) ) . ( $is_current ? ' is-current' : '' ) ),
				esc_attr( $step ),
				esc_url( self::url( $step ) ),
				$is_current ? ' aria-current="step"' : '',
				(int) $i + 1,
				wp_kses( self::icon( 'check' ), Chrome::svg_tags() ),
				wp_kses( self::icon( 'skip' ), Chrome::svg_tags() ),
				esc_html( $labels[ $step ] ),
				esc_html__( 'Done', 'classifence' ),
				esc_html__( 'Skipped', 'classifence' ),
				esc_html( '' === $now ? __( 'Now', 'classifence' ) : $now ),
				/* translators: %s: a setup step's short name, such as Key. */
				esc_html( sprintf( __( '%s: not done yet', 'classifence' ), $labels[ $step ] ) ),
				/* translators: %s: a setup step's short name, such as Key. */
				esc_html( sprintf( __( '%s: done', 'classifence' ), $labels[ $step ] ) ),
				/* translators: %s: a setup step's short name, such as Key. */
				esc_html( sprintf( __( '%s: skipped', 'classifence' ), $labels[ $step ] ) )
			);
		}//end foreach
		echo '</ol></nav>';
	}

	/**
	 * The classes for a step's state.
	 *
	 * @param string $state done, skipped or empty.
	 * @return string
	 */
	private static function state_classes( $state ) {
		if ( self::DONE === $state ) {
			return ' is-done';
		}
		return self::SKIPPED === $state ? ' is-skipped' : '';
	}

	/**
	 * A small icon for the progress bar and the summary.
	 *
	 * @param string $name check or skip.
	 * @return string SVG.
	 */
	private static function icon( $name ) {
		if ( 'skip' === $name ) {
			return '<svg class="cf-icon-skip" width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M4 3.5v9l6-4.5z" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="M12 3.5v9" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>';
		}
		return '<svg class="cf-icon-check" width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M3.5 8.5l3 3 6-7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
	}

	/**
	 * The guide one step per page, for browsers without JavaScript.
	 *
	 * @return void
	 */
	public function render() {
		$steps = self::steps();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing a step changes nothing.
		$step = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '';
		if ( ! isset( $steps[ $step ] ) ) {
			$step = self::next_step();
		}
		Chrome::open( 'dashboard', __( 'Set up Classifence', 'classifence' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a message after a redirect.
		$message = isset( $_GET['setup_message'] ) ? sanitize_text_field( wp_unslash( $_GET['setup_message'] ) ) : '';
		if ( '' !== $message ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . '</p></div>';
		}
		if ( self::is_done() ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Classifence is set up. Everything you chose can be changed in Protection and Settings.', 'classifence' ) . '</p></div>';
		}
		echo '<div class="classifence-card cf-wizard cf-wizard-page">';
		self::stepper( $step );
		$this->render_step( $step, false );
		echo '</div>';
		Chrome::close();
	}

	/**
	 * One step: a form that saves through admin-post, which setup.js sends
	 * through admin-ajax instead.
	 *
	 * @param string $step   The step.
	 * @param bool   $hidden Whether it starts hidden (the dialog shows one at a time).
	 * @return void
	 */
	private function render_step( $step, $hidden ) {
		$steps = self::steps();
		$keys  = array_keys( $steps );
		$index = (int) array_search( $step, $keys, true );
		printf(
			'<form class="cf-wizard-step" data-step="%1$s" method="post" action="%2$s"%3$s>',
			esc_attr( $step ),
			esc_url( admin_url( 'admin-post.php' ) ),
			$hidden ? ' hidden' : ''
		);
		wp_nonce_field( self::STEP_ACTION, '_wpnonce', false );
		printf( '<input type="hidden" name="action" value="%1$s"><input type="hidden" name="step" value="%2$s">', esc_attr( self::STEP_ACTION ), esc_attr( $step ) );
		echo '<div class="cf-wizard-main">';
		/* translators: 1: this step's number, 2: all steps. */
		echo '<p class="cf-wizard-count">' . esc_html( sprintf( __( 'Step %1$d of %2$d', 'classifence' ), $index + 1, count( $steps ) ) ) . '</p>';
		echo '<h2>' . esc_html( $steps[ $step ] ) . '</h2>';
		$method = 'step_' . $step;
		$this->$method();
		echo '<p class="cf-wizard-message" role="status" aria-live="polite"></p>';
		echo '</div>';
		echo '<div class="cf-wizard-actions">';
		if ( $index > 0 ) {
			printf( '<a class="button cf-button-quiet" href="%1$s" data-cf-setup-back>%2$s</a>', esc_url( self::url( $keys[ $index - 1 ] ) ), esc_html__( 'Back', 'classifence' ) );
		}
		echo '<span class="cf-wizard-spacer"></span>';
		if ( self::skippable( $step ) ) {
			printf(
				'<button type="submit" class="button cf-button-quiet" name="op" value="skip"%1$s>%2$s</button>',
				'turnstile' === $step ? ' data-cf-confirm' : '',
				'key' === $step ? esc_html__( 'Continue without a key', 'classifence' ) : esc_html__( 'Skip', 'classifence' )
			);
		}
		$label = 'emails' === $step ? __( 'Finish', 'classifence' ) : __( 'Save and continue', 'classifence' );
		if ( 'key' === $step ) {
			$label = __( 'Save and test the key', 'classifence' );
		} elseif ( 'turnstile' === $step ) {
			$label = __( 'Save the keys', 'classifence' );
		}
		printf( '<button type="submit" class="button button-primary" name="op" value="save">%s</button>', esc_html( $label ) );
		echo '</div></form>';
	}

	/**
	 * Step: the key, with what it adds.
	 *
	 * @return void
	 */
	private function step_key() {
		echo '<p class="cf-wizard-lead">' . esc_html__( 'Classifence\'s strongest checks run on its service: they read each message the way a person would and know thousands of throwaway email domains. A free key turns them on; nothing about your visitors is sent until you add one. You can also continue without it and add it any time.', 'classifence' ) . '</p>';
		echo '<div class="cf-wizard-compare">';
		echo '<div class="cf-wizard-col is-without"><h3>' . esc_html__( 'Without a key', 'classifence' ) . '</h3><ul>';
		foreach ( array(
			array( true, __( 'Bot traps, rate limits and login lockout', 'classifence' ) ),
			array( true, __( 'Your own block lists', 'classifence' ) ),
			array( false, __( 'Spam written by people gets through', 'classifence' ) ),
			array( false, __( 'Temporary email addresses get through', 'classifence' ) ),
			array( false, __( 'No lead locations or smart routing', 'classifence' ) ),
		) as $line ) {
			printf( '<li class="%1$s">%2$s</li>', $line[0] ? 'is-yes' : 'is-no', esc_html( $line[1] ) );
		}
		echo '</ul></div>';
		echo '<div class="cf-wizard-col is-with"><h3>' . esc_html__( 'With a free key', 'classifence' ) . '</h3><ul>';
		foreach ( array(
			__( 'AI spam detection on comments and contact forms', 'classifence' ),
			__( 'Disposable and fake email addresses refused', 'classifence' ),
			__( 'Country rules, from a database kept on your site', 'classifence' ),
			__( 'Lead locations: where your leads come from', 'classifence' ),
			__( 'Smart routing: each message to the right team', 'classifence' ),
		) as $line ) {
			echo '<li class="is-yes">' . esc_html( $line ) . '</li>';
		}
		echo '</ul></div></div>';

		$source = $this->options->api_key_source();
		$status = Connection::status();
		echo '<div class="cf-wizard-keybox">';
		if ( 'constant' === $source ) {
			echo '<p class="cf-wizard-ok">' . esc_html__( 'The key is set in your site\'s configuration. Press the button to test it.', 'classifence' ) . '</p>';
		} else {
			if ( 'settings' === $source && Consent::given() && ! empty( $status['ok'] ) ) {
				echo '<p class="cf-wizard-ok">' . esc_html__( 'A key is saved and working. Paste another only to replace it.', 'classifence' ) . '</p>';
			} elseif ( 'settings' === $source && ! Consent::given() ) {
				echo '<p class="cf-wizard-ok">' . esc_html__( 'A key is saved. Tick the box to agree, then press the button. Paste another only to replace it.', 'classifence' ) . '</p>';
			}
			echo '<label class="cf-wizard-label" for="cf-wizard-key">' . esc_html__( 'Your Classifence API key', 'classifence' ) . '</label>';
			echo '<input type="password" id="cf-wizard-key" name="classifence_api_key" class="regular-text code" autocomplete="off" spellcheck="false" placeholder="clf_live_…">';
		}
		if ( Consent::given() ) {
			echo '<p class="cf-consent-given">' . esc_html( Consent::given_text() ) . '</p>';
		} else {
			echo wp_kses( Consent::checkbox( 'cf-wizard-consent' ), Html::allowed() );
		}
		if ( 'constant' !== $source ) {
			printf(
				'<p class="cf-wizard-links">%1$s %2$s</p>',
				wp_kses( Upgrade::link( SettingsPage::SIGNUP_URL, __( 'Create a free account', 'classifence' ), 'button' ), Html::allowed() ),
				wp_kses( Upgrade::link( SettingsPage::KEYS_URL, __( 'Already have one? Find your key', 'classifence' ), 'cf-link' ), Html::allowed() )
			);
		}
		echo '</div>';
	}

	/**
	 * Step: the forms, all on by default.
	 *
	 * @return void
	 */
	private function step_forms() {
		$values = $this->options->all();
		echo '<p class="cf-wizard-lead">' . esc_html__( 'Recommended: keep every form on. Bots try them all, and Classifence adds hidden traps and its checks to each without changing how they look.', 'classifence' ) . '</p>';
		echo '<div class="cf-setup-forms">';
		foreach ( self::forms() as $field => $form ) {
			printf(
				'<label class="cf-setup-form"><input type="checkbox" class="cf-switch" role="switch" name="classifence[%1$s]" value="1"%2$s> <span><strong>%3$s</strong><span class="description">%4$s</span></span></label>',
				esc_attr( $field ),
				checked( ! empty( $values[ $field ] ), true, false ),
				esc_html( $form[0] ),
				esc_html( $form[1] )
			);
		}
		echo '</div>';
	}

	/**
	 * Step: protect now (recommended) or watch first.
	 *
	 * @return void
	 */
	private function step_protect() {
		$watch = (bool) $this->options->get( 'monitor_mode' );
		echo '<p class="cf-wizard-lead">' . esc_html__( 'Spam does not wait, so Classifence protects from the first submission. Monitor mode only logs what would be stopped, for when you want to see first.', 'classifence' ) . '</p>';
		printf(
			'<label class="cf-setup-choice"><input type="radio" name="classifence_monitor" value="protect"%1$s> <span><strong>%2$s</strong><span class="description">%3$s</span></span></label>',
			checked( $watch, false, false ),
			esc_html__( 'Protect from now on (recommended)', 'classifence' ),
			esc_html__( 'Stop spam and bots straight away. Every stop is in the activity log, with one-click fixes if one was a mistake.', 'classifence' )
		);
		printf(
			'<label class="cf-setup-choice"><input type="radio" name="classifence_monitor" value="watch"%1$s> <span><strong>%2$s</strong><span class="description">%3$s</span></span></label>',
			checked( $watch, true, false ),
			esc_html__( 'Watch first', 'classifence' ),
			esc_html__( 'Log what would be stopped, but let everything through, until you turn monitor mode off in Settings, General.', 'classifence' )
		);
	}

	/**
	 * Step: how visitors reach the site, with what this request shows.
	 *
	 * @return void
	 */
	private function step_visitors() {
		$seen    = ClientIp::detect( $_SERVER ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only checks which headers exist.
		$current = (string) $this->options->get( 'proxy_mode' );
		$choice  = in_array( 'visitors', self::completed(), true ) ? $current : ( 'cloudflare' === $seen ? 'cloudflare' : ( 'proxy' === $seen ? 'custom' : $current ) );
		echo '<p class="cf-wizard-lead">' . esc_html__( 'Rate limits, login lockout, country rules and lead locations go by each visitor\'s own address. If a CDN or proxy sits in front of your site and Classifence does not know, every visitor looks like the proxy, and one spammer can get everyone paused.', 'classifence' ) . '</p>';
		if ( '' !== $seen ) {
			echo '<p class="cf-detected">' . esc_html( 'cloudflare' === $seen ? __( 'Detected: your own request came through Cloudflare.', 'classifence' ) : __( 'Detected: your own request came through a proxy.', 'classifence' ) ) . '</p>';
		}
		foreach ( array(
			'direct'     => array( __( 'Visitors reach this server directly', 'classifence' ), __( 'The usual case without a CDN or proxy in front of the site.', 'classifence' ) ),
			'cloudflare' => array( __( 'Behind Cloudflare', 'classifence' ), __( 'The address comes from Cloudflare, only for requests that really came through it.', 'classifence' ) ),
			'custom'     => array( __( 'Behind another proxy or load balancer', 'classifence' ), __( 'Add your proxies\' addresses afterwards in Settings, General; until then, the address the server sees is used.', 'classifence' ) ),
		) as $mode => $text ) {
			printf(
				'<label class="cf-setup-choice"><input type="radio" name="classifence_proxy" value="%1$s"%2$s> <span><strong>%3$s</strong><span class="description">%4$s</span></span></label>',
				esc_attr( $mode ),
				checked( $choice, $mode, false ),
				esc_html( $text[0] ),
				esc_html( $text[1] )
			);
		}
	}

	/**
	 * Step: Turnstile, strongly recommended; login is added once a check
	 * with the keys has passed.
	 *
	 * @return void
	 */
	private function step_turnstile() {
		echo '<p class="cf-wizard-lead">' . esc_html__( 'A free Cloudflare check that tells people from bots before anything else runs, usually without a puzzle. Create a widget for this site\'s domain in Cloudflare (no Cloudflare hosting needed) and paste its two keys.', 'classifence' ) . '</p>';
		echo '<div class="cf-wizard-warn"><strong>' . esc_html__( 'Highly recommended, to get the most out of Classifence.', 'classifence' ) . '</strong> ';
		echo esc_html__( 'Without it, more bots get past the traps and reach the AI checks.', 'classifence' );
		// Unless the plan is known to be paid: the dialog may be drawn before the key is tested.
		if ( in_array( Upgrade::tier( Connection::status() ), array( '', 'free' ), true ) ) {
			echo ' ' . esc_html__( 'On the free plan, they use up your monthly AI checks much sooner.', 'classifence' );
		}
		echo '</div>';
		echo wp_kses( '<p>' . Upgrade::link( 'https://dash.cloudflare.com/?to=/:account/turnstile', __( 'Open Turnstile in Cloudflare', 'classifence' ), 'cf-link cf-icon-external' ) . '</p>', Html::allowed() ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- a link for the site owner, nothing is loaded from it.
		$site_locked   = defined( 'CLASSIFENCE_TURNSTILE_SITE_KEY' );
		$secret_locked = defined( 'CLASSIFENCE_TURNSTILE_SECRET_KEY' );
		echo '<div class="cf-wizard-pair">';
		if ( $site_locked ) {
			echo '<p>' . esc_html__( 'Site key: set in your site\'s configuration.', 'classifence' ) . '</p>';
		} else {
			printf( '<label class="cf-wizard-label">%1$s<input type="text" class="regular-text code" name="turnstile_site_key" value="%2$s" autocomplete="off" spellcheck="false" placeholder="0x…"></label>', esc_html__( 'Site key', 'classifence' ), esc_attr( (string) $this->options->get( 'turnstile_site_key' ) ) );
		}
		if ( $secret_locked ) {
			echo '<p>' . esc_html__( 'Secret key: set in your site\'s configuration.', 'classifence' ) . '</p>';
		} else {
			printf(
				'<label class="cf-wizard-label">%1$s<input type="password" class="regular-text code" name="turnstile_secret" autocomplete="off" spellcheck="false" placeholder="%2$s"></label>',
				esc_html__( 'Secret key', 'classifence' ),
				esc_attr( '' !== $this->options->turnstile_secret() ? __( 'Saved. Paste a new one to replace it.', 'classifence' ) : '0x…' )
			);
		}
		echo '</div>';
		echo '<div class="cf-wizard-check" hidden><p>' . esc_html__( 'Last step: complete the check below. Once Cloudflare accepts it, Turnstile is switched on for every form, login included.', 'classifence' ) . '</p><div class="cf-wizard-widget"></div></div>';
		echo '<p class="cf-wizard-skipnote" hidden>' . esc_html__( 'Skip Turnstile? Bots that pass the traps will reach the AI checks. You can add it any time in Protection, Turnstile.', 'classifence' ) . '</p>';
	}

	/**
	 * Step: the critical emails, all on, to the admin email.
	 *
	 * @return void
	 */
	private function step_emails() {
		$values = $this->options->all();
		$email  = '' !== (string) $values['report_email'] ? (string) $values['report_email'] : (string) get_option( 'admin_email' );
		echo '<p class="cf-wizard-lead">' . esc_html__( 'How you hear that something needs you. None holds a visitor\'s email, address or message.', 'classifence' ) . '</p>';
		foreach ( array(
			'attack_alert'  => array( __( 'Attack alert', 'classifence' ), __( 'When more submissions than you choose are stopped in an hour, so you can act while it is happening. At most one every 6 hours.', 'classifence' ) ),
			'quota_email'   => array( __( 'Checks used up', 'classifence' ), __( 'When this month\'s Classifence checks run out, so spam does not slip through unnoticed.', 'classifence' ) ),
			'weekly_report' => array( __( 'Weekly report', 'classifence' ), __( 'What was stopped and why, and this month\'s use of your plan.', 'classifence' ) ),
		) as $field => $text ) {
			printf(
				'<label class="cf-setup-form"><input type="checkbox" class="cf-switch" role="switch" name="classifence[%1$s]" value="1"%2$s> <span><strong>%3$s</strong><span class="description">%4$s</span></span></label>',
				esc_attr( $field ),
				// Recommended on: all three are switched on until this step has been saved once.
				checked( ! empty( $values[ $field ] ) || ! in_array( 'emails', self::completed(), true ), true, false ),
				esc_html( $text[0] ),
				esc_html( $text[1] )
			);
		}
		printf(
			'<div class="cf-wizard-pair"><label class="cf-wizard-label">%1$s<input type="number" class="small-text" min="10" max="10000" name="classifence[attack_alert_threshold]" value="%2$d"></label><label class="cf-wizard-label">%3$s<input type="email" class="regular-text" name="classifence[report_email]" value="%4$s"></label></div>',
			esc_html__( 'Alert after this many stops in an hour', 'classifence' ),
			(int) $values['attack_alert_threshold'],
			esc_html__( 'Send them to', 'classifence' ),
			esc_attr( $email )
		);
	}

	/**
	 * Save one step.
	 *
	 * @param string               $step The step.
	 * @param string               $op   save, skip or verify (Turnstile's check).
	 * @param array<string, mixed> $post The posted values, unslashed.
	 * @return array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string}
	 */
	public function save_step( $step, $op, array $post ) {
		$steps  = self::steps();
		$result = array(
			'ok'      => false,
			'message' => '',
			'next'    => '',
			'done'    => false,
		);
		if ( ! isset( $steps[ $step ] ) ) {
			$result['message'] = __( 'That step does not exist.', 'classifence' );
			return $result;
		}
		if ( 'skip' === $op ) {
			if ( ! self::skippable( $step ) ) {
				$result['message'] = __( 'This step cannot be skipped: choose an option and save it.', 'classifence' );
				return $result;
			}
			// With both keys saved, skipping changes nothing: Turnstile stays on
			// where it works, and off while its keys wait for a check.
			if ( 'turnstile' === $step && ! ( new Turnstile( $this->options ) )->configured() ) {
				$this->update( array( 'turnstile_areas' => self::areas_without_login() ) );
			}
			return $this->advance( $step, $result, self::SKIPPED );
		}
		$method = 'save_' . $step;
		return $this->$method( $op, $post, $result );
	}

	/**
	 * Mark a step done or skipped and say which comes next, and the step's
	 * state for its dot.
	 *
	 * @param string                                                                                        $step   The step.
	 * @param array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string} $result The result so far.
	 * @param string                                                                                        $state  done or skipped.
	 * @return array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string}
	 */
	private function advance( $step, array $result, $state = self::DONE ) {
		$finished_before = self::is_done();
		self::complete( $step, $state );
		$result['ok']     = true;
		$result['status'] = self::status( $step );
		$keys             = array_keys( self::steps() );
		$index            = (int) array_search( $step, $keys, true );
		if ( $finished_before ) {
			// The guide was opened again to finish skipped steps: on to the
			// next one still skipped, after this step (never back to one just
			// skipped again), else the summary.
			$next = '';
			foreach ( self::skipped() as $skipped ) {
				if ( (int) array_search( $skipped, $keys, true ) > $index ) {
					$next = $skipped;
					break;
				}
			}
			$result['done'] = '' === $next;
			$result['next'] = $result['done'] ? 'finish' : $next;
			return $result;
		}
		$result['done'] = self::is_done();
		$result['next'] = $result['done'] ? 'finish' : ( isset( $keys[ $index + 1 ] ) ? $keys[ $index + 1 ] : self::next_step() );
		return $result;
	}

	/**
	 * Save some settings.
	 *
	 * @param array<string, mixed> $values Clean values.
	 * @return void
	 */
	private function update( array $values ) {
		update_option( Options::OPTION, array_merge( $this->options->all(), $values ) );
		$this->options->flush();
	}

	/**
	 * Turnstile's default places without login, until a check has passed.
	 *
	 * @return string[]
	 */
	private static function areas_without_login() {
		$defaults = Options::defaults();
		return array_values( array_diff( (array) $defaults['turnstile_areas'], array( Areas::LOGIN ) ) );
	}

	/**
	 * Save the key and test it.
	 *
	 * @param string                                                                                        $op     The operation.
	 * @param array<string, mixed>                                                                          $post   The posted values.
	 * @param array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string} $result The result so far.
	 * @return array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string}
	 */
	private function save_key( $op, array $post, array $result ) {
		unset( $op );
		$settings = new SettingsPage( $this->options );
		$agreed   = Consent::posted( $post );
		$raw      = isset( $post['classifence_api_key'] ) && is_string( $post['classifence_api_key'] ) ? trim( $post['classifence_api_key'] ) : '';
		if ( '' !== $raw && 'constant' !== $this->options->api_key_source() ) {
			$code = $settings->save_key( $raw, $agreed );
		} elseif ( 'none' === $this->options->api_key_source() ) {
			$result['message'] = __( 'Paste your key first. No key yet? Create a free account, or continue without a key.', 'classifence' );
			return $result;
		} elseif ( Consent::given() ) {
			Connection::test( Plugin::instance()->client() );
			$code = 'tested';
		} else {
			$code = $settings->agree( $agreed );
		}
		if ( 'key_invalid' === $code ) {
			$result['message'] = __( 'That does not look like a Classifence key. Copy it whole from your account: it starts with clf_live_.', 'classifence' );
			return $result;
		}
		if ( 'consent_needed' === $code ) {
			$result['message'] = Consent::needed_text();
			return $result;
		}
		$status = Connection::status();
		if ( empty( $status['ok'] ) ) {
			$result['message'] = SettingsPage::error_text( isset( $status['error_code'] ) ? (string) $status['error_code'] : '', isset( $status['error_message'] ) ? (string) $status['error_message'] : '' );
			return $result;
		}
		$tier              = Upgrade::tier( $status );
		$result['message'] = __( 'Connected.', 'classifence' );
		if ( '' !== $tier ) {
			/* translators: %s: plan name, such as Free. */
			$result['message'] = sprintf( __( 'Connected: %s plan.', 'classifence' ), ucfirst( $tier ) );
		}
		return $this->advance( 'key', $result );
	}

	/**
	 * Save the forms.
	 *
	 * @param string                                                                                        $op     The operation.
	 * @param array<string, mixed>                                                                          $post   The posted values.
	 * @param array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string} $result The result so far.
	 * @return array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string}
	 */
	private function save_forms( $op, array $post, array $result ) {
		unset( $op );
		$input = isset( $post['classifence'] ) && is_array( $post['classifence'] ) ? $post['classifence'] : array();
		// An unticked switch is not sent: every form the step showed is set.
		$this->update( Options::sanitize_fields( $input, array_keys( self::forms() ) ) );
		return $this->advance( 'forms', $result );
	}

	/**
	 * Save protect or watch.
	 *
	 * @param string                                                                                        $op     The operation.
	 * @param array<string, mixed>                                                                          $post   The posted values.
	 * @param array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string} $result The result so far.
	 * @return array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string}
	 */
	private function save_protect( $op, array $post, array $result ) {
		unset( $op );
		$this->update( array( 'monitor_mode' => isset( $post['classifence_monitor'] ) && 'watch' === $post['classifence_monitor'] ) );
		return $this->advance( 'protect', $result );
	}

	/**
	 * Save how visitors reach the site.
	 *
	 * @param string                                                                                        $op     The operation.
	 * @param array<string, mixed>                                                                          $post   The posted values.
	 * @param array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string} $result The result so far.
	 * @return array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string}
	 */
	private function save_visitors( $op, array $post, array $result ) {
		unset( $op );
		$mode = isset( $post['classifence_proxy'] ) && is_string( $post['classifence_proxy'] ) ? $post['classifence_proxy'] : '';
		if ( in_array( $mode, array( 'direct', 'cloudflare', 'custom' ), true ) ) {
			$this->update( array( 'proxy_mode' => $mode ) );
		}
		return $this->advance( 'visitors', $result );
	}

	/**
	 * Save Turnstile's keys (then the page shows a check), or check a token
	 * and switch Turnstile on everywhere, login included. New keys show
	 * nowhere until a check passes: with a wrong site key every form would
	 * refuse its visitors.
	 *
	 * @param string                                                                                        $op     save or verify.
	 * @param array<string, mixed>                                                                          $post   The posted values.
	 * @param array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string} $result The result so far.
	 * @return array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string}
	 */
	private function save_turnstile( $op, array $post, array $result ) {
		$tabs = new ProtectionTabs( $this->options );
		if ( 'verify' === $op ) {
			$token = isset( $post['token'] ) && is_string( $post['token'] ) ? sanitize_text_field( $post['token'] ) : '';
			$code  = $tabs->test_turnstile( $token );
			if ( 'turnstile_passed' === $code ) {
				$defaults = Options::defaults();
				$this->update( array( 'turnstile_areas' => (array) $defaults['turnstile_areas'] ) );
				$result['message'] = __( 'Turnstile works, and it is on for every form, login included.', 'classifence' );
				return $this->advance( 'turnstile', $result );
			}
			if ( 'turnstile_down' === $code ) {
				$this->update( array( 'turnstile_areas' => self::areas_without_login() ) );
				$result['message'] = __( 'Cloudflare could not be reached to confirm the check, so Turnstile is on for every form except login. Test it later in Protection, Turnstile.', 'classifence' );
				return $this->advance( 'turnstile', $result );
			}
			$result['message'] = __( 'Cloudflare refused the check: make sure both keys belong to the same widget and this site\'s domain is in its hostnames.', 'classifence' );
			return $result;
		}

		$values = array();
		$before = array( $this->options->turnstile_site_key(), $this->options->turnstile_secret() );
		if ( ! defined( 'CLASSIFENCE_TURNSTILE_SITE_KEY' ) ) {
			$clean = Options::sanitize_fields( array( 'turnstile_site_key' => isset( $post['turnstile_site_key'] ) ? $post['turnstile_site_key'] : '' ), array( 'turnstile_site_key' ) );
			if ( '' === $clean['turnstile_site_key'] ) {
				$result['message'] = __( 'Paste the widget\'s site key (it starts with 0x), or skip this step.', 'classifence' );
				return $result;
			}
			$values['turnstile_site_key'] = $clean['turnstile_site_key'];
		}
		$secret = isset( $post['turnstile_secret'] ) && is_string( $post['turnstile_secret'] ) ? trim( $post['turnstile_secret'] ) : '';
		if ( '' !== $secret ) {
			$code    = $tabs->save_secret( $secret );
			$notices = $tabs->add_notices( array() );
			if ( in_array( $code, array( 'secret_wrong', 'secret_invalid' ), true ) ) {
				$result['message'] = $notices[ $code ][1];
				return $result;
			}
		} elseif ( '' === $this->options->turnstile_secret() ) {
			$result['message'] = __( 'Paste the widget\'s secret key too, or skip this step.', 'classifence' );
			return $result;
		}
		$this->update( $values );
		if ( array( $this->options->turnstile_site_key(), $this->options->turnstile_secret() ) !== $before ) {
			$this->update( array( 'turnstile_areas' => array() ) );
		}
		$result['ok']      = true;
		$result['next']    = 'turnstile';
		$result['sitekey'] = $this->options->turnstile_site_key();
		$result['message'] = __( 'Keys saved. Complete the check below: Turnstile turns on once it passes.', 'classifence' );
		return $result;
	}

	/**
	 * Save the emails and finish.
	 *
	 * @param string                                                                                        $op     The operation.
	 * @param array<string, mixed>                                                                          $post   The posted values.
	 * @param array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string} $result The result so far.
	 * @return array{ok: bool, message: string, next: string, done: bool, status?: string, sitekey?: string}
	 */
	private function save_emails( $op, array $post, array $result ) {
		unset( $op );
		$input = isset( $post['classifence'] ) && is_array( $post['classifence'] ) ? $post['classifence'] : array();
		$this->update( Options::sanitize_fields( $input, array( 'attack_alert', 'quota_email', 'weekly_report', 'attack_alert_threshold', 'report_email' ) ) );
		return $this->advance( 'emails', $result );
	}

	/**
	 * Form and AJAX handler: save a step. AJAX gets JSON; a plain form post
	 * is sent on to the next step's page.
	 *
	 * @return void
	 */
	public function handle_step() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage Classifence.', 'classifence' ), 403 );
		}
		check_admin_referer( self::STEP_ACTION );
		$step   = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';
		$op     = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : 'save';
		$result = $this->save_step( $step, $op, self::posted_fields() );
		if ( wp_doing_ajax() ) {
			wp_send_json( $result );
		}
		if ( 'turnstile' === $step && $result['ok'] && 'turnstile' === $result['next'] ) {
			// Without JavaScript there is no check to complete here: new keys wait for a test in Protection, Turnstile.
			$result            = $this->advance( 'turnstile', $result, self::turnstile_on( $this->options ) ? self::DONE : self::SKIPPED );
			$result['message'] = self::turnstile_on( $this->options )
				? __( 'Turnstile\'s keys are saved.', 'classifence' )
				: __( 'Turnstile\'s keys are saved, but it is not on yet. Test them in Protection, Turnstile, then choose there which forms show it.', 'classifence' );
		}
		if ( $result['done'] ) {
			wp_safe_redirect( self::url( 'emails' ) );
			exit;
		}
		$url = self::url( $result['ok'] ? $result['next'] : $step );
		if ( ! $result['ok'] || 'turnstile' === $step ) {
			$url = add_query_arg( 'setup_message', rawurlencode( $result['message'] ), $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * The fields the steps send, and nothing else from the request. Each is
	 * checked again where it is used (Options::sanitize_fields(),
	 * Options::clean_key(), the Turnstile checks).
	 *
	 * @return array<string, mixed>
	 */
	private static function posted_fields() {
		$post = array();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- handle_step() checked the nonce.
		foreach ( array( 'classifence_api_key', Consent::FIELD, 'classifence_monitor', 'classifence_proxy', 'turnstile_site_key', 'turnstile_secret', 'token' ) as $name ) {
			if ( isset( $_POST[ $name ] ) ) {
				$post[ $name ] = sanitize_text_field( wp_unslash( $_POST[ $name ] ) );
			}
		}
		if ( isset( $_POST['classifence'] ) && is_array( $_POST['classifence'] ) ) {
			$post['classifence'] = map_deep( wp_unslash( $_POST['classifence'] ), 'sanitize_text_field' );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return $post;
	}

	/**
	 * AJAX handler: this administrator dismissed the notice for good.
	 *
	 * @return void
	 */
	public function handle_dismiss() {
		check_ajax_referer( self::DISMISS_ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		update_user_meta( get_current_user_id(), self::DISMISSED_META, time() );
		wp_send_json_success();
	}
}
