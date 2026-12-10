<?php
/**
 * Test a submission.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Api\Client;
use Classifence\Areas;
use Classifence\Checks\AllowlistCheck;
use Classifence\Checks\ClassifenceCheck;
use Classifence\Checks\ContentCheck;
use Classifence\Checks\CountryCheck;
use Classifence\Checks\DirectPostCheck;
use Classifence\Checks\ListCheck;
use Classifence\Country\Countries;
use Classifence\Country\CountryDb;
use Classifence\Country\Resolver;
use Classifence\Log\Reasons;
use Classifence\Options;
use Classifence\Pipeline\Check;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Plugin;
use Classifence\Routing\Profiles;
use Classifence\Routing\Router;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Tools: "Test a submission". Runs a made-up submission through
 * the checks, in the order visitors meet them, and shows what each decided
 * and what the visitor would be told. Nothing is logged or counted, and the
 * checks that only make sense for a real visitor (rate limit, bot traps,
 * Turnstile) are left out. Classifence's own check runs only when asked,
 * as it uses the plan's quota.
 */
class Tester {

	const RESULT_TRANSIENT = 'classifence_test_result_';

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * The API client for Classifence's check; null without a key.
	 *
	 * @var Client|null
	 */
	private $client;

	/**
	 * Create the tester.
	 *
	 * @param Options     $options The settings.
	 * @param Client|null $client  The API client; null to use the site's key.
	 */
	public function __construct( Options $options, $client = null ) {
		$this->options = $options;
		$this->client  = null !== $client ? $client : ( '' === $options->api_key() ? null : new Client( $options->api_key() ) );
	}

	/**
	 * Register with WordPress.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_classifence_test_submission', array( $this, 'handle_test' ) );
	}

	/**
	 * The protection setting for a place, when one switches it off.
	 *
	 * @param string $area The area.
	 * @return string
	 */
	private static function protect_field( $area ) {
		$fields = array(
			Areas::COMMENT       => 'protect_comments',
			Areas::LOGIN         => 'protect_login',
			Areas::REGISTER      => 'protect_register',
			Areas::LOST_PASSWORD => 'protect_lost_password',
		);
		return isset( $fields[ $area ] ) ? $fields[ $area ] : '';
	}

