<?php
/**
 * Holds comments that did not come through the comment form.
 *
 * @package Classifence
 */

namespace Classifence\Checks;

use Classifence\Areas;
use Classifence\Options;
use Classifence\Pipeline\Check;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Protection\Traps;

defined( 'ABSPATH' ) || exit;

/**
 * Many comment bots never open the page: they post straight to
 * wp-comments-post.php, so the trap fields are missing and the traps have
 * nothing to judge. Such a comment waits for moderation instead of being
 * published. It is never refused: a page cached before the plugin was turned
 * on, or a theme with a comment form of its own, sends no fields either.
 *
 * Runs last, once every other check has let the comment through. Comments
 * skips it when WordPress holds the comment anyway.
 */
class DirectPostCheck implements Check {

	const ID = 'direct_post';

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
		return self::ID;
	}

	/**
	 * Hold a comment without the form's fields.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return Verdict|null
	 */
	public function inspect( Submission $submission ) {
		if ( Areas::COMMENT !== $submission->area || 'core' !== $submission->integration || ! $this->options->get( 'traps_enabled' ) ) {
			return null;
		}
		return null === $submission->token( Traps::TIMESTAMP ) ? new Verdict( Verdict::HOLD, 'trap_missing' ) : null;
	}
}
