<?php
/**
 * The one HTTP wrapper every outbound call of the plugin uses (SPEC §13; CORE C7).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Core;

/**
 * Makes a request with no redirects, no retries and at most 8 KB of the answer, and logs it: host, code and
 * milliseconds, never the path, query, body, headers, signature or a token. Checking the address is the caller's job.
 */
final class Http {

	public const MAX_BYTES = 8192;

	/**
	 * Send one request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $url    Address, already checked by the caller.
	 * @param array<string, mixed> $args   timeout (seconds, required), headers, body, purpose.
	 * @return array{code: int, error: string, location: string, body: string, ms: int}
	 */
	public static function request( string $method, string $url, array $args ): array {
		$start    = microtime( true );
		$response = wp_safe_remote_request(
			$url,
			array(
				'method'              => $method,
				'timeout'             => (int) ( $args['timeout'] ?? 3 ),
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES,
				'user-agent'          => 'PerformantHeadlessToolkit/' . PERFHEADLESS_VERSION,
				'headers'             => (array) ( $args['headers'] ?? array() ),
				'body'                => (string) ( $args['body'] ?? '' ),
			)
		);
		$ms       = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			$result = array(
				'code'     => 0,
				'error'    => $response->get_error_message(),
				'location' => '',
				'body'     => '',
				'ms'       => $ms,
			);
		} else {
			$result = array(
				'code'     => (int) wp_remote_retrieve_response_code( $response ),
				'error'    => '',
				'location' => (string) implode( ',', (array) wp_remote_retrieve_header( $response, 'location' ) ),
				'body'     => substr( (string) wp_remote_retrieve_body( $response ), 0, self::MAX_BYTES ),
				'ms'       => $ms,
			);
		}
		self::log( $method, $url, (string) ( $args['purpose'] ?? '' ), $result );

		return $result;
	}

	/**
	 * One log row per request.
	 *
	 * @param string               $method  HTTP method.
	 * @param string               $url     Address; only its host is kept.
	 * @param string               $purpose What the call was for.
	 * @param array<string, mixed> $result  The result of request().
	 */
	private static function log( string $method, string $url, string $purpose, array $result ): void {
		$data = array(
			'purpose' => $purpose,
			'method'  => $method,
			'host'    => (string) wp_parse_url( $url, PHP_URL_HOST ),
			'code'    => $result['code'],
			'ms'      => $result['ms'],
		);
		if ( '' !== $result['error'] ) {
			$data['error'] = $result['error'];
		}
		$failed = '' !== $result['error'] || $result['code'] >= 400;
		Events::record( 'http', $data, $failed ? 'failure' : 'info', $failed ? self::summary( $data ) : '' );
	}

	/**
	 * A one-line message for a failed call.
	 *
	 * @param array<string, mixed> $data The logged data.
	 */
	private static function summary( array $data ): string {
		$what = isset( $data['error'] ) ? $data['error'] : 'HTTP ' . $data['code'];
		return $data['host'] . ': ' . $what;
	}
}
