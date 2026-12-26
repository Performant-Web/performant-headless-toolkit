<?php
/**
 * GET /preview: a token in, the post as its editor sees it out (SPEC F2 "From the frontend back to WordPress").
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Preview;

use Performant\HeadlessToolkit\Changes\Resolver;
use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\RestBase;
use Performant\HeadlessToolkit\Secret;
use WP_Error;
use WP_Post;
use WP_REST_Posts_Controller;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Answers in the order of SPEC F2's table. Reads no table of ours and makes no HTTP request.
 */
final class Route extends RestBase {

	/**
	 * The saved connection.
	 *
	 * @var Connection|null
	 */
	private $connection;

	/**
	 * The token checker.
	 *
	 * @var Token
	 */
	private $token;

	/**
	 * Constructor.
	 *
	 * @param Connection|null $connection The saved connection; built on first use when null.
	 * @param Token|null      $token      The token checker.
	 */
	public function __construct( ?Connection $connection = null, ?Token $token = null ) {
		$this->connection = $connection;
		$this->token      = $token ?? new Token();
	}

	/**
	 * Registered by Rest::routes(); this class has no routes of its own to hook.
	 */
	public function routes(): void {}

	/**
	 * The answer.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function answer( WP_REST_Request $request ) {
		if ( null === $this->connection ) {
			$this->connection = new Connection( new Secret() );
		}
		if ( ! $this->connection->is_active( 'preview' ) ) {
			return $this->error( 'preview_off', __( 'Previews are switched off on this site.', 'performant-headless-toolkit' ), 404 );
		}

		$claim = $this->token->verify( (string) $request->get_param( 'token' ) );
		if ( is_wp_error( $claim ) ) {
			return $this->error( substr( (string) $claim->get_error_code(), strlen( 'perfheadless_' ) ), $claim->get_error_message(), 401 );
		}

		$post = get_post( $claim['post'] );
		$type = $post ? get_post_type_object( $post->post_type ) : null;
		if ( ! $post || 'trash' === $post->post_status || ! $type || ! $type->show_in_rest ) {
			return $this->error( 'not_found', __( 'That post was not found.', 'performant-headless-toolkit' ), 404 );
		}

		$user = get_userdata( $claim['user'] );
		if ( ! $user || ! user_can( $user, 'edit_post', $post->ID ) ) {
			return $this->error( 'forbidden', __( 'You can no longer preview that post.', 'performant-headless-toolkit' ), 403 );
		}

		$body = array(
			'post'    => $this->prepare( $post, $user->ID, Embed::wanted( $request->get_param( '_embed' ) ) ),
			'path'    => $this->path_of( $post ),
			'expires' => $claim['expires'],
		);
		/**
		 * The preview answer, before it is sent.
		 *
		 * @param array   $body The answer: post, path and expires.
		 * @param WP_Post $post The post being previewed.
		 */
		$body = apply_filters( 'perfheadless_preview_response', $body, $post );

		$response = new WP_REST_Response( $body );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'X-Robots-Tag', 'noindex' );

		return $response;
	}

	/**
	 * The post as REST gives it to the token's user, with the editor's newer autosave laid over it.
	 *
	 * @param WP_Post $post    The post.
	 * @param int     $user_id The token's user.
	 * @param bool    $embed   Whether to add `_embedded` (F10).
	 * @return array<string, mixed>
	 */
	private function prepare( WP_Post $post, int $user_id, bool $embed = false ): array {
		$previous = get_current_user_id();
		$title_cb = null;
		wp_set_current_user( $user_id );
		try {
			$autosave = wp_get_post_autosave( $post->ID, $user_id );
			if ( $autosave && $autosave->post_modified_gmt > $post->post_modified_gmt ) {
				// Cloned, so the stored post is untouched.
				$post               = clone $post;
				$post->post_title   = $autosave->post_title;
				$post->post_content = $autosave->post_content;
				$post->post_excerpt = $autosave->post_excerpt;
				$autosave_title     = $autosave->post_title;
				$id                 = $post->ID;
				$title_cb           = static fn( $title, $post_id = 0 ) => (int) $post_id === $id ? $autosave_title : $title;
				add_filter( 'the_title', $title_cb, 0, 2 );
			}

			$type       = get_post_type_object( $post->post_type );
			$controller = $type ? $type->get_rest_controller() : null;
			$controller = $controller ? $controller : new WP_REST_Posts_Controller( $post->post_type );
			$request    = new WP_REST_Request( 'GET', '/wp/v2/' . ( $type->rest_base ?? $post->post_type ) . '/' . $post->ID );
			$request->set_param( 'context', 'view' );
			$response = $controller->prepare_item_for_response( $post, $request );

			if ( is_wp_error( $response ) ) {
				return array();
			}
			$embedded = $embed ? ( new Embed() )->data( $response ) : null;

			return null !== $embedded ? $embedded : (array) rest_get_server()->response_to_data( $response, false );
		} finally {
			if ( $title_cb ) {
				remove_filter( 'the_title', $title_cb, 0 );
			}
			wp_set_current_user( $previous );
		}
	}

	/**
	 * The path the post has, or will have once published.
	 *
	 * @param WP_Post $post The post.
	 */
	private function path_of( WP_Post $post ): string {
		if ( 'publish' === $post->post_status ) {
			return Resolver::post_path( $post );
		}
		if ( ! function_exists( 'get_sample_permalink' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		list( $template, $name ) = get_sample_permalink( $post );

		return Resolver::path( str_replace( array( '%postname%', '%pagename%' ), $name, $template ) );
	}
}
