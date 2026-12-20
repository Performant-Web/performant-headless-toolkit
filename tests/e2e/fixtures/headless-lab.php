<?php
/**
 * Test-only headless lab (SPEC §12) for the Playwright dev site. tests/ never ships (.distignore).
 *
 * The spec that needs it copies this file into the tests site's wp-content/mu-plugins and removes it,
 * and wp-content/perfheadless-lab.jsonl, afterwards (tests/e2e/utils/lab.ts). Answers are chosen with
 * the option perfheadless_lab_answers.
 *
 * @package Performant\HeadlessToolkit
 */

require_once WP_PLUGIN_DIR . '/performant-headless-toolkit/tests/lab/Lab.php';

add_action(
	'muplugins_loaded',
	static function () {
		Performant\HeadlessToolkit\Tests\Lab::start( WP_CONTENT_DIR . '/perfheadless-lab.jsonl' );
	}
);
