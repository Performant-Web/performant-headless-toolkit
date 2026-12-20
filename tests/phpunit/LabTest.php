<?php
/**
 * Covers the headless lab (SPEC §12).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use WP_Error;

/**
 * Covers Lab: recorded answers and the request log.
 */
class LabTest extends LabTestCase {

	private function post( string $route ) {
		return wp_safe_remote_post( Lab::url() . $route, array( 'body' => 'hello' ) );
	}

	public function test_429_then_200_answers_in_order_and_repeats_the_last() {
		Lab::answer( '/api/revalidate', array( '429-then-200' ) );
		$this->assertSame( 429, wp_remote_retrieve_response_code( $this->post( '/api/revalidate' ) ) );
		$this->assertSame( 200, wp_remote_retrieve_response_code( $this->post( '/api/revalidate' ) ) );
		$this->assertSame( 200, wp_remote_retrieve_response_code( $this->post( '/api/revalidate' ) ) );
	}

	public function test_status_answers_return_their_code() {
		foreach ( array( '200', '204', '401', '403', '404', '500' ) as $name ) {
			Lab::answer( '/r' . $name, array( $name ) );
			$this->assertSame( (int) $name, wp_remote_retrieve_response_code( $this->post( '/r' . $name ) ), $name );
		}
	}

	public function test_no_answer_chosen_is_404() {
		$this->assertSame( 404, wp_remote_retrieve_response_code( $this->post( '/api/none' ) ) );
	}

	public function test_private_redirect_answer() {
		Lab::answer( '/a', array( '307-private' ) );
		$response = $this->post( '/a' );
		$this->assertSame( 307, wp_remote_retrieve_response_code( $response ) );
		$this->assertSame( 'https://10.0.0.1/', wp_remote_retrieve_header( $response, 'location' ) );
	}

	public function test_timeout_and_refused_are_errors() {
		Lab::answer( '/t', array( 'timeout' ) );
		Lab::answer( '/c', array( 'refused' ) );
		$timeout = $this->post( '/t' );
		$refused = $this->post( '/c' );
		$this->assertInstanceOf( WP_Error::class, $timeout );
		$this->assertSame( 'http_request_failed', $timeout->get_error_code() );
		$this->assertSame( 'cURL error 28: Operation timed out after 3000 milliseconds', $timeout->get_error_message() );
		$this->assertSame( 'cURL error 7: Failed to connect to localhost port 8888: Connection refused', $refused->get_error_message() );
	}

	public function test_600kb_body_size() {
		Lab::answer( '/big', array( '600kb' ) );
		$this->assertSame( 614400, strlen( wp_remote_retrieve_body( $this->post( '/big' ) ) ) );
	}

	public function test_other_hosts_are_logged_not_answered() {
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) {
				if ( 'https://example.org/x' !== $url ) {
					return $preempt;
				}
				return array(
					'response' => array(
						'code'    => 418,
						'message' => 'x',
					),
					'headers'  => array(),
					'body'     => '',
					'cookies'  => array(),
					'filename' => null,
				);
			},
			20,
			3
		);
		$response = wp_remote_post(
			'https://example.org/x',
			array(
				'headers' => array( 'X-Test' => 'yes' ),
				'body'    => 'payload',
			)
		);
		$this->assertSame( 418, wp_remote_retrieve_response_code( $response ) );
		$log = Lab::requests();
		$this->assertCount( 1, $log );
		$this->assertSame( 'POST', $log[0]['method'] );
		$this->assertSame( 'https://example.org/x', $log[0]['url'] );
		$this->assertSame( 'yes', $log[0]['headers']['X-Test'] );
		$this->assertSame( 'payload', $log[0]['body'] );
		$this->assertNull( $log[0]['lab_route'] );
	}

	public function test_lab_requests_are_logged_with_their_body() {
		$this->post( '/api/revalidate' );
		$log = Lab::requests();
		$this->assertSame( 'hello', $log[0]['body'] );
		$this->assertSame( '/api/revalidate', $log[0]['lab_route'] );
	}

	public function test_stopped_lab_answers_and_logs_nothing() {
		Lab::answer( '/api/revalidate', array( '200' ) );
		Lab::stop();
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked', 'blocked' ) );
		$response = $this->post( '/api/revalidate' );
		$this->assertSame( 'blocked', $response->get_error_code() );
		$this->assertSame( array(), Lab::requests() );
	}
}
