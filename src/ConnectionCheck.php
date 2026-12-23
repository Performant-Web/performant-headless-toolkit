<?php
/**
 * Test connection: the two calls and the line for each answer (SPEC F1).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit;

use Performant\HeadlessToolkit\Core\Http;
use Performant\HeadlessToolkit\Core\Settings;
use WP_Error;

/**
 * Runs a signed POST to the revalidate route and a plain GET to the preview route. Never retries, never follows
 * a redirect, changes no row, and only the POST's result touches the status header (never "Last change sent").
 */
final class ConnectionCheck {

	/**
	 * The saved connection.
	 *
	 * @var Connection
	 */
	private $connection;

	/**
	 * The secret store, used to sign the POST.
	 *
	 * @var Secret
	 */
	private $secret;

	/**
	 * Build the check.
	 *
	 * @param Connection $connection The saved connection and its address rules.
	 * @param Secret     $secret     The secret store.
	 */
	public function __construct( Connection $connection, Secret $secret ) {
		$this->connection = $connection;
		$this->secret     = $secret;
	}

	/**
	 * Run both calls.
	 *
	 * @return array<int, array{call: string, ok: bool, code: int, line: string}>|WP_Error
	 */
	public function run() {
		if ( ! $this->connection->is_connected() ) {
			return new WP_Error( 'perfheadless_not_connected', 'No frontend address and secret are saved.', array( 'status' => 409 ) );
		}

		return array( $this->revalidate(), $this->preview() );
	}

	/**
	 * Map an answer to F3's kind.
	 *
	 * @param int    $code   HTTP status, 0 when there was no answer.
	 * @param string $error  Connection error text, if any.
	 * @param bool   $unsafe Whether the address check failed.
	 */
	public static function kind( int $code, string $error, bool $unsafe ): string {
		if ( $unsafe ) {
			return 'unsafe';
		}
		if ( 0 === $code || '' !== $error ) {
			return 'retryable';
		}
		if ( $code >= 200 && $code < 300 ) {
			return 'ok';
		}
		if ( in_array( $code, array( 401, 403 ), true ) ) {
			return 'refused';
		}
		if ( in_array( $code, array( 404, 405 ), true ) ) {
			return 'no_route';
		}
		if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
			return 'redirected';
		}
		if ( in_array( $code, array( 408, 425, 429 ), true ) || $code >= 500 ) {
			return 'retryable';
		}

