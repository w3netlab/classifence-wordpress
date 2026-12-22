<?php
/**
 * A stand-in for WPForms' wpforms() for the tests: obj( 'process' ) returns
 * the test's process object, and its CAPTCHA settings are the test's.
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

if ( ! function_exists( 'wpforms_get_captcha_settings' ) ) {
	/**
	 * WPForms' CAPTCHA settings.
	 *
	 * @return array<string, string>
	 */
	function wpforms_get_captcha_settings() {
		return isset( $GLOBALS['classifence_test_wpforms_captcha'] ) ? $GLOBALS['classifence_test_wpforms_captcha'] : array( 'provider' => 'none' );
	}
}
