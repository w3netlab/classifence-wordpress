<?php
/**
 * WordPress comments.
 *
 * @package Classifence
 */

namespace Classifence\Integrations;

use Classifence\Areas;
use Classifence\Checks\DirectPostCheck;
use Classifence\Pipeline\Verdict;

defined( 'ABSPATH' ) || exit;

/**
 * Checks comments sent from the comment form before WordPress saves them.
 * Spam-like catches (traps, lists, words, links) go to the Spam folder by
 * default, where the site owner can rescue a mistake; the country rule, the
 * rate limit and Turnstile refuse the comment with the visitor's message, as
 * a visitor can act on those. Replies sent from the admin screens are not
 * checked: that box has none of our fields, so Turnstile would refuse them all.
 */
class Comments extends Integration {

	/**
	 * Reasons that refuse the comment even when caught comments go to Spam.
	 */
	const REFUSE_REASONS = array( 'rate_limit', 'country', 'turnstile_missing', 'turnstile_failed', 'disposable_email', 'undeliverable_email', 'relay_email' );

	/**
	 * The comment types checked. WooCommerce turns a comment on a product into
	 * a review before WordPress decides its status.
	 */
	const TYPES = array( '', 'comment', 'review' );

	/**
	 * Verdicts already reached in this request, by comment.
	 *
	 * @var array<string, Verdict>
	 */
	private $decided = array();

	/**
	 * Hook into the comment form.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->options->get( 'comment_remove_url' ) ) {
			add_filter( 'comment_form_default_fields', array( $this, 'remove_url_field' ) );
		}
		if ( ! $this->options->get( 'protect_comments' ) ) {
			return;
		}
		add_filter( 'comment_form_submit_field', array( $this, 'add_fields' ) );
		add_filter( 'pre_comment_approved', array( $this, 'filter_approved' ), 20, 2 );
	}

	/**
	 * Put the protection fields just before the submit button.
	 *
	 * @param string $submit_field The submit button's HTML.
	 * @return string
	 */
	public function add_fields( $submit_field ) {
		return $this->plugin->form_fields( Areas::COMMENT, 'comment' ) . $submit_field;
	}

	/**
	 * Remove the website field from the comment form.
	 *
	 * @param array<string, string> $fields The form's fields.
	 * @return array<string, string>
	 */
	public function remove_url_field( $fields ) {
		unset( $fields['url'] );
		return $fields;
	}

	/**
	 * Decide a comment's status: as WordPress decided, spam, held, or refused.
	 *
	 * @param int|string|\WP_Error $approved    WordPress's decision: 1, 0, 'spam', 'trash' or an error.
	 * @param array<string, mixed> $commentdata The comment.
	 * @return int|string|\WP_Error
	 */
	public function filter_approved( $approved, $commentdata ) {
		// Already refused or binned by WordPress (duplicate, flood, disallowed words).
		if ( $approved instanceof \WP_Error || 'spam' === $approved || 'trash' === $approved ) {
			return $approved;
		}
		// A reply from the admin screens (Comments, Reviews, the editor's comment
		// box). WordPress runs this action for signed-in users only, and has
		// checked its nonce and the user's rights by now.
		if ( doing_action( 'wp_ajax_replyto-comment' ) ) {
			return $approved;
		}
		// Only comments and WooCommerce's product reviews from their form: not
		// pingbacks, trackbacks or notes.
		$type = isset( $commentdata['comment_type'] ) ? (string) $commentdata['comment_type'] : '';
		if ( ! in_array( $type, self::TYPES, true ) || ! self::posted( 'comment_post_ID' ) ) {
			return $approved;
		}
		$fields = array(
			'email'   => isset( $commentdata['comment_author_email'] ) ? (string) $commentdata['comment_author_email'] : '',
			'name'    => isset( $commentdata['comment_author'] ) ? (string) $commentdata['comment_author'] : '',
			'message' => isset( $commentdata['comment_content'] ) ? (string) $commentdata['comment_content'] : '',
			'form_id' => isset( $commentdata['comment_post_ID'] ) ? (string) $commentdata['comment_post_ID'] : '',
		);
		$key    = md5( (string) wp_json_encode( $fields ) );
		// Logged as applied: a refusal that becomes a Spam-folder comment is logged as spam.
		$fields['settle'] = array( $this, 'settle' );
		// WordPress holds it already: that check would have nothing to add.
		if ( 1 !== (int) $approved ) {
			$fields['skip'] = array( DirectPostCheck::ID );
		}
		// WordPress runs this filter twice for a comment it keeps
		// (wp_check_comment_data validates again): check it once, so it is
		// counted and logged once.
		if ( ! isset( $this->decided[ $key ] ) ) {
			$this->decided[ $key ] = $this->check( Areas::COMMENT, 'core', $fields );
		}
		return $this->status( $this->decided[ $key ], $approved );
	}

	/**
	 * A refusal as comments apply it: refused outright for the reasons a
	 * visitor must be told about (or when the site refuses all caught
	 * comments), otherwise kept as spam.
	 *
	 * @param Verdict $verdict The decision to stop.
	 * @return Verdict
	 */
	public function settle( Verdict $verdict ) {
		if ( Verdict::BLOCK !== $verdict->action || 'refuse' === $this->options->get( 'comment_caught' ) || in_array( $verdict->reason, self::REFUSE_REASONS, true ) ) {
			return $verdict;
		}
		$verdict->action = Verdict::SPAM;
		return $verdict;
	}

	/**
	 * A verdict as a comment status.
	 *
	 * @param Verdict              $verdict  The decision.
	 * @param int|string|\WP_Error $approved WordPress's decision.
	 * @return int|string|\WP_Error
	 */
	public function status( Verdict $verdict, $approved ) {
		switch ( $verdict->action ) {
			case Verdict::ALLOW:
				return $approved;
			case Verdict::HOLD:
				return 0;
			case Verdict::SPAM:
				return 'spam';
		}
		if ( 'refuse' === $this->options->get( 'comment_caught' ) || in_array( $verdict->reason, self::REFUSE_REASONS, true ) ) {
			return new \WP_Error( 'classifence_blocked', $verdict->message, 403 );
		}
		return 'spam';
	}
}
