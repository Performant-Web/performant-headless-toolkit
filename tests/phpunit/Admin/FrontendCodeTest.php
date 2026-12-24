<?php
/**
 * Covers the Connection tab's "Frontend code" section: each example file escaped in a read-only text area (SPEC F1).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Admin;

use Performant\HeadlessToolkit\Admin\Screen;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Tests\Lab;
use Performant\HeadlessToolkit\Tests\LabTestCase;

// phpcs:disable WordPress.Security.NonceVerification, WordPress.WP.AlternativeFunctions -- tests set the tab by hand and write temporary files.

/**
 * Renders the Connection tab with the examples folder pointed at a temporary one.
 */
class FrontendCodeTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	/**
	 * The temporary examples folder, removed after each test.
	 *
	 * @var string
	 */
	private string $dir = '';

	public function set_up() {
		parent::set_up();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->dir = sys_get_temp_dir() . '/perfheadless-examples-' . uniqid();
		mkdir( $this->dir . '/app/api/revalidate', 0777, true );
		mkdir( $this->dir . '/lib', 0777, true );
	}

	public function tear_down() {
		remove_all_filters( 'perfheadless_examples_dir' );
		$_GET = array();
		$this->remove_dir( $this->dir );
		parent::tear_down();
	}

	private function remove_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			if ( $item->isDir() ) {
				rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- a temporary test folder.
			} else {
				unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a temporary test file.
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- a temporary test folder.
	}

	private function use_examples( string $dir ): void {
		add_filter(
			'perfheadless_examples_dir',
			static function () use ( $dir ) {
				return $dir;
			}
		);
	}

	private function connection_html(): string {
		$_GET = array();
		ob_start();
		( new Screen() )->render();
		$html = (string) ob_get_clean();
		$_GET = array();

		return $html;
	}

	private function activity_html(): string {
		$_GET = array( 'tab' => 'activity' );
		ob_start();
		( new Screen() )->render();
		$html = (string) ob_get_clean();
		$_GET = array();

		return $html;
	}

	public function test_each_example_file_is_shown_escaped_in_order_and_closed(): void {
		file_put_contents( $this->dir . '/app/api/revalidate/route.ts', "if (a < b) { return '&' }\n" );
		file_put_contents( $this->dir . '/lib/performant-headless.ts', "export const x = 1;\n" );
		$this->use_examples( $this->dir );

		$html = $this->connection_html();

		$this->assertStringContainsString( '<details>', $html );
		$this->assertStringNotContainsString( '<details open', $html );
		$this->assertStringContainsString( '<summary>Frontend code</summary>', $html );
		$this->assertStringContainsString( 'Copy these files into your Next.js app.', $html );
		$this->assertStringContainsString( 'readonly class="large-text code" rows="12" id="perfheadless-example-1"', $html );
		$this->assertStringContainsString( '&lt;', $html );
		$this->assertStringContainsString( '&amp;', $html );
		$this->assertStringNotContainsString( 'a < b', $html );

		$first  = strpos( $html, 'app/api/revalidate/route.ts' );
		$second = strpos( $html, 'lib/performant-headless.ts' );
		$this->assertNotFalse( $first );
		$this->assertNotFalse( $second );
		$this->assertLessThan( $second, $first );
	}

	public function test_no_frontend_code_when_no_example_file_exists(): void {
		$this->use_examples( $this->dir );

		$this->assertStringNotContainsString( 'Frontend code', $this->connection_html() );
	}

	public function test_the_frontend_code_never_contains_the_saved_secret(): void {
		( new Secret() )->store( self::SECRET );
		file_put_contents( $this->dir . '/lib/performant-headless.ts', "export const x = 1;\n" );
		$this->use_examples( $this->dir );

		$this->assertStringNotContainsString( self::SECRET, $this->connection_html() );
	}

	public function test_the_activity_tab_has_no_frontend_code(): void {
		file_put_contents( $this->dir . '/lib/performant-headless.ts', "export const x = 1;\n" );
		$this->use_examples( $this->dir );

		$this->assertStringNotContainsString( 'Frontend code', $this->activity_html() );
	}
}
