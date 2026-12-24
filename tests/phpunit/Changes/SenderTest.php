<?php
/**
 * Covers Sender: one signed batch and what each answer means (SPEC F3).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Changes;

use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Changes\Sender;
use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Tests\Lab;
use Performant\HeadlessToolkit\Tests\LabTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the changes table.

/**
 * Covers the Sender class against the lab.
 */
class SenderTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	/**
	 * The fixed clock.
	 *
	 * @var int
	 */
	private int $now = 1800000000;

	/**
	 * Name => addresses for the fake resolver.
	 *
	 * @var array<string, string[]>
	 */
	private array $dns = array();

	/**
	 * Ids passed to perfheadless_change_sent.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $fired = array();

	public function set_up() {
		parent::set_up();
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::ensure();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
		update_option( 'permalink_structure', '/%postname%/' );
		$this->dns   = array();
		$this->fired = array();
		add_action(
			'perfheadless_change_sent',
			function ( ...$args ) {
				$this->fired[] = $args;
			},
			10,
			3
		);
	}

	public function tear_down() {
		$this->drop_tables();
		parent::tear_down();
	}

	private function drop_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $name );
		}
		delete_option( Lifecycle::VERSION_OPTION );
	}

	private function sender( bool $refresh = true ): Sender {
		$clock      = fn() => $this->now;
		$secret     = new Secret( $clock );
		$connection = new Connection( $secret, fn( string $host ) => $this->dns[ $host ] ?? array() );
		$saved      = $connection->save(
			array(
				'frontend_url' => Lab::url(),
				'secret'       => self::SECRET,
				'refresh_on'   => $refresh,
			)
		);
		$this->assertNotWPError( $saved );

		return new Sender( $connection, $secret, new Outbox( $clock ), $clock );
	}

	private function outbox(): Outbox {
		return new Outbox( fn() => $this->now );
	}

	private function queue( int $post = 123, array $paths = array( '/hello/', '/', '/category/news/' ), array $tags = array( 'post-123', 'type-post', 'term-5' ) ): void {
		$this->outbox()->write(
			array(
				array(
					'reason'      => 'save',
					'object_type' => 'post',
					'object_id'   => $post,
					'paths'       => $paths,
					'tags'        => $tags,
				),
			)
		);
	}

	private function rows(): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . $wpdb->prefix . 'perfheadless_changes ORDER BY id', ARRAY_A );
	}

	public function test_a_batch_is_one_signed_post_and_is_recorded() {
		$sender = $this->sender();
		$this->queue();
		Lab::answer( '/api/revalidate', array( '200' ) );

		$result = $sender->send_batch( 5 );

		$this->assertCount( 1, Lab::requests() );
		$post = Lab::requests()[0];
		$this->assertSame( 'POST', $post['method'] );
		$this->assertSame( Lab::url() . '/api/revalidate', $post['url'] );
		$this->assertSame(
			'{"event":"change","paths":["\/hello\/","\/","\/category\/news\/"],"tags":["post-123","type-post","term-5"],"sent":' . $this->now . '}',
			$post['body']
		);
		$this->assertSame( 'application/json', $post['headers']['Content-Type'] );
		$this->assertSame( ( new Secret() )->sign( $post['body'], $this->now ), $post['headers']['X-Performant-Signature'] );

		$rows = $this->rows();
		$this->assertSame( 'sent', $rows[0]['state'] );
		$this->assertSame( '200', $rows[0]['code'] );
		$this->assertNotNull( $rows[0]['ms'] );
		$state = Settings::state();
		$this->assertSame( $this->now, $state['last_sent'] );
		$this->assertSame( 'ok', $state['last_call']['kind'] );
		$this->assertSame( array( array( array( (int) $rows[0]['id'] ), 200, 'ok' ) ), $this->fired );
		$this->assertSame( 'ok', $result['kind'] );
	}

	/**
	 * Answer name => state, kind, attempts.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function answers(): array {
		return array(
			'204'     => array( '204', 'sent', 'ok' ),
			'401'     => array( '401', 'failed', 'refused' ),
			'403'     => array( '403', 'failed', 'refused' ),
			'404'     => array( '404', 'failed', 'no_route' ),
			'307'     => array( '307-private', 'failed', 'redirected' ),
			'500'     => array( '500', 'waiting', 'retryable' ),
			'429'     => array( '429', 'waiting', 'retryable' ),
			'timeout' => array( 'timeout', 'waiting', 'retryable' ),
			'refused' => array( 'refused', 'waiting', 'retryable' ),
			'600kb'   => array( '600kb', 'sent', 'ok' ),
			'400'     => array( '400', 'failed', 'other' ),
		);
	}

	/**
	 * Each lab answer gives its row.
	 *
	 * @dataProvider answers
	 * @param string $answer Lab answer.
	 * @param string $state  Expected state.
	 * @param string $kind   Expected kind.
	 */
	public function test_each_answer_gives_its_row( string $answer, string $state, string $kind ) {
		$sender = $this->sender();
		$this->queue();
		Lab::answer( '/api/revalidate', array( $answer ) );

		$result = $sender->send_batch( 5 );

		$row = $this->rows()[0];
		$this->assertSame( $state, $row['state'] );
		$this->assertSame( $kind, $row['kind'] );
		$this->assertSame( $kind, $result['kind'] );
		$this->assertSame( $kind, Settings::state()['last_call']['kind'] );
		if ( 'waiting' === $state ) {
			$this->assertSame( '0', $row['attempts'] );
		}
		if ( 'redirected' === $kind ) {
			$this->assertStringContainsString( 'https://10.0.0.1', $row['detail'] );
			$this->assertCount( 1, Lab::requests() );
		}
		$this->assertStringNotContainsString( self::SECRET, wp_json_encode( array( $row, get_option( Settings::STATE_OPTION ), Lab::requests() ) ) );
	}

	public function test_other_answer_keeps_a_200_character_excerpt() {
		$sender = $this->sender();
		$this->queue();
		Lab::answer( '/api/revalidate', array( '400-long' ) );

		$sender->send_batch( 5 );

		$this->assertSame( 'HTTP 400: ' . str_repeat( 'a', 200 ), $this->rows()[0]['detail'] );
	}

	/**
	 * Addresses in each range of F1 rule 4, and names that resolve to one of them.
	 *
	 * @return array<string, array{0: string, 1: array<string, string[]>}> URL and the names' addresses.
	 */
	public function refused_addresses(): array {
		return array(
			'127.0.0.2'       => array( 'https://127.0.0.2', array() ),
			'10.0.0.5'        => array( 'https://10.0.0.5', array() ),
			'172.16.0.1'      => array( 'https://172.16.0.1', array() ),
			'192.168.1.1'     => array( 'https://192.168.1.1', array() ),
			'100.64.0.1'      => array( 'https://100.64.0.1', array() ),
			'169.254.169.254' => array( 'https://169.254.169.254', array() ),
			'0.0.0.0'         => array( 'https://0.0.0.0', array() ),
			'224.0.0.1'       => array( 'https://224.0.0.1', array() ),
			'::1'             => array( 'https://[::1]', array() ),
			'fe80::1'         => array( 'https://[fe80::1]', array() ),
			'fc00::1'         => array( 'https://[fc00::1]', array() ),
			'fd00::1'         => array( 'https://[fd00::1]', array() ),
			'::'              => array( 'https://[::]', array() ),
			'ff02::1'         => array( 'https://[ff02::1]', array() ),
			'::ffff:10.0.0.5' => array( 'https://[::ffff:10.0.0.5]', array() ),
			'name 10.0.0.5'   => array(
				'https://front.example.com',
				array( 'front.example.com' => array( '10.0.0.5' ) ),
			),
			'name mixed'      => array(
				'https://front.example.com',
				array( 'front.example.com' => array( '93.184.216.34', '10.0.0.5' ) ),
			),
		);
	}

	/**
	 * Rule 4 before a call: the change fails as unsafe and no request is made.
	 *
	 * @dataProvider refused_addresses
	 * @param string                  $url   Saved frontend address.
	 * @param array<string, string[]> $names Name => addresses for the fake resolver.
	 */
	public function test_an_address_in_a_refused_range_is_unsafe_and_makes_no_request( string $url, array $names ) {
		$sender = $this->sender();
		$this->queue();
		update_option(
			Settings::OPTION,
			array_merge( Settings::get(), array( 'frontend_url' => $url ) )
		);
		$this->dns = $names;

		$sender->send_batch( 5 );

		$row = $this->rows()[0];
		$this->assertSame( 'failed', $row['state'] );
		$this->assertSame( 'unsafe', $row['kind'] );
		$this->assertStringContainsString( 'private or local', $row['detail'] );
		$this->assertCount( 0, Lab::requests() );
		$this->assertSame( 'unsafe', Settings::state()['last_call']['kind'] );
	}

	public function test_the_own_host_is_not_checked_by_rule_4_and_is_sent_to() {
		$sender = $this->sender();
		$this->queue();
		Lab::answer( '/api/revalidate', array( '200' ) );

		$sender->send_batch( 5 );

		$this->assertCount( 1, Lab::requests() );
		$this->assertSame( 'ok', $this->rows()[0]['kind'] );
	}

	public function test_the_own_host_on_another_port_is_unsafe_and_makes_no_request() {
		$sender = $this->sender();
		$this->queue();
		update_option(
			Settings::OPTION,
			array_merge( Settings::get(), array( 'frontend_url' => 'https://' . wp_parse_url( home_url(), PHP_URL_HOST ) . ':3000' ) )
		);

		$sender->send_batch( 5 );

		$row = $this->rows()[0];
		$this->assertSame( 'unsafe', $row['kind'] );
		$this->assertCount( 0, Lab::requests() );
	}

	public function test_a_first_retryable_answer_schedules_the_next_try_a_minute_on() {
		$sender = $this->sender();
		$this->queue();
		Lab::answer( '/api/revalidate', array( '500' ) );

		$sender->send_batch( 5 );

		$this->assertSame( $this->now + 60, $this->outbox()->earliest_next_try() );
	}

	public function test_kind_of() {
		$this->assertSame( 'retryable', Sender::kind_of( 0, 'timeout' ) );
		$this->assertSame( 'ok', Sender::kind_of( 299, '' ) );
		$this->assertSame( 'no_route', Sender::kind_of( 405, '' ) );
		$this->assertSame( 'redirected', Sender::kind_of( 308, '' ) );
		$this->assertSame( 'retryable', Sender::kind_of( 408, '' ) );
		$this->assertSame( 'other', Sender::kind_of( 400, '' ) );
		$this->assertSame( 'other', Sender::kind_of( 304, '' ) );
	}

	public function test_a_name_that_cannot_be_found_waits() {
		$sender = $this->sender();
		$this->queue();
		update_option(
			Settings::OPTION,
			array_merge( Settings::get(), array( 'frontend_url' => 'https://front.example.com' ) )
		);

		$sender->send_batch( 5 );

		$row = $this->rows()[0];
		$this->assertSame( 'waiting', $row['state'] );
		$this->assertStringContainsString( 'could not be found', $row['detail'] );
		$this->assertCount( 0, Lab::requests() );
	}

	public function test_nothing_is_sent_when_refresh_is_off_permalinks_plain_or_nothing_queued() {
		$sender = $this->sender( false );
		$this->queue();
		$this->assertSame( array(), $sender->send_batch( 5 )['ids'] );
		$this->assertSame( 'queued', $this->rows()[0]['state'] );

		$sender = $this->sender();
		update_option( 'permalink_structure', '' );
		$this->assertNull( $sender->send_batch( 5 )['kind'] );
		$this->assertSame( 'queued', $this->rows()[0]['state'] );

		update_option( 'permalink_structure', '/%postname%/' );
		$this->drop_tables();
		Lifecycle::ensure();
		$this->assertNull( $sender->send_batch( 5 )['kind'] );
		$this->assertCount( 0, Lab::requests() );
		$this->assertNull( Settings::state()['last_call'] );
	}

	public function test_an_all_change_sends_the_all_event() {
		$sender = $this->sender();
		$this->queue();
		$this->outbox()->add_manual( array(), array(), true );
		Lab::answer( '/api/revalidate', array( '200' ) );

		$sender->send_batch( 5 );

		$data = json_decode( Lab::requests()[0]['body'], true );
		$this->assertSame( 'all', $data['event'] );
		$this->assertSame( array( '/' ), $data['paths'] );
		$this->assertSame( array(), $data['tags'] );
	}

	public function test_thirty_changes_make_one_post() {
		$sender = $this->sender();
		for ( $i = 1; $i <= 30; $i++ ) {
			$this->queue( $i, array( "/p$i/" ), array( "post-$i" ) );
		}
		$this->queue( 31, array( '/' ), array( 'home' ) );
		$this->queue( 32, array( '/category/x/' ), array( 'term-x' ) );
		Lab::answer( '/api/revalidate', array( '200' ) );

		$sender->send_batch( 5 );

		$this->assertCount( 1, Lab::requests() );
		$data = json_decode( Lab::requests()[0]['body'], true );
		$this->assertCount( 32, $data['paths'] );
		$this->assertCount( 32, $data['tags'] );
	}

	public function test_send_change_sends_only_that_change() {
		$sender = $this->sender();
		$this->queue( 1, array( '/a/' ), array( 'a' ) );
		$this->queue( 2, array( '/b/' ), array( 'b' ) );
		$ids = array_column( $this->rows(), 'id' );
		Lab::answer( '/api/revalidate', array( '200' ) );

		$result = $sender->send_change( (int) $ids[1], 5 );

		$this->assertSame( array( (int) $ids[1] ), $result['ids'] );
		$this->assertSame( 'sent', $result['row']['state'] );
		$this->assertSame( 'queued', $this->rows()[0]['state'] );
		$this->assertSame( array( '/b/' ), json_decode( Lab::requests()[0]['body'], true )['paths'] );
	}
}
