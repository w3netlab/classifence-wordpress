<?php
/**
 * Settings from SecureForm7.
 *
 * @package Classifence
 */

namespace Classifence\Tools;

use Classifence\Areas;
use Classifence\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reads SecureForm7's settings (the option secureform7_360_optn_settings, and
 * its Turnstile keys in secureform7_validated_keys, which SecureForm7
 * encrypted with AES-256-CBC and the key in secureform7_encryption_key) and
 * turns them into Classifence settings. Lists are added to what is there;
 * nothing of SecureForm7 is changed or deleted. Its API key is not taken:
 * it belonged to an earlier service.
 */
class SecureForm7Import {

	const SETTINGS_OPTION = 'secureform7_360_optn_settings';
	const KEYS_OPTION     = 'secureform7_validated_keys';
	const CRYPT_OPTION    = 'secureform7_encryption_key';

	/**
	 * SecureForm7's own default messages: not worth importing.
	 */
	const DEFAULT_MESSAGES = array( 'Please Enter a Valid Email Address.', 'Alert: Detected Suspicious Links or Spam Activity' );

	/**
	 * Whether SecureForm7's settings are on this site.
	 *
	 * @return bool
	 */
	public static function available() {
		return is_array( get_option( self::SETTINGS_OPTION, false ) );
	}

	/**
	 * The Classifence settings SecureForm7's become, merged into the current
	 * ones, and a list of what was taken and what was not.
	 *
	 * @param array<string, mixed> $current The current Classifence settings.
	 * @return array{settings: array<string, mixed>, secret: string, taken: string[], skipped: string[]}
	 */
	public static function convert( array $current ) {
		$old      = get_option( self::SETTINGS_OPTION, array() );
		$old      = is_array( $old ) ? $old : array();
		$settings = $current;
		$taken    = array();
		$skipped  = array();

		foreach ( array( 'blocked_domains', 'blocked_ips', 'blocked_keywords' ) as $list ) {
			$lines = Options::lines( isset( $old[ $list ] ) ? (string) $old[ $list ] : '' );
			if ( array() !== $lines ) {
				$settings[ $list ] = implode( "\n", array_merge( Options::lines( (string) ( isset( $current[ $list ] ) ? $current[ $list ] : '' ) ), $lines ) );
				$taken[]           = $list;
			}
		}

		$countries = Options::clean_countries( Options::lines( isset( $old['country_access_rule'] ) ? (string) $old['country_access_rule'] : '' ) );
		if ( array() !== $countries ) {
			// SecureForm7: the toggle on means a list of countries to block.
			$settings['country_mode']  = ! empty( $old['country_access_rule_toggle'] ) ? 'block' : 'allow';
			$settings['countries']     = $countries;
			$settings['country_areas'] = Areas::slugs();
			$taken[]                   = 'countries';
		}

		$flags = array(
			'enable_email_alias_checking' => 'block_plus_alias',
			'enable_disposable_gmail'     => 'block_suspicious_gmail',
			'disable_wp_comment_form_url' => 'comment_remove_url',
		);
		foreach ( $flags as $from => $to ) {
			if ( ! empty( $old[ $from ] ) ) {
				$settings[ $to ] = true;
				$taken[]         = $to;
			}
		}

		if ( isset( $old['max_submission_per_minute'] ) && (int) $old['max_submission_per_minute'] > 0 ) {
			$settings['rate_limit_enabled']       = true;
			$settings['rate_limit_max']           = (int) $old['max_submission_per_minute'];
			$settings['rate_limit_window']        = 60;
			$settings['rate_limit_block_minutes'] = max( 1, (int) ceil( ( isset( $old['submission_block_duration'] ) ? (int) $old['submission_block_duration'] : 120 ) / 60 ) );
			$taken[]                              = 'rate_limit';
		}
		if ( isset( $old['max_spam_storage_days'] ) && (int) $old['max_spam_storage_days'] > 0 ) {
			$settings['log_retention_days'] = (int) $old['max_spam_storage_days'];
			$taken[]                        = 'log_retention_days';
		}
		if ( isset( $old['spam_warning'] ) && '' !== trim( (string) $old['spam_warning'] ) && ! in_array( trim( (string) $old['spam_warning'] ), self::DEFAULT_MESSAGES, true ) ) {
			$settings['msg_blocked'] = (string) $old['spam_warning'];
			$taken[]                 = 'msg_blocked';
		}

		$secret = '';
		$keys   = get_option( self::KEYS_OPTION, array() );
		if ( is_array( $keys ) && ! empty( $keys['site_key'] ) && ! empty( $keys['secret_key'] ) ) {
			$site   = self::decrypt( (string) $keys['site_key'] );
			$secret = self::decrypt( (string) $keys['secret_key'] );
			if ( '' !== $site && '' !== $secret ) {
				$settings['turnstile_site_key'] = $site;
				$settings['turnstile_areas']    = self::turnstile_areas( $old );
				foreach ( array( 'turnstile_theme', 'turnstile_size' ) as $field ) {
					if ( isset( $old[ $field ] ) ) {
						$settings[ $field ] = (string) $old[ $field ];
					}
				}
				$taken[] = 'turnstile';
			} else {
				$secret    = '';
				$skipped[] = 'turnstile';
			}
		}
		if ( ! empty( $old['turnstile_whitelisted_forms_ids'] ) ) {
			$skipped[] = 'turnstile_whitelisted_forms_ids';
		}
		if ( ! empty( $old['api_key'] ) ) {
			$skipped[] = 'api_key';
		}

		return array(
			'settings' => $settings,
			'secret'   => $secret,
			'taken'    => $taken,
			'skipped'  => $skipped,
		);
	}

