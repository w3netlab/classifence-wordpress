<?php
/**
 * The plugin's settings and the API key.
 *
 * @package Classifence
 */

namespace Classifence;

use Classifence\Country\Countries;
use Classifence\Net\IpRange;

defined( 'ABSPATH' ) || exit;

/**
 * Settings live in one option (classifence_settings), checked field by field on
 * save. The API key has its own option, never autoloaded, and a
 * CLASSIFENCE_API_KEY constant in wp-config.php takes its place.
 */
class Options {

	const OPTION                  = 'classifence_settings';
	const KEY_OPTION              = 'classifence_api_key';
	const TURNSTILE_SECRET_OPTION = 'classifence_turnstile_secret';

	const PROXY_MODES = array( 'direct', 'cloudflare', 'custom' );

	const MIN_RETENTION_DAYS = 1;
	const MAX_RETENTION_DAYS = 365;

	/**
	 * Which settings each tab of the settings page saves, so a tab's form only
	 * changes its own fields (an unticked box on another tab stays as it was).
	 */
	const TAB_FIELDS = array(
		'general'    => array( 'monitor_mode', 'proxy_mode', 'proxy_header', 'trusted_proxies', 'log_retention_days', 'stats_retention_months', 'delete_data_on_uninstall', 'weekly_report', 'report_email', 'attack_alert', 'attack_alert_threshold' ),
		'protection' => array( 'bypass_users', 'rate_limit_enabled', 'rate_limit_max', 'rate_limit_window', 'rate_limit_block_minutes', 'login_lockout_enabled', 'login_max_failures', 'login_window_minutes', 'login_lockout_minutes', 'traps_enabled', 'trap_min_seconds' ),
		'countries'  => array( 'country_mode', 'countries', 'country_areas' ),
		'rules'      => array( 'blocked_ips', 'blocked_domains', 'blocked_emails', 'blocked_keywords', 'max_links', 'block_plus_alias', 'block_suspicious_gmail', 'allowed_ips', 'allowed_emails', 'msg_blocked', 'msg_disposable', 'msg_undeliverable', 'msg_country', 'msg_rate_limit', 'msg_turnstile' ),
		'cloud'      => array( 'cloud_disposable', 'cloud_disposable_areas', 'cloud_check_dns', 'cloud_spam', 'cloud_spam_areas', 'profile_default', 'form_profiles', 'routing_enabled', 'routing_mode', 'routing_rules', 'subject_tags' ),
		'turnstile'  => array( 'turnstile_site_key', 'turnstile_areas', 'turnstile_theme', 'turnstile_size' ),
		'forms'      => array( 'protect_comments', 'protect_login', 'protect_register', 'protect_lost_password', 'protect_woocommerce', 'protect_cf7', 'protect_wpforms', 'protect_elementor', 'protect_fluentforms', 'protect_forminator', 'comment_caught', 'comment_remove_url' ),
	);

