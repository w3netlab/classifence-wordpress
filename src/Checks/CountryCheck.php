<?php
/**
 * Country rules.
 *
 * @package Classifence
 */

namespace Classifence\Checks;

use Classifence\Country\Resolver;
use Classifence\Messages;
use Classifence\Options;
use Classifence\Pipeline\Check;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;

defined( 'ABSPATH' ) || exit;

/**
 * Allow only the chosen countries, or block them, in the chosen areas. An
 * address whose country is unknown (a private network, or no database yet)
 * is let through: a rule never blocks on a guess.
 */
class CountryCheck implements Check {

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Finds countries.
	 *
	 * @var Resolver
	 */
	private $resolver;

	/**
	 * Create the check.
	 *
	 * @param Options  $options  The settings.
	 * @param Resolver $resolver Finds countries.
	 */
	public function __construct( Options $options, Resolver $resolver ) {
		$this->options  = $options;
		$this->resolver = $resolver;
	}

	/**
	 * The check's ID.
	 *
	 * @return string
	 */
	public function id() {
		return 'country';
	}

	/**
	 * Apply the country rule.
	 *
	 * @param Submission $submission What the visitor sent.
	 * @return Verdict|null
	 */
	public function inspect( Submission $submission ) {
		$mode      = (string) $this->options->get( 'country_mode' );
		$countries = $this->options->strings( 'countries' );
		if ( 'off' === $mode || array() === $countries || ! in_array( $submission->area, $this->options->strings( 'country_areas' ), true ) ) {
			return null;
		}
		$country = $this->resolver->country( $submission->ip );
		if ( '' === $country ) {
			return null;
		}
		$listed = in_array( $country, $countries, true );
		if ( ( 'allow' === $mode && ! $listed ) || ( 'block' === $mode && $listed ) ) {
			return Verdict::block( 'country', Messages::get( $this->options, Messages::COUNTRY ), array( 'country' => $country ) );
		}
		return null;
	}
}
