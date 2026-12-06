<?php
/**
 * The email when a profile forms use is gone.
 *
 * @package Classifence
 */

namespace Classifence\Reports;

use Classifence\Admin\FormsCatalog;
use Classifence\Admin\SettingsPage;
use Classifence\Api\Client;
use Classifence\Options;
use Classifence\Routing\Profiles;

defined( 'ABSPATH' ) || exit;

/**
 * After each refresh of the profiles: when a profile that forms are mapped to
 * is no longer in the account (deleted or renamed in the customer portal) or
 * no longer in the plan, one email to the report address says which forms
 * now use the Default profile, and links to the AI and email tab. Once per
 * profile while it stays missing; again if it goes missing later.
 */
class ProfileNotice {

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the notice.
	 *
	 * @param Options $options The settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * Register with WordPress: the refresh a refused profile schedules.
	 *
	 * @return void
	 */
	public function register() {
		add_action( Profiles::REFRESH_ACTION, array( $this, 'on_refresh' ) );
	}

	/**
	 * The scheduler's call.
	 *
	 * @return void
	 */
	public function on_refresh() {
		$this->refresh();
	}

	/**
	 * Refresh the profiles with the site's key, then email about any newly
	 * missing one (the daily job, the scheduled refresh, a saved key).
	 *
	 * @return bool Whether the list was refreshed.
	 */
	public function refresh() {
		if ( '' === $this->options->api_key() ) {
			return false;
		}
		$fetched = Profiles::fetch( new Client( $this->options->api_key() ) );
		if ( $fetched ) {
			$this->maybe_send();
		}
		return $fetched;
	}

	/**
	 * The mapped profiles that cannot be used now.
	 *
	 * @return array<string, string[]> Profile ID => form keys.
	 */
	public function missing() {
		$map = $this->options->get( 'form_profile_map' );
		return Profiles::missing( is_array( $map ) ? $map : array() );
	}

	/**
	 * Send the email for profiles that went missing since the last one.
	 *
	 * @return bool Whether an email was sent.
	 */
	public function maybe_send() {
		$missing  = $this->missing();
		$notified = get_option( Profiles::NOTIFIED_OPTION, array() );
		$notified = is_array( $notified ) ? $notified : array();
		$new      = array_diff_key( $missing, array_flip( $notified ) );
		update_option( Profiles::NOTIFIED_OPTION, array_keys( $missing ), false );
		if ( array() === $new ) {
			return false;
		}
		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = sprintf(
			/* translators: %s: site name. */
			__( '[%s] Classifence: a profile your forms use is no longer available', 'classifence' ),
			$site
		);
		return wp_mail( ( new WeeklyReport( $this->options ) )->recipient(), $subject, $this->html( $new ), array( 'Content-Type: text/html; charset=UTF-8' ) );
	}

	/**
	 * The email's HTML.
	 *
	 * @param array<string, string[]> $missing Profile ID => form keys.
	 * @return string
	 */
	public function html( array $missing ) {
		$body = '<p style="margin:0 0 16px">' . esc_html__( 'These forms were set to use a profile that is no longer in your Classifence account, or no longer in your plan. They now use the Default profile, so their disposable email and spam checks keep working, but messages are sorted into the Default profile\'s teams.', 'classifence' ) . '</p>';
		foreach ( $missing as $id => $forms ) {
			$profile = Profiles::get( (string) $id );
			$why     = null === $profile ? __( 'deleted or renamed in your account', 'classifence' ) : __( 'not included in your plan now', 'classifence' );
			/* translators: 1: a profile's name, 2: why it cannot be used. */
			$body .= Email::heading( sprintf( __( '%1$s: %2$s', 'classifence' ), Profiles::label( (string) $id ), $why ) ) . '<ul style="margin:0 0 16px;padding-left:20px">';
			foreach ( $forms as $form ) {
				$body .= '<li>' . esc_html( FormsCatalog::label( (string) $form ) ) . '</li>';
			}
			$body .= '</ul>';
		}
		$body .= Email::button( SettingsPage::url( 'cloud' ), __( 'Choose another profile', 'classifence' ) );
		return Email::layout(
			__( 'A profile your forms use is no longer available', 'classifence' ),
			__( 'Your forms are still protected.', 'classifence' ),
			$body,
			__( 'Classifence sends this once for each profile that goes missing, to the address set in Settings, General.', 'classifence' )
		);
	}
}
