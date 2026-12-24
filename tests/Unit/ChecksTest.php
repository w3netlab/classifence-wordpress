<?php
/**
 * The local checks.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Brain\Monkey\Functions;
use Classifence\Checks\AllowlistCheck;
use Classifence\Checks\ContentCheck;
use Classifence\Checks\CountryCheck;
use Classifence\Checks\ListCheck;
use Classifence\Checks\RateLimitCheck;
use Classifence\Checks\TrapCheck;
use Classifence\Checks\TurnstileCheck;
use Classifence\Country\CountryDb;
use Classifence\Country\Resolver;
use Classifence\Options;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Protection\Traps;
use Classifence\Protection\Turnstile;

/**
 * Each check on its own, with settings given per test.
 */
class ChecksTest extends TestCase {

	/**
	 * The clock the checks read.
	 *
	 * @var int
	 */
	private $now = 1800000000;

	/**
	 * Settings with some values set.
	 *
	 * @param array<string, mixed> $values Settings.
	 * @return Options
	 */
	private function options( array $values = array() ) {
		$stored = array_merge( Options::defaults(), $values );
		Functions\when( 'get_option' )->alias(
			static function ( $name, $fallback = false ) use ( $stored, $values ) {
				if ( Options::OPTION === $name ) {
					return $stored;
				}
				if ( Options::TURNSTILE_SECRET_OPTION === $name ) {
					return isset( $values['_secret'] ) ? $values['_secret'] : '';
				}
				return $fallback;
			}
		);
		return new Options();
	}

	/**
	 * A submission.
	 *
	 * @param array<string, mixed> $fields Fields over the defaults.
	 * @return Submission
	 */
	private function submission( array $fields = array() ) {
		return new Submission(
			array_merge(
				array(
					'area'    => 'form',
					'ip'      => '203.0.113.5',
					'email'   => 'visitor@example.com',
					'name'    => 'Visitor',
					'subject' => 'Hello',
					'message' => 'A question about my order.',
				),
				$fields
			)
		);
	}

	/**
	 * The clock.
	 *
	 * @return callable
	 */
	private function clock() {
		return function () {
			return $this->now;
		};
	}

	public function test_the_allowlist_lets_listed_visitors_through() {
		$check = new AllowlistCheck(
			$this->options(
				array(
					'allowed_ips'    => "198.51.100.0/24\n2001:db8::/32",
					'allowed_emails' => "boss@example.org\n@partner.example",
				)
			)
		);
		$this->assertSame( Verdict::ALLOW, $check->inspect( $this->submission( array( 'ip' => '198.51.100.9' ) ) )->action );
		$this->assertSame( 'allowlist', $check->inspect( $this->submission( array( 'ip' => '2001:db8::1' ) ) )->reason );
		$this->assertNotNull( $check->inspect( $this->submission( array( 'email' => 'Boss@Example.org' ) ) ) );
		$this->assertNotNull( $check->inspect( $this->submission( array( 'email' => 'a@mail.partner.example' ) ) ) );
		$this->assertNull( $check->inspect( $this->submission() ) );
		$this->assertNull( $check->inspect( $this->submission( array( 'email' => 'a@notpartner.example' ) ) ) );
	}

	public function test_signed_in_users_skip_by_role() {
		Functions\when( 'user_can' )->alias(
			static function ( $user, $cap ) {
				// 1 is an editor; 3 an author, who writes posts but edits nobody else's.
				return ( 1 === $user && 'edit_others_posts' === $cap ) || ( in_array( $user, array( 1, 3 ), true ) && 'edit_posts' === $cap );
			}
		);
		$this->assertNull( ( new AllowlistCheck( $this->options() ) )->inspect( $this->submission( array( 'user_id' => 1 ) ) ), 'by default nobody signed in skips the checks' );
		$editors = new AllowlistCheck( $this->options( array( 'bypass_users' => 'editors' ) ) );
		$this->assertNotNull( $editors->inspect( $this->submission( array( 'user_id' => 1 ) ) ) );
		$this->assertNull( $editors->inspect( $this->submission( array( 'user_id' => 3 ) ) ), 'an author is not an editor' );
		$this->assertNull( $editors->inspect( $this->submission( array( 'user_id' => 2 ) ) ) );
		$this->assertNotNull( ( new AllowlistCheck( $this->options( array( 'bypass_users' => 'users' ) ) ) )->inspect( $this->submission( array( 'user_id' => 2 ) ) ) );
		$this->assertNull( ( new AllowlistCheck( $this->options( array( 'bypass_users' => 'none' ) ) ) )->inspect( $this->submission( array( 'user_id' => 1 ) ) ) );
	}