	/**
	 * How each setting is checked: bool, int (min, max), enum, networks,
	 * domains, emails, lines, countries, areas, message, site_key, header.
	 */
	const FIELD_TYPES = array(
		'monitor_mode'             => array( 'bool' ),
		'proxy_mode'               => array( 'enum', array( 'direct', 'cloudflare', 'custom' ) ),
		'proxy_header'             => array( 'header' ),
		'trusted_proxies'          => array( 'networks' ),
		'log_retention_days'       => array( 'int', 1, 365 ),
		'stats_retention_months'   => array( 'int', 1, 36 ),
		'delete_data_on_uninstall' => array( 'bool' ),
		'weekly_report'            => array( 'bool' ),
		'report_email'             => array( 'email' ),
		'attack_alert'             => array( 'bool' ),
		'attack_alert_threshold'   => array( 'int', 10, 10000 ),
		'bypass_users'             => array( 'enum', array( 'none', 'editors', 'users' ) ),
		'rate_limit_enabled'       => array( 'bool' ),
		'rate_limit_max'           => array( 'int', 1, 100 ),
		'rate_limit_window'        => array( 'int', 10, 3600 ),
		'rate_limit_block_minutes' => array( 'int', 1, 1440 ),
		'login_lockout_enabled'    => array( 'bool' ),
		'login_max_failures'       => array( 'int', 2, 50 ),
		'login_window_minutes'     => array( 'int', 1, 1440 ),
		'login_lockout_minutes'    => array( 'int', 1, 1440 ),
		'traps_enabled'            => array( 'bool' ),
		'trap_min_seconds'         => array( 'int', 0, 60 ),
		'country_mode'             => array( 'enum', array( 'off', 'allow', 'block' ) ),
		'countries'                => array( 'countries' ),
		'country_areas'            => array( 'areas' ),
		'blocked_ips'              => array( 'networks' ),
		'blocked_domains'          => array( 'domains' ),
		'blocked_emails'           => array( 'emails' ),
		'blocked_keywords'         => array( 'lines' ),
		'max_links'                => array( 'int', 0, 100 ),
		'block_plus_alias'         => array( 'bool' ),
		'block_suspicious_gmail'   => array( 'bool' ),
		'allowed_ips'              => array( 'networks' ),
		'allowed_emails'           => array( 'emails' ),
		'msg_blocked'              => array( 'message' ),
		'msg_disposable'           => array( 'message' ),
		'msg_undeliverable'        => array( 'message' ),
		'msg_country'              => array( 'message' ),
		'msg_rate_limit'           => array( 'message' ),
		'msg_turnstile'            => array( 'message' ),
		'turnstile_site_key'       => array( 'site_key' ),
		'turnstile_areas'          => array( 'areas' ),
		'turnstile_theme'          => array( 'enum', array( 'auto', 'light', 'dark' ) ),
		'turnstile_size'           => array( 'enum', array( 'flexible', 'normal', 'compact' ) ),
		'protect_comments'         => array( 'bool' ),
		'protect_login'            => array( 'bool' ),
		'protect_register'         => array( 'bool' ),
		'protect_lost_password'    => array( 'bool' ),
		'protect_woocommerce'      => array( 'bool' ),
		'protect_cf7'              => array( 'bool' ),
		'protect_wpforms'          => array( 'bool' ),
		'protect_elementor'        => array( 'bool' ),
		'protect_fluentforms'      => array( 'bool' ),
		'protect_forminator'       => array( 'bool' ),
		'comment_caught'           => array( 'enum', array( 'spam', 'refuse' ) ),
		'cloud_disposable'         => array( 'bool' ),
		'cloud_disposable_areas'   => array( 'cloud_areas' ),
		'cloud_check_dns'          => array( 'bool' ),
		'cloud_spam'               => array( 'bool' ),
		'cloud_spam_areas'         => array( 'cloud_areas' ),
		'profile_default'          => array( 'profile' ),
		'form_profiles'            => array( 'form_profiles' ),
		'routing_enabled'          => array( 'bool' ),
		'routing_mode'             => array( 'enum', array( 'add', 'replace' ) ),
		'routing_rules'            => array( 'routes' ),
		'subject_tags'             => array( 'bool' ),
		'comment_remove_url'       => array( 'bool' ),
	);

	/**
	 * Lines kept at most in a list setting.
	 */
	const MAX_LIST_LINES = 1000;

	/**
	 * The settings as stored, filled in with defaults.
	 *
	 * @var array<string, mixed>|null
	 */
	private $cache = null;

