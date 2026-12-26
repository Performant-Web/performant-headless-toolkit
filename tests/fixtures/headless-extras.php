<?php
/**
 * The v0.2 additions to the product fixture (SPEC §12b): a page tree, a post with an old slug, a renamed
 * category, and a draft with an author, a featured image and two categories.
 *
 * Required by tests/fixtures/headless.php. Each item is found again by a meta key, not by its slug, so a
 * test that renames one still finds it, and running the fixture twice creates nothing new.
 *
 * @package Performant\HeadlessToolkit
 */

if ( ! function_exists( 'perfheadless_fixture_extras' ) ) {

	/**
	 * Create the extras unless they exist.
	 *
	 * @return array<string, int> Ids by name.
	 */
	function perfheadless_fixture_extras(): array {
		$about  = perfheadless_fixture_extra_post( 'about', 'page', 'About', 'about' );
		$team   = perfheadless_fixture_extra_post( 'team', 'page', 'Team', 'team', array( 'post_parent' => $about ) );
		$jo     = perfheadless_fixture_extra_post( 'jo', 'page', 'Jo', 'jo', array( 'post_parent' => $team ) );
		$author = perfheadless_fixture_author();
		$image  = perfheadless_fixture_image();
		$draft  = perfheadless_fixture_extra_post(
			'draft',
			'post',
			'Lab draft',
			'lab-draft',
			array(
				'post_status'   => 'draft',
				'post_author'   => $author,
				'post_category' => array(
					perfheadless_fixture_term( 'lab-news', 'Lab news' ),
					perfheadless_fixture_term( 'lab-guides', 'Lab guides' ),
				),
			)
		);
		set_post_thumbnail( $draft, $image );
		return array(
			'about'        => $about,
			'team'         => $team,
			'jo'           => $jo,
			'renamed_post' => perfheadless_fixture_renamed_post(),
			'renamed_term' => perfheadless_fixture_renamed_term(),
			'author'       => $author,
			'image'        => $image,
			'draft'        => $draft,
		);
	}

	/**
	 * The ID of what was made under a key, or 0.
	 *
	 * @param string $key Name.
	 */
	function perfheadless_fixture_by_key( string $key ): int {
		$found = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => 'any',
				'meta_key'       => '_perfheadless_fixture', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => $key, // phpcs:ignore WordPress.DB.SlowDBQuery
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		return $found ? (int) $found[0] : 0;
	}

	/**
	 * One extra post or page, created unless its key is found.
	 *
	 * @param string               $key   Name.
	 * @param string               $type  Post type.
	 * @param string               $title Title.
	 * @param string               $slug  Slug.
	 * @param array<string, mixed> $more  More wp_insert_post() arguments.
	 */
	function perfheadless_fixture_extra_post( string $key, string $type, string $title, string $slug, array $more = array() ): int {
		$found = perfheadless_fixture_by_key( $key );
		if ( $found ) {
			return $found;
		}
		$id = wp_insert_post(
			array_merge(
				array(
					'post_type'   => $type,
					'post_title'  => $title,
					'post_name'   => $slug,
					'post_status' => 'publish',
				),
				$more
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( $id->get_error_message() );
		}
		add_post_meta( $id, '_perfheadless_fixture', $key );
		return (int) $id;
	}

	/**
	 * The post `hello-world`, saved first as `hello`, so WordPress stores `hello` as an old slug.
	 */
	function perfheadless_fixture_renamed_post(): int {
		$found = perfheadless_fixture_by_key( 'renamed_post' );
		if ( $found ) {
			return $found;
		}
		$id = perfheadless_fixture_extra_post( 'renamed_post', 'post', 'Hello', 'hello' );
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => 'hello-world',
			)
		);
		return $id;
	}

	/**
	 * The category `latest`, renamed from `news` (the plugin records the change only if it is active).
	 */
	function perfheadless_fixture_renamed_term(): int {
		$term = get_term_by( 'slug', 'latest', 'category' );
		if ( $term ) {
			return (int) $term->term_id;
		}
		$created = wp_insert_term( 'Latest', 'category', array( 'slug' => 'news' ) );
		if ( is_wp_error( $created ) ) {
			throw new RuntimeException( $created->get_error_message() );
		}
		wp_update_term( (int) $created['term_id'], 'category', array( 'slug' => 'latest' ) );
		return (int) $created['term_id'];
	}

	/**
	 * The user `lab-author`, created unless it exists.
	 */
	function perfheadless_fixture_author(): int {
		$user = get_user_by( 'login', 'lab-author' );
		if ( $user ) {
			return (int) $user->ID;
		}
		$id = wp_insert_user(
			array(
				'user_login'   => 'lab-author',
				'user_pass'    => wp_generate_password( 24 ),
				'user_email'   => 'lab-author@example.test',
				'display_name' => 'Lab author',
				'role'         => 'author',
			)
		);
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( $id->get_error_message() );
		}
		return (int) $id;
	}

	/**
	 * The attachment made from tests/fixtures/lab-image.png, created unless it exists.
	 */
	function perfheadless_fixture_image(): int {
		$found = perfheadless_fixture_by_key( 'image' );
		if ( $found ) {
			return $found;
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$bits = wp_upload_bits( 'lab-image.png', null, (string) file_get_contents( __DIR__ . '/lab-image.png' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! empty( $bits['error'] ) ) {
			throw new RuntimeException( (string) $bits['error'] );
		}
		$id = wp_insert_attachment(
			array(
				'post_title'     => 'Lab image',
				'post_mime_type' => 'image/png',
				'post_status'    => 'inherit',
			),
			$bits['file']
		);
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $bits['file'] ) );
		add_post_meta( $id, '_perfheadless_fixture', 'image' );
		return (int) $id;
	}

	/**
	 * Delete everything the extras made.
	 */
	function perfheadless_fixture_extras_remove(): void {
		foreach ( array( 'draft', 'image', 'jo', 'team', 'about', 'renamed_post' ) as $key ) {
			$id = perfheadless_fixture_by_key( $key );
			if ( $id ) {
				wp_delete_post( $id, true );
			}
		}
		$term = get_term_by( 'slug', 'latest', 'category' );
		if ( $term ) {
			wp_delete_term( (int) $term->term_id, 'category' );
		}
		$user = get_user_by( 'login', 'lab-author' );
		if ( $user ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			require_once ABSPATH . 'wp-admin/includes/ms.php';
			if ( is_multisite() ) {
				wpmu_delete_user( (int) $user->ID );
			} else {
				wp_delete_user( (int) $user->ID );
			}
		}
	}
}
