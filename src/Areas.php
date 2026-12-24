<?php
/**
 * The places a submission can come from.
 *
 * @package Classifence
 */

namespace Classifence;

defined( 'ABSPATH' ) || exit;

/**
 * Areas let a rule apply to some places only: country rules for contact
 * forms but not logins, Turnstile on registration only, and so on.
 */
class Areas {

	const LOGIN         = 'login';
	const REGISTER      = 'register';
	const LOST_PASSWORD = 'lost_password';
	const COMMENT       = 'comment';
	const FORM          = 'form';

	/**
	 * Every area: slug => label.
	 *
	 * @return array<string, string>
	 */
	public static function all() {
		return array(
			self::LOGIN         => __( 'Login', 'classifence' ),
			self::REGISTER      => __( 'Registration', 'classifence' ),
			self::LOST_PASSWORD => __( 'Lost password', 'classifence' ),
			self::COMMENT       => __( 'Comments', 'classifence' ),
			self::FORM          => __( 'Contact forms', 'classifence' ),
		);
	}

	/**
	 * The area slugs.
	 *
	 * @return string[]
	 */
	public static function slugs() {
		return array( self::LOGIN, self::REGISTER, self::LOST_PASSWORD, self::COMMENT, self::FORM );
	}

	/**
	 * Where Classifence's own checks may run. Never login or lost password:
	 * nothing typed there is sent (readme, External services).
	 *
	 * @return string[]
	 */
	public static function cloud_slugs() {
		return array( self::REGISTER, self::COMMENT, self::FORM );
	}

	/**
	 * Where visitors write a message, so where AI spam detection reads one: a
	 * sign-up is a name and an email, with nothing for the AI to read.
	 *
	 * @return string[]
	 */
	public static function message_slugs() {
		return array( self::COMMENT, self::FORM );
	}
}
