<?php
/**
 * Cloudflare Turnstile, with the site's own free keys.
 *
 * @package Classifence
 */

namespace Classifence\Protection;

use Classifence\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the widget in protected forms (integrations call widget()) and checks
 * its token with Cloudflare. If Cloudflare cannot be reached, the check lets
 * the visitor through: an outage there never locks people out.
 */
class Turnstile {

	// Turnstile only works with Cloudflare's own script, loaded from Cloudflare,
	// and its own verification address; both are documented in readme.txt's
	// External services (WordPress.org guideline 8).
	const SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- the service's required script, see above.
	const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- a server-to-server API call, not loaded content.
	const TOKEN      = 'cf-turnstile-response';

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create Turnstile.
	 *
	 * @param Options $options The settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * Whether both keys are set.
	 *
	 * @return bool
	 */
	public function configured() {
		return ! self::switched_off() && '' !== $this->options->turnstile_site_key() && '' !== $this->options->turnstile_secret();
	}

	/**
	 * Whether wp-config.php switches Turnstile off everywhere
	 * (define( 'CLASSIFENCE_TURNSTILE_OFF', true );), the way back in if a
	 * wrong key ever blocks the login form.
	 *
	 * @return bool
	 */
	public static function switched_off() {
		return defined( 'CLASSIFENCE_TURNSTILE_OFF' ) && (bool) constant( 'CLASSIFENCE_TURNSTILE_OFF' );
	}

	/**
	 * Where a refused secret key is remembered: the time it was first noticed.
	 */
	const PROBLEM_OPTION = 'classifence_turnstile_problem';

	/**
	 * Cloudflare's answers that mean the secret key is wrong, not the visitor:
	 * it was rotated or its widget deleted after it was saved.
	 */
	const SECRET_ERRORS = array( 'invalid-input-secret', 'missing-input-secret' );

	/**
	 * Remember that Cloudflare refused the saved secret key, for Site Health,
	 * the Dashboard's checklist and the Turnstile tab. Written once, so a
	 * flood of submissions costs no database writes.
	 *
	 * @param int $now A Unix time.
	 * @return void
	 */
	public static function record_problem( $now ) {
		if ( 0 === self::problem_since() ) {
			update_option( self::PROBLEM_OPTION, (int) $now );
		}
	}

	/**
	 * When Cloudflare was first seen refusing the saved secret key.
	 *
	 * @return int A Unix time, or 0 when there is no problem.
	 */
	public static function problem_since() {
		return (int) get_option( self::PROBLEM_OPTION, 0 );
	}

	/**
	 * Forget the problem: a check passed, or the secret key changed.
	 *
	 * @return void
	 */
	public static function clear_problem() {
		if ( 0 !== self::problem_since() ) {
			delete_option( self::PROBLEM_OPTION );
		}
	}

	/**
	 * Whether Cloudflare knows a secret key: a check with a dummy token is
	 * refused either way, but names a bad secret (invalid-input-secret)
	 * apart from a bad token.
	 *
	 * @param string $secret The secret key.
	 * @return string valid, invalid or unreachable.
	 */
	public function check_secret( $secret ) {
		$result = $this->verify( 'XXXX.DUMMY.TOKEN.XXXX', '', $secret );
		if ( 'unreachable' === $result['status'] ) {
			return 'unreachable';
		}
		return 'misconfigured' === $result['status'] ? 'invalid' : 'valid';
	}

	/**
	 * Whether the widget belongs in an area's forms.
	 *
	 * @param string $area An area.
	 * @return bool
	 */
	public function enabled_for( $area ) {
		return $this->configured() && in_array( $area, $this->options->strings( 'turnstile_areas' ), true );
	}

	/**
	 * The widget's HTML, with its scripts queued; empty when it is off for the area.
	 *
	 * @param string $area   An area.
	 * @param string $action Turnstile's action name, shown in Cloudflare's analytics.
	 * @return string
	 */
	public function widget( $area, $action = '' ) {
		if ( ! $this->enabled_for( $area ) ) {
			return '';
		}
		self::enqueue();
		return sprintf(
			'<div class="classifence-turnstile" data-sitekey="%1$s" data-theme="%2$s" data-size="%3$s" data-action="%4$s"></div>',
			esc_attr( $this->options->turnstile_site_key() ),
			esc_attr( (string) $this->options->get( 'turnstile_theme' ) ),
			esc_attr( (string) $this->options->get( 'turnstile_size' ) ),
			esc_attr( self::action_name( '' === $action ? $area : $action ) )
		);
	}

	/**
	 * A Turnstile action name: letters, digits, - and _, at most 32.
	 *
	 * @param string $name A name.
	 * @return string
	 */
	public static function action_name( $name ) {
		$clean = preg_replace( '/[^a-z0-9_-]/', '-', strtolower( (string) $name ) );
		return is_string( $clean ) ? (string) substr( $clean, 0, 32 ) : '';
	}

