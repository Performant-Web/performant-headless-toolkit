<?php
/**
 * Covers Changes\Watcher (SPEC §8 F3 "What is watched", "Storing").
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Changes;

use Performant\HeadlessToolkit\Changes\Resolver;
use Performant\HeadlessToolkit\Changes\Rules;
use Performant\HeadlessToolkit\Changes\Watcher;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Secret;
use WP_UnitTestCase;

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing -- short test arrays.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the changes table.

/**
 * Runs the hooks, then Watcher::flush(), and reads the changes table.
 */
class WatcherTest extends WP_UnitTestCase {

	/**
	 * The changes table.
	 *
	 * @var string
	 */
	private string $table = '';

	/**
	 * The watcher under test.
	 *
	 * @var Watcher
	 */
	private Watcher $watcher;

	public function set_up() {
		global $wpdb;
		// DDL commits the suite's transaction, so make the table before it starts (and never drop it here).
		$this->assertTrue( Lifecycle::ensure(), 'The tables exist: ' . wp_json_encode( Settings::state()['table_error'] ?? null ) );
		parent::set_up();
		$this->table = $wpdb->prefix . 'perfheadless_changes';
		$wpdb->query( "DELETE FROM {$this->table}" );
		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies();
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_for_posts', 0 );
		Resolver::flush();
		$this->connect( true );
		$this->watcher = new Watcher();
		$this->watcher->register();
	}

	public function tear_down() {
		Resolver::flush();
		parent::tear_down();
	}

	private function connect( bool $refresh ): void {
		( new Secret() )->store( str_repeat( 'k', 40 ) );
		Settings::update(
			array(
				'frontend_url' => 'https://front.example',
				'refresh_on'   => $refresh,
			)
		);
	}

	private function rows(): array {
		global $wpdb;
		return $wpdb->get_results( "SELECT * FROM {$this->table} ORDER BY id", ARRAY_A );
	}

	private function flush(): array {
		$this->watcher->flush();
		return $this->rows();
	}

	private function paths( array $row ): array {
		return json_decode( $row['paths'], true );
	}

	private function published( string $slug = 'hello', array $args = array() ): int {
		$id = self::factory()->post->create( array_merge( array( 'post_name' => $slug ), $args ) );
		$this->flush();
		$this->clear();
		return $id;
	}

