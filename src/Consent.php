<?php
/**
 * The site owner's consent to use the Classifence service.
 *
 * @package Classifence
 */

namespace Classifence;

defined( 'ABSPATH' ) || exit;

/**
 * Nothing is sent to the Classifence API, and the country database is not
 * downloaded, until an administrator ticks the box beside the key (setup step
 * 1 or Settings, Connection). Until then a saved key counts as no key
 * (Options::api_key()), so every part of the plugin that would contact the
 * API stays quiet. Removing the key, or withdrawing, ends the consent.
 *
 * Recorded: when, and which administrator (a user ID, kept on the site).
 */
class Consent {

	const OPTION = 'classifence_consent';

	/**
	 * The posted checkbox's name.
	 */
	const FIELD = 'classifence_consent';

	const PRIVACY_URL = 'https://classifence.com/privacy';

	/**
	 * Whether consent is recorded.
	 *
	 * @return bool
	 */
	public static function given() {
		$consent = get_option( self::OPTION, array() );
		return is_array( $consent ) && ! empty( $consent['at'] );
	}

	/**
	 * When it was given (a Unix time), or 0.
	 *
	 * @return int
	 */
	public static function given_at() {
		$consent = get_option( self::OPTION, array() );
		return is_array( $consent ) && isset( $consent['at'] ) ? (int) $consent['at'] : 0;
	}

	/**
	 * Record consent.
	 *
	 * @param int $user_id The administrator who gave it.
	 * @param int $time    A Unix time.
	 * @return void
	 */
	public static function record( $user_id, $time ) {
		update_option(
			self::OPTION,
			array(
				'at'   => (int) $time,
				'user' => (int) $user_id,
			),
			false
		);
	}

	/**
	 * End consent: nothing more is sent until it is given again.
	 *
	 * @return void
	 */
	public static function withdraw() {
		delete_option( self::OPTION );
	}

	/**
	 * Whether a posted form ticked the box.
	 *
	 * @param array<string, mixed> $post The posted values.
	 * @return bool
	 */
	public static function posted( array $post ) {
		return isset( $post[ self::FIELD ] ) && '1' === (string) $post[ self::FIELD ];
	}

	/**
	 * The checkbox and what it agrees to, with the privacy policy's link.
	 *
	 * @param string $id The checkbox's HTML id.
	 * @return string HTML, escaped.
	 */
	public static function checkbox( $id ) {
		return sprintf(
			'<label class="cf-consent" for="%1$s"><input type="checkbox" id="%1$s" name="%2$s" value="1"> <span>%3$s %4$s</span></label>',
			esc_attr( $id ),
			esc_attr( self::FIELD ),
			esc_html__( 'I agree that this site sends the Classifence API what the checks I switch on need (email addresses, messages and visitors\' IP addresses from protected forms; nothing from login or lost password forms), and downloads the IP2Location LITE country database to this site, checking for a new one each month.', 'classifence' ),
			sprintf(
				/* translators: %s: "privacy policy", linked to Classifence's privacy policy. */
				esc_html__( 'Read the %s.', 'classifence' ),
				'<a href="' . esc_url( self::PRIVACY_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'privacy policy', 'classifence' ) . '</a>'
			)
		);
	}

	/**
	 * When consent was given, in words.
	 *
	 * @return string
	 */
	public static function given_text() {
		return sprintf(
			/* translators: %s: a date. */
			__( 'You agreed on %s to send Classifence what its checks need.', 'classifence' ),
			(string) wp_date( (string) get_option( 'date_format', 'j F Y' ), self::given_at() )
		);
	}

	/**
	 * The message when the box was not ticked.
	 *
	 * @return string
	 */
	public static function needed_text() {
		return __( 'Tick the box to agree before saving the key.', 'classifence' );
	}
}
