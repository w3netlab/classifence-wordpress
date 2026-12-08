<?php
/**
 * Profiles, team addresses and the profile of each form.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Api\Client;
use Classifence\Connection;
use Classifence\Options;
use Classifence\Reports\ProfileNotice;
use Classifence\Routing\Profiles;

defined( 'ABSPATH' ) || exit;

/**
 * Part of the AI and email tab: the profiles fetched from Classifence with an
 * address field per team (and for messages with no team, and urgent ones),
 * and a table of the site's forms, each with the profile it uses. Forms are
 * saved against profile IDs, so a profile renamed in the customer portal
 * keeps its forms; one that is gone is shown in red until another is chosen.
 */
class RoutingSettings {

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the section.
	 *
	 * @param Options $options The settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * Register with WordPress.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_classifence_fetch_profiles', array( $this, 'handle_fetch' ) );
		add_filter( 'classifence_settings_notices', array( $this, 'add_notices' ) );
	}

	/**
	 * The fetch button's notices.
	 *
	 * @param array<string, array{0: string, 1: string}> $messages The notices.
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function add_notices( $messages ) {
		$messages['profiles_fetched'] = array( 'success', __( 'Profiles fetched from Classifence.', 'classifence' ) );
		$messages['profiles_failed']  = array( 'error', __( 'Classifence could not list your profiles. The reason is shown under Profiles and team addresses.', 'classifence' ) );
		$messages['profiles_no_key']  = array( 'error', __( 'Add a Classifence API key first (Settings, Connection).', 'classifence' ) );
		return $messages;
	}

	/**
	 * Form handler: fetch the profiles now.
	 *
	 * @return void
	 */
	public function handle_fetch() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage Classifence.', 'classifence' ), 403 );
		}
		check_admin_referer( 'classifence_fetch_profiles' );
		$notice = 'profiles_no_key';
		if ( '' !== $this->options->api_key() ) {
			$notice = ( new ProfileNotice( $this->options ) )->refresh() ? 'profiles_fetched' : 'profiles_failed';
		}
		wp_safe_redirect( SettingsPage::url( 'cloud', array( 'classifence_notice' => $notice ) ) . '#cf-profiles' );
		exit;
	}

	/**
	 * The fetch button's URL.
	 *
	 * @return string
	 */
	public static function fetch_url() {
		return wp_nonce_url( add_query_arg( 'action', 'classifence_fetch_profiles', admin_url( 'admin-post.php' ) ), 'classifence_fetch_profiles' );
	}

	/**
	 * The rows, inside the AI and email tab's settings form.
	 *
	 * @return void
	 */
	public function render() {
		$stored   = Profiles::stored();
		$profiles = Profiles::all();
		$map      = $this->options->get( 'form_profile_map' );
		$map      = is_array( $map ) ? $map : array();

		echo '<tr id="cf-profiles"><th scope="row">' . esc_html__( 'Profiles and team addresses', 'classifence' ) . '</th><td>';
		$this->fetch_line( $stored );
		$this->missing_notice( $map );
		$addresses = $this->options->get( 'routing_addresses' );
		$addresses = is_array( $addresses ) ? $addresses : array();
		foreach ( $profiles as $id => $profile ) {
			$this->profile_card( (string) $id, $profile, isset( $addresses[ $id ] ) && is_array( $addresses[ $id ] ) ? $addresses[ $id ] : array() );
		}
		echo '<p class="description">' . esc_html__( 'Addresses are comma-separated. A team without addresses gets the form\'s own recipients. In a Custom profile, a team, No team or Urgent left empty uses the Default profile\'s of the same name, if set. Copies sent to the visitor are never changed.', 'classifence' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Profile for each form', 'classifence' ) . '</th><td>';
		$this->forms_table( $profiles, $map, ! empty( $stored['allowed'] ) || count( $profiles ) > 1 );
		echo '</td></tr>';
	}

	/**
	 * When the profiles were fetched, the fetch button, and the last error.
	 *
	 * @param array<string, mixed> $stored The stored answer.
	 * @return void
	 */
	private function fetch_line( array $stored ) {
		echo '<div class="cf-fetch">';
		if ( isset( $stored['fetched_at'] ) ) {
			/* translators: %s: time, such as 3 hours. */
			echo '<span>' . esc_html( sprintf( __( 'Profiles from your Classifence account, fetched %s ago.', 'classifence' ), human_time_diff( (int) $stored['fetched_at'] ) ) ) . '</span>';
		} else {
			echo '<span>' . esc_html__( 'Fetch your profiles to route messages by your own teams. Until then, the Default profile\'s teams are shown.', 'classifence' ) . '</span>';
		}
		if ( '' !== $this->options->api_key() ) {
			printf( ' <a class="button" href="%1$s">%2$s</a>', esc_url( self::fetch_url() ), esc_html__( 'Fetch profiles', 'classifence' ) );
		}
		echo '</div>';
		if ( isset( $stored['error_code'], $stored['tried_at'] ) && (int) $stored['tried_at'] >= (int) ( isset( $stored['fetched_at'] ) ? $stored['fetched_at'] : 0 ) ) {
			$text = 404 === (int) ( isset( $stored['http_status'] ) ? $stored['http_status'] : 0 )
				? __( 'Classifence does not list profiles yet (the API needs an update). Routing uses the Default profile\'s teams meanwhile.', 'classifence' )
				: SettingsPage::error_text( (string) $stored['error_code'], isset( $stored['error_message'] ) ? (string) $stored['error_message'] : '' );
			echo '<p class="classifence-hint">' . esc_html( $text ) . '</p>';
		}
	}

	/**
	 * The warning about mapped profiles that cannot be used.
	 *
	 * @param array<string, string> $map Form key => profile ID.
	 * @return void
	 */
	private function missing_notice( array $map ) {
		$missing = Profiles::missing( $map );
		if ( array() === $missing ) {
			return;
		}
		echo '<div class="cf-alert">';
		foreach ( $missing as $id => $forms ) {
			$labels = array_map( array( FormsCatalog::class, 'label' ), $forms );
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: a profile's name, 2: forms. */
					__( '%1$s is no longer in your account or plan. These forms use the Default profile until you choose another below: %2$s.', 'classifence' ),
					Profiles::label( (string) $id ),
					implode( ', ', $labels )
				)
			) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * One profile with an address field per team.
	 *
	 * @param string                                                                                                                      $id        The profile's ID.
	 * @param array{id: string, name: string, version: int, default: bool, key_profile: bool, usable: bool, teams: array<string, string>} $profile   The profile.
	 * @param array<string, string>                                                                                                       $addresses Team => addresses.
	 * @return void
	 */
	private function profile_card( $id, array $profile, array $addresses ) {
		$badges = array();
		if ( $profile['key_profile'] ) {
			$badges[] = array( '', __( 'Your key\'s profile', 'classifence' ) );
		}
		if ( ! $profile['usable'] ) {
			$badges[] = array( ' cf-badge-danger', __( 'Not in your plan', 'classifence' ) );
		}
		if ( $profile['version'] > 0 ) {
			/* translators: %d: a version number. */
			$badges[] = array( ' cf-badge-muted', sprintf( __( 'version %d', 'classifence' ), $profile['version'] ) );
		}
		echo '<div class="cf-profile">';
		echo '<div class="cf-profile-head"><strong>' . esc_html( Profiles::label( $id ) ) . '</strong>';
		foreach ( $badges as $badge ) {
			echo ' <span class="cf-badge' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span>';
		}
		echo '</div><table class="cf-teams" role="presentation">';
		$rows                      = $profile['teams'];
		$rows[ Profiles::NO_TEAM ] = __( 'Messages the AI could not place in a team.', 'classifence' );
		$rows[ Profiles::URGENT ]  = __( 'Also receives every urgent message, whatever its team.', 'classifence' );
		foreach ( $rows as $team => $description ) {
			$label = Profiles::NO_TEAM === $team ? __( 'No team', 'classifence' ) : ( Profiles::URGENT === $team ? __( 'Urgent', 'classifence' ) : ucwords( str_replace( '_', ' ', (string) $team ) ) );
			$field = 'cf-route-' . md5( $id . '|' . $team );
			printf(
				'<tr><td class="cf-team"><label for="%1$s">%2$s</label><span class="description">%3$s</span></td><td><input type="text" id="%1$s" class="regular-text" name="%4$s[routing_addresses][%5$s][%6$s]" value="%7$s" placeholder="%8$s"></td></tr>',
				esc_attr( $field ),
				esc_html( $label ),
				esc_html( (string) $description ),
				esc_attr( Options::OPTION ),
				esc_attr( $id ),
				esc_attr( (string) $team ),
				esc_attr( isset( $addresses[ $team ] ) ? (string) $addresses[ $team ] : '' ),
				esc_attr__( 'team@example.com', 'classifence' )
			);
		}
		echo '</table></div>';
	}


	/**
	 * The forms, each with a profile to choose; on a plan without Custom
	 * profiles, a preview of what they do instead.
	 *
	 * @param array<string, array<string, mixed>> $profiles The profiles.
	 * @param array<string, string>               $map      Form key => profile ID.
	 * @param bool                                $custom   Whether Custom profiles can be chosen.
	 * @return void
	 */
	private function forms_table( array $profiles, array $map, $custom ) {
		if ( ! $custom ) {
			$this->profiles_preview();
			return;
		}
		$key_profile = Profiles::key_profile();
		$fallback    = isset( $map['default'] ) && Profiles::usable( (string) $map['default'] ) ? (string) $map['default'] : $key_profile;
		echo '<div class="cf-form-list">';
		/* translators: %s: a profile's name. */
		$inherit = sprintf( __( 'Your key\'s profile (%s)', 'classifence' ), Profiles::label( $key_profile ) );
		$this->form_row( 'default', __( 'Every other form', 'classifence' ), '', $profiles, $map, $inherit, $key_profile );
		foreach ( FormsCatalog::all() as $key => $form ) {
			$this->form_row( (string) $key, (string) $form['label'], (string) $form['plugin'], $profiles, $map, __( 'As every other form', 'classifence' ), $fallback );
		}
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Comments and registration use the profile for disposable email and spam detection only; smart routing is for contact forms.', 'classifence' ) . '</p>';
	}

	/**
	 * What Custom profiles do, with the site's own forms as the example, and
	 * where to get them. Shown in place of the form list when the plan has
	 * none: routing still works, every form with the Default profile.
	 *
	 * @return void
	 */
	private function profiles_preview() {
		$examples = array( __( 'Sales', 'classifence' ), __( 'Support', 'classifence' ), __( 'Partners', 'classifence' ) );
		// Smart routing is for contact forms: leave out WordPress's and WooCommerce's own.
		$forms = array();
		foreach ( FormsCatalog::all() as $key => $form ) {
			if ( ! in_array( $form['plugin'], array( 'WordPress', 'WooCommerce' ), true ) ) {
				$forms[ $key ] = $form;
			}
		}
		$forms = array_slice( $forms, 0, 3, true );
		if ( array() === $forms ) {
			$forms = array(
				'a' => array(
					'label'  => __( 'Quote request', 'classifence' ),
					'plugin' => 'Contact Form 7',
				),
				'b' => array(
					'label'  => __( 'Help desk', 'classifence' ),
					'plugin' => 'WPForms',
				),
			);
		}
		echo '<div class="cf-preview">';
		echo '<div class="cf-preview-head"><strong>' . esc_html__( 'Route each form with its own profile', 'classifence' ) . '</strong> <span class="cf-badge cf-badge-muted">' . esc_html__( 'Paid plans', 'classifence' ) . '</span></div>';
		echo '<p>' . esc_html__( 'A Custom profile describes your business, your own teams and the questions that matter to you. Give each form its own, so quote requests reach sales and help requests reach support, each tagged the way your teams work.', 'classifence' ) . '</p>';
		echo '<ul class="cf-preview-rows" aria-label="' . esc_attr__( 'Example', 'classifence' ) . '">';
		$i = 0;
		foreach ( $forms as $form ) {
			printf(
				'<li><span class="cf-preview-form">%1$s <span class="cf-chip-plugin">%2$s</span></span><span class="cf-preview-arrow" aria-hidden="true">&rarr;</span><span class="cf-preview-profile">%3$s</span></li>',
				esc_html( (string) $form['label'] ),
				esc_html( (string) $form['plugin'] ),
				/* translators: %s: an example profile name, such as Sales. */
				esc_html( sprintf( __( '%s profile', 'classifence' ), $examples[ $i % count( $examples ) ] ) )
			);
			++$i;
		}
		echo '</ul>';
		echo '<p class="description">' . esc_html__( 'Until then every form uses the Default profile, with the teams above.', 'classifence' ) . '</p>';
		$actions = Upgrade::is_free( Connection::status() )
			? Upgrade::link( Upgrade::BILLING_URL, __( 'Upgrade to use Custom profiles', 'classifence' ), 'button button-primary' ) . ' ' . Upgrade::link( Upgrade::PRICING_URL, __( 'Compare plans', 'classifence' ), 'button' )
			: Upgrade::link( Upgrade::PRICING_URL, __( 'See plans', 'classifence' ), 'button' );
		echo '<p class="cf-preview-actions">' . $actions . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Upgrade::link().
		echo '</div>';
	}

	/**
	 * One form: its name and plugin, the profile to choose, and that
	 * profile's teams.
	 *
	 * @param string                              $key      The form's key.
	 * @param string                              $label    Its name.
	 * @param string                              $plugin   Its plugin.
	 * @param array<string, array<string, mixed>> $profiles The profiles.
	 * @param array<string, string>               $map      Form key => profile ID.
	 * @param string                              $inherit  The empty choice's text.
	 * @param string                              $fallback The profile the empty choice uses.
	 * @return void
	 */
	private function form_row( $key, $label, $plugin, array $profiles, array $map, $inherit, $fallback ) {
		$current = isset( $map[ $key ] ) ? (string) $map[ $key ] : '';
		$gone    = '' !== $current && ! Profiles::usable( $current ) && Profiles::fetched();
		$field   = 'cf-form-' . md5( $key );
		$classes = 'cf-form-row' . ( 'default' === $key ? ' is-default' : '' ) . ( $gone ? ' is-missing' : '' );
		printf(
			'<div class="%1$s"><div class="cf-form-name"><label for="%2$s">%3$s</label>%4$s</div><div class="cf-form-pick"><select id="%2$s" name="%5$s[form_profile_map][%6$s]">',
			esc_attr( $classes ),
			esc_attr( $field ),
			esc_html( $label ),
			'' !== $plugin
				? ' <span class="cf-chip-plugin">' . esc_html( $plugin ) . '</span>'
				: '<span class="description">' . esc_html__( 'Any form not listed here', 'classifence' ) . '</span>',
			esc_attr( Options::OPTION ),
			esc_attr( $key )
		);
		printf( '<option value="">%s</option>', esc_html( $inherit ) );
		foreach ( $profiles as $id => $profile ) {
			$text = Profiles::label( (string) $id ) . ( empty( $profile['usable'] ) ? ' ' . __( '(not in your plan)', 'classifence' ) : '' );
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $id ), selected( $current, (string) $id, false ), esc_html( $text ) );
		}
		if ( '' !== $current && null === Profiles::get( $current ) ) {
			/* translators: %s: a profile's name. */
			printf( '<option value="%1$s" selected>%2$s</option>', esc_attr( $current ), esc_html( sprintf( __( '%s (deleted: using Default)', 'classifence' ), Profiles::label( $current ) ) ) );
		}
		echo '</select>';
		// Only contact forms are routed, so WordPress's and WooCommerce's own forms show no teams.
		$routed = ! in_array( $plugin, array( 'WordPress', 'WooCommerce' ), true );
		$teams  = $routed ? self::team_names( '' !== $current && Profiles::usable( $current ) ? $current : ( $gone ? Profiles::DEFAULT_ID : $fallback ) ) : '';
		if ( '' !== $teams ) {
			/* translators: %s: team names, such as "Billing, Technical, Sales". */
			echo '<span class="cf-form-teams">' . esc_html( sprintf( __( 'Teams: %s', 'classifence' ), $teams ) ) . '</span>';
		}
		echo '</div></div>';
	}

	/**
	 * A profile's teams, as a list in words; empty when unknown.
	 *
	 * @param string $id The profile's ID.
	 * @return string
	 */
	private static function team_names( $id ) {
		$profile = Profiles::get( $id );
		if ( null === $profile || array() === $profile['teams'] ) {
			return '';
		}
		$names = array();
		foreach ( array_keys( $profile['teams'] ) as $team ) {
			$names[] = ucwords( str_replace( '_', ' ', (string) $team ) );
		}
		return implode( ', ', $names );
	}
}
