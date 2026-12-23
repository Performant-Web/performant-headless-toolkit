<?php
/**
 * Sends visitors of the WordPress address to the frontend (SPEC F5).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit;

use Performant\HeadlessToolkit\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * On template_redirect, redirects a visitor to the same path on the frontend. Every other request is left alone.
 */
final class PublicRedirect {

	/**
	 * The saved connection.
	 *
	 * @var Connection|null
	 */
	private $connection;

	/**
	 * Constructor.
	 *
	 * @param Connection|null $connection The saved connection; built on first use when null.
	 */
	public function __construct( ?Connection $connection = null ) {
		$this->connection = $connection;
	}

	/**
	 * Hook in. Priority 1, after the preview redirector at 0.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'handle' ), 1 );
	}

	/**
	 * Redirect when there is a target; otherwise WordPress answers as it would without us.
	 */
	public function handle(): void {
		$target = $this->target();
		if ( null === $target ) {
			return;
		}

		// The frontend is another host the administrator saved, so wp_safe_redirect() would refuse it.
		wp_redirect( $target, $this->status(), 'Performant Headless Toolkit' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * The status code to send: 301, 302, 307 or 308; anything else becomes 302.
	 */
	public function status(): int {
		/**
		 * Filters the status code of the redirect to the frontend.
		 *
		 * @param int $status 302 by default; 301, 302, 307 or 308 are accepted.
		 */
		$status = (int) apply_filters( 'perfheadless_public_redirect_status', 302 );

		return in_array( $status, array( 301, 302, 307, 308 ), true ) ? $status : 302;
	}

	/**
	 * Where this request should go, or null. The cases of SPEC F5, in its order.
	 */
	public function target(): ?string {
		if ( ! $this->connection()->is_active( 'public_redirect' ) || ! $this->is_visitor_page_request() ) {
			return null;
		}

		$request  = $this->request();
		$frontend = (string) Settings::get()['frontend_url'];
		if ( $this->is_asset_path( $request['path'] ) || $this->is_on_frontend( $frontend, $request['path'] ) ) {
			return null;
		}

		/**
		 * Lets a request through: return false to leave it on WordPress.
		 *
		 * @param bool $redirect True by default.
		 */
		if ( false === (bool) apply_filters( 'perfheadless_public_redirect', true ) ) {
			return null;
		}

		$home = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		$path = $request['path'];
		if ( $this->is_under( $path, $home ) ) {
			$path = substr( $path, strlen( untrailingslashit( $home ) ) );
		}
		$path = '' === $path ? '/' : $path;

		return $frontend . $path . ( '' !== $request['query'] ? '?' . $request['query'] : '' );
	}

	/**
	 * Whether this is a GET or HEAD of a page by someone who is not an editor.
	 */
	private function is_visitor_page_request(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) || current_user_can( 'edit_posts' ) ) {
			return false;
		}

		return ! ( is_feed() || is_robots() || is_favicon() || is_trackback() || is_embed() || '' !== (string) get_query_var( 'sitemap' ) );
	}

	/**
	 * The requested path (full) and its query string, untouched.
	 *
	 * @return array{path: string, query: string}
	 */
	private function request(): array {
		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$parts = explode( '?', (string) $uri, 2 );

		return array(
			'path'  => $parts[0],
			'query' => $parts[1] ?? '',
		);
	}

	/**
	 * Whether the path is inside wp-content, wp-includes or wp-admin.
	 *
	 * @param string $path The full request path.
	 */
	private function is_asset_path( string $path ): bool {
		foreach ( array( content_url(), includes_url(), admin_url() ) as $url ) {
			if ( $this->is_under( $path, (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the frontend lives at this very address and path, which would loop.
	 *
	 * @param string $frontend The saved frontend address.
	 * @param string $path     The full request path.
	 */
	private function is_on_frontend( string $frontend, string $path ): bool {
		$mine   = wp_parse_url( home_url() );
		$theirs = wp_parse_url( $frontend );
		if ( ! is_array( $mine ) || ! is_array( $theirs ) || empty( $theirs['path'] ) ) {
			return false;
		}

		return $this->origin( $mine ) === $this->origin( $theirs ) && $this->is_under( $path, $theirs['path'] );
	}

	/**
	 * Scheme-default-aware host and port of a parsed URL.
	 *
	 * @param array<string, mixed> $url Result of wp_parse_url().
	 */
	private function origin( array $url ): string {
		$scheme = strtolower( (string) ( $url['scheme'] ?? 'http' ) );
		$port   = $url['port'] ?? ( 'https' === $scheme ? 443 : 80 );

		return strtolower( (string) ( $url['host'] ?? '' ) ) . ':' . $port;
	}

	/**
	 * Whether a path is the base or below it.
	 *
	 * @param string $path The request path.
	 * @param string $base A path without trailing slash handling.
	 */
	private function is_under( string $path, string $base ): bool {
		$base = untrailingslashit( $base );
		if ( '' === $base ) {
			return false;
		}

		return $path === $base || 0 === strpos( $path, $base . '/' );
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