		return 'other';
	}

	/**
	 * The signed POST; its result is saved as the last call.
	 *
	 * @return array{call: string, ok: bool, code: int, line: string}
	 */
	private function revalidate(): array {
		$url   = $this->connection->url_for( 'revalidate' );
		$safe  = $this->connection->check_before_call();
		$code  = 0;
		$error = '';
		$line  = '';
		if ( is_wp_error( $safe ) ) {
			$error = $safe->get_error_message();
			$line  = $error;
			$kind  = self::kind( 0, '', true );
		} else {
			$time   = time();
			$body   = (string) wp_json_encode(
				array(
					'event' => 'test',
					'paths' => array(),
					'tags'  => array(),
					'sent'  => $time,
				)
			);
			$answer = Http::request(
				'POST',
				$url,
				array(
					'timeout' => 10,
					'purpose' => 'test',
					'body'    => $body,
					'headers' => array(
						'Content-Type'           => 'application/json',
						'X-Performant-Signature' => $this->secret->sign( $body, $time ),
					),
				)
			);
			$code   = $answer['code'];
			$kind   = self::kind( $code, $answer['error'], false );
			$line   = $this->post_line( $kind, $answer, $url );
			$error  = $this->detail( $kind, $answer );
		}

		Settings::update_state(
			array(
				'last_call' => array(
					'kind'  => $kind,
					'code'  => $code,
					'error' => $error,
					'time'  => time(),
				),
			)
		);

		return array(
			'call' => 'revalidate',
			'ok'   => 'ok' === $kind,
			'code' => $code,
			'line' => $line,
		);
	}

	/**
	 * The plain GET; changes nothing.
	 *
	 * @return array{call: string, ok: bool, code: int, line: string}
	 */
	private function preview(): array {
		$url  = $this->connection->url_for( 'preview' );
		$safe = $this->connection->check_before_call();
		if ( is_wp_error( $safe ) ) {
			return $this->get_result( 0, $safe->get_error_message(), false );
		}

		$answer = Http::request(
			'GET',
			$url,
			array(
				'timeout' => 10,
				'purpose' => 'test',
			)
		);
		if ( 0 === $answer['code'] ) {
			return $this->get_result( 0, "The preview route didn't answer: " . $answer['error'] . '.', false );
		}

		$code = $answer['code'];
		if ( 401 === $code ) {
			return $this->get_result( $code, 'The preview route is there and asks for a token.', true );
		}
		if ( in_array( $code, array( 404, 405 ), true ) ) {
			return $this->get_result( $code, 'No preview route at ' . $url . '. Add the route handler below, or correct the route.', false );
		}
		if ( $code >= 200 && $code < 400 ) {
			return $this->get_result( $code, 'The preview route answered without asking for a token. Make sure it checks the token before it switches draft mode on.', false );
		}

		return $this->get_result( $code, 'The preview route answered ' . $code . '.', false );
	}

	/**
	 * Build a result row for the GET.
	 *
	 * @param int    $code HTTP status.
	 * @param string $line The line shown.
	 * @param bool   $ok   Whether this is the expected answer.
	 * @return array{call: string, ok: bool, code: int, line: string}
	 */
	private function get_result( int $code, string $line, bool $ok ): array {
		return array(
			'call' => 'preview',
			'ok'   => $ok,
			'code' => $code,
			'line' => $line,
		);
	}

	/**
	 * The line for the POST's answer.
	 *
	 * @param string               $kind   F3's kind.
	 * @param array<string, mixed> $answer Result of Http::request().
	 * @param string               $url    Address and route.
	 */
	private function post_line( string $kind, array $answer, string $url ): string {
		switch ( $kind ) {
			case 'ok':
				return 'The frontend accepted a signed test call.';
			case 'refused':
				return "The frontend refused the signature. Check that PERFORMANT_HEADLESS_SECRET on the frontend matches the secret saved here, and that both servers' clocks are right.";
			case 'no_route':
				return 'No revalidate route at ' . $url . '. Add the route handler below, or correct the route.';
			case 'redirected':
				return 'The frontend answered with a redirect to ' . $this->redirect_target( (string) $answer['location'] ) . '. Save that address instead.';
		}
		if ( 0 === $answer['code'] ) {
			return "The frontend didn't answer: " . $answer['error'] . '.';
		}

		return $this->other_line( $answer );
	}

	/**
	 * What the status header shows for the POST.
	 *
	 * @param string               $kind   F3's kind.
	 * @param array<string, mixed> $answer Result of Http::request().
	 */
	private function detail( string $kind, array $answer ): string {
		if ( 'redirected' === $kind ) {
			return $this->redirect_target( (string) $answer['location'] );
		}
		if ( '' !== $answer['error'] ) {
			return (string) $answer['error'];
		}

		return 'other' === $kind ? substr( (string) $answer['body'], 0, 200 ) : '';
	}

	/**
	 * "The frontend answered <code>." with the first 200 characters of the body (escaped where printed).
	 *
	 * @param array<string, mixed> $answer Result of Http::request().
	 */
	private function other_line( array $answer ): string {
		return 'The frontend answered ' . $answer['code'] . '. ' . substr( (string) $answer['body'], 0, 200 );
	}

	/**
	 * Scheme and host of a Location header. A relative or unparsable one stays on the frontend's own host.
	 *
	 * @param string $location The Location header.
	 */
	private function redirect_target( string $location ): string {
		$parts = wp_parse_url( $location );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			$parts = wp_parse_url( (string) Settings::get()['frontend_url'] );
			$parts = is_array( $parts ) ? $parts : array();
		}

		return ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' );
	}
}
