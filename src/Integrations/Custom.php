<?php
/**
 * Any other form, for developers.
 *
 * @package Classifence
 */

namespace Classifence\Integrations;

use Classifence\Areas;

defined( 'ABSPATH' ) || exit;

/**
 * Behind classifence_form_fields() and classifence_check(): a theme's or
 * plugin's own form prints the fields and calls the check when it is sent.
 */
class Custom extends Integration {

	/**
	 * Nothing to hook: the functions are called directly.
	 *
	 * @return void
	 */
	public function register() {
	}

	/**
	 * The protection fields' HTML.
	 *
	 * @param string $action Turnstile's action name.
	 * @param string $area   An area; form by default.
	 * @return string
	 */
	public function fields( $action = 'custom', $area = Areas::FORM ) {
		return $this->plugin->form_fields( in_array( $area, Areas::slugs(), true ) ? $area : Areas::FORM, $action );
	}

	/**
	 * Check what a visitor sent.
	 *
	 * @param array<string, mixed> $fields email, name, subject, message, form, area.
	 * @return array{allowed: bool, action: string, reason: string, message: string}
	 */
	public function run( array $fields ) {
		$area    = isset( $fields['area'] ) && in_array( $fields['area'], Areas::slugs(), true ) ? $fields['area'] : Areas::FORM;
		$verdict = $this->check(
			$area,
			'custom',
			array(
				'email'   => isset( $fields['email'] ) ? self::flat( $fields['email'] ) : '',
				'name'    => isset( $fields['name'] ) ? self::flat( $fields['name'] ) : '',
				'subject' => isset( $fields['subject'] ) ? self::flat( $fields['subject'] ) : '',
				'message' => isset( $fields['message'] ) ? self::flat( $fields['message'] ) : '',
				'form_id' => isset( $fields['form'] ) ? self::flat( $fields['form'] ) : '',
			)
		);
		return array(
			'allowed' => ! $verdict->stops(),
			'action'  => $verdict->action,
			'reason'  => $verdict->reason,
			'message' => $verdict->message,
		);
	}
}
