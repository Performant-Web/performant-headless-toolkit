<?php
/**
 * Covers Core\Http: the wrapper every outbound call uses (SPEC §13; CORE C7).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Core;

use Performant\HeadlessToolkit\Core\Events;
use Performant\HeadlessToolkit\Core\Http;
use Performant\HeadlessToolkit\Lifecycle;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Http::request() with a pre_http_request stub.
 */
class HttpTest extends WP_UnitTestCase {

	/**
	 * Requests the stub saw.
	 *
	 * @var array
	 */
	private array $calls = array();

	public function set_up() {
		parent::set_up();
		global $wpdb;
		// The log table is a real one here: dbDelta() cannot make a temporary table.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::activate();
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'perfheadless_log' ) ); // phpcs:ignore
		$this->calls = array();
	}

	private function stub( $answer ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $answer ) {
				$this->calls[] = array( $args, $url );
				return $answer;
			},
			10,
			3
		);
	}

	private function answer( int $code, string $body = '', array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	public function test_request_arguments() {
		$this->stub( $this->answer( 200 ) );
		Http::request( 'POST', 'https://front.example.com/api/x', array( 'timeout' => 3 ) );
		$args = $this->calls[0][0];
		$this->assertSame( 0, $args['redirection'] );
		$this->assertSame( 8192, $args['limit_response_size'] );
		$this->assertSame( 'PerformantHeadlessToolkit/' . PERFHEADLESS_VERSION, $args['user-agent'] );
		$this->assertSame( 3, $args['timeout'] );
	}

	public function test_a_redirect_is_not_followed() {
		$this->stub( $this->answer( 307, '', array( 'location' => 'https://elsewhere.example.com/' ) ) );
		$result = Http::request( 'GET', 'https://front.example.com/', array( 'timeout' => 3 ) );
		$this->assertSame( 307, $result['code'] );
		$this->assertSame( 'https://elsewhere.example.com/', $result['location'] );
		$this->assertCount( 1, $this->calls );
	}

	public function test_a_large_body_is_cut() {
		$this->stub( $this->answer( 200, str_repeat( 'a', 600 * 1024 ) ) );
		$result = Http::request( 'GET', 'https://front.example.com/', array( 'timeout' => 3 ) );
		$this->assertSame( 8192, strlen( $result['body'] ) );
	}

	public function test_a_timeout_returns_code_zero() {
		$this->stub( new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) );
		$result = Http::request( 'GET', 'https://front.example.com/', array( 'timeout' => 3 ) );
		$this->assertSame( 0, $result['code'] );
		$this->assertSame( 'cURL error 28: timed out', $result['error'] );
		$this->assertSame( 'failure', Events::latest( 1 )[0]['level'] );
	}

	public function test_the_log_row_has_the_host_and_nothing_else_of_the_request() {
		$this->stub( $this->answer( 500, 'answer-body' ) );
		Http::request(
			'POST',
			'https://front.example.com/secret-path?token=querytoken',
			array(
				'timeout' => 3,
				'headers' => array( 'X-Sig' => 'sig-value-123' ),
				'body'    => 'request-body-456',
				'purpose' => 'change',
			)
		);
		$rows = Events::latest( 5 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'front.example.com', $rows[0]['data']['host'] );
		$this->assertSame( 'change', $rows[0]['data']['purpose'] );
		$this->assertSame( 'failure', $rows[0]['level'] );
		$text = wp_json_encode( $rows[0] );
		foreach ( array( 'secret-path', 'querytoken', 'sig-value-123', 'request-body-456', 'answer-body' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $text );
		}
	}
}
