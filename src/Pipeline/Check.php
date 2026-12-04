<?php
/**
 * One check of the pipeline.
 *
 * @package Classifence
 */

namespace Classifence\Pipeline;

defined( 'ABSPATH' ) || exit;

/**
 * A check looks at a submission and either decides (returns a verdict) or
 * passes it on to the next check (returns null). A check that allows on
 * purpose (an allowlist) returns Verdict::allow(), which ends the pipeline.
 */
interface Check {

	/**
	 * A short, stable name for the log: allowlist, country, rate_limit, …
	 *
	 * @return string
	 */
	public function id();

	/**
	 * Look at a submission.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return Verdict|null A decision, or null to pass it on.
	 */
	public function inspect( Submission $submission );
}
