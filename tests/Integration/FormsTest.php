<?php
/**
 * WordPress's and WooCommerce's forms.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\ProtectionTabs;
use Classifence\Admin\SettingsPage;
use Classifence\Integrations\Comments;
use Classifence\Log\Log;
use Classifence\Options;
use Classifence\Plugin;
use Classifence\Protection\Traps;
use Classifence\Protection\Turnstile;

/**
 * Each form with the plugin's checks: the fields are printed, a caught
 * submission is refused or sent to Spam, and other ways in (pingbacks,
 * XML-RPC, WooCommerce checkout) are left alone.
 */
class FormsTest extends TestCase {

	/**
	 * Globals before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $saved = array();

	public function set_up() {
		parent::set_up();
		$this->saved = array(
			'server'  => $_SERVER,
			'post'    => $_POST,
			'pagenow' => isset( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : null,
		);
		// An address per test: attempt counters never carry over.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.' . wp_rand( 1, 254 );
		// WordPress's own flood check would stop the second quick comment first.
		add_filter( 'comment_flood_filter', '__return_false' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array();
		delete_option( Options::TURNSTILE_SECRET_OPTION );
	}

	public function tear_down() {
		$_SERVER            = $this->saved['server'];
		$_POST              = $this->saved['post'];
		$GLOBALS['pagenow'] = $this->saved['pagenow'];
		parent::tear_down();
	}

	/**
	 * Save settings.
	 *
	 * @param array<string, mixed> $values Settings.
	 * @return void
	 */
	private function settings( array $values ) {
		update_option( Options::OPTION, array_merge( Options::defaults(), $values ) );
		Plugin::instance()->options()->flush();
	}

	/**
	 * The log's reasons.
	 *
	 * @return string[]
	 */
	private function logged() {
		global $wpdb;
		return array_map( 'strval', (array) $wpdb->get_col( 'SELECT reason FROM ' . Log::table() . ' ORDER BY id' ) );
	}

	/**
	 * Post a comment as the comment form does.
	 *
	 * @param array<string, string> $post   Extra posted fields.
	 * @param array<string, mixed>  $fields Comment fields over the defaults.
	 * @return int|false|\WP_Error
	 */
	private function comment( array $post = array(), array $fields = array() ) {
		$post_id = self::factory()->post->create();
		$_POST   = array_merge(
			array(
				'comment_post_ID' => (string) $post_id,
				Traps::TIMESTAMP  => Traps::stamp( time() - 30 ),
				Traps::HONEYPOT   => '',
			),
			$post
		);
		return wp_new_comment(
			array_merge(
				array(
					'comment_post_ID'      => $post_id,
					'comment_author'       => 'A Reader',
					'comment_author_email' => 'reader@example.com',
					'comment_author_url'   => '',
					'comment_content'      => 'Thanks for the article. ' . wp_generate_password( 8, false ),
					'comment_type'         => 'comment',
				),
				$fields
			),
			true
		);
	}

	public function test_the_comment_form_gets_the_fields_before_its_button() {
		$html = apply_filters( 'comment_form_submit_field', '<p class="form-submit">BUTTON</p>', array() );
		$this->assertStringContainsString( 'name="classifence_hp"', $html );
		$this->assertLessThan( strpos( $html, 'BUTTON' ), strpos( $html, 'classifence_hp' ) );
	}

	public function test_a_clean_comment_is_left_to_wordpress() {
		$id = $this->comment();
		$this->assertIsInt( $id );
		$this->assertNotSame( 'spam', get_comment( $id )->comment_approved );
		$this->assertSame( array(), $this->logged() );
	}

	public function test_a_bot_comment_goes_to_spam() {
		$id = $this->comment( array( Traps::HONEYPOT => 'https://spam.example' ) );
		$this->assertIsInt( $id );
		$this->assertSame( 'spam', get_comment( $id )->comment_approved );
		$this->assertSame( array( 'honeypot' ), $this->logged() );
	}

