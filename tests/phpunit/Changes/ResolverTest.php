<?php
/**
 * Covers Changes\Resolver (SPEC §8 F3, §9).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Changes;

use Performant\HeadlessToolkit\Changes\Resolver;
use Performant\HeadlessToolkit\Changes\Rules;
use WP_UnitTestCase;

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing -- short test arrays.

/**
 * Covers tracked types, paths and tags, and the hand-made checks.
 */
class ResolverTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies();
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_for_posts', 0 );
		Resolver::flush();
	}

	public function tear_down() {
		Resolver::flush();
		parent::tear_down();
	}

	private function news() {
		$args = array(
			'name' => 'News',
			'slug' => 'news',
		);
		return self::factory()->category->create( $args );
	}

	private function page( string $slug ) {
		$args = array(
			'post_type' => 'page',
			'post_name' => $slug,
		);
		return get_post( self::factory()->post->create( $args ) );
	}

	private function post_in( array $term_ids, string $slug = 'hello' ) {
		$id = self::factory()->post->create( array( 'post_name' => $slug ) );
		wp_set_object_terms( $id, $term_ids, 'category' );
		return get_post( $id );
	}

	private function lists( array $paths, array $tags ) {
		return array(
			'paths' => $paths,
			'tags'  => $tags,
		);
	}

	public function test_post_in_a_category() {
		$cat  = $this->news();
		$post = $this->post_in( array( $cat ) );
		$res  = Resolver::for_post( $post, 'updated', array( '/hello/' ) );
		$this->assertSame( array( '/hello/', '/', '/category/news/' ), $res['paths'] );
		$this->assertSame( array( 'post-' . $post->ID, 'type-post', 'term-' . $cat ), $res['tags'] );

		$res = Resolver::for_post( $post, 'updated', array( '/hello-world/', '/hello/' ) );
		$this->assertSame( array( '/hello-world/', '/hello/', '/', '/category/news/' ), $res['paths'] );
	}

	public function test_page_posts_page_and_archive() {
		$page = $this->page( 'about' );
		$res  = Resolver::for_post( $page, 'updated', array( Resolver::post_path( $page ) ) );
		$this->assertSame( array( '/about/', '/' ), $res['paths'] );
		$this->assertSame( array( 'post-' . $page->ID, 'type-page' ), $res['tags'] );

		$blog = $this->page( 'blog' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $blog->ID );
		$post = $this->post_in( array(), 'p1' );
		$res  = Resolver::for_post( $post, 'updated', array( '/p1/' ) );
		$this->assertSame( array( '/p1/', '/', '/blog/' ), $res['paths'] );

		$book_args = array(
			'public'      => true,
			'has_archive' => true,
		);
		register_post_type( 'book', $book_args );
		$book = get_post( self::factory()->post->create( array( 'post_type' => 'book' ) ) );
		$res  = Resolver::for_post( $book, 'updated', array() );
		$this->assertContains( '/book/', $res['paths'] );
		unregister_post_type( 'book' );
	}

	public function test_static_front_page_is_slash_once() {
		$front = $this->page( 'home' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', 0 );
		update_option( 'page_on_front', $front->ID );
		$this->assertSame( '/', Resolver::post_path( $front ) );
		$res = Resolver::for_post( $front, 'updated', array( '/' ) );
		$this->assertSame( array( '/' ), $res['paths'] );
	}

	public function test_post_types_and_taxonomies() {
		$queryable_only = array(
			'public'             => false,
			'publicly_queryable' => true,
		);
		$public_only    = array(
			'public'             => true,
			'publicly_queryable' => false,
		);
		register_post_type( 'q_only', $queryable_only );
		register_post_type( 'p_only', $public_only );
		Resolver::flush();
		$types = Resolver::post_types();
		$this->assertContains( 'post', $types );
		$this->assertContains( 'page', $types );
		$this->assertNotContains( 'attachment', $types );
		$this->assertNotContains( 'q_only', $types );
		$this->assertNotContains( 'p_only', $types );
		$this->assertNotContains( 'post_format', Resolver::taxonomies() );

		$remove = static function ( $types ) {
			return array_values( array_diff( $types, array( 'page' ) ) );
		};
		add_filter( 'perfheadless_post_types', $remove );
		Resolver::flush();
		$this->assertNotContains( 'page', Resolver::post_types() );
		remove_filter( 'perfheadless_post_types', $remove );
		unregister_post_type( 'q_only' );
		unregister_post_type( 'p_only' );
	}

	public function test_thirty_categories_and_filter_limits() {
		$ids = self::factory()->category->create_many( 30 );
		sort( $ids );
		$post  = $this->post_in( $ids );
		$res   = Resolver::for_post( $post, 'updated', array() );
		$terms = array_filter(
			$res['tags'],
			static function ( $tag ) {
				return 0 === strpos( $tag, 'term-' );
			}
		);
		$this->assertCount( 20, $terms );
		$this->assertContains( 'term-' . $ids[19], $res['tags'] );
		$this->assertNotContains( 'term-' . $ids[20], $res['tags'] );

		$forty = array();
		for ( $i = 1; $i <= 40; $i++ ) {
			$forty[] = "/p$i/";
		}
		$many = function () use ( $forty ) {
			return $this->lists( $forty, array() );
		};
		add_filter( 'perfheadless_change', $many );
		$this->assertCount( 25, Resolver::for_post( $post, 'updated', array() )['paths'] );
		remove_filter( 'perfheadless_change', $many );

		$none = function () {
			return $this->lists( array(), array() );
		};
		add_filter( 'perfheadless_change', $none );
		$this->assertNull( Resolver::for_post( $post, 'updated', array() ) );
		remove_filter( 'perfheadless_change', $none );
	}

	public function test_path_with_home_subdirectory_and_encoding() {
		// A filter, not update_option(): a stack that defines WP_HOME ignores the option.
		$home = function () {
			return 'https://cms.example.com/wp';
		};
		add_filter( 'pre_option_home', $home, 99 );
		// Path reads home_url(): a stack (object cache, WP_HOME) that changes it after the option leaves the test with its own home.
		$home_url = function () {
			return 'https://cms.example.com/wp';
		};
		add_filter( 'home_url', $home_url, 99 );
		$this->assertSame( '/blog/hello/', Resolver::path( 'https://cms.example.com/wp/blog/hello/' ) );
		$this->assertSame( '/', Resolver::path( 'https://cms.example.com/wp' ) );
		$this->assertSame( '/', Resolver::path( 'https://cms.example.com/wp/' ) );
		$this->assertSame( '', Resolver::path( 'https://other.example.com/wp/x/' ) );
		remove_filter( 'pre_option_home', $home, 99 );
		remove_filter( 'home_url', $home_url, 99 );
		$post = $this->post_in( array(), '%e6%97%a5%e6%9c%ac' );
		$this->assertSame( wp_parse_url( get_permalink( $post ), PHP_URL_PATH ), Resolver::post_path( $post ) );
		$this->assertStringContainsString( '%', Resolver::post_path( $post ) );
	}

	public function test_for_term_and_checks() {
		$cat  = $this->news();
		$term = get_term( $cat );
		$res  = Resolver::for_term( $term, 'term_updated', Resolver::term_path( $term ) );
		$this->assertSame( array( '/category/news/' ), $res['paths'] );
		$this->assertSame( array( 'term-' . $cat, 'tax-category' ), $res['tags'] );

		$this->assertTrue( Resolver::check_path( '/hello/' ) );
		foreach ( array( 'hello', '/a?b', '/a b', '/' . str_repeat( 'a', 1024 ) ) as $bad ) {
			$this->assertWPError( Resolver::check_path( $bad ) );
		}
		$this->assertTrue( Resolver::check_tag( 'post-1' ) );
		foreach ( array( '', 'a b', str_repeat( 'a', 257 ) ) as $bad ) {
			$this->assertWPError( Resolver::check_tag( $bad ) );
		}
	}

	public function test_for_manual() {
		$this->assertSame( $this->lists( array( '/' ), array() ), Resolver::for_manual( array( '/a/' ), array( 't' ), true ) );
		$this->assertSame( $this->lists( array( '/a/' ), array( 't' ) ), Resolver::for_manual( array( '/a/', '/a/' ), array( 't', 't' ), false ) );
	}

	public function test_manual_checks() {
		$ok = Resolver::manual( array( '/hello/', '/hello/' ), array( 't' ), false );
		$this->assertSame( $this->lists( array( '/hello/' ), array( 't' ) ), $ok );
		$this->assertSame( $this->lists( array( '/' ), array() ), Resolver::manual( array( 'bad' ), array( 'a b' ), true ) );

		$cases = array(
			'perfheadless_bad_path'  => array( array( 'hello' ), array() ),
			'perfheadless_bad_path2' => array( array( '/a?b' ), array() ),
			'perfheadless_bad_path3' => array( array( '/a#b' ), array() ),
			'perfheadless_bad_path4' => array( array( '/a b' ), array() ),
			'perfheadless_bad_path5' => array( array( '/' . str_repeat( 'a', 1024 ) ), array() ),
			'perfheadless_bad_tag'   => array( array(), array( 'a b' ) ),
			'perfheadless_bad_tag2'  => array( array(), array( str_repeat( 'a', 257 ) ) ),
			'perfheadless_nothing'   => array( array(), array() ),
			'perfheadless_too_many'  => array( array_map( fn( $i ) => "/p$i/", range( 1, 26 ) ), array() ),
		);
		foreach ( $cases as $code => $args ) {
			$error = Resolver::manual( $args[0], $args[1], false );
			$this->assertWPError( $error );
			$this->assertSame( rtrim( $code, '2345' ), $error->get_error_code() );
		}
		$this->assertSame( 'tags', Resolver::manual( array(), array( 'a b' ), false )->get_error_data()['field'] );
	}

	public function test_rules_add_paths_and_tags_after_the_sensible_ones() {
		Rules::save( array( 'post' => array( 'paths' => array( '/blog/{slug}/' ), 'tags' => array( 'slug-{slug}' ) ) ) );
		$cat  = $this->news();
		$post = $this->post_in( array( $cat ) );
		$res  = Resolver::for_post( $post, 'updated', array( '/hello/' ) );
		$this->assertSame( array( '/hello/', '/', '/category/news/', '/blog/hello/' ), $res['paths'] );
		$this->assertSame( array( 'post-' . $post->ID, 'type-post', 'term-' . $cat, 'slug-hello' ), $res['tags'] );

		$page = $this->page( 'about' );
		$res  = Resolver::for_post( $page, 'updated', array( '/about/' ) );
		$this->assertSame( array( '/about/', '/' ), $res['paths'] );
	}

	public function test_the_cut_falls_on_the_extras_first() {
		$patterns = array_map( fn( $i ) => "/x$i/{id}/", range( 1, 10 ) );
		Rules::save( array( 'post' => array( 'paths' => $patterns ) ) );
		$post = $this->post_in( array(), 'hello' );
		$res  = Resolver::for_post( $post, 'updated', array( '/hello/', '/a/', '/b/' ) );
		$this->assertSame( array( '/hello/', '/a/', '/b/', '/' ), array_slice( $res['paths'], 0, 4 ) );
		$this->assertCount( 14, $res['paths'] );

		$many = self::factory()->category->create_many( 30 );
		$post = $this->post_in( $many, 'many' );
		$res  = Resolver::for_post( $post, 'updated', array( '/many/' ) );
		$this->assertCount( 25, $res['paths'] );
		$this->assertSame( '/many/', $res['paths'][0] );
		$this->assertSame( 'term-' . min( $many ), $res['tags'][2] );
	}

	public function test_a_rule_for_a_type_not_tracked_now_adds_nothing() {
		register_post_type( 'book', array( 'public' => true ) );
		Resolver::flush();
		Rules::save( array( 'book' => array( 'paths' => array( '/b/{id}/' ) ) ) );
		$book = get_post( self::factory()->post->create( array( 'post_type' => 'book' ) ) );
		$this->assertContains( '/b/' . $book->ID . '/', Resolver::for_post( $book, 'updated', array() )['paths'] );

		add_filter( 'perfheadless_post_types', fn( $t ) => array_diff( $t, array( 'book' ) ) );
		Resolver::flush();
		$this->assertNotContains( '/b/' . $book->ID . '/', Resolver::for_post( $book, 'updated', array() )['paths'] );
		unregister_post_type( 'book' );
	}
}
