<?php
/**
 * Covers Map: build, store and serve the redirect list (SPEC F4 "The list", §10).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Redirects;

use Performant\HeadlessToolkit\Changes\Watcher;
use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Redirects\Map;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Tests\Lab;
use Performant\HeadlessToolkit\Tests\LabTestCase;

/**
 * Rows are seeded straight into the table.
 */
class MapTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Map::MAP_OPTION );
		delete_option( Map::VERSION_OPTION );
		update_option( 'permalink_structure', '/%postname%/' );
		Lifecycle::ensure();
	}

	public function tear_down() {
		$this->drop_tables();
		parent::tear_down();
	}

	private function drop_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $name ); // phpcs:ignore WordPress.DB
		}
		delete_option( Lifecycle::VERSION_OPTION );
	}

	private function connect( bool $redirects, bool $refresh ): void {
		$connection = new Connection( new Secret(), fn() => array( '93.184.216.34' ) );
		$this->assertNotWPError(
			$connection->save(
				array(
					'frontend_url' => Lab::url(),
					'secret'       => self::SECRET,
					'redirects_on' => $redirects,
					'refresh_on'   => $refresh,
				)
			)
		);
	}

	private function seed( string $source, string $destination, bool $permanent ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			$wpdb->prefix . 'perfheadless_redirects',
			array(
				'source_hash'      => md5( $source ),
				'source'           => $source,
				'destination'      => $destination,
				'destination_hash' => md5( $destination ),
				'permanent'        => (int) $permanent,
				'origin'           => 'manual',
				'object_id'        => 0,
				'created'          => current_time( 'mysql', true ),
			)
		);
	}

	private function changes(): array {
		global $wpdb;
		return (array) $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}perfheadless_changes", ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	private function autoload( string $option ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) ); // phpcs:ignore WordPress.DB
	}

	public function test_rebuild_stores_the_list_in_id_order_with_autoload_off() {
		$this->seed( '/hello', '/hello-world/', true );
		$this->seed( '/old-page', '/new-page/', false );

		$this->assertTrue( Map::rebuild() );

		$version = md5( '{"/hello":{"destination":"/hello-world/","permanent":true},"/old-page":{"destination":"/new-page/","permanent":false}}' );
		$this->assertSame(
			'{"version":"' . $version . '","count":2,"redirects":{"/hello":{"destination":"/hello-world/","permanent":true},"/old-page":{"destination":"/new-page/","permanent":false}}}',
			get_option( Map::MAP_OPTION )
		);
		$this->assertSame( $version, get_option( Map::VERSION_OPTION ) );
		$this->assertContains( $this->autoload( Map::MAP_OPTION ), array( 'off', 'no' ) );
		$this->assertContains( $this->autoload( Map::VERSION_OPTION ), array( 'off', 'no' ) );
	}

	public function test_an_empty_table_stores_an_object_and_a_zero_count() {
		Map::rebuild();

		$json = (string) get_option( Map::MAP_OPTION );
		$this->assertStringContainsString( '"redirects":{}', $json );
		$this->assertStringContainsString( '"count":0', $json );
	}

	public function test_the_version_changes_only_with_the_list() {
		$this->seed( '/a', '/b/', true );
		Map::rebuild();
		$first = get_option( Map::VERSION_OPTION );
		Map::rebuild();
		$this->assertSame( $first, get_option( Map::VERSION_OPTION ) );

		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'perfheadless_redirects', array( 'destination' => '/c/' ), array( 'source' => '/a' ) ); // phpcs:ignore WordPress.DB
		Map::rebuild();
		$this->assertNotSame( $first, get_option( Map::VERSION_OPTION ) );
	}

	public function test_a_changed_list_queues_one_redirects_change_when_both_are_on() {
		$this->connect( true, true );
		$this->seed( '/a', '/b/', true );
		Map::rebuild();

		$rows = $this->changes();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'redirects', $rows[0]['reason'] );
		$this->assertSame( 'queued', $rows[0]['state'] );
		$this->assertSame( '[]', $rows[0]['paths'] );
		$this->assertSame( '["redirects"]', $rows[0]['tags'] );

		$this->seed( '/c', '/d/', true );
		Map::rebuild();
		$this->assertCount( 1, $this->changes() );
	}

	public function test_no_change_with_refresh_off_or_an_unchanged_version() {
		$this->connect( true, false );
		$this->seed( '/a', '/b/', true );
		Map::rebuild();
		$this->assertCount( 0, $this->changes() );

		$this->connect( true, true );
		Map::rebuild();
		$this->assertCount( 0, $this->changes() );
	}

	/**
	 * Run $work and count the queries issued from our Redirects code, and those that touch our tables.
	 *
	 * @param callable $work What to run.
	 * @return int[] Queries of ours, queries reading a perfheadless_ table.
	 */
	private function count_queries( callable $work ): array {
		$ours   = 0;
		$tables = 0;
		$count  = static function ( $query ) use ( &$ours, &$tables ) {
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				if ( isset( $frame['file'] ) && str_contains( $frame['file'], '/src/Redirects/' ) ) {
					++$ours;
					if ( str_contains( $query, 'perfheadless_redirects' ) || str_contains( $query, 'perfheadless_changes' ) || str_contains( $query, 'perfheadless_log' ) ) {
						++$tables;
					}
					break;
				}
			}
			return $query;
		};
		add_filter( 'query', $count );
		$work();
		remove_filter( 'query', $count );

		return array( $ours, $tables );
	}

	public function test_budget_at_5000_redirects() {
		global $wpdb;
		$values = array();
		for ( $i = 1; $i <= 5000; $i++ ) {
			$values[] = $wpdb->prepare( "(%s, %s, %s, %s, 1, 'auto', 0, %s)", md5( "/s$i" ), "/s$i", "/d$i/", md5( "/d$i/" ), '2026-01-01 00:00:00' );
		}
		$wpdb->query( "INSERT INTO {$wpdb->prefix}perfheadless_redirects (source_hash, source, destination, destination_hash, permanent, origin, object_id, created) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB
		$this->connect( true, false );

		list( $ours ) = $this->count_queries( array( Map::class, 'rebuild' ) );
		$this->assertLessThanOrEqual( 3, $ours );

		wp_cache_flush();
		list( $ours, $tables ) = $this->count_queries( fn() => ( new Map() )->serve( new \WP_REST_Request( 'GET', '/performant-headless/v1/redirects' ) ) );
		$this->assertLessThanOrEqual( 2, $ours );
		$this->assertSame( 0, $tables );
	}

	public function test_a_term_rename_puts_the_old_address_in_the_stored_list() {
		$cat     = self::factory()->category->create( array( 'slug' => 'news' ) );
		$watcher = new Watcher();
		$watcher->register();
		wp_update_term( $cat, 'category', array( 'slug' => 'latest' ) );
		$watcher->flush();
		remove_action( 'shutdown', array( $watcher, 'flush' ), 5 );

		$list = json_decode( (string) get_option( Map::MAP_OPTION ), true );
		$this->assertSame( '/category/latest/', $list['redirects']['/category/news']['destination'] );
		$this->assertTrue( $list['redirects']['/category/news']['permanent'] );
	}
}