	/**
	 * Every setting and its default.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults() {
		return array(
			'monitor_mode'             => false,
			'proxy_mode'               => 'direct',
			'proxy_header'             => 'X-Forwarded-For',
			'trusted_proxies'          => '',
			'log_retention_days'       => 30,
			'stats_retention_months'   => 13,
			'delete_data_on_uninstall' => false,
			'weekly_report'            => false,
			'report_email'             => '',
			'attack_alert'             => false,
			'attack_alert_threshold'   => 50,
			'bypass_users'             => 'editors',
			'rate_limit_enabled'       => true,
			'rate_limit_max'           => 5,
			'rate_limit_window'        => 60,
			'rate_limit_block_minutes' => 10,
			'login_lockout_enabled'    => true,
			'login_max_failures'       => 5,
			'login_window_minutes'     => 15,
			'login_lockout_minutes'    => 30,
			'traps_enabled'            => true,
			'trap_min_seconds'         => 5,
			'country_mode'             => 'off',
			'countries'                => array(),
			'country_areas'            => array( Areas::REGISTER, Areas::COMMENT, Areas::FORM ),
			'blocked_ips'              => '',
			'blocked_domains'          => '',
			'blocked_emails'           => '',
			'blocked_keywords'         => '',
			'max_links'                => 0,
			'block_plus_alias'         => false,
			'block_suspicious_gmail'   => false,
			'allowed_ips'              => '',
			'allowed_emails'           => '',
			'msg_blocked'              => '',
			'msg_disposable'           => '',
			'msg_undeliverable'        => '',
			'msg_country'              => '',
			'msg_rate_limit'           => '',
			'msg_turnstile'            => '',
			'turnstile_site_key'       => '',
			'turnstile_areas'          => array( Areas::REGISTER, Areas::LOST_PASSWORD, Areas::COMMENT, Areas::FORM ),
			'turnstile_theme'          => 'auto',
			'turnstile_size'           => 'flexible',
			'protect_comments'         => true,
			'protect_login'            => true,
			'protect_register'         => true,
			'protect_lost_password'    => true,
			'protect_woocommerce'      => true,
			'protect_cf7'              => true,
			'protect_wpforms'          => true,
			'protect_elementor'        => true,
			'protect_fluentforms'      => true,
			'protect_forminator'       => true,
			'comment_caught'           => 'spam',
			'cloud_disposable'         => true,
			'cloud_disposable_areas'   => array( Areas::REGISTER, Areas::COMMENT, Areas::FORM ),
			'cloud_check_dns'          => false,
			'cloud_spam'               => true,
			'cloud_spam_areas'         => array( Areas::COMMENT, Areas::FORM ),
			'profile_default'          => '',
			'form_profiles'            => '',
			'routing_enabled'          => false,
			'routing_mode'             => 'add',
			'routing_rules'            => '',
			'subject_tags'             => false,
			'comment_remove_url'       => false,
		);
	}

	/**
	 * All settings.
	 *
	 * @return array<string, mixed>
	 */
	public function all() {
		if ( null === $this->cache ) {
			$stored      = get_option( self::OPTION, array() );
			$this->cache = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}
		return $this->cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $name A key of defaults().
	 * @return mixed
	 */
	public function get( $name ) {
		$all = $this->all();
		return array_key_exists( $name, $all ) ? $all[ $name ] : null;
	}

	/**
	 * Forget the cached settings, after they were saved.
	 *
	 * @return void
	 */
	public function flush() {
		$this->cache = null;
	}

	/**
	 * Whether monitor mode is on: decisions are logged, nobody is blocked.
	 *
	 * @return bool
	 */
	public function monitor_mode() {
		return (bool) $this->get( 'monitor_mode' );
	}

	/**
	 * The trusted proxy networks, one CIDR or address per line.
	 *
	 * @return string[]
	 */
	public function trusted_proxies() {
		return self::lines( (string) $this->get( 'trusted_proxies' ) );
	}

	/**
	 * The API key: wp-config.php's constant first, then the saved one.
	 *
	 * @return string Empty when none is set.
	 */
	public function api_key() {
		if ( defined( 'CLASSIFENCE_API_KEY' ) && is_string( CLASSIFENCE_API_KEY ) && '' !== trim( CLASSIFENCE_API_KEY ) ) {
			return trim( CLASSIFENCE_API_KEY );
		}
		$key = get_option( self::KEY_OPTION, '' );
		return is_string( $key ) ? $key : '';
	}

	/**
	 * Where the key comes from.
	 *
	 * @return string constant, settings or none.
	 */
	public function api_key_source() {
		if ( defined( 'CLASSIFENCE_API_KEY' ) && is_string( CLASSIFENCE_API_KEY ) && '' !== trim( CLASSIFENCE_API_KEY ) ) {
			return 'constant';
		}
		return '' === $this->api_key() ? 'none' : 'settings';
	}

	/**
	 * The key as shown on screen: its start and its last four characters.
	 *
	 * @param string $key The key.
	 * @return string
	 */
	public static function mask_key( $key ) {
		$key = (string) $key;
		if ( strlen( $key ) <= 12 ) {
			return str_repeat( '•', 8 );
		}
		$prefix = 0 === strpos( $key, 'clf_live_' ) ? 'clf_live_' : substr( $key, 0, 4 );
		return $prefix . str_repeat( '•', 8 ) . substr( $key, -4 );
	}

	/**
	 * Check a key typed into the settings page.
	 *
	 * @param string $key The key.
	 * @return string The key, trimmed, or empty when it cannot be a key.
	 */
	public static function clean_key( $key ) {
		$key = trim( (string) $key );
		// Keys are printable ASCII without spaces; clf_live_ keys are 59 characters.
		if ( strlen( $key ) < 8 || strlen( $key ) > 200 || ! preg_match( '/^[\x21-\x7e]+$/', $key ) ) {
			return '';
		}
		return $key;
	}

	/**
	 * Save a key typed into the settings page.
	 *
	 * @param string $key The key, already checked by clean_key().
	 * @return void
	 */
	public function save_api_key( $key ) {
		update_option( self::KEY_OPTION, $key, false );
	}

	/**
	 * Remove the saved key.
	 *
	 * @return void
	 */
	public function delete_api_key() {
		delete_option( self::KEY_OPTION );
	}

	/**
	 * The settings API's sanitize callback: keeps every other setting, checks the
	 * fields of the tab that was saved.
	 *
	 * @param mixed $input The posted values.
	 * @return array<string, mixed>
	 */
	public function sanitize( $input ) {
		$current = $this->all();
		if ( ! is_array( $input ) ) {
			return $current;
		}
		if ( isset( $input['_tab'] ) ) {
			// A tab's form: its fields only, an unticked box being off.
			$tab    = is_string( $input['_tab'] ) ? $input['_tab'] : '';
			$fields = isset( self::TAB_FIELDS[ $tab ] ) ? self::TAB_FIELDS[ $tab ] : array();
		} else {
			// A whole settings array (update_option() from code, or WordPress
			// sanitizing a second time when it adds the option): its own fields.
			$fields = array_keys( array_intersect_key( $input, self::defaults() ) );
		}
		$clean  = self::sanitize_fields( $input, $fields );
		$result = array_merge( $current, $clean );
		return array_intersect_key( $result, self::defaults() );
	}

	/**
	 * Check the given fields of posted values.
	 *
	 * @param array<string, mixed> $input  The posted values.
	 * @param string[]             $fields The fields to read; a missing checkbox means off.
	 * @return array<string, mixed>
	 */
	public static function sanitize_fields( array $input, array $fields ) {
		$out = array();
		foreach ( $fields as $field ) {
			if ( ! isset( self::FIELD_TYPES[ $field ] ) ) {
				continue;
			}
			$value         = isset( $input[ $field ] ) ? $input[ $field ] : null;
			$out[ $field ] = self::clean_value( self::FIELD_TYPES[ $field ], $value, self::defaults()[ $field ] );
		}
		return $out;
	}

	/**
	 * One value, checked by its type.
	 *
	 * @param array<int, mixed> $type     The field's entry in FIELD_TYPES.
	 * @param mixed             $value    The posted value; null when missing.
	 * @param mixed             $fallback The default.
	 * @return mixed
	 */
	private static function clean_value( array $type, $value, $fallback ) {
		$text = is_string( $value ) ? $value : '';
		switch ( $type[0] ) {
			case 'bool':
				return ! empty( $value );
			case 'int':
				$number = is_numeric( $value ) ? (int) $value : (int) $fallback;
				return max( (int) $type[1], min( (int) $type[2], $number ) );
			case 'enum':
				return in_array( $value, $type[1], true ) ? $value : $fallback;
			case 'header':
				return self::clean_header( $value );
			case 'networks':
				return implode( "\n", self::clean_networks( $text ) );
			case 'domains':
				return implode( "\n", self::clean_domains( $text ) );
			case 'emails':
				return implode( "\n", self::clean_emails( $text ) );
			case 'lines':
				return implode( "\n", self::clean_lines( $text ) );
			case 'countries':
				return self::clean_countries( $value );
			case 'areas':
				$areas = is_array( $value ) ? $value : array();
				return array_values( array_intersect( Areas::slugs(), $areas ) );
			case 'cloud_areas':
				$areas = is_array( $value ) ? $value : array();
				return array_values( array_intersect( Areas::cloud_slugs(), $areas ) );
			case 'message':
				return mb_substr( sanitize_text_field( $text ), 0, 300 );
			case 'email':
				$email = sanitize_email( trim( $text ) );
				return is_email( $email ) ? $email : '';
			case 'profile':
				$name = strtolower( trim( $text ) );
				return self::is_profile_name( $name ) ? $name : '';
			case 'form_profiles':
				return implode( "\n", self::clean_form_profiles( $text ) );
			case 'routes':
				return implode( "\n", self::clean_routes( $text ) );
			case 'site_key':
				$key = trim( $text );
				return preg_match( '/^[A-Za-z0-9_-]{10,100}$/', $key ) ? $key : '';
		}//end switch
		return $fallback;
	}

	/**
	 * Whether a name is a Custom profile's name as the API accepts it.
	 *
	 * @param string $name The name.
	 * @return bool
	 */
	public static function is_profile_name( $name ) {
		return (bool) preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/', (string) $name );
	}

	/**
	 * Form-to-profile lines, "integration:form = profile", such as
	 * "cf7:12 = sales-inbox" or "wpforms:* = support".
	 *
	 * @param string $text The posted lines.
	 * @return string[]
	 */
	public static function clean_form_profiles( $text ) {
		$out = array();
		foreach ( self::lines( $text ) as $line ) {
			if ( preg_match( '/^([a-z0-9_]{2,20}):([A-Za-z0-9_*-]{1,64})\s*=\s*(\S+)$/', $line, $m ) && self::is_profile_name( strtolower( $m[3] ) ) ) {
				$out[ $m[1] . ':' . $m[2] ] = $m[1] . ':' . $m[2] . ' = ' . strtolower( $m[3] );
			}
		}
		return array_slice( array_values( $out ), 0, 200 );
	}

	/**
	 * Routing lines, "team = address, address", such as "billing = accounts@example.com".
	 *
	 * @param string $text The posted lines.
	 * @return string[]
	 */
	public static function clean_routes( $text ) {
		$out = array();
		foreach ( self::lines( $text ) as $line ) {
			$parts = explode( '=', $line, 2 );
			if ( 2 !== count( $parts ) ) {
				continue;
			}
			$team   = strtolower( trim( $parts[0] ) );
			$emails = array();
			foreach ( explode( ',', $parts[1] ) as $email ) {
				$email = sanitize_email( trim( $email ) );
				if ( is_email( $email ) ) {
					$emails[ strtolower( $email ) ] = $email;
				}
			}
			if ( preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $team ) && array() !== $emails ) {
				$out[ $team ] = $team . ' = ' . implode( ', ', $emails );
			}
		}
		return array_slice( array_values( $out ), 0, 50 );
	}

