<?php
/**
 * Covers SendJob (SPEC F3 "When it is sent").
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Jobs;

use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Changes\Sender;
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
 * Covers the SendJob class against the lab.
 */
class SendJobTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	/**
	 * The fixed clock.
	 *
	 * @var int
	 */
	private int $now = 1800000000;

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

	private function job( bool $refresh = true ): SendJob {
		$clock      = fn() => $this->now;
		$secret     = new Secret( $clock );
		$connection = new Connection( $secret, static fn() => array() );
		$saved      = $connection->save(
			array(
				'frontend_url' => Lab::url(),
				'secret'       => self::SECRET,
				'refresh_on'   => $refresh,
			)
		);
		$this->assertNotWPError( $saved );
		$outbox = new Outbox( $clock );
		$sender = new Sender( $connection, $secret, $outbox, $clock );

		return new SendJob( $connection, $sender, $outbox, $clock );
	}

	private function queue( int $count, int $paths_each = 1 ): void {
		$outbox = new Outbox( fn() => $this->now );
		for ( $i = 1; $i <= $count; $i++ ) {
			$paths = array();
			for ( $p = 0; $p < $paths_each; $p++ ) {
				$paths[] = "/p{$i}-{$p}/";
			}
			$outbox->write(
				array(
					array(
						'reason'      => 'save',
						'object_type' => 'post',
						'object_id'   => $i,
						'paths'       => $paths,
						'tags'        => array(),
					),
				)
			);
		}
	}

	private function count_state( string $state ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'perfheadless_changes WHERE state = %s', $state ) );
	}

	public function test_150_changes_go_in_2_posts_and_nothing_stays_scheduled() {
		$job = $this->job();
		$this->queue( 150 );
		Lab::answer( '/api/revalidate', array( '200', '200', '200' ) );

		$more = $job->run( $this->now + 20 );

		$this->assertFalse( $more );
		$this->assertCount( 2, Lab::requests() );
		$this->assertSame( 150, $this->count_state( 'sent' ) );
		$this->assertNull( Jobs::status( SendJob::NAME )['next'] );
	}

	public function test_a_batch_that_claims_nothing_while_something_is_claimable_waits_instead_of_looping() {
		$this->job();
		$this->queue( 3 );
		$outbox = new Outbox( fn() => $this->now );
		$sender = $this->getMockBuilder( Sender::class )->disableOriginalConstructor()->onlyMethods( array( 'send_batch' ) )->getMock();
		$sender->expects( $this->once() )->method( 'send_batch' )->willReturn( array( 'ids' => array() ) );
		$job = new SendJob( new Connection( new Secret( fn() => $this->now ), static fn() => array() ), $sender, $outbox, fn() => $this->now );

		$this->assertFalse( $job->run( $this->now + 20 ) );
		$this->assertEqualsWithDelta( time() + 120, Jobs::status( SendJob::NAME )['next'], 3 );
	}

	public function test_a_run_makes_5_posts_at_most_and_the_next_sends_the_rest() {
		$job = $this->job();
		$this->queue( 28, 25 );
		Lab::answer( '/api/revalidate', array( '200' ) );

		$this->assertTrue( $job->run( $this->now + 20 ) );
		$this->assertCount( 5, Lab::requests() );
		$this->assertSame( 20, $this->count_state( 'sent' ) );

		$this->assertFalse( $job->run( $this->now + 20 ) );
		$this->assertCount( 7, Lab::requests() );
		$this->assertSame( 28, $this->count_state( 'sent' ) );
	}

	public function test_a_run_stops_when_the_deadline_has_passed() {
		$job = $this->job();
		$this->queue( 300 );
		Lab::answer( '/api/revalidate', array( '200' ) );

		$this->assertTrue( $job->run( $this->now ) );
		$this->assertCount( 0, Lab::requests() );
	}

	public function test_a_run_stops_after_one_post_when_the_clock_passes_the_deadline() {
		$deadline = 1800000020;
		$clock    = function () use ( &$deadline ) {
			return $this->now + ( Lab::requests() ? 21 : 0 );
		};
		$job      = $this->job();
		$this->queue( 300 );
		Lab::answer( '/api/revalidate', array( '200' ) );
		$ref = perfheadless_accessible( new \ReflectionProperty( $job, 'clock' ) );
		if ( PHP_VERSION_ID < 80100 ) {
			$ref->setAccessible( true );
		}
		$ref->setValue( $job, $clock );

		$this->assertTrue( $job->run( $deadline ) );
		$this->assertCount( 1, Lab::requests() );
	}

	public function test_a_500_makes_the_change_wait_and_schedules_the_run_at_its_next_try() {
		$job = $this->job();
		$this->queue( 1 );
		Lab::answer( '/api/revalidate', array( '500' ) );

		$this->assertFalse( $job->run( $this->now + 20 ) );

		$this->assertSame( 1, $this->count_state( 'waiting' ) );
		$next = Jobs::status( SendJob::NAME )['next'];
		$this->assertEqualsWithDelta( time() + 60, $next, 3 );
	}

	public function test_plain_permalinks_or_refresh_off_make_no_request_and_schedule_nothing() {
		$job = $this->job();
		$this->queue( 1 );
		update_option( 'permalink_structure', '' );
		$this->assertFalse( $job->run( $this->now + 20 ) );
		update_option( 'permalink_structure', '/%postname%/' );

		$off = $this->job( false );
		$this->assertFalse( $off->run( $this->now + 20 ) );

		$this->assertCount( 0, Lab::requests() );
		$this->assertNull( Jobs::status( SendJob::NAME )['next'] );
	}

	public function test_ensure_schedules_by_what_is_unsent() {
		$job = $this->job();
		$this->assertFalse( $job->ensure() );
		$this->assertNull( Jobs::status( SendJob::NAME )['next'] );

		$this->queue( 1 );
		$this->assertTrue( $job->ensure() );
		$this->assertFalse( $job->ensure() );
		Jobs::cancel( SendJob::NAME );
	}

	public function test_ensure_waits_for_a_waiting_change_and_for_a_stale_sending_row() {
		global $wpdb;
		$job   = $this->job();
		$table = $wpdb->prefix . 'perfheadless_changes';
		$this->queue( 1 );

		$wpdb->query( "UPDATE {$table} SET state = 'waiting', next_try = '" . gmdate( 'Y-m-d H:i:s', $this->now + 300 ) . "'" );
		$this->assertTrue( $job->ensure() );
		$this->assertEqualsWithDelta( time() + 300, Jobs::status( SendJob::NAME )['next'], 3 );
		Jobs::cancel( SendJob::NAME );

		$wpdb->query( "UPDATE {$table} SET state = 'sending', next_try = NULL" );
		$this->assertTrue( $job->ensure() );
		$this->assertEqualsWithDelta( time() + 120, Jobs::status( SendJob::NAME )['next'], 3 );
	}
}
