<?php
/**
 * REST base (CORE C4): route registration with a mandatory permission check, and the error shape.
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Core;

use WP_Error;

/**
 * Extend it and call admin_route(). A route can't be added without a permission callback.
 */
abstract class RestBase {

	public const NAMESPACE = 'performant-headless/v1';

	/**
	 * Hook the routes.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Register this class's routes with admin_route().
	 */
	abstract public function routes(): void;

	/**
	 * Whether the current user may use the admin routes. A cookie request without a valid REST nonce
	 * reaches here as a logged-out user (WordPress's own check), so it is refused too.
	 */
	public function can_manage(): bool {
		/**
		 * The capability the admin screen and its REST routes need.
		 *
		 * @param string $capability Default manage_options.
		 */
		return current_user_can( (string) apply_filters( 'perfheadless_capability', 'manage_options' ) );
	}

	/**
	 * Register an admin route.
	 *
	 * @param string                               $path     Path under the namespace, starting with /.
	 * @param string                               $methods  HTTP method.
	 * @param callable                             $callback Handler.
	 * @param array<string, array<string, string>> $args     Argument schemas.
	 */
	protected function admin_route( string $path, string $methods, callable $callback, array $args = array() ): void {
		register_rest_route(
			self::NAMESPACE,
			'/' . ltrim( $path, '/' ),
			array(
				'methods'             => $methods,
				'callback'            => $callback,
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => $args,
			)
		);
	}

	/**
	 * An error in C4's shape.
	 *
	 * @param string      $code    Code without the prefix.
	 * @param string      $message Translated message.
	 * @param int         $status  HTTP status.
	 * @param string|null $field   The input key at fault, if one is.
	 */
	protected function error( string $code, string $message, int $status, ?string $field = null ): WP_Error {
		$data = array( 'status' => $status );
		if ( null !== $field ) {
			$data['field'] = $field;
		}

		return new WP_Error( 'perfheadless_' . $code, $message, $data );
	}
}