	public function test_a_product_review_is_checked_like_a_comment() {
		// WooCommerce types a comment on a product before WordPress decides its status.
		$review = array( 'comment_type' => 'review' );
		$id     = $this->comment( array( Traps::HONEYPOT => 'https://spam.example' ), $review );
		$this->assertIsInt( $id );
		$this->assertSame( 'review', get_comment( $id )->comment_type );
		$this->assertSame( 'spam', get_comment( $id )->comment_approved );
		$this->assertSame( array( 'honeypot' ), $this->logged() );

		$clean = $this->comment( array(), $review );
		$this->assertNotSame( 'spam', get_comment( $clean )->comment_approved );
	}

	public function test_a_comment_sent_without_the_form_waits_for_moderation() {
		// A site that publishes comments at once.
		update_option( 'comment_previously_approved', '0' );
		update_option( 'comment_moderation', '0' );
		$this->assertSame( '1', get_comment( $this->comment() )->comment_approved, 'From the form: published.' );
		$this->assertSame( array(), $this->logged() );

		// Posted straight to wp-comments-post.php: no hidden fields.
		$direct = function ( array $fields = array() ) {
			$post_id = self::factory()->post->create();
			$_POST   = array( 'comment_post_ID' => (string) $post_id );
			return wp_new_comment(
				array_merge(
					array(
						'comment_post_ID'      => $post_id,
						'comment_author'       => 'Bot',
						'comment_author_email' => 'bot@example.com',
						'comment_author_url'   => '',
						'comment_content'      => 'Nice post. ' . wp_generate_password( 8, false ),
						'comment_type'         => 'comment',
					),
					$fields
				),
				true
			);
		};
		$this->assertSame( '0', get_comment( $direct() )->comment_approved, 'Held, never refused.' );
		$this->assertSame( array( 'trap_missing' ), $this->logged(), 'Logged once.' );

		// Another reason to stop it comes first.
		$this->settings( array( 'blocked_keywords' => 'cheap pills' ) );
		$this->assertSame( 'spam', get_comment( $direct( array( 'comment_content' => 'Cheap pills here' ) ) )->comment_approved );
		$this->assertSame( array( 'trap_missing', 'blocked_keyword' ), $this->logged() );

		// WordPress holds it anyway, or the traps are off: nothing of ours.
		update_option( 'comment_moderation', '1' );
		$this->assertSame( '0', get_comment( $direct() )->comment_approved );
		update_option( 'comment_moderation', '0' );
		$this->settings( array( 'traps_enabled' => false ) );
		$this->assertSame( '1', get_comment( $direct() )->comment_approved );
		$this->assertSame( array( 'trap_missing', 'blocked_keyword' ), $this->logged() );
	}

	public function test_blocked_words_go_to_spam_or_are_refused_as_set() {
		$this->settings( array( 'blocked_keywords' => 'cheap pills' ) );
		$id = $this->comment( array(), array( 'comment_content' => 'Buy CHEAP pills now' ) );
		$this->assertSame( 'spam', get_comment( $id )->comment_approved );

		$this->settings(
			array(
				'blocked_keywords' => 'cheap pills',
				'comment_caught'   => 'refuse',
			)
		);
		$refused = $this->comment( array(), array( 'comment_content' => 'Buy CHEAP pills again' ) );
		$this->assertWPError( $refused );
		$this->assertSame( 'classifence_blocked', $refused->get_error_code() );
	}

	public function test_a_comment_is_checked_once_although_wordpress_asks_twice() {
		$runs = 0;
		add_filter(
			'classifence_checks',
			static function ( $checks ) use ( &$runs ) {
				++$runs;
				return $checks;
			}
		);
		$this->assertIsInt( $this->comment() );
		$this->assertSame( 1, $runs );
	}

	public function test_the_rate_limit_refuses_with_its_message() {
		$this->settings( array( 'rate_limit_max' => 1 ) );
		$this->assertIsInt( $this->comment() );
		$second = $this->comment();
		$this->assertWPError( $second );
		$this->assertStringContainsString( 'Too many attempts', $second->get_error_message() );
	}

