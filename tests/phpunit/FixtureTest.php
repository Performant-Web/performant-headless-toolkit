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
}
