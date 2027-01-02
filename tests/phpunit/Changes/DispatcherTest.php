<?php
/**
 * Covers Changes\Dispatcher (SPEC §8 F3 "When it is sent", Must never 2).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Changes;

use Performant\HeadlessToolkit\Changes\Dispatcher;
use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Changes\Resolver;
use Performant\HeadlessToolkit\Changes\Sender;
use Performant\HeadlessToolkit\Changes\Watcher;
use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Jobs;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Jobs\SendJob;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Tests\Lab;
use Performant\HeadlessToolkit\Tests\LabTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the changes table.

/**
 * Dispatcher against the lab; the flush function is a spy.
 */
class DispatcherTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	/**
	 * Lab request count seen when the flush spy was called, null if never called.
	 *
	 * @var int|null
	 */
	private $seen_at_flush = null;

	/**
	 * Times the flush spy was called.
	 *
	 * @var int
	 */
	private int $flushes = 0;

	/**
	 * The connection of the last dispatcher built.
	 *
	 * @var Connection|null
	 */
	private $built_connection = null;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::ensure();
		foreach ( array( Secret::OPTION, Settings::OPTION, Settings::STATE_OPTION ) as $option ) {
			delete_option( $option );
		}
		update_option( 'permalink_structure', '/%postname%/' );
		Jobs::use_runner( Jobs::WP_CRON );
		Jobs::unschedule_all();
	}

	public function tear_down() {
		Dispatcher::use_flush( null );
		Jobs::unschedule_all();
		Jobs::use_runner( null );
		// In the WP_IMPORTING process the real watcher still flushes on shutdown, after this: keep the table for it.
		if ( ! defined( 'WP_IMPORTING' ) ) {
			$this->drop_tables();
		}
		parent::tear_down();
	}

	private function drop_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $name );
		}
		delete_option( Lifecycle::VERSION_OPTION );
	}

	private function spy( bool $result = true ): void {
		$this->flushes       = 0;
		$this->seen_at_flush = null;
		Dispatcher::use_flush(
			function () use ( $result ) {
				++$this->flushes;
				$this->seen_at_flush = count( Lab::requests() );
				return $result;
			}
		);
	}

	/**
	 * Build a dispatcher whose watcher reports $written changes; queue that many in the outbox.
	 *
	 * @param int         $written Number the watcher reports.
	 * @param int         $queued  Changes put in the outbox.
	 * @param bool        $refresh Refresh on.
	 * @param Sender|null $sender  Replaces the real sender.
	 */
	private function dispatcher( int $written, int $queued, bool $refresh = true, ?Sender $sender = null ): Dispatcher {
		$secret     = new Secret();
		$connection = new Connection( $secret, static fn() => array() );
		$saved      = $connection->save(
			array(
				'frontend_url' => Lab::url(),
				'secret'       => self::SECRET,
				'refresh_on'   => $refresh,
			)
		);
		$this->assertNotWPError( $saved );
		$this->built_connection = $connection;
		$outbox                 = new Outbox();
		for ( $i = 1; $i <= $queued; $i++ ) {
			$outbox->write(
				array(
					array(
						'reason'      => 'save',
						'object_type' => 'post',
						'object_id'   => $i,
						'paths'       => array( "/p{$i}/" ),
						'tags'        => array( "post-{$i}" ),
					),
				)
			);
		}
		$watcher = new Watcher( $connection );
		$prop    = perfheadless_accessible( new \ReflectionProperty( $watcher, 'written' ) );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( $watcher, $written );
		$sender = $sender ?? new Sender( $connection, $secret, $outbox );

		return new Dispatcher( $watcher, $connection, $sender, new SendJob( $connection, $sender, $outbox ) );
	}

	private function count_state( string $state ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'perfheadless_changes WHERE state = %s', $state ) );
	}

	public function test_with_a_flush_function_one_post_is_made_after_the_flush() {
		Lab::answer( '/api/revalidate', array( '200' ) );
		$this->spy( true );

		$this->dispatcher( 1, 1 )->dispatch();

		$this->assertSame( 1, $this->flushes );
		$this->assertSame( 0, $this->seen_at_flush );
		$this->assertCount( 1, Lab::requests() );
		$this->assertSame( 1, $this->count_state( 'sent' ) );
		$this->assertArrayHasKey( 'timeout', Lab::requests()[0] );
		$this->assertSame( 3, Lab::requests()[0]['timeout'] );
	}

	public function test_without_a_flush_function_no_post_is_made_and_the_job_is_scheduled() {
		Lab::answer( '/api/revalidate', array( '200' ) );
		Dispatcher::use_flush( null );

		$this->dispatcher( 1, 1 )->dispatch();

		$this->assertCount( 0, Lab::requests() );
		$this->assertNotNull( Jobs::status( SendJob::NAME )['next'] );
	}

	public function test_a_failed_flush_makes_no_call() {
		Lab::answer( '/api/revalidate', array( '200' ) );
		$this->spy( false );

		$this->dispatcher( 1, 1 )->dispatch();

		$this->assertSame( 1, $this->flushes );
		$this->assertCount( 0, Lab::requests() );
		$this->assertNotNull( Jobs::status( SendJob::NAME )['next'] );
	}

	public function test_more_than_100_changes_go_to_the_job() {
		Lab::answer( '/api/revalidate', array( '200' ) );
		$this->spy( true );

		$this->dispatcher( 101, 1 )->dispatch();

		$this->assertSame( 0, $this->flushes );
		$this->assertCount( 0, Lab::requests() );
		$this->assertNotNull( Jobs::status( SendJob::NAME )['next'] );
	}

	public function test_exactly_100_changes_are_sent_in_the_request() {
		Lab::answer( '/api/revalidate', array( '200' ) );
		$this->spy( true );

		$this->dispatcher( 100, 1 )->dispatch();

		$this->assertCount( 1, Lab::requests() );
	}

	public function test_cron_sends_without_a_flush() {
		Lab::answer( '/api/revalidate', array( '200' ) );
		$this->spy( true );
		add_filter( 'wp_doing_cron', '__return_true' );

		$this->dispatcher( 1, 1 )->dispatch();
		remove_filter( 'wp_doing_cron', '__return_true' );

		$this->assertSame( 0, $this->flushes );
		$this->assertCount( 1, Lab::requests() );
		$this->assertSame( 10, Lab::requests()[0]['timeout'] );
	}

	public function test_150_claimable_changes_send_one_batch_and_schedule_the_job_now() {
		Lab::answer( '/api/revalidate', array( '200' ) );
		$this->spy( true );

		$this->dispatcher( 1, 150 )->dispatch();

		$this->assertCount( 1, Lab::requests() );
		$next = Jobs::status( SendJob::NAME )['next'];
		$this->assertNotNull( $next );
		$this->assertEqualsWithDelta( time(), (int) $next, 5 );
	}

	public function test_a_timeout_leaves_the_change_waiting_and_the_job_scheduled() {
		Lab::answer( '/api/revalidate', array( 'timeout' ) );
		$this->spy( true );

		$this->dispatcher( 1, 1 )->dispatch();

		$this->assertSame( 1, $this->count_state( 'waiting' ) );
		$this->assertSame( 3, Lab::requests()[0]['timeout'] );
		$next_try = ( new Outbox() )->earliest_next_try();
		$this->assertNotNull( $next_try );
		$this->assertEqualsWithDelta( (int) $next_try, (int) Jobs::status( SendJob::NAME )['next'], 5 );
	}

	public function test_nothing_written_or_refresh_off_does_nothing() {
		Lab::answer( '/api/revalidate', array( '200' ) );
		$this->spy( true );

		$this->dispatcher( 0, 1 )->dispatch();
		$this->dispatcher( 1, 1, false )->dispatch();

		$this->assertSame( 0, $this->flushes );
		$this->assertCount( 0, Lab::requests() );
		$this->assertNull( Jobs::status( SendJob::NAME )['next'] );
	}

	public function test_a_throwing_sender_is_logged_and_the_job_scheduled() {
		global $wpdb;
		$this->spy( true );
		$secret     = new Secret();
		$connection = new Connection( $secret, static fn() => array() );
		$sender     = $this->getMockBuilder( Sender::class )
			->setConstructorArgs( array( $connection, $secret, new Outbox() ) )
			->onlyMethods( array( 'send_batch' ) )
			->getMock();
		$sender->method( 'send_batch' )->willThrowException( new \RuntimeException( 'boom' ) );

		// The sender is the mock; the dispatcher's own connection is the one the helper saved.
		$this->dispatcher( 1, 1, true, $sender )->dispatch();
		$this->assertTrue( $this->built_connection->is_active( 'refresh' ) );

		$this->assertNotNull( Jobs::status( SendJob::NAME )['next'] );
		$this->assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}perfheadless_log WHERE type = 'dispatch' AND message LIKE '%boom%'" ) );
	}

	/**
	 * Save a published post 123 in a category, through a real watcher, and return a dispatcher for it.
	 *
	 * @param array<string, int> $ids Receives 'cat'.
	 */
	private function saved_post_123( array &$ids = array() ): Dispatcher {
		$secret     = new Secret();
		$connection = new Connection( $secret, static fn() => array() );
		$this->assertNotWPError(
			$connection->save(
				array(
					'frontend_url' => Lab::url(),
					'secret'       => self::SECRET,
					'refresh_on'   => true,
				)
			)
		);
		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies();
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_for_posts', 0 );
		Resolver::flush();
		$watcher = new Watcher( $connection );
		$watcher->register();
		$ids['cat'] = self::factory()->category->create( array( 'slug' => 'news' ) );
		wp_insert_post(
			array(
				'import_id'     => 123,
				'post_name'     => 'hello',
				'post_title'    => 'Hello',
				'post_status'   => 'publish',
				'post_category' => array( $ids['cat'] ),
			)
		);
		$watcher->flush();
		$outbox = new Outbox();
		$sender = new Sender( $connection, $secret, $outbox );

		return new Dispatcher( $watcher, $connection, $sender, new SendJob( $connection, $sender, $outbox ) );
	}

	public function test_post_123_is_sent_with_the_exact_paths_and_tags() {
		Lab::answer( '/api/revalidate', array( '200' ) );
		$this->spy( true );
		$ids = array();

		$this->saved_post_123( $ids )->dispatch();

		$this->assertCount( 1, Lab::requests() );
		$body = json_decode( Lab::requests()[0]['body'], true );
		$this->assertSame( array( '/hello/', '/', '/category/news/' ), $body['paths'] );
		$this->assertSame( array( 'post-123', 'type-post', 'term-' . $ids['cat'] ), $body['tags'] );
		global $wpdb;
		$row = $wpdb->get_row( "SELECT state, code FROM {$wpdb->prefix}perfheadless_changes", ARRAY_A );
		$this->assertSame( 'sent', $row['state'] );
		$this->assertSame( 200, (int) $row['code'] );
	}

	public function test_without_a_flush_function_the_job_run_makes_the_post_and_the_change_is_sent() {
		Lab::answer( '/api/revalidate', array( '200' ) );
		Dispatcher::use_flush( null );

		$this->dispatcher( 1, 1 )->dispatch();
		$this->assertCount( 0, Lab::requests() );
		$connection = $this->built_connection;
		$outbox     = new Outbox();
		$job        = new SendJob( $connection, new Sender( $connection, new Secret(), $outbox ), $outbox );
		$job->run( time() + 20 );

		$this->assertCount( 1, Lab::requests() );
		$this->assertSame( 1, $this->count_state( 'sent' ) );
	}

	/**
	 * With WP_IMPORTING defined (it cannot be undefined, so a process of its own).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wp_importing_makes_no_post_and_schedules_the_job() {
		define( 'WP_IMPORTING', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own constant.
		Lab::answer( '/api/revalidate', array( '200' ) );
		$this->spy( true );

		$this->dispatcher( 1, 1 )->dispatch();

		$this->assertSame( 0, $this->flushes );
		$this->assertCount( 0, Lab::requests() );
		$this->assertNotNull( Jobs::status( SendJob::NAME )['next'] );
	}

	public function test_nothing_written_or_refresh_off_runs_none_of_our_queries() {
		global $wpdb;
		Lab::answer( '/api/revalidate', array( '200' ) );
		$this->spy( true );
		$idle               = $this->dispatcher( 0, 1 );
		$off                = $this->dispatcher( 1, 1, false );
		$wpdb->save_queries = true;
		$wpdb->queries      = array();

		$idle->dispatch();
		$off->dispatch();

		$ours               = array_filter(
			$wpdb->queries,
			static fn( $q ) => false !== strpos( $q[0], 'perfheadless_' )
		);
		$wpdb->save_queries = false;
		$this->assertSame( array(), array_values( $ours ) );
	}

	public function test_a_save_stays_within_the_query_budget() {
		global $wpdb;
		Lab::answer( '/api/revalidate', array( '200' ) );
		$this->spy( true );
		$dispatcher         = $this->dispatcher( 1, 1 );
		$wpdb->save_queries = true;
		$wpdb->queries      = array();

		$dispatcher->dispatch();

		$ours               = array_filter(
			$wpdb->queries,
			static fn( $q ) => false !== strpos( $q[0], 'perfheadless_changes' )
		);
		$wpdb->save_queries = false;
		// SPEC §10: 3 queries on the changes table (read, claim, record), 4 with a waiting change; the state write is an option.
		$this->assertLessThanOrEqual( 3, count( $ours ), implode( "\n", array_column( $ours, 0 ) ) );
	}

	public function test_send_manual_returns_the_sent_row(): void {
		$this->dispatcher( 0, 0 );
		$secret = new Secret();
		Lab::answer( '/api/revalidate', array( '200' ) );
		$row = Dispatcher::send_manual( array( '/hello/' ), array(), false, new Connection( $secret, static fn() => array() ), $secret );

		$this->assertIsArray( $row );
		$this->assertSame( 'sent', $row['state'] );
		$this->assertCount( 1, Lab::requests() );
	}

	public function test_send_manual_returns_the_resolvers_error_and_sends_nothing(): void {
		$this->dispatcher( 0, 0 );
		$secret = new Secret();
		$error  = Dispatcher::send_manual( array( 'hello' ), array(), false, new Connection( $secret, static fn() => array() ), $secret );

		$this->assertWPError( $error );
		$this->assertCount( 0, Lab::requests() );
	}

	public function test_refusal_names_not_connected_and_refresh_off(): void {
		$secret = new Secret();
		$this->assertSame( 'perfheadless_not_connected', Dispatcher::refusal( new Connection( $secret, static fn() => array() ) )->get_error_code() );
		$this->dispatcher( 0, 0, false );
		$this->assertSame( 'perfheadless_refresh_off', Dispatcher::refusal( new Connection( $secret, static fn() => array() ) )->get_error_code() );
		$this->dispatcher( 0, 0 );
		$this->assertNull( Dispatcher::refusal( new Connection( $secret, static fn() => array() ) ) );
	}
}
