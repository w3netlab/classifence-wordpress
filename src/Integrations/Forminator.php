<?php
/**
 * Forminator.
 *
 * @package Classifence
 */

namespace Classifence\Integrations;

use Classifence\Areas;
use Classifence\Routing\Router;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks checked in Forminator 1.58's source: forminator_render_form_submit_markup
 * (the hidden fields next to the submit button) and
 * forminator_custom_form_submit_errors (errors as a list of field id =>
 * message; any error stops the submission). Field ids are type-number, such
 * as email-1 or textarea-1. A form with Forminator's own CAPTCHA keeps it,
 * and ours steps aside.
 */
class Forminator extends Integration {

	/**
	 * Hook into Forminator.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->options->get( 'protect_forminator' ) ) {
			return;
		}
		add_filter( 'forminator_render_form_submit_markup', array( $this, 'add_fields' ), 20, 2 );
		add_filter( 'forminator_custom_form_submit_errors', array( $this, 'validate' ), 20, 3 );
		add_filter( 'forminator_form_get_admin_email_recipients', array( $this, 'route_to' ), 20 );
		add_filter( 'forminator_custom_form_mail_admin_subject', array( $this, 'tag_subject' ), 20 );
	}

	/**
	 * Whether a form has Forminator's own CAPTCHA field.
	 *
	 * @param int $form_id The form's ID.
	 * @return bool
	 */
	private static function own_captcha( $form_id ) {
		$api = array( 'Forminator_API', 'get_form_fields_by_type' );
		if ( ! is_callable( $api ) ) {
			return false;
		}
		$fields = call_user_func( $api, (int) $form_id, 'captcha' );
		return is_array( $fields ) && array() !== $fields;
	}

	/**
	 * The labels of a form's fields. Forminator names a field by its kind
	 * ("text-1"): only the label says what it is for.
	 *
	 * @param int $form_id The form's ID.
	 * @return array<string, string> Field ID => label.
	 */
	private static function labels( $form_id ) {
		$api = array( 'Forminator_API', 'get_form_fields' );
		if ( ! is_callable( $api ) ) {
			return array();
		}
		$fields = call_user_func( $api, $form_id );
		$out    = array();
		foreach ( is_array( $fields ) ? $fields : array() as $field ) {
			$field = is_object( $field ) && method_exists( $field, 'to_array' ) ? $field->to_array() : $field;
			if ( is_array( $field ) && isset( $field['element_id'], $field['field_label'] ) && is_scalar( $field['field_label'] ) ) {
				$out[ (string) $field['element_id'] ] = (string) $field['field_label'];
			}
		}
		return $out;
	}

	/**
	 * Add the protection fields to the form's hidden fields.
	 *
	 * @param string $html    The markup.
	 * @param mixed  $form_id The form's ID.
	 * @return string
	 */
	public function add_fields( $html, $form_id ) {
		return (string) $html . $this->plugin->form_fields( Areas::FORM, 'forminator', ! self::own_captcha( (int) $form_id ) );
	}

	/**
	 * Check a submission that passed Forminator's own validation.
	 *
	 * @param mixed $errors  Errors so far: a list of field id => message.
	 * @param mixed $form_id The form's ID.
	 * @param mixed $data    The fields: a list of name, value.
	 * @return mixed
	 */
	public function validate( $errors, $form_id, $data ) {
		if ( ! empty( $errors ) || ! is_array( $data ) ) {
			return $errors;
		}
		$items  = array();
		$first  = '';
		$labels = self::labels( (int) $form_id );
		foreach ( $data as $field ) {
			if ( ! is_array( $field ) || ! isset( $field['name'] ) ) {
				continue;
			}
			$name    = (string) $field['name'];
			$first   = '' === $first ? $name : $first;
			$items[] = array(
				'key'   => $name,
				'type'  => (string) preg_replace( '/-\d+$/', '', $name ),
				'label' => isset( $labels[ $name ] ) ? $labels[ $name ] : '',
				'value' => isset( $field['value'] ) ? $field['value'] : '',
			);
		}
		$guess   = self::guess( $items );
		$verdict = $this->check(
			Areas::FORM,
			'forminator',
			array_merge(
				$guess,
				array(
					'form_id' => (string) (int) $form_id,
					'skip'    => self::own_captcha( (int) $form_id ) ? array( 'turnstile' ) : array(),
				)
			)
		);
		if ( $verdict->stops() ) {
			$errors   = is_array( $errors ) ? $errors : array();
			$target   = self::field_for( $items, $guess, $first );
			$errors[] = array( $target => $verdict->message );
		}
		return $errors;
	}

	/**
	 * Smart routing: the admin notification goes to the team's address.
	 *
	 * @param mixed $addresses The recipients (a list).
	 * @return mixed
	 */
	public function route_to( $addresses ) {
		return is_array( $addresses ) ? ( new Router( $this->options ) )->route( $addresses ) : $addresses;
	}

	/**
	 * Tags in the admin notification's subject.
	 *
	 * @param mixed $subject The subject.
	 * @return mixed
	 */
	public function tag_subject( $subject ) {
		return is_string( $subject ) ? ( new Router( $this->options ) )->tag( $subject ) : $subject;
	}

	/**
	 * The field to show the message under: the email field, else the first.
	 *
	 * @param array<int, array{key: string, type: string, label: string, value: mixed}> $items The fields.
	 * @param array{email: string, name: string, subject: string, message: string}      $guess What was found.
	 * @param string                                                                    $first The first field.
	 * @return string
	 */
	private static function field_for( array $items, array $guess, $first ) {
		foreach ( $items as $item ) {
			if ( '' !== $guess['email'] && self::flat( $item['value'] ) === $guess['email'] ) {
				return $item['key'];
			}
		}
		return '' === $first ? 'submit' : $first;
	}
}
