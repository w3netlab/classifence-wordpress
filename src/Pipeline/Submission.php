<?php
/**
 * What a visitor sent.
 *
 * @package Classifence
 */

namespace Classifence\Pipeline;

defined( 'ABSPATH' ) || exit;

/**
 * One submission to check, the same shape for every form: each integration
 * fills in what its form has and leaves the rest empty.
 */
class Submission {

	/**
	 * Where it was sent: comment, login, register, lost_password or form.
	 *
	 * @var string
	 */
	public $area;

	/**
	 * Which plugin's form: core (WordPress's own), woocommerce, cf7, wpforms, elementor, fluentforms, forminator or custom.
	 *
	 * @var string
	 */
	public $integration;

	/**
	 * The form's ID within its plugin, if it has one.
	 *
	 * @var string
	 */
	public $form_id;

	/**
	 * The visitor's address.
	 *
	 * @var string
	 */
	public $ip;

	/**
	 * Email address, as typed.
	 *
	 * @var string
	 */
	public $email;

	/**
	 * Name, or user name on login forms.
	 *
	 * @var string
	 */
	public $name;

	/**
	 * Subject line, if the form has one.
	 *
	 * @var string
	 */
	public $subject;

	/**
	 * Message, comment or other free text.
	 *
	 * @var string
	 */
	public $message;

	/**
	 * The signed-in user's ID, 0 for visitors.
	 *
	 * @var int
	 */
	public $user_id;

	/**
	 * The protection fields the form sent back: the trap fields and the
	 * Turnstile token (Traps::tokens(), Turnstile::tokens()).
	 *
	 * @var array<string, string>
	 */
	public $tokens = array();

	/**
	 * Checks to leave out for this submission, by ID: a form with its own
	 * Turnstile or CAPTCHA skips ours ('turnstile'), as a token works once.
	 *
	 * @var string[]
	 */
	public $skip = array();

	/**
	 * How the form applies a decision to stop, before it is logged: given the
	 * Verdict, returns the Verdict as applied (a comment refused by a trap is
	 * kept in the Spam folder). Null keeps decisions as they are.
	 *
	 * @var callable|null
	 */
	public $settle = null;

	/**
	 * True for "Test a submission" (Settings, Tools): checks record no
	 * statistics for a test.
	 *
	 * @var bool
	 */
	public $test = false;

	/**
	 * Create a submission.
	 *
	 * @param array<string, mixed> $fields area, integration, form_id, ip, email, name, subject, message, user_id, tokens, skip, settle, test.
	 */
	public function __construct( array $fields ) {
		if ( isset( $fields['settle'] ) && is_callable( $fields['settle'] ) ) {
			$this->settle = $fields['settle'];
		}
		if ( isset( $fields['skip'] ) && is_array( $fields['skip'] ) ) {
			$this->skip = array_values( array_filter( $fields['skip'], 'is_string' ) );
		}
		if ( isset( $fields['tokens'] ) && is_array( $fields['tokens'] ) ) {
			foreach ( $fields['tokens'] as $name => $value ) {
				if ( is_string( $name ) && is_string( $value ) ) {
					$this->tokens[ $name ] = $value;
				}
			}
		}
		$this->area        = self::text( $fields, 'area', 'form' );
		$this->integration = self::text( $fields, 'integration', 'core' );
		$this->form_id     = self::text( $fields, 'form_id' );
		$this->ip          = self::text( $fields, 'ip' );
		$this->email       = self::text( $fields, 'email' );
		$this->name        = self::text( $fields, 'name' );
		$this->subject     = self::text( $fields, 'subject' );
		$this->message     = self::text( $fields, 'message' );
		$this->user_id     = isset( $fields['user_id'] ) ? (int) $fields['user_id'] : 0;
		$this->test        = ! empty( $fields['test'] );
	}

	/**
	 * A token the form sent back, or null when the form did not have it.
	 *
	 * @param string $name The field name.
	 * @return string|null
	 */
	public function token( $name ) {
		return isset( $this->tokens[ $name ] ) ? $this->tokens[ $name ] : null;
	}

	/**
	 * The email's domain, lower case; empty without a usable address.
	 *
	 * @return string
	 */
	public function email_domain() {
		$at = strrpos( $this->email, '@' );
		return false === $at ? '' : strtolower( substr( $this->email, $at + 1 ) );
	}

	/**
	 * A text field, trimmed.
	 *
	 * @param array<string, mixed> $fields  The fields.
	 * @param string               $name    Field name.
	 * @param string               $fallback Value when missing.
	 * @return string
	 */
	private static function text( array $fields, $name, $fallback = '' ) {
		if ( ! isset( $fields[ $name ] ) || ! is_scalar( $fields[ $name ] ) ) {
			return $fallback;
		}
		$value = trim( (string) $fields[ $name ] );
		return '' === $value ? $fallback : $value;
	}
}
