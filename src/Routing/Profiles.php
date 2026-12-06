<?php
/**
 * The key's profiles, as Classifence last listed them.
 *
 * @package Classifence
 */

namespace Classifence\Routing;

use Classifence\Api\Client;
use Classifence\Api\Response;
use Classifence\Options;

defined( 'ABSPATH' ) || exit;

/**
 * The profiles the site's key can use (GET /v1/profiles): the Default
 * profile and the account's Custom profiles, each with its stable ID, name,
 * teams and whether the plan covers it. Kept in an option of its own (not
 * autoloaded) and refreshed from the AI and email tab, when a key is saved,
 * daily, and soon after the API refuses a profile a form uses.
 *
 * Forms are mapped to profiles by ID, so a profile renamed in the customer
 * portal keeps its forms; one deleted or left out of the plan is "missing":
 * its forms use the Default profile until the owner chooses another.
 */
class Profiles {

	const OPTION          = 'classifence_profiles';
	const NOTIFIED_OPTION = 'classifence_profiles_notified';
	const REFRESH_ACTION  = 'classifence_refresh_profiles';
	const SOON_TRANSIENT  = 'classifence_profiles_soon';

	/**
	 * The Default profile's ID and name.
	 */
	const DEFAULT_ID = 'default';

	/**
	 * Seconds between two refreshes the API's refusals ask for.
	 */
	const SOON_EVERY = 600;

	/**
	 * Ask Classifence and keep the answer. A failure keeps the last good list
	 * and remembers why, for the AI and email tab.
	 *
	 * @param Client $client A client with the site's key.
	 * @return bool Whether the list was refreshed.
	 */
	public static function fetch( Client $client ) {
		$response = $client->profiles();
		$stored   = self::stored();
		if ( ! $response->ok() ) {
			$stored['error_code']    = $response->error_code();
			$stored['error_message'] = $response->error_message();
			$stored['http_status']   = $response->status();
			$stored['tried_at']      = time();
			update_option( self::OPTION, $stored, false );
			return false;
		}
		$fresh = self::summarize( $response );
		// Names of profiles seen before, so a deleted one can still be named.
		$known = isset( $stored['known'] ) && is_array( $stored['known'] ) ? $stored['known'] : array();
		foreach ( array( $stored, $fresh ) as $list ) {
			foreach ( isset( $list['profiles'] ) && is_array( $list['profiles'] ) ? $list['profiles'] : array() as $id => $profile ) {
				$known[ (string) $id ] = (string) $profile['name'];
			}
		}
		$fresh['known'] = array_slice( $known, -100, null, true );
		update_option( self::OPTION, $fresh, false );
		return true;
	}

