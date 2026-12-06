<?php
/**
 * Fills the local test site's activity log with example entries for the
 * WordPress.org screenshots (scripts/screenshots.mjs runs it with wp eval-file).
 * It empties the log first. Local wp-env site only; every address is an example.
 *
 * @package Classifence
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || 'local' !== wp_get_environment_type() ) {
	echo 'Run this only with wp-cli on the local site.';
	return;
}

\Classifence\Log\Log::clear();

$classifence_entries = array(
	// minutes ago, area, integration, form, action, reason, monitored, email, ip, subject, excerpt, details.
	array( 4, 'form', 'cf7', '12', 'spam', 'ai_spam', 0, 'growth@rankboost.example', '198.51.100.23', 'Partnership opportunity', 'We can get your site to page 1 of Google in 30 days. Guaranteed backlinks from high-authority sites, cheap monthly packages…', '{"signals":{"promotional":true,"unsolicited_offer":true},"request_id":"req_example"}' ),
	array( 19, 'register', 'core', '', 'block', 'disposable_email', 0, 'mark.t@tempinbox.example', '203.0.113.41', '', '', '' ),
	array( 37, 'comment', 'core', '1', 'spam', 'honeypot', 0, 'best.deals@mailer.example', '192.0.2.77', '', 'Great article! Check out my site for the best deals on…', '' ),
	array( 52, 'login', 'core', '', 'block', 'login_lockout', 0, '', '198.51.100.140', '', '', '' ),
	array( 75, 'form', 'wpforms', '16', 'block', 'too_fast', 0, 'anna@example.net', '203.0.113.8', 'Quote request', 'Hello, I need a quote for…', '' ),
	array( 110, 'register', 'woocommerce', '', 'block', 'country', 1, 'shop.user@example.org', '192.0.2.200', '', '', '{"country":"RU"}' ),
	array( 160, 'form', 'fluentforms', '3', 'block', 'blocked_keyword', 0, 'crypto.team@example.com', '198.51.100.66', 'Investment', 'Double your crypto in 7 days with our trading bot…', '' ),
	array( 230, 'comment', 'core', '1', 'spam', 'too_many_links', 0, 'links@example.biz', '203.0.113.99', '', 'Useful resources: http://… http://… http://… http://…', '' ),
	array( 300, 'form', 'forminator', '19', 'block', 'turnstile_failed', 0, 'kim@example.org', '192.0.2.55', 'Support', 'My order has not arrived yet…', '' ),
	array( 410, 'register', 'core', '', 'block', 'undeliverable_email', 0, 'j.doe@no-mail-here.example', '198.51.100.12', '', '', '' ),
	array( 520, 'form', 'cf7', '12', 'block', 'rate_limit', 0, 'test@example.com', '203.0.113.150', 'Hi', 'Hi', '' ),
	array( 700, 'comment', 'core', '1', 'spam', 'ai_spam', 0, 'seo.pro@example.info', '192.0.2.31', '', 'Nice post. We offer SEO services at affordable prices, contact us today for a free audit…', '' ),
);

global $wpdb;
// Oldest first, as a real site writes them (the log lists the newest ID first).
foreach ( array_reverse( $classifence_entries ) as $classifence_entry ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table, local example data.
	$wpdb->insert(
		$wpdb->prefix . 'classifence_log',
		array(
			'created_at'  => gmdate( 'Y-m-d H:i:s', time() - 60 * $classifence_entry[0] ),
			'area'        => $classifence_entry[1],
			'integration' => $classifence_entry[2],
			'form_id'     => $classifence_entry[3],
			'action'      => $classifence_entry[4],
			'reason'      => $classifence_entry[5],
			'monitored'   => $classifence_entry[6],
			'email'       => $classifence_entry[7],
			'ip'          => $classifence_entry[8],
			'subject'     => $classifence_entry[9],
			'excerpt'     => $classifence_entry[10],
			'details'     => $classifence_entry[11],
		)
	);
}
echo count( $classifence_entries ) . " example entries.\n";

// No setup card in the screenshots, and a result on the Tools tab for user 1.
update_option( \Classifence\Admin\Setup::OPTION, 'done' );
$classifence_test = array(
	'area'    => 'form',
	'ip'      => '',
	'email'   => 'customer@example.com',
	'name'    => 'Sam',
	'subject' => 'Question about my invoice',
	'message' => 'Hello, I was charged twice this month. Can you refund one of the payments?',
);
set_transient(
	\Classifence\Admin\Tester::RESULT_TRANSIENT . '1',
	array(
		'input'  => $classifence_test,
		'ask'    => false,
		'result' => ( new \Classifence\Admin\Tester( \Classifence\Plugin::instance()->options() ) )->run( $classifence_test, false ),
	),
	HOUR_IN_SECONDS
);
echo "Setup marked done; a test result is ready on the Tools tab.\n";
