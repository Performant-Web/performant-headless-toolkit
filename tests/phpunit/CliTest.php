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
use Performant\HeadlessToolkit\Redirects\Store;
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
		delete_post_meta_by_key( '_wp_old_slug' ); // This class's tables are not rolled back, so neither are old-slug posts of other tests.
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

	private function redirect_map(): string {
		return (string) get_option( \Performant\HeadlessToolkit\Redirects\Map::MAP_OPTION );
	}

	private function seed_redirects( int $n ): void {
		global $wpdb;
		$values = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %s, %s, %s, 1, %s, 0, %s)', md5( '/s' . $i ), '/s' . $i, '/d' . $i . '/', md5( '/d' . $i ), 'manual', '2026-12-0' . $i . ' 10:00:00' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our own table; values prepared above.
		$wpdb->query( 'INSERT INTO ' . $wpdb->prefix . 'perfheadless_redirects (source_hash, source, destination, destination_hash, permanent, origin, object_id, created) VALUES ' . implode( ',', $values ) );
	}

	public function test_redirects_add_stores_and_refuses_a_second() {
		$r = $this->cli()->run_redirects( array( 'add', '/old-page', '/new-page/' ), array( 'temporary' => true ) );
		$this->assertSame( 0, $r['code'] );
		$this->assertStringContainsString( '"/old-page":{"destination":"/new-page/","permanent":false}', $this->redirect_map() );

		// The same source with its trailing slash is the same redirect: refused, and the first one is left as it was.
		$again = $this->cli()->run_redirects( array( 'add', '/old-page/', '/other/' ), array() );
		$this->assertSame( 2, $again['code'] );
		$this->assertStringContainsString( 'A redirect from this address already exists', $again['lines'][0] );
		$this->assertSame( 1, ( new Store() )->count() );
		$this->assertStringContainsString( '"/old-page":{"destination":"/new-page/","permanent":false}', $this->redirect_map() );
	}

	public function test_redirects_add_refuses_bad_values_and_stores_nothing() {
		foreach ( array( array( 'old', '/x/' ), array( '/', '/x/' ), array( '/a?b=1', '/x/' ), array( '/a', '//evil.example' ) ) as $pair ) {
			$this->assertSame( 2, $this->cli()->run_redirects( array( 'add', $pair[0], $pair[1] ), array() )['code'] );
		}
		$this->assertSame( 0, ( new Store() )->count() );
	}

	public function test_redirects_add_at_the_cap_exits_2() {
		$this->seed_redirects( 3 );
		$cap = static fn() => 3;
		add_filter( 'perfheadless_max_redirects', $cap );
		$r   = $this->cli()->run_redirects( array( 'add', '/more', '/x/' ), array() );
		remove_filter( 'perfheadless_max_redirects', $cap );
		$this->assertSame( 2, $r['code'] );
		$this->assertStringContainsString( 'is the limit', $r['lines'][0] );
		$this->assertSame( 3, ( new Store() )->count() );
	}

	public function test_redirects_list_csv_json_and_bad_format() {
		$this->seed_redirects( 3 );
		$csv  = $this->cli()->run_redirects( array( 'list' ), array( 'format' => 'csv' ) );
		$rows = array_map( static fn( $line ) => str_getcsv( $line, ',', '"', '\\' ), $csv['lines'] );
		$this->assertSame( array( 'id', 'source', 'destination', 'permanent', 'origin', 'created' ), $rows[0] );
		$this->assertCount( 4, $rows );
		$this->assertGreaterThan( (int) $rows[2][0], (int) $rows[1][0] );

		$json = json_decode( $this->cli()->run_redirects( array( 'list' ), array( 'format' => 'json' ) )['lines'][0], true );
		$this->assertCount( 3, $json );
		$this->assertSame( $rows[1][0], $json[0]['id'] );
		$this->assertSame( '1', $json[0]['permanent'] );

		$this->assertSame( 2, $this->cli()->run_redirects( array( 'list' ), array( 'format' => 'xml' ) )['code'] );
		$this->assertSame( 2, $this->cli()->run_redirects( array( 'nope' ), array() )['code'] );
	}

	public function test_redirects_list_with_no_rows() {
		$this->assertStringStartsWith( 'No redirects yet', $this->cli()->run_redirects( array( 'list' ), array() )['lines'][0] );
		$this->assertSame( array( '[]' ), $this->cli()->run_redirects( array( 'list' ), array( 'format' => 'json' ) )['lines'] );
	}

	public function test_redirects_delete_by_source_with_or_without_slash() {
		$this->cli()->run_redirects( array( 'add', '/old-page', '/new-page/' ), array() );
		$this->cli()->run_redirects( array( 'add', '/keep', '/kept/' ), array() );
		$r = $this->cli()->run_redirects( array( 'delete', '/old-page/' ), array() );
		$this->assertSame( 0, $r['code'] );
		$this->assertSame( 1, ( new Store() )->count() );
		$this->assertStringNotContainsString( '/old-page', $this->redirect_map() );
		$this->assertStringContainsString( '"/keep":', $this->redirect_map() );
		$this->assertSame( 2, $this->cli()->run_redirects( array( 'delete', '/nope' ), array() )['code'] );
		$this->assertSame( 1, ( new Store() )->count() );
	}

	public function test_redirects_commands_exit_1_when_the_table_is_missing() {
		$this->drop_tables();
		$this->break = static function ( $query ) {
			return str_contains( $query, 'CREATE TABLE' ) && str_contains( $query, 'perfheadless_log' )
				? str_replace( 'perfheadless_log (', 'perfheadless log (', $query )
				: $query;
		};
		add_filter( 'query', $this->break );
		foreach ( array( array( 'list' ), array( 'add', '/a', '/b/' ), array( 'delete', '/a' ), array( 'import', __DIR__ . '/fixtures/redirects-import.csv' ), array( 'import-old-slugs' ) ) as $args ) {
			$r = $this->cli()->run_redirects( $args, array() );
			$this->assertSame( 1, $r['code'] );
			$this->assertStringContainsString( 'could not be created', $r['lines'][0] );
		}
	}

	private function csv_file( string $body ): string {
		$file = wp_tempnam( 'redirects' );
		file_put_contents( $file, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $file;
	}

	private function rebuild_count(): \ArrayObject {
		$count = new \ArrayObject( array( 0 ) );
		add_action(
			'update_option_perfheadless_redirect_map',
			static function () use ( $count ) {
				$count[0]++;
			}
		);
		return $count;
	}

	public function test_import_the_spec_case_adds_two_and_rebuilds_once() {
		$count = $this->rebuild_count();
		$r     = $this->cli()->run_redirects( array( 'import', __DIR__ . '/fixtures/redirects-import.csv' ), array() );
		$this->assertSame( 0, $r['code'] );
		$this->assertStringContainsString( 'Line 3: old: Enter a path like /old-page', implode( "\n", $r['lines'] ) );
		$this->assertStringContainsString( 'Added 2 redirects. Skipped 1.', implode( "\n", $r['lines'] ) );
		$this->assertSame( 2, ( new \Performant\HeadlessToolkit\Redirects\Store() )->count() );
		$this->assertSame( 1, $count[0] );
	}

	public function test_import_permanent_column() {
		$file = $this->csv_file( "source,destination,permanent\n/a,/x/,\n/b,/x/,0\n/c,/x/,yes\n" );
		$r    = $this->cli()->run_redirects( array( 'import', $file ), array() );
		$this->assertStringContainsString( 'Line 4: /c: permanent must be 1 or 0', implode( "\n", $r['lines'] ) );
		global $wpdb;
		$this->assertSame( '1', (string) $wpdb->get_var( "SELECT permanent FROM {$wpdb->prefix}perfheadless_redirects WHERE source = '/a'" ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( '0', (string) $wpdb->get_var( "SELECT permanent FROM {$wpdb->prefix}perfheadless_redirects WHERE source = '/b'" ) ); // phpcs:ignore WordPress.DB
	}

	public function test_import_skips_existing_and_repeated_sources() {
		$this->cli()->run_redirects( array( 'add', '/a', '/x/' ), array() );
		$file = $this->csv_file( "source,destination\n/a,/y/\n/b,/y/\n/b/,/z/\n" );
		$r    = $this->cli()->run_redirects( array( 'import', $file ), array() );
		$this->assertSame( 0, $r['code'] );
		$this->assertCount( 3, array_filter( $r['lines'], static fn( $l ) => str_contains( $l, 'Added 1 redirects. Skipped 2.' ) || str_contains( $l, 'A redirect from this address already exists' ) ) );
	}

	public function test_import_stops_adding_at_the_cap_but_reports_every_line() {
		$cap  = static fn() => 2;
		add_filter( 'perfheadless_max_redirects', $cap );
		$file = $this->csv_file( "source,destination\n/a,/x/\n/b,/x/\n/c,/x/\n/d,/x/\n" );
		$r    = $this->cli()->run_redirects( array( 'import', $file ), array() );
		remove_filter( 'perfheadless_max_redirects', $cap );
		$text = implode( "\n", $r['lines'] );
		$this->assertSame( 0, $r['code'] );
		$this->assertStringContainsString( 'Line 4: /c: 2 redirects is the limit', $text );
		$this->assertStringContainsString( 'Line 5: /d:', $text );
		$this->assertStringContainsString( 'Added 2 redirects.', $text );
	}

	public function test_import_dry_run_writes_nothing() {
		$count = $this->rebuild_count();
		$r     = $this->cli()->run_redirects( array( 'import', __DIR__ . '/fixtures/redirects-import.csv' ), array( 'dry-run' => true ) );
		$this->assertSame( 0, $r['code'] );
		$this->assertStringContainsString( 'Line 3: old:', implode( "\n", $r['lines'] ) );
		$this->assertStringContainsString( 'Would add 2 redirects.', implode( "\n", $r['lines'] ) );
		$this->assertSame( 0, ( new \Performant\HeadlessToolkit\Redirects\Store() )->count() );
		$this->assertSame( 0, $count[0] );
	}

	public function test_import_refuses_a_missing_file_and_a_wrong_header() {
		$this->assertSame( 2, $this->cli()->run_redirects( array( 'import', '/nope/missing.csv' ), array() )['code'] );
		$r = $this->cli()->run_redirects( array( 'import', $this->csv_file( "from,to\n/a,/b/\n" ) ), array() );
		$this->assertSame( 2, $r['code'] );
		$this->assertSame( 0, ( new \Performant\HeadlessToolkit\Redirects\Store() )->count() );
	}

	public function test_cleanup_needs_network_and_refuses_a_single_site() {
		$this->assertSame( 2, $this->cli()->run_cleanup( array(), array() )['code'] );
		if ( is_multisite() ) {
			return;
		}
		$r = $this->cli()->run_cleanup( array(), array( 'network' => true ) );
		$this->assertSame( 2, $r['code'] );
		$this->assertStringContainsString( 'On a single site', implode( "\n", $r['lines'] ) );
		$this->assertTrue( Lifecycle::ensure(), 'nothing was removed' );
	}

	/**
	 * A published post renamed from each slug in turn; the rows the rename may have recorded are cleared.
	 *
	 * @param string[] $slugs  First slug, then each rename.
	 * @param string   $status The status to end with.
	 * @param string   $type   The post type.
	 */
	private function renamed_post( array $slugs, string $status = 'publish', string $type = 'post' ): int {
		global $wpdb;
		$id = self::factory()->post->create(
			array(
				'post_name'   => array_shift( $slugs ),
				'post_status' => 'publish',
				'post_type'   => $type,
			)
		);
		foreach ( $slugs as $slug ) {
			wp_update_post(
				array(
					'ID'        => $id,
					'post_name' => $slug,
				)
			);
		}
		if ( 'publish' !== $status ) {
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => $status,
				)
			);
		}
		$wpdb->query( "DELETE FROM {$wpdb->prefix}perfheadless_redirects" ); // phpcs:ignore WordPress.DB
		return $id;
	}

	private function old_slug_rows(): array {
		global $wpdb;
		return (array) $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}perfheadless_redirects ORDER BY source", ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	public function test_import_old_slugs_adds_a_row_for_a_renamed_post() {
		$id = $this->renamed_post( array( 'hello', 'hello-world' ) );
		$r  = $this->cli()->run_redirects( array( 'import-old-slugs' ), array() );
		$this->assertSame( 0, $r['code'] );
		$this->assertSame( 'Added 1 redirects. Skipped 0.', end( $r['lines'] ) );
		$rows = $this->old_slug_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( '/hello', $rows[0]['source'] );
		$this->assertSame( '/hello-world/', $rows[0]['destination'] );
		$this->assertSame( '1', (string) $rows[0]['permanent'] );
		$this->assertSame( 'auto', $rows[0]['origin'] );
		$this->assertSame( (string) $id, (string) $rows[0]['object_id'] );
		$this->assertStringContainsString( '"/hello":', $this->redirect_map() );
		$again = $this->cli()->run_redirects( array( 'import-old-slugs' ), array() );
		$this->assertStringContainsString( 'Added 0 redirects. Skipped 1.', implode( "\n", $again['lines'] ) );
	}

	public function test_import_old_slugs_a_post_renamed_twice_gives_two_rows() {
		$this->renamed_post( array( 'one', 'two', 'three' ) );
		$r = $this->cli()->run_redirects( array( 'import-old-slugs' ), array() );
		$this->assertSame( 'Added 2 redirects. Skipped 0.', end( $r['lines'] ) );
		$rows = $this->old_slug_rows();
		$this->assertSame( array( '/one', '/two' ), array_column( $rows, 'source' ) );
		$this->assertSame( array( '/three/', '/three/' ), array_column( $rows, 'destination' ) );
	}

	public function test_import_old_slugs_dry_run_writes_nothing() {
		$this->renamed_post( array( 'hello', 'hello-world' ) );
		$count = $this->rebuild_count();
		$r     = $this->cli()->run_redirects( array( 'import-old-slugs' ), array( 'dry-run' => true ) );
		$this->assertSame( 0, $r['code'] );
		$this->assertSame( 'Would add 1 redirects. Skipped 0.', end( $r['lines'] ) );
		$this->assertSame( array(), $this->old_slug_rows() );
		$this->assertSame( 0, $count[0] );
	}

	public function test_import_old_slugs_skips_an_address_in_use_and_an_existing_redirect() {
		$this->renamed_post( array( 'taken', 'moved' ) );
		self::factory()->post->create(
			array(
				'post_name'   => 'taken',
				'post_status' => 'publish',
			)
		);
		$this->renamed_post( array( 'manual', 'manual-new' ) );
		$this->cli()->run_redirects( array( 'add', '/manual', '/x/' ), array() );
		$r    = $this->cli()->run_redirects( array( 'import-old-slugs' ), array() );
		$text = implode( "\n", $r['lines'] );
		$this->assertMatchesRegularExpression( '/Post \d+, old slug taken: That address is in use/', $text );
		$this->assertMatchesRegularExpression( '/Post \d+, old slug manual: A redirect from this address already exists/', $text );
		$this->assertStringContainsString( 'Added 0 redirects. Skipped 2.', $text );
	}

	public function test_import_old_slugs_never_reads_drafts_private_posts_or_pages() {
		$this->renamed_post( array( 'a-old', 'a-new' ), 'draft' );
		$this->renamed_post( array( 'b-old', 'b-new' ), 'private' );
		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'p-new',
			)
		);
		add_post_meta( $page, '_wp_old_slug', 'p-old' );
		$r = $this->cli()->run_redirects( array( 'import-old-slugs' ), array() );
		$this->assertSame( array( 'No old slugs found.' ), $r['lines'] );
		$this->assertSame( 0, $r['code'] );
	}

	public function test_import_old_slugs_stops_at_the_cap_with_exit_1() {
		$this->renamed_post( array( 'a', 'a2' ) );
		$this->renamed_post( array( 'b', 'b2' ) );
		$this->cli()->run_redirects( array( 'add', '/keep', '/x/' ), array() );
		$cap = static fn() => 1;
		add_filter( 'perfheadless_max_redirects', $cap );
		$r   = $this->cli()->run_redirects( array( 'import-old-slugs' ), array() );
		remove_filter( 'perfheadless_max_redirects', $cap );
		$this->assertSame( 1, $r['code'] );
		$this->assertStringContainsString( '1 redirects is the limit', implode( "\n", $r['lines'] ) );
		$this->assertCount( 1, $this->old_slug_rows() );
	}

	public function test_import_old_slugs_with_none_found_exits_0() {
		$r = $this->cli()->run_redirects( array( 'import-old-slugs' ), array() );
		$this->assertSame( array( 'No old slugs found.' ), $r['lines'] );
		$this->assertSame( 0, $r['code'] );
	}

	public function test_deleting_a_post_for_good_removes_its_old_slug_rows() {
		$id = $this->renamed_post( array( 'hello', 'hello-world' ) );
		$this->cli()->run_redirects( array( 'import-old-slugs' ), array() );
		wp_delete_post( $id, true );
		$this->assertSame( array(), $this->old_slug_rows() );
	}
}
