<?php
/**
 * The example site in the WordPress.org screenshots. scripts/screenshots.mjs
 * puts this file in the local wp-env site's mu-plugins while it takes them,
 * and removes it afterwards. Local site only.
 *
 * Nothing of the site's own is changed, and nothing leaves it:
 * - settings, key, plan and profiles come from filters, not the database;
 * - the log and the counts use tables of their own (cfshots_*), by renaming
 *   Classifence's tables in each query;
 * - every request to another host is answered here or refused.
 *
 * Every name, address and number is made up.
 *
 * @package Classifence
 */

defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() ) {
	return;
}

define( 'CLASSIFENCE_SHOTS', true );

/**
 * The shop profile's ID in the examples.
 */
const CLASSIFENCE_SHOTS_SHOP = '20a94128-316d-449a-857c-277aee0edb56';

// A folder of our own for the country database.
add_filter(
	'upload_dir',
	static function ( $dirs ) {
		$dirs['basedir'] .= '/classifence-shots';
		return $dirs;
	}
);

// Tables of our own.
add_filter(
	'query',
	static function ( $sql ) {
		global $wpdb;
		return str_replace( array( $wpdb->prefix . 'classifence_log', $wpdb->prefix . 'classifence_stats' ), array( $wpdb->prefix . 'cfshots_log', $wpdb->prefix . 'cfshots_stats' ), $sql );
	}
);

