<?php
/**
 * Covers PublicRedirect: when a visitor is sent to the frontend (SPEC F5).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\PublicRedirect;
use Performant\HeadlessToolkit\Secret;

/**
 * Covers the PublicRedirect class against the lab.
 */
class PublicRedirectTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	public function set_up() {
		parent::set_up();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		wp_sitemaps_get_server()->register_rewrites();
		$this->set_permalink_structure( '/%postname%/' );
		$this->connect( true );
	}

	public function tear_down() {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		remove_all_filters( 'perfheadless_public_redirect' );
		remove_all_filters( 'perfheadless_public_redirect_status' );
		remove_all_filters( 'home_url' );
		delete_site_option( Lifecycle::CLEANED_OPTION );
		parent::tear_down();
	}

	private function connect( bool $on ): void {
		$connection = new Connection( new Secret(), fn() => array( '93.184.216.34' ) );
		$saved      = $connection->save(
			array(
				'frontend_url'       => Lab::url(),
				'secret'             => self::SECRET,
				'public_redirect_on' => $on,
			)
		);
		$this->assertNotWPError( $saved );
	}

	private function target( string $uri, string $method = 'GET' ): ?string {
		$this->go_to( $uri );
		$_SERVER['REQUEST_URI']    = $uri;
		$_SERVER['REQUEST_METHOD'] = $method;

		return ( new PublicRedirect() )->target();
	}

	public function test_switch_off_does_nothing_and_asks_no_questions(): void {
		$this->connect( false );
		$this->go_to( '/hello/' );
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->assertNull( $this->target( '/hello/' ) );
		foreach ( array_slice( $wpdb->queries ?? array(), $before ) as $q ) {
			$this->assertStringNotContainsString( 'perfheadless_', $q[0] );
		}
	}

	public function test_visitor_is_sent_with_path_and_query(): void {
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->assertSame( Lab::url() . '/hello/?utm=1', $this->target( '/hello/?utm=1' ) );
		foreach ( array_slice( $wpdb->queries ?? array(), $before ) as $q ) {
			$this->assertStringNotContainsString( 'perfheadless_', $q[0] );
		}
		$this->assertSame( 302, ( new PublicRedirect() )->status() );
		$this->assertSame( array(), Lab::requests() );
	}

	public function test_home_path_is_removed(): void {
		$expected = Lab::url() . '/hello/';
		add_filter( 'home_url', fn( $url ) => untrailingslashit( $url ) . '/cms' );
		$this->assertSame( $expected, $this->target( '/cms/hello/' ) );
	}

	public function test_home_path_is_removed_only_as_a_whole_segment(): void {
		$expected = Lab::url() . '/cmsx/';
		add_filter( 'home_url', fn( $url ) => untrailingslashit( $url ) . '/cms' );
		$this->assertSame( $expected, $this->target( '/cmsx/' ) );
	}

	public function test_editor_is_left_alone_and_subscriber_is_sent(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertNull( $this->target( '/hello/' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( Lab::url() . '/hello/', $this->target( '/hello/' ) );
	}

	/**
	 * Requests F5 leaves alone.
	 *
	 * @dataProvider left_alone
	 * @param string $uri    The request URI.
	 * @param string $method The request method.
	 */
	public function test_left_alone( string $uri, string $method = 'GET' ): void {
		$this->assertNull( $this->target( $uri, $method ) );
	}

	public static function left_alone(): array {
		return array(
			'feed'    => array( '/feed/' ),
			'robots'  => array( '/robots.txt' ),
			'sitemap' => array( '/wp-sitemap.xml' ),
			'missing' => array( '/wp-content/uploads/missing.pdf' ),
			'admin'   => array( '/wp-admin/' ),
			'post'    => array( '/', 'POST' ),
		);
	}

	public function test_no_loop_when_frontend_is_this_site(): void {
		$parts = wp_parse_url( home_url() );
		$port  = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		Settings::update( array( 'frontend_url' => $parts['scheme'] . '://' . $parts['host'] . $port . '/lab-frontend' ) );
		$this->assertNull( $this->target( '/lab-frontend/x/' ) );
		$this->assertNotNull( $this->target( '/lab-frontendx/' ) );
	}

	public function test_filter_can_let_a_request_through(): void {
		add_filter( 'perfheadless_public_redirect', fn() => ! is_string( $_SERVER['REQUEST_URI'] ?? null ) || '/landing/' !== $_SERVER['REQUEST_URI'] );
		$this->assertNull( $this->target( '/landing/' ) );
		$this->assertSame( Lab::url() . '/hello/', $this->target( '/hello/' ) );
	}

	public function test_status_filter(): void {
		add_filter( 'perfheadless_public_redirect_status', fn() => 308 );
		$this->assertSame( 308, ( new PublicRedirect() )->status() );
		remove_all_filters( 'perfheadless_public_redirect_status' );
		add_filter( 'perfheadless_public_redirect_status', fn() => 404 );
		$this->assertSame( 302, ( new PublicRedirect() )->status() );
	}

	/**
	 * A cleaned network sends no redirect and makes no query on our tables (SPEC §14). The control assertions show
	 * that the same request is redirected before cleanup and that the query collector sees our table.
	 *
	 * @group multisite
	 */
	public function test_a_cleaned_network_sends_no_redirect_and_makes_no_query_of_ours(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs in the multisite suite.' );
		}
		global $wpdb;
		$this->assertSame(
			1,
			$this->our_table_queries(
				static function () use ( $wpdb ) {
					$wpdb->get_var( "SELECT 1 FROM {$wpdb->prefix}perfheadless_changes LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- a read-only control query.
				}
			),
			'control: the collector sees our table'
		);
		$this->assertNotNull( $this->target( '/hello/' ), 'control: before cleanup the visitor is sent' );

		Lifecycle::cleanup_network();
		$this->assertTrue( Lifecycle::is_cleaned() );
		$redirect = 'not run';
		$queries  = $this->our_table_queries(
			function () use ( &$redirect ) {
				$redirect = $this->target( '/hello/' );
			}
		);
		$this->assertNull( $redirect );
		$this->assertSame( 0, $queries );
	}

	/**
	 * Counts the queries that name one of our tables while the work runs.
	 *
	 * @param callable $work The work to run while counting.
	 */
	private function our_table_queries( callable $work ): int {
		global $wpdb;
		$seen  = 0;
		$count = static function ( $query ) use ( &$seen, $wpdb ) {
			if ( str_contains( $query, $wpdb->prefix . 'perfheadless_' ) ) {
				++$seen;
			}
			return $query;
		};
		add_filter( 'query', $count );
		$work();
		remove_filter( 'query', $count );

		return $seen;
	}

	public function test_plain_permalinks_or_disconnected_do_nothing(): void {
		$this->set_permalink_structure( '' );
		$this->assertNull( $this->target( '/hello/' ) );
		$this->set_permalink_structure( '/%postname%/' );
		Settings::update( array( 'frontend_url' => '' ) );
		$this->assertNull( $this->target( '/hello/' ) );
	}
}
