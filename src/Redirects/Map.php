<?php
/**
 * The redirect list: build it from the table, store it, serve it (SPEC F4 "The list", §9).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Redirects;

use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\RestBase;
use Performant\HeadlessToolkit\Jobs\SendJob;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Secret;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Runs only when called: a rebuild, or a request for the list. The request reads two options, never the table.
 */
final class Map extends RestBase {

	public const MAP_OPTION     = 'perfheadless_redirect_map';
	public const VERSION_OPTION = 'perfheadless_redirect_version';

	/**
	 * Registered by Rest::routes(); this class has no routes of its own to hook.
	 */
	public function routes(): void {}

	/**
	 * Rebuild the list from the table and store it. The only writer of the two options.
	 *
	 * @return bool False when the tables are unavailable.
	 */
	public static function rebuild(): bool {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return false;
		}
		$table = Lifecycle::table( 'perfheadless_redirects' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, read once per rebuild.
		$rows      = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT source, destination, permanent FROM %i ORDER BY id ASC', $table ), ARRAY_A );
		$redirects = new \stdClass();
		foreach ( $rows as $row ) {
			unset( $redirects->{ $row['source'] } );
			$redirects->{ $row['source'] } = array(
				'destination' => $row['destination'],
				'permanent'   => (bool) (int) $row['permanent'],
			);
		}
		$version = md5( (string) wp_json_encode( $redirects, JSON_UNESCAPED_SLASHES ) );
		$json    = (string) wp_json_encode(
			array(
				'version'   => $version,
				'count'     => count( get_object_vars( $redirects ) ),
				'redirects' => $redirects,
			),
			JSON_UNESCAPED_SLASHES
		);

		update_option( self::MAP_OPTION, $json, false );
		if ( update_option( self::VERSION_OPTION, $version, false ) ) {
			self::announce();
		}

		return true;
	}

	/**
	 * Queue the one `redirects` change when the frontend is told about changes.
	 */
	private static function announce(): void {
		$connection = new Connection( new Secret() );
		if ( ! $connection->is_active( 'redirects' ) || ! $connection->is_active( 'refresh' ) ) {
			return;
		}
		( new Outbox() )->write(
			array(
				array(
					'reason'      => 'redirects',
					'object_type' => 'none',
					'object_id'   => 0,
					'paths'       => array(),
					'tags'        => array( 'redirects' ),
				),
			)
		);
		SendJob::for_site()->ensure();
	}

	/**
	 * GET /redirects.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function serve( WP_REST_Request $request ) {
		if ( ! ( new Connection( new Secret() ) )->is_active( 'redirects' ) ) {
			return $this->error( 'redirects_off', __( 'The redirect list is not published.', 'performant-headless-toolkit' ), 404 );
		}
		$json = get_option( self::MAP_OPTION );
		if ( ! is_string( $json ) || '' === $json ) {
			$json = (string) wp_json_encode(
				array(
					'version'   => md5( '{}' ),
					'count'     => 0,
					'redirects' => new \stdClass(),
				)
			);
		}
		$body    = json_decode( $json );
		$version = is_object( $body ) && isset( $body->version ) ? (string) $body->version : md5( '{}' );
		$headers = array(
			'ETag'          => '"' . $version . '"',
			'Cache-Control' => 'public, max-age=60',
		);
		if ( $this->matches( (string) $request->get_header( 'if_none_match' ), $version ) ) {
			$response = new WP_REST_Response( null, 304 );
		} else {
			$response = new WP_REST_Response( $body, 200 );
		}
		$response->set_headers( $headers );

		return $response;
	}

	/**
	 * Whether an If-None-Match value names this version.
	 *
	 * @param string $header  The header.
	 * @param string $version The list's version.
	 */
	private function matches( string $header, string $version ): bool {
		foreach ( explode( ',', $header ) as $entry ) {
			$entry = trim( $entry );
			if ( '' === $entry ) {
				continue;
			}
			if ( '*' === $entry || trim( (string) preg_replace( '/^W\//', '', $entry ), '"' ) === $version ) {
				return true;
			}
		}

		return false;
	}
}
