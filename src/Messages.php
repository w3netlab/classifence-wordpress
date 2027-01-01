<?php
/**
 * What a refused visitor reads.
 *
 * @package Classifence
 */

namespace Classifence;

defined( 'ABSPATH' ) || exit;

/**
 * Five messages, each replaceable on the Rules tab. Only the ones a visitor
 * can act on (a temporary email, their location, too many attempts, the
 * security check) say why; the rest never say which rule matched, so a
 * spammer learns nothing. The log says it for the site owner.
 */
class Messages {

	const BLOCKED    = 'msg_blocked';
	const COUNTRY    = 'msg_country';
	const RATE_LIMIT = 'msg_rate_limit';
	const TURNSTILE  = 'msg_turnstile';
	const DISPOSABLE = 'msg_disposable';

	const UNDELIVERABLE = 'msg_undeliverable';
	const RELAY         = 'msg_relay';

	/**
	 * The default text of each message.
	 *
	 * @return array<string, string>
	 */
	public static function defaults() {
		return array(
			self::BLOCKED       => __( 'Sorry, we could not accept this. If you think this is a mistake, please contact us another way.', 'classifence' ),
			self::DISPOSABLE    => __( 'Please use a permanent email address: temporary inboxes are not accepted.', 'classifence' ),
			self::UNDELIVERABLE => __( 'This email address cannot receive mail. Please check it for typos.', 'classifence' ),
			self::RELAY         => __( 'Please use your own email address: forwarding (relay) addresses are not accepted here.', 'classifence' ),
			self::COUNTRY       => __( 'Sorry, we do not accept this from your location.', 'classifence' ),
			self::RATE_LIMIT    => __( 'Too many attempts. Please wait a few minutes, then try again.', 'classifence' ),
			self::TURNSTILE     => __( 'Please complete the security check, then try again.', 'classifence' ),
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