	/**
	 * Email domains, one per line, lower case, without a leading @ or dot.
	 *
	 * @param string $text The posted list.
	 * @return string[]
	 */
	public static function clean_domains( $text ) {
		$out = array();
		foreach ( self::lines( $text ) as $line ) {
			$domain = ltrim( strtolower( $line ), '@.' );
			if ( preg_match( '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}$/', $domain ) ) {
				$out[ $domain ] = $domain;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX_LIST_LINES );
	}

	/**
	 * Email addresses, or @domain for a whole domain, one per line, lower case.
	 *
	 * @param string $text The posted list.
	 * @return string[]
	 */
	public static function clean_emails( $text ) {
		$out = array();
		foreach ( self::lines( $text ) as $line ) {
			$line = strtolower( $line );
			if ( 0 === strpos( $line, '@' ) ) {
				$domains = self::clean_domains( ltrim( $line, '@' ) );
				if ( $domains ) {
					$out[ '@' . $domains[0] ] = '@' . $domains[0];
				}
			} elseif ( is_email( $line ) ) {
				$out[ $line ] = $line;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX_LIST_LINES );
	}

	/**
	 * Words or phrases, one per line, at most 100 characters each.
	 *
	 * @param string $text The posted list.
	 * @return string[]
	 */
	public static function clean_lines( $text ) {
		$out = array();
		foreach ( self::lines( sanitize_textarea_field( $text ) ) as $line ) {
			$line = mb_substr( $line, 0, 100 );
			$key  = mb_strtolower( $line );
			// The first spelling of a word is kept.
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $line;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX_LIST_LINES );
	}

	/**
	 * Known country codes, upper case, sorted, without duplicates.
	 *
	 * @param mixed $value The posted codes.
	 * @return string[]
	 */
	public static function clean_countries( $value ) {
		$codes = is_array( $value ) ? $value : array();
		$out   = array();
		foreach ( $codes as $code ) {
			$code = is_string( $code ) ? strtoupper( trim( $code ) ) : '';
			if ( Countries::exists( $code ) ) {
				$out[ $code ] = $code;
			}
		}
		ksort( $out );
		return array_values( $out );
	}

	/**
	 * A list setting as its lines.
	 *
	 * @param string $name A list setting.
	 * @return string[]
	 */
	public function list_of( $name ) {
		return self::lines( (string) $this->get( $name ) );
	}

	/**
	 * An array setting (countries, areas).
	 *
	 * @param string $name The setting.
	 * @return string[]
	 */
	public function strings( $name ) {
		$value = $this->get( $name );
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}

	/**
	 * The Turnstile secret key: wp-config.php's constant first, then the saved one.
	 *
	 * @return string
	 */
	public function turnstile_secret() {
		if ( defined( 'CLASSIFENCE_TURNSTILE_SECRET_KEY' ) && is_string( CLASSIFENCE_TURNSTILE_SECRET_KEY ) && '' !== trim( CLASSIFENCE_TURNSTILE_SECRET_KEY ) ) {
			return trim( CLASSIFENCE_TURNSTILE_SECRET_KEY );
		}
		$secret = get_option( self::TURNSTILE_SECRET_OPTION, '' );
		return is_string( $secret ) ? $secret : '';
	}

	/**
	 * The Turnstile site key: wp-config.php's constant first, then the setting.
	 *
	 * @return string
	 */
	public function turnstile_site_key() {
		if ( defined( 'CLASSIFENCE_TURNSTILE_SITE_KEY' ) && is_string( CLASSIFENCE_TURNSTILE_SITE_KEY ) && '' !== trim( CLASSIFENCE_TURNSTILE_SITE_KEY ) ) {
			return trim( CLASSIFENCE_TURNSTILE_SITE_KEY );
		}
		return (string) $this->get( 'turnstile_site_key' );
	}

	/**
	 * A request header name such as X-Forwarded-For or X-Real-IP.
	 *
	 * @param mixed $value The posted name.
	 * @return string
	 */
	public static function clean_header( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		return preg_match( '/^[A-Za-z0-9-]{1,64}$/', $value ) ? $value : 'X-Forwarded-For';
	}

	/**
	 * The valid addresses and CIDR networks of a list, one per line, duplicates
	 * removed; anything else is dropped.
	 *
	 * @param string $text The posted list.
	 * @return string[]
	 */
	public static function clean_networks( $text ) {
		$out = array();
		foreach ( self::lines( $text ) as $line ) {
			if ( IpRange::is_valid( $line ) ) {
				$out[ strtolower( $line ) ] = strtolower( $line );
			}
		}
		return array_values( $out );
	}

	/**
	 * The non-empty, trimmed lines of a text.
	 *
	 * @param string $text The text.
	 * @return string[]
	 */
	public static function lines( $text ) {
		$lines = preg_split( '/\r\n|\r|\n/', (string) $text );
		$lines = is_array( $lines ) ? $lines : array();
		return array_values(
			array_filter(
				array_map( 'trim', $lines ),
				static function ( $line ) {
					return '' !== $line;
				}
			)
		);
	}
}
