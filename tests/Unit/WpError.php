<?php
/**
 * The smallest WP_Error the unit tests need.
 *
 * @package Classifence
 */

if ( ! class_exists( 'WP_Error' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound,Generic.Classes.OpeningBraceSameLine.ContentAfterBrace
	class WP_Error {

		/**
		 * The message.
		 *
		 * @var string
		 */
		private $message;

		/**
		 * Create an error.
		 *
		 * @param string $code    Code.
		 * @param string $message Message.
		 */
		public function __construct( $code = '', $message = '' ) {
			unset( $code );
			$this->message = $message;
		}

		/**
		 * The message.
		 *
		 * @return string
		 */
		public function get_error_message() {
			return $this->message;
		}
	}
}
