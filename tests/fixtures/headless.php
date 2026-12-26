<?php
/**
 * Product fixture (SPEC §12, §12b): posts, categories, a page with a child, three test post types, and the v0.2 extras.
 *
 * PHPUnit requires this file. Playwright reads its ids with `wp eval` (tests/e2e/utils/fixture.ts).
 * Running it again finds what it made, by slug, and creates nothing new. Set
 * PERFHEADLESS_FIXTURE_REMOVE=1 to delete what it made.
 *
 * @package Performant\HeadlessToolkit
 */

require_once __DIR__ . '/headless-extras.php';

if ( ! function_exists( 'perfheadless_fixture_headless' ) ) {

	/**
	 * Create the fixture, or delete it.
	 *
	 * @param bool $remove Delete instead of create.
	 * @return array<string, mixed> The ids (see headless-extras.php for the v0.2 keys), or an empty array when removing.
	 */
	function perfheadless_fixture_headless( bool $remove = false ): array {
		if ( $remove ) {
			perfheadless_fixture_remove();
			return array();
		}

		perfheadless_fixture_register_types();
		$ids = array(
			'posts'      => array(),
			'categories' => array(),
			'page'       => 0,
			'child_page' => 0,
			'post_types' => array_keys( perfheadless_fixture_types() ),
		);
		foreach ( perfheadless_fixture_categories() as $slug => $name ) {
			$ids['categories'][] = perfheadless_fixture_term( $slug, $name );
		}
		foreach ( perfheadless_fixture_items() as $item ) {
			$id = perfheadless_fixture_ensure( $item );
			if ( 'post' === $item['type'] ) {
				$ids['posts'][] = $id;
			} elseif ( 'page' === $item['type'] ) {
				$ids[ $item['key'] ] = $id;
			}
		}
		return array_merge( $ids, perfheadless_fixture_extras() );
	}

	/**
	 * The three test post types. Keys are at most 20 characters, WordPress's limit.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	function perfheadless_fixture_types(): array {
		return array(
			'perfh_lab_book'   => array(
				'label'              => 'Lab book',
				'public'             => true,
				'publicly_queryable' => true,
				'has_archive'        => true,
				'show_in_rest'       => true,
			),
			'perfh_lab_norest' => array(
				'label'              => 'Lab norest',
				'public'             => true,
				'publicly_queryable' => true,
				'show_in_rest'       => false,
			),
			'perfh_lab_hidden' => array(
				'label'              => 'Lab hidden',
				'public'             => false,
				'publicly_queryable' => true,
				'show_in_rest'       => true,
			),
		);
	}

	/**
	 * Category slugs and names, in creation order.
	 *
	 * @return array<string, string>
	 */
	function perfheadless_fixture_categories(): array {
		return array(
			'lab-news'   => 'Lab news',
			'lab-guides' => 'Lab guides',
		);
	}

	/**
	 * Everything the fixture publishes, parents before children.
	 *
	 * @return array<int, array{type: string, path: string, title: string, key?: string, category?: string}>
	 */
	function perfheadless_fixture_items(): array {
		$items = array();
		for ( $n = 1; $n <= 12; $n++ ) {
			$items[] = array(
				'type'     => 'post',
				'path'     => 'lab-post-' . $n,
				'title'    => 'Lab post ' . $n,
				'category' => 0 === $n % 2 ? 'lab-guides' : 'lab-news',
			);
		}
		$items[] = array(
			'type'  => 'page',
			'key'   => 'page',
			'path'  => 'lab-parent',
			'title' => 'Lab parent',
		);
		$items[] = array(
			'type'  => 'page',
			'key'   => 'child_page',
			'path'  => 'lab-parent/lab-child',
			'title' => 'Lab child',
		);
		foreach ( array_keys( perfheadless_fixture_types() ) as $type ) {
			$slug    = 'lab-' . substr( $type, strlen( 'perfh_lab_' ) );
			$items[] = array(
				'type'  => $type,
				'path'  => $slug,
				'title' => ucfirst( str_replace( '-', ' ', $slug ) ),
			);
		}
		return $items;
	}

	/**
	 * Register the test post types (again is harmless).
	 */
	function perfheadless_fixture_register_types(): void {
		foreach ( perfheadless_fixture_types() as $name => $args ) {
			$registered = register_post_type( $name, $args );
			if ( is_wp_error( $registered ) ) {
				throw new RuntimeException( $registered->get_error_message() );
			}
		}
	}

	/**
	 * The ID of a post of a type at a path (a slug, or parent/slug for a page), or 0.
	 *
	 * @param string $type Post type.
	 * @param string $path Slug path.
	 * @return int
	 */
	function perfheadless_fixture_find( string $type, string $path ): int {
		$post = get_page_by_path( $path, OBJECT, $type );
		return $post ? (int) $post->ID : 0;
	}

	/**
	 * Create one published item unless it exists.
	 *
	 * @param array $item An entry of perfheadless_fixture_items().
	 * @return int
	 */
	function perfheadless_fixture_ensure( array $item ): int {
		$found = perfheadless_fixture_find( $item['type'], $item['path'] );
		if ( $found ) {
			return $found;
		}
		$parent = str_contains( $item['path'], '/' ) ? perfheadless_fixture_find( $item['type'], dirname( $item['path'] ) ) : 0;
		$args   = array(
			'post_type'   => $item['type'],
			'post_title'  => $item['title'],
			'post_name'   => basename( $item['path'] ),
			'post_status' => 'publish',
			'post_parent' => $parent,
		);
		if ( ! empty( $item['category'] ) ) {
			$args['post_category'] = array( perfheadless_fixture_term( $item['category'], perfheadless_fixture_categories()[ $item['category'] ] ) );
		}
		$id = wp_insert_post( $args, true );
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( $id->get_error_message() );
		}
		return (int) $id;
	}

	/**
	 * A category's ID, created unless it exists.
	 *
	 * @param string $slug Slug.
	 * @param string $name Name.
	 * @return int
	 */
	function perfheadless_fixture_term( string $slug, string $name ): int {
		$term = get_term_by( 'slug', $slug, 'category' );
		if ( $term ) {
			return (int) $term->term_id;
		}
		$created = wp_insert_term( $name, 'category', array( 'slug' => $slug ) );
		if ( is_wp_error( $created ) ) {
			throw new RuntimeException( $created->get_error_message() );
		}
		return (int) $created['term_id'];
	}

	/**
	 * Delete everything the fixture makes, children first.
	 */
	function perfheadless_fixture_remove(): void {
		perfheadless_fixture_extras_remove();
		foreach ( array_reverse( perfheadless_fixture_items() ) as $item ) {
			$id = perfheadless_fixture_find( $item['type'], $item['path'] );
			if ( $id ) {
				wp_delete_post( $id, true );
			}
		}
		foreach ( array_keys( perfheadless_fixture_categories() ) as $slug ) {
			$term = get_term_by( 'slug', $slug, 'category' );
			if ( $term ) {
				wp_delete_term( (int) $term->term_id, 'category' );
			}
		}
	}
}

return perfheadless_fixture_headless( '1' === getenv( 'PERFHEADLESS_FIXTURE_REMOVE' ) );