	public function test_pingbacks_and_comments_not_from_the_form_are_left_alone() {
		$id = $this->comment( array( Traps::HONEYPOT => 'filled' ), array( 'comment_type' => 'pingback' ) );
		$this->assertNotSame( 'spam', get_comment( $id )->comment_approved );

		$post_id = self::factory()->post->create();
		$_POST   = array( Traps::HONEYPOT => 'filled' );
		$id      = wp_new_comment(
			array(
				'comment_post_ID'      => $post_id,
				'comment_author'       => 'Code',
				'comment_author_email' => 'code@example.com',
				'comment_author_url'   => '',
				'comment_content'      => 'Added by code',
				'comment_type'         => 'comment',
			),
			true
		);
		$this->assertNotSame( 'spam', get_comment( $id )->comment_approved );
	}

	public function test_an_administrators_own_comment_is_checked_like_a_visitors() {
		$this->as_admin();
		$id = $this->comment( array( Traps::HONEYPOT => 'filled in' ) );
		$this->assertSame( 'spam', wp_get_comment_status( $id ) );
		$this->assertSame( array( 'honeypot' ), $this->logged() );

		$this->settings( array( 'bypass_users' => 'editors' ) );
		$id = $this->comment( array( Traps::HONEYPOT => 'filled in' ) );
		$this->assertSame( 'unapproved', wp_get_comment_status( $id ), 'the site can still choose to skip its team: WordPress decides, not the trap' );
		$this->assertCount( 1, $this->logged() );
	}

