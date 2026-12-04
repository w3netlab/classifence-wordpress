<?php
/**
 * What a refused visitor reads.
 *
 * @package Classifence
 */

namespace Classifence;

defined( 'ABSPATH' ) || exit;

/**
 * Four messages, each replaceable on the Rules tab. They never say which rule
 * matched, so a spammer learns nothing; the log says it for the site owner.
 */
class Messages {

	const BLOCKED    = 'msg_blocked';
	const COUNTRY    = 'msg_country';
	const RATE_LIMIT = 'msg_rate_limit';
	const TURNSTILE  = 'msg_turnstile';

	/**
	 * The default text of each message.
	 *
	 * @return array<string, string>
	 */
	public static function defaults() {
		return array(
			self::BLOCKED    => __( 'Sorry, we could not accept this. If you think this is a mistake, please contact us another way.', 'classifence' ),
			self::COUNTRY    => __( 'Sorry, we do not accept this from your location.', 'classifence' ),
			self::RATE_LIMIT => __( 'Too many attempts. Please wait a few minutes, then try again.', 'classifence' ),
			self::TURNSTILE  => __( 'Please complete the security check, then try again.', 'classifence' ),
		);
	}

	/**
	 * A message: the site's own wording, or the default.
	 *
	 * @param Options $options The settings.
	 * @param string  $name    One of the constants.
	 * @return string
	 */
	public static function get( Options $options, $name ) {
		$custom = trim( (string) $options->get( $name ) );
		if ( '' !== $custom ) {
			return $custom;
		}
		$defaults = self::defaults();
		return isset( $defaults[ $name ] ) ? $defaults[ $name ] : $defaults[ self::BLOCKED ];
	}
}
