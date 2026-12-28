<?php
/**
 * Covers Rest: the connection, test and status routes (SPEC §9, CORE C4).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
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
		array( 'POST', '/performant-headless/v1/settings' ),
		array( 'POST', '/performant-headless/v1/changes' ),
		array( 'POST', '/performant-headless/v1/changes/retry' ),
		array( 'POST', '/performant-headless/v1/redirects' ),
		array( 'DELETE', '/performant-headless/v1/redirects/1' ),
		array( 'GET', '/performant-headless/v1/rules' ),
		array( 'PUT', '/performant-headless/v1/rules' ),
	);

	public function set_up() {
		parent::set_up();
		// Real tables, not the suite's temporary ones: Lifecycle::ensure() checks SHOW TABLES.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::ensure();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
		delete_option( 'perfheadless_path_rules' );
		update_option( 'permalink_structure', '/%postname%/' );
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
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

	public function test_settings_sets_keep_data_and_needs_the_value() {
		$r = $this->call( 'POST', '/performant-headless/v1/settings', array( 'keep_data' => true ) );
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame( array( 'keep_data' => true ), $r->get_data() );
		$this->assertTrue( (bool) get_option( Lifecycle::KEEP_DATA_OPTION ) );

		$this->assertSame( 400, $this->call( 'POST', '/performant-headless/v1/settings' )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', '/performant-headless/v1/settings', array( 'keep_data' => 'maybe' ) )->get_status() );
		$off = $this->call( 'POST', '/performant-headless/v1/settings', array( 'keep_data' => false ) );
		$this->assertSame( array( 'keep_data' => false ), $off->get_data() );
		$this->assertFalse( (bool) get_option( Lifecycle::KEEP_DATA_OPTION ) );
	}

	public function test_subscriber_gets_403_and_logged_out_401() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( self::ROUTES as list( $method, $route ) ) {
			$this->assertSame( 403, $this->call( $method, $route, array( 'keep_data' => true ) )->get_status(), "$method $route" );
		}
		wp_set_current_user( 0 );
		foreach ( self::ROUTES as list( $method, $route ) ) {
			$this->assertSame( 401, $this->call( $method, $route, array( 'keep_data' => true ) )->get_status(), "$method $route" );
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

	private function connect_refresh(): void {
		$r = $this->call( 'POST', '/performant-headless/v1/connection', array( 'frontend_url' => Lab::url(), 'secret' => self::SECRET, 'refresh_on' => true ) );
		$this->assertSame( 200, $r->get_status() );
	}

	private function insert_change( string $state ): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'perfheadless_changes', array( 'created' => current_time( 'mysql', true ), 'reason' => 'save', 'object_type' => 'post', 'paths' => '["/x/"]', 'tags' => '[]', 'state' => $state ) );
	}

	private function states(): array {
		global $wpdb;
		return $wpdb->get_col( 'SELECT state FROM ' . $wpdb->prefix . 'perfheadless_changes ORDER BY id' );
	}

	public function test_refresh_sends_one_change_now() {
		$this->connect_refresh();
		Lab::answer( '/api/revalidate', array( '200' ) );
		$r = $this->call( 'POST', '/performant-headless/v1/changes', array( 'paths' => array( '/hello/' ) ) );
		$this->assertSame( 200, $r->get_status() );
		$this->assertCount( 1, Lab::requests() );
		$body = json_decode( Lab::requests()[0]['body'], true );
		$this->assertSame( 'change', $body['event'] );
		$this->assertSame( array( '/hello/' ), $body['paths'] );
		$this->assertSame( array(), $body['tags'] );
		$change = $r->get_data()['change'];
		$this->assertSame( 'sent', $change['state'] );
		$this->assertSame( 200, $change['code'] );
	}

	public function test_refresh_everything_drops_the_other_unsent_changes() {
		$this->connect_refresh();
		$this->insert_change( 'waiting' );
		$this->insert_change( 'waiting' );
		Lab::answer( '/api/revalidate', array( '200' ) );
		$r = $this->call( 'POST', '/performant-headless/v1/changes', array( 'all' => true ) );
		$this->assertSame( 200, $r->get_status() );
		$this->assertCount( 1, Lab::requests() );
		$body = json_decode( Lab::requests()[0]['body'], true );
		$this->assertSame( 'all', $body['event'] );
		$this->assertSame( array( '/' ), $body['paths'] );
		$this->assertEmpty( $body['tags'] ?? array() );
		$this->assertSame( array( 'sent' ), $this->states() );
	}

	public function test_refresh_answers_200_with_a_failed_change_on_404() {
		$this->connect_refresh();
		Lab::answer( '/api/revalidate', array( '404' ) );
		$r = $this->call( 'POST', '/performant-headless/v1/changes', array( 'paths' => array( '/hello/' ) ) );
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame( 'failed', $r->get_data()['change']['state'] );
		$this->assertSame( 'no_route', $r->get_data()['change']['kind'] );
	}

	public function test_refresh_refusals_write_and_send_nothing() {
		$r = $this->call( 'POST', '/performant-headless/v1/changes', array( 'paths' => array( '/hello/' ) ) );
		$this->assertSame( 409, $r->get_status() );
		$this->assertSame( 'perfheadless_not_connected', $r->as_error()->get_error_code() );

		$this->connect();
		$r = $this->call( 'POST', '/performant-headless/v1/changes', array( 'paths' => array( '/hello/' ) ) );
		$this->assertSame( 409, $r->get_status() );
		$this->assertSame( 'perfheadless_refresh_off', $r->as_error()->get_error_code() );
		$r = $this->call( 'POST', '/performant-headless/v1/changes/retry', array( 'failed' => true ) );
		$this->assertSame( 409, $r->get_status() );

		$this->assertSame( array(), $this->states() );
		$this->assertCount( 0, Lab::requests() );
	}

	public function test_refresh_bad_input_is_400() {
		$this->connect_refresh();
		$r = $this->call( 'POST', '/performant-headless/v1/changes', array( 'paths' => array( 'hello' ) ) );
		$this->assertSame( 400, $r->get_status() );
		$this->assertSame( 'perfheadless_bad_path', $r->as_error()->get_error_code() );
		$this->assertCount( 0, Lab::requests() );
	}

	public function test_refresh_without_the_changes_table_is_500_and_sends_nothing() {
		$this->connect_refresh();
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'perfheadless_changes' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
		$wpdb->suppress_errors( true ); // The missing table is the point: keep wpdb's error out of the output.
		$r = $this->call( 'POST', '/performant-headless/v1/changes', array( 'paths' => array( '/hello/' ) ) );
		$wpdb->suppress_errors( false );
		$this->assertSame( 500, $r->get_status() );
		$this->assertSame( 'perfheadless_no_table', $r->as_error()->get_error_code() );
		$this->assertNotSame( '', $r->as_error()->get_error_message() );
		$this->assertCount( 0, Lab::requests() );
	}

	public function test_retry_failed_and_ids() {
		$this->connect_refresh();
		$this->insert_change( 'failed' );
		$this->insert_change( 'failed' );
		$r = $this->call( 'POST', '/performant-headless/v1/changes/retry', array( 'failed' => true ) );
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame( 2, $r->get_data()['retried'] );
		$this->assertSame( array( 'queued', 'queued' ), $this->states() );

		global $wpdb;
		$wpdb->query( 'UPDATE ' . $wpdb->prefix . "perfheadless_changes SET state = 'sent'" );
		$ids = $wpdb->get_col( 'SELECT id FROM ' . $wpdb->prefix . 'perfheadless_changes' );
		$r   = $this->call( 'POST', '/performant-headless/v1/changes/retry', array( 'ids' => array_map( 'intval', $ids ) ) );
		$this->assertSame( 0, $r->get_data()['retried'] );
		$this->assertSame( array( 'sent', 'sent' ), $this->states() );

		$r = $this->call( 'POST', '/performant-headless/v1/changes/retry' );
		$this->assertSame( 400, $r->get_status() );
		$this->assertSame( 'ids', $r->as_error()->get_error_data()['field'] );
	}

	private function redirects( array $headers = array() ) {
		wp_set_current_user( 0 );
		$request = new WP_REST_Request( 'GET', '/performant-headless/v1/redirects' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	private function switch_redirects_on(): void {
		$this->connect();
		$r = $this->call( 'POST', '/performant-headless/v1/connection', array( 'redirects_on' => true ) );
		$this->assertSame( 200, $r->get_status() );
	}

	public function test_redirect_list_is_404_while_the_feature_is_off() {
		$r = $this->redirects();
		$this->assertSame( 404, $r->get_status() );
		$this->assertSame( 'perfheadless_redirects_off', $r->as_error()->get_error_code() );
	}

	public function test_redirect_list_is_public_with_etag_and_304() {
		$this->switch_redirects_on();
		\Performant\HeadlessToolkit\Redirects\Map::rebuild();
		$stored  = json_decode( get_option( 'perfheadless_redirect_map' ) );
		$version = $stored->version;

		$r = $this->redirects();
		$this->assertSame( 200, $r->get_status() );
		$this->assertEquals( $stored, $r->get_data() );
		$this->assertSame( '"' . $version . '"', $r->get_headers()['ETag'] );
		$this->assertSame( 'public, max-age=60', $r->get_headers()['Cache-Control'] );

		$r = $this->redirects( array( 'If-None-Match' => '"' . $version . '"' ) );
		$this->assertSame( 304, $r->get_status() );
		$this->assertNull( $r->get_data() );
		$this->assertSame( 304, $this->redirects( array( 'If-None-Match' => 'W/"' . $version . '"' ) )->get_status() );
		$this->assertSame( 200, $this->redirects( array( 'If-None-Match' => '"other"' ) )->get_status() );
	}

	public function test_redirect_list_before_any_build_is_empty_but_an_object() {
		$this->switch_redirects_on();
		$r = $this->redirects();
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame( 0, $r->get_data()->count );
		$this->assertStringContainsString( '"redirects":{}', wp_json_encode( $r->get_data() ) );
	}

	private function add( string $source, string $destination, array $more = array() ) {
		return $this->call( 'POST', '/performant-headless/v1/redirects', array_merge( array( 'source' => $source, 'destination' => $destination ), $more ) );
	}

	public function test_add_redirect_answers_201_and_is_listed() {
		$this->switch_redirects_on();
		$r = $this->add( '/old-page/', '/new-page/', array( 'temporary' => true ) );
		$this->assertSame( 201, $r->get_status() );
		$data = $r->get_data();
		$this->assertSame( '/old-page', $data['source'] );
		$this->assertFalse( $data['permanent'] );
		$this->assertSame( 'manual', $data['origin'] );
		$this->assertGreaterThan( 0, $data['id'] );
		$this->assertSame( 1, $this->redirects()->get_data()->count );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$again = $this->add( '/old-page/', '/new-page/' );
		$this->assertSame( 409, $again->get_status() );
		$this->assertSame( 'perfheadless_redirect_exists', $again->as_error()->get_error_code() );
	}

	public function test_add_redirect_refuses_bad_input_with_the_codes() {
		foreach ( array( array( 'old', '/n' ), array( '/', '/n' ), array( '/a?b=1', '/n' ) ) as $pair ) {
			$r = $this->add( $pair[0], $pair[1] );
			$this->assertSame( 400, $r->get_status() );
			$this->assertSame( 'perfheadless_bad_source', $r->as_error()->get_error_code() );
		}
		$r = $this->add( '/a', '//evil.example' );
		$this->assertSame( 400, $r->get_status() );
		$this->assertSame( 'perfheadless_bad_destination', $r->as_error()->get_error_code() );
	}

	public function test_add_redirect_at_the_cap_is_409() {
		add_filter( 'perfheadless_max_redirects', fn() => 1 );
		$this->assertSame( 201, $this->add( '/a', '/b' )->get_status() );
		$r = $this->add( '/c', '/d' );
		$this->assertSame( 409, $r->get_status() );
		$this->assertSame( 'perfheadless_redirect_cap', $r->as_error()->get_error_code() );
		remove_all_filters( 'perfheadless_max_redirects' );
	}

	public function test_delete_redirect_then_404() {
		$this->switch_redirects_on();
		$id = $this->add( '/a', '/b' )->get_data()['id'];
		$r  = $this->call( 'DELETE', '/performant-headless/v1/redirects/' . $id );
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame(
			array(
				'deleted' => true,
				'id'      => $id,
			),
			$r->get_data()
		);
		$this->assertSame( 0, $this->redirects()->get_data()->count );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$r = $this->call( 'DELETE', '/performant-headless/v1/redirects/' . $id );
		$this->assertSame( 404, $r->get_status() );
		$this->assertSame( 'perfheadless_redirect_not_found', $r->as_error()->get_error_code() );
	}

	public function test_redirect_routes_refuse_a_subscriber_and_a_logged_out_request() {
		$id = $this->add( '/a', '/b' )->get_data()['id'];
		foreach ( array( 'subscriber' => 403, '' => 401 ) as $role => $status ) {
			wp_set_current_user( $role ? self::factory()->user->create( array( 'role' => $role ) ) : 0 );
			$this->assertSame( $status, $this->add( '/x', '/y' )->get_status() );
			$this->assertSame( $status, $this->call( 'DELETE', '/performant-headless/v1/redirects/' . $id )->get_status() );
		}
		global $wpdb;
		$this->assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}perfheadless_redirects" ) );
	}

	public function test_rules_get_and_put() {
		$route = '/performant-headless/v1/rules';
		$this->assertSame( '{"rules":{}}', wp_json_encode( $this->call( 'GET', $route )->get_data() ) );

		$rules = array( 'post' => array( 'paths' => array( '/blog/{slug}/' ), 'tags' => array() ) );
		$put   = $this->call( 'PUT', $route, array( 'rules' => $rules ) );
		$this->assertSame( 200, $put->get_status() );
		$this->assertSame( array( 'rules' => array( 'post' => array( 'paths' => array( '/blog/{slug}/' ), 'tags' => array() ) ) ), json_decode( wp_json_encode( $put->get_data() ), true ) );
		$this->assertSame( wp_json_encode( $put->get_data() ), wp_json_encode( $this->call( 'GET', $route )->get_data() ) );
	}

	public function test_rules_put_bad_pattern_is_400_with_where() {
		$bad = $this->call( 'PUT', '/performant-headless/v1/rules', array( 'rules' => array( 'post' => array( 'paths' => array( '/ok/', 'x/{id}/' ) ) ) ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'perfheadless_bad_rule', $bad->get_data()['code'] );
		$data = $bad->get_data()['data'];
		$this->assertSame( array( 'post', 'paths', 2 ), array( $data['post_type'], $data['list'], $data['line'] ) );
		$this->assertFalse( get_option( 'perfheadless_path_rules' ) );
	}
}