	private function clear(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$this->table}" );
		$this->watcher = new Watcher();
		$this->watcher->register();
	}

	public function test_written_is_what_outbox_wrote_and_zero_with_refresh_off() {
		$this->assertSame( 0, $this->watcher->written() );
		self::factory()->post->create( array( 'post_name' => 'hello' ) );
		$this->watcher->flush();
		$this->assertSame( 1, $this->watcher->written() );

		$this->connect( false );
		$off = new Watcher();
		$off->register();
		self::factory()->post->create( array( 'post_name' => 'other' ) );
		$off->flush();
		$this->assertSame( 0, $off->written() );
	}

	public function test_refresh_off_writes_nothing() {
		$this->connect( false );
		self::factory()->post->create( array( 'post_name' => 'hello' ) );
		$this->assertSame( array(), $this->flush() );
	}

	public function test_publishing_writes_one_queued_change_with_resolvers_lists() {
		$cat  = self::factory()->category->create( array( 'slug' => 'news' ) );
		$id   = self::factory()->post->create(
			array(
				'post_name'     => 'hello',
				'post_category' => array( $cat ),
			)
		);
		$rows = $this->flush();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'queued', $rows[0]['state'] );
		$this->assertSame( 'publish', $rows[0]['reason'] );
		$this->assertSame( array( '/hello/', '/', '/category/news/' ), $this->paths( $rows[0] ) );
		$this->assertSame( array( 'post-' . $id, 'type-post', 'term-' . $cat ), json_decode( $rows[0]['tags'], true ) );
	}

	public function test_slug_change_writes_both_paths_and_one_pair() {
		$id = $this->published();
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => 'hello-world',
			)
		);
		$rows = $this->flush();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'update', $rows[0]['reason'] );
		$this->assertSame( array( '/hello-world/', '/hello/' ), array_slice( $this->paths( $rows[0] ), 0, 2 ) );
		$this->assertSame( array( array( $id, '/hello/', '/hello-world/' ) ), $this->watcher->path_changes() );
	}

	public function test_category_in_permalink_moves_from_wp_update_post_and_rest() {
		$this->set_permalink_structure( '/%category%/%postname%/' );
		$a  = self::factory()->category->create( array( 'slug' => 'aaa' ) );
		$b  = self::factory()->category->create( array( 'slug' => 'bbb' ) );
		$id = $this->published( 'hello', array( 'post_category' => array( $a ) ) );

		wp_update_post(
			array(
				'ID'            => $id,
				'post_category' => array( $b ),
			)
		);
		$rows = $this->flush();
		$this->assertSame( array( '/bbb/hello/', '/aaa/hello/' ), array_slice( $this->paths( $rows[0] ), 0, 2 ) );
		$this->assertSame( array( array( $id, '/aaa/hello/', '/bbb/hello/' ) ), $this->watcher->path_changes() );

		$this->clear();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $id );
		$request->set_body_params( array( 'categories' => array( $a ) ) );
		rest_get_server()->dispatch( $request );
		$rows = $this->flush();
		$this->assertCount( 1, $rows );
		$this->assertSame( array( '/aaa/hello/', '/bbb/hello/' ), array_slice( $this->paths( $rows[0] ), 0, 2 ) );
		$this->assertCount( 1, $this->watcher->path_changes() );
	}

	public function test_nothing_public_writes_nothing() {
		$draft   = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$private = self::factory()->post->create( array( 'post_status' => 'private' ) );
		register_post_type(
			'secret',
			array(
				'public'             => false,
				'publicly_queryable' => true,
			)
		);
		Resolver::flush();
		$secret = self::factory()->post->create( array( 'post_type' => 'secret' ) );
		// Asserted before published() flushes and clears the table, so a row these saves wrote would show here.
		$this->assertSame( array(), $this->flush() );
		// Saves after creation too: an update of a non-public post must not write either.
		foreach ( array( $draft, $private, $secret ) as $id ) {
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => 'Changed',
				)
			);
		}
		$this->assertSame( array(), $this->flush() );
		$id = $this->published();
		wp_save_post_revision( $id );
		wp_create_post_autosave(
			array(
				'post_ID'      => $id,
				'post_type'    => 'post',
				'post_title'   => 'x',
				'post_content' => 'y',
			)
		);
		$this->assertSame( array(), $this->flush() );
	}

	public function test_a_page_is_published_as_a_post_is() {
		self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'about',
			)
		);
		$rows = $this->flush();
		$this->assertSame( 'publish', $rows[0]['reason'] );
		$this->assertSame( '/about/', $this->paths( $rows[0] )[0] );
	}

	public function test_trash_and_delete_use_the_path_before() {
		$cat = self::factory()->category->create( array( 'slug' => 'news' ) );
		$a   = $this->published( 'one' );
		wp_trash_post( $a );
		$rows = $this->flush();
		$this->assertSame( 'unpublish', $rows[0]['reason'] );
		$this->assertSame( '/one/', $this->paths( $rows[0] )[0] );

		$this->clear();
		$b = $this->published( 'two', array( 'post_category' => array( $cat ) ) );
		wp_delete_post( $b, true );
		$rows = $this->flush();
		$this->assertSame( 'delete', $rows[0]['reason'] );
		$this->assertSame( '/two/', $this->paths( $rows[0] )[0] );
		$this->assertContains( '/category/news/', $this->paths( $rows[0] ) );
		$this->assertContains( 'term-' . $cat, json_decode( $rows[0]['tags'], true ) );
	}

	public function test_unpublish_without_a_pre_update_hook_uses_the_published_path() {
		$post = get_post( $this->published( 'hello' ) );
		// Only the status transition, as a plugin or a direct call would fire it: no pre_post_update, no trash.
		wp_transition_post_status( 'draft', 'publish', $post );
		$rows = $this->flush();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'unpublish', $rows[0]['reason'] );
		$this->assertSame( '/hello/', $this->paths( $rows[0] )[0] );
	}

	public function test_term_rename_and_delete() {
		$cat = self::factory()->category->create( array( 'slug' => 'news' ) );
		wp_update_term( $cat, 'category', array( 'name' => 'News!' ) );
		$rows = $this->flush();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'term', $rows[0]['reason'] );
		$this->assertSame( array( '/category/news/' ), $this->paths( $rows[0] ) );

		$this->clear();
		wp_delete_term( $cat, 'category' );
		$rows = $this->flush();
		$this->assertCount( 1, $rows );
		$this->assertSame( array( '/category/news/' ), $this->paths( $rows[0] ) );
	}

	private function redirect_rows(): array {
		global $wpdb;
		$redirects = Lifecycle::table( 'perfheadless_redirects' );
		return $wpdb->get_results( "SELECT source, destination, permanent, origin, object_id FROM {$redirects} ORDER BY source", ARRAY_A );
	}

	private function rename_term( int $term_id, string $slug ): void {
		wp_update_term( $term_id, 'category', array( 'slug' => $slug ) );
		$this->flush();
		$this->clear();
	}

	public function test_a_term_slug_change_records_one_automatic_redirect() {
		$cat = self::factory()->category->create( array( 'slug' => 'news' ) );
		$this->flush();
		$this->clear();
		$this->rename_term( $cat, 'latest' );
		$this->assertSame(
			array(
				array(
					'source'      => '/category/news',
					'destination' => '/category/latest/',
					'permanent'   => '1',
					'origin'      => 'auto',
					'object_id'   => '0',
				),
			),
			$this->redirect_rows()
		);

		$this->rename_term( $cat, 'updates' );
		$rows = $this->redirect_rows();
		$this->assertSame( array( '/category/latest', '/category/news' ), array_column( $rows, 'source' ) );
		$this->assertSame( array( '/category/updates/', '/category/updates/' ), array_column( $rows, 'destination' ) );

		$this->rename_term( $cat, 'news' );
		$this->assertNotContains( '/category/news', array_column( $this->redirect_rows(), 'source' ) );
	}

	public function test_three_term_slug_changes_in_one_request_make_one_row() {
		$cat = self::factory()->category->create( array( 'slug' => 'news' ) );
		$this->flush();
		$this->clear();
		wp_update_term( $cat, 'category', array( 'slug' => 'a' ) );
		wp_update_term( $cat, 'category', array( 'slug' => 'b' ) );
		wp_update_term( $cat, 'category', array( 'slug' => 'c' ) );
		$this->flush();
		$rows = $this->redirect_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( '/category/news', $rows[0]['source'] );
		$this->assertSame( '/category/c/', $rows[0]['destination'] );
	}

	public function test_a_term_rename_carries_the_old_path_in_the_change() {
		$cat = self::factory()->category->create( array( 'slug' => 'news' ) );
		$this->flush();
		$this->clear();
		wp_update_term( $cat, 'category', array( 'slug' => 'latest' ) );
		$rows = $this->flush();
		$this->assertCount( 1, $rows );
		$this->assertSame( array( '/category/latest/', '/category/news/' ), $this->paths( $rows[0] ) );
		$this->assertSame( array( 'term-' . $cat, 'tax-category' ), json_decode( $rows[0]['tags'], true ) );
	}

	public function test_a_description_change_adds_no_redirect() {
		$cat = self::factory()->category->create( array( 'slug' => 'news' ) );
		$this->flush();
		$this->clear();
		wp_update_term( $cat, 'category', array( 'description' => 'About' ) );
		$this->flush();
		$this->assertSame( array(), $this->redirect_rows() );
	}

	public function test_deleting_a_term_keeps_its_row_and_leaves_a_post_row_alone() {
		global $wpdb;
		$redirects = Lifecycle::table( 'perfheadless_redirects' );
		$wpdb->insert(
			$redirects,
			array(
				'source_hash'      => md5( '/hello' ),
				'source'           => '/hello',
				'destination'      => '/hi/',
				'destination_hash' => md5( '/hi/' ),
				'permanent'        => 1,
				'origin'           => 'auto',
				'object_id'        => 123,
				'created'          => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$cat = self::factory()->category->create( array( 'slug' => 'news' ) );
		$this->flush();
		$this->clear();
		$this->rename_term( $cat, 'latest' );
		$before = $this->redirect_rows();
		$this->assertSame( array( '0', '123' ), array_column( $before, 'object_id' ) );

		wp_delete_term( $cat, 'category' );
		$this->flush();
		$this->assertSame( $before, $this->redirect_rows() );
	}

	public function test_a_term_of_a_non_public_taxonomy_adds_no_redirect() {
		register_taxonomy( 'secret', 'post', array( 'public' => false, 'rewrite' => array( 'slug' => 'secret' ) ) );
		Resolver::flush();
		$term = self::factory()->term->create( array( 'taxonomy' => 'secret', 'slug' => 'a' ) );
		$this->flush();
		$this->clear();
		wp_update_term( $term, 'secret', array( 'slug' => 'b' ) );
		$this->flush();
		unregister_taxonomy( 'secret' );
		Resolver::flush();
		$this->assertSame( array(), $this->redirect_rows() );
	}

	public function test_a_term_rename_is_recorded_with_the_list_not_published() {
		Settings::update( array( 'redirects_on' => false ) );
		$this->assertSame( 404, rest_do_request( new \WP_REST_Request( 'GET', '/performant-headless/v1/redirects' ) )->get_status() );
		$cat = self::factory()->category->create( array( 'slug' => 'news' ) );
		$this->flush();
		$this->clear();
		$this->rename_term( $cat, 'latest' );
		$this->assertSame( array( '/category/news' ), array_column( $this->redirect_rows(), 'source' ) );
	}

	public function test_a_moved_hierarchical_term_redirects_only_itself() {
		register_taxonomy( 'topic', 'post', array( 'public' => true, 'hierarchical' => true, 'rewrite' => array( 'slug' => 'topic', 'hierarchical' => true ) ) );
		Resolver::flush();
		$a = self::factory()->term->create( array( 'taxonomy' => 'topic', 'slug' => 'a' ) );
		$b = self::factory()->term->create( array( 'taxonomy' => 'topic', 'slug' => 'b' ) );
		self::factory()->term->create( array( 'taxonomy' => 'topic', 'slug' => 'kid', 'parent' => $b ) );
		$this->flush();
		$this->clear();
		wp_update_term( $b, 'topic', array( 'parent' => $a ) );
		$this->flush();
		$rows = $this->redirect_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( '/topic/b', $rows[0]['source'] );
		$this->assertSame( '/topic/a/b/', $rows[0]['destination'] );
		unregister_taxonomy( 'topic' );
	}

	public function test_a_term_rename_at_the_cap_adds_no_row_and_costs_few_queries() {
		global $wpdb;
		$redirects = Lifecycle::table( 'perfheadless_redirects' );
		$cat       = self::factory()->category->create( array( 'slug' => 'news' ) );
		$this->flush();
		$this->clear();
		$this->connect( false ); // Only the redirect rows and the list are counted (SPEC §10b).
		add_filter( 'perfheadless_max_redirects', fn() => 1 );
		$wpdb->insert(
			$redirects,
			array(
				'source_hash'      => md5( '/x' ),
				'source'           => '/x',
				'destination'      => '/y/',
				'destination_hash' => md5( '/y/' ),
				'permanent'        => 1,
				'origin'           => 'auto',
				'object_id'        => 123,
				'created'          => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$seen = 0;
		add_filter(
			'query',
			function ( $sql ) use ( &$seen ) {
				if ( false !== strpos( $sql, 'perfheadless_redirects' ) || false !== strpos( $sql, 'perfheadless_log' ) ) {
					++$seen;
				}
				return $sql;
			}
		);
		wp_update_term( $cat, 'category', array( 'slug' => 'latest' ) );
		$this->watcher->flush();
		$this->assertLessThanOrEqual( 8, $seen );
		$this->assertSame( array( '/x' ), array_column( $this->redirect_rows(), 'source' ) );
		$this->assertSame( '123', $this->redirect_rows()[0]['object_id'] );
	}

	public function test_plain_permalinks_record_no_term_redirect() {
		$cat = self::factory()->category->create( array( 'slug' => 'news' ) );
		$this->set_permalink_structure( '' );
		$watcher = new Watcher();
		$watcher->register();
		wp_update_term( $cat, 'category', array( 'slug' => 'latest' ) );
		$watcher->flush();
		$this->assertSame( array(), $this->redirect_rows() );
	}

	public function test_a_term_removed_in_the_same_request_is_added() {
		$cat   = self::factory()->category->create( array( 'slug' => 'news' ) );
		$other = self::factory()->category->create( array( 'slug' => 'other' ) );
		$id    = $this->published( 'hello', array( 'post_category' => array( $cat, $other ) ) );
		wp_set_post_categories( $id, array( $other ) );
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'New',
			)
		);
		$rows = $this->flush();
		$this->assertContains( '/category/news/', $this->paths( $rows[0] ) );
		$this->assertContains( 'term-' . $cat, json_decode( $rows[0]['tags'], true ) );
	}

	public function test_three_saves_one_change_and_scheduled_going_live() {
		$id = $this->published();
		for ( $i = 0; $i < 3; $i++ ) {
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => 'T' . $i,
				)
			);
		}
		$rows = $this->flush();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'update', $rows[0]['reason'] );

		$this->clear();
		$future = self::factory()->post->create(
			array(
				'post_name'   => 'later',
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$this->assertSame( array(), $this->flush() );
		wp_publish_post( $future );
		$rows = $this->flush();
		$this->assertSame( 'publish', $rows[0]['reason'] );
	}

	public function test_plain_permalinks_add_no_hook() {
		$this->set_permalink_structure( '' );
		remove_all_actions( 'pre_post_update' );
		remove_all_actions( 'shutdown' );
		( new Watcher() )->register();
		$this->assertFalse( has_action( 'pre_post_update' ) );
		$this->assertFalse( has_action( 'shutdown' ) );
	}

	public function test_a_second_flush_gives_the_store_the_same_move_only_once() {
		global $wpdb;
		$redirects = Lifecycle::table( 'perfheadless_redirects' );
		$id        = $this->published( 'hello' );
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => 'renamed',
			)
		);
		$this->flush();
		$this->assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$redirects}" ) );
		// Store must not see the move again: a row removed by hand stays removed.
		$wpdb->query( "DELETE FROM {$redirects}" );
		$this->flush();
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$redirects}" ) );
	}

	public function test_a_save_runs_no_query_on_our_tables() {
		$id   = $this->published();
		$seen = array();
		add_filter(
			'query',
			function ( $sql ) use ( &$seen ) {
				if ( false !== strpos( $sql, 'perfheadless_' ) ) {
					$seen[] = $sql;
				}
				return $sql;
			}
		);
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Changed',
			)
		);
		$this->assertSame( array(), $seen );
	}

	public function test_a_rule_is_used_only_with_refresh_on() {
		Rules::save( array( 'post' => array( 'paths' => array( '/blog/{slug}/' ) ) ) );
		$this->connect( false );
		self::factory()->post->create( array( 'post_name' => 'hello' ) );
		$this->assertSame( array(), $this->flush() );

		$this->connect( true );
		$this->clear();
		self::factory()->post->create( array( 'post_name' => 'second' ) );
		$rows = $this->flush();
		$this->assertContains( '/blog/second/', $this->paths( $rows[0] ) );
	}

	public function test_a_rule_saved_later_leaves_a_queued_row_alone() {
		self::factory()->post->create( array( 'post_name' => 'hello' ) );
		$before = $this->flush();
		Rules::save( array( 'post' => array( 'paths' => array( '/blog/{slug}/' ) ) ) );
		$after = $this->rows();
		$this->assertSame( $this->paths( $before[0] ), $this->paths( $after[0] ) );
		$this->assertNotContains( '/blog/hello/', $this->paths( $after[0] ) );
	}

	public function test_a_rule_costs_at_most_one_query_of_ours() {
		$count = function ( string $slug ): int {
			$ours   = array();
			$filter = static function ( $sql ) use ( &$ours ) {
				if ( str_contains( (string) $sql, 'perfheadless_' ) ) {
					$ours[] = $sql;
				}
				return $sql;
			};
			add_filter( 'query', $filter );
			self::factory()->post->create( array( 'post_name' => $slug ) );
			$this->watcher->flush();
			remove_filter( 'query', $filter );
			return count( $ours );
		};
		$this->published( 'warm' );
		wp_cache_flush();
		$without = $count( 'plain' );
		$this->clear();
		wp_cache_flush();
		Rules::save( array( 'post' => array( 'paths' => array( '/blog/{slug}/' ), 'tags' => array( 'slug-{slug}' ) ) ) );
		wp_cache_flush();
		$with = $count( 'ruled' );
		$this->assertLessThanOrEqual( $without + 1, $with );
	}
}
