<?php
/**
 * Fills the screenshots' own tables (stand-in.php) with about four months of
 * example counts and the last 30 days' log entries, or removes them:
 *
 * - wp eval-file …/seed.php fill | remove
 *
 * Runs only while the stand-in is in place, so the site's own log and counts
 * are never touched. Every address and domain is an example.
 *
 * @package Classifence
 */

use Classifence\Log\Log;
use Classifence\Stats\Stats;

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! defined( 'CLASSIFENCE_SHOTS' ) ) {
	echo 'Run this only from scripts/screenshots.mjs.';
	return;
}

global $wpdb;
$classifence_tables = array( $wpdb->prefix . 'cfshots_log', $wpdb->prefix . 'cfshots_stats', $wpdb->prefix . 'cfshots_stats_dims' );
foreach ( $classifence_tables as $classifence_table ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $classifence_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the screenshots' own tables.
}
$classifence_dir = \Classifence\Country\CountryDb::default_dir();
if ( ! isset( $args[0] ) || 'fill' !== $args[0] ) {
	echo "Removed the screenshots' tables.\n";
	return;
}

// The stand-in renames the plugin's tables in every query, so these create ours.
require_once dirname( __DIR__, 2 ) . '/tests/Fixtures/Db1Bin.php';
\Classifence\Tests\Fixtures\Db1Bin::install( $classifence_dir );
Log::install();
Stats::install();

// The same numbers in every run, so a retaken picture matches the others.
// phpcs:disable WordPress.WP.AlternativeFunctions.rand_mt_rand,WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- seeded on purpose.
mt_srand( 20261210 );

/**
 * A key picked by weight.
 *
 * @param array<int|string, int> $weights Key => weight.
 * @return int|string
 */
$classifence_pick = static function ( array $weights ) {
	$left = mt_rand( 1, array_sum( $weights ) );
	foreach ( $weights as $key => $weight ) {
		$left -= $weight;
		if ( $left <= 0 ) {
			return $key;
		}
	}
	return array_key_first( $weights );
};

// Area, integration, form, submissions a day, share stopped (%).
$classifence_forms     = array(
	array( 'comment', 'core', '1', 70, 63 ),
	array( 'form', 'cf7', '12', 54, 41 ),
	array( 'login', 'core', '', 46, 58 ),
	array( 'form', 'wpforms', '14', 28, 33 ),
	array( 'register', 'woocommerce', '', 22, 47 ),
	array( 'form', 'forminator', '18', 19, 18 ),
	array( 'register', 'core', '', 11, 71 ),
	array( 'lost_password', 'core', '', 7, 36 ),
);
$classifence_stops     = array(
	'comment'       => array(
		'honeypot'         => 38,
		'too_fast'         => 14,
		'ai_spam'          => 26,
		'too_many_links'   => 6,
		'rate_limit'       => 8,
		'disposable_email' => 6,
	),
	'form'          => array(
		'ai_spam'          => 38,
		'honeypot'         => 22,
		'disposable_email' => 14,
		'too_fast'         => 10,
		'turnstile_failed' => 6,
		'country'          => 6,
		'blocked_domain'   => 4,
	),
	'register'      => array(
		'disposable_email'    => 46,
		'honeypot'            => 22,
		'undeliverable_email' => 12,
		'country'             => 12,
		'turnstile_failed'    => 8,
	),
	'login'         => array(
		'login_lockout'     => 52,
		'turnstile_missing' => 34,
		'honeypot'          => 14,
	),
	'lost_password' => array(
		'turnstile_missing' => 58,
		'rate_limit'        => 24,
		'honeypot'          => 18,
	),
);
$classifence_spam      = array( 'ai_spam', 'honeypot', 'too_fast', 'too_many_links' );
$classifence_sources   = array(
	'US' => 24,
	'CN' => 17,
	'RU' => 14,
	'NL' => 11,
	'VN' => 9,
	'BR' => 8,
	'IN' => 7,
	'ID' => 5,
);
$classifence_domains   = array(
	'tempinbox.example'    => 9,
	'mail-drop.example'    => 6,
	'ten-minutes.example'  => 5,
	'throwaway.example'    => 3,
	'quick-signup.example' => 2,
);
$classifence_places    = array(
	'US|Oregon|Portland'            => 20,
	'US|Washington|Seattle'         => 15,
	'US|California|San Francisco'   => 11,
	'US|California|Los Angeles'     => 8,
	'US|Texas|Austin'               => 6,
	'US|New York|New York City'     => 9,
	'CA|British Columbia|Vancouver' => 8,
	'CA|Ontario|Toronto'            => 6,
	'GB|England|London'             => 6,
	'GB|Scotland|Edinburgh'         => 2,
	'AU|New South Wales|Sydney'     => 3,
	'NZ|Auckland|Auckland'          => 2,
	'DE|Berlin|Berlin'              => 2,
	'IE|Leinster|Dublin'            => 2,
	'FR|Ile-de-France|Paris'        => 2,
);
$classifence_teams     = array(
	'orders'         => 34,
	'product_advice' => 26,
	'returns'        => 17,
	'trade_sales'    => 14,
	'none'           => 5,
);
$classifence_languages = array(
	'en' => 82,
	'es' => 9,
	'fr' => 6,
	'de' => 3,
);

