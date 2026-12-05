<?php
/**
 * A stand-in for WPForms' wpforms() for the tests: obj( 'process' ) returns
 * the test's process object.
 *
 * @package Classifence
 */

if ( ! function_exists( 'wpforms' ) ) {
	/**
	 * WPForms' container.
	 *
	 * @return object
	 */
	function wpforms() {
		return new class() {
			/**
			 * An object by name.
			 *
			 * @param string $name The name.
			 * @return object|null
			 */
			public function obj( $name ) {
				return 'process' === $name ? $GLOBALS['classifence_test_wpforms_process'] : null;
			}
		};
	}
}
