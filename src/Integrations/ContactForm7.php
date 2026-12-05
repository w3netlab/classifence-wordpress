<?php
/**
 * Contact Form 7.
 *
 * @package Classifence
 */

namespace Classifence\Integrations;

use Classifence\Areas;
use Classifence\Routing\Router;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks checked in Contact Form 7 6.2's source: wpcf7_form_elements (the
 * form's inner HTML), wpcf7_spam (after field validation, before mail; a true
 * result sets the "spam" status, logged with add_spam_log()), and
 * wpcf7_display_message (to show the visitor's message for that status).
 * When Contact Form 7's own Turnstile integration is on, it draws and checks
 * its widget, so ours steps aside: a token can be verified only once.
 */
class ContactForm7 extends Integration {

	/**
	 * The message for the visitor after a stopped submission.
	 *
	 * @var string
	 */
	private $message = '';

	/**
	 * Hook into Contact Form 7.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->options->get( 'protect_cf7' ) ) {
			return;
		}
		add_filter( 'wpcf7_form_elements', array( $this, 'add_fields' ), 20 );
		add_filter( 'wpcf7_spam', array( $this, 'filter_spam' ), 20, 2 );
		add_filter( 'wpcf7_display_message', array( $this, 'display_message' ), 20, 2 );
		add_filter( 'wpcf7_mail_components', array( $this, 'route_mail' ), 20, 3 );
	}

	/**
	 * Whether Contact Form 7's own Turnstile is on.
	 *
	 * @return bool
	 */
	private static function own_turnstile() {
		return class_exists( 'WPCF7_Turnstile' ) && \WPCF7_Turnstile::get_instance()->is_active();
	}

	/**
	 * Put the protection fields before the submit button (or at the end).
	 *
	 * @param string $html The form's inner HTML.
	 * @return string
	 */
	public function add_fields( $html ) {
		$fields = $this->plugin->form_fields( Areas::FORM, 'cf7', ! self::own_turnstile() );
		$count  = 0;
		$result = preg_replace( '/(<(?:input|button)\b[^>]*\btype=["\']submit["\'])/i', addcslashes( $fields, '\\$' ) . '$1', (string) $html, 1, $count );
		return ( is_string( $result ) && $count > 0 ) ? $result : $html . $fields;
	}

	/**
	 * Check a submission that passed Contact Form 7's own validation.
	 *
	 * @param bool  $spam       Whether it is spam already.
	 * @param mixed $submission The WPCF7_Submission object.
	 * @return bool
	 */
	public function filter_spam( $spam, $submission ) {
		if ( $spam || ! is_object( $submission ) || ! method_exists( $submission, 'get_contact_form' ) || ! method_exists( $submission, 'get_posted_data' ) ) {
			return $spam;
		}
		$form  = $submission->get_contact_form();
		$items = array();
		foreach ( $form->scan_form_tags() as $tag ) {
			if ( '' === (string) $tag->name ) {
				continue;
			}
			$items[] = array(
				'key'   => (string) $tag->name,
				'type'  => (string) $tag->basetype,
				'label' => '',
				'value' => $submission->get_posted_data( $tag->name ),
			);
		}
		$verdict = $this->check(
			Areas::FORM,
			'cf7',
			array_merge(
				self::guess( $items ),
				array(
					'form_id' => (string) $form->id(),
					'skip'    => self::own_turnstile() ? array( 'turnstile' ) : array(),
				)
			)
		);
		if ( ! $verdict->stops() ) {
			return $spam;
		}
		if ( method_exists( $submission, 'add_spam_log' ) ) {
			$submission->add_spam_log(
				array(
					'agent'  => 'classifence',
					'reason' => $verdict->reason,
				)
			);
		}
		$this->message = $verdict->message;
		return true;
	}

	/**
	 * Smart routing: the form's main mail (not "Mail (2)", the copy to the
	 * visitor) goes to the team's address, with tags in its subject.
	 *
	 * @param mixed $components Subject, sender, body, recipient, headers, attachments.
	 * @param mixed $form       The contact form.
	 * @param mixed $mail       The WPCF7_Mail being sent.
	 * @return mixed
	 */
	public function route_mail( $components, $form = null, $mail = null ) {
		unset( $form );
		if ( ! is_array( $components ) || ( is_object( $mail ) && method_exists( $mail, 'name' ) && 'mail' !== $mail->name() ) ) {
			return $components;
		}
		$router = new Router( $this->options );
		if ( isset( $components['recipient'] ) ) {
			$components['recipient'] = $router->route_string( (string) $components['recipient'] );
		}
		if ( isset( $components['subject'] ) ) {
			$components['subject'] = $router->tag( (string) $components['subject'] );
		}
		return $components;
	}

	/**
	 * Show the visitor's message instead of the form's spam message.
	 *
	 * @param string $message The message.
	 * @param string $status  The submission's status.
	 * @return string
	 */
	public function display_message( $message, $status ) {
		return ( 'spam' === $status && '' !== $this->message ) ? $this->message : $message;
	}
}
