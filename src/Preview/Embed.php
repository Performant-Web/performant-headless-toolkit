<?php
/**
 * The embedded resources of the preview answer (SPEC F10).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Preview;

use Performant\HeadlessToolkit\Core\Events;
use Throwable;
use WP_Error;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Lets WordPress's own REST server embed three of the post's links, nothing else.
 * The caller has set the current user to the token's user. Reads no table of ours.
 */
final class Embed {

	/**
	 * The links that are embedded.
	 */
	private const EMBEDDED = array( 'author', 'wp:featuredmedia', 'wp:term' );

	/**
	 * The links kept without being embedded.
	 */
	private const PLAIN = array( 'self', 'collection', 'about' );

	/**
	 * The full relation names WordPress stores the embedded wp: links under.
	 */
	private const FULL = array( 'https://api.w.org/featuredmedia', 'https://api.w.org/term' );

	/**
	 * Whether the request asks for it: `_embed` is 1 or true, any case.
	 *
	 * @param mixed $value The `_embed` parameter.
	 */
	public static function wanted( $value ): bool {
		return is_string( $value ) && in_array( strtolower( trim( $value ) ), array( '1', 'true' ), true );
	}

	/**
	 * The post's data with `_embedded` and the kept `_links`; null on any fault (the caller gives the plain body).
	 *
	 * @param WP_REST_Response $response The post as the controller prepared it.
	 * @return array<string, mixed>|null
	 */
	public function data( WP_REST_Response $response ): ?array {
		try {
			$kept = clone $response;
			foreach ( array_keys( $kept->get_links() ) as $rel ) {
				if ( ! in_array( $rel, array_merge( self::EMBEDDED, self::PLAIN, self::FULL ), true ) ) {
					$kept->remove_link( $rel );
				}
			}
			$data = (array) rest_get_server()->response_to_data( $kept, self::EMBEDDED );
			if ( isset( $data['_embedded'] ) ) {
				$data['_embedded'] = $this->without_refused( (array) $data['_embedded'] );
			}
			return $data;
		} catch ( Throwable $e ) {
			Events::record(
				'preview',
				array(
					'kind' => 'embed',
					'code' => get_class( $e ),
				),
				'warning'
			);
			return null;
		}
	}

	/**
	 * Drops items WordPress refused (error bodies) and the keys left empty.
	 *
	 * @param array<string, mixed> $embedded Rel => list of items.
	 * @return array<string, mixed>
	 */
	private function without_refused( array $embedded ): array {
		foreach ( $embedded as $rel => $items ) {
			if ( ! in_array( $rel, self::EMBEDDED, true ) ) {
				unset( $embedded[ $rel ] );
				continue;
			}
			$items = array_values(
				array_filter(
					(array) $items,
					static fn( $item ) => ! is_wp_error( $item ) && ! ( is_array( $item ) && ! isset( $item['id'] ) && isset( $item['code'], $item['data']['status'] ) )
				)
			);
			if ( $items ) {
				$embedded[ $rel ] = $items;
			} else {
				unset( $embedded[ $rel ] );
			}
		}
		return $embedded;
	}
}