	/**
	 * Run a test.
	 *
	 * @param array<string, string> $input area, email, name, subject, message, ip.
	 * @param bool                  $ask   Whether to ask Classifence too (uses quota).
	 * @return array{outcome: string, reason: string, message: string, steps: array<int, array{name: string, state: string, text: string}>, notes: string[], routing: array<string, string>, profile: string}
	 */
	public function run( array $input, $ask ) {
		$submission = new Submission(
			array(
				'area'        => isset( $input['area'] ) ? $input['area'] : Areas::FORM,
				'integration' => 'custom',
				'form_id'     => 'test',
				'ip'          => isset( $input['ip'] ) ? $input['ip'] : '',
				'email'       => isset( $input['email'] ) ? $input['email'] : '',
				'name'        => isset( $input['name'] ) ? $input['name'] : '',
				'subject'     => isset( $input['subject'] ) ? $input['subject'] : '',
				'message'     => isset( $input['message'] ) ? $input['message'] : '',
				'test'        => true,
			)
		);
		$result     = array(
			'outcome' => 'allowed',
			'reason'  => '',
			'message' => '',
			'steps'   => array(),
			'notes'   => array(),
			'routing' => array(),
			'profile' => '',
		);

		$field = self::protect_field( $submission->area );
		if ( '' !== $field && ! $this->options->get( $field ) ) {
			$result['notes'][] = __( 'This place is not protected (Protection, Forms): real submissions from it are not checked at all.', 'classifence' );
		}
		if ( $this->options->monitor_mode() ) {
			$result['notes'][] = __( 'Monitor mode is on: a real visitor would be let through, and the activity log would show what was decided.', 'classifence' );
		}

		$skipped = __( 'Left out of a test: it needs a real visitor.', 'classifence' );
		$steps   = array(
			array( __( 'Your allowlists', 'classifence' ), new AllowlistCheck( $this->options ) ),
			array( __( 'Rate limit', 'classifence' ), $skipped ),
			array( __( 'Bot traps', 'classifence' ), $skipped ),
			array( __( 'Country rule', 'classifence' ), new CountryCheck( $this->options, $this->resolver( $ask ) ) ),
			array( __( 'Your block lists and email rules', 'classifence' ), new ListCheck( $this->options ) ),
			array( __( 'Links and blocked words', 'classifence' ), new ContentCheck( $this->options ) ),
			array( __( 'Cloudflare Turnstile', 'classifence' ), $skipped ),
		);
		// Checks other plugins added with the classifence_checks filter.
		foreach ( (array) apply_filters( 'classifence_checks', array() ) as $check ) {
			if ( $check instanceof Check && ! in_array( $check->id(), array( 'allowlist', 'rate_limit', 'traps', 'country', 'lists', 'content', 'turnstile', 'classifence', DirectPostCheck::ID ), true ) ) {
				$steps[] = array( $check->id(), $check );
			}
		}

		$decided = false;
		foreach ( $steps as $step ) {
			if ( $decided ) {
				$result['steps'][] = self::step( $step[0], 'skip', __( 'Not reached.', 'classifence' ) );
				continue;
			}
			if ( ! $step[1] instanceof Check ) {
				$result['steps'][] = self::step( $step[0], 'skip', (string) $step[1] );
				continue;
			}
			try {
				$verdict = $step[1]->inspect( $submission );
			} catch ( \Throwable $e ) {
				$verdict = null;
			}
			$decided = $this->apply( $result, $step[0], $step[1]->id(), $submission, $verdict );
		}

		$name = __( 'Classifence: disposable email and AI spam', 'classifence' );
		if ( $decided ) {
			$result['steps'][] = self::step( $name, 'skip', __( 'Not reached: the checks on your site decided first, so nothing would be sent to Classifence.', 'classifence' ) );
		} elseif ( ! $ask ) {
			$result['steps'][] = self::step( $name, 'skip', null === $this->client ? __( 'Off: no Classifence key.', 'classifence' ) : __( 'Not asked: tick "Also ask Classifence" to include it.', 'classifence' ) );
		} else {
			$this->ask( $result, $name, $submission );
		}
		return $result;
	}

	/**
	 * The country resolver: the site's own database, and the API only when
	 * the test may use the plan.
	 *
	 * @param bool $ask Whether the test may call Classifence.
	 * @return Resolver
	 */
	private function resolver( $ask ) {
		return new Resolver( new CountryDb( CountryDb::default_dir() ), $ask ? $this->client : null );
	}

	/**
	 * Add a local check's decision to the result.
	 *
	 * @param array{outcome: string, reason: string, message: string, steps: array<int, array{name: string, state: string, text: string}>, notes: string[], routing: array<string, string>, profile: string} $result     The result so far.
	 * @param string                                                                                                                                                                                         $name       The step's name.
	 * @param string                                                                                                                                                                                         $id         The check's ID.
	 * @param Submission                                                                                                                                                                                     $submission The test.
	 * @param Verdict|null                                                                                                                                                                                   $verdict    What the check decided.
	 * @return bool Whether it decided (later checks are not reached).
	 */
	private function apply( array &$result, $name, $id, Submission $submission, $verdict ) {
		if ( ! $verdict instanceof Verdict ) {
			$text = __( 'Passed.', 'classifence' );
			if ( 'country' === $id ) {
				$text = $this->country_text( $submission->ip );
			}
			$result['steps'][] = self::step( $name, 'pass', $text );
			return false;
		}
		if ( ! $verdict->stops() ) {
			$result['steps'][] = self::step( $name, 'allow', __( 'Allowed: later checks are skipped.', 'classifence' ) );
			$result['reason']  = $verdict->reason;
			return true;
		}
		$result['steps'][] = self::step( $name, 'stop', Reasons::label( $verdict->reason ) );
		$result['outcome'] = $verdict->action;
		$result['reason']  = $verdict->reason;
		$result['message'] = $verdict->message;
		return true;
	}

