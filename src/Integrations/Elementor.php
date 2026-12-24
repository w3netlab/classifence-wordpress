<?php
/**
 * Elementor Pro forms.
 *
 * @package Classifence
 */

namespace Classifence\Integrations;

use Classifence\Areas;
use Classifence\Routing\Router;

defined( 'ABSPATH' ) || exit;

/**
 * Checks Elementor Pro's Form widget. elementor_pro/forms/validation and the
 * Ajax_Handler's add_error() / add_error_message() are documented at
 * developers.elementor.com/docs/hooks/forms; the form's fields come from the
 * record's 'fields' (id => type, title, value). Elementor documents no hook
 * for extra form markup, so the fields go into the widget's output through
 * elementor/widget/render_content, just before the form closes; Elementor
 * Pro posts every input of the form element, so they arrive in $_POST.
 *
 * Elementor 3.22+ caches each page's rendered elements ("element caching"),
 * which would keep the fields as first rendered: a time stamp that never
 * changes and no Turnstile widget if it was turned on later, so every visitor
 * would be refused. The Form widget is marked dynamic with
 * elementor/element/is_dynamic_content (Element_Base::should_render_shortcode),
 * so Elementor renders it on every request, and Elementor's cache is cleared
 * once when protection starts, so forms cached without our fields go.
 *
 * Smart routing changes the Email action's recipients and subject through
 * elementor_pro/forms/wp_mail_fields (Email and Email 2, Elementor Pro 3.x);
 * the copy to the visitor (Email 2, usually) is left alone.
 */
class Elementor extends Integration {

	const CACHE_CLEARED_OPTION = 'classifence_elementor_cache_cleared';

	/**
	 * Hook into Elementor Pro.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->options->get( 'protect_elementor' ) ) {
			add_action( 'admin_init', array( self::class, 'forget_cache_cleared' ) );
			return;
		}
		add_filter( 'elementor/widget/render_content', array( $this, 'add_fields' ), 20, 2 );
		add_filter( 'elementor/element/is_dynamic_content', array( $this, 'is_dynamic' ), 10, 3 );
		add_action( 'elementor_pro/forms/validation', array( $this, 'validate' ), 20, 2 );
		add_filter( 'elementor_pro/forms/wp_mail_fields', array( $this, 'route_mail' ), 20, 2 );
		add_action( 'admin_init', array( $this, 'clear_cache_once' ) );
	}

	/**
	 * Route a notification: the team's addresses and the subject's tags.
	 * Unchanged for mail to the visitor, or without an analysis.
	 *
	 * @param mixed $fields email_to, email_subject, … (comma-separated addresses).
	 * @param mixed $record The form record.
	 * @return mixed
	 */
	public function route_mail( $fields, $record = null ) {
		unset( $record );
		if ( ! is_array( $fields ) || ! isset( $fields['email_to'] ) ) {
			return $fields;
		}
		$to = array_values( array_filter( array_map( 'trim', explode( ',', (string) $fields['email_to'] ) ), array( Router::class, 'is_filled' ) ) );
		if ( Router::is_to_visitor( $to ) ) {
			return $fields;
		}
		$router             = new Router( $this->options );
		$fields['email_to'] = $router->route_string( (string) $fields['email_to'] );
		if ( isset( $fields['email_subject'] ) ) {
			$fields['email_subject'] = $router->tag( (string) $fields['email_subject'] );
		}
		return $fields;
	}

	/**
	 * Keep the Form widget out of Elementor's element cache.
	 *
	 * @param bool                 $is_dynamic What Elementor decided.
	 * @param array<string, mixed> $raw_data   The element's saved data.
	 * @param mixed                $element    The element.
	 * @return bool
	 */
	public function is_dynamic( $is_dynamic, $raw_data = array(), $element = null ) {
		unset( $element );
		if ( is_array( $raw_data ) && isset( $raw_data['widgetType'] ) && 'form' === $raw_data['widgetType'] ) {
			return true;
		}
		return (bool) $is_dynamic;
	}

	/**
	 * Clear Elementor's cache once when protection starts: a form cached while
	 * nothing marked it dynamic has no fields, and with Turnstile on every
	 * visitor would be refused.
	 *
	 * @return void
	 */
	public function clear_cache_once() {
		if ( get_option( self::CACHE_CLEARED_OPTION ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		update_option( self::CACHE_CLEARED_OPTION, '1', false );
		self::clear_elementor_cache();
	}

	/**
	 * Protection stops (the plugin is deactivated, or Elementor's forms are
	 * switched off): Elementor caches forms again, so clear when it restarts.
	 *
	 * @return void
	 */
	public static function forget_cache_cleared() {
		if ( get_option( self::CACHE_CLEARED_OPTION ) ) {
			delete_option( self::CACHE_CLEARED_OPTION );
		}
	}

	/**
	 * Ask Elementor to clear its cache (CSS files and cached elements).
	 *
	 * @return void
	 */
	public static function clear_elementor_cache() {
		if ( ! class_exists( '\Elementor\Plugin' ) ) {
			return;
		}
		$elementor = \Elementor\Plugin::$instance;
		if ( is_object( $elementor ) && isset( $elementor->files_manager ) && is_object( $elementor->files_manager ) && method_exists( $elementor->files_manager, 'clear_cache' ) ) {
			$elementor->files_manager->clear_cache();
		}
	}

	/**
	 * Whether a form has a CAPTCHA field of its own that works: Elementor's
	 * reCAPTCHA fields show nothing until their keys are set. hCaptcha and
	 * Turnstile fields come from add-ons and count as they are.
	 *
	 * @param mixed $fields The Form widget's fields, as Elementor stores them.
	 * @return bool
	 */
	private static function own_captcha( $fields ) {
		$handlers = array(
			'recaptcha'    => '\ElementorPro\Modules\Forms\Classes\Recaptcha_Handler',
			'recaptcha_v3' => '\ElementorPro\Modules\Forms\Classes\Recaptcha_V3_Handler',
		);
		foreach ( is_array( $fields ) ? $fields : array() as $field ) {
			$type = is_array( $field ) && isset( $field['field_type'] ) ? (string) $field['field_type'] : '';
			if ( in_array( $type, array( 'hcaptcha', 'turnstile' ), true ) ) {
				return true;
			}
			if ( isset( $handlers[ $type ] ) ) {
				$enabled = array( $handlers[ $type ], 'is_enabled' );
				if ( ! is_callable( $enabled ) || call_user_func( $enabled ) ) {
					return true;
				}
			}
		}
		return false;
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
		$fields = method_exists( $widget, 'get_settings_for_display' ) ? $widget->get_settings_for_display( 'form_fields' ) : array();
		return substr( $content, 0, $position ) . $this->plugin->form_fields( Areas::FORM, 'elementor', ! self::own_captcha( $fields ) ) . substr( $content, $position );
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
		// The form's settings, not the record's fields: Elementor drops a CAPTCHA field it has checked.
		$own     = method_exists( $record, 'get_form_settings' ) && self::own_captcha( $record->get_form_settings( 'form_fields' ) );
		$verdict = $this->check(
			Areas::FORM,
			'elementor',
			array_merge(
				self::guess( $items ),
				array(
					'form_id' => $form_id,
					'skip'    => $own ? array( 'turnstile' ) : array(),
				)
			)
		);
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
