<?php
/**
 * The admin REST routes (SPEC §9): connection, test and status.
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit;

use Performant\HeadlessToolkit\Core\RestBase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Calls the same code as the screen's form posts. No response holds the secret (Must never 3).
 */
final class Rest extends RestBase {

	private const STATES = array( 'queued', 'sending', 'sent', 'waiting', 'failed', 'cancelled' );

	private const SWITCHES = array( 'preview_on', 'refresh_on', 'redirects_on', 'public_redirect_on' );

	/**
	 * The secret store.
	 *
	 * @var Secret
	 */
	private Secret $secret;

	/**
	 * The connection.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * Build with the defaults; tests pass their own connection.
	 *
	 * @param Connection|null $connection The connection.
	 * @param Secret|null     $secret     The secret store.
	 */
	public function __construct( ?Connection $connection = null, ?Secret $secret = null ) {
		$this->secret     = $secret ?? new Secret();
		$this->connection = $connection ?? new Connection( $this->secret );
	}

	/**
	 * The four milestone-1 routes.
	 */
	public function routes(): void {
		$strings  = array_fill_keys( array( 'frontend_url', 'secret', 'revalidate_route', 'preview_route' ), array( 'type' => 'string' ) );
		$booleans = array_fill_keys( self::SWITCHES, array( 'type' => 'boolean' ) );

		$this->admin_route( '/connection', 'POST', array( $this, 'save' ), $strings + $booleans );
		$this->admin_route( '/connection', 'DELETE', array( $this, 'disconnect' ) );
		$this->admin_route( '/connection/test', 'POST', array( $this, 'test' ) );
		$this->admin_route( '/status', 'GET', array( $this, 'status' ) );
	}

	/**
	 * POST /connection.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save( WP_REST_Request $request ) {
		$input = array_intersect_key( $request->get_params(), array_flip( array_merge( self::SWITCHES, array( 'frontend_url', 'secret', 'revalidate_route', 'preview_route' ) ) ) );

		if ( ! $this->connection->is_connected() && $this->wants_switch_on( $input ) && ( empty( $input['frontend_url'] ) || empty( $input['secret'] ) ) ) {
			return $this->error( 'not_connected', __( 'Save the frontend address and the secret before switching a feature on.', 'performant-headless-toolkit' ), 400 );
		}

		$saved = $this->connection->save( $input );

		return is_wp_error( $saved ) ? $saved : $this->settings_response();
	}

	/**
	 * DELETE /connection.
	 */
	public function disconnect(): WP_REST_Response {
		$this->connection->disconnect();

		return $this->settings_response();
	}

	/**
	 * POST /connection/test.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function test() {
		$lines = ( new ConnectionCheck( $this->connection, $this->secret ) )->run();

		return is_wp_error( $lines ) ? $lines : new WP_REST_Response( array( 'lines' => $lines ) );
	}

	/**
	 * GET /status.
	 */
	public function status(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'header' => ( new Status( $this->connection ) )->header(),
				'counts' => $this->counts(),
			)
		);
	}

	/**
	 * The settings and whether a secret is saved; never the secret.
	 */
	private function settings_response(): WP_REST_Response {
		return new WP_REST_Response( array_merge( $this->connection->settings(), array( 'has_secret' => $this->secret->exists() ) ) );
	}

	/**
	 * Whether the request turns any switch on.
	 *
	 * @param array<string, mixed> $input The request's keys.
	 */
	private function wants_switch_on( array $input ): bool {
		foreach ( self::SWITCHES as $key ) {
			if ( ! empty( $input[ $key ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Rows per state in one query; zeros when the table is missing.
	 *
	 * @return array<string, int>
	 */
	private function counts(): array {
		global $wpdb;

		$counts = array_fill_keys( self::STATES, 0 );
		$quiet  = $wpdb->suppress_errors( true );
		$rows   = $wpdb->get_results( "SELECT state, COUNT(*) AS total FROM {$wpdb->prefix}perfheadless_changes GROUP BY state" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( $quiet );

		foreach ( (array) $rows as $row ) {
			if ( isset( $counts[ $row->state ] ) ) {
				$counts[ $row->state ] = (int) $row->total;
			}
		}

		return $counts;
	}
}
