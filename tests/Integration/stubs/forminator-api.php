<?php
/**
 * Forminator's API, as much of it as the tests need.
 *
 * @package Classifence
 */

if ( ! class_exists( 'Forminator_API' ) ) {
	/**
	 * Answers as Forminator 1.58 does for a form with one text field.
	 */
	class Forminator_API {

		/**
		 * The form's fields.
		 *
		 * @param int $id The form's ID.
		 * @return object[]
		 */
		public static function get_form_fields( $id ) {
			unset( $id );
			return array(
				new class() {
					/**
					 * The field's settings.
					 *
					 * @return array<string, string>
					 */
					public function to_array() {
						return array(
							'element_id'  => 'text-1',
							'type'        => 'text',
							'field_label' => 'Message',
						);
					}
				},
			);
		}
	}
}
