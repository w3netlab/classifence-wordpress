<?php
/**
 * Elementor Pro forms.
 *
 * @package Classifence
 */

namespace Classifence\Integrations;

use Classifence\Areas;

defined( 'ABSPATH' ) || exit;

/**
 * Checks Elementor Pro's Form widget. elementor_pro/forms/validation and the
 * Ajax_Handler's add_error() / add_error_message() are documented at
 * developers.elementor.com/docs/hooks/forms; the form's fields come from the
 * record's 'fields' (id => type, title, value). Elementor documents no hook
 * for extra form markup, so the fields go into the widget's output through
 * elementor/widget/render_content, just before the form closes; Elementor
 * Pro posts every input of the form element, so they arrive in $_POST.
 */
class Elementor extends Integration {

	/**
	 * Hook into Elementor Pro.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->options->get( 'protect_elementor' ) ) {
			return;
		}
		add_filter( 'elementor/widget/render_content', array( $this, 'add_fields' ), 20, 2 );
		add_action( 'elementor_pro/forms/validation', array( $this, 'validate' ), 20, 2 );
	}

	/**
	 * Put the protection fields inside the Form widget, before it closes.
	 *
	 * @param string $content The widget's HTML.
	 * @param mixed  $widget  The widget.
	 * @return string
	 */
	public function add_fields( $content, $widget ) {
		if ( ! is_object( $widget ) || ! method_exists( $widget, 'get_name' ) || 'form' !== $widget->get_name() ) {
			return $content;
		}
		$position = strripos( (string) $content, '</form>' );
		if ( false === $position ) {
			return $content;
		}
		return substr( $content, 0, $position ) . $this->plugin->form_fields( Areas::FORM, 'elementor' ) . substr( $content, $position );
	}

	/**
	 * Check a submission that passed Elementor's own validation.
	 *
	 * @param mixed $record       The Form_Record.
	 * @param mixed $ajax_handler The Ajax_Handler.
	 * @return void
	 */
	public function validate( $record, $ajax_handler ) {
		if ( ! is_object( $record ) || ! method_exists( $record, 'get' ) || ! is_object( $ajax_handler ) ) {
			return;
		}
		// Refused already: nothing to add.
		if ( property_exists( $ajax_handler, 'errors' ) && ! empty( $ajax_handler->errors ) ) {
			return;
		}
		$fields = $record->get( 'fields' );
		$items  = array();
		$first  = '';
		foreach ( is_array( $fields ) ? $fields : array() as $id => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$first   = '' === $first ? (string) $id : $first;
			$items[] = array(
				'key'   => (string) $id,
				'type'  => isset( $field['type'] ) ? (string) $field['type'] : '',
				'label' => isset( $field['title'] ) ? (string) $field['title'] : '',
				'value' => isset( $field['value'] ) ? $field['value'] : '',
			);
		}
		$form_id = method_exists( $record, 'get_form_settings' ) ? (string) $record->get_form_settings( 'id' ) : '';
		$verdict = $this->check( Areas::FORM, 'elementor', array_merge( self::guess( $items ), array( 'form_id' => $form_id ) ) );
		if ( ! $verdict->stops() ) {
			return;
		}
		if ( method_exists( $ajax_handler, 'add_error_message' ) ) {
			$ajax_handler->add_error_message( $verdict->message );
		}
		if ( method_exists( $ajax_handler, 'add_error' ) ) {
			$ajax_handler->add_error( '' === $first ? 'form' : $first, $verdict->message );
		}
	}
}