$classifence_counts = array();
$classifence_dims   = array();
$classifence_logged = array();
$classifence_add    = static function ( $day, $dimension, $value ) use ( &$classifence_dims ) {
	$key                      = $day . "\t" . $dimension . "\t" . $value;
	$classifence_dims[ $key ] = ( isset( $classifence_dims[ $key ] ) ? $classifence_dims[ $key ] : 0 ) + 1;
};
for ( $classifence_d = 119; $classifence_d >= 0; $classifence_d-- ) {
	$classifence_time = (int) strtotime( "-{$classifence_d} days" );
	$classifence_day  = Stats::today( $classifence_time );
	// Slow growth, quieter weekends, and two waves of attacks.
	$classifence_busy = ( 0.62 + 0.38 * ( 119 - $classifence_d ) / 119 ) * ( (int) wp_date( 'N', $classifence_time ) >= 6 ? 0.72 : 1.08 );
	$classifence_wave = 1 + ( in_array( $classifence_d, array( 16, 15, 14, 13 ), true ) ? 0.9 : 0 ) + ( in_array( $classifence_d, array( 5, 4 ), true ) ? 0.6 : 0 );
	foreach ( $classifence_forms as $classifence_form ) {
		$classifence_n = (int) round( $classifence_form[3] * $classifence_busy * mt_rand( 82, 118 ) / 100 * ( 1 + ( $classifence_wave - 1 ) * 0.6 ) );
		// Today is not over yet.
		$classifence_n = 0 === $classifence_d ? (int) round( $classifence_n * 0.55 ) : $classifence_n;
		for ( $classifence_i = 0; $classifence_i < $classifence_n; $classifence_i++ ) {
			$classifence_stop   = mt_rand( 1, 100 ) <= min( 88, $classifence_form[4] * ( 1 + ( $classifence_wave - 1 ) * 0.35 ) );
			$classifence_reason = $classifence_stop ? (string) $classifence_pick( $classifence_stops[ $classifence_form[0] ] ) : '';
			$classifence_result = ! $classifence_stop ? 'allowed' : ( in_array( $classifence_reason, $classifence_spam, true ) && in_array( $classifence_form[0], array( 'comment', 'form' ), true ) ? 'spam' : 'blocked' );
			$classifence_key    = implode( "\t", array( $classifence_day, $classifence_form[0], $classifence_form[1], $classifence_form[2], $classifence_result, $classifence_reason ) );

			$classifence_counts[ $classifence_key ] = ( isset( $classifence_counts[ $classifence_key ] ) ? $classifence_counts[ $classifence_key ] : 0 ) + 1;
			if ( $classifence_stop ) {
				// Bots work at night, most of all early on weekdays.
				$classifence_hour = mt_rand( 1, 100 ) <= 64 ? ( 23 + mt_rand( 0, 3 ) + mt_rand( 0, 3 ) ) % 24 : mt_rand( 6, 22 );
				$classifence_add( $classifence_day, 'when', wp_date( 'N', $classifence_time ) . '-' . $classifence_hour );
				$classifence_from = (string) $classifence_pick( $classifence_sources );
				$classifence_add( $classifence_day, 'country', $classifence_from );
				if ( $classifence_d > 0 && $classifence_d < 30 ) {
					$classifence_logged[] = array( max( 700, $classifence_d * 1440 + mt_rand( -600, 600 ) ), $classifence_form, $classifence_result, $classifence_reason, $classifence_from );
				}
				if ( in_array( $classifence_reason, array( 'disposable_email', 'undeliverable_email' ), true ) ) {
					$classifence_add( $classifence_day, 'domain', $classifence_pick( $classifence_domains ) );
				}
			} elseif ( ! in_array( $classifence_form[0], array( 'login', 'lost_password' ), true ) ) {
				$classifence_place = explode( '|', (string) $classifence_pick( $classifence_places ) );
				$classifence_add( $classifence_day, 'visitor_country', $classifence_place[0] );
				$classifence_add( $classifence_day, 'visitor_region', $classifence_place[0] . '|' . $classifence_place[1] );
				$classifence_add( $classifence_day, 'visitor_city', implode( '|', $classifence_place ) );
				if ( 'form' === $classifence_form[0] ) {
					$classifence_add( $classifence_day, 'team', $classifence_pick( $classifence_teams ) );
					$classifence_add( $classifence_day, 'language', $classifence_pick( $classifence_languages ) );
				}
			}//end if
		}//end for
	}//end foreach
}//end for

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the screenshots' own tables.
foreach ( $classifence_counts as $classifence_key => $classifence_hits ) {
	list( $classifence_day, $classifence_area, $classifence_by, $classifence_form, $classifence_result, $classifence_reason ) = explode( "\t", $classifence_key );
	$wpdb->insert(
		Stats::table(),
		array(
			'entry_key'   => Stats::key( array( $classifence_day, $classifence_area, $classifence_by, $classifence_form, $classifence_result, $classifence_reason ) ),
			'day'         => $classifence_day,
			'area'        => $classifence_area,
			'integration' => $classifence_by,
			'form_id'     => $classifence_form,
			'outcome'     => $classifence_result,
			'reason'      => $classifence_reason,
			'hits'        => $classifence_hits,
		)
	);
}
foreach ( $classifence_dims as $classifence_key => $classifence_hits ) {
	list( $classifence_day, $classifence_name, $classifence_value ) = explode( "\t", $classifence_key );
	$wpdb->insert(
		Stats::dims_table(),
		array(
			'entry_key' => Stats::key( array( $classifence_day, $classifence_name, $classifence_value ) ),
			'day'       => $classifence_day,
			'dimension' => $classifence_name,
			'value'     => $classifence_value,
			'hits'      => $classifence_hits,
		)
	);
}

