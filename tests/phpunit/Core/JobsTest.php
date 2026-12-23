<?php
/**
 * Covers Jobs: one pending run, the lock, errors (CORE C5).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Core;

use Performant\HeadlessToolkit\Core\Events;
use Performant\HeadlessToolkit\Core\Jobs;
use Performant\HeadlessToolkit\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers the Jobs class on the WP-Cron runner.
 */
class JobsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::ensure();
		Jobs::use_runner( Jobs::WP_CRON );
		Jobs::unschedule_all();
		Jobs::clear_locks();
	}

	public function tear_down() {
		Jobs::unschedule_all();
		Jobs::clear_locks();
		Jobs::use_runner( null );
		if ( class_exists( \Perfheadless_AS_Stub::class, false ) ) {
			\Perfheadless_AS_Stub::reset();
		}
		parent::tear_down();
	}

	private function pending( string $name ): int {
		$n = 0;
		foreach ( (array) _get_cron_array() as $hooks ) {
			$n += count( (array) ( $hooks[ 'perfheadless_job_' . $name ] ?? array() ) );
		}
		return $n;
	}

	public function test_a_job_started_twice_has_one_pending_event() {
		Jobs::register( 't', array( 'callback' => '__return_false' ) );

		$this->assertTrue( Jobs::start( 't' ) );
		$this->assertFalse( Jobs::start( 't' ) );
		$this->assertSame( 1, $this->pending( 't' ) );
	}

	public function test_a_callback_returning_true_leaves_one_new_pending_run() {
		Jobs::register( 't', array( 'callback' => '__return_true' ) );

		do_action( 'perfheadless_job_t' );

		$this->assertSame( 1, $this->pending( 't' ) );
		$this->assertFalse( Jobs::status( 't' )['running'] );
	}

	public function test_a_running_job_can_schedule_its_successor() {
		Jobs::register(
			't',
			array(
				'callback' => static function () {
					Jobs::start_in( 't', 30 );
					return false;
				},
			)
		);

		do_action( 'perfheadless_job_t' );

		$this->assertSame( 1, $this->pending( 't' ) );
	}

	public function test_a_second_run_while_the_lock_is_held_does_not_call_the_callback() {
		$calls = 0;
		Jobs::register(
			't',
			array(
				'callback' => static function () use ( &$calls ) {
					++$calls;
					do_action( 'perfheadless_job_t' );
					return false;
				},
			)
		);

		do_action( 'perfheadless_job_t' );

		$this->assertSame( 1, $calls );
	}

	public function test_a_lock_older_than_the_limit_plus_a_minute_is_taken_over() {
		$calls = 0;
		Jobs::register(
			't',
			array(
				'callback'   => static function () use ( &$calls ) {
					++$calls;
					return false;
				},
				'time_limit' => 20,
			)
		);
		add_option( 'perfheadless_joblock_t', time() - 81, '', false );

		do_action( 'perfheadless_job_t' );

		$this->assertSame( 1, $calls );
	}

	public function test_a_fresh_lock_is_respected() {
		$calls = 0;
		Jobs::register(
			't',
			array(
				'callback' => static function () use ( &$calls ) {
					++$calls;
					return false;
				},
			)
		);
		add_option( 'perfheadless_joblock_t', time() - 10, '', false );

		do_action( 'perfheadless_job_t' );

		$this->assertSame( 0, $calls );
		$this->assertTrue( Jobs::status( 't' )['running'] );
	}

	public function test_a_throwing_callback_is_logged_unlocked_and_not_rescheduled() {
		Jobs::register(
			't',
			array(
				'callback' => static function () {
					throw new \RuntimeException( 'boom' );
				},
			)
		);

		do_action( 'perfheadless_job_t' );

		$rows = array_filter( Events::latest( 10 ), static fn( $r ) => 'job' === $r['type'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'failure', array_values( $rows )[0]['level'] );
		$this->assertFalse( Jobs::status( 't' )['running'] );
		$this->assertSame( 0, $this->pending( 't' ) );
	}

	public function test_unschedule_all_leaves_no_job_event() {
		Jobs::register( 'a', array( 'callback' => '__return_false' ) );
		Jobs::start( 'a' );
		Jobs::daily( 'b' );

		Jobs::unschedule_all();

		$this->assertSame( 0, $this->pending( 'a' ) + $this->pending( 'b' ) );
	}

	public function test_action_scheduler_runner() {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded in this stack.' );
		}
		Jobs::use_runner( Jobs::ACTION_SCHEDULER );
		Jobs::register( 't', array( 'callback' => '__return_false' ) );

		$this->assertTrue( Jobs::start( 't' ) );
		$this->assertFalse( Jobs::start( 't' ) );
		Jobs::unschedule_all();
		$this->assertNull( Jobs::status( 't' )['next'] );
	}

	private function use_stub_runner(): void {
		require_once dirname( __DIR__ ) . '/fixtures/action-scheduler-stub.php';
		\Perfheadless_AS_Stub::reset();
		Jobs::use_runner( Jobs::ACTION_SCHEDULER );
	}

	public function test_a_callback_returning_true_reschedules_while_action_scheduler_reports_it_in_progress() {
		$this->use_stub_runner();
		Jobs::register( 't', array( 'callback' => '__return_true' ) );
		\Perfheadless_AS_Stub::$running = true;

		Jobs::run( 't' );

		$this->assertCount( 1, \Perfheadless_AS_Stub::$pending['perfheadless_job_t'] ?? array() );
	}

	public function test_start_in_inside_a_run_schedules_at_the_delay_on_action_scheduler() {
		$this->use_stub_runner();
		Jobs::register(
			't',
			array(
				'callback' => static function () {
					\Perfheadless_AS_Stub::$running = true;
					Jobs::start_in( 't', 60 );
					return false;
				},
			)
		);

		$before = time();
		Jobs::run( 't' );

		$times = \Perfheadless_AS_Stub::$pending['perfheadless_job_t'] ?? array();
		$this->assertCount( 1, $times );
		$this->assertEqualsWithDelta( $before + 60, $times[0], 3 );
	}

	public function test_start_twice_outside_a_run_schedules_once_and_status_counts_a_running_action() {
		$this->use_stub_runner();
		Jobs::register( 't', array( 'callback' => '__return_false' ) );

		$this->assertTrue( Jobs::start( 't' ) );
		$this->assertFalse( Jobs::start( 't' ) );
		$this->assertCount( 1, \Perfheadless_AS_Stub::$pending['perfheadless_job_t'] );

		\Perfheadless_AS_Stub::$running = true;
		$this->assertNotNull( Jobs::status( 't' )['next'] );
	}
}
