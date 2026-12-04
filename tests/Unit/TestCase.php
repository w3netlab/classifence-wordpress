<?php
/**
 * Base class for unit tests.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

use Brain\Monkey;
use Yoast\PHPUnitPolyfills\TestCases\TestCase as PolyfillTestCase;

/**
 * Sets Brain Monkey up and down around each test.
 */
abstract class TestCase extends PolyfillTestCase {

	/**
	 * Start faking WordPress.
	 *
	 * @return void
	 */
	protected function set_up() {
		parent::set_up();
		Monkey\setUp();
	}

	/**
	 * Stop faking WordPress.
	 *
	 * @return void
	 */
	protected function tear_down() {
		Monkey\tearDown();
		parent::tear_down();
	}
}