	public function test_a_reply_from_the_admin_screens_is_not_checked() {
		$this->as_admin();
		$this->settings(
			array(
				'turnstile_site_key' => '1x00000000000000000000AA',
				'turnstile_areas'    => array( 'comment' ),
			)
		);
		update_option( Options::TURNSTILE_SECRET_OPTION, 'fixture-turnstile-secret' );
		// The reply box posts none of the plugin's fields.
		$bare    = function () {
			$post_id = self::factory()->post->create();
			$_POST   = array( 'comment_post_ID' => (string) $post_id );
			return wp_new_comment(
				array(
					'comment_post_ID'      => $post_id,
					'comment_author'       => 'The Owner',
					'comment_author_email' => 'owner@example.com',
					'comment_author_url'   => '',
					'comment_content'      => 'Thank you. ' . wp_generate_password( 8, false ),
					'comment_type'         => 'comment',
					'user_id'              => get_current_user_id(),
				),
				true
			);
		};
		$refused = $bare();
		$this->assertInstanceOf( \WP_Error::class, $refused, 'the same comment sent outside the admin screens has no Turnstile check' );

		$reply = null;
		$send  = static function () use ( $bare, &$reply ) {
			$reply = $bare();
		};
		// Only our callback: WordPress's own ends the request.
		remove_all_actions( 'wp_ajax_replyto-comment' );
		add_action( 'wp_ajax_replyto-comment', $send );
		do_action( 'wp_ajax_replyto-comment' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- WordPress's own hook.
		remove_action( 'wp_ajax_replyto-comment', $send );
		$this->assertIsInt( $reply );
		$this->assertSame( 'approved', wp_get_comment_status( $reply ) );
		$this->assertSame( array( 'turnstile_missing' ), $this->logged(), 'only the first one was checked' );
	}

	public function test_only_an_administrator_reads_why_they_were_stopped() {
		$plain  = 'Too many attempts. Please wait a few minutes, then try again.';
		$refuse = function () {
			$this->settings( array( 'rate_limit_max' => 1 ) );
			$this->comment();
			return $this->comment();
		};
		$this->assertSame( $plain, $refuse()->get_error_message(), 'a visitor' );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( $plain, $refuse()->get_error_message(), 'an editor' );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.8';
		$this->as_admin();
		$message = $refuse()->get_error_message();
		$this->assertStringStartsWith( $plain . ' [Only administrators see this part: Classifence stopped this. This address sent more submissions', $message );
		$this->assertStringContainsString( 'Activity log', $message );
	}

	public function test_an_administrator_is_known_by_their_cookie_where_wordpress_drops_the_user() {
		// As in Contact Form 7's REST requests, which carry the cookie but no nonce.
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$stop  = function () {
			$this->settings( array( 'blocked_keywords' => 'casino' ) );
			return classifence_check(
				array(
					'message' => 'Best casino',
					'form'    => 'cookie-test',
				)
			)['message'];
		};
		wp_set_current_user( 0 );
		$cookie                      = wp_generate_auth_cookie( $admin, time() + HOUR_IN_SECONDS, 'logged_in' );
		$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
		$known                       = $stop();
		$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie . 'x';
		$forged                      = $stop();
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		$this->assertStringContainsString( 'Only administrators see this part', $known );
		$this->assertStringNotContainsString( 'administrators', $forged, 'a forged cookie is a visitor' );
		$this->assertStringNotContainsString( 'administrators', $stop() );
	}

	public function test_comment_statuses_for_each_verdict() {
		$comments = new Comments( Plugin::instance() );
		$this->assertSame( 1, $comments->status( \Classifence\Pipeline\Verdict::allow(), 1 ) );
		$this->assertSame( 0, $comments->status( new \Classifence\Pipeline\Verdict( 'hold', 'x' ), 1 ) );
		$this->assertSame( 'spam', $comments->status( new \Classifence\Pipeline\Verdict( 'spam', 'x' ), 1 ) );
		$this->assertSame( 'spam', $comments->status( \Classifence\Pipeline\Verdict::block( 'blocked_domain', 'No.' ), 1 ) );
		foreach ( Comments::REFUSE_REASONS as $reason ) {
			$this->assertWPError( $comments->status( \Classifence\Pipeline\Verdict::block( $reason, 'No.' ), 1 ), $reason );
		}
	}

	public function test_the_website_field_can_be_removed() {
		$this->settings( array( 'comment_remove_url' => true ) );
		$comments = new Comments( Plugin::instance() );
		$this->assertSame(
			array( 'author' => 'a' ),
			$comments->remove_url_field(
				array(
					'author' => 'a',
					'url'    => 'u',
				)
			)
		);
	}

	/**
	 * A user to log in as.
	 *
	 * @return void
	 */
	private function login_form_post() {
		self::factory()->user->create(
			array(
				'user_login' => 'reader1',
				'user_pass'  => 'right-password-fixture',
			)
		);
		$GLOBALS['pagenow'] = 'wp-login.php';
		$_POST['log']       = 'reader1';
	}

	public function test_a_login_from_the_form_is_checked_even_with_the_right_password() {
		$this->login_form_post();
		$_POST[ Traps::HONEYPOT ] = 'bot';
		$result                   = wp_authenticate( 'reader1', 'right-password-fixture' );
		$this->assertWPError( $result );
		$this->assertSame( 'classifence_blocked', $result->get_error_code() );

		$_POST[ Traps::HONEYPOT ] = '';
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( 'reader1', 'right-password-fixture' ) );
	}

