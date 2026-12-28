<?php
/**
 * Covers Store: the redirect rules (SPEC F4, §10, P7).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Redirects;

use Performant\HeadlessToolkit\Changes\Watcher;
use Performant\HeadlessToolkit\Core\Events;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Redirects\Map;
use Performant\HeadlessToolkit\Redirects\Store;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Status;
use Performant\HeadlessToolkit\Connection;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- our own tables.

/**
 * Renames real posts and flushes a Watcher, as shutdown would.
 */
class StoreTest extends WP_UnitTestCase {

	/**
	 * The redirects table.
	 *
	 * @var string
	 */
	private string $table = '';

	/**
	 * The post under test.
	 *
	 * @var int
	 */
	private int $post_id = 0;

	public function set_up() {
		global $wpdb;
		$this->assertTrue( Lifecycle::ensure(), 'The tables exist: ' . wp_json_encode( Settings::state()['table_error'] ?? null ) ); // DDL commits, so before the transaction starts.
		parent::set_up();
		$this->table = $wpdb->prefix . 'perfheadless_redirects';
		$wpdb->query( "DELETE FROM {$this->table}" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}perfheadless_log" );
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		remove_all_filters( 'perfheadless_max_redirects' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->post_id = self::factory()->post->create(
			array(
				'post_name'   => 'hello',
				'post_status' => 'publish',
			)
		);
	}

	private function rename( string $slug, ?int $id = null, array $more = array() ): void {
		$watcher = new Watcher();
		$watcher->register();
		wp_update_post(
			array_merge(
				array(
					'ID'        => $id ?? $this->post_id,
					'post_name' => $slug,
				),
				$more
			)
		);
		$watcher->flush();
		remove_action( 'shutdown', array( $watcher, 'flush' ), 5 );
	}

	/**
	 * Every row as source => destination.
	 *
	 * @return array<string, string>
	 */
	private function rows(): array {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( "SELECT source, destination FROM {$this->table} ORDER BY id", ARRAY_A ) as $row ) {
			$out[ $row['source'] ] = $row['destination'];
		}
		return $out;
	}