	public function test_domain_parents() {
		$this->assertSame( array( 'a.b.example.com', 'b.example.com', 'example.com' ), AllowlistCheck::domain_and_parents( 'A.B.Example.com.' ) );
		$this->assertSame( array(), AllowlistCheck::domain_and_parents( 'localhost' ) );
	}

	public function test_the_rate_limit_blocks_after_the_limit_and_for_a_while() {
		$options = $this->options(
			array(
				'rate_limit_max'           => 3,
				'rate_limit_window'        => 60,
				'rate_limit_block_minutes' => 10,
			)
		);
		$check   = new RateLimitCheck( $options, null, $this->clock() );
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->assertNull( $check->inspect( $this->submission() ), "attempt {$i}" );
		}
		$fourth = $check->inspect( $this->submission() );
		$this->assertSame( 'rate_limit', $fourth->reason );
		$this->assertSame( 'Too many attempts. Please wait a few minutes, then try again.', $fourth->message );

		// Still blocked nine minutes later, free after ten.
		$this->now += 9 * 60;
		$this->assertSame( 'rate_limit', $check->inspect( $this->submission() )->reason );
		$this->now       += 61;
		$this->transients = array_filter(
			$this->transients,
			function ( $value ) {
				return ! is_int( $value ) || $value > $this->now;
			}
		);
		$this->assertNull( $check->inspect( $this->submission() ) );

