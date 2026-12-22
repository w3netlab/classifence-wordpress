<?php
/**
 * The login forms: WordPress's and WooCommerce's.
 *
 * @package Classifence
 */

namespace Classifence\Integrations;

use Classifence\Areas;

defined( 'ABSPATH' ) || exit;

/**
 * Checks logins from wp-login.php (also custom forms that post to it, such
 * as wp_login_form()) and WooCommerce's My Account form, before WordPress
 * accepts the password. Logins through XML-RPC, the REST API or application
 * passwords have no form, so only the lockout applies to them.
 */
class Login extends Integration {

	/**
	 * Hook into the login forms.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->options->get( 'protect_login' ) ) {
			add_action( 'login_form', array( $this, 'print_core_fields' ) );
			add_filter( 'login_form_middle', array( $this, 'add_widget_fields' ) );
		}
		if ( $this->options->get( 'protect_woocommerce' ) ) {
			add_action( 'woocommerce_login_form', array( $this, 'print_woocommerce_fields' ) );
		}
		add_filter( 'authenticate', array( $this, 'filter_authenticate' ), 25, 2 );
	}

	/**
	 * Fields in wp-login.php's form.
	 *
	 * @return void
	 */
	public function print_core_fields() {
		$this->print_fields( Areas::LOGIN, 'login' );
	}

	/**
	 * Fields in forms printed by wp_login_form() (widgets, themes).
	 *
	 * @param string $html What other plugins added.
	 * @return string
	 */
	public function add_widget_fields( $html ) {
		return (string) $html . $this->plugin->form_fields( Areas::LOGIN, 'login' );
	}

	/**
	 * Fields in WooCommerce's login form.
	 *
	 * @return void
	 */
	public function print_woocommerce_fields() {
		$this->print_fields( Areas::LOGIN, 'woocommerce-login' );
	}

	/**
	 * Which form sent this login, if one of ours.
	 *
	 * @return string core, woocommerce, or empty.
	 */
	private function source() {
		// Each form is looked for on its own, so a field of one added to the
		// other's request cannot switch the check off.
		if ( $this->options->get( 'protect_login' ) && self::on_login_page() && self::posted( 'log' ) ) {
			return 'core';
		}
		if ( $this->options->get( 'protect_woocommerce' ) && self::posted_to_woocommerce( 'woocommerce-login-nonce', 'woocommerce-login' ) ) {
			return 'woocommerce';
		}
		return '';
	}

	/**
	 * Refuse a login the checks stop, whatever the password.
	 *
	 * @param \WP_User|\WP_Error|null $user     The result so far.
	 * @param string                  $username The user name typed.
	 * @return \WP_User|\WP_Error|null
	 */
	public function filter_authenticate( $user, $username = '' ) {
		$source = $this->source();
		if ( '' === $source || '' === trim( (string) $username ) ) {
			return $user;
		}
		$verdict = $this->check( Areas::LOGIN, $source, array( 'name' => (string) $username ) );
		if ( ! $verdict->stops() ) {
			return $user;
		}
		return new \WP_Error( 'classifence_blocked', $verdict->message );
	}
}