	private function row_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table}" );
	}

	public function test_a_rename_records_one_row_and_the_map() {
		$this->rename( 'hello-world' );

		global $wpdb;
		$row = $wpdb->get_row( "SELECT * FROM {$this->table}", ARRAY_A );
		$this->assertSame( '/hello', $row['source'] );
		$this->assertSame( '/hello-world/', $row['destination'] );
		$this->assertSame( '1', $row['permanent'] );
		$this->assertSame( 'auto', $row['origin'] );
		$this->assertSame( (string) $this->post_id, $row['object_id'] );
		$this->assertStringContainsString( '"/hello":{"destination":"/hello-world/","permanent":true}', (string) get_option( Map::MAP_OPTION ) );
	}

	public function test_renames_point_every_old_address_at_the_newest_and_back_clears() {
		$this->rename( 'hello-world' );
		$this->rename( 'hello-there' );
		$this->assertSame(
			array(
				'/hello'       => '/hello-there/',
				'/hello-world' => '/hello-there/',
			),
			$this->rows()
		);

		$this->rename( 'hello' );
		$this->assertSame(
			array(
				'/hello-world' => '/hello/',
				'/hello-there' => '/hello/',
			),
			$this->rows()
		);
	}

	/**
	 * Every sequence of three slugs.
	 *
	 * @return array<string, array{0: string[]}>
	 */
	public static function sequences(): array {
		$cases = array();
		foreach ( array( 'a', 'b', 'c' ) as $x ) {
			foreach ( array( 'a', 'b', 'c' ) as $y ) {
				foreach ( array( 'a', 'b', 'c' ) as $z ) {
					$cases[ "$x$y$z" ] = array( array( $x, $y, $z ) );
				}
			}
		}
		return $cases;
	}

	/**
	 * No chain, no loop.
	 *
	 * @dataProvider sequences
	 * @param string[] $slugs Three slugs in turn.
	 */
	public function test_no_chain_and_no_loop_after_three_renames( array $slugs ) {
		$this->rename( 'a' );
		foreach ( $slugs as $slug ) {
			$this->rename( $slug );
		}
		$rows = $this->rows();
		foreach ( $rows as $source => $destination ) {
			$this->assertNotSame( $source, untrailingslashit( $destination ), 'loop' );
			$this->assertArrayNotHasKey( untrailingslashit( $destination ), $rows, 'chain' );
		}
	}

	public function test_drafts_same_path_and_trash_change_nothing() {
		$draft = self::factory()->post->create(
			array(
				'post_name'   => 'draft-one',
				'post_status' => 'draft',
			)
		);
		$this->rename( 'draft-two', $draft );
		$this->rename( 'hello' );
		$this->assertSame( array(), $this->rows() );

		wp_trash_post( $this->post_id );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_a_rename_records_when_the_site_is_not_connected() {
		$this->assertFalse( get_option( Settings::OPTION ) );
		$this->rename( 'moved' );
		$this->assertSame( array( '/hello' => '/moved/' ), $this->rows() );
	}

	public function test_find_returns_the_id_with_or_without_the_slash() {
		$store = new Store();
		$id    = $store->add( '/old-page', '/new/', false );
		$this->assertSame( $id, $store->find( '/old-page' ) );
		$this->assertSame( $id, $store->find( '/old-page/' ) );
		$this->assertNull( $store->find( '/unknown' ) );
	}

	public function test_add_stores_a_manual_row() {
		$store = new Store();
		$id    = $store->add( '/old-page/', '/new-page/', true );
		$this->assertIsInt( $id );

		global $wpdb;
		$row = $wpdb->get_row( "SELECT * FROM {$this->table}", ARRAY_A );
		$this->assertSame( '/old-page', $row['source'] );
		$this->assertSame( '0', $row['permanent'] );
		$this->assertSame( 'manual', $row['origin'] );

		$this->assertSame( 'perfheadless_redirect_exists', $store->add( '/old-page', '/x/', false )->get_error_code() );
		$this->assertSame( 409, $store->add( '/old-page', '/x/', false )->get_error_data()['status'] );
		$this->assertTrue( $store->delete( $id ) );
		$this->assertFalse( $store->delete( $id ) );
	}

	/**
	 * Bad sources and destinations.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function refusals(): array {
		return array(
			'no slash'     => array( 'old', '/b/', 'perfheadless_bad_source' ),
			'root'         => array( '/', '/b/', 'perfheadless_bad_source' ),
			'query'        => array( '/a?b=1', '/b/', 'perfheadless_bad_source' ),
			'fragment'     => array( '/a#b', '/b/', 'perfheadless_bad_source' ),
			'long source'  => array( '/' . str_repeat( 'a', 1024 ), '/b/', 'perfheadless_bad_source' ),
			'protocol'     => array( '/a', '//evil.example', 'perfheadless_bad_destination' ),
			'ftp'          => array( '/a', 'ftp://x.example/', 'perfheadless_bad_destination' ),
			'relative'     => array( '/a', 'new-page', 'perfheadless_bad_destination' ),
			'long dest'    => array( '/a', '/' . str_repeat( 'a', 2000 ), 'perfheadless_bad_destination' ),
			'same address' => array( '/a', '/a/', 'perfheadless_bad_destination' ),
		);
	}

	/**
	 * Each is refused with its code.
	 *
	 * @dataProvider refusals
	 * @param string $source      Source.
	 * @param string $destination Destination.
	 * @param string $code        Expected code.
	 */
	public function test_add_refuses( string $source, string $destination, string $code ) {
		$error = ( new Store() )->add( $source, $destination, false );
		$this->assertWPError( $error );
		$this->assertSame( $code, $error->get_error_code() );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertSame( 0, $this->row_count() );
	}

	/**
	 * Check gives the same code as add.
	 *
	 * @dataProvider refusals
	 * @param string $source      Source.
	 * @param string $destination Destination.
	 * @param string $code        Expected code.
	 */
	public function test_check_gives_the_same_codes( string $source, string $destination, string $code ) {
		$this->assertSame( $code, ( new Store() )->check( $source, $destination )->get_error_code() );
	}

	public function test_check_passes_a_good_pair_and_add_can_skip_the_rebuild() {
		$store = new Store();
		$this->assertNull( $store->check( '/a', '/b/' ) );
		$before = get_option( Map::MAP_OPTION );
		$this->assertIsInt( $store->add( '/a', '/b/', false, false ) );
		$this->assertSame( 1, $this->row_count() );
		$this->assertSame( $before, get_option( Map::MAP_OPTION ) );
	}

	public function test_the_cap() {
		add_filter( 'perfheadless_max_redirects', fn() => 3 );
		$store = new Store();
		foreach ( array( '/a', '/b', '/c' ) as $source ) {
			$store->add( $source, '/z/', false );
		}
		$error = $store->add( '/d', '/z/', false );
		$this->assertSame( 'perfheadless_redirect_cap', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );

		$this->rename( 'moved' );
		$this->assertSame( 3, $this->row_count() );
		$latest = Events::latest( 1 );
		$this->assertSame( 'redirect', $latest[0]['type'] );
		$data = (array) $latest[0]['data'];
		$this->assertSame( '/hello/', $data['source'] );
		$this->assertSame( '/moved/', $data['destination'] );
	}

	public function test_a_term_rename_at_the_real_cap_adds_nothing_logs_and_turns_the_status_amber() {
		global $wpdb;
		$values = array();
		for ( $i = 1; $i <= Store::DEFAULT_CAP; $i++ ) {
			$values[] = $wpdb->prepare( "(%s, %s, %s, %s, 1, 'auto', 0, %s)", md5( "/s$i" ), "/s$i", "/d$i/", md5( "/d$i/" ), '2026-01-01 00:00:00' );
		}
		$wpdb->query( "INSERT INTO {$this->table} (source_hash, source, destination, destination_hash, permanent, origin, object_id, created) VALUES " . implode( ',', $values ) );
		$cat     = self::factory()->category->create( array( 'slug' => 'news' ) );
		$watcher = new Watcher();
		$watcher->register();
		wp_update_term( $cat, 'category', array( 'slug' => 'latest' ) );
		$watcher->flush();
		remove_action( 'shutdown', array( $watcher, 'flush' ), 5 );

		$this->assertSame( 5000, $this->row_count() );
		$latest = Events::latest( 1 );
		$this->assertSame( 'redirect', $latest[0]['type'] );
		$data = (array) $latest[0]['data'];
		$this->assertSame( '/category/news/', $data['source'] );
		$this->assertSame( '/category/latest/', $data['destination'] );
		$header = ( new Status( new Connection( new Secret() ) ) )->header();
		$this->assertSame( 'amber', $header['colour'] );
		$this->assertSame( '5,000 redirects is the limit. New ones are not being added.', $header['text'] );
	}

	public function test_a_rename_onto_a_stored_source_frees_a_row() {
		add_filter( 'perfheadless_max_redirects', fn() => 3 );
		$store = new Store();
		foreach ( array( '/moved', '/b', '/c' ) as $source ) {
			$store->add( $source, '/z/', false );
		}
		$this->rename( 'moved' );
		$this->assertSame( 3, $this->row_count() );
		$this->assertSame( '/moved/', $this->rows()['/hello'] );
		$this->assertArrayNotHasKey( '/moved', $this->rows() );
	}

	public function test_deleting_a_post_for_good_removes_its_auto_rows_only() {
		$this->rename( 'moved' );
		( new Store() )->add( '/manual', '/z/', false );

		wp_delete_post( $this->post_id, true );

		$this->assertSame( array( '/manual' => '/z/' ), $this->rows() );
	}

	public function test_the_rename_stays_within_the_query_budget() {
		global $wpdb;
		$watcher = new Watcher();
		$watcher->register();
		wp_update_post(
			array(
				'ID'        => $this->post_id,
				'post_name' => 'budget',
			)
		);
		$ours  = 0;
		$table = $wpdb->prefix . 'perfheadless_redirects';
		$count = function ( $query ) use ( &$ours, $table ) {
			if ( false !== strpos( $query, $table ) ) {
				++$ours;
			}
			return $query;
		};
		add_filter( 'query', $count );
		$watcher->flush();
		remove_filter( 'query', $count );
		$this->assertGreaterThan( 0, $ours );
		$this->assertLessThanOrEqual( 8, $ours );
	}

	public function test_a_child_with_an_earlier_redirect_stays_one_hop_when_the_parent_is_renamed() {
		$about = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'about',
			)
		);
		$team  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'team',
				'post_parent' => $about,
			)
		);
		( new Store() )->add( '/old-team', '/about/team/', false );
		$this->rename( 'company', $about );

		$rows = $this->rows();
		$this->assertSame( '/company/team/', $rows['/old-team'] );
		$this->assertSame( '/company/team/', $rows['/about/team'] );
		$this->assertSame( '/company/', $rows['/about'] );
		$this->assertSame( $team, (int) $GLOBALS['wpdb']->get_var( "SELECT object_id FROM {$this->table} WHERE source = '/about/team'" ) );
	}

	public function test_count_is_the_row_count() {
		$this->assertSame( 0, ( new Store() )->count() );
		( new Store() )->add( '/a', '/b', false );
		$this->assertSame( 1, ( new Store() )->count() );
	}

	private function seed( string $source, string $created ): void {
		global $wpdb;
		$wpdb->insert(
			$this->table,
			array(
				'source_hash'      => md5( $source ),
				'source'           => $source,
				'destination'      => '/x',
				'destination_hash' => Store::destination_hash( '/x' ),
				'permanent'        => 1,
				'origin'           => 'manual',
				'object_id'        => 0,
				'created'          => $created,
			)
		);
	}

	public function test_page_lists_newest_first_by_created_then_id(): void {
		$this->seed( '/a', '2026-01-01 00:00:00' );
		$this->seed( '/b', '2026-01-03 00:00:00' );
		$this->seed( '/c', '2026-01-03 00:00:00' );
		$data = ( new Store() )->page( '', 1 );
		$this->assertSame( array( '/c', '/b', '/a' ), array_column( $data['rows'], 'source' ) );
		$this->assertSame( 3, $data['total'] );
	}

	public function test_page_searches_part_of_the_source_and_escapes_wildcards(): void {
		$this->seed( '/old-one', '2026-01-01 00:00:00' );
		$this->seed( '/gold', '2026-01-01 00:00:01' );
		$this->seed( '/new', '2026-01-01 00:00:02' );
		$this->assertSame( 2, ( new Store() )->page( 'old', 1 )['total'] );
		$this->assertSame( 0, ( new Store() )->page( '%', 1 )['total'] );
		$this->assertSame( 0, ( new Store() )->page( 'zzz', 1 )['total'] );
	}

	public function test_page_past_the_last_shows_the_last(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->seed( '/p' . $i, '2026-01-01 00:00:0' . $i );
		}
		$data = ( new Store() )->page( '', 9, 2 );
		$this->assertSame( 2, $data['page'] );
		$this->assertCount( 1, $data['rows'] );
	}
}
