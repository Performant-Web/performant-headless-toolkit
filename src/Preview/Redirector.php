<?php
/**
 * Hands WordPress's own preview request to the frontend (SPEC F2 "From WordPress to the frontend").
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Preview;

use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Secret;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * On template_redirect, sends an editor's preview to the frontend with a fresh token. Anything else is left alone.
 */
class Redirector {

	/**
	 * The saved connection.
	 *
	 * @var Connection|null
	 */
	private $connection;

	/**
	 * The token maker.
	 *
	 * @var Token
	 */
	private $token;

	/**
	 * Constructor.
	 *
	 * @param Connection|null $connection The saved connection; built on first use when null.
	 * @param Token|null      $token      The token maker.
	 */
	public function __construct( ?Connection $connection = null, ?Token $token = null ) {
		$this->connection = $connection;
		$this->token      = $token ?? new Token();
	}

	/**
	 * Hook in. Priority 0, before anything else answers the request.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'handle' ), 0 );
	}

	/**
	 * Redirect when there is a target; otherwise WordPress answers as it would without us.
	 */
	public function handle(): void {
		$target = $this->target();
		if ( null === $target ) {
			return;
		}

		nocache_headers();
		header( 'Cache-Control: no-store' );
		header( 'Referrer-Policy: no-referrer' );
		// The frontend is another host the administrator saved, so wp_safe_redirect() would refuse it.
		wp_redirect( $target, 302, 'Performant Headless Toolkit' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Where this request should go, or null. Cheapest checks first.
	 */
	public function target(): ?string {
		if ( ! is_preview() || ! is_singular() ) {
			return null;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		$connection = $this->connection();
		if ( ! $connection->is_active( 'preview' ) ) {
			return null;
		}

		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! $type->show_in_rest || ! current_user_can( 'edit_post', $post->ID ) ) {
			return null;
		}

		return $connection->url_for( 'preview' ) . '?token=' . rawurlencode( $this->token->make( $post->ID, get_current_user_id() ) );
	}

	/**
	 * The connection, built on first use.
	 */
	private function connection(): Connection {
		if ( null === $this->connection ) {
			$this->connection = new Connection( new Secret() );
		}

		return $this->connection;
	}
}