	/**
	 * What to keep of a GET /v1/profiles answer.
	 *
	 * @param Response $response The answer.
	 * @return array<string, mixed>
	 */
	public static function summarize( Response $response ) {
		$data     = $response->data();
		$custom   = isset( $data['custom_profiles'] ) && is_array( $data['custom_profiles'] ) ? $data['custom_profiles'] : array();
		$profiles = array();
		foreach ( isset( $data['profiles'] ) && is_array( $data['profiles'] ) ? $data['profiles'] : array() as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['id'], $item['name'] ) || ! self::is_id( (string) $item['id'] ) ) {
				continue;
			}
			$teams = array();
			foreach ( isset( $item['teams'] ) && is_array( $item['teams'] ) ? $item['teams'] : array() as $team ) {
				if ( is_array( $team ) && isset( $team['name'] ) && self::is_team( (string) $team['name'] ) ) {
					$teams[ (string) $team['name'] ] = isset( $team['description'] ) ? mb_substr( (string) $team['description'], 0, 300 ) : '';
				}
			}
			$id              = (string) $item['id'];
			$profiles[ $id ] = array(
				'id'          => $id,
				'name'        => mb_substr( (string) $item['name'], 0, 64 ),
				'version'     => isset( $item['version'] ) ? (int) $item['version'] : 0,
				'default'     => ! empty( $item['default'] ),
				'key_profile' => ! empty( $item['key_profile'] ),
				'usable'      => ! empty( $item['usable'] ),
				'teams'       => $teams,
			);
		}//end foreach
		return array(
			'fetched_at' => time(),
			'allowed'    => ! empty( $custom['allowed'] ),
			'limit'      => isset( $custom['limit'] ) ? (int) $custom['limit'] : 0,
			'profiles'   => $profiles,
		);
	}

	/**
	 * The stored answer, or an empty array before the first fetch.
	 *
	 * @return array<string, mixed>
	 */
	public static function stored() {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Forget the list (the key was removed or replaced).
	 *
	 * @return void
	 */
	public static function forget() {
		delete_option( self::OPTION );
		delete_option( self::NOTIFIED_OPTION );
	}

	/**
	 * Whether a list was fetched.
	 *
	 * @return bool
	 */
	public static function fetched() {
		return isset( self::stored()['fetched_at'] );
	}

	/**
	 * The profiles by ID, Default first; only the Default profile (with
	 * its built-in teams) before the first fetch.
	 *
	 * @return array<string, array{id: string, name: string, version: int, default: bool, key_profile: bool, usable: bool, teams: array<string, string>}>
	 */
	public static function all() {
		$stored = self::stored();
		if ( isset( $stored['profiles'] ) && is_array( $stored['profiles'] ) && isset( $stored['profiles'][ self::DEFAULT_ID ] ) ) {
			return $stored['profiles'];
		}
		return array(
			self::DEFAULT_ID => array(
				'id'          => self::DEFAULT_ID,
				'name'        => self::DEFAULT_ID,
				'version'     => 0,
				'default'     => true,
				'key_profile' => true,
				'usable'      => true,
				'teams'       => array(
					'billing'   => __( 'Payments, charges, invoices, refunds or payouts.', 'classifence' ),
					'technical' => __( 'Bugs, errors, outages, integrations, webhooks or API problems.', 'classifence' ),
					'sales'     => __( 'Pricing, quotes, discounts, plan upgrades, new accounts or reselling.', 'classifence' ),
					'account'   => __( 'Signing in, passwords, locked accounts, profiles, team members or permissions.', 'classifence' ),
				),
			),
		);
	}

	/**
	 * One profile, or null when it is not (or no longer) in the list.
	 *
	 * @param string $id The profile's ID.
	 * @return array{id: string, name: string, version: int, default: bool, key_profile: bool, usable: bool, teams: array<string, string>}|null
	 */
	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ (string) $id ] ) ? $all[ (string) $id ] : null;
	}

	/**
	 * The ID of the profile the key itself uses (Default unless the key has one).
	 *
	 * @return string
	 */
	public static function key_profile() {
		foreach ( self::all() as $id => $profile ) {
			if ( $profile['key_profile'] ) {
				return (string) $id;
			}
		}
		return self::DEFAULT_ID;
	}

	/**
	 * Whether a mapped profile can be used: in the list and covered by the plan.
	 *
	 * @param string $id The profile's ID.
	 * @return bool
	 */
	public static function usable( $id ) {
		$profile = self::get( $id );
		return null !== $profile && $profile['usable'];
	}

	/**
	 * A profile's name as people see it.
	 *
	 * @param string $id The profile's ID.
	 * @return string
	 */
	public static function label( $id ) {
		$profile = self::get( $id );
		if ( null !== $profile ) {
			return $profile['default'] ? __( 'Default', 'classifence' ) : $profile['name'];
		}
		$known = self::stored();
		$known = isset( $known['known'] ) && is_array( $known['known'] ) ? $known['known'] : array();
		return isset( $known[ $id ] ) ? (string) $known[ $id ] : __( 'a deleted profile', 'classifence' );
	}

	/**
	 * The profiles forms are mapped to that cannot be used now, with the
	 * forms that use them: ID => form keys. Only meaningful after a fetch.
	 *
	 * @param array<string, string> $map Form key => profile ID (the form_profile_map setting).
	 * @return array<string, string[]>
	 */
	public static function missing( array $map ) {
		if ( ! self::fetched() ) {
			return array();
		}
		$out = array();
		foreach ( $map as $form => $id ) {
			if ( '' !== $id && ! self::usable( $id ) ) {
				$out[ $id ][] = (string) $form;
			}
		}
		return $out;
	}

	/**
	 * Refresh soon, at most every 10 minutes, after the API refused a
	 * profile (deleted, renamed, or no longer in the plan). The refresh runs
	 * from WordPress's scheduler, never in the visitor's request.
	 *
	 * @return bool Whether a refresh was scheduled.
	 */
	public static function refresh_soon() {
		if ( false !== get_transient( self::SOON_TRANSIENT ) ) {
			return false;
		}
		set_transient( self::SOON_TRANSIENT, 1, self::SOON_EVERY );
		if ( ! wp_next_scheduled( self::REFRESH_ACTION ) ) {
			wp_schedule_single_event( time(), self::REFRESH_ACTION );
		}
		return true;
	}

	/**
	 * Whether a text can be a profile ID (a UUID, or "default").
	 *
	 * @param string $id The text.
	 * @return bool
	 */
	public static function is_id( $id ) {
		return (bool) preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/', (string) $id );
	}

	/**
	 * Whether a text can be a team's name (snake_case, as profiles name them).
	 *
	 * @param string $team The text.
	 * @return bool
	 */
	public static function is_team( $team ) {
		return (bool) preg_match( '/^[a-z][a-z0-9_]{0,39}$/', (string) $team );
	}

	/**
	 * Settings key for the addresses that get messages with no team.
	 */
	const NO_TEAM = '_none';

	/**
	 * Settings key for the addresses that also get urgent messages.
	 */
	const URGENT = '_urgent';

	/**
	 * Check the routing_addresses setting: profile ID => team (or _none,
	 * _urgent) => addresses, comma-separated.
	 *
	 * @param mixed $value The posted value.
	 * @return array<string, array<string, string>>
	 */
	public static function clean_addresses( $value ) {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $id => $teams ) {
			if ( ! is_string( $id ) || ! self::is_id( $id ) || ! is_array( $teams ) ) {
				continue;
			}
			foreach ( $teams as $team => $addresses ) {
				if ( ! is_string( $team ) || ! ( self::is_team( $team ) || in_array( $team, array( self::NO_TEAM, self::URGENT ), true ) ) || ! is_string( $addresses ) ) {
					continue;
				}
				$list = array();
				foreach ( explode( ',', $addresses ) as $address ) {
					$address = sanitize_email( trim( $address ) );
					if ( is_email( $address ) ) {
						$list[ strtolower( $address ) ] = $address;
					}
				}
				if ( array() !== $list ) {
					$out[ $id ][ $team ] = implode( ', ', array_slice( array_values( $list ), 0, 10 ) );
				}
			}
			if ( count( $out ) >= 50 ) {
				break;
			}
		}//end foreach
		return $out;
	}

	/**
	 * Check the form_profile_map setting: form key (default, area:comment,
	 * area:register, cf7:12, elementor:6982f29, …) => profile ID, or empty
	 * for "as every other form" (for default: the key's own profile).
	 *
	 * @param mixed $value The posted value.
	 * @return array<string, string>
	 */
	public static function clean_map( $value ) {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $form => $id ) {
			if ( ! is_string( $form ) || ! is_string( $id ) || ( 'default' !== $form && ! preg_match( '/^[a-z0-9_]{2,20}:[A-Za-z0-9_-]{1,64}$/', $form ) ) ) {
				continue;
			}
			if ( '' !== $id && self::is_id( $id ) ) {
				$out[ $form ] = $id;
			}
			if ( count( $out ) >= 500 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Turn the old "team = address" routing lines into the Default profile's
	 * addresses (settings saved before profiles were fetched).
	 *
	 * @param string $lines The old routing_rules setting.
	 * @return array<string, array<string, string>>
	 */
	public static function from_routing_lines( $lines ) {
		$teams = array();
		foreach ( Options::lines( (string) $lines ) as $line ) {
			$parts = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( 2 === count( $parts ) && self::is_team( strtolower( $parts[0] ) ) ) {
				$teams[ strtolower( $parts[0] ) ] = $parts[1];
			}
		}
		return array() === $teams ? array() : self::clean_addresses( array( self::DEFAULT_ID => $teams ) );
	}
}
