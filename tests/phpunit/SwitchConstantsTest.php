<?php
/**
 * Covers SwitchConstants and what it changes (SPEC F11). Each case runs in its own process: a constant cannot be undefined.
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use Performant\HeadlessToolkit\Admin\Screen;
use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\SwitchConstants;
use WP_REST_Request;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the changes table.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- the constants are ours; WordPress's REST globals.

/**
 * Covers F11 against the lab.
 */
class SwitchConstantsTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::ensure();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
		update_option( 'permalink_structure', '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_POST = array();
		$this->drop_tables();
		parent::tear_down();
	}

	private function drop_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $name );
		}
		delete_option( Lifecycle::VERSION_OPTION );
	}

	private function connection(): Connection {
		return new Connection( new Secret(), fn() => array( '93.184.216.34' ) );
	}

	private function connect( array $switches = array() ): Connection {
		$connection = $this->connection();
		$form       = array_merge(
			array(
				'frontend_url' => Lab::url(),
				'secret'       => self::SECRET,
			),
			$switches
		);
		$saved      = $connection->save( $form );
		$this->assertNotWPError( $saved );

		return $connection;
	}

	private function queue( int $n ): void {
		global $wpdb;
		for ( $i = 0; $i < $n; $i++ ) {
			$wpdb->insert(
				$wpdb->prefix . 'perfheadless_changes',
				array(
					'created'     => '2026-01-01 00:00:00',
					'reason'      => 'save',
					'object_type' => 'post',
					'paths'       => '[]',
					'tags'        => '[]',
					'state'       => 'queued',
				)
			);
		}
	}

	private function screen_html( string $tab = '' ): string {
		$_GET   = '' === $tab ? array() : array( 'tab' => $tab );
		$screen = new Screen();
		$screen->load();
		ob_start();
		$screen->render();
		$_GET = array();

		return (string) ob_get_clean();
	}

	/**
	 * A case in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_booleans_own_their_switch(): void {
		define( 'PERFHEADLESS_PREVIEW_ON', true );
		define( 'PERFHEADLESS_REFRESH_ON', false );
		$this->assertTrue( SwitchConstants::owner( 'preview_on' ) );
		$this->assertFalse( SwitchConstants::owner( 'refresh_on' ) );
		$this->assertNull( SwitchConstants::owner( 'redirects_on' ) );
		$expected = array(
			'preview_on' => true,
			'refresh_on' => false,
		);
		$this->assertSame( $expected, SwitchConstants::owned() );
		$this->assertTrue( SwitchConstants::effective( 'preview_on', false ) );
		$this->assertTrue( SwitchConstants::effective( 'redirects_on', true ) );
	}

	/**
	 * A case in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_other_types_are_wrong_and_own_nothing(): void {
		define( 'PERFHEADLESS_PREVIEW_ON', 'yes' );
		define( 'PERFHEADLESS_REFRESH_ON', 1 );
		$this->assertSame( array(), SwitchConstants::owned() );
		$this->assertSame( array( 'PERFHEADLESS_PREVIEW_ON', 'PERFHEADLESS_REFRESH_ON' ), SwitchConstants::wrong() );
		$this->assertFalse( SwitchConstants::effective( 'preview_on', false ) );
	}

	/**
	 * A case in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_no_constant_owns_nothing(): void {
		$this->assertSame( array(), SwitchConstants::owned() );
		$this->assertSame( array(), SwitchConstants::wrong() );
	}

	/**
	 * A case in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_true_constant_activates_when_connected_and_stored_off(): void {
		define( 'PERFHEADLESS_PUBLIC_REDIRECT_ON', true );
		$connection = $this->connect();
		$this->assertFalse( Settings::get()['public_redirect_on'] );
		$this->assertTrue( $connection->is_active( 'public_redirect' ) );

		$connection->disconnect();
		$this->assertFalse( $connection->is_active( 'public_redirect' ) );
		$this->assertFalse( Settings::get()['public_redirect_on'] );
	}

	/**
	 * A case in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_false_constant_beats_stored_on_and_wrong_one_is_ignored(): void {
		define( 'PERFHEADLESS_PREVIEW_ON', false );
		define( 'PERFHEADLESS_REFRESH_ON', 'yes' );
		$connection = $this->connection();
		$this->assertFalse( $connection->is_active( 'preview' ) );
		$connection = $this->connect( array( 'refresh_on' => true ) );
		update_option( Settings::OPTION, array_merge( Settings::get(), array( 'preview_on' => true ) ) );
		$this->assertFalse( $connection->is_active( 'preview' ) );
		$this->assertTrue( $connection->is_active( 'refresh' ) );
	}

	/**
	 * A case in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_true_constant_does_not_connect_the_site(): void {
		define( 'PERFHEADLESS_PUBLIC_REDIRECT_ON', true );
		$this->assertFalse( $this->connection()->is_active( 'public_redirect' ) );
	}

	/**
	 * A case in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_save_leaves_an_owned_switch_alone(): void {
		define( 'PERFHEADLESS_PREVIEW_ON', true );
		$this->connect(
			array(
				'preview_on'   => false,
				'redirects_on' => true,
			)
		);
		$this->assertFalse( Settings::get()['preview_on'] );
		$this->assertTrue( Settings::get()['redirects_on'] );
	}

	/**
	 * A case in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_visitor_is_redirected_by_a_true_constant(): void {
		define( 'PERFHEADLESS_PUBLIC_REDIRECT_ON', true );
		$this->connect();
		wp_sitemaps_get_server()->register_rewrites();
		$this->go_to( '/hello/' );
		$_SERVER['REQUEST_URI'] = '/hello/';
		wp_set_current_user( 0 );
		$this->assertSame( Lab::url() . '/hello/', ( new \Performant\HeadlessToolkit\PublicRedirect() )->target() );
	}

	/**
	 * A case in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_false_constant_with_the_stored_switch_on_makes_no_redirect(): void {
		define( 'PERFHEADLESS_PUBLIC_REDIRECT_ON', false );
		$this->connect();
		update_option( Settings::OPTION, array_merge( Settings::get(), array( 'public_redirect_on' => true ) ) );
		$this->assertTrue( Settings::get()['public_redirect_on'] );
		wp_sitemaps_get_server()->register_rewrites();
		$this->go_to( '/hello/' );
		$_SERVER['REQUEST_URI'] = '/hello/';
		wp_set_current_user( 0 );
		$this->assertNull( ( new \Performant\HeadlessToolkit\PublicRedirect() )->target() );
	}

	/**
	 * A case in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_rest_refuses_an_owned_switch(): void {
		define( 'PERFHEADLESS_REFRESH_ON', true );
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		$before  = get_option( Settings::OPTION );
		$request = new WP_REST_Request( 'POST', '/performant-headless/v1/connection' );
		$request->set_body_params( array( 'refresh_on' => false ) );
		$r = rest_get_server()->dispatch( $request );
		$this->assertSame( 400, $r->get_status() );
		$this->assertSame( 'perfheadless_switch_constant', $r->as_error()->get_error_code() );
		$this->assertSame( 'refresh_on', $r->as_error()->get_error_data()['field'] );
		$this->assertSame( $before, get_option( Settings::OPTION ) );
	}

	/**
	 * A case in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_false_refresh_constant_cancels_waiting_changes_on_load(): void {
		define( 'PERFHEADLESS_REFRESH_ON', false );
		global $wpdb;
		$this->queue( 2 );
		$this->screen_html();
		$this->assertSame( 2, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}perfheadless_changes WHERE state = 'cancelled'" ) );
	}

	/**
	 * A case in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_tab_shows_an_owned_switch_disabled_and_the_diagnostics_name_it(): void {
		define( 'PERFHEADLESS_PUBLIC_REDIRECT_ON', true );
		$this->connect();
		$html = $this->screen_html( 'connection' );
		$this->assertMatchesRegularExpression( '/<input type="checkbox" name="public_redirect_on" value="1" checked=\'checked\' disabled/', $html );
		$this->assertStringContainsString( 'Set in wp-config.php', $html );
		$this->assertStringNotContainsString( 'must be true or false', $html );
		$this->assertStringContainsString( 'Constants: PERFHEADLESS_PUBLIC_REDIRECT_ON', $this->screen_html( 'connection' ) . $this->diagnostics() );
	}

	/**
	 * A case in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_wrong_constant_is_warned_about_and_diagnostics_say_none(): void {
		define( 'PERFHEADLESS_REFRESH_ON', 'yes' );
		$this->connect();
		$this->assertStringContainsString( 'PERFHEADLESS_REFRESH_ON must be true or false; the saved switch is used', $this->screen_html( 'connection' ) );
		$this->assertStringContainsString( 'Constants: none', $this->diagnostics() );
	}

	private function diagnostics(): string {
		return ( new \Performant\HeadlessToolkit\Status( $this->connection() ) )->diagnostics();
	}

	/**
	 * A case in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_front_end_page_with_no_constant_runs_no_plugin_query(): void {
		$this->connect();
		$connection = $this->connection();
		$sql        = $this->sql_during(
			function () use ( $connection ) {
				wp_set_current_user( 0 );
				$this->go_to( '/hello/' );
				foreach ( array( 'preview', 'refresh', 'redirects', 'public_redirect' ) as $feature ) {
					$connection->is_active( $feature );
				}
				SwitchConstants::owned();
			}
		);
		$this->assertNotEmpty( $sql, 'Positive control: the collector sees the page queries.' );
		$this->assertStringNotContainsString( 'perfheadless_', implode( "\n", $sql ) );
	}

	/**
	 * The SQL run while $run executes, through the 'query' filter ($wpdb->queries needs SAVEQUERIES, which PHPUnit does not define).
	 *
	 * @param callable $run The code to run.
	 * @return string[]
	 */
	private function sql_during( callable $run ): array {
		$seen    = array();
		$collect = function ( $query ) use ( &$seen ) {
			$seen[] = (string) $query;
			return $query;
		};
		add_filter( 'query', $collect );
		try {
			$run();
		} finally {
			remove_filter( 'query', $collect );
		}
		return $seen;
	}
}
