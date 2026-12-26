<?php
/**
 * The public descendants of a hierarchical post whose path changed, with their paths before and after (SPEC §8b F12).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Changes;

use Performant\HeadlessToolkit\Core\Events;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * One query reads the type's tree; the rest is memory. Never more than perfheadless_max_children are followed.
 */
final class Children {

	public const DEFAULT_MAX = 200;

	/**
	 * The most descendants followed: perfheadless_max_children, 1 to 1,000.
	 */
	public static function max(): int {
		$max = apply_filters( 'perfheadless_max_children', self::DEFAULT_MAX );
		return max( 1, min( 1000, is_numeric( $max ) ? (int) $max : self::DEFAULT_MAX ) );
	}

	/**
	 * Whether this save may change the post's path (a slug or parent that differs), so its descendants are worth reading.
	 *
	 * @param WP_Post             $post The post as stored.
	 * @param array<string,mixed> $data The data about to be saved.
	 */
	public static function may_move( WP_Post $post, array $data ): bool {
		return Resolver::is_public_post( $post )
			&& is_post_type_hierarchical( $post->post_type )
			&& ( wp_unslash( (string) ( $data['post_name'] ?? '' ) ) !== $post->post_name || (int) ( $data['post_parent'] ?? 0 ) !== (int) $post->post_parent );
	}

	/**
	 * The paths the public descendants have now (before the save).
	 *
	 * @param WP_Post $post The post.
	 * @return array{count: int, paths: array<int, string>} Total public descendants; path per id, lowest id first, at most max.
	 */
	public static function before( WP_Post $post ): array {
		$ids   = self::public_ids( $post );
		$total = count( $ids );
		$ids   = array_slice( $ids, 0, self::max() );
		if ( $ids ) {
			_prime_post_caches( $ids, false, false );
		}
		$paths = array();
		foreach ( $ids as $id ) {
			$child = get_post( $id );
			if ( $child instanceof WP_Post ) {
				$paths[ $id ] = Resolver::post_path( $child );
			}
		}
		return array(
			'count' => $total,
			'paths' => $paths,
		);
	}

	/**
	 * Which descendants moved: reads their paths now (shutdown) and drops those that are the same.
	 *
	 * @param WP_Post                                      $post   The post that moved.
	 * @param array{count: int, paths: array<int, string>} $before What before() returned.
	 * @return array<int, array{0: int, 1: string, 2: string}> [ id, before, after ], lowest id first.
	 */
	public static function moves( WP_Post $post, array $before ): array {
		$moves = array();
		foreach ( $before['paths'] as $id => $path ) {
			$child = get_post( $id );
			$after = $child instanceof WP_Post && Resolver::is_public_post( $child ) ? Resolver::post_path( $child ) : '';
			if ( '' !== $path && '' !== $after && untrailingslashit( $path ) !== untrailingslashit( $after ) ) {
				$moves[] = array( (int) $id, $path, $after );
			}
		}
		if ( $before['count'] > self::max() ) {
			$max = self::max();
			Events::record(
				'children',
				array(
					'post_id' => $post->ID,
					'count'   => $before['count'],
				),
				'warning',
				/* translators: 1: pages followed, 2: pages in all. */
				sprintf( __( 'Only the first %1$d of %2$d child pages were followed. Press Refresh everything for the rest.', 'performant-headless-toolkit' ), $max, $before['count'] )
			);
		}
		return $moves;
	}

	/**
	 * Ids of the public descendants, lowest first. The walk passes through non-public ones.
	 *
	 * @param WP_Post $post The post.
	 * @return int[]
	 */
	private static function public_ids( WP_Post $post ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one read of the type's tree; its result is not cached on purpose.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_parent, post_status FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft','inherit') AND post_parent > 0 ORDER BY ID ASC", $post->post_type ), ARRAY_N );
		/**
		 * Parent id => child ids.
		 *
		 * @var array<int, int[]> $kids
		 */
		$kids = array();
		/**
		 * Id => published.
		 *
		 * @var array<int, bool> $live
		 */
		$live = array();
		foreach ( (array) $rows as $row ) {
			$kids[ (int) $row[1] ][] = (int) $row[0];
			$live[ (int) $row[0] ]   = 'publish' === $row[2];
		}
		/**
		 * Id => published, for each descendant.
		 *
		 * @var array<int, bool> $found
		 */
		$found = array();
		$stack = array( $post->ID );
		while ( $stack ) {
			foreach ( $kids[ array_pop( $stack ) ] ?? array() as $id ) {
				if ( isset( $found[ $id ] ) || $id === $post->ID ) {
					continue; // A loop in the data.
				}
				$found[ $id ] = $live[ $id ];
				$stack[]      = $id;
			}
		}
		$ids = array();
		foreach ( $found as $id => $published ) {
			if ( $published ) {
				$ids[] = $id;
			}
		}
		sort( $ids );
		return $ids;
	}
}
