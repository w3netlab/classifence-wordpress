<?php
/**
 * Functions for developers: protect any form with Classifence.
 *
 * In the form, print the protection fields (bot traps, and Turnstile where
 * it is on for contact forms):
 *
 *     echo classifence_form_fields( 'my-form' );
 *
 * When the form is sent, before acting on it:
 *
 *     $check = classifence_check(
 *         array(
 *             'email'   => $email,
 *             'name'    => $name,
 *             'subject' => $subject,
 *             'message' => $message,
 *             'form'    => 'my-form',
 *         )
 *     );
 *     if ( ! $check['allowed'] ) {
 *         // Refuse, showing $check['message'] to the visitor.
 *     }
 *
 * @package Classifence
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'classifence_form_fields' ) ) {
	/**
	 * The protection fields to print inside a form.
	 *
	 * @param string $action A short name for the form (letters, digits, - and _), shown in Turnstile's analytics.
	 * @param string $area   login, register, lost_password, comment or form (the default).
	 * @return string HTML, already escaped.
	 */
	function classifence_form_fields( $action = 'custom', $area = 'form' ) {
		return ( new Classifence\Integrations\Custom( Classifence\Plugin::instance() ) )->fields( (string) $action, (string) $area );
	}
}

if ( ! function_exists( 'classifence_check' ) ) {
	/**
	 * Check what a visitor sent, with every check the site has turned on.
	 *
	 * The protection fields are read from the request ($_POST). In monitor mode
	 * the answer is always allowed, and the log shows what would have happened.
	 *
	 * @param array<string, mixed> $fields email, name, subject, message, form (a name or ID), area (as above).
	 * @return array{allowed: bool, action: string, reason: string, message: string} action is allow, block, spam or hold;
	 *                                                                             message is for the visitor.
	 */
	function classifence_check( array $fields = array() ) {
		return ( new Classifence\Integrations\Custom( Classifence\Plugin::instance() ) )->run( $fields );
	}
}
