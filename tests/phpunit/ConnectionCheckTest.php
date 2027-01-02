<?php
/**
 * Covers ConnectionCheck: the two test calls and their lines (SPEC F1).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\ConnectionCheck;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Secret;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the changes table.

/**
 * Covers the ConnectionCheck class against the lab.
 */
class ConnectionCheckTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	/**
	 * Name => addresses for the fake resolver.
	 *
	 * @var array<string, string[]>
	 */
	private array $dns = array();

	public function set_up() {
		parent::set_up();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
		$this->dns = array();
	}

	private function connect( string $url = '' ): ConnectionCheck {
		$secret     = new Secret();
		$connection = new Connection( $secret, fn( string $host ) => $this->dns[ $host ] ?? array() );
		$saved      = $connection->save(
			array(
				'frontend_url' => '' === $url ? Lab::url() : $url,
				'secret'       => self::SECRET,
			)
		);
		$this->assertNotWPError( $saved );

		return new ConnectionCheck( $connection, $secret );
	}

	/**
	 * Run with the answers for both routes.
	 *
	 * @param string $post POST answer name.
	 * @param string $get  GET answer name.
	 * @return array<int, array<string, mixed>>
	 */
	private function run_with( string $post, string $get = '401' ): array {
		$check = $this->connect();
		Lab::answer( '/api/revalidate', array( $post ) );
		Lab::answer( '/api/draft', array( $get ) );
		$lines = $check->run();
		$this->assertIsArray( $lines );

		return $lines;
	}

	public function test_expected_answers_make_two_signed_requests() {
		$lines = $this->run_with( '200' );
		$this->assertCount( 2, Lab::requests() );
		$this->assertSame( array( 'revalidate', 'preview' ), array_column( $lines, 'call' ) );
		$this->assertTrue( $lines[0]['ok'] );
		$this->assertTrue( $lines[1]['ok'] );
		$this->assertSame( 'The frontend accepted a signed test call.', $lines[0]['line'] );
		$this->assertSame( 'The preview route is there and asks for a token.', $lines[1]['line'] );

		$post = Lab::requests()[0];
		$this->assertSame( 'POST', $post['method'] );
		$this->assertSame( Lab::url() . '/api/revalidate', $post['url'] );
		$data = json_decode( $post['body'], true );
		$this->assertSame( 'test', $data['event'] );
		$this->assertSame( array(), $data['paths'] );
		$this->assertSame( array(), $data['tags'] );
		$signature = 't=' . $data['sent'] . ',v1=' . hash_hmac( 'sha256', $data['sent'] . '.' . $post['body'], self::SECRET );
		$this->assertSame( $signature, $post['headers']['X-Performant-Signature'] );
		$this->assertSame( 'application/json', $post['headers']['Content-Type'] );
		$this->assertStringNotContainsString( self::SECRET, wp_json_encode( $post ) );

		$get = Lab::requests()[1];
		$this->assertSame( 'GET', $get['method'] );
		$this->assertArrayNotHasKey( 'X-Performant-Signature', $get['headers'] );
	}

	/**
	 * Answer name and expected line for each POST answer.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function post_lines(): array {
		$no_route = 'No revalidate route at %s/api/revalidate. Add the route handler below, or correct the route.';
		$refused  = "The frontend refused the signature. Check that PERFORMANT_HEADLESS_SECRET on the frontend matches the secret saved here, and that both servers' clocks are right.";
		return array(
			'401'     => array( '401', $refused ),
			'403'     => array( '403', $refused ),
			'404'     => array( '404', $no_route ),
			'405'     => array( '405', $no_route ),
			'307'     => array( '307-private', 'The frontend answered with a redirect to https://10.0.0.1. Save that address instead.' ),
			'timeout' => array( 'timeout', "The frontend didn't answer: cURL error 28: Operation timed out after 3000 milliseconds." ),
			'refused' => array( 'refused', "The frontend didn't answer: cURL error 7: Failed to connect to localhost port 8888: Connection refused." ),
			'500'     => array( '500', 'The frontend answered 500. ' ),
		);
	}

	/**
	 * Each line of the POST half of the table.
	 *
	 * @dataProvider post_lines
	 * @param string $answer Lab answer name.
	 * @param string $line   Expected line, %s is the address.
	 */
	public function test_each_post_line( string $answer, string $line ) {
		$lines = $this->run_with( $answer );
		$this->assertFalse( $lines[0]['ok'] );
		$this->assertSame( sprintf( $line, Lab::url() ), $lines[0]['line'] );
		$this->assertCount( 2, Lab::requests(), 'One request per call.' );
	}

	public function test_a_301_names_the_scheme_and_host_of_a_relative_location() {
		// The lab has no relative redirect; the helper's contract is the frontend's own scheme and host.
		$check = $this->connect();
		$m     = perfheadless_accessible( new \ReflectionMethod( $check, 'redirect_target' ) );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		$this->assertSame( wp_parse_url( Lab::url(), PHP_URL_SCHEME ) . '://' . wp_parse_url( Lab::url(), PHP_URL_HOST ), $m->invoke( $check, '/elsewhere' ) );
	}

	public function test_get_lines() {
		$cases = array(
			'404'     => array( 'No preview route at ' . Lab::url() . '/api/draft. Add the route handler below, or correct the route.', false ),
			'405'     => array( 'No preview route at ' . Lab::url() . '/api/draft. Add the route handler below, or correct the route.', false ),
			'200'     => array( 'The preview route answered without asking for a token. Make sure it checks the token before it switches draft mode on.', false ),
			'302'     => array( 'The preview route answered without asking for a token. Make sure it checks the token before it switches draft mode on.', false ),
			'500'     => array( 'The preview route answered 500.', false ),
			'timeout' => array( "The preview route didn't answer: cURL error 28: Operation timed out after 3000 milliseconds.", false ),
		);
		foreach ( $cases as $answer => $expected ) {
			Lab::stop();
			Lab::start();
			$lines = $this->run_with( '200', (string) $answer );
			$this->assertSame( $expected[0], $lines[1]['line'], (string) $answer );
			$this->assertSame( $expected[1], $lines[1]['ok'], (string) $answer );
		}
	}

	public function test_other_answer_shows_code_and_body_excerpt() {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) {
				unset( $args );
				return str_ends_with( $url, '/api/revalidate' )
					? array(
						'headers'  => array(),
						'body'     => str_repeat( 'a', 300 ),
						'response' => array(
							'code'    => 418,
							'message' => '',
						),
					)
					: $pre;
			},
			5,
			3
		);
		$lines = $this->run_with( '200' );
		$this->assertSame( 'The frontend answered 418. ' . str_repeat( 'a', 200 ), $lines[0]['line'] );
		$this->assertSame( 'other', Settings::state()['last_call']['kind'] );
		$this->assertSame( str_repeat( 'a', 200 ), Settings::state()['last_call']['error'] );
	}

	public function test_not_connected_makes_no_request() {
		$secret = new Secret();
		$check  = new ConnectionCheck( new Connection( $secret ), $secret );
		$result = $check->run();
		$this->assertWPError( $result );
		$this->assertSame( 'perfheadless_not_connected', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertCount( 0, Lab::requests() );
	}

	public function test_an_address_that_turned_private_makes_no_request() {
		$check = $this->connect( 'https://93.184.216.34' );
		Settings::update( array( 'frontend_url' => 'https://frontend.example' ) );
		$this->dns['frontend.example'] = array( '10.0.0.5' );
		$lines                         = $check->run();

		$this->assertCount( 0, Lab::requests() );
		$message = 'frontend.example is a private or local address. The frontend must be on a public address.';
		$this->assertSame( $message, $lines[0]['line'] );
		$this->assertSame( $message, $lines[1]['line'] );
		$this->assertFalse( $lines[0]['ok'] );
		$this->assertSame( 'unsafe', Settings::state()['last_call']['kind'] );
	}

	public function test_a_401_sets_last_call_but_not_last_sent_and_adds_no_change_row() {
		global $wpdb;
		Settings::update_state( array( 'last_sent' => 1234 ) );
		$table  = $wpdb->prefix . 'perfheadless_changes';
		$before = $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		$this->run_with( '401' );
		$state = Settings::state();
		$this->assertSame( 'refused', $state['last_call']['kind'] );
		$this->assertSame( 401, $state['last_call']['code'] );
		$this->assertSame( 1234, $state['last_sent'] );
		$this->assertSame( $before, $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );
	}

	public function test_the_get_changes_no_state() {
		$this->run_with( '200', '500' );
		$this->assertSame( 'ok', Settings::state()['last_call']['kind'] );
	}

	public function test_kind() {
		$expected = array(
			200 => 'ok',
			204 => 'ok',
			401 => 'refused',
			403 => 'refused',
			404 => 'no_route',
			405 => 'no_route',
			301 => 'redirected',
			308 => 'redirected',
			408 => 'retryable',
			425 => 'retryable',
			429 => 'retryable',
			500 => 'retryable',
			503 => 'retryable',
			418 => 'other',
		);
		foreach ( $expected as $code => $kind ) {
			$this->assertSame( $kind, ConnectionCheck::kind( $code, '', false ), (string) $code );
		}
		$this->assertSame( 'retryable', ConnectionCheck::kind( 0, 'cURL error 28', false ) );
		$this->assertSame( 'unsafe', ConnectionCheck::kind( 0, 'x', true ) );
	}
}
