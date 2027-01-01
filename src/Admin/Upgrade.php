<?php
/**
 * Where and when Classifence mentions its paid plans.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's few, quiet mentions of paid plans, in one place so the rules
 * stay together. WordPress.org's guideline 11 allows upgrade prompts that are
 * limited in scope; here they are:
 *
 * - only on Classifence's own screens, never as admin notices elsewhere, in
 *   WordPress's Dashboard box, the emails or Site Health;
 * - for the free plan, an Upgrade link beside the plan in the header and a
 *   small "Need more?" panel on the Connection tab; with no key, a link to a
 *   free key; on a paid plan, nothing;
 * - for any plan, an Upgrade button on the Dashboard's plan card only once a
 *   product has used 80% of its month, and short links where a paid feature
 *   (Custom profiles, relay detection, city counts after the IP lookups run
 *   out) is named.
 *
 * Nothing in the plugin is locked: a plan only changes what the Classifence
 * service does for the key. No prices or amounts are written here, so an old
 * copy of the plugin never shows stale ones; the pricing page has them.
 */
class Upgrade {

	/**
	 * The plans and their prices.
	 */
	const PRICING_URL = 'https://classifence.com/pricing';

	/**
	 * What Custom profiles are.
	 */
	const PROFILES_URL = 'https://classifence.com/messages#custom-profiles';

	/**
	 * Where a signed-in customer changes their plan.
	 */
	const BILLING_URL = 'https://app.classifence.com/billing';

	/**
	 * The share of a month's quota after which the plan card offers more.
	 */
	const NEAR_LIMIT = 0.8;

	/**
	 * The plan the header shows: the Messages tier, else the Email tier;
	 * empty when unknown.
	 *
	 * @param array<string, mixed> $status The last connection test (Connection::status()).
	 * @return string
	 */
	public static function tier( array $status ) {
		if ( empty( $status['ok'] ) || ! isset( $status['products'] ) || ! is_array( $status['products'] ) ) {
			return '';
		}
		foreach ( array( 'messages', 'email' ) as $product ) {
			if ( isset( $status['products'][ $product ]['tier'] ) && '' !== (string) $status['products'][ $product ]['tier'] ) {
				return (string) $status['products'][ $product ]['tier'];
			}
		}
		return '';
	}

	/**
	 * Whether the key works and is on the free plan.
	 *
	 * @param array<string, mixed> $status The last connection test.
	 * @return bool
	 */
	public static function is_free( array $status ) {
		return 'free' === self::tier( $status );
	}

	/**
	 * Whether a product has used most of its month (or all of it).
	 *
	 * @param array<string, array{used: int, quota: int|null}> $usage Product => use (Summary::usage()).
	 * @return bool
	 */
	public static function near_limit( array $usage ) {
		foreach ( $usage as $item ) {
			if ( null !== $item['quota'] && $item['quota'] > 0 && $item['used'] >= self::NEAR_LIMIT * $item['quota'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A link that opens in a new tab, with its text for screen readers.
	 *
	 * @param string $url   The address.
	 * @param string $label The link's text.
	 * @param string $classes Its classes.
	 * @return string
	 */
	public static function link( $url, $label, $classes = '' ) {
		return sprintf(
			'<a class="%1$s" href="%2$s" target="_blank" rel="noopener noreferrer">%3$s<span class="screen-reader-text"> %4$s</span></a>',
			esc_attr( $classes ),
			esc_url( $url ),
			esc_html( $label ),
			esc_html__( '(opens in a new tab)', 'classifence' )
		);
	}

	/**
	 * The header's link beside the plan: Upgrade on the free plan, a free key
	 * when there is none, nothing otherwise.
	 *
	 * @param array<string, mixed> $status  The last connection test.
	 * @param bool                 $has_key Whether the site has a key.
	 * @return string
	 */
	public static function header_link( array $status, $has_key ) {
		if ( ! $has_key ) {
			return self::link( SettingsPage::SIGNUP_URL, __( 'Get a free key', 'classifence' ), 'cf-upgrade cf-upgrade-quiet' );
		}
		if ( self::is_free( $status ) ) {
			return self::link( self::BILLING_URL, __( 'Upgrade', 'classifence' ), 'cf-upgrade' );
		}
		return '';
	}

	/**
	 * The note under the relay setting: relay detection comes with a paid Email
	 * plan. Empty once the connection test has seen that the plan has it, and on
	 * a paid plan last tested before 1.0.5, which did not ask about relays.
	 *
	 * @param array<string, mixed> $status The last connection test.
	 * @return string
	 */
	public static function relay_note( array $status ) {
		$email = ! empty( $status['ok'] ) && isset( $status['products']['email'] ) && is_array( $status['products']['email'] ) ? $status['products']['email'] : array();
		$paid  = isset( $email['tier'] ) && ! in_array( $email['tier'], array( '', 'free' ), true );
		if ( isset( $email['relays'] ) ? $email['relays'] : $paid ) {
			return '';
		}
		return '<p class="description">' . esc_html__( 'Recognising relay addresses comes with Email Pro or Business, or a Bundle. On the free plan this setting changes nothing.', 'classifence' ) . ' ' . self::link( self::PRICING_URL, __( 'Compare plans', 'classifence' ) ) . '</p>';
	}

	/**
	 * The Connection tab's panel for the free plan: what a paid plan adds,
	 * after what the free one already does.
	 *
	 * @return string
	 */
	public static function panel() {
		$items = array(
			__( 'More checks every month: AI spam analyses, disposable email checks and IP lookups.', 'classifence' ),
			__( 'Longer messages, analysed in full.', 'classifence' ),
			__( 'Custom profiles: your business context and your own teams and questions, so smart routing fits how you work.', 'classifence' ),
			__( 'Email relay detection, so you can refuse addresses such as Firefox Relay if you need to.', 'classifence' ),
			__( 'Higher rate limits for busy forms.', 'classifence' ),
		);
		$html  = '<div class="classifence-card cf-upgrade-panel"><div class="cf-upgrade-copy">';
		$html .= '<h2>' . esc_html__( 'Need more?', 'classifence' ) . '</h2>';
		$html .= '<p>' . esc_html__( 'The free plan covers most small sites, and everything that runs on your site stays free. When your forms get busier, a paid plan adds:', 'classifence' ) . '</p>';
		$html .= '<ul class="cf-upgrade-list">';
		foreach ( $items as $item ) {
			$html .= '<li>' . esc_html( $item ) . '</li>';
		}
		$html .= '</ul></div>';
		$html .= '<p class="cf-upgrade-actions">' . self::link( self::BILLING_URL, __( 'Upgrade', 'classifence' ), 'button button-primary' ) . ' ' . self::link( self::PRICING_URL, __( 'Compare plans', 'classifence' ), 'button' ) . '</p>';
		$html .= '</div>';
		return $html;
	}
}
