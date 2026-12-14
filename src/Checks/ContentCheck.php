<?php
/**
 * Blocked words and too many links.
 *
 * @package Classifence
 */

namespace Classifence\Checks;

use Classifence\Messages;
use Classifence\Options;
use Classifence\Pipeline\Check;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Text;

defined( 'ABSPATH' ) || exit;

/**
 * The Rules tab's blocked words and phrases (anywhere in the name, subject or
 * message, ignoring case) and the most links a message may have.
 */
class ContentCheck implements Check {

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the check.
	 *
	 * @param Options $options The settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * The check's ID.
	 *
	 * @return string
	 */
	public function id() {
		return 'content';
	}

	/**
	 * Look for blocked words and count links.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return Verdict|null
	 */
	public function inspect( Submission $submission ) {
		$text = trim( $submission->name . "\n" . $submission->subject . "\n" . $submission->message );
		if ( '' === $text ) {
			return null;
		}
		$message = Messages::get( $this->options, Messages::BLOCKED );
		foreach ( $this->options->list_of( 'blocked_keywords' ) as $keyword ) {
			if ( Text::contains( $text, $keyword ) ) {
				return Verdict::block( 'blocked_keyword', $message, array( 'keyword' => $keyword ) );
			}
		}
		$max = (int) $this->options->get( 'max_links' );
		if ( $max > 0 ) {
			$links = self::count_links( $submission->message . ' ' . $submission->subject );
			if ( $links > $max ) {
				return Verdict::block( 'too_many_links', $message, array( 'links' => $links ) );
			}
		}
		return null;
	}

	/**
	 * Links in a text: http(s):// addresses, www. addresses and HTML links.
	 *
	 * @param string $text The text.
	 * @return int
	 */
	public static function count_links( $text ) {
		return (int) preg_match_all( '~(?:https?://|\bwww\.)[^\s<>"\']+~i', (string) $text );
	}
}
