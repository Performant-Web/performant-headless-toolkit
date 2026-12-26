<?php
/**
 * Covers Changes\Children and its use by Watcher, Resolver and Store (SPEC §8b F12).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Changes;

use Performant\HeadlessToolkit\Changes\Resolver;
use Performant\HeadlessToolkit\Changes\Watcher;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Secret;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- our tables.

/**
 * Renames a parent page and reads the redirects and the change.
 */
class ChildrenTest extends WP_UnitTestCase {

	/**
	 * The redirects table.
	 *
	 * @var string
	 */
	private string $redirects = '';

	/**
	 * The changes table.
	 *
	 * @var string
	 */
	private string $changes = '';

	public function set_up() {
		global $wpdb;
		Lifecycle::ensure();
		parent::set_up();
		$this->redirects = $wpdb->prefix . 'perfheadless_redirects';
		$this->changes   = $wpdb->prefix . 'perfheadless_changes';
		foreach ( array( $this->redirects, $this->changes, $wpdb->prefix . 'perfheadless_log' ) as $table ) {
			$wpdb->query( "DELETE FROM {$table}" );
		}
		remove_all_filters( 'perfheadless_max_children' );
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_for_posts', 0 );
		Resolver::flush();
		( new Secret() )->store( str_repeat( 'k', 40 ) );
		Settings::update(
			array(
				'frontend_url' => 'https://front.example',
				'refresh_on'   => true,
			)
		);
	}

	public function tear_down() {
		Resolver::flush();
		parent::tear_down();
	}

