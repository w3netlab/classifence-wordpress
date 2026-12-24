<?php
/**
 * Fluent Forms.
 *
 * @package Classifence
 */

namespace Classifence\Integrations;

use Classifence\Areas;
use Classifence\Plugin;
use Classifence\Protection\Traps;
use Classifence\Routing\Router;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks checked in Fluent Forms 6.2's source: fluentform/render_item_submit_button
 * (the action that draws the submit button; ours runs first, at 5),
 * fluentform/white_listed_fields (Fluent Forms keeps only its own fields from
 * the posted data, so the trap fields are added to its list), and
 * fluentform/validation_errors (errors by input name, shown with the form).
 * The underscore names (fluentform_*) are deprecated. A form with Fluent
 * Forms' own Turnstile, reCAPTCHA or hCaptcha keeps it, and ours steps aside.
 */
class FluentForms extends Integration {

	/**
	 * Hook into Fluent Forms.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->options->get( 'protect_fluentforms' ) ) {
			return;
		}
		add_action( 'fluentform/render_item_submit_button', array( $this, 'print_form_fields' ), 5, 2 );
		add_filter( 'fluentform/white_listed_fields', array( $this, 'allow_fields' ), 10, 1 );
		add_filter( 'fluentform/validation_errors', array( $this, 'validate' ), 20, 4 );
		add_filter( 'fluentform/email_to', array( $this, 'route_to' ), 20, 2 );
		add_filter( 'fluentform/email_subject', array( $this, 'tag_subject' ), 20, 2 );
	}

	/**
	 * Whether the form has Fluent Forms' own CAPTCHA field.
	 *
	 * @param mixed $form The form object.
	 * @return bool
	 */
	private static function own_captcha( $form ) {
		$fields = is_object( $form ) && isset( $form->form_fields ) ? (string) $form->form_fields : '';
		return (bool) preg_match( '/"element"\s*:\s*"(turnstile|recaptcha|hcaptcha)"/', $fields );
	}

	/**
	 * Print the protection fields before the submit button.
	 *
	 * @param mixed $button The button's settings.
	 * @param mixed $form   The form object.
	 * @return void
	 */
	public function print_form_fields( $button, $form ) {
		unset( $button );
		$this->print_fields( Areas::FORM, 'fluentforms', ! self::own_captcha( $form ) );
	}

	/**
	 * Keep the trap fields in the posted data Fluent Forms passes on.
	 *
	 * @param mixed $fields The allowed extra field names.
	 * @return mixed
	 */
	public function allow_fields( $fields ) {
		if ( ! is_array( $fields ) ) {
			return $fields;
		}
		return array_values( array_unique( array_merge( $fields, array( Traps::HONEYPOT, Traps::TIMESTAMP, 'cf-turnstile-response' ) ) ) );
	}

	/**
	 * Check a submission that passed Fluent Forms' own validation.
	 *
	 * @param mixed $errors    Errors by input name.
	 * @param mixed $form_data The posted data, by input name.
	 * @param mixed $form      The form object.
	 * @param mixed $fields    The form's inputs, by input name.
	 * @return mixed
	 */
	public function validate( $errors, $form_data, $form, $fields ) {
		if ( ! empty( $errors ) || ! is_array( $form_data ) ) {
			return $errors;
		}
		$items = array();
		foreach ( $form_data as $name => $value ) {
			if ( ! is_string( $name ) || 0 === strpos( $name, '_' ) || in_array( $name, array( Traps::HONEYPOT, Traps::TIMESTAMP, 'cf-turnstile-response' ), true ) ) {
				continue;
			}
			$element = is_array( $fields ) && isset( $fields[ $name ]['element'] ) ? (string) $fields[ $name ]['element'] : '';
			// Fluent Forms names a field by its kind ("input_text"): only the label says what it is for.
			$label   = is_array( $fields ) && isset( $fields[ $name ]['raw']['settings']['label'] ) ? $fields[ $name ]['raw']['settings']['label'] : '';
			$items[] = array(
				'key'   => $name,
				'type'  => self::type_of( $element ),
				'label' => is_string( $label ) ? $label : '',
				'value' => $value,
			);
		}
		$verdict = $this->check(
			Areas::FORM,
			'fluentforms',
			array_merge(
				self::guess( $items ),
				array(
					'form_id' => is_object( $form ) && isset( $form->id ) ? (string) $form->id : '',
					'tokens'  => Plugin::request_tokens( $form_data ),
					'skip'    => self::own_captcha( $form ) ? array( 'turnstile' ) : array(),
				)
			)
		);
		if ( $verdict->stops() ) {
			$errors                = is_array( $errors ) ? $errors : array();
			$errors['classifence'] = array( $verdict->message );
		}
		return $errors;
	}

	/**
	 * Smart routing: a notification goes to the team's address; one sent to
	 * the visitor is left alone.
	 *
	 * @param mixed $addresses    The recipients: one comma-separated text from Fluent Forms
	 *                            itself, or a list when another plugin made it one.
	 * @param mixed $notification The notification's settings.
	 * @return mixed
	 */
	public function route_to( $addresses, $notification = array() ) {
		if ( self::to_visitor( $notification ) ) {
			return $addresses;
		}
		$router = new Router( $this->options );
		if ( is_string( $addresses ) ) {
			return $router->route_string( $addresses );
		}
		return is_array( $addresses ) ? $router->route( $addresses ) : $addresses;
	}

	/**
	 * Tags in a notification's subject, unless it goes to the visitor.
	 *
	 * @param mixed $subject      The subject.
	 * @param mixed $notification The notification's settings.
	 * @return mixed
	 */
	public function tag_subject( $subject, $notification = array() ) {
		if ( ! is_string( $subject ) || self::to_visitor( $notification ) ) {
			return $subject;
		}
		return ( new Router( $this->options ) )->tag( $subject );
	}

	/**
	 * Whether a notification goes to the visitor: to a field of the form, or
	 * to an address that is the visitor's ({inputs.email}, which Fluent Forms
	 * has replaced by then).
	 *
	 * @param mixed $notification The notification's settings.
	 * @return bool
	 */
	private static function to_visitor( $notification ) {
		$to   = is_array( $notification ) && isset( $notification['sendTo'] ) && is_array( $notification['sendTo'] ) ? $notification['sendTo'] : array();
		$type = isset( $to['type'] ) ? $to['type'] : '';
		if ( 'field' === $type ) {
			return true;
		}
		return 'email' === $type && isset( $to['email'] ) && is_string( $to['email'] ) && Router::is_to_visitor( explode( ',', $to['email'] ) );
	}

	/**
	 * A Fluent Forms element as a field type.
	 *
	 * @param string $element The element, such as input_email.
	 * @return string
	 */
	private static function type_of( $element ) {
		$types = array(
			'input_email' => 'email',
			'textarea'    => 'textarea',
			'input_name'  => 'name',
		);
		return isset( $types[ $element ] ) ? $types[ $element ] : $element;
	}
}
