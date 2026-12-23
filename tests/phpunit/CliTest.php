<?php
/**
 * Covers Cli: the run_* methods behind the five WP-CLI commands and their exit codes (SPEC F6).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Cli;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Secret;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the changes table.
// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing -- short test arrays.

/**
 * Calls run_* directly against the lab; WP-CLI is not loaded in PHPUnit.
 */
class CliTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	/**
	 * Filter that breaks table creation, when set.
	 *
	 * @var callable|null
	 */
	private $break = null;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::ensure();
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
		update_option( 'permalink_structure', '/%postname%/' );
	}

	public function tear_down() {
		if ( $this->break ) {
			remove_filter( 'query', $this->break );
		}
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

	private function connect( bool $refresh = true ): void {
		( new \Performant\HeadlessToolkit\Connection( new Secret() ) )->save(
			array(
				'frontend_url' => Lab::url(),
				'secret'       => self::SECRET,
				'refresh_on'   => $refresh,
			)
		);
	}

	private function seed( string $state, int $n = 1 ): void {
		global $wpdb;
		for ( $i = 0; $i < $n; $i++ ) {
			$wpdb->insert(
				$wpdb->prefix . 'perfheadless_changes',
				array(
					'created'     => '2026-01-01 00:00:00',
					'reason'      => 'manual',
					'object_type' => 'none',
					'object_id'   => 0,
					'paths'       => '["/a/"]',
					'tags'        => '["t1","t2"]',
					'state'       => $state,
					'code'        => 'failed' === $state ? 500 : null,
				)
			);
		}
	}

	private function states(): array {
		global $wpdb;
		return $wpdb->get_col( 'SELECT state FROM ' . $wpdb->prefix . 'perfheadless_changes ORDER BY id' );
	}

	private function cli(): Cli {
		return new Cli();
	}

	public function test_status_when_not_connected() {
		$r = $this->cli()->run_status( array(), array() );

		$this->assertSame( 0, $r['code'] );
		$this->assertContains( 'Connection: not connected', $r['lines'] );
		$this->assertStringContainsString( 'Not connected yet', end( $r['lines'] ) );
	}

	public function test_status_counts_host_and_never_the_secret() {
		$this->connect();
		$this->seed( 'failed', 2 );
		$this->seed( 'sent' );

		$r    = $this->cli()->run_status( array(), array() );
		$text = implode( "\n", $r['lines'] );

		$this->assertSame( 0, $r['code'] );
		$this->assertStringContainsString( 'failed 2', $text );
		$this->assertStringContainsString( 'sent 1', $text );
		$this->assertStringContainsString( 'Connection: ' . wp_parse_url( Lab::url(), PHP_URL_HOST ), $text );
		$this->assertStringNotContainsString( self::SECRET, $text );
	}

	public function test_test_runs_both_calls_once() {
		$this->connect();
		Lab::answer( '/api/revalidate', array( '200' ) );
		Lab::answer( '/api/draft', array( '401' ) );

		$r = $this->cli()->run_test( array(), array() );

		$this->assertSame( 0, $r['code'] );
		$this->assertCount( 2, $r['lines'] );
		$this->assertSame( 'The frontend accepted a signed test call.', $r['lines'][0] );
		$this->assertSame( 'The preview route is there and asks for a token.', $r['lines'][1] );
		$this->assertCount( 2, Lab::requests() );
	}

	public function test_test_exits_1_when_the_post_is_refused() {
		$this->connect();
		Lab::answer( '/api/revalidate', array( '401' ) );
		Lab::answer( '/api/draft', array( '401' ) );

		$this->assertSame( 1, $this->cli()->run_test( array(), array() )['code'] );
	}

	public function test_test_when_not_connected_makes_no_request() {
		$r = $this->cli()->run_test( array(), array() );

		$this->assertSame( 1, $r['code'] );
		$this->assertCount( 0, Lab::requests() );
	}

	public function test_refresh_a_missing_route_fails_with_no_route() {
		global $wpdb;
		$this->connect();
		Lab::answer( '/api/revalidate', array( '404' ) );

		$r = $this->cli()->run_refresh( array( '/hello/' ), array() );

		$this->assertSame( 1, $r['code'] );
		$this->assertSame( 'no_route', $wpdb->get_var( 'SELECT kind FROM ' . $wpdb->prefix . 'perfheadless_changes' ) );
		$this->assertSame( array( 'failed' ), $this->states() );
	}

	public function test_refresh_sends_the_paths() {
		$this->connect();
		Lab::answer( '/api/revalidate', array( '200' ) );

		$r = $this->cli()->run_refresh( array( '/hello/' ), array( 'tag' => 'a' ) );

		$this->assertSame( 0, $r['code'] );
		$this->assertStringStartsWith( 'Change ', $r['lines'][0] );
		$this->assertCount( 1, Lab::requests() );
		$body = json_decode( Lab::requests()[0]['body'], true );
		$this->assertSame( array( '/hello/' ), $body['paths'] );
		$this->assertSame( array( 'a' ), $body['tags'] );
	}

	public function test_refresh_all_sends_the_all_event() {
		$this->connect();
		Lab::answer( '/api/revalidate', array( '200' ) );

		$this->assertSame( 0, $this->cli()->run_refresh( array(), array( 'all' => true ) )['code'] );
		$this->assertSame( 'all', json_decode( Lab::requests()[0]['body'], true )['event'] );
	}

	public function test_refresh_refuses_bad_input_with_exit_2_and_stores_nothing() {
		$this->connect();
		$cases = array(
			array( array( 'hello' ), array() ),
			array( array_map( static fn( $i ) => '/p' . $i . '/', range( 1, 26 ) ), array() ),
			array( array(), array() ),
		);
		foreach ( $cases as $case ) {
			$this->assertSame( 2, $this->cli()->run_refresh( $case[0], $case[1] )['code'] );
		}
		$this->assertSame( array(), $this->states() );
		$this->assertCount( 0, Lab::requests() );
	}

	public function test_refresh_when_off_or_not_connected_exits_1_and_stores_nothing() {
		$this->assertSame( 1, $this->cli()->run_refresh( array( '/a/' ), array() )['code'] );
		$this->connect( false );
		$this->assertSame( 1, $this->cli()->run_refresh( array( '/a/' ), array() )['code'] );
		$this->assertSame( array(), $this->states() );
		$this->assertCount( 0, Lab::requests() );
	}

	public function test_list_csv_and_json_hold_the_filtered_rows_newest_first() {
		$this->seed( 'failed', 3 );
		$this->seed( 'sent', 2 );

		$csv  = $this->cli()->run_list( array(), array( 'state' => 'failed', 'format' => 'csv' ) );
		$rows = array_map( static fn( $line ) => str_getcsv( $line, ',', '"', '\\' ), $csv['lines'] );

		$this->assertSame( 0, $csv['code'] );
		$this->assertSame( array( 'id', 'created', 'reason', 'object', 'paths', 'tags', 'state', 'code', 'attempts', 'sent' ), $rows[0] );
		$this->assertCount( 4, $rows );
		$ids = array_column( array_slice( $rows, 1 ), 0 );
		$this->assertGreaterThan( (int) $ids[1], (int) $ids[0] );
		$this->assertGreaterThan( (int) $ids[2], (int) $ids[1] );
		$this->assertSame( 't1 t2', $rows[1][5] );

		$json = $this->cli()->run_list( array(), array( 'state' => 'failed', 'format' => 'json' ) );
		$this->assertSame( $ids, array_column( json_decode( $json['lines'][0], true ), 'id' ) );
	}

	public function test_list_refuses_unknown_state_and_format() {
		$this->assertSame( 2, $this->cli()->run_list( array(), array( 'state' => 'nope' ) )['code'] );
		$this->assertSame( 2, $this->cli()->run_list( array(), array( 'format' => 'xml' ) )['code'] );
	}

	public function test_list_with_no_rows() {
		$this->assertSame( array( 'No changes.' ), $this->cli()->run_list( array(), array() )['lines'] );
		$this->assertSame( array( '[]' ), $this->cli()->run_list( array(), array( 'format' => 'json' ) )['lines'] );
	}

	public function test_retry_sends_failed_and_waiting_in_one_post() {
		$this->connect();
		$this->seed( 'failed', 2 );
		$this->seed( 'waiting' );
		Lab::answer( '/api/revalidate', array( '200' ) );

		$r = $this->cli()->run_retry( array(), array() );

		$this->assertSame( 0, $r['code'] );
		$this->assertSame( array( 'sent', 'sent', 'sent' ), $this->states() );
		$this->assertCount( 1, Lab::requests() );
	}

	public function test_retry_with_nothing_to_send_exits_0() {
		$this->connect();

		$r = $this->cli()->run_retry( array(), array() );

		$this->assertSame( 0, $r['code'] );
		$this->assertSame( array( 'Nothing to retry.' ), $r['lines'] );
	}

	public function test_retry_when_the_frontend_fails_leaves_them_waiting_and_schedules_the_job() {
		$this->connect();
		$this->seed( 'failed', 2 );
		$this->seed( 'waiting' );
		Lab::answer( '/api/revalidate', array( '500' ) );

		$r = $this->cli()->run_retry( array(), array() );

		$this->assertSame( 1, $r['code'] );
		$this->assertSame( array( 'waiting', 'waiting', 'waiting' ), $this->states() );
		$this->assertTrue( ( new Outbox() )->has_unsent() );
	}

	public function test_missing_tables_exit_1_for_list_refresh_and_retry_but_status_exits_0() {
		$this->connect();
		$this->drop_tables();
		$this->break = static function ( $query ) {
			return str_contains( $query, 'CREATE TABLE' ) && str_contains( $query, 'perfheadless_log' )
				? str_replace( 'perfheadless_log (', 'perfheadless log (', $query )
				: $query;
		};
		add_filter( 'query', $this->break );

		foreach ( array(
			$this->cli()->run_list( array(), array() ),
			$this->cli()->run_refresh( array( '/hello/' ), array() ),
			$this->cli()->run_retry( array(), array() ),
		) as $r ) {
			$this->assertSame( 1, $r['code'] );
			$this->assertStringContainsString( 'could not be created', $r['lines'][0] );
		}
		$this->assertSame( 0, $this->cli()->run_status( array(), array() )['code'] );
		$this->assertCount( 0, Lab::requests() );
	}
}
