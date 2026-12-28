<?php
/**
 * Reads the old slugs WordPress stores and builds redirect pairs from them (SPEC F9, §9b).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Redirects;

use Performant\HeadlessToolkit\Changes\Resolver;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * What WordPress keeps (read from wp_check_for_changed_slugs(), on `post_updated`, WordPress 6.x):
 * the post meta `_wp_old_slug`, one row per old slug. A slug is added when a post's `post_name`
 * changes while the post is published and its type is not hierarchical (attachments aside, which
 * we never track). A slug is not added twice, and it is deleted from the list when the post takes
 * it again. So a post renamed twice has two rows, and a draft's or a page's renames are not kept.
 * wp_old_slug_redirect() reads the same key; we read it and leave it in place.
 */
final class OldSlugs {

	public const META_KEY = '_wp_old_slug';

	public const BATCH = 200;

	/**
	 * One batch of pairs, by post ID ascending.
	 *
	 * @param int $after_id Read posts with an ID above this one.
	 * @param int $limit    Posts a batch.
	 * @return array{last_id: int, items: array<int, array{post_id: int, old_slug: string, source: string, destination: string}>}
	 */
	public function pairs( int $after_id, int $limit = self::BATCH ): array {
		$types = array_values( array_filter( Resolver::post_types(), static fn( string $type ): bool => ! is_post_type_hierarchical( $type ) ) );
		$out   = array(
			'last_id' => $after_id,
			'items'   => array(),
		);
		if ( ! $types ) {
			return $out;
		}
		$ids = $this->ids( $after_id, max( 1, $limit ), $types );
		foreach ( $ids as $id ) {
			$out['last_id'] = max( $out['last_id'], $id );
			$post           = get_post( $id );
			if ( $post instanceof WP_Post ) {
				$this->add_items( $out['items'], $post );
			}
		}

		return $out;
	}

	/**
	 * Why a pair is not added, or '' when it can be.
	 *
	 * @param array<string, mixed> $item A pair from pairs().
	 */
	public function skip_reason( array $item ): string {
		if ( untrailingslashit( (string) $item['source'] ) === untrailingslashit( (string) $item['destination'] ) ) {
			return __( 'Same address', 'performant-headless-toolkit' );
		}
		$post = get_post( (int) $item['post_id'] );
		if ( $post instanceof WP_Post && $this->in_use( $post, (string) $item['old_slug'] ) ) {
			return __( 'That address is in use', 'performant-headless-toolkit' );
		}

		return '';
	}

	/**
	 * IDs of published posts of the types that have old-slug meta.
	 *
	 * @param int      $after_id Lower bound, exclusive.
	 * @param int      $limit    How many.
	 * @param string[] $types    Post types.
	 * @return int[]
	 */
	private function ids( int $after_id, int $limit, array $types ): array {
		global $wpdb;
		$after = static function ( string $where ) use ( $wpdb, $after_id ): string {
			return $where . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $after_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};
		add_filter( 'posts_where', $after );
		$ids = get_posts(
			array(
				'post_type'        => $types,
				'post_status'      => 'publish',
				'meta_key'         => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one bounded batch.
				'meta_compare'     => 'EXISTS',
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'posts_per_page'   => $limit,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => false,
			)
		);
		remove_filter( 'posts_where', $after );

		return array_map( 'intval', $ids );
	}

	/**
	 * The pairs of one post, one per stored old slug.
	 *
	 * @param array<int, array{post_id: int, old_slug: string, source: string, destination: string}> $items The list to add to.
	 * @param WP_Post                                                                                $post  The post.
	 */
	private function add_items( array &$items, WP_Post $post ): void {
		$destination = Resolver::post_path( $post );
		$slugs       = get_post_meta( $post->ID, self::META_KEY, false );
		foreach ( array_unique( array_map( 'strval', is_array( $slugs ) ? $slugs : array() ) ) as $slug ) {
			if ( '' === $slug ) {
				continue;
			}
			$old            = clone $post;
			$old->post_name = $slug;
			$items[]        = array(
				'post_id'     => $post->ID,
				'old_slug'    => $slug,
				'source'      => Resolver::post_path( $old ),
				'destination' => $destination,
			);
		}
	}

	/**
	 * Whether another published post of the same type has this slug now.
	 *
	 * @param WP_Post $post The post the slug was stored for.
	 * @param string  $slug The old slug.
	 */
	private function in_use( WP_Post $post, string $slug ): bool {
		// Two results at most: the post itself can be one of them, so drop it here rather than
		// with post__not_in, which the WordPress.org review flags as a slow query.
		$found = get_posts(
			array(
				'name'           => $slug,
				'post_type'      => $post->post_type,
				'post_status'    => 'publish',
				'posts_per_page' => 2,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		foreach ( $found as $id ) {
			if ( (int) $id !== $post->ID ) {
				return true;
			}
		}

		return false;
	}
}
