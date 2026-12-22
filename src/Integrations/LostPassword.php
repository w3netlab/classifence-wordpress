<?php
/**
 * The lost password forms: WordPress's and WooCommerce's.
 *
 * @package Classifence
 */

namespace Classifence\Integrations;

use Classifence\Areas;

defined( 'ABSPATH' ) || exit;

/**
 * Checks password reset requests before WordPress emails a link, so bots
 * cannot use the form to flood people with reset emails.
 */
class LostPassword extends Integration {

	/**
	 * Hook into the lost password forms.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->options->get( 'protect_lost_password' ) ) {
			add_action( 'lostpassword_form', array( $this, 'print_core_fields' ) );
		}
		if ( $this->options->get( 'protect_woocommerce' ) ) {
			add_action( 'woocommerce_lostpassword_form', array( $this, 'print_woocommerce_fields' ) );
		}
		add_action( 'lostpassword_post', array( $this, 'check_request' ), 20, 2 );
	}

	/**
	 * Fields in wp-login.php's lost password form.
	 *
	 * @return void
	 */
	public function print_core_fields() {
		$this->print_fields( Areas::LOST_PASSWORD, 'lost-password' );
	}

	/**
	 * Fields in WooCommerce's lost password form.
	 *
	 * @return void
	 */
	public function print_woocommerce_fields() {
		$this->print_fields( Areas::LOST_PASSWORD, 'woocommerce-lost-password' );
	}

	/**
	 * Which form sent the request, if one of ours.
	 *
	 * @return string core, woocommerce, or empty.
	 */
	private function source() {
		// Each form is looked for on its own, as for logins.
		if ( $this->options->get( 'protect_lost_password' ) && self::on_login_page() && self::posted( 'user_login' ) ) {
			return 'core';
		}
		if ( $this->options->get( 'protect_woocommerce' ) && self::posted_to_woocommerce( 'woocommerce-lost-password-nonce', 'lost_password' ) ) {
			return 'woocommerce';
		}
		return '';
	}

	/**
	 * Check a reset request; an error stops WordPress sending the email.
	 *
	 * @param \WP_Error           $errors    The request's errors so far.
	 * @param \WP_User|false|null $user_data The account asked for, if found.
	 * @return void
	 */
	public function check_request( $errors, $user_data = null ) {
		$source = $this->source();
		if ( '' === $source || ! $errors instanceof \WP_Error ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the form's own handler checks its nonce; this only reads what was typed.
		$typed   = isset( $_POST['user_login'] ) ? sanitize_text_field( wp_unslash( $_POST['user_login'] ) ) : '';
		$email   = $user_data instanceof \WP_User ? $user_data->user_email : ( is_email( $typed ) ? $typed : '' );
		$verdict = $this->check(
			Areas::LOST_PASSWORD,
			$source,
			array(
				'email' => $email,
				'name'  => $typed,
			)
		);
		if ( $verdict->stops() ) {
			$errors->add( 'classifence_blocked', $verdict->message );
		}
	}
}