	/**
	 * The areas SecureForm7 showed Turnstile on.
	 *
	 * @param array<string, mixed> $old SecureForm7's settings.
	 * @return string[]
	 */
	private static function turnstile_areas( array $old ) {
		$areas = array();
		$map   = array(
			'enable_turnstile_wp_login'        => Areas::LOGIN,
			'enable_turnstile_wp_register'     => Areas::REGISTER,
			'enable_turnstile_wp_pass_reset'   => Areas::LOST_PASSWORD,
			'enable_turnstile_wp_comment_form' => Areas::COMMENT,
			'enable_turnstile_cf7'             => Areas::FORM,
			'enable_turnstile_wp_forms'        => Areas::FORM,
			'enable_turnstile_forminator_form' => Areas::FORM,
			'enable_turnstile_fluent_form'     => Areas::FORM,
			'enable_turnstile_Elementor_form'  => Areas::FORM,
			'enable_turnstile_elemate_addon'   => Areas::FORM,
		);
		foreach ( $map as $flag => $area ) {
			if ( ! empty( $old[ $flag ] ) ) {
				$areas[ $area ] = $area;
			}
		}
		return array_values( $areas );
	}

	/**
	 * A value SecureForm7 encrypted: "secureform7:" + base64( IV + ciphertext ).
	 *
	 * @param string $data The stored value.
	 * @return string The plain value, or empty when it cannot be read.
	 */
	public static function decrypt( $data ) {
		$key = base64_decode( (string) get_option( self::CRYPT_OPTION, '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- SecureForm7 stored its key in base64.
		if ( false === $key || '' === $key || 0 !== strpos( $data, 'secureform7:' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return 0 === strpos( $data, 'secureform7:' ) ? '' : $data;
		}
		$raw    = base64_decode( substr( $data, strlen( 'secureform7:' ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- SecureForm7's own format.
		$length = openssl_cipher_iv_length( 'AES-256-CBC' );
		if ( false === $raw || false === $length || strlen( $raw ) <= $length ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, $length ), 'AES-256-CBC', $key, 0, substr( $raw, 0, $length ) );
		return false === $plain ? '' : $plain;
	}
}
