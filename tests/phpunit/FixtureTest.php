<?php
/**
 * Covers the product fixture (tests/fixtures/headless.php, SPEC §12).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use WP_UnitTestCase;

/**
 * Covers the fixture's content, its post types, its idempotence and its remove mode.
 */
class FixtureTest extends WP_UnitTestCase {

	/**
	 * Create (or find) the fixture and return its ids.
	 *
	 * @return array
	 */
	private function fixture(): array {
		return require dirname( __DIR__ ) . '/fixtures/headless.php';
	}

	public function test_creates_twelve_published_posts_in_two_categories() {
		$ids = $this->fixture();
		$this->assertCount( 12, $ids['posts'] );
		$this->assertCount( 2, $ids['categories'] );
		foreach ( $ids['posts'] as $id ) {
			$this->assertSame( 'publish', get_post_status( $id ) );
		}
	}

	public function test_odd_posts_are_news_and_even_posts_are_guides() {
		$ids   = $this->fixture();
		$news  = get_term_by( 'slug', 'lab-news', 'category' );
		$guide = get_term_by( 'slug', 'lab-guides', 'category' );
		$this->assertTrue( has_term( $news->term_id, 'category', $ids['posts'][0] ) );
		$this->assertTrue( has_term( $guide->term_id, 'category', $ids['posts'][1] ) );
	}

	public function test_page_has_a_published_child_page() {
		$ids = $this->fixture();
		$this->assertSame( 'Lab parent', get_post( $ids['page'] )->post_title );
		$this->assertSame( 'publish', get_post_status( $ids['page'] ) );
		$this->assertSame( $ids['page'], (int) get_post( $ids['child_page'] )->post_parent );
		$this->assertSame( 'publish', get_post_status( $ids['child_page'] ) );
	}

	public function test_the_three_test_post_types_have_their_settings() {
		$ids = $this->fixture();
		$this->assertSame( array( 'perfh_lab_book', 'perfh_lab_norest', 'perfh_lab_hidden' ), $ids['post_types'] );

		$book = get_post_type_object( 'perfh_lab_book' );
		$this->assertTrue( $book->public );
		$this->assertTrue( $book->publicly_queryable );
		$this->assertTrue( $book->has_archive );
		$this->assertTrue( $book->show_in_rest );

		$norest = get_post_type_object( 'perfh_lab_norest' );
		$this->assertTrue( $norest->public );
		$this->assertFalse( $norest->show_in_rest );

		$hidden = get_post_type_object( 'perfh_lab_hidden' );
		$this->assertFalse( $hidden->public );
		$this->assertTrue( $hidden->publicly_queryable );
		$this->assertTrue( $hidden->show_in_rest );
	}

	public function test_each_test_post_type_has_one_published_post() {
		$this->fixture();
		foreach ( array( 'perfh_lab_book', 'perfh_lab_norest', 'perfh_lab_hidden' ) as $type ) {
			$published = get_posts(
				array(
					'post_type'   => $type,
					'post_status' => 'publish',
					'numberposts' => -1,
				)
			);
			$this->assertCount( 1, $published, $type );
		}
	}

	public function test_second_run_returns_the_same_ids_and_adds_no_posts() {
		$first  = $this->fixture();
		$before = wp_count_posts( 'post' )->publish;
		$second = $this->fixture();
		$this->assertSame( $first, $second );
		$this->assertSame( $before, wp_count_posts( 'post' )->publish );
	}

	public function test_remove_leaves_none_of_the_fixture_titles() {
		$this->fixture();
		\perfheadless_fixture_headless( true );

		$types = array( 'post', 'page', 'perfh_lab_book', 'perfh_lab_norest', 'perfh_lab_hidden' );
		$left  = get_posts(
			array(
				'post_type'   => $types,
				'post_status' => 'any',
				'numberposts' => -1,
			)
		);
		foreach ( $left as $post ) {
			$this->assertStringStartsNotWith( 'Lab ', $post->post_title );
		}
		$this->assertFalse( get_term_by( 'slug', 'lab-news', 'category' ) );
		$this->assertFalse( get_term_by( 'slug', 'lab-guides', 'category' ) );
	}

	public function test_running_twice_leaves_one_of_each_v02_extra() {
		$this->fixture();
		$ids = $this->fixture();

		$about = get_posts(
			array(
				'post_type'   => 'page',
				'name'        => 'about',
				'post_status' => 'any',
			)
		);
		$this->assertCount( 1, $about );
		$this->assertSame( $ids['about'], $about[0]->ID );
		$this->assertSame( $ids['about'], (int) get_post( $ids['team'] )->post_parent );
		$this->assertSame( $ids['team'], (int) get_post( $ids['jo'] )->post_parent );
		$this->assertSame( 'about/team/jo', get_page_uri( $ids['jo'] ) );

		$this->assertSame( 'hello-world', get_post( $ids['renamed_post'] )->post_name );
		$this->assertSame( array( 'hello' ), get_post_meta( $ids['renamed_post'], '_wp_old_slug', false ) );

		$this->assertFalse( get_term_by( 'slug', 'news', 'category' ) );
		$this->assertSame( $ids['renamed_term'], get_term_by( 'slug', 'latest', 'category' )->term_id );
		$latest = get_terms(
			array(
				'taxonomy'   => 'category',
				'slug'       => 'latest',
				'hide_empty' => false,
			)
		);
		$this->assertCount( 1, $latest );
	}

	public function test_the_draft_has_an_author_a_featured_image_and_two_categories() {
		$this->fixture();
		$ids   = $this->fixture();
		$draft = get_post( $ids['draft'] );
		$this->assertSame( 'draft', $draft->post_status );
		$this->assertSame( $ids['author'], (int) $draft->post_author );
		$this->assertSame( $ids['image'], (int) get_post_thumbnail_id( $draft ) );
		$this->assertSame( 'attachment', get_post_type( $ids['image'] ) );
		$this->assertCount( 2, wp_get_post_categories( $ids['draft'] ) );
		$drafts = get_posts(
			array(
				'name'        => 'lab-draft',
				'post_status' => 'draft',
			)
		);
		$this->assertCount( 1, $drafts );
	}

	public function test_remove_deletes_the_v02_extras_too() {
		$ids = $this->fixture();
		\perfheadless_fixture_headless( true );
		foreach ( array( 'about', 'team', 'jo', 'renamed_post', 'draft', 'image' ) as $key ) {
			$this->assertNull( get_post( $ids[ $key ] ), $key );
		}
		$this->assertFalse( get_term_by( 'slug', 'latest', 'category' ) );
		$this->assertFalse( get_user_by( 'login', 'lab-author' ) );
	}
}
