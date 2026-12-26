<?php
/**
 * What is tracked, and the paths and tags of a change (SPEC §8 F3, §9).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Changes;

use WP_Error;
use WP_Post;
use WP_Term;

/**
 * Pure WordPress reads: no table, no HTTP, no hooks registered. Watcher calls it on shutdown.
 */
final class Resolver {

	private const MAX_LIST  = 25;
	private const MAX_TERMS = 20;

	public const MAX_CHILDREN = 20;

	/**
	 * Request cache for post_types() and taxonomies().
	 *
	 * @var array{post_types: ?string[], taxonomies: ?string[]}
	 */
	private static $cache = array(
		'post_types' => null,
		'taxonomies' => null,
	);

	/**
	 * Forget the cached lists (a type registered or a filter added late, and tests).
	 */
	public static function flush(): void {
		self::$cache = array(
			'post_types' => null,
			'taxonomies' => null,
		);
	}

	/**
	 * Tracked post types.
	 *
	 * @return string[]
	 */
	public static function post_types(): array {
		if ( null !== self::$cache['post_types'] ) {
			return self::$cache['post_types'];
		}
		$types = array();
		foreach ( get_post_types( array( 'public' => true ), 'names' ) as $type ) {
			if ( 'attachment' !== $type && 'revision' !== $type && is_post_type_viewable( $type ) ) {
				$types[] = $type;
			}
		}
		$filtered = apply_filters( 'perfheadless_post_types', $types );
		$result   = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $type ) {
			if ( is_string( $type ) && 'attachment' !== $type && post_type_exists( $type ) ) {
				$result[] = $type;
			}
		}
		self::$cache['post_types'] = array_values( array_unique( $result ) );
		return self::$cache['post_types'];
	}

	/**
	 * Tracked taxonomies.
	 *
	 * @return string[]
	 */
	public static function taxonomies(): array {
		if ( null !== self::$cache['taxonomies'] ) {
			return self::$cache['taxonomies'];
		}
		$taxonomies = array();
		foreach ( get_taxonomies( array(), 'objects' ) as $name => $taxonomy ) {
			if ( 'post_format' !== $name && $taxonomy->public && $taxonomy->publicly_queryable ) {
				$taxonomies[] = $name;
			}
		}
		$filtered = apply_filters( 'perfheadless_taxonomies', $taxonomies );
		$result   = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $name ) {
			if ( is_string( $name ) && 'post_format' !== $name && taxonomy_exists( $name ) ) {
				$result[] = $name;
			}
		}
		self::$cache['taxonomies'] = array_values( array_unique( $result ) );
		return self::$cache['taxonomies'];
	}

	/**
	 * A published post of a tracked type.
	 *
	 * @param WP_Post $post The post.
	 */
	public static function is_public_post( WP_Post $post ): bool {
		return 'publish' === $post->post_status && in_array( $post->post_type, self::post_types(), true );
	}

	/**
	 * A term of a tracked taxonomy.
	 *
	 * @param WP_Term $term The term.
	 */
	public static function is_public_term( WP_Term $term ): bool {
		return in_array( $term->taxonomy, self::taxonomies(), true );
	}

	/**
	 * The path of a URL on this site, relative to the home URL, exactly as WordPress built it.
	 *
	 * @param string $url A URL.
	 * @return string The path, or '' for another host.
	 */
	public static function path( string $url ): string {
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url() );
		if ( ! is_array( $parts ) || ! is_array( $home ) ) {
			return '';
		}
		if ( isset( $parts['host'] ) && strtolower( $parts['host'] ) !== strtolower( $home['host'] ?? '' ) ) {
			return '';
		}
		$path      = $parts['path'] ?? '';
		$home_path = rtrim( $home['path'] ?? '', '/' );
		if ( '' !== $home_path && 0 === strpos( $path, $home_path ) ) {
			$rest = substr( $path, strlen( $home_path ) );
			if ( '' === $rest || '/' === $rest[0] ) {
				$path = $rest;
			}
		}
		return '/' . ltrim( $path, '/' );
	}

	/**
	 * A post's path.
	 *
	 * @param WP_Post $post The post.
	 */
	public static function post_path( WP_Post $post ): string {
		$link = get_permalink( $post );
		return self::path( (string) $link );
	}

	/**
	 * A term's archive path, '' when it has none.
	 *
	 * @param WP_Term $term The term.
	 */
	public static function term_path( WP_Term $term ): string {
		$link = get_term_link( $term );
		return is_wp_error( $link ) ? '' : self::path( $link );
	}

	/**
	 * Paths and tags of a post change.
	 *
	 * @param WP_Post                                         $post           The post.
	 * @param string                                          $reason         Why it changed.
	 * @param string[]                                        $own_paths      Its own paths (after, then before).
	 * @param int[]                                           $other_term_ids Terms it lost, or had when deleted.
	 * @param array<int, array{0: int, 1: string, 2: string}> $children       Descendants that moved (F12): id, before, after.
	 * @return array{paths: string[], tags: string[]}|null
	 */
	public static function for_post( WP_Post $post, string $reason, array $own_paths, array $other_term_ids = array(), array $children = array() ): ?array {
		$paths = array_merge( $own_paths, array( '/' ) );
		if ( 'post' === $post->post_type ) {
			$posts_page = (int) get_option( 'page_for_posts' );
			if ( $posts_page ) {
				$link    = get_permalink( $posts_page );
				$paths[] = is_string( $link ) ? self::path( $link ) : '';
			}
		}
		$type_object = get_post_type_object( $post->post_type );
		if ( $type_object && $type_object->has_archive ) {
			$link    = get_post_type_archive_link( $post->post_type );
			$paths[] = is_string( $link ) ? self::path( $link ) : '';
		}
		$tags = array( 'post-' . $post->ID, 'type-' . $post->post_type );
		foreach ( self::terms( $post, $other_term_ids ) as $term ) {
			$paths[] = self::term_path( $term );
			$tags[]  = 'term-' . $term->term_id;
		}
		$lists  = self::clean(
			array(
				'paths' => $paths,
				'tags'  => $tags,
			)
		);
		$extras = Rules::extras( $post );
		$kids   = self::child_lists( $children );
		$lists  = self::clean(
			array(
				'paths' => array_merge( $lists['paths'], $kids['paths'], $extras['paths'] ),
				'tags'  => array_merge( $lists['tags'], $kids['tags'], $extras['tags'] ),
			)
		);
		$lists  = apply_filters( 'perfheadless_change', $lists, $reason, $post );
		return self::finish( $lists );
	}

	/**
	 * The new and old paths and the tag of the first 20 moved descendants (F12), after the post's own lists.
	 *
	 * @param array<int, array{0: int, 1: string, 2: string}> $children Id, before, after.
	 * @return array{paths: string[], tags: string[]}
	 */
	private static function child_lists( array $children ): array {
		$lists = array(
			'paths' => array(),
			'tags'  => array(),
		);
		foreach ( array_slice( $children, 0, self::MAX_CHILDREN ) as $child ) {
			$lists['paths'][] = $child[2];
			$lists['paths'][] = $child[1];
			$lists['tags'][]  = 'post-' . $child[0];
		}
		return $lists;
	}

	/**
	 * Paths and tags of a term change.
	 *
	 * @param WP_Term $term   The term.
	 * @param string  $reason Why it changed.
	 * @param string  $path     Its archive path (after the edit, or before the deletion).
	 * @param string  $old_path Its archive path before an edit that changed it (F8), else empty.
	 * @return array{paths: string[], tags: string[]}|null
	 */
	public static function for_term( WP_Term $term, string $reason, string $path, string $old_path = '' ): ?array {
		$lists = self::clean(
			array(
				'paths' => array( $path, $old_path ),
				'tags'  => array( 'term-' . $term->term_id, 'tax-' . $term->taxonomy ),
			)
		);
		$lists = apply_filters( 'perfheadless_change', $lists, $reason, $term );
		return self::finish( $lists );
	}

	/**
	 * Paths and tags typed by a person. No filter; lengths are the caller's check.
	 *
	 * @param string[] $paths Paths.
	 * @param string[] $tags  Tags.
	 * @param bool     $all   Everything: the path "/".
	 * @return array{paths: string[], tags: string[]}
	 */
	public static function for_manual( array $paths, array $tags, bool $all ): array {
		if ( $all ) {
			return array(
				'paths' => array( '/' ),
				'tags'  => array(),
			);
		}
		return array(
			'paths' => self::unique( $paths ),
			'tags'  => self::unique( $tags ),
		);
	}

	/**
	 * Check a hand-made refresh and return its lists (SPEC F6): first failure wins, nothing is cut.
	 *
	 * @param mixed[] $paths Paths as typed.
	 * @param mixed[] $tags  Tags as typed.
	 * @param bool    $all   Everything: the lists are "/" and none, whatever else was given.
	 * @return array{paths: string[], tags: string[]}|WP_Error
	 */
	public static function manual( array $paths, array $tags, bool $all ) {
		if ( $all ) {
			return self::for_manual( array(), array(), true );
		}
		$lists = self::for_manual( array_filter( $paths, 'is_string' ), array_filter( $tags, 'is_string' ), false );
		$error = self::manual_error( $lists );

		return $error ?? $lists;
	}

	/**
	 * The first refusal of a hand-made refresh's lists.
	 *
	 * @param array{paths: string[], tags: string[]} $lists Cleaned lists.
	 */
	private static function manual_error( array $lists ): ?WP_Error {
		$paths = count( $lists['paths'] );
		$tags  = count( $lists['tags'] );
		if ( ! $paths && ! $tags ) {
			return self::refusal( 'perfheadless_nothing', __( 'Enter a path to refresh.', 'performant-headless-toolkit' ), 'paths' );
		}
		if ( $paths > self::MAX_LIST || $tags > self::MAX_LIST ) {
			return self::refusal( 'perfheadless_too_many', __( 'Refresh 25 paths and 25 tags at most.', 'performant-headless-toolkit' ), $paths > self::MAX_LIST ? 'paths' : 'tags' );
		}
		foreach ( $lists['paths'] as $path ) {
			$checked = self::check_path( $path );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
		}
		foreach ( $lists['tags'] as $tag ) {
			$checked = self::check_tag( $tag );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
		}

		return null;
	}

	/**
	 * A 400 on one input.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param string $field   Input key.
	 */
	private static function refusal( string $code, string $message, string $field ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}

	/**
	 * Check a hand-made path.
	 *
	 * @param string $path The path.
	 * @return true|WP_Error
	 */
	public static function check_path( string $path ) {
		if ( '/' !== substr( $path, 0, 1 ) || strlen( $path ) > 1024 || preg_match( '/[?#\s]/', $path ) ) {
			return new WP_Error(
				'perfheadless_bad_path',
				__( 'A path starts with / and has no ?, # or spaces.', 'performant-headless-toolkit' ),
				array(
					'status' => 400,
					'field'  => 'paths',
				)
			);
		}
		return true;
	}

	/**
	 * Check a hand-made tag.
	 *
	 * @param string $tag The tag.
	 * @return true|WP_Error
	 */
	public static function check_tag( string $tag ) {
		if ( '' === $tag || strlen( $tag ) > 256 || preg_match( '/\s/', $tag ) ) {
			return new WP_Error(
				'perfheadless_bad_tag',
				__( 'A tag is 1 to 256 characters, without spaces.', 'performant-headless-toolkit' ),
				array(
					'status' => 400,
					'field'  => 'tags',
				)
			);
		}
		return true;
	}

	/**
	 * The post's terms plus the extra ones, lowest id first, at most 20.
	 *
	 * @param WP_Post $post           The post.
	 * @param int[]   $other_term_ids Extra term ids.
	 * @return WP_Term[]
	 */
	private static function terms( WP_Post $post, array $other_term_ids ): array {
		$taxonomies = self::taxonomies();
		$by_id      = array();
		if ( $taxonomies ) {
			$current = wp_get_object_terms( $post->ID, $taxonomies, array( 'fields' => 'all' ) );
			foreach ( is_wp_error( $current ) ? array() : $current as $term ) {
				$by_id[ $term->term_id ] = $term;
			}
		}
		foreach ( $other_term_ids as $id ) {
			$term = isset( $by_id[ (int) $id ] ) ? null : get_term( (int) $id );
			if ( $term instanceof WP_Term && self::is_public_term( $term ) ) {
				$by_id[ $term->term_id ] = $term;
			}
		}
		ksort( $by_id );
		return array_slice( array_values( $by_id ), 0, self::MAX_TERMS );
	}

	/**
	 * Drop non-strings, empty strings and duplicates, keeping order.
	 *
	 * @param mixed[] $values Values.
	 * @return string[]
	 */
	private static function unique( array $values ): array {
		$out = array();
		foreach ( $values as $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				$out[ $value ] = $value;
			}
		}
		return array_values( $out );
	}

	/**
	 * Clean both lists.
	 *
	 * @param mixed $lists Lists.
	 * @return array{paths: string[], tags: string[]}
	 */
	private static function clean( $lists ): array {
		if ( ! is_array( $lists ) ) {
			$lists = array();
		}
		return array(
			'paths' => self::unique( is_array( $lists['paths'] ?? null ) ? $lists['paths'] : array() ),
			'tags'  => self::unique( is_array( $lists['tags'] ?? null ) ? $lists['tags'] : array() ),
		);
	}

	/**
	 * Clean what the filter returned, cut to 25 each, null when both are empty.
	 *
	 * @param mixed $lists Filter result.
	 * @return array{paths: string[], tags: string[]}|null
	 */
	private static function finish( $lists ): ?array {
		$lists          = self::clean( $lists );
		$lists['paths'] = array_slice( $lists['paths'], 0, self::MAX_LIST );
		$lists['tags']  = array_slice( $lists['tags'], 0, self::MAX_LIST );
		return ( $lists['paths'] || $lists['tags'] ) ? $lists : null;
	}
}
