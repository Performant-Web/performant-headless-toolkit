<?php
/**
 * The headless lab (SPEC §12): a stand-in frontend with recorded answers and a log of every request.
 *
 * Test-only: tests/ never ships (.distignore). The frontend lives at <home URL>/lab-frontend, on the
 * dev site's own host, so no rule about foreign hosts is loosened. Only URLs under it are answered;
 * every request, answered or not, is logged.
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use WP_Error;

/**
 * Answers requests to the lab's address from a queue per route and logs all requests.
 */
class Lab {

	const PATH           = '/lab-frontend';
	const ANSWERS_OPTION = 'perfheadless_lab_answers';

	/**
	 * Whether the lab is on.
	 *
	 * @var bool
	 */
	private static $active = false;

	/**
	 * File the log is written to, or empty to keep it in memory.
	 *
	 * @var string
	 */
	private static $log_file = '';

	/**
	 * Requests so far, when kept in memory.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private static $memory = array();

	/**
	 * Answers chosen per route, when set from PHPUnit.
	 *
	 * @var array<string, array<int, string>>
	 */
	private static $answers = array();

	/**
	 * Switch the lab on. A log file path keeps the log on disk (the dev site), none keeps it in memory (PHPUnit).
	 *
	 * @param string $log_file Absolute path of the JSON-lines log, or ''.
	 */
	public static function start( string $log_file = '' ): void {
		self::stop();
		self::$active   = true;
		self::$log_file = $log_file;
		add_filter( 'pre_http_request', array( self::class, 'answer_request' ), 10, 3 );
		add_filter( 'pre_http_request', array( self::class, 'log_request' ), PHP_INT_MAX, 3 );
	}

	/**
	 * Switch the lab off and forget its answers and memory log.
	 */
	public static function stop(): void {
		remove_filter( 'pre_http_request', array( self::class, 'answer_request' ), 10 );
		remove_filter( 'pre_http_request', array( self::class, 'log_request' ), PHP_INT_MAX );
		self::$active   = false;
		self::$log_file = '';
		self::$memory   = array();
		self::$answers  = array();
	}

	/**
	 * The frontend address.
	 */
	public static function url(): string {
		return home_url( self::PATH );
	}

	/**
	 * Choose the answers for a route, used in order, the last repeated.
	 *
	 * @param string             $route Path after /lab-frontend, e.g. /api/revalidate.
	 * @param array<int, string> $queue Answer names.
	 */
	public static function answer( string $route, array $queue ): void {
		self::$answers[ $route ] = $queue;
	}

	/**
	 * Every request logged so far.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function requests(): array {
		if ( '' === self::$log_file ) {
			return self::$memory;
		}
		$lines = is_readable( self::$log_file ) ? file( self::$log_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : false;
		return array_map(
			static function ( $line ) {
				return json_decode( $line, true );
			},
			$lines ? $lines : array()
		);
	}

	/**
	 * Answer a request to the lab's address; leave any other alone.
	 *
	 * @param false|array<string, mixed>|WP_Error $preempt Earlier answer.
	 * @param array<string, mixed>                $args    Request arguments.
	 * @param string                              $url     Request URL.
	 * @return false|array<string, mixed>|WP_Error
	 */
	public static function answer_request( $preempt, $args, $url ) {
		unset( $args );
		$route = self::route_of( (string) $url );
		if ( ! self::$active || null === $route || false !== $preempt ) {
			return $preempt;
		}
		$queue = self::queue_for( $route );
		$seen  = count(
			array_filter(
				self::requests(),
				static function ( $request ) use ( $route ) {
					return ( $request['lab_route'] ?? null ) === $route;
				}
			)
		);
		return self::response( $queue[ min( $seen, count( $queue ) - 1 ) ] );
	}

	/**
	 * Log a request (method, URL, headers, body), whether the lab answered it or not.
	 *
	 * @param false|array<string, mixed>|WP_Error $preempt Earlier answer.
	 * @param array<string, mixed>                $args    Request arguments.
	 * @param string                              $url     Request URL.
	 * @return false|array<string, mixed>|WP_Error
	 */
	public static function log_request( $preempt, $args, $url ) {
		if ( ! self::$active ) {
			return $preempt;
		}
		$entry = array(
			'method'    => (string) ( $args['method'] ?? 'GET' ),
			'url'       => (string) $url,
			'headers'   => (array) ( $args['headers'] ?? array() ),
			'body'      => $args['body'] ?? '',
			'timeout'   => $args['timeout'] ?? null,
			'lab_route' => self::route_of( (string) $url ),
		);
		if ( '' === self::$log_file ) {
			self::$memory[] = $entry;
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test-only log.
			file_put_contents( self::$log_file, wp_json_encode( $entry ) . "\n", FILE_APPEND | LOCK_EX );
		}
		return $preempt;
	}

	/**
	 * The route of a URL under the lab's address, or null for any other URL.
	 *
	 * @param string $url Request URL.
	 */
	private static function route_of( string $url ): ?string {
		$base = self::url();
		if ( $url !== $base && ! str_starts_with( $url, $base . '/' ) && ! str_starts_with( $url, $base . '?' ) ) {
			return null;
		}
		$path = (string) wp_parse_url( substr( $url, strlen( $base ) ), PHP_URL_PATH );
		return '' === $path ? '/' : $path;
	}

	/**
	 * Answer names chosen for a route; 404 when none.
	 *
	 * @param string $route Route.
	 * @return array<int, string>
	 */
	private static function queue_for( string $route ): array {
		$chosen = self::$answers + (array) get_option( self::ANSWERS_OPTION, array() );
		$queue  = array();
		foreach ( (array) ( $chosen[ $route ] ?? array() ) as $name ) {
			$queue = array_merge( $queue, '429-then-200' === $name ? array( '429', '200' ) : array( (string) $name ) );
		}
		return $queue ? $queue : array( '404' );
	}

	/**
	 * The response a named answer stands for.
	 *
	 * @param string $name Answer name.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function response( string $name ) {
		switch ( $name ) {
			case 'timeout':
				return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 3000 milliseconds' );
			case 'refused':
				return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to localhost port 8888: Connection refused' );
			case '307-private':
				return self::reply( 307, array( 'location' => 'https://10.0.0.1/' ) );
			case '600kb':
				return self::reply( 200, array(), str_repeat( 'x', 600 * 1024 ) );
			case '400-long':
				return self::reply( 400, array(), str_repeat( 'a', 300 ) );
			default:
				return self::reply( (int) $name );
		}
	}

	/**
	 * A response array as wp_remote_request() returns.
	 *
	 * @param int                   $code    Status code.
	 * @param array<string, string> $headers Response headers.
	 * @param string                $body    Body.
	 * @return array<string, mixed>
	 */
	private static function reply( int $code, array $headers = array(), string $body = '' ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => get_status_header_desc( $code ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
