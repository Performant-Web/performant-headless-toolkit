<?php
/**
 * Covers Connection: the address rules, the form, "connected" and "active", Disconnect (SPEC F1).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Secret;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the changes table.

/**
 * Covers the Connection class. Any outgoing request fails the test.
 */
class ConnectionTest extends WP_UnitTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	/**
	 * Name => addresses for the fake resolver.
	 *
	 * @var array<string, string[]>
	 */
	private array $dns = array();

	public function set_up() {
		parent::set_up();
		// Real tables, not the suite's temporary ones: Lifecycle::ensure() checks SHOW TABLES.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
		$this->dns = array();
		add_filter(
			'pre_http_request',
			function () {
				$this->fail( 'A request was made.' );
			}
		);
	}

	public function tear_down() {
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

	private function unsent_row( string $state ): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'perfheadless_changes',
			array(
				'created'     => '2026-01-01 00:00:00',
				'reason'      => 'save',
				'object_type' => 'post',
				'paths'       => '[]',
				'tags'        => '[]',
				'state'       => $state,
			)
		);
	}

	private function connection(): Connection {
		return new Connection( new Secret(), fn( string $host ) => $this->dns[ $host ] ?? array() );
	}

	/**
	 * A valid form, with changes.
	 *
	 * @param array<string, mixed> $changes Keys to override.
	 * @return array<string, mixed>
	 */
	private function form( array $changes = array() ): array {
		return array_merge(
			array(
				'frontend_url' => $this->lab_address(),
				'secret'       => self::SECRET,
			),
			$changes
		);
	}

	private function lab_address(): string {
		return home_url( '/lab-frontend' );
	}

	public function test_rules_1_2_and_3_refuse_with_their_messages() {
		$c = $this->connection();
		$this->assertSame( 'perfheadless_not_https', $c->check_address( 'http://203.0.113.10', '/api/revalidate' )->get_error_code() );
		$this->assertSame( 'Use an https address', $c->check_address( 'http://203.0.113.10', '/r' )->get_error_message() );
		foreach ( array( 'https://203.0.113.10/?x=1', 'https://u:p@example.com', 'https://example.com#a', 'example.com', '', 'https://' . str_repeat( 'a', 200 ) . '.com' ) as $bad ) {
			$this->assertSame( 'perfheadless_bad_address', $c->check_address( $bad, '/r' )->get_error_code(), $bad );
		}
		$own = $c->check_address( home_url( '/' ), '/api/revalidate' );
		$this->assertSame( 'perfheadless_own_site', $own->get_error_code() );
		$this->assertSame( 'This is the address of this WordPress site. Enter the address of the frontend.', $own->get_error_message() );
		$this->assertSame( '', Settings::get()['frontend_url'] );
	}

	public function test_rule_4_refuses_private_and_local_addresses() {
		$c = $this->connection();
		foreach ( array( '127.0.0.2', '10.0.0.5', '172.16.0.1', '192.168.1.1', '100.64.0.1', '169.254.169.254', '0.0.0.0', '224.0.0.1', '[::1]', '[fe80::1]', '[fc00::1]', '[fd00::1]', '[::]', '[ff02::1]', '[::ffff:10.0.0.5]' ) as $host ) {
			$result = $c->check_address( 'https://' . $host, '/api/revalidate' );
			$this->assertSame( 'perfheadless_private_address', is_wp_error( $result ) ? $result->get_error_code() : 'accepted', $host );
		}
		$this->dns = array(
			'private.example.com' => array( '10.0.0.5' ),
			'mixed.example.com'   => array( '93.184.216.34', '10.0.0.5' ),
		);
		foreach ( array( 'private.example.com', 'mixed.example.com' ) as $name ) {
			$result = $c->check_address( 'https://' . $name, '/api/revalidate' );
			$this->assertSame( $name . ' is a private or local address. The frontend must be on a public address.', $result->get_error_message() );
		}
		$this->assertSame( 'perfheadless_host_not_found', $c->check_address( 'https://nowhere.example.com', '/r' )->get_error_code() );
		$this->assertSame( 'nowhere.example.com could not be found.', $c->check_address( 'https://nowhere.example.com', '/r' )->get_error_message() );
	}

	public function test_public_address_passes_and_is_normalized() {
		$this->assertSame( 'https://93.184.216.34:8080/app', $this->connection()->check_address( ' HTTPS://93.184.216.34:8080/app/ ', '/api/revalidate' ) );
	}

	public function test_rule_5_and_the_own_host_exception() {
		$c    = $this->connection();
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$this->assertSame( 'perfheadless_wp_refused', $c->check_address( 'http://' . $host . ':3000', '/api/revalidate' )->get_error_code() );
		$this->assertSame( $this->lab_address(), $c->check_address( $this->lab_address(), '/api/revalidate' ) );
	}

	public function test_check_before_call_looks_the_name_up_again() {
		$c = $this->connection();
		Settings::update( array( 'frontend_url' => 'https://93.184.216.34' ) );
		$this->assertTrue( $c->check_before_call() );
		Settings::update( array( 'frontend_url' => 'https://front.example.com' ) );

		$this->dns['front.example.com'] = array( '10.0.0.5' );
		$this->assertSame( 'perfheadless_private_address', $c->check_before_call()->get_error_code() );

		$this->dns['front.example.com'] = array();
		$this->assertSame( 'perfheadless_host_not_found', $c->check_before_call()->get_error_code() );
	}

	public function test_first_save_needs_a_secret_and_never_stores_it_in_the_answer() {
		$c = $this->connection();
		$r = $c->save( array( 'frontend_url' => $this->lab_address() ) );
		$this->assertSame( 'perfheadless_bad_secret', $r->get_error_code() );
		$this->assertSame( Secret::RULE_MESSAGE, $r->get_error_message() );
		$this->assertSame( 400, $r->get_error_data()['status'] );
		$this->assertSame( 'secret', $r->get_error_data()['field'] );
		$this->assertFalse( $c->is_connected() );
		$this->assertSame( '', Settings::get()['frontend_url'] );

		$r = $c->save( $this->form() );
		$this->assertTrue( $c->is_connected() );
		$this->assertTrue( $r['has_secret'] );
		$this->assertNotContains( self::SECRET, $r );
		$this->assertFalse( $r['preview_on'] || $r['refresh_on'] || $r['redirects_on'] || $r['public_redirect_on'] );

		$c->save( $this->form( array( 'refresh_on' => true ) + array( 'secret' => '' ) ) );
		$this->assertSame( self::SECRET, get_option( Secret::OPTION ) );
		$this->assertTrue( Settings::get()['refresh_on'] );
	}

	/**
	 * Must never 3: the secret is written once per save, not once per line that stores it.
	 */
	public function test_a_save_writes_the_secret_exactly_once() {
		$writes = 0;
		$count  = function () use ( &$writes ) {
			++$writes;
		};
		add_action( 'add_option_' . Secret::OPTION, $count );

		$this->connection()->save( $this->form() );

		remove_action( 'add_option_' . Secret::OPTION, $count );
		$this->assertSame( 1, $writes );
	}

	public function test_bad_secret_or_route_changes_nothing() {
		$c = $this->connection();
		$c->save( $this->form() );

		$r = $c->save( $this->form( array( 'refresh_on' => true ) + array( 'secret' => str_repeat( 'a', 31 ) ) ) );
		$this->assertSame( 'secret', $r->get_error_data()['field'] );
		$this->assertSame( self::SECRET, get_option( Secret::OPTION ) );
		$this->assertFalse( Settings::get()['refresh_on'] );

		foreach ( array( 'api', '/api?x', '/' . str_repeat( 'a', 100 ) ) as $route ) {
			$r = $c->save( $this->form( array( 'preview_route' => $route ) ) );
			$this->assertSame( 'perfheadless_bad_route', $r->get_error_code(), $route );
			$this->assertSame( 'preview_route', $r->get_error_data()['field'] );
			$this->assertSame( '/api/draft', Settings::get()['preview_route'] );
		}
	}

	public function test_a_refused_address_makes_no_request_and_stores_nothing() {
		$r = $this->connection()->save( $this->form( array( 'frontend_url' => 'https://10.0.0.5' ) ) );
		$this->assertSame( 'frontend_url', $r->get_error_data()['field'] );
		$this->assertFalse( get_option( Secret::OPTION ) );
	}

	public function test_is_active_needs_pretty_permalinks() {
		$c = $this->connection();
		$c->save( $this->form( array( 'refresh_on' => true ) ) );
		$this->set_permalink_structure( '' );
		$this->assertFalse( $c->is_active( 'refresh' ) );
		$this->set_permalink_structure( '/%postname%/' );
		$this->assertTrue( $c->is_active( 'refresh' ) );
		$this->assertFalse( $c->is_active( 'preview' ) );
		$this->assertFalse( $c->is_active( 'nonsense' ) );
		$this->assertSame( $this->lab_address() . '/api/revalidate', $c->url_for( 'revalidate' ) );
	}

	public function test_disconnect_cancels_unsent_changes_and_makes_no_request() {
		global $wpdb;
		$table = $wpdb->prefix . 'perfheadless_changes';
		Lifecycle::ensure();
		foreach ( array( 'waiting', 'waiting', 'sent' ) as $state ) {
			$this->unsent_row( $state );
		}

		$c = $this->connection();
		$c->save( $this->form( array( 'refresh_on' => true ) + array( 'preview_on' => true ) ) );
		Settings::update_state( array( 'last_call' => array( 'kind' => 'refused' ) ) );
		$c->disconnect();

		$this->assertFalse( get_option( Secret::OPTION ) );
		$settings = Settings::get();
		$this->assertSame( '', $settings['frontend_url'] );
		$this->assertFalse( $settings['refresh_on'] || $settings['preview_on'] || $settings['has_secret'] );
		$this->assertFalse( $c->is_connected() );
		$this->assertNull( Settings::state()['last_call'] );
		$this->assertSame( array( 'cancelled', 'cancelled', 'sent' ), $wpdb->get_col( "SELECT state FROM {$table} ORDER BY id" ) );
	}

	public function test_disconnect_works_without_the_table() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'perfheadless_changes' );
		$this->connection()->disconnect();
		$this->assertSame( '', Settings::get()['frontend_url'] );
	}

	public function test_turning_refresh_off_cancels_unsent_changes_and_leaving_it_on_does_not() {
		global $wpdb;
		$table = $wpdb->prefix . 'perfheadless_changes';
		$c     = $this->connection();
		$c->save( $this->form( array( 'refresh_on' => true ) ) );
		Lifecycle::ensure();
		$wpdb->query( "DELETE FROM {$table}" );
		$this->unsent_row( 'waiting' );

		$both = array(
			'refresh_on' => true,
			'preview_on' => true,
		);
		$c->save( $this->form( $both ) );
		$this->assertSame( 'waiting', $wpdb->get_var( "SELECT state FROM {$table}" ) );

		$c->save( $this->form( array( 'refresh_on' => false ) ) );
		$this->assertSame( 'cancelled', $wpdb->get_var( "SELECT state FROM {$table}" ) );
	}

	public function test_saving_makes_waiting_changes_due_now_and_starts_the_send_job() {
		global $wpdb;
		update_option( 'permalink_structure', '/%postname%/' );
		\Performant\HeadlessToolkit\Core\Jobs::use_runner( \Performant\HeadlessToolkit\Core\Jobs::WP_CRON );
		\Performant\HeadlessToolkit\Core\Jobs::unschedule_all();
		Lifecycle::ensure();
		$this->unsent_row( 'waiting' );
		$this->unsent_row( 'waiting' );
		$table = $wpdb->prefix . 'perfheadless_changes';
		$wpdb->query( "UPDATE {$table} SET next_try = '2099-01-01 00:00:00'" );

		$this->assertNotWPError( $this->connection()->save( $this->form( array( 'refresh_on' => true ) ) ) );

		$this->assertSame( '2', $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE next_try <= UTC_TIMESTAMP()" ) );
		$this->assertNotFalse( wp_next_scheduled( 'perfheadless_job_send' ) );
		\Performant\HeadlessToolkit\Core\Jobs::unschedule_all();
		\Performant\HeadlessToolkit\Core\Jobs::use_runner( null );
	}
}
