<?php
/**
 * The registration forms: WordPress's and WooCommerce's.
 *
 * @package Classifence
 */

namespace Classifence\Integrations;

use Classifence\Areas;

defined( 'ABSPATH' ) || exit;

/**
 * Checks sign-ups before the account is created. WooCommerce's check runs
 * only for its My Account form, never for accounts made at checkout, so a
 * purchase is never refused here.
 */
class Registration extends Integration {

	/**
	 * Hook into the registration forms.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->options->get( 'protect_register' ) ) {
			add_action( 'register_form', array( $this, 'print_core_fields' ) );
			add_filter( 'registration_errors', array( $this, 'filter_core_errors' ), 20, 3 );
		}
		if ( $this->options->get( 'protect_woocommerce' ) ) {
			add_action( 'woocommerce_register_form', array( $this, 'print_woocommerce_fields' ) );
			add_filter( 'woocommerce_registration_errors', array( $this, 'filter_woocommerce_errors' ), 20, 3 );
		}
	}

	/**
	 * Fields in wp-login.php's registration form.
	 *
	 * @return void
	 */
	public function print_core_fields() {
		$this->print_fields( Areas::REGISTER, 'register' );
	}

	/**
	 * Fields in WooCommerce's registration form.
	 *
	 * @return void
	 */
	public function print_woocommerce_fields() {
		$this->print_fields( Areas::REGISTER, 'woocommerce-register' );
	}

	/**
	 * Check a WordPress sign-up.
	 *
	 * @param \WP_Error $errors The form's errors so far.
	 * @param string    $login  The user name.
	 * @param string    $email  The email.
	 * @return \WP_Error
	 */
	public function filter_core_errors( $errors, $login, $email ) {
		return $this->check_signup( $errors, 'core', $login, $email );
	}

	/**
	 * Check a WooCommerce My Account sign-up.
	 *
	 * @param \WP_Error $errors The form's errors so far.
	 * @param string    $login  The user name (empty when WooCommerce makes it).
	 * @param string    $email  The email.
	 * @return \WP_Error
	 */
	public function filter_woocommerce_errors( $errors, $login, $email ) {
		// Checkout, or code: not the My Account form.
		if ( ! self::posted_to_woocommerce( 'woocommerce-register-nonce', 'woocommerce-register' ) ) {
			return $errors;
		}
		return $this->check_signup( $errors, 'woocommerce', $login, $email );
	}

	/**
	 * Run the checks and add the visitor's message to the errors.
	 *
	 * @param mixed  $errors      The form's errors so far.
	 * @param string $integration core or woocommerce.
	 * @param string $login       The user name.
	 * @param string $email       The email.
	 * @return mixed
	 */
	private function check_signup( $errors, $integration, $login, $email ) {
		// The form is refused anyway (name taken, bad email): no need to check.
		if ( ! $errors instanceof \WP_Error || $errors->has_errors() ) {
			return $errors;
		}
		$verdict = $this->check(
			Areas::REGISTER,
			$integration,
			array(
				'email' => (string) $email,
				'name'  => (string) $login,
			)
		);
		if ( $verdict->stops() ) {
			$errors->add( 'classifence_blocked', $verdict->message );
		}
		return $errors;
	}
}
