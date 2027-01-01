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
use Classifence\Routing\Profiles;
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
 *
 * Each form uses the profile mapped to it on the AI and email tab, by ID. A
 * profile that is gone or no longer in the plan (deleted or renamed in the
 * customer portal, or the plan ended) is never sent: the Default profile is
 * used instead, and if the API still refuses the profile, the request is
 * sent again once with Default and the list of profiles is refreshed soon,
 * so the form keeps its disposable email and spam checks.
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
	 * The profile the last request used: its ID (Profiles::DEFAULT_ID for
	 * Default), and the ID mapped to the form when that one could not be used.
	 *
	 * @var array{id: string, missing: string}
	 */
	private $profile = array(
		'id'      => Profiles::DEFAULT_ID,
		'missing' => '',
	);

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
		$response = $this->analyze( $body );
		if ( ! $response->ok() ) {
			Connection::record_issue( $response->error_code(), $response->error_message() );
			return null;
		}
		return $this->verdict( $submission, $body, $response );
	}

	/**
	 * Send the request; when the API refuses its profile (deleted, renamed,
	 * or no longer in the plan), send it once more with the Default profile
	 * and refresh the list of profiles soon.
	 *
	 * @param array<string, mixed> $body The request; its profile is changed when Default is used instead.
	 * @return Response
	 */
	public function analyze( array &$body ) {
		$client   = $this->client;
		$response = null === $client ? Response::no_key() : $client->analyze( $body );
		if ( null === $client || $response->ok() || ! isset( $body['profile'] ) || Profiles::DEFAULT_ID === $body['profile'] || ! in_array( $response->error_code(), array( 'profile_not_found', 'feature_not_in_plan' ), true ) ) {
			return $response;
		}
		Connection::record_issue( $response->error_code(), $response->error_message() );
		Profiles::refresh_soon();
		$this->profile   = array(
			'id'      => Profiles::DEFAULT_ID,
			'missing' => '' !== $this->profile['missing'] ? $this->profile['missing'] : $this->profile['id'],
		);
		$body['profile'] = Profiles::DEFAULT_ID;
		return $client->analyze( $body );
	}

	/**
	 * The profile the last request used, and the one mapped to the form when
	 * that could not be used.
	 *
	 * @return array{id: string, missing: string}
	 */
	public function profile_used() {
		return $this->profile;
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
		$spam       = '' !== $text && $this->options->get( 'cloud_spam' ) && in_array( $area, Areas::message_slugs(), true );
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
			$this->profile = $this->profile_for( $submission );
			if ( '' !== $this->profile['name'] ) {
				$body['profile'] = $this->profile['name'];
			}
		}
		return $body;
	}

	/**
	 * The profile for a submission's form (AI and email tab, by ID): its own,
	 * else the one for every other form, else the key's own. A mapped profile
	 * that is gone or no longer in the plan gives the Default profile.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return array{id: string, name: string, missing: string} The ID used, the name to send (empty: none, the key's own), and the mapped ID that could not be used.
	 */
	public function profile_for( Submission $submission ) {
		$map = $this->options->get( 'form_profile_map' );
		$map = is_array( $map ) ? $map : array();
		$key = self::form_key( $submission );
		$id  = isset( $map[ $key ] ) ? (string) $map[ $key ] : ( isset( $map['default'] ) ? (string) $map['default'] : '' );
		if ( '' === $id ) {
			return array(
				'id'      => Profiles::key_profile(),
				'name'    => '',
				'missing' => '',
			);
		}
		$profile = Profiles::get( $id );
		if ( Profiles::DEFAULT_ID === $id || null === $profile || ! $profile['usable'] ) {
			return array(
				'id'      => Profiles::DEFAULT_ID,
				'name'    => Profiles::DEFAULT_ID,
				'missing' => Profiles::DEFAULT_ID === $id ? '' : $id,
			);
		}
		return array(
			'id'      => $id,
			'name'    => $profile['name'],
			'missing' => '',
		);
	}

	/**
	 * A submission's form, as the AI and email tab names it: integration:form
	 * for form plugins, area:comment for comments.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return string
	 */
	public static function form_key( Submission $submission ) {
		return Areas::FORM === $submission->area ? $submission->integration . ':' . $submission->form_id : 'area:' . $submission->area;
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
			$refused = $this->refused_address( $disposable, $request_id );
			if ( null !== $refused ) {
				return $refused;
			}
		}

		$spam     = self::component( $data, 'spam' );
		$spam_on  = $this->options->get( 'cloud_spam' ) && in_array( $submission->area, Areas::message_slugs(), true );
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
			Router::remember( $team, $urgent, $code, $submission->email, $this->profile['id'] );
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
	 * The refusal of an email address, or null to go on.
	 *
	 * @param array<string, mixed> $disposable The disposable_email component's data.
	 * @param string               $request_id The answer's request ID.
	 * @return Verdict|null
	 */
	private function refused_address( array $disposable, $request_id ) {
		$details = array(
			'domain'     => isset( $disposable['domain'] ) ? (string) $disposable['domain'] : '',
			'request_id' => $request_id,
		);
		if ( isset( $disposable['verdict'] ) && 'undeliverable' === $disposable['verdict'] ) {
			return Verdict::block( 'undeliverable_email', Messages::get( $this->options, Messages::UNDELIVERABLE ), $details );
		}
		if ( ! empty( $disposable['disposable'] ) ) {
			return Verdict::block( 'disposable_email', Messages::get( $this->options, Messages::DISPOSABLE ), $details );
		}
		// A relay forwards to a real inbox: refused only where the owner chose to.
		// Without a paid Email plan the API names none (status plan_required).
		$relay = isset( $disposable['relay']['service'] ) && is_string( $disposable['relay']['service'] ) ? $disposable['relay']['service'] : '';
		if ( '' !== $relay && $this->options->get( 'cloud_block_relays' ) ) {
			return Verdict::block( 'relay_email', Messages::get( $this->options, Messages::RELAY ), $details + array( 'relay' => $relay ) );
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
