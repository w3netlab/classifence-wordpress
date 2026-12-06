<?php
/**
 * Classifence's own checks: disposable email and AI spam.
 *
 * @package Classifence
 */

namespace Classifence\Checks;

use Classifence\Api\Client;
use Classifence\Api\Response;
use Classifence\Areas;
use Classifence\Connection;
use Classifence\Messages;
use Classifence\Options;
use Classifence\Pipeline\Check;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Routing\Router;
use Classifence\Stats\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * Last in line, after every local check has passed, so bots the traps catch
 * never use the plan's quota. One POST /v1/analyze request with only the
 * parts switched on for the area: disposable_email (and its DNS check),
 * spam_detection, and for smart routing ticket_classification and
 * language_detection, with the form's Custom profile if one is set. If the
 * API cannot answer (no key, a timeout, quota or rate limit, an error), the
 * submission passes and the problem is recorded for the settings page.
 */
class ClassifenceCheck implements Check {

	/**
	 * Most characters of a message sent; the API trims to the plan's limit anyway.
	 */
	const MAX_MESSAGE_CHARS = 20000;

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * The API client, or null without a key.
	 *
	 * @var Client|null
	 */
	private $client;

	/**
	 * Create the check.
	 *
	 * @param Options     $options The settings.
	 * @param Client|null $client  The API client; null without a key.
	 */
	public function __construct( Options $options, $client ) {
		$this->options = $options;
		$this->client  = $client;
	}

	/**
	 * The check's ID.
	 *
	 * @return string
	 */
	public function id() {
		return 'classifence';
	}

	/**
	 * Ask Classifence.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return Verdict|null
	 */
	public function inspect( Submission $submission ) {
		if ( null === $this->client ) {
			return null;
		}
		$body = $this->request( $submission );
		if ( null === $body ) {
			return null;
		}
		$response = $this->client->analyze( $body );
		if ( ! $response->ok() ) {
			Connection::record_issue( $response->error_code(), $response->error_message() );
			return null;
		}
		return $this->verdict( $submission, $body, $response );
	}

	/**
	 * The request for a submission, or null when nothing is to be asked.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return array<string, mixed>|null
	 */
	public function request( Submission $submission ) {
		$area = $submission->area;
		// Never login or lost password, whatever the settings hold.
		if ( ! in_array( $area, Areas::cloud_slugs(), true ) ) {
			return null;
		}
		$email      = is_email( $submission->email ) ? $submission->email : '';
		$text       = trim( $submission->message );
		$disposable = '' !== $email && $this->options->get( 'cloud_disposable' ) && in_array( $area, $this->options->strings( 'cloud_disposable_areas' ), true );
		$spam       = '' !== $text && $this->options->get( 'cloud_spam' ) && in_array( $area, $this->options->strings( 'cloud_spam_areas' ), true );
		$routing    = '' !== $text && Areas::FORM === $area && ( $this->options->get( 'routing_enabled' ) || $this->options->get( 'subject_tags' ) );
		if ( ! $disposable && ! $spam && ! $routing ) {
			return null;
		}
		$body = array( 'features' => array() );
		if ( $disposable ) {
			$body['email']                        = $email;
			$body['features']['disposable_email'] = true;
			if ( $this->options->get( 'cloud_check_dns' ) ) {
				$body['options'] = array( 'check_dns' => true );
			}
		}
		if ( $spam || $routing ) {
			$message = array( 'text' => mb_substr( $text, 0, self::MAX_MESSAGE_CHARS ) );
			if ( '' !== trim( $submission->subject ) ) {
				$message['subject'] = mb_substr( trim( $submission->subject ), 0, 300 );
			}
			$body['message']                    = $message;
			$body['features']['spam_detection'] = true;
			if ( $routing ) {
				$body['features']['ticket_classification'] = true;
				$body['features']['language_detection']    = true;
			}
			$profile = $this->profile_for( $submission );
			if ( '' !== $profile ) {
				$body['profile'] = $profile;
			}
		}
		return $body;
	}

	/**
	 * The Custom profile for a form: its own line, its plugin's * line, or the
	 * default; empty for the key's own profile.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return string
	 */
	public function profile_for( Submission $submission ) {
		$wanted = array( $submission->integration . ':' . $submission->form_id, $submission->integration . ':*' );
		$found  = array();
		foreach ( $this->options->list_of( 'form_profiles' ) as $line ) {
			$parts = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( 2 === count( $parts ) ) {
				$found[ $parts[0] ] = $parts[1];
			}
		}
		foreach ( $wanted as $key ) {
			if ( isset( $found[ $key ] ) ) {
				return $found[ $key ];
			}
		}
		return (string) $this->options->get( 'profile_default' );
	}

