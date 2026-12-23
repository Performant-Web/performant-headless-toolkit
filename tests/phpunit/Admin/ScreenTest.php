<?php
/**
 * Covers Admin\Screen: nonce and capability, refused addresses, no secret in the page, script scope (SPEC F1, F6).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Admin;

use Performant\HeadlessToolkit\Admin\Screen;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Tests\Lab;
use Performant\HeadlessToolkit\Tests\LabTestCase;

// phpcs:disable WordPress.Security.NonceVerification, WordPress.NamingConventions.PrefixAllGlobals -- tests post forms by hand.

/**
 * Drives the screen the way a form post does.
 */
class ScreenTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	public function set_up() {
		parent::set_up();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
		update_option( 'permalink_structure', '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_POST = array();
		parent::tear_down();
	}

	private function post( array $fields, bool $nonce = true ): Screen {
		$action = $fields['perfheadless_action'];
		$_POST  = $fields;
		if ( $nonce ) {
			$_POST['_wpnonce'] = wp_create_nonce( $action );
			$_REQUEST          = $_POST;
		}
		$screen = new Screen();
		$screen->load();

		return $screen;
	}

	private function html( Screen $screen ): string {
		ob_start();
		$screen->render();

		return (string) ob_get_clean();
	}

	private function save_fields( string $url = '' ): array {
		return array(
			'perfheadless_action' => 'perfheadless_save',
			'frontend_url'        => '' === $url ? Lab::url() : $url,
			'secret'              => self::SECRET,
			'revalidate_route'    => '/api/revalidate',
			'preview_route'       => '/api/draft',
		);
	}

	public function test_a_save_without_a_valid_nonce_changes_nothing(): void {
		$this->expectException( \WPDieException::class );
		try {
			$this->post( $this->save_fields(), false );
		} finally {
			$this->assertSame( '', Settings::get()['frontend_url'] );
		}
	}

	public function test_a_subscriber_cannot_save(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->expectException( \WPDieException::class );
		try {
			$this->post( $this->save_fields() );
		} finally {
			$this->assertSame( '', Settings::get()['frontend_url'] );
		}
	}

	public function test_a_refused_address_shows_its_message_and_stores_nothing(): void {
		$screen = $this->post( $this->save_fields( 'http://203.0.113.10' ) );
		$html   = $this->html( $screen );

		$this->assertStringContainsString( 'Use an https address', $html );
		$this->assertStringContainsString( 'aria-describedby="perfheadless-frontend_url-error"', $html );
		$this->assertStringContainsString( 'value="http://203.0.113.10"', $html );
		$this->assertStringNotContainsString( self::SECRET, $html );
		$this->assertSame( '', Settings::get()['frontend_url'] );
		$this->assertFalse( ( new Secret() )->exists() );
	}

	public function test_a_good_save_never_puts_the_secret_in_the_page(): void {
		$screen = $this->post( $this->save_fields() );
		$html   = $this->html( $screen );

		$this->assertStringContainsString( 'Settings saved.', $html );
		$this->assertStringContainsString( 'A secret is saved', $html );
		$this->assertStringContainsString( 'Replace the secret', $html );
		$this->assertStringNotContainsString( self::SECRET, $html );
		$this->assertStringContainsString( 'Test connection', $html );
	}

	public function test_disconnect_deletes_the_secret_and_the_address(): void {
		$this->post( $this->save_fields() );
		$screen = $this->post( array( 'perfheadless_action' => 'perfheadless_disconnect' ) );

		$this->assertStringContainsString( 'Disconnected. The secret and the address were deleted.', $this->html( $screen ) );
		$this->assertSame( '', Settings::get()['frontend_url'] );
	}

	public function test_the_script_loads_on_our_screen_only(): void {
		$screen = new Screen();
		$screen->add_menu();
		$hook = get_plugin_page_hookname( Screen::SLUG, 'tools.php' );

		$screen->enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( 'perfheadless-connection', 'enqueued' ) );
		$screen->enqueue( $hook );
		$this->assertTrue( wp_script_is( 'perfheadless-connection', 'enqueued' ) );
	}
}
