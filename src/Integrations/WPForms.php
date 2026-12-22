<?php
/**
 * WPForms.
 *
 * @package Classifence
 */

namespace Classifence\Integrations;

use Classifence\Areas;
use Classifence\Routing\Router;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks checked in WPForms 2.0's source: wpforms_display_submit_before (just
 * before the submit button) and wpforms_process (after WPForms' own field
 * validation and spam checks; an error in the process object's
 * errors[form id]['header'] stops the submission and is shown above the
 * form). A form using WPForms' own CAPTCHA keeps it, and ours steps aside.
 */
class WPForms extends Integration {

	/**
	 * Hook into WPForms.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->options->get( 'protect_wpforms' ) ) {
			return;
		}
		add_action( 'wpforms_display_submit_before', array( $this, 'print_form_fields' ), 20 );
		add_action( 'wpforms_process', array( $this, 'process' ), 20, 3 );
		add_filter( 'wpforms_entry_email_atts', array( $this, 'route_mail' ), 20 );
	}

	/**
	 * Whether the form shows WPForms' own CAPTCHA: switched on for the form,
	 * and set up in WPForms (a provider with both keys). Without those WPForms
	 * shows nothing, whatever the form's switch says.
	 *
	 * @param mixed $form_data The form's settings.
	 * @return bool
	 */
	private static function own_captcha( $form_data ) {
		if ( ! is_array( $form_data ) || empty( $form_data['settings']['recaptcha'] ) ) {
			return false;
		}
		if ( ! function_exists( 'wpforms_get_captcha_settings' ) ) {
			return true;
		}
		$captcha = wpforms_get_captcha_settings();
		return is_array( $captcha ) && ! empty( $captcha['provider'] ) && 'none' !== $captcha['provider'] && ! empty( $captcha['site_key'] ) && ! empty( $captcha['secret_key'] );
	}

	/**
	 * Print the protection fields before the submit button.
	 *
	 * @param mixed $form_data The form's settings.
	 * @return void
	 */
	public function print_form_fields( $form_data ) {
		$this->print_fields( Areas::FORM, 'wpforms', ! self::own_captcha( $form_data ) );
	}

	/**
	 * Smart routing: a notification goes to the team's address, with tags in
	 * its subject; one sent to the visitor is left alone.
	 *
	 * @param mixed $email The notification: address (a list), subject, and more.
	 * @return mixed
	 */
	public function route_mail( $email ) {
		if ( ! is_array( $email ) || ! isset( $email['address'] ) ) {
			return $email;
		}
		$addresses = is_array( $email['address'] ) ? $email['address'] : array_map( 'trim', explode( ',', (string) $email['address'] ) );
		if ( Router::is_to_visitor( $addresses ) ) {
			return $email;
		}
		$router           = new Router( $this->options );
		$email['address'] = $router->route( $addresses );
		if ( isset( $email['subject'] ) ) {
			$email['subject'] = $router->tag( (string) $email['subject'] );
		}
		return $email;
	}

	/**
	 * Check a submission that passed WPForms' own checks.
	 *
	 * @param mixed $fields    The processed fields: id => name, value, type.
	 * @param mixed $entry     The raw entry.
	 * @param mixed $form_data The form's settings.
	 * @return void
	 */
	public function process( $fields, $entry, $form_data ) {
		unset( $entry );
		if ( ! is_array( $form_data ) || empty( $form_data['id'] ) || ! function_exists( 'wpforms' ) ) {
			return;
		}
		$form_id = (int) $form_data['id'];
		$process = wpforms()->obj( 'process' );
		// Refused already: nothing to add.
		if ( ! is_object( $process ) || ! property_exists( $process, 'errors' ) || ! empty( $process->errors[ $form_id ] ) ) {
			return;
		}
		$items = array();
		foreach ( is_array( $fields ) ? $fields : array() as $field ) {
			if ( is_array( $field ) ) {
				$items[] = array(
					'key'   => isset( $field['id'] ) ? (string) $field['id'] : '',
					'type'  => isset( $field['type'] ) ? (string) $field['type'] : '',
					'label' => isset( $field['name'] ) ? (string) $field['name'] : '',
					'value' => isset( $field['value'] ) ? $field['value'] : '',
				);
			}
		}
		$verdict = $this->check(
			Areas::FORM,
			'wpforms',
			array_merge(
				self::guess( $items ),
				array(
					'form_id' => (string) $form_id,
					'skip'    => self::own_captcha( $form_data ) ? array( 'turnstile' ) : array(),
				)
			)
		);
		if ( $verdict->stops() ) {
			$process->errors[ $form_id ]['header'] = $verdict->message;
		}
	}
}