	/**
	 * The decision from the API's answer; remembers the analysis for routing.
	 *
	 * @param Submission           $submission What the visitor sent.
	 * @param array<string, mixed> $body       The request.
	 * @param Response             $response   The answer.
	 * @return Verdict|null
	 */
	public function verdict( Submission $submission, array $body, Response $response ) {
		$data       = $response->data();
		$request_id = $response->request_id();
		$this->record_component_issues( $data );

		$disposable = self::component( $data, 'disposable_email' );
		if ( null !== $disposable ) {
			$verdict = isset( $disposable['verdict'] ) ? (string) $disposable['verdict'] : '';
			if ( ! empty( $disposable['disposable'] ) || 'undeliverable' === $verdict ) {
				return Verdict::block(
					'undeliverable' === $verdict ? 'undeliverable_email' : 'disposable_email',
					Messages::get( $this->options, 'undeliverable' === $verdict ? Messages::UNDELIVERABLE : Messages::DISPOSABLE ),
					array(
						'domain'     => isset( $disposable['domain'] ) ? (string) $disposable['domain'] : '',
						'request_id' => $request_id,
					)
				);
			}
		}

		$spam     = self::component( $data, 'spam' );
		$spam_on  = $this->options->get( 'cloud_spam' ) && in_array( $submission->area, $this->options->strings( 'cloud_spam_areas' ), true );
		$is_spam  = null !== $spam && isset( $spam['is_spam'] ) && 1 === (int) $spam['is_spam'];
		$ticket   = self::component( $data, 'ticket' );
		$language = self::component( $data, 'language' );
		$code     = null !== $language && isset( $language['code'] ) ? (string) $language['code'] : '';
		$team     = null !== $ticket && isset( $ticket['team'] ) && is_string( $ticket['team'] ) ? $ticket['team'] : '';
		$urgent   = null !== $ticket && ! empty( $ticket['urgent'] );
		$routed   = isset( $body['features']['ticket_classification'] );
		if ( $is_spam && $spam_on ) {
			return new Verdict(
				Verdict::SPAM,
				'ai_spam',
				Messages::get( $this->options, Messages::BLOCKED ),
				array(
					'signals'    => isset( $spam['signals'] ) && is_array( $spam['signals'] ) ? $spam['signals'] : array(),
					'request_id' => $request_id,
				)
			);
		}
		if ( $routed && ! $is_spam ) {
			Router::remember( $team, $urgent, $code, $submission->email );
			if ( $submission->test ) {
				return null;
			}
			// For the Dashboard: which teams and languages messages are for.
			Stats::dimension( 'team', '' !== $team ? $team : 'none' );
			if ( '' !== $code && 'und' !== $code ) {
				Stats::dimension( 'language', $code );
			}
		}
		return null;
	}

	/**
	 * A component's data when its status is ok, else null.
	 *
	 * @param array<string, mixed> $data The answer.
	 * @param string               $name The component.
	 * @return array<string, mixed>|null
	 */
	private static function component( array $data, $name ) {
		if ( ! isset( $data[ $name ] ) || ! is_array( $data[ $name ] ) ) {
			return null;
		}
		$component = $data[ $name ];
		if ( ! isset( $component['status'] ) || 'ok' !== $component['status'] || ! isset( $component['data'] ) || ! is_array( $component['data'] ) ) {
			return null;
		}
		return $component['data'];
	}

	/**
	 * Record a component the plan does not cover, or one that failed with a
	 * quota or plan error, for the settings page.
	 *
	 * @param array<string, mixed> $data The answer.
	 * @return void
	 */
	private function record_component_issues( array $data ) {
		foreach ( array( 'disposable_email', 'spam', 'ticket', 'language', 'custom' ) as $name ) {
			$component = isset( $data[ $name ] ) && is_array( $data[ $name ] ) ? $data[ $name ] : array();
			if ( isset( $component['skip_reason'] ) && 'plan_required' === $component['skip_reason'] ) {
				Connection::record_issue( 'plan_required', 'The chosen Custom profile needs a paid Messages plan; the Default profile was used.' );
			}
			if ( isset( $component['status'] ) && 'error' === $component['status'] && isset( $component['error']['code'] ) ) {
				Connection::record_issue( (string) $component['error']['code'], isset( $component['error']['message'] ) ? (string) $component['error']['message'] : '' );
			}
		}
	}
}