	/**
	 * The country of the address, in words, for a step that passed.
	 *
	 * @param string $ip The address.
	 * @return string
	 */
	private function country_text( $ip ) {
		if ( 'off' === $this->options->get( 'country_mode' ) ) {
			return __( 'Off.', 'classifence' );
		}
		if ( '' === $ip ) {
			return __( 'Passed: no address given.', 'classifence' );
		}
		$db = new CountryDb( CountryDb::default_dir() );
		if ( ! $db->available() ) {
			return __( 'Passed: the country database is not downloaded yet, and unknown countries are accepted.', 'classifence' );
		}
		$code  = (string) $db->lookup( $ip );
		$names = Countries::all();
		if ( '' === $code ) {
			return __( 'Passed: the address\'s country is unknown, and unknown countries are accepted.', 'classifence' );
		}
		/* translators: %s: a country. */
		return sprintf( __( 'Passed: %s is accepted.', 'classifence' ), isset( $names[ $code ] ) ? $names[ $code ] : $code );
	}

	/**
	 * Ask Classifence, and add what it found to the result.
	 *
	 * @param array{outcome: string, reason: string, message: string, steps: array<int, array{name: string, state: string, text: string}>, notes: string[], routing: array<string, string>, profile: string} $result     The result so far.
	 * @param string                                                                                                                                                                                         $name       The step's name.
	 * @param Submission                                                                                                                                                                                     $submission The test.
	 * @return void
	 */
	private function ask( array &$result, $name, Submission $submission ) {
		if ( null === $this->client ) {
			$result['steps'][] = self::step( $name, 'skip', __( 'Off: no Classifence key.', 'classifence' ) );
			return;
		}
		$check = new ClassifenceCheck( $this->options, $this->client );
		$body  = $check->request( $submission );
		if ( null === $body ) {
			$result['steps'][] = self::step( $name, 'skip', __( 'Nothing to ask: no check is switched on for this place (AI and email), or the email and message are empty.', 'classifence' ) );
			return;
		}
		$response          = $check->analyze( $body );
		$used              = $check->profile_used();
		$result['profile'] = Profiles::label( $used['id'] );
		if ( '' !== $used['missing'] ) {
			/* translators: 1: a profile's name, 2: Default. */
			$result['profile'] = sprintf( __( '%2$s (the form\'s profile, %1$s, is no longer in your account or plan)', 'classifence' ), Profiles::label( $used['missing'] ), Profiles::label( Profiles::DEFAULT_ID ) );
		}
		if ( ! $response->ok() ) {
			/* translators: %s: what went wrong. */
			$result['steps'][] = self::step( $name, 'skip', sprintf( __( 'Could not ask: %s A real visitor would be let through.', 'classifence' ), SettingsPage::error_text( $response->error_code(), $response->error_message() ) ) );
			return;
		}
		Router::forget();
		$verdict = $check->verdict( $submission, $body, $response );
		$routed  = Router::current();
		Router::forget();
		if ( $verdict instanceof Verdict ) {
			$this->apply( $result, $name, 'classifence', $submission, $verdict );
		} else {
			$found = array();
			if ( isset( $body['features']['disposable_email'] ) ) {
				$found[] = __( 'the email is not disposable', 'classifence' );
			}
			if ( isset( $body['features']['spam_detection'] ) ) {
				$found[] = __( 'the message is not spam', 'classifence' );
			}
			/* translators: %s: what Classifence found, such as "the email is not disposable". */
			$result['steps'][] = self::step( $name, 'pass', sprintf( __( 'Passed: %s.', 'classifence' ), implode( ', ', $found ) ) );
		}
		if ( null !== $routed ) {
			$router = new Router( $this->options );
			// As a real notification would be routed, from the form's own (here: no) recipients.
			Router::remember( $routed['team'], $routed['urgent'], $routed['language'], '', $routed['profile'] );
			$result['routing'] = array(
				'team'     => '' !== $routed['team'] ? ucwords( str_replace( '_', ' ', $routed['team'] ) ) : __( 'No team', 'classifence' ),
				'urgent'   => $routed['urgent'] ? __( 'Yes', 'classifence' ) : __( 'No', 'classifence' ),
				'language' => strtoupper( $routed['language'] ),
				'to'       => implode( ', ', $router->route( array() ) ),
				'subject'  => $router->tag( '' !== $submission->subject ? $submission->subject : __( 'New message', 'classifence' ) ),
			);
			Router::forget();
		}
	}