		// Another address has its own count; logins are not counted here.
		$this->assertNull( $check->inspect( $this->submission( array( 'ip' => '203.0.113.6' ) ) ) );
		$this->assertNull( $check->inspect( $this->submission( array( 'area' => 'login' ) ) ) );
	}

	public function test_the_rate_limit_counts_an_ipv6_network_as_one() {
		$check = new RateLimitCheck( $this->options( array( 'rate_limit_max' => 2 ) ), null, $this->clock() );
		$this->assertNull( $check->inspect( $this->submission( array( 'ip' => '2001:db8:1:2::1' ) ) ) );
		$this->assertNull( $check->inspect( $this->submission( array( 'ip' => '2001:db8:1:2::2' ) ) ) );
		$this->assertSame( 'rate_limit', $check->inspect( $this->submission( array( 'ip' => '2001:db8:1:2:9::3' ) ) )->reason );
		$this->assertNull( $check->inspect( $this->submission( array( 'ip' => '2001:db8:1:3::1' ) ) ), 'Another network.' );
	}

	public function test_the_rate_limit_window_restarts() {
		$check = new RateLimitCheck(
			$this->options(
				array(
					'rate_limit_max'    => 2,
					'rate_limit_window' => 60,
				)
			),
			null,
			$this->clock()
		);
		$check->inspect( $this->submission() );
		$check->inspect( $this->submission() );
		$this->now += 61;
		$this->assertNull( $check->inspect( $this->submission() ) );
		$this->assertNull( ( new RateLimitCheck( $this->options( array( 'rate_limit_enabled' => false ) ) ) )->inspect( $this->submission() ) );
	}

	public function test_traps() {
		$check = new TrapCheck( $this->options( array( 'trap_min_seconds' => 3 ) ), $this->clock() );
		$stamp = Traps::stamp( $this->now - 10 );

		$this->assertNull( $check->inspect( $this->submission() ), 'A form without the trap fields passes.' );
		$this->assertNull(
			$check->inspect(
				$this->submission(
					array(
						'tokens' => array(
							Traps::HONEYPOT  => '',
							Traps::TIMESTAMP => $stamp,
						),
					)
				)
			)
		);
		$this->assertSame( 'honeypot', $check->inspect( $this->submission( array( 'tokens' => array( Traps::HONEYPOT => 'http://spam.example' ) ) ) )->reason );
		$this->assertSame( 'too_fast', $check->inspect( $this->submission( array( 'tokens' => array( Traps::TIMESTAMP => Traps::stamp( $this->now - 1 ) ) ) ) )->reason );
		$this->assertSame( 'trap_tampered', $check->inspect( $this->submission( array( 'tokens' => array( Traps::TIMESTAMP => ( $this->now - 60 ) . '.0123456789abcdef0123' ) ) ) )->reason );
		$this->assertSame( 'trap_tampered', $check->inspect( $this->submission( array( 'tokens' => array( Traps::TIMESTAMP => 'garbage' ) ) ) )->reason );
		$this->assertNull( ( new TrapCheck( $this->options( array( 'traps_enabled' => false ) ), $this->clock() ) )->inspect( $this->submission( array( 'tokens' => array( Traps::HONEYPOT => 'x' ) ) ) ) );
	}

	public function test_logins_skip_the_time_check_but_not_the_hidden_field() {
		$check = new TrapCheck( $this->options( array( 'trap_min_seconds' => 3 ) ), $this->clock() );
		$fast  = array(
			'area'   => 'login',
			'tokens' => array( Traps::TIMESTAMP => Traps::stamp( $this->now ) ),
		);
		$this->assertNull( $check->inspect( $this->submission( $fast ) ), 'A password manager sends at once.' );
		$fast['tokens'][ Traps::HONEYPOT ] = 'bot';
		$this->assertSame( 'honeypot', $check->inspect( $this->submission( $fast ) )->reason );
	}

	public function test_trap_fields_html() {
		$html = Traps::fields( $this->now );
		$this->assertStringContainsString( 'name="classifence_hp"', $html );
		$this->assertStringContainsString( 'tabindex="-1"', $html );
		$this->assertStringContainsString( 'aria-hidden="true"', $html );
		$this->assertStringContainsString( 'value="' . Traps::stamp( $this->now ) . '"', $html );
		$this->assertSame( $this->now, Traps::read_stamp( Traps::stamp( $this->now ) ) );
	}

	/**
	 * A resolver over the fixture database.
	 *
	 * @return Resolver
	 */
	private function resolver() {
		$dir = sys_get_temp_dir() . '/classifence-checks-' . uniqid();
		\Classifence\Tests\Fixtures\Db1Bin::install( $dir );
		return new Resolver( new CountryDb( $dir ) );
	}

	public function test_country_rules() {
		$resolver = $this->resolver();
		$india    = $this->submission( array( 'ip' => '49.36.1.1' ) );
		$usa      = $this->submission( array( 'ip' => '8.8.8.8' ) );
		$unknown  = $this->submission( array( 'ip' => '10.1.1.1' ) );

		$allow_in = new CountryCheck(
			$this->options(
				array(
					'country_mode' => 'allow',
					'countries'    => array( 'IN' ),
				)
			),
			$resolver
		);
		$this->assertNull( $allow_in->inspect( $india ) );
		$verdict = $allow_in->inspect( $usa );
		$this->assertSame( 'country', $verdict->reason );
		$this->assertSame( array( 'country' => 'US' ), $verdict->details );
		$this->assertSame( 'Sorry, we do not accept this from your location.', $verdict->message );
		$this->assertNull( $allow_in->inspect( $unknown ), 'An unknown country is never blocked.' );
		$this->assertNull(
			$allow_in->inspect(
				$this->submission(
					array(
						'ip'   => '8.8.8.8',
						'area' => 'login',
					)
				)
			),
			'Login is not in the default areas.'
		);

		$block_in = new CountryCheck(
			$this->options(
				array(
					'country_mode' => 'block',
					'countries'    => array( 'IN' ),
				)
			),
			$resolver
		);
		$this->assertSame( 'country', $block_in->inspect( $india )->reason );
		$this->assertNull( $block_in->inspect( $usa ) );

		$this->assertNull( ( new CountryCheck( $this->options( array( 'countries' => array( 'IN' ) ) ), $resolver ) )->inspect( $usa ), 'Off.' );
		$this->assertNull( ( new CountryCheck( $this->options( array( 'country_mode' => 'allow' ) ), $resolver ) )->inspect( $usa ), 'No country chosen.' );
	}

	public function test_block_lists_and_email_rules() {
		$check = new ListCheck(
			$this->options(
				array(
					'blocked_ips'     => '192.0.2.0/24',
					'blocked_domains' => 'spam.example',
					'blocked_emails'  => "bad@example.com\n@evil.example",
				)
			)
		);
		$this->assertSame( 'blocked_ip', $check->inspect( $this->submission( array( 'ip' => '192.0.2.77' ) ) )->reason );
		$this->assertSame( 'blocked_domain', $check->inspect( $this->submission( array( 'email' => 'x@mail.spam.example' ) ) )->reason );
		$this->assertSame( 'blocked_email', $check->inspect( $this->submission( array( 'email' => 'BAD@example.com' ) ) )->reason );
		$this->assertSame( 'blocked_email', $check->inspect( $this->submission( array( 'email' => 'anyone@evil.example' ) ) )->reason );
		$this->assertNull( $check->inspect( $this->submission() ) );
		$this->assertNull( $check->inspect( $this->submission( array( 'email' => '' ) ) ) );
		$this->assertNull( $check->inspect( $this->submission( array( 'email' => 'name+tag@example.com' ) ) ), 'Plus-addresses are allowed by default.' );

		$strict = new ListCheck(
			$this->options(
				array(
					'block_plus_alias'       => true,
					'block_suspicious_gmail' => true,
				)
			)
		);
		$this->assertSame( 'plus_alias', $strict->inspect( $this->submission( array( 'email' => 'name+tag@example.com' ) ) )->reason );
		$this->assertSame( 'suspicious_gmail', $strict->inspect( $this->submission( array( 'email' => 'q.x.z.k.j.w@gmail.com' ) ) )->reason );
		$this->assertNull( $strict->inspect( $this->submission( array( 'email' => 'john.smith@gmail.com' ) ) ) );
	}

	public function test_suspicious_gmail_names() {
		$this->assertTrue( ListCheck::suspicious_gmail( 'q.x.z.k.j.w' ) );
		$this->assertFalse( ListCheck::suspicious_gmail( 'mary.ann.de.silva' ), 'Four parts of real names.' );
		$this->assertFalse( ListCheck::suspicious_gmail( 'john.smith' ), 'Few dots are never judged.' );
		$this->assertGreaterThan( 9, ListCheck::frequency_deviation( 'qxzkjw' ) );
	}

	public function test_blocked_words_and_links() {
		$check = new ContentCheck(
			$this->options(
				array(
					'blocked_keywords' => "Crypto Investment\nSEO services",
					'max_links'        => 2,
				)
			)
		);
		$this->assertSame( 'blocked_keyword', $check->inspect( $this->submission( array( 'message' => 'Best seo SERVICES here' ) ) )->reason );
		$this->assertSame( 'blocked_keyword', $check->inspect( $this->submission( array( 'subject' => 'crypto investment' ) ) )->reason );
		$this->assertSame( 'too_many_links', $check->inspect( $this->submission( array( 'message' => 'https://a.example http://b.example www.c.example' ) ) )->reason );
		$this->assertNull( $check->inspect( $this->submission( array( 'message' => 'See https://a.example and https://b.example' ) ) ) );
		$this->assertNull( $check->inspect( $this->submission() ) );
		$this->assertSame( 3, ContentCheck::count_links( '<a href="https://x.example">x</a> http://y.example www.z.example' ) );
	}

	/**
	 * Turnstile with keys set, and Cloudflare answering $body.
	 *
	 * @param string $body     Cloudflare's answer, or '' for no connection.
	 * @param array  $captured Filled with the request sent.
	 * @return TurnstileCheck
	 */
	private function turnstile_check( $body, array &$captured = array() ) {
		$options = $this->options(
			array(
				'turnstile_site_key' => '0x4AAAAAAAfixture',
				'_secret'            => '0x4AAAAAAAsecret-fixture',
			)
		);
		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( $body, &$captured ) {
				$captured = array(
					'url'  => $url,
					'args' => $args,
				);
				return '' === $body ? new \WP_Error( 'http_request_failed', 'timeout' ) : array( 'body' => $body );
			}
		);
		return new TurnstileCheck( $options, new Turnstile( $options ) );
	}

	public function test_turnstile() {
		$sent  = array();
		$token = array( 'tokens' => array( Turnstile::TOKEN => 'token-fixture' ) );
		$this->assertNull( $this->turnstile_check( '{"success":true}', $sent )->inspect( $this->submission( $token ) ) );
		$this->assertSame( Turnstile::VERIFY_URL, $sent['url'] );
		$this->assertSame( '0x4AAAAAAAsecret-fixture', $sent['args']['body']['secret'] );
		$this->assertSame( 'token-fixture', $sent['args']['body']['response'] );
		$this->assertSame( '203.0.113.5', $sent['args']['body']['remoteip'] );

		$failed = $this->turnstile_check( '{"success":false,"error-codes":["invalid-input-response"]}' )->inspect( $this->submission( $token ) );
		$this->assertSame( 'turnstile_failed', $failed->reason );
		$this->assertSame( array( 'codes' => array( 'invalid-input-response' ) ), $failed->details );

		$this->assertSame( 'turnstile_missing', $this->turnstile_check( '{"success":true}' )->inspect( $this->submission() )->reason );
		$this->assertNull( $this->turnstile_check( '' )->inspect( $this->submission( $token ) ), 'Cloudflare unreachable: let through.' );
		$this->assertNull( $this->turnstile_check( 'not json' )->inspect( $this->submission( $token ) ) );
		$this->assertNull( $this->turnstile_check( '{"success":false,"error-codes":["internal-error"]}' )->inspect( $this->submission( $token ) ), 'Cloudflare\'s own failure: let through.' );
		$this->assertSame( 'turnstile_failed', $this->turnstile_check( '{"success":false,"error-codes":["timeout-or-duplicate"]}' )->inspect( $this->submission( $token ) )->reason, 'A token works once.' );
		$this->assertSame( 'turnstile_missing', $this->turnstile_check( '{"success":false}' )->inspect( $this->submission( array( 'area' => 'login' ) ) )->reason, 'Login is in the default areas.' );
	}

	public function test_turnstile_is_off_without_both_keys() {
		$options = $this->options( array( 'turnstile_site_key' => '0x4AAAAAAAfixture' ) );
		Functions\expect( 'wp_remote_post' )->never();
		$this->assertNull( ( new TurnstileCheck( $options, new Turnstile( $options ) ) )->inspect( $this->submission() ) );
		$this->assertSame( 'settings-test', Turnstile::action_name( 'Settings Test' ) );
		$this->assertSame( 32, strlen( Turnstile::action_name( str_repeat( 'a', 50 ) ) ) );
	}

	public function test_new_settings_are_checked() {
		$clean = Options::sanitize_fields(
			array(
				'countries'          => array( 'in', 'US', 'XX', 'IN', 7 ),
				'country_areas'      => array( 'form', 'nonsense', 'login' ),
				'blocked_domains'    => "@Spam.Example\nnot a domain\n.mail.example.org",
				'blocked_emails'     => "Bad@Example.com\n@Evil.Example\nnope",
				'blocked_keywords'   => "  Buy now \n\nbuy NOW\n<b>casino</b>",
				'country_mode'       => 'everything',
				'turnstile_size'     => 'huge',
				'max_links'          => '-5',
				'msg_country'        => '<script>x</script>Not here',
				'turnstile_site_key' => 'bad key!',
			),
			array( 'countries', 'country_areas', 'blocked_domains', 'blocked_emails', 'blocked_keywords', 'country_mode', 'turnstile_size', 'max_links', 'msg_country', 'turnstile_site_key' )
		);
		$this->assertSame( array( 'IN', 'US' ), $clean['countries'] );
		$this->assertSame( array( 'login', 'form' ), $clean['country_areas'] );
		$this->assertSame( "spam.example\nmail.example.org", $clean['blocked_domains'] );
		$this->assertSame( "bad@example.com\n@evil.example", $clean['blocked_emails'] );
		$this->assertSame( "Buy now\ncasino", $clean['blocked_keywords'] );
		$this->assertSame( 'off', $clean['country_mode'] );
		$this->assertSame( 'flexible', $clean['turnstile_size'] );
		$this->assertSame( 0, $clean['max_links'] );
		$this->assertSame( 'xNot here', $clean['msg_country'] );
		$this->assertSame( '', $clean['turnstile_site_key'] );
	}
}
