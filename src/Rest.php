<?php
/**
 * The admin REST routes (SPEC §9): connection, test and status.
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit;

use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Changes\Dispatcher;
use Performant\HeadlessToolkit\Changes\Rules;
use Performant\HeadlessToolkit\Core\RestBase;
use Performant\HeadlessToolkit\Jobs\SendJob;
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
		$this->admin_route(
			'/settings',
			'POST',
			array( $this, 'settings' ),
			array(
				'keep_data' => array(
					'type'     => 'boolean',
					'required' => true,
				),
			)
		);

		// The token is the permission (Must never 1): anyone holding a valid one may read what it names.
		register_rest_route(
			self::NAMESPACE,
			'/preview',
			array(
				'methods'             => 'GET',
				'callback'            => array( new Preview\Route( $this->connection ), 'answer' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token'  => array( 'type' => 'string' ),
					'_embed' => array( 'type' => 'string' ),
				),
			)
		);

		// The list is public by design (SPEC §9): the frontend reads it with no credentials.
		register_rest_route(
			self::NAMESPACE,
			'/redirects',
			array(
				'methods'             => 'GET',
				'callback'            => array( new Redirects\Map(), 'serve' ),
				'permission_callback' => '__return_true',
			)
		);

		$text = array(
			'type'    => 'string',
			'default' => '',
		);
		$this->admin_route(
			'/redirects',
			'POST',
			array( $this, 'add_redirect' ),
			array(
				'source'      => $text,
				'destination' => $text,
				'temporary'   => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		$this->admin_route( '/redirects/(?P<id>\d+)', 'DELETE', array( $this, 'delete_redirect' ) );

		$this->admin_route( '/rules', 'GET', array( $this, 'get_rules' ) );
		$this->admin_route( '/rules', 'PUT', array( $this, 'put_rules' ), array( 'rules' => array( 'type' => 'object' ) ) );

		$list = array(
			'type'  => 'array',
			'items' => array( 'type' => 'string' ),
		);
		$this->admin_route(
			'/changes',
			'POST',
			array( $this, 'refresh' ),
			array(
				'paths' => $list,
				'tags'  => $list,
				'all'   => array( 'type' => 'boolean' ),
			)
		);
		$this->admin_route(
			'/changes/retry',
			'POST',
			array( $this, 'retry' ),
			array(
				'ids'    => array(
					'type'  => 'array',
					'items' => array( 'type' => 'integer' ),
				),
				'failed' => array( 'type' => 'boolean' ),
			)
		);
	}

	/**
	 * GET /rules.
	 */
	public function get_rules(): WP_REST_Response {
		return new WP_REST_Response( array( 'rules' => (object) Rules::get() ) );
	}

	/**
	 * PUT /rules: check, then store; nothing is stored on a refusal.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function put_rules( WP_REST_Request $request ) {
		$saved = Rules::save( (array) $request->get_param( 'rules' ) );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return new WP_REST_Response( array( 'rules' => (object) $saved ) );
	}

	/**
	 * POST /redirects.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_redirect( WP_REST_Request $request ) {
		$source = (string) $request['source'];
		$id     = ( new Redirects\Store() )->add( $source, (string) $request['destination'], (bool) $request['temporary'] );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		return new WP_REST_Response(
			array(
				'id'          => $id,
				'source'      => Redirects\Store::source( $source ),
				'destination' => (string) $request['destination'],
				'permanent'   => ! $request['temporary'],
				'origin'      => 'manual',
			),
			201
		);
	}

	/**
	 * DELETE /redirects/<id>.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_redirect( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! ( new Redirects\Store() )->delete( $id ) ) {
			return $this->error( 'redirect_not_found', __( 'No redirect with that id.', 'performant-headless-toolkit' ), 404 );
		}

		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * POST /connection.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save( WP_REST_Request $request ) {
		$input = array_intersect_key( $request->get_params(), array_flip( array_merge( self::SWITCHES, array( 'frontend_url', 'secret', 'revalidate_route', 'preview_route' ) ) ) );

		foreach ( array_keys( SwitchConstants::owned() ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				/* translators: %s: the constant's name. */
				$error = $this->error( 'switch_constant', sprintf( __( '%s is set in wp-config.php, so this switch can\'t be changed here.', 'performant-headless-toolkit' ), SwitchConstants::name( $key ) ), 400 );
				$error->add_data(
					array(
						'status' => 400,
						'field'  => $key,
					)
				);
				return $error;
			}
		}

		if ( ! $this->connection->is_connected() && $this->wants_switch_on( $input ) && ( empty( $input['frontend_url'] ) || empty( $input['secret'] ) ) ) {
			return $this->error( 'not_connected', __( 'Save the frontend address and the secret before switching a feature on.', 'performant-headless-toolkit' ), 400 );
		}

		$saved = $this->connection->save( $input );

		return is_wp_error( $saved ) ? $saved : $this->settings_response();
	}

	/**
	 * POST /settings: Keep data.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function settings( WP_REST_Request $request ): WP_REST_Response {
		$keep = (bool) $request['keep_data'];
		Lifecycle::set_keep_data( $keep );

		return new WP_REST_Response( array( 'keep_data' => $keep ) );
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
	 * POST /changes: a hand-made refresh, sent in this request.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function refresh( WP_REST_Request $request ) {
		$refused = $this->refusal();
		if ( $refused ) {
			return $refused;
		}
		$row = Dispatcher::send_manual( (array) $request->get_param( 'paths' ), (array) $request->get_param( 'tags' ), (bool) $request->get_param( 'all' ), $this->connection, $this->secret );
		if ( is_wp_error( $row ) ) {
			return $row;
		}

		$change       = array_intersect_key( $row, array_flip( array( 'id', 'reason', 'paths', 'tags', 'state', 'code', 'kind', 'detail', 'ms', 'sent' ) ) );
		$change['id'] = (int) $change['id'];
		foreach ( array( 'code', 'ms' ) as $key ) {
			$change[ $key ] = null === $change[ $key ] ? null : (int) $change[ $key ];
		}

		return new WP_REST_Response( array( 'change' => $change ) );
	}

	/**
	 * POST /changes/retry: failed changes back to queued.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function retry( WP_REST_Request $request ) {
		$refused = $this->refusal();
		if ( $refused ) {
			return $refused;
		}
		$ids = array_values( array_filter( array_map( 'intval', (array) $request->get_param( 'ids' ) ), static fn( int $id ): bool => $id > 0 ) );
		if ( $request->get_param( 'failed' ) ) {
			$outbox = new Outbox();
			$count  = $outbox->retry_failed();
		} elseif ( $ids ) {
			$outbox = new Outbox();
			$count  = $outbox->retry( $ids );
		} else {
			return $this->error( 'nothing', __( 'Choose the changes to retry.', 'performant-headless-toolkit' ), 400, 'ids' );
		}
		SendJob::for_site()->ensure();

		return new WP_REST_Response( array( 'retried' => $count ) );
	}

	/**
	 * The 409 for a site that is not connected or has refresh off.
	 */
	private function refusal(): ?WP_Error {
		return Dispatcher::refusal( $this->connection );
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