	/**
	 * A step of the result.
	 *
	 * @param string $name  The check.
	 * @param string $state pass, allow, stop or skip.
	 * @param string $text  What happened.
	 * @return array{name: string, state: string, text: string}
	 */
	private static function step( $name, $state, $text ) {
		return array(
			'name'  => (string) $name,
			'state' => $state,
			'text'  => (string) $text,
		);
	}

	/**
	 * The card on the Tools tab: the form, and the last result.
	 *
	 * @return void
	 */
	public function render() {
		$saved = get_transient( self::RESULT_TRANSIENT . get_current_user_id() );
		$saved = is_array( $saved ) ? $saved : array();
		if ( array() !== $saved ) {
			delete_transient( self::RESULT_TRANSIENT . get_current_user_id() );
		}
		$input = isset( $saved['input'] ) && is_array( $saved['input'] ) ? $saved['input'] : array();
		$value = static function ( $key, $fallback = '' ) use ( $input ) {
			return isset( $input[ $key ] ) ? (string) $input[ $key ] : $fallback;
		};

		echo '<div class="classifence-card cf-card cf-tester" id="cf-test"><h2 class="cf-card-title">' . esc_html__( 'Test a submission', 'classifence' ) . '</h2>';
		echo '<p class="cf-card-note">' . esc_html__( 'Type what a visitor might send and see what each check decides and what they would be told. Nothing is logged or counted. Rate limit, bot traps and Turnstile need a real visitor and are left out.', 'classifence' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'classifence_test_submission' );
		echo '<input type="hidden" name="action" value="classifence_test_submission">';
		echo '<div class="cf-tester-grid">';
		echo '<p><label for="cf-test-area">' . esc_html__( 'Where', 'classifence' ) . '</label><br><select id="cf-test-area" name="test[area]">';
		foreach ( Areas::all() as $slug => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $slug ), selected( $value( 'area', Areas::FORM ), $slug, false ), esc_html( $label ) );
		}
		echo '</select></p>';
		printf( '<p><label for="cf-test-ip">%1$s</label><br><input type="text" id="cf-test-ip" name="test[ip]" class="regular-text" value="%2$s" placeholder="203.0.113.10"></p>', esc_html__( 'IP address (optional)', 'classifence' ), esc_attr( $value( 'ip' ) ) );
		printf( '<p><label for="cf-test-email">%1$s</label><br><input type="text" id="cf-test-email" name="test[email]" class="regular-text" value="%2$s" placeholder="someone@example.com"></p>', esc_html__( 'Email', 'classifence' ), esc_attr( $value( 'email' ) ) );
		printf( '<p><label for="cf-test-name">%1$s</label><br><input type="text" id="cf-test-name" name="test[name]" class="regular-text" value="%2$s"></p>', esc_html__( 'Name', 'classifence' ), esc_attr( $value( 'name' ) ) );
		echo '</div>';
		printf( '<p><label for="cf-test-subject">%1$s</label><br><input type="text" id="cf-test-subject" name="test[subject]" class="large-text" value="%2$s"></p>', esc_html__( 'Subject', 'classifence' ), esc_attr( $value( 'subject' ) ) );
		printf( '<p><label for="cf-test-message">%1$s</label><br><textarea id="cf-test-message" name="test[message]" class="large-text" rows="5">%2$s</textarea></p>', esc_html__( 'Message', 'classifence' ), esc_textarea( $value( 'message' ) ) );
		printf(
			'<p><label class="cf-switch-label"><input type="checkbox" class="cf-switch" role="switch" name="test_ask" value="1"%1$s%2$s> <span>%3$s</span></label></p>',
			checked( ! empty( $saved['ask'] ), true, false ),
			disabled( null === $this->client, true, false ),
			esc_html__( 'Also ask Classifence: disposable email and AI spam (uses one check of your plan)', 'classifence' )
		);
		submit_button( __( 'Run the test', 'classifence' ), 'primary', 'submit', false );
		echo '</form>';
		if ( isset( $saved['result'] ) && is_array( $saved['result'] ) ) {
			self::render_result( $saved['result'] );
		}
		echo '</div>';
	}

	/**
	 * A test's result.
	 *
	 * @param array<string, mixed> $result As run() returns it.
	 * @return void
	 */
	public static function render_result( array $result ) {
		$outcomes = array(
			'allowed'      => array( 'ok', __( 'Let through', 'classifence' ) ),
			Verdict::BLOCK => array( 'stop', __( 'Refused', 'classifence' ) ),
			Verdict::SPAM  => array( 'stop', __( 'Marked as spam', 'classifence' ) ),
			Verdict::HOLD  => array( 'stop', __( 'Held for review', 'classifence' ) ),
		);
		$outcome  = isset( $outcomes[ $result['outcome'] ] ) ? $outcomes[ $result['outcome'] ] : $outcomes['allowed'];
		echo '<div class="cf-test-result" role="status">';
		printf( '<p class="cf-test-outcome is-%1$s">%2$s</p>', esc_attr( $outcome[0] ), esc_html( $outcome[1] ) );
		if ( '' !== (string) $result['message'] ) {
			echo '<p class="cf-test-message"><span>' . esc_html__( 'The visitor would see:', 'classifence' ) . '</span> ' . esc_html( (string) $result['message'] ) . '</p>';
		}
		if ( ! empty( $result['profile'] ) ) {
			echo '<p class="cf-test-message"><span>' . esc_html__( 'Profile used:', 'classifence' ) . '</span> ' . esc_html( (string) $result['profile'] ) . '</p>';
		}
		echo '<ol class="cf-test-steps">';
		foreach ( (array) $result['steps'] as $step ) {
			printf( '<li class="is-%1$s"><strong>%2$s</strong> <span>%3$s</span></li>', esc_attr( (string) $step['state'] ), esc_html( (string) $step['name'] ), esc_html( (string) $step['text'] ) );
		}
		echo '</ol>';
		if ( ! empty( $result['routing'] ) ) {
			$routing = $result['routing'];
			echo '<h3 class="cf-subhead">' . esc_html__( 'Smart routing', 'classifence' ) . '</h3><dl class="cf-drawer-fields">';
			$rows = array(
				__( 'Team', 'classifence' )     => $routing['team'],
				__( 'Urgent', 'classifence' )   => $routing['urgent'],
				__( 'Language', 'classifence' ) => $routing['language'],
				__( 'Sent to', 'classifence' )  => '' !== $routing['to'] ? $routing['to'] : __( 'the form\'s own recipients (no rule for this team)', 'classifence' ),
				__( 'Subject', 'classifence' )  => $routing['subject'],
			);
			foreach ( $rows as $label => $text ) {
				if ( '' !== (string) $text ) {
					printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html( $label ), esc_html( (string) $text ) );
				}
			}
			echo '</dl>';
		}
		foreach ( (array) $result['notes'] as $note ) {
			echo '<p class="classifence-hint">' . esc_html( (string) $note ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Form handler: run the test and show it on the Tools tab.
	 *
	 * @return void
	 */
	public function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage Classifence.', 'classifence' ), 403 );
		}
		check_admin_referer( 'classifence_test_submission' );
		$raw   = isset( $_POST['test'] ) && is_array( $_POST['test'] ) ? wp_unslash( $_POST['test'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized just below.
		$input = array();
		foreach ( array( 'area', 'ip', 'email', 'name', 'subject' ) as $key ) {
			$input[ $key ] = isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ? sanitize_text_field( $raw[ $key ] ) : '';
		}
		$input['message'] = isset( $raw['message'] ) && is_string( $raw['message'] ) ? sanitize_textarea_field( $raw['message'] ) : '';
		$input['area']    = isset( Areas::all()[ $input['area'] ] ) ? $input['area'] : Areas::FORM;
		$input['ip']      = false !== filter_var( $input['ip'], FILTER_VALIDATE_IP ) ? $input['ip'] : '';
		$ask              = ! empty( $_POST['test_ask'] );
		set_transient(
			self::RESULT_TRANSIENT . get_current_user_id(),
			array(
				'input'  => $input,
				'ask'    => $ask,
				'result' => $this->run( $input, $ask ),
			),
			10 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( SettingsPage::url( 'tools' ) . '#cf-test' );
		exit;
	}
}