	/**
	 * Queue Cloudflare's script and ours, which renders each widget and says
	 * in words why a check failed. A few lines of it go in the page itself, so
	 * that a form sent before the files have loaded (a slow site, a saved
	 * password) is held too: ahead of every script in the footer, or, where the
	 * footer has begun, just before Cloudflare's.
	 *
	 * @return void
	 */
	public static function enqueue() {
		if ( did_action( 'wp_footer' ) || did_action( 'login_footer' ) ) {
			if ( ! self::$early_printed && ! wp_scripts()->get_data( 'classifence-turnstile-api', 'before' ) ) {
				$early = self::early_script();
			}
		} else {
			add_action( 'wp_footer', array( __CLASS__, 'print_early_script' ), 1 );
			add_action( 'login_footer', array( __CLASS__, 'print_early_script' ), 1 );
		}
		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Cloudflare serves the current version at this address.
		wp_enqueue_script( 'classifence-turnstile-api', self::SCRIPT_URL, array(), null, array( 'in_footer' => true ) );
		if ( isset( $early ) ) {
			wp_add_inline_script( 'classifence-turnstile-api', $early, 'before' );
		}
		wp_enqueue_script( 'classifence-turnstile', plugins_url( 'assets/turnstile.js', CLASSIFENCE_FILE ), array( 'classifence-turnstile-api' ), CLASSIFENCE_VERSION, array( 'in_footer' => true ) );
		wp_localize_script(
			'classifence-turnstile',
			'classifenceTurnstile',
			array(
				/* translators: %s: Cloudflare's error code. */
				'failed'  => __( 'The security check did not pass (code %s). Wait a few seconds: it tries again by itself.', 'classifence' ),
				'blocked' => __( 'The security check could not load: something in this browser or network blocks Cloudflare\'s check, often an ad or privacy blocker.', 'classifence' ),
				'clock'   => __( 'The security check could not finish. Check that your computer\'s date and time are right, then reload the page.', 'classifence' ),
				/* translators: %s: Cloudflare's error code. */
				'setup'   => __( 'The security check is not set up correctly (code %s). Please tell the site owner.', 'classifence' ),
				/* translators: %s: Cloudflare's error code. */
				'browser' => __( 'Cloudflare could not verify this browser (code %s). Try another browser or network, or turn off extensions that block scripts.', 'classifence' ),
				'expired' => __( 'The security check expired. It renews by itself.', 'classifence' ),
				'waiting' => self::waiting_text(),
				'tick'    => __( 'Please tick the box above. Your form is then sent by itself.', 'classifence' ),
			)
		);
	}

	/**
	 * Whether this page has the early script already.
	 *
	 * @var bool
	 */
	private static $early_printed = false;

	/**
	 * Print the script that holds a form until ours has loaded.
	 *
	 * @return void
	 */
	public static function print_early_script() {
		if ( ! self::$early_printed ) {
			self::$early_printed = true;
			wp_print_inline_script_tag( self::early_script() );
		}
	}

	/**
	 * The early script, with its one text.
	 *
	 * @return string
	 */
	private static function early_script() {
		$code = (string) file_get_contents( dirname( CLASSIFENCE_FILE ) . '/assets/turnstile-early.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the plugin's own file.
		return 'window.classifenceTurnstileWaiting = ' . wp_json_encode( self::waiting_text() ) . ";\n" . $code;
	}

	/**
	 * What a visitor reads while their form is held.
	 *
	 * @return string
	 */
	private static function waiting_text() {
		return __( 'Finishing the security check. Your form is then sent by itself.', 'classifence' );
	}

	/**
	 * Check a token with Cloudflare.
	 *
	 * @param string $token  The posted token.
	 * @param string $ip     The visitor's address.
	 * @param string $secret The secret key; the site's by default.
	 * @return array{status: string, codes: string[]} status: passed, failed, missing, unreachable or misconfigured (Cloudflare refuses the secret key).
	 */
	public function verify( $token, $ip, $secret = '' ) {
		$secret = '' === $secret ? $this->options->turnstile_secret() : $secret;
		$token  = is_string( $token ) ? trim( $token ) : '';
		if ( '' === $token ) {
			return array(
				'status' => 'missing',
				'codes'  => array(),
			);
		}
		$body = array(
			'secret'   => $secret,
			'response' => substr( $token, 0, 2048 ),
		);
		if ( '' !== $ip ) {
			$body['remoteip'] = $ip;
		}
		$raw = wp_remote_post(
			self::VERIFY_URL,
			array(
				'timeout'     => 5,
				'redirection' => 0,
				'body'        => $body,
			)
		);
		if ( $raw instanceof \WP_Error || ! isset( $raw['body'] ) ) {
			return array(
				'status' => 'unreachable',
				'codes'  => array(),
			);
		}
		$data = json_decode( (string) $raw['body'], true );
		if ( ! is_array( $data ) ) {
			return array(
				'status' => 'unreachable',
				'codes'  => array(),
			);
		}
		$codes  = isset( $data['error-codes'] ) && is_array( $data['error-codes'] ) ? array_values( array_filter( $data['error-codes'], 'is_string' ) ) : array();
		$status = 'failed';
		if ( ! empty( $data['success'] ) ) {
			$status = 'passed';
		} elseif ( array() !== array_intersect( self::SECRET_ERRORS, $codes ) ) {
			$status = 'misconfigured';
		} elseif ( in_array( 'internal-error', $codes, true ) ) {
			// Cloudflare's own failure: the same as no answer.
			$status = 'unreachable';
		}
		return array(
			'status' => $status,
			'codes'  => $codes,
		);
	}

	/**
	 * The token from a request, for a Submission's tokens.
	 *
	 * @param array<string, mixed> $post The posted values ($_POST).
	 * @return array<string, string>
	 */
	public static function tokens( array $post ) {
		if ( isset( $post[ self::TOKEN ] ) && is_string( $post[ self::TOKEN ] ) ) {
			return array( self::TOKEN => substr( wp_unslash( $post[ self::TOKEN ] ), 0, 2048 ) );
		}
		return array();
	}
}
