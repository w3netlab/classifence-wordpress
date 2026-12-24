<?php
/**
 * What every form integration shares.
 *
 * @package Classifence
 */

namespace Classifence\Integrations;

use Classifence\Html;
use Classifence\Log\Reasons;
use Classifence\Options;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * An integration only knows its form: where to print the protection fields,
 * which fields hold the email and message, and how to refuse. The checks
 * themselves are the pipeline's, the same for every form.
 */
abstract class Integration {

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	protected $plugin;

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	protected $options;

	/**
	 * Create the integration.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin  = $plugin;
		$this->options = $plugin->options();
	}

	/**
	 * Hook into the form.
	 *
	 * @return void
	 */
	abstract public function register();

	/**
	 * Run the checks on what the visitor sent.
	 *
	 * @param string               $area        An area (Areas).
	 * @param string               $integration Which form: core, woocommerce and so on.
	 * @param array<string, mixed> $fields      email, name, subject, message, form_id; tokens when
	 *                                          the form does not post them as they are (Fluent Forms);
	 *                                          skip for checks to leave out.
	 * @return Verdict
	 */
	protected function check( $area, $integration, array $fields ) {
		if ( ! isset( $fields['tokens'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the form's own handler checks its nonce (or WordPress's forms have none); request_tokens() reads only our fields.
			$fields['tokens'] = Plugin::request_tokens( $_POST );
		}
		$submission = new Submission(
			array_merge(
				$fields,
				array(
					'area'        => $area,
					'integration' => $integration,
					'ip'          => $this->plugin->client_ip(),
					'user_id'     => self::signed_in_user(),
				)
			)
		);
		return self::explained( $this->plugin->pipeline()->run( $submission ), $submission->user_id );
	}

	/**
	 * Who is signed in, 0 for visitors. Contact Form 7 sends its forms to the
	 * REST API without a nonce, where WordPress treats everyone as a visitor, so
	 * the login cookie is asked too. It is signed and checked by WordPress, but
	 * without a nonce another site could have sent the form: use this only to
	 * choose which checks and words apply, never to allow an action.
	 *
	 * @return int
	 */
	private static function signed_in_user() {
		$id = get_current_user_id();
		return $id > 0 ? $id : (int) wp_validate_auth_cookie( '', 'logged_in' );
	}

	/**
	 * The decision, with the reason added to its message when an administrator
	 * is the one stopped: someone testing their own form sees which check acted,
	 * and that the plugin works. Visitors only ever get the plain message, so a
	 * spammer learns nothing.
	 *
	 * @param Verdict $verdict The decision.
	 * @param int     $user_id Who sent the form, 0 for visitors.
	 * @return Verdict
	 */
	private static function explained( Verdict $verdict, $user_id ) {
		if ( $verdict->stops() && '' !== $verdict->message && $user_id > 0 && user_can( $user_id, 'manage_options' ) ) {
			$verdict->message = sprintf(
				/* translators: 1: the message a visitor sees, 2: why the submission was stopped, a full sentence or two. */
				__( '%1$s [Only administrators see this part: Classifence stopped this. %2$s See Classifence, Activity log.]', 'classifence' ),
				$verdict->message,
				Reasons::explain( $verdict->reason )[0]
			);
		}
		return $verdict;
	}

	/**
	 * Print the protection fields (traps, Turnstile where on) in a form.
	 *
	 * @param string $area      An area.
	 * @param string $action    Turnstile's action name.
	 * @param bool   $turnstile False when the form has its own Turnstile or CAPTCHA.
	 * @return void
	 */
	protected function print_fields( $area, $action, $turnstile = true ) {
		echo wp_kses( $this->plugin->form_fields( $area, $action, $turnstile ), Html::allowed() );
	}

	/**
	 * The email, name, subject and message among a form's fields, found by
	 * field type first, then by the field's name or label. The message is the
	 * first multi-line box filled in; in a form without one, the first one-line
	 * field called a message, comment, question or enquiry.
	 *
	 * @param array<int, array{key: string, type: string, label: string, value: mixed}> $items The fields.
	 * @return array{email: string, name: string, subject: string, message: string}
	 */
	public static function guess( array $items ) {
		$out   = array(
			'email'   => '',
			'name'    => '',
			'subject' => '',
			'message' => '',
		);
		$boxed = false;
		foreach ( $items as $item ) {
			if ( 'textarea' === strtolower( (string) $item['type'] ) && '' !== self::flat( isset( $item['value'] ) ? $item['value'] : '' ) ) {
				$boxed = true;
				break;
			}
		}
		foreach ( $items as $item ) {
			$value = self::flat( isset( $item['value'] ) ? $item['value'] : '' );
			if ( '' === $value ) {
				continue;
			}
			$type = strtolower( (string) $item['type'] );
			$hint = strtolower( $item['key'] . ' ' . $item['label'] );
			if ( '' === $out['email'] && ( 'email' === $type || false !== strpos( $hint, 'email' ) || false !== strpos( $hint, 'e-mail' ) ) && is_email( $value ) ) {
				$out['email'] = $value;
			} elseif ( '' === $out['message'] && 'textarea' === $type ) {
				$out['message'] = $value;
			} elseif ( '' === $out['subject'] && false !== strpos( $hint, 'subject' ) ) {
				$out['subject'] = $value;
			} elseif ( ! $boxed && '' === $out['message'] && self::is_one_line_message( $type, $hint ) ) {
				$out['message'] = $value;
			} elseif ( '' === $out['name'] && ( 'name' === $type || preg_match( '/name|first|last/', $hint ) ) ) {
				$out['name'] = $value;
			}
		}
		return $out;
	}

	/**
	 * Whether a field is a one-line text field called a message. A field that
	 * also says "name" is a name ("Name shown with your comment").
	 *
	 * @param string $type The field's type, lower case ("input_text" is Fluent Forms').
	 * @param string $hint Its name and label, lower case.
	 * @return bool
	 */
	private static function is_one_line_message( $type, $hint ) {
		return in_array( $type, array( 'text', 'input_text' ), true )
			&& false === strpos( $hint, 'name' )
			&& 1 === preg_match( '/message|comment|question(?!n)|enquir|inquir/', $hint );
	}

	/**
	 * A text field's value, flattened (name fields can be arrays of parts).
	 *
	 * @param mixed $value The posted value.
	 * @return string
	 */
	protected static function flat( $value ) {
		if ( is_array( $value ) ) {
			$parts = array_map( array( __CLASS__, 'flat' ), $value );
			return trim(
				implode(
					' ',
					array_filter(
						$parts,
						static function ( $part ) {
							return '' !== $part;
						}
					)
				)
			);
		}
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Whether the request is a POST with a field.
	 *
	 * @param string $field The field.
	 * @return bool
	 */
	protected static function posted( $field ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only tells which form sent the request.
		return isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST[ $field ] );
	}

	/**
	 * Whether the request is a POST of one of WooCommerce's My Account forms.
	 * WooCommerce takes the form's nonce from its own field or, as its old
	 * templates sent it, from _wpnonce, in the form or the address, so both count.
	 *
	 * @param string $field  WooCommerce's name for the form's nonce field.
	 * @param string $action The nonce's action.
	 * @return bool
	 */
	protected static function posted_to_woocommerce( $field, $action ) {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return false;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only tells which form sent the request; WooCommerce checks its nonce.
		if ( isset( $_REQUEST[ $field ] ) || isset( $_POST[ $field ] ) ) {
			return true;
		}
		$nonce = isset( $_REQUEST['_wpnonce'] ) && is_string( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return '' !== $nonce && false !== wp_verify_nonce( $nonce, $action );
	}

	/**
	 * Whether this request is for wp-login.php.
	 *
	 * @return bool
	 */
	protected static function on_login_page() {
		return isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'];
	}
}
