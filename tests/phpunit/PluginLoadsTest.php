<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use Performant\HeadlessToolkit\Plugin;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	public function test_constants_are_defined() {
		$this->assertTrue( defined( 'PERFHEADLESS_VERSION' ) );
		$this->assertTrue( defined( 'PERFHEADLESS_FILE' ) );
		$this->assertTrue( defined( 'PERFHEADLESS_DIR' ) );
		$this->assertFileExists( PERFHEADLESS_FILE );
	}

	public function test_version_constant_matches_the_header_and_the_readme() {
		$data = get_plugin_data( PERFHEADLESS_FILE, false, false );
		$this->assertSame( $data['Version'], PERFHEADLESS_VERSION );
		$this->assertStringContainsString( 'Stable tag: ' . PERFHEADLESS_VERSION . "\n", (string) file_get_contents( PERFHEADLESS_DIR . '/readme.txt' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	}

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		Plugin::boot();
		$this->assertSame( 1, did_action( 'perfheadless_loaded' ) );
	}
}
