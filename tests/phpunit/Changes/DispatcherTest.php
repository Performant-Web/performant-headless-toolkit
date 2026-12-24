<?php
/**
 * Covers Changes\Dispatcher (SPEC §8 F3 "When it is sent", Must never 2).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Changes;

use Performant\HeadlessToolkit\Changes\Dispatcher;
use Performant\HeadlessToolkit\Changes\Outbox;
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
		$outbox = new Outbox();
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
		$prop    = new \ReflectionProperty( $watcher, 'written' );
		$prop->setAccessible( true );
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
		$this->assertSame( 3, (int) ( Lab::requests()[0]['timeout'] ?? 3 ) );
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
	}

	public function test_150_claimable_changes_send_one_batch_and_schedule_the_job_now() {
		Lab::answer( '/api/revalidate', array( '200' ) );
		$this->spy( true );

		$this->dispatcher( 1, 150 )->dispatch();

		$this->assertCount( 1, Lab::requests() );
		$this->assertNotNull( Jobs::status( SendJob::NAME )['next'] );
	}

	public function test_a_timeout_leaves_the_change_waiting_and_the_job_scheduled() {
		Lab::answer( '/api/revalidate', array( 'timeout' ) );
		$this->spy( true );

		$this->dispatcher( 1, 1 )->dispatch();

		$this->assertSame( 1, $this->count_state( 'waiting' ) );
		$this->assertNotNull( Jobs::status( SendJob::NAME )['next'] );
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
		$connection = new Connection( $secret );
		$sender     = $this->getMockBuilder( Sender::class )
			->setConstructorArgs( array( $connection, $secret, new Outbox() ) )
			->onlyMethods( array( 'send_batch' ) )
			->getMock();
		$sender->method( 'send_batch' )->willThrowException( new \RuntimeException( 'boom' ) );

		$this->dispatcher( 1, 1, true, $sender )->dispatch();

		$this->assertNotNull( Jobs::status( SendJob::NAME )['next'] );
		$this->assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}perfheadless_log WHERE type = 'dispatch' AND message LIKE '%boom%'" ) );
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