// Minutes ago, area, integration, form, action, reason, email, address, subject, message, country.
$classifence_entries = array(
	array( 6, 'form', 'cf7', '12', 'spam', 'ai_spam', 'growth@rankboost.example', '198.51.100.23', 'Partnership opportunity', 'Hello, I was looking at your website and noticed it could rank much higher. We can get you to the top of the search results in 30 days with guaranteed backlinks from high-authority sites. Our monthly packages start at $99. When is a good time for a quick call?', 'NL' ),
	array( 21, 'register', 'core', '', 'block', 'disposable_email', 'mark.t@tempinbox.example', '203.0.113.41', '', '', 'US' ),
	array( 38, 'comment', 'core', '1', 'spam', 'honeypot', 'best.deals@mailer.example', '192.0.2.77', '', 'Great article! Check out my site for the best deals on…', 'VN' ),
	array( 54, 'login', 'core', '', 'block', 'login_lockout', '', '198.51.100.140', '', '', 'RU' ),
	array( 83, 'form', 'wpforms', '14', 'spam', 'ai_spam', 'data@lead-lists.example', '203.0.113.8', 'Verified buyer list', 'We have a list of 40,000 verified homeware buyers with email and phone. Reply for a free sample.', 'IN' ),
	array( 127, 'form', 'forminator', '18', 'block', 'turnstile_failed', 'kim@mailer.example', '192.0.2.55', 'Support', 'hello hello', 'CN' ),
	array( 171, 'form', 'cf7', '12', 'block', 'undeliverable_email', 'j.doe@no-mail-here.example', '198.51.100.12', 'Opening hours', 'Are you open on Sunday?', 'US' ),
	array( 236, 'comment', 'core', '1', 'spam', 'too_many_links', 'links@resources.example', '203.0.113.99', '', 'Useful resources: http://… http://… http://… http://…', 'BR' ),
	array( 304, 'register', 'core', '', 'block', 'country', 'shop.user@example.org', '192.0.2.200', '', '', 'BR' ),
	array( 415, 'form', 'cf7', '12', 'block', 'blocked_domain', 'team@cheap-leads.example', '198.51.100.66', 'Leads', 'Exclusive leads for your shop', 'NL' ),
	array( 552, 'comment', 'core', '1', 'spam', 'ai_spam', 'seo.pro@agency.example', '192.0.2.31', '', 'Nice post. We offer SEO services at affordable prices, contact us today for a free audit…', 'IN' ),
	array( 640, 'form', 'wpforms', '14', 'block', 'disposable_email', 'quote@mail-drop.example', '203.0.113.150', 'Quote', 'Need price', 'CN' ),
);
// The days before: an entry for each stop in the counts, so the two agree.
foreach ( $classifence_logged as $classifence_i => $classifence_stop ) {
	list( $classifence_ago, $classifence_form, $classifence_result, $classifence_reason, $classifence_from ) = $classifence_stop;

	$classifence_silent    = in_array( $classifence_form[0], array( 'login', 'lost_password' ), true );
	$classifence_entries[] = array( $classifence_ago, $classifence_form[0], $classifence_form[1], $classifence_form[2], 'spam' === $classifence_result ? 'spam' : 'block', $classifence_reason, $classifence_silent ? '' : 'visitor' . $classifence_i . '@mailer.example', '198.51.100.' . mt_rand( 1, 254 ), '', $classifence_silent || 'register' === $classifence_form[0] ? '' : 'Example text', $classifence_from );
}
usort(
	$classifence_entries,
	static function ( $a, $b ) {
		return $a[0] - $b[0];
	}
);
foreach ( array_reverse( $classifence_entries ) as $classifence_entry ) {
	$classifence_details = array( 'country' => $classifence_entry[10] );
	if ( 'ai_spam' === $classifence_entry[5] ) {
		$classifence_details['signals']    = array(
			'promotional'       => true,
			'unsolicited_offer' => true,
		);
		$classifence_details['request_id'] = 'req_4f1c9a7be2d08356';
	}
	$wpdb->insert(
		Log::table(),
		array(
			'created_at'  => gmdate( 'Y-m-d H:i:s', time() - 60 * $classifence_entry[0] ),
			'area'        => $classifence_entry[1],
			'integration' => $classifence_entry[2],
			'form_id'     => $classifence_entry[3],
			'action'      => $classifence_entry[4],
			'reason'      => $classifence_entry[5],
			'monitored'   => 0,
			'email'       => $classifence_entry[6],
			'ip'          => $classifence_entry[7],
			'subject'     => $classifence_entry[8],
			'excerpt'     => $classifence_entry[9],
			'details'     => (string) wp_json_encode( $classifence_details ),
		)
	);
}//end foreach
// phpcs:enable
echo count( $classifence_counts ) . ' counts, ' . count( $classifence_dims ) . ' places and times, ' . count( $classifence_entries ) . " log entries.\n";