	private function page( string $slug, int $parent_id = 0, string $status = 'publish' ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => $slug,
				'post_parent' => $parent_id,
				'post_status' => $status,
			)
		);
	}

	private function save( int $id, array $args ): Watcher {
		remove_all_actions( 'pre_post_update' ); // Watchers of earlier saves must not read twice.
		$watcher = new Watcher();
		$watcher->register();
		wp_update_post( array_merge( array( 'ID' => $id ), $args ) );
		$watcher->flush();
		remove_action( 'shutdown', array( $watcher, 'flush' ), 5 );
		return $watcher;
	}

	private function redirects(): array {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( "SELECT * FROM {$this->redirects} ORDER BY id", ARRAY_A ) as $row ) {
			$out[ $row['source'] ] = $row;
		}
		return $out;
	}

	private function changes(): array {
		global $wpdb;
		return $wpdb->get_results( "SELECT * FROM {$this->changes} ORDER BY id", ARRAY_A );
	}

	public function test_descendants_get_their_own_redirects_and_refresh_lists() {
		$about = $this->page( 'about' );
		$team  = $this->page( 'team', $about );
		$jo    = $this->page( 'jo', $team );
		$this->save( $about, array( 'post_name' => 'company' ) );

		$rows = $this->redirects();
		$this->assertSame( '/company/', $rows['/about']['destination'] );
		$this->assertSame( '/company/team/', $rows['/about/team']['destination'] );
		$this->assertSame( '/company/team/jo/', $rows['/about/team/jo']['destination'] );
		$this->assertSame( array( $about, $team, $jo ), array_map( 'intval', array_column( $rows, 'object_id' ) ) );
		foreach ( $rows as $row ) {
			$this->assertSame( '1', (string) $row['permanent'] );
			$this->assertSame( 'auto', $row['origin'] );
		}

		$change = $this->changes()[0];
		$paths  = json_decode( $change['paths'], true );
		$tags   = json_decode( $change['tags'], true );
		foreach ( array( '/company/', '/about/', '/company/team/', '/about/team/', '/company/team/jo/', '/about/team/jo/' ) as $path ) {
			$this->assertContains( $path, $paths );
		}
		$this->assertContains( 'post-' . $team, $tags );
		$this->assertContains( 'post-' . $jo, $tags );
	}

	public function test_non_public_children_are_skipped_but_the_walk_passes_through_them() {
		$about = $this->page( 'about' );
		$draft = $this->page( 'draft', $about, 'draft' );
		$this->page( 'secret', $about, 'private' );
		$this->page( 'deep', $draft );
		$this->save( $about, array( 'post_name' => 'company' ) );

		$this->assertSame( array( '/about', '/about/draft/deep' ), array_keys( $this->redirects() ) );
	}

	public function test_more_than_the_max_is_cut_logged_and_refreshes_everything() {
		global $wpdb;
		$about = $this->page( 'about' );
		$ids   = array();
		for ( $i = 1; $i <= 250; $i++ ) {
			$ids[] = $this->page( 'c' . $i, $about );
		}
		$this->save( $about, array( 'post_name' => 'company' ) );

		$rows = $this->redirects();
		$this->assertCount( 201, $rows );
		$this->assertArrayHasKey( '/about/c200', $rows );
		$this->assertArrayNotHasKey( '/about/c201', $rows );
		$log = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}perfheadless_log WHERE type = 'children'", ARRAY_A );
		$this->assertCount( 1, $log );
		$all = array_values( array_filter( $this->changes(), fn( $c ) => 'all' === $c['reason'] ) );
		$this->assertCount( 1, $all );
		$this->assertSame( 'queued', $all[0]['state'] );
		$this->assertSame( 'Replaced for 250 child pages', $all[0]['detail'] );
	}

	public function test_same_slug_no_children_and_other_types_change_nothing() {
		$about = $this->page( 'about' );
		$this->page( 'team', $about );
		$this->save( $about, array( 'post_title' => 'About us' ) );
		$this->save( $about, array( 'post_name' => 'about' ) );
		$this->assertSame( array(), $this->redirects() );

		$solo = $this->page( 'solo' );
		$this->save( $solo, array( 'post_name' => 'alone' ) );
		$this->assertSame( array( '/solo' ), array_keys( $this->redirects() ) );
	}

	public function test_renaming_back_removes_the_descendants_rows() {
		$about = $this->page( 'about' );
		$this->page( 'team', $about );
		$this->save( $about, array( 'post_name' => 'company' ) );
		$this->assertCount( 2, $this->redirects() );
		$this->save( $about, array( 'post_name' => 'about' ) );
		$this->assertSame( array( '/company', '/company/team' ), array_keys( $this->redirects() ) );
	}

	public function test_a_save_that_keeps_the_slug_runs_no_descendant_query() {
		$about = $this->page( 'about' );
		$this->page( 'team', $about );
		$tree = 0;
		$spy  = function ( $query ) use ( &$tree ) {
			if ( false !== strpos( $query, 'post_parent, post_status' ) ) {
				++$tree;
			}
			return $query;
		};
		add_filter( 'query', $spy );
		$this->save( $about, array( 'post_title' => 'New title' ) );
		$this->assertSame( 0, $tree );
		$this->save( $about, array( 'post_name' => 'company' ) );
		remove_filter( 'query', $spy );
		$this->assertSame( 1, $tree );
	}

	public function test_200_descendants_cost_at_most_four_queries_of_ours_more() {
		$measure = function ( int $kids ): int {
			global $wpdb;
			$parent = $this->page( 'p' . $kids );
			for ( $i = 1; $i <= $kids; $i++ ) {
				$this->page( 'k' . $i, $parent );
			}
			Settings::update( array( 'refresh_on' => false ) );
			$ours    = 0;
			$count   = function ( $query ) use ( &$ours ) {
				if ( false !== strpos( $query, 'perfheadless_' ) ) {
					++$ours;
				}
				return $query;
			};
			$watcher = new Watcher();
			$watcher->register();
			wp_update_post(
				array(
					'ID'        => $parent,
					'post_name' => 'q' . $kids,
				)
			);
			add_filter( 'query', $count );
			$watcher->flush();
			remove_filter( 'query', $count );
			remove_action( 'shutdown', array( $watcher, 'flush' ), 5 );
			return $ours;
		};

		$none = $measure( 0 );
		$many = $measure( 200 );
		$this->assertLessThanOrEqual( $none + 4, $many );
	}
}