// No request leaves the site; the API's two answers the pages need are examples.
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		unset( $pre, $args );
		$answer = static function ( $code, $data ) {
			return array(
				'headers'  => array( 'x-classifence-shots' => '1' ),
				'body'     => (string) wp_json_encode( $data ),
				'response' => array(
					'code'    => $code,
					'message' => '',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		if ( 'api.classifence.com' === wp_parse_url( $url, PHP_URL_HOST ) && '/v1/analyze' === wp_parse_url( $url, PHP_URL_PATH ) ) {
			$ok = static function ( $data ) {
				return array(
					'status' => 'ok',
					'data'   => $data,
				);
			};
			return $answer(
				200,
				array(
					'request_id'       => 'req_4f1c9a7be2d08356',
					'disposable_email' => $ok(
						array(
							'disposable' => false,
							'verdict'    => 'clean',
							'domain'     => 'example.com',
						)
					),
					'spam'             => $ok(
						array(
							'is_spam' => 0,
							'signals' => array(),
						)
					),
					'ticket'           => $ok(
						array(
							'team'   => 'orders',
							'urgent' => true,
						)
					),
					'language'         => $ok( array( 'code' => 'en' ) ),
				)
			);
		}//end if
		return $answer( 503, array( 'error' => array( 'code' => 'unavailable' ) ) );
	},
	1,
	3
);

// The setup guide's own screenshot (?cfshot=setup) shows a site just starting.
$classifence_shots_setup = isset( $_GET['cfshot'] ) && 'setup' === $_GET['cfshot']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- local screenshots.

/**
 * Give an option a value for these requests only.
 *
 * @param string   $option The option.
 * @param callable $value  Returns the value.
 */
$classifence_shots_option = static function ( $option, $value ) {
	add_filter( 'pre_option_' . $option, $value );
};

$classifence_shots_option(
	'classifence_settings',
	static function () use ( $classifence_shots_setup ) {
		return array_merge(
			\Classifence\Options::defaults(),
			array(
				'turnstile_site_key' => $classifence_shots_setup ? '' : '0x4AAAAAAAexample-site-key',
				'country_mode'       => 'allow',
				'countries'          => array( 'AU', 'CA', 'DE', 'FR', 'GB', 'IE', 'NZ', 'US' ),
				'country_areas'      => array( 'register', 'form' ),
				'blocked_domains'    => "rankboost.example\ncheap-leads.example",
				'blocked_keywords'   => "guest post\ncasino",
				'report_email'       => 'owner@example.com',
				'routing_enabled'    => true,
				'form_profile_map'   => array(
					'default' => CLASSIFENCE_SHOTS_SHOP,
					'cf7:12'  => CLASSIFENCE_SHOTS_SHOP,
				),
				'routing_addresses'  => array(
					'default'              => array(
						'billing' => 'accounts@example.com',
						'sales'   => 'sales@example.com',
					),
					CLASSIFENCE_SHOTS_SHOP => array(
						'orders'         => 'orders@example.com',
						'returns'        => 'returns@example.com',
						'product_advice' => 'studio@example.com',
						'trade_sales'    => 'sales@example.com, owner@example.com',
						'_none'          => 'hello@example.com',
						'_urgent'        => 'owner@example.com',
					),
				),
			)
		);
	}
);
$classifence_shots_option(
	'classifence_api_key',
	static function () {
		return 'clf_live_example_screenshots_only_0000000000000000000000000';
	}
);
$classifence_shots_option(
	'classifence_turnstile_secret',
	static function () use ( $classifence_shots_setup ) {
		return $classifence_shots_setup ? '' : 'example-secret-for-screenshots';
	}
);
// The owner agreed to the external services (Consent).
$classifence_shots_option(
	'classifence_consent',
	static function () {
		return array(
			'at'   => time() - 30 * DAY_IN_SECONDS,
			'user' => 1,
		);
	}
);
$classifence_shots_option( 'classifence_turnstile_problem', '__return_zero' );
$classifence_shots_option( 'classifence_visitor_lookups_paused', '__return_zero' );
$classifence_shots_option( 'classifence_api_issue', '__return_empty_array' );
$classifence_shots_option(
	'classifence_connection',
	static function () {
		$product = static function ( $quota, $used ) {
			return array(
				'tier'  => 'pro',
				'quota' => $quota,
				'used'  => $used,
			);
		};
		return array(
			'ok'            => true,
			'checked_at'    => time() - 2 * HOUR_IN_SECONDS,
			'http_status'   => 200,
			'error_code'    => '',
			'error_message' => '',
			'request_id'    => 'req_4f1c9a7be2d08356',
			'products'      => array(
				'email'    => $product( 50000, 3012 ),
				'ip'       => $product( 50000, 2214 ),
				'messages' => array_merge(
					$product( 5000, 2648 ),
					array(
						'features' => array( 'spam_detection', 'ticket_classification', 'sender_insights', 'language_detection' ),
						'profiles' => 3,
					)
				),
			),
			'period_end'    => gmdate( 'Y-m-01\T00:00:00\Z', (int) strtotime( 'first day of next month' ) ),
		);
	}
);
$classifence_shots_option(
	'classifence_profiles',
	static function () {
		$profile = static function ( $id, $name, $version, array $teams ) {
			return array(
				'id'          => $id,
				'name'        => $name,
				'version'     => $version,
				'default'     => 'default' === $id,
				'key_profile' => 'default' !== $id,
				'usable'      => true,
				'teams'       => $teams,
			);
		};
		return array(
			'fetched_at' => time() - 3 * HOUR_IN_SECONDS,
			'allowed'    => true,
			'limit'      => 3,
			'known'      => array(),
			'profiles'   => array(
				'default'              => $profile(
					'default',
					'default',
					0,
					array(
						'billing'   => 'Payments, charges, invoices, refunds or payouts.',
						'technical' => 'Bugs, errors, outages, integrations, webhooks or API problems.',
						'sales'     => 'Pricing, quotes, discounts, plan upgrades, new accounts or reselling.',
						'account'   => 'Signing in, passwords, locked accounts, profiles, team members or permissions.',
					)
				),
				CLASSIFENCE_SHOTS_SHOP => $profile(
					CLASSIFENCE_SHOTS_SHOP,
					'Online shop',
					4,
					array(
						'orders'         => 'Where an order is, changes to it, or something missing or damaged.',
						'returns'        => 'Sending something back, exchanges and refunds.',
						'product_advice' => 'Sizes, materials, care and which product to choose.',
						'trade_sales'    => 'Designers, cafes and shops who want to buy in quantity.',
					)
				),
			),
		);
	}
);
$classifence_shots_option(
	'classifence_stats_since',
	static function () {
		return (string) wp_date( 'Y-m-d', (int) strtotime( '-119 days' ) );
	}
);
// The shop is in Portland: its own time zone, so the log shows its hours.
$classifence_shots_option(
	'timezone_string',
	static function () {
		return 'America/Los_Angeles';
	}
);
$classifence_shots_option(
	'blogname',
	static function () {
		return 'Harbor & Pine';
	}
);
$classifence_shots_option(
	'classifence_country_db',
	static function () {
		return array(
			'release'       => gmdate( 'Y-m-01' ),
			'sha256'        => str_repeat( '0', 64 ),
			'bytes'         => 12400000,
			'ipv4_rows'     => 388214,
			'ipv6_rows'     => 561930,
			'downloaded_at' => time() - 8 * DAY_IN_SECONDS,
			'checked_at'    => time() - 8 * DAY_IN_SECONDS,
			'attempted_at'  => time() - 8 * DAY_IN_SECONDS,
			'error'         => '',
		);
	}
);

// The setup guide is done, except in its own screenshot.
$classifence_shots_option(
	'classifence_setup',
	static function () use ( $classifence_shots_setup ) {
		return $classifence_shots_setup ? 'open' : 'done';
	}
);
$classifence_shots_option(
	'classifence_setup_progress',
	static function () use ( $classifence_shots_setup ) {
		return $classifence_shots_setup ? array( 'key' ) : array( 'key', 'forms', 'protect', 'visitors', 'turnstile', 'emails' );
	}
);

// No request for a review in the pictures.
$classifence_shots_option(
	'classifence_review_done',
	static function () {
		return 1;
	}
);

// "Test a submission" with its result.
add_filter(
	'pre_transient_classifence_test_result_1',
	static function () {
		$input = array(
			'area'    => 'form',
			'ip'      => '',
			'email'   => 'sam.rivera@example.com',
			'name'    => 'Sam Rivera',
			'subject' => 'Table arrived with a broken leg',
			'message' => 'Hi, order 4417 came this morning and one leg of the table is cracked. We have guests on Saturday. Can you send a new one before then?',
		);
		return array(
			'input'  => $input,
			'ask'    => true,
			'result' => ( new \Classifence\Admin\Tester( \Classifence\Plugin::instance()->options() ) )->run( $input, true ),
		);
	}
);

// The local form plugins' forms, with names a shop would use.
add_filter(
	'the_title',
	static function ( $title, $id = 0 ) {
		$types = array(
			'wpcf7_contact_form' => 'Contact us',
			'wpforms'            => 'Request a quote',
			'forminator_forms'   => 'Order support',
		);
		$type  = (string) get_post_type( (int) $id );
		return isset( $types[ $type ] ) ? $types[ $type ] : $title;
	},
	10,
	2
);

// Only WordPress's own menus beside ours.
add_action(
	'admin_menu',
	static function () {
		global $menu;
		$keep = array( 'index.php', 'edit.php', 'upload.php', 'edit.php?post_type=page', 'edit-comments.php', 'themes.php', 'plugins.php', 'users.php', 'tools.php', 'options-general.php', 'classifence-dashboard' );
		foreach ( (array) $menu as $item ) {
			if ( isset( $item[2] ) && ! in_array( $item[2], $keep, true ) && false === strpos( (string) $item[4], 'wp-menu-separator' ) ) {
				remove_menu_page( $item[2] );
			}
		}
	},
	99999
);
add_action(
	'admin_bar_menu',
	static function ( $bar ) {
		foreach ( (array) $bar->get_nodes() as $node ) {
			if ( ! $node->parent && ! in_array( $node->id, array( 'user-actions', 'user-info', 'site-name', 'comments', 'new-content', 'my-account', 'top-secondary', 'wp-logo', 'menu-toggle' ), true ) ) {
				$bar->remove_node( $node->id );
			}
		}
	},
	99999
);

// No update counts in the menu.
add_filter(
	'wp_get_update_data',
	static function ( $data ) {
		$data['counts'] = array_fill_keys( array_keys( $data['counts'] ), 0 );
		return $data;
	}
);

// The weekly report as an email client shows it (?cfshot=weekly).
add_action(
	'admin_init',
	static function () {
		if ( ! isset( $_GET['cfshot'] ) || 'weekly' !== $_GET['cfshot'] || ! current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- local screenshots.
			return;
		}
		$report = new \Classifence\Reports\WeeklyReport( \Classifence\Plugin::instance()->options() );
		echo '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body style="margin:0;background:#f6f7f9">' . $report->html( \Classifence\Reports\Summary::build( 7 ) ) . '</body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the email's own HTML, local screenshots.
		exit;
	}
);