	public function test_logins_without_a_form_are_left_alone() {
		$this->login_form_post();
		$GLOBALS['pagenow']       = 'xmlrpc.php';
		$_POST[ Traps::HONEYPOT ] = 'bot';
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( 'reader1', 'right-password-fixture' ) );
	}

	public function test_a_login_sent_at_once_by_a_password_manager_passes() {
		$this->login_form_post();
		$_POST[ Traps::TIMESTAMP ] = Traps::stamp( time() );
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( 'reader1', 'right-password-fixture' ) );
	}

	public function test_turnstile_on_login() {
		$this->login_form_post();
		update_option( Options::TURNSTILE_SECRET_OPTION, '0x4AAAAAAAsecret-fixture', false );
		$this->settings(
			array(
				'turnstile_site_key' => '0x4AAAAAAAsite-fixture',
				'turnstile_areas'    => array( 'login' ),
			)
		);
		$this->assertSame( 'turnstile_missing', $this->login_error_reason() );

		$_POST[ Turnstile::TOKEN ] = 'token-fixture';
		$this->answer              = array( 200, '{"success":true}' );
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( 'reader1', 'right-password-fixture' ) );

		ob_start();
		do_action( 'login_form' );
		$this->assertStringContainsString( 'data-sitekey="0x4AAAAAAAsite-fixture"', (string) ob_get_clean() );
		$this->assertStringContainsString( 'classifence-turnstile', apply_filters( 'login_form_middle', '', array() ) );
	}

	/**
	 * Log in with the right password; the reason Classifence logged, if refused.
	 *
	 * @return string
	 */
	private function login_error_reason() {
		$result = wp_authenticate( 'reader1', 'right-password-fixture' );
		$this->assertWPError( $result );
		$reasons = $this->logged();
		return (string) end( $reasons );
	}

	public function test_registration() {
		$this->settings( array( 'blocked_domains' => 'spam.example' ) );
		$errors = apply_filters( 'registration_errors', new \WP_Error(), 'newbie', 'newbie@mail.spam.example' );
		$this->assertSame( array( 'classifence_blocked' ), $errors->get_error_codes() );

		$clean = apply_filters( 'registration_errors', new \WP_Error(), 'newbie', 'newbie@example.com' );
		$this->assertFalse( $clean->has_errors() );

		// A form WordPress refuses anyway is not checked.
		$taken = new \WP_Error( 'username_exists', 'Taken.' );
		$this->assertSame( array( 'username_exists' ), apply_filters( 'registration_errors', $taken, 'admin', 'x@mail.spam.example' )->get_error_codes() );

		ob_start();
		do_action( 'register_form' );
		$this->assertStringContainsString( 'classifence_hp', (string) ob_get_clean() );
	}

	public function test_woocommerce_registration_only_from_my_account() {
		$this->settings( array( 'blocked_domains' => 'spam.example' ) );
		$checkout = apply_filters( 'woocommerce_registration_errors', new \WP_Error(), '', 'buyer@spam.example' );
		$this->assertFalse( $checkout->has_errors(), 'Checkout accounts are never refused.' );

		$_POST['woocommerce-register-nonce'] = 'nonce';
		$my_account                          = apply_filters( 'woocommerce_registration_errors', new \WP_Error(), '', 'buyer@spam.example' );
		$this->assertSame( array( 'classifence_blocked' ), $my_account->get_error_codes() );
		$this->assertSame( 'woocommerce', $this->integration_logged() );
	}

	/**
	 * The integration of the last log entry.
	 *
	 * @return string
	 */
	private function integration_logged() {
		global $wpdb;
		return (string) $wpdb->get_var( 'SELECT integration FROM ' . Log::table() . ' ORDER BY id DESC LIMIT 1' );
	}

	public function test_woocommerce_forms_are_checked_with_either_name_of_the_nonce() {
		$this->login_form_post();
		$GLOBALS['pagenow'] = 'index.php';
		$request            = $_REQUEST;
		foreach ( array( 'woocommerce-login-nonce', '_wpnonce' ) as $name ) {
			$_POST    = array(
				'username'      => 'reader1',
				$name           => wp_create_nonce( 'woocommerce-login' ),
				Traps::HONEYPOT => 'bot',
			);
			$_REQUEST = $_POST;
			$this->assertSame( 'honeypot', $this->login_error_reason(), $name );
			$this->assertSame( 'woocommerce', $this->integration_logged(), $name );
		}
		// WooCommerce reads it from the address too.
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'woocommerce-login' ) );
		$_POST    = array( Traps::HONEYPOT => 'bot' );
		$this->assertWPError( wp_authenticate( 'reader1', 'right-password-fixture' ) );

		// Another form's nonce is not WooCommerce's: left alone.
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'some-other-form' ) );
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( 'reader1', 'right-password-fixture' ) );

		$this->settings( array( 'blocked_domains' => 'spam.example' ) );
		$_POST    = array( '_wpnonce' => wp_create_nonce( 'woocommerce-register' ) );
		$_REQUEST = $_POST;
		$this->assertTrue( apply_filters( 'woocommerce_registration_errors', new \WP_Error(), '', 'buyer@spam.example' )->has_errors() );
		$_POST    = array( '_wpnonce' => wp_create_nonce( 'woocommerce-process_checkout' ) );
		$_REQUEST = $_POST;
		$this->assertFalse( apply_filters( 'woocommerce_registration_errors', new \WP_Error(), '', 'buyer@spam.example' )->has_errors(), 'Checkout is left alone.' );

		$_POST    = array(
			'user_login'    => 'someone@example.com',
			'_wpnonce'      => wp_create_nonce( 'lost_password' ),
			Traps::HONEYPOT => 'bot',
		);
		$_REQUEST = $_POST;
		$errors   = new \WP_Error();
		do_action( 'lostpassword_post', $errors, false );
		$_REQUEST = $request;
		$this->assertTrue( $errors->has_errors() );
	}

	public function test_a_woocommerce_field_cannot_switch_off_the_core_forms_checks() {
		$this->settings( array( 'protect_woocommerce' => false ) );
		$this->login_form_post();
		$_POST[ Traps::HONEYPOT ]         = 'bot';
		$_POST['woocommerce-login-nonce'] = 'x';
		$this->assertSame( 'honeypot', $this->login_error_reason() );

		$_POST['user_login']                      = 'someone@example.com';
		$_POST['woocommerce-lost-password-nonce'] = 'x';
		$errors                                   = new \WP_Error();
		do_action( 'lostpassword_post', $errors, false );
		$this->assertTrue( $errors->has_errors() );
	}

	public function test_lost_password() {
		$GLOBALS['pagenow']       = 'wp-login.php';
		$_POST['user_login']      = 'someone@example.com';
		$_POST[ Traps::HONEYPOT ] = 'bot';
		$errors                   = new \WP_Error();
		do_action( 'lostpassword_post', $errors, false );
		$this->assertSame( array( 'classifence_blocked' ), $errors->get_error_codes() );

		// The same request from elsewhere (an administrator's reset link): left alone.
		$GLOBALS['pagenow'] = 'users.php';
		$errors             = new \WP_Error();
		do_action( 'lostpassword_post', $errors, false );
		$this->assertFalse( $errors->has_errors() );

		ob_start();
		do_action( 'lostpassword_form' );
		do_action( 'woocommerce_lostpassword_form' );
		$this->assertSame( 2, substr_count( (string) ob_get_clean(), 'classifence_hp' ) );
	}

	public function test_switching_a_form_off() {
		$this->settings( array( 'protect_register' => false ) );
		$_POST[ Traps::HONEYPOT ] = 'bot';
		$registration             = new \Classifence\Integrations\Registration( Plugin::instance() );
		remove_all_filters( 'registration_errors' );
		$registration->register();
		$this->assertFalse( apply_filters( 'registration_errors', new \WP_Error(), 'n', 'n@example.com' )->has_errors() );
	}

	public function test_the_forms_tab_renders() {
		$this->as_admin();
		( new ProtectionTabs( Plugin::instance()->options() ) )->register();
		$_GET['tab'] = 'forms';
		ob_start();
		( new SettingsPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		remove_all_filters( 'classifence_settings_tabs' );
		foreach ( array( '[protect_comments]', '[protect_login]', '[protect_register]', '[protect_lost_password]', '[protect_woocommerce]', '[comment_caught]', '[comment_remove_url]', 'WooCommerce is not active' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html, $needle );
		}
	}
}
