<?php
/**
 * Base for tests that run against the headless lab (SPEC §12).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use WP_UnitTestCase;

/**
 * Starts the lab before each test and stops it after.
 */
abstract class LabTestCase extends WP_UnitTestCase {

	/**
	 * Start the lab.
	 */
	public function set_up() {
		parent::set_up();
		Lab::start();
	}

	/**
	 * Stop the lab.
	 */
	public function tear_down() {
		Lab::stop();
		parent::tear_down();
	}
}
