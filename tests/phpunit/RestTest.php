<?php
/**
 * Covers Rest: the connection, test and status routes (SPEC §9, CORE C4).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Secret;
use WP_REST_Request;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the changes table.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.Arrays.ArrayDeclarationSpacing -- WordPress's own REST globals and hook; short test arrays.

/**
 * Dispatches through WP_REST_Server against the lab.
 */
class RestTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	private const ROUTES = array(
		array( 'POST', '/performant-headless/v1/connection' ),
		array( 'DELETE', '/performant-headless/v1/connection' ),
		array( 'POST', '/performant-headless/v1/connection/test' ),
		array( 'GET', '/performant-headless/v1/status' ),
	);

	public function set_up() {
		parent::set_up();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
		update_option( 'permalink_structure', '/%postname%/' );
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function call( string $method, string $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, $route );
		$request->set_body_params( $params );

		return rest_get_server()->dispatch( $request );
	}

	private function connect(): void {
		$r = $this->call( 'POST', '/performant-headless/v1/connection', array( 'frontend_url' => Lab::url(), 'secret' => self::SECRET ) );
		$this->assertSame( 200, $r->get_status() );
	}

	public function test_save_answers_with_has_secret_and_no_secret() {
		$r = $this->call( 'POST', '/performant-headless/v1/connection', array( 'frontend_url' => Lab::url(), 'secret' => self::SECRET ) );
		$this->assertSame( 200, $r->get_status() );
		$this->assertTrue( $r->get_data()['has_secret'] );
		$this->assertStringNotContainsString( self::SECRET, wp_json_encode( $r->get_data() ) );
	}

	public function test_short_secret_is_400_on_the_secret_field() {
		$r = $this->call( 'POST', '/performant-headless/v1/connection', array( 'frontend_url' => Lab::url(), 'secret' => str_repeat( 'a', 31 ) ) );
		$this->assertSame( 400, $r->get_status() );
		$this->assertSame( 'secret', $r->as_error()->get_error_data()['field'] );
	}

	public function test_switch_on_with_nothing_saved_is_not_connected() {
		$r = $this->call( 'POST', '/performant-headless/v1/connection', array( 'refresh_on' => true ) );
		$this->assertSame( 400, $r->get_status() );
		$this->assertSame( 'perfheadless_not_connected', $r->as_error()->get_error_code() );
	}

	public function test_delete_disconnects() {
		$this->connect();
		$r = $this->call( 'DELETE', '/performant-headless/v1/connection' );
		$this->assertSame( 200, $r->get_status() );
		$this->assertFalse( $r->get_data()['has_secret'] );
		$this->assertSame( '', Settings::get()['frontend_url'] );
	}

	public function test_test_on_a_disconnected_site_is_409() {
		$r = $this->call( 'POST', '/performant-headless/v1/connection/test' );
		$this->assertSame( 409, $r->get_status() );
		$this->assertSame( 'perfheadless_not_connected', $r->as_error()->get_error_code() );
	}

	public function test_test_on_the_lab_has_two_lines() {
		$this->connect();
		Lab::answer( '/api/revalidate', array( '200' ) );
		Lab::answer( '/api/draft', array( '401' ) );
		$r = $this->call( 'POST', '/performant-headless/v1/connection/test' );
		$this->assertSame( 200, $r->get_status() );
		$this->assertCount( 2, $r->get_data()['lines'] );
		$this->assertStringNotContainsString( self::SECRET, wp_json_encode( $r->get_data() ) );
	}

	public function test_status_counts() {
		global $wpdb;
		$r = $this->call( 'GET', '/performant-headless/v1/status' );
		$this->assertSame( 200, $r->get_status() );
		$this->assertArrayHasKey( 'header', $r->get_data() );
		$this->assertSame(
			array( 'queued' => 0, 'sending' => 0, 'sent' => 0, 'waiting' => 0, 'failed' => 0, 'cancelled' => 0 ),
			$r->get_data()['counts']
		);

		for ( $i = 0; $i < 2; $i++ ) {
			$wpdb->insert(
				$wpdb->prefix . 'perfheadless_changes',
				array(
					'created'     => current_time( 'mysql', true ),
					'reason'      => 'save',
					'object_type' => 'post',
					'paths'       => '[]',
					'tags'        => '[]',
					'state'       => 'waiting',
				)
			);
		}
		$counts = $this->call( 'GET', '/performant-headless/v1/status' )->get_data()['counts'];
		$this->assertSame( 2, $counts['waiting'] );
		$this->assertSame( 0, $counts['failed'] );
	}

	public function test_subscriber_gets_403_and_logged_out_401() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( self::ROUTES as list( $method, $route ) ) {
			$this->assertSame( 403, $this->call( $method, $route )->get_status(), "$method $route" );
		}
		wp_set_current_user( 0 );
		foreach ( self::ROUTES as list( $method, $route ) ) {
			$this->assertSame( 401, $this->call( $method, $route )->get_status(), "$method $route" );
		}
	}

	public function test_capability_filter_lets_an_editor_in() {
		add_filter( 'perfheadless_capability', fn() => 'edit_posts' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 200, $this->call( 'GET', '/performant-headless/v1/status' )->get_status() );
	}

	public function test_no_route_returns_the_saved_secret() {
		$this->connect();
		Lab::answer( '/api/revalidate', array( '200' ) );
		Lab::answer( '/api/draft', array( '401' ) );
		foreach ( self::ROUTES as list( $method, $route ) ) {
			if ( 'DELETE' === $method ) {
				continue;
			}
			$this->assertStringNotContainsString( self::SECRET, wp_json_encode( $this->call( $method, $route )->get_data() ), $route );
		}
		$this->assertStringNotContainsString( self::SECRET, wp_json_encode( $this->call( 'DELETE', '/performant-headless/v1/connection' )->get_data() ) );
	}
}
