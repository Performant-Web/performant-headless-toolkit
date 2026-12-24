<?php
/**
 * Covers Status: the milestone-1 lines of the status header (SPEC F6).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Events;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Redirects\Map;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Status;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the changes table.

/**
 * Covers the Status class. Any outgoing request fails the test.
 */
class StatusTest extends WP_UnitTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	public function set_up() {
		Lifecycle::ensure(); // DDL commits, so before the transaction starts.
		parent::set_up();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
		update_option( 'permalink_structure', '/%postname%/' );
		add_filter(
			'pre_http_request',
			function () {
				$this->fail( 'A request was made.' );
			}
		);
	}

	private function connection(): Connection {
		return new Connection( new Secret(), static fn() => array() );
	}

	private function status(): array {
		return ( new Status( $this->connection() ) )->header();
	}

	private function address(): string {
		return home_url( '/lab-frontend' );
	}

	private function connect( array $switches = array() ): void {
		$r = $this->connection()->save( array_merge( $this->form(), $switches ) );
		$this->assertNotWPError( $r );
	}

	private function form( array $extra = array() ): array {
		return array_merge(
			array(
				'frontend_url' => $this->address(),
				'secret'       => self::SECRET,
			),
			$extra
		);
	}

	private function call( string $kind, string $error = '', ?string $table_error = null ): array {
		return array(
			'last_call'   => '' === $kind ? null : array(
				'kind'  => $kind,
				'error' => $error,
			),
			'table_error' => $table_error,
		);
	}

	private function keep_secret(): array {
		return array(
			'secret'     => '',
			'refresh_on' => true,
		);
	}

	private function host(): string {
		$parts = wp_parse_url( home_url() );
		return $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	public function test_line_7_not_connected() {
		$h = $this->status();
		$this->assertSame( 'grey', $h['colour'] );
		$this->assertSame( "Not connected yet. Enter your frontend's address and a shared secret. Nothing is sent until you switch a feature on.", $h['text'] );
	}

	public function test_line_6_nothing_switched_on() {
		$this->connect();
		$h = $this->status();
		$this->assertSame( 'grey', $h['colour'] );
		$this->assertSame( 'Connected to ' . $this->host() . '. Nothing is switched on yet.', $h['text'] );
	}

	public function test_line_5_green_with_and_without_a_sent_change() {
		$this->connect( array( 'refresh_on' => true ) );
		$h = $this->status();
		$this->assertSame( 'green', $h['colour'] );
		$this->assertSame( 'Connected to ' . $this->host() . '. No changes sent yet.', $h['text'] );

		$time = 1700000000;
		Settings::update_state( array( 'last_sent' => $time ) );
		$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
		$this->assertSame( 'Connected to ' . $this->host() . '. Last change sent ' . $when . '.', $this->status()['text'] );
		$this->assertStringNotContainsString( 'lab-frontend', $this->status()['text'] );
	}

	public function test_line_4_route_redirect_and_unsafe() {
		$this->connect( array( 'refresh_on' => true ) );

		Settings::update_state( array( 'last_call' => array( 'kind' => 'no_route' ) ) );
		$h = $this->status();
		$this->assertSame( 'red', $h['colour'] );
		$this->assertSame( 'No revalidate route at ' . $this->address() . '/api/revalidate.', $h['text'] );
		$this->assertSame( 'Add the route handler from the Connection tab, or correct the route.', $h['fix'] );

		Settings::update_state( $this->call( 'redirected', 'https://www.example.com/api/revalidate' ) );
		$h = $this->status();
		$this->assertSame( 'The frontend answered with a redirect to https://www.example.com/api/revalidate.', $h['text'] );
		$this->assertSame( 'Save that address on the Connection tab.', $h['fix'] );

		Settings::update_state( $this->call( 'unsafe', 'x is a private or local address.' ) );
		$h = $this->status();
		$this->assertSame( 'red', $h['colour'] );
		$this->assertSame( 'x is a private or local address.', $h['text'] );
		$this->assertSame( '', $h['fix'] );

		Settings::update_state( array( 'last_call' => array( 'kind' => 'ok' ) ) );
		$this->assertSame( 'green', $this->status()['colour'] );
	}

	public function test_line_3_refused_and_a_save_clears_it() {
		$this->connect( array( 'refresh_on' => true ) );
		Settings::update_state( array( 'last_call' => array( 'kind' => 'refused' ) ) );
		$h = $this->status();
		$this->assertSame( 'red', $h['colour'] );
		$this->assertSame( 'The frontend refused the signature.', $h['text'] );
		$this->assertSame( "Check that PERFORMANT_HEADLESS_SECRET on the frontend matches the secret saved here, and that both servers' clocks are right.", $h['fix'] );

		$this->connection()->save( $this->form( $this->keep_secret() ) );
		$this->assertSame( 'green', $this->status()['colour'] );
	}

	public function test_line_2_plain_permalinks_beat_refused() {
		$this->connect( array( 'refresh_on' => true ) );
		Settings::update_state( array( 'last_call' => array( 'kind' => 'refused' ) ) );
		update_option( 'permalink_structure', '' );
		$h = $this->status();
		$this->assertSame( 'red', $h['colour'] );
		$this->assertSame( "Permalinks are set to Plain, so page addresses can't be worked out. Previews, refreshes and redirects are paused.", $h['text'] );
		$this->assertSame( 'Choose another structure in Settings → Permalinks.', $h['fix'] );
	}

	public function test_line_1_table_error_beats_plain_permalinks() {
		$this->connect( array( 'refresh_on' => true ) );
		update_option( 'permalink_structure', '' );
		Settings::update_state( array( 'table_error' => 'Disk full' ) );
		$h = $this->status();
		$this->assertSame( 'red', $h['colour'] );
		$this->assertSame( "The plugin's tables could not be created: Disk full", $h['text'] );
	}

	/**
	 * A cleaned network hides the tables line even when the table error is still stored (SPEC §14).
	 *
	 * @group multisite
	 */
	public function test_a_cleaned_network_does_not_show_the_tables_red_line() {
		$this->skip_without_multisite();
		Settings::update_state( array( 'table_error' => 'Disk full' ) );
		update_site_option( Lifecycle::CLEANED_OPTION, 1 );
		$this->assertStringNotContainsString( 'could not be created', $this->status()['text'] );
	}

	/**
	 * The positive control for the test above: the same stored error on a network that is not cleaned is red.
	 *
	 * @group multisite
	 */
	public function test_the_tables_red_line_shows_on_a_network_that_is_not_cleaned() {
		$this->skip_without_multisite();
		Settings::update_state( array( 'table_error' => 'Disk full' ) );
		$h = $this->status();
		$this->assertSame( 'red', $h['colour'] );
		$this->assertSame( "The plugin's tables could not be created: Disk full", $h['text'] );
	}

	private function skip_without_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs in the multisite suite.' );
		}
	}

	public function test_disconnect_returns_to_line_7() {
		global $wpdb;
		$table = $wpdb->prefix . 'perfheadless_changes';
		// A real table, not the suite's temporary one: Disconnect makes sure the tables exist first.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		delete_option( Lifecycle::VERSION_OPTION );
		Lifecycle::ensure();

		$this->connect( array( 'refresh_on' => true ) );
		Settings::update_state( array( 'last_call' => array( 'kind' => 'refused' ) ) );
		$this->connection()->disconnect();

		$this->assertSame( 'Not connected yet.', substr( $this->status()['text'], 0, 18 ) );
		$this->assertSame( 'grey', $this->status()['colour'] );
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		delete_option( Lifecycle::VERSION_OPTION );
	}

	public function test_guides_are_empty_and_each_line_uses_one() {
		foreach ( Status::GUIDES as $key => $guide ) {
			$this->assertSame( '', $guide, $key );
		}
		$this->assertSame( array( 'tables', 'permalinks', 'signature', 'route', 'redirect', 'address', 'redirect_cap', 'failed', 'waiting' ), array_keys( Status::GUIDES ) );

		$this->connect( array( 'refresh_on' => true ) );
		foreach ( array( 'refused', 'no_route', 'redirected', 'unsafe' ) as $kind ) {
			Settings::update_state( array( 'last_call' => array( 'kind' => $kind ) ) );
			$this->assertContains( $this->status()['guide'], Status::GUIDES );
		}
		Settings::update_state( $this->call( '', '', 'x' ) );
		$this->assertContains( $this->status()['guide'], Status::GUIDES );
	}

	private function fill_redirects( int $rows, int $cap ): void {
		global $wpdb;
		Lifecycle::ensure();
		$table = Lifecycle::table( 'perfheadless_redirects' );
		$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$store = new \Performant\HeadlessToolkit\Redirects\Store();
		add_filter( 'perfheadless_max_redirects', fn() => $cap );
		for ( $i = 1; $i <= $rows; $i++ ) {
			$store->add( '/old-' . $i, '/new-' . $i, false );
		}
	}

	/**
	 * One INSERT of $rows redirects, for a table far over the cap. Store::add() would be too slow for this many.
	 *
	 * @param int $rows How many redirects to store.
	 */
	private function bulk_redirects( int $rows ): void {
		global $wpdb;
		Lifecycle::ensure();
		$table = Lifecycle::table( 'perfheadless_redirects' );
		$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$values = array();
		for ( $i = 1; $i <= $rows; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %s, %s, %s, 0, %s, 0, %s)', md5( "/old-$i" ), "/old-$i", "/new-$i", md5( "/new-$i" ), 'manual', '2026-01-01 00:00:00' );
		}
		$wpdb->query( "INSERT INTO {$table} (source_hash, source, destination, destination_hash, permanent, origin, object_id, created) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function tear_down() {
		remove_all_filters( 'perfheadless_max_redirects' );
		delete_site_option( Lifecycle::CLEANED_OPTION );
		parent::tear_down();
	}

	public function test_cap_line_is_amber_at_the_cap_and_clears_under_it() {
		$this->connect( array( 'refresh_on' => true ) );
		$this->fill_redirects( 3, 3 );
		$h = $this->status();
		$this->assertSame( 'amber', $h['colour'] );
		$this->assertSame( '3 redirects is the limit. New ones are not being added.', $h['text'] );
		$this->assertSame( 'Delete some on the Redirects tab, or raise the limit with the perfheadless_max_redirects filter.', $h['fix'] );

		$this->fill_redirects( 2, 3 );
		$this->assertSame( 'green', $this->status()['colour'] );
	}

	public function test_cap_line_beats_not_connected_but_not_a_failed_call() {
		$this->fill_redirects( 3, 3 );
		$this->assertSame( 'amber', $this->status()['colour'] );

		$this->connect( array( 'refresh_on' => true ) );
		Settings::update_state( array( 'last_call' => array( 'kind' => 'refused' ) ) );
		$this->assertSame( 'red', $this->status()['colour'] );
	}

	public function test_a_red_line_makes_no_redirects_query() {
		$this->bulk_redirects( 6000 );
		$this->connect( array( 'refresh_on' => true ) );
		Settings::update_state( array( 'last_call' => array( 'kind' => 'refused' ) ) );
		$this->assertSame( 'red', $this->status()['colour'] );
		$sql = $this->status_sql();
		$this->assertStringNotContainsString( 'perfheadless_redirects', implode( "\n", $sql ) );
	}

	public function test_the_cap_line_reads_the_redirects_table_when_no_red_line_matches() {
		// Positive control: with no red line and the cap reached, the same collector sees the COUNT.
		$this->fill_redirects( 3, 3 );
		$this->assertSame( 'amber', $this->status()['colour'] );
		$sql = $this->status_sql();
		$this->assertStringContainsString( 'perfheadless_redirects', implode( "\n", $sql ) );
	}

	/**
	 * The SQL one status() call runs.
	 *
	 * @return string[]
	 */
	private function status_sql(): array {
		return $this->sql_during(
			function () {
				$this->status();
			}
		);
	}

	/**
	 * The SQL run while $run executes. Uses the 'query' filter, because
	 * $wpdb->queries is filled only when SAVEQUERIES is defined, and it is not here.
	 *
	 * @param callable $run The code to run.
	 * @return string[]
	 */
	private function sql_during( callable $run ): array {
		$seen    = array();
		$collect = function ( $query ) use ( &$seen ) {
			$seen[] = (string) $query;
			return $query;
		};
		add_filter( 'query', $collect );
		try {
			$run();
		} finally {
			remove_filter( 'query', $collect );
		}
		return $seen;
	}

	private function seed( string $state, int $n = 1, array $extra = array() ): void {
		global $wpdb;
		Lifecycle::ensure();
		for ( $i = 0; $i < $n; $i++ ) {
			$wpdb->insert(
				Lifecycle::table( 'perfheadless_changes' ),
				array_merge(
					array(
						'created'     => gmdate( 'Y-m-d H:i:s' ),
						'reason'      => 'save',
						'object_type' => 'post',
						'object_id'   => 2000 + $i,
						'paths'       => '[]',
						'tags'        => '[]',
						'state'       => $state,
					),
					$extra
				)
			);
		}
	}

	public function test_amber_failed_line_with_link_and_retry_all() {
		$this->connect( array( 'refresh_on' => true ) );
		$this->seed( 'failed', 3 );
		$h = $this->status();
		$this->assertSame( 'amber', $h['colour'] );
		$this->assertSame( '3 changes could not be sent to the frontend.', $h['text'] );
		$this->assertSame( \Performant\HeadlessToolkit\Admin\Screen::activity_url( 'failed' ), $h['link'] );
		$this->assertTrue( $h['retry_all'] );

		$off = array(
			'refresh_on' => false,
			'preview_on' => true,
		);
		$this->connection()->save( $this->form( $off ) );
		$this->assertFalse( $this->status()['retry_all'] );
	}

	public function test_amber_failed_line_singular() {
		$this->connect( array( 'refresh_on' => true ) );
		$this->seed( 'failed' );
		$this->assertSame( '1 change could not be sent to the frontend.', $this->status()['text'] );
	}

	public function test_amber_waiting_line_and_failed_wins() {
		$this->connect( array( 'refresh_on' => true ) );
		$next  = time() + 3600 * 30;
		$older = array(
			'detail'   => 'HTTP 502',
			'next_try' => gmdate( 'Y-m-d H:i:s', $next + 60 ),
		);
		$newer = array(
			'detail'   => 'HTTP 503',
			'next_try' => gmdate( 'Y-m-d H:i:s', $next ),
		);
		$this->seed( 'waiting', 1, $older );
		$this->seed( 'waiting', 1, $newer );
		$h    = $this->status();
		$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next );
		$this->assertSame( 'amber', $h['colour'] );
		$this->assertSame( "The frontend isn't answering (HTTP 503). 2 changes are waiting; next try at {$when}.", $h['text'] );
		$this->assertSame( '', $h['link'] );
		$this->assertFalse( $h['retry_all'] );

		$this->seed( 'failed' );
		$this->assertStringContainsString( 'could not be sent', $this->status()['text'] );
	}

	public function test_red_line_beats_failed_and_green_is_unchanged_without_rows() {
		$this->connect( array( 'refresh_on' => true ) );
		$this->assertSame( 'green', $this->status()['colour'] );
		$this->seed( 'failed' );
		Settings::update_state( $this->call( 'refused' ) );
		$this->assertSame( 'red', $this->status()['colour'] );
	}

	public function test_disconnect_with_a_failed_row_shows_grey() {
		$this->connect( array( 'refresh_on' => true ) );
		$this->seed( 'failed' );
		$this->connection()->disconnect();
		$this->assertSame( 'grey', $this->status()['colour'] );
	}

	public function test_not_connected_or_red_makes_no_query_on_the_changes_table() {
		// Positive control: a connected, non-red header does read the changes table, so the collector is working.
		$this->connect( array( 'refresh_on' => true ) );
		$sql = $this->status_sql();
		$this->assertStringContainsString( 'perfheadless_changes', implode( "\n", $sql ) );

		Settings::update_state( $this->call( 'refused' ) );
		$sql = $this->status_sql();
		$this->assertStringNotContainsString( 'perfheadless_changes', implode( "\n", $sql ) );

		$this->connection()->disconnect();
		$sql = $this->status_sql();
		$this->assertStringNotContainsString( 'perfheadless_changes', implode( "\n", $sql ) );
	}

	private function seed_diagnostics(): void {
		global $wpdb;
		$this->connect( array( 'refresh_on' => true ) );
		Settings::update( array( 'frontend_url' => 'https://front-9f3.example.org' ) );
		foreach ( array( 'failed', 'failed' ) as $i => $state ) {
			$wpdb->insert(
				$wpdb->prefix . 'perfheadless_changes',
				array(
					'created'     => gmdate( 'Y-m-d H:i:s' ),
					'state'       => $state,
					'reason'      => 'save',
					'object_type' => 'post',
					'object_id'   => 3000 + $i,
					'paths'       => '["/hello/"]',
					'tags'        => '["post-123"]',
				)
			);
		}
		update_option( Map::MAP_OPTION, '{"version":"x","count":3,"redirects":{}}', false );
		for ( $i = 0; $i < 25; $i++ ) {
			Events::record(
				'http',
				array(
					'code'  => 'c' . $i,
					'path'  => '/hello/',
					'tag'   => 'post-123',
					'token' => 'tok-SECRET-xyz',
				),
				'failure',
				'Failed /hello/ post-123 tok-SECRET-xyz'
			);
		}
	}

	public function test_diagnostics_holds_the_facts_and_none_of_the_private_things() {
		$this->seed_diagnostics();
		$status = new Status( $this->connection() );
		$text   = $status->diagnostics();
		$parts  = wp_parse_url( home_url() );

		$this->assertStringStartsWith( '### Performant Headless Toolkit diagnostics', $text );
		$this->assertStringContainsString( 'Connected: yes', $text );
		$this->assertStringContainsString( 'refresh on', $text );
		$this->assertStringContainsString( 'failed 2', $text );
		$this->assertStringContainsString( 'Redirects: 3', $text );
		$this->assertStringContainsString( 'Site: ' . $parts['scheme'] . '://' . $parts['host'] . "\n", $text );
		$this->assertSame( 20, preg_match_all( '/^  \d{4}-\d\d-\d\d [\d:]+ UTC http failure c\d+$/m', $text, $m ) );
		$this->assertStringContainsString( 'failure c24', $text );
		$this->assertLessThan( strpos( $text, 'c23' ), strpos( $text, 'c24' ) );
		foreach ( array( self::SECRET, 'front-9f3', '/hello/', 'post-123', 'tok-SECRET-xyz' ) as $private ) {
			$this->assertStringNotContainsString( $private, $text );
		}

		$info   = $status->site_health( array() );
		$fields = wp_json_encode( $info );
		$this->assertArrayHasKey( 'performant-headless-toolkit', $info );
		$this->assertSame( 'refresh on', explode( ', ', $info['performant-headless-toolkit']['fields']['switches']['value'] )[1] );
		$this->assertStringContainsString( 'failed 2', $info['performant-headless-toolkit']['fields']['changes']['value'] );
		$this->assertArrayHasKey( 'lastcall', $info['performant-headless-toolkit']['fields'] );
		foreach ( array( self::SECRET, 'front-9f3', '/hello/', 'post-123', 'tok-SECRET-xyz' ) as $private ) {
			$this->assertStringNotContainsString( $private, (string) $fields );
		}
	}

	public function test_a_redirected_call_does_not_put_the_address_in_problems() {
		$this->seed_diagnostics();
		Settings::update_state(
			array(
				'last_call' => array(
					'kind'  => 'redirected',
					'error' => 'https://elsewhere.example.net/x',
					'code'  => 301,
					'time'  => 1700000000,
				),
			)
		);
		$text = ( new Status( $this->connection() ) )->diagnostics();

		$this->assertStringContainsString( 'Problems: The frontend answered with a redirect to [address]', $text );
		$this->assertStringNotContainsString( 'elsewhere', $text );
		$this->assertStringContainsString( 'Last call: redirected 301 2023-11-14 22:13:20 UTC', $text );
	}

	public function test_missing_tables_still_give_a_block_with_the_red_line() {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $name ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		delete_option( Lifecycle::VERSION_OPTION );
		Settings::update_state( array( 'table_error' => 'Cannot create' ) );
		$break  = static fn( $query ) => str_contains( $query, 'CREATE TABLE' ) ? str_replace( 'CREATE TABLE', 'CREATE TABL', $query ) : $query;
		add_filter( 'query', $break );
		$status = new Status( $this->connection() );
		$text   = $status->diagnostics();
		$info   = $status->site_health( array() );
		remove_filter( 'query', $break );

		$this->assertStringContainsString( "Problems: The plugin's tables could not be created: Cannot create", $text );
		$this->assertStringContainsString( 'Redirects: 0', $text );
		$this->assertStringContainsString( 'queued 0', $text );
		$this->assertArrayHasKey( 'problems', $info['performant-headless-toolkit']['fields'] );
		Lifecycle::ensure();
	}
}
