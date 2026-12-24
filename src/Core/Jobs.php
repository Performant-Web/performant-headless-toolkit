<?php
/**
 * The job runner: one pending run per job, a per-job lock, errors in the event log (CORE C5, SPEC §9).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Core;

use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Runs named jobs on Action Scheduler when it is loaded, otherwise on WP-Cron. A job's callback gets a deadline
 * (a Unix time) and returns true when it has more work now; the runner then schedules one more run at once.
 */
final class Jobs {

	public const PREFIX           = 'perfheadless_job_';
	public const LOCK_PREFIX      = 'perfheadless_joblock_';
	public const OPTION           = 'perfheadless_jobs';
	public const GROUP            = 'perfheadless';
	public const ACTION_SCHEDULER = 'action_scheduler';
	public const WP_CRON          = 'wp_cron';

	private const DEFAULT_LIMIT = 20;
	private const LOCK_GRACE    = 60;

	/**
	 * Registered jobs: name => callback and time_limit.
	 *
	 * @var array<string, array{callback: callable, time_limit: int}>
	 */
	private static array $jobs = array();

	/**
	 * A forced runner (tests), or null to choose.
	 *
	 * @var string|null
	 */
	private static ?string $forced = null;

	/**
	 * Add the action for a job. Schedules nothing and runs no query.
	 *
	 * @param string                                      $name Job name.
	 * @param array{callback: callable, time_limit?: int} $job  The job.
	 */
	public static function register( string $name, array $job ): void {
		$limit               = isset( $job['time_limit'] ) ? (int) $job['time_limit'] : self::DEFAULT_LIMIT;
		self::$jobs[ $name ] = array(
			'callback'   => $job['callback'],
			'time_limit' => $limit,
		);
		remove_all_actions( self::hook( $name ) );
		add_action(
			self::hook( $name ),
			static function () use ( $name ): void {
				self::run( $name );
			}
		);
	}

	/**
	 * Force a runner: self::ACTION_SCHEDULER, self::WP_CRON, or null to choose.
	 *
	 * @param string|null $runner Runner.
	 */
	public static function use_runner( ?string $runner ): void {
		self::$forced = $runner;
	}

	/**
	 * Schedule one run now, unless one is pending.
	 *
	 * @param string $name Job name.
	 */
	public static function start( string $name ): bool {
		return self::start_in( $name, 0 );
	}

	/**
	 * Schedule one run in some seconds, unless one is pending. A run in progress does not count as pending.
	 *
	 * @param string $name    Job name.
	 * @param int    $seconds Delay.
	 */
	public static function start_in( string $name, int $seconds ): bool {
		if ( null !== self::next( $name, false ) ) {
			return false;
		}
		$time = time() + max( 0, $seconds );
		if ( self::uses_action_scheduler() ) {
			return (bool) as_schedule_single_action( $time, self::hook( $name ), array(), self::GROUP );
		}

		return true === wp_schedule_single_event( $time, self::hook( $name ), array(), true );
	}

	/**
	 * Schedule the job daily, first run in an hour, unless it is already scheduled.
	 *
	 * @param string $name Job name.
	 */
	public static function daily( string $name ): bool {
		if ( null !== self::next( $name ) ) {
			return false;
		}
		$time = time() + HOUR_IN_SECONDS;
		if ( self::uses_action_scheduler() ) {
			return (bool) as_schedule_recurring_action( $time, DAY_IN_SECONDS, self::hook( $name ), array(), self::GROUP );
		}

		return true === wp_schedule_event( $time, 'daily', self::hook( $name ), array(), true );
	}

	/**
	 * Remove a job's pending run.
	 *
	 * @param string $name Job name.
	 */
	public static function cancel( string $name ): void {
		wp_unschedule_hook( self::hook( $name ) );
		if ( self::as_ready() ) {
			as_unschedule_all_actions( self::hook( $name ), array(), self::GROUP );
		}
	}

	/**
	 * Remove every pending run of ours, on both runners.
	 */
	public static function unschedule_all(): void {
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( array_keys( (array) $hooks ) as $hook ) {
				if ( str_starts_with( (string) $hook, self::PREFIX ) ) {
					wp_unschedule_hook( (string) $hook );
				}
			}
		}
		if ( self::as_ready() ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}

	/**
	 * Delete the locks and the run record (deactivation and uninstall).
	 */
	public static function clear_locks(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own options; the cache is flushed below.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::LOCK_PREFIX ) . '%' ) );
		foreach ( (array) $names as $name ) {
			delete_option( (string) $name );
		}
	}

	/**
	 * Whether the job is running, and when its next run is due.
	 *
	 * @param string $name  Job name.
	 * @param bool   $fresh False to accept a cached lock (a screen that has primed it), true to read the database.
	 * @return array{running: bool, next: ?int}
	 */
	public static function status( string $name, bool $fresh = true ): array {
		$held = self::lock_time( $name, $fresh );

		return array(
			'running' => null !== $held && ! self::is_stale( $name, $held ),
			'next'    => self::next( $name ),
		);
	}

	/**
	 * When the job's next run is due, null when none is scheduled. No lock read.
	 *
	 * @param string $name Job name.
	 */
	public static function next_run( string $name ): ?int {
		return self::next( $name, false );
	}

	/**
	 * Run a job once, under its lock. The hook's callback.
	 *
	 * @param string $name Job name.
	 */
	public static function run( string $name ): void {
		if ( ! isset( self::$jobs[ $name ] ) || ! self::lock( $name ) ) {
			return;
		}
		$more = false;
		self::record( $name, 'started' );
		try {
			$limit = self::$jobs[ $name ]['time_limit'];
			$more  = true === call_user_func( self::$jobs[ $name ]['callback'], time() + $limit );
		} catch ( Throwable $e ) {
			Events::failure( 'job', mb_substr( $e->getMessage(), 0, 200 ), array( 'job' => $name ) );
		} finally {
			delete_option( self::LOCK_PREFIX . $name );
			self::record( $name, 'finished' );
		}
		if ( $more ) {
			self::start( $name );
		}
	}

	/**
	 * The hook of a job.
	 *
	 * @param string $name Job name.
	 */
	private static function hook( string $name ): string {
		return self::PREFIX . $name;
	}

	/**
	 * Take the lock: added with add_option(); an older lock than the limit plus a minute is a crashed run.
	 *
	 * @param string $name Job name.
	 */
	private static function lock( string $name ): bool {
		$key = self::LOCK_PREFIX . $name;
		if ( add_option( $key, time(), '', false ) ) {
			return true;
		}
		$held = self::lock_time( $name );
		if ( null !== $held && ! self::is_stale( $name, $held ) ) {
			return false;
		}

		return update_option( $key, time(), false ) || null === $held;
	}

	/**
	 * When the lock was taken, null when it is free. Read from the database unless told a cached value will do.
	 *
	 * @param string $name  Job name.
	 * @param bool   $fresh Whether to bypass the cache.
	 */
	private static function lock_time( string $name, bool $fresh = true ): ?int {
		$key = self::LOCK_PREFIX . $name;
		if ( $fresh ) {
			wp_cache_delete( $key, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		$value = get_option( $key, null );

		return null === $value ? null : (int) $value;
	}

	/**
	 * Whether a lock taken at a time belongs to a crashed run.
	 *
	 * @param string $name Job name.
	 * @param int    $held When it was taken.
	 */
	private static function is_stale( string $name, int $held ): bool {
		$limit = self::$jobs[ $name ]['time_limit'] ?? self::DEFAULT_LIMIT;

		return time() - $held > $limit + self::LOCK_GRACE;
	}

	/**
	 * The pending run's time, null when none is scheduled.
	 *
	 * @param string $name          Job name.
	 * @param bool   $count_running Whether an Action Scheduler action in progress (it answers true) counts as due now.
	 */
	private static function next( string $name, bool $count_running = true ): ?int {
		if ( self::uses_action_scheduler() ) {
			$next = as_next_scheduled_action( self::hook( $name ), array(), self::GROUP );
			if ( true === $next ) {
				return $count_running ? time() : null;
			}

			return false === $next || null === $next ? null : (int) $next;
		}
		$next = wp_next_scheduled( self::hook( $name ) );

		return $next ? (int) $next : null;
	}

	/**
	 * Keep the last start and finish of each job in one option.
	 *
	 * @param string $name  Job name.
	 * @param string $field started or finished.
	 */
	private static function record( string $name, string $field ): void {
		$all                    = (array) get_option( self::OPTION, array() );
		$all[ $name ]           = (array) ( $all[ $name ] ?? array() );
		$all[ $name ][ $field ] = time();
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Whether Action Scheduler is loaded and has started.
	 */
	private static function as_ready(): bool {
		return function_exists( 'as_schedule_single_action' ) && did_action( 'action_scheduler_init' ) > 0;
	}

	/**
	 * Which runner is in use.
	 */
	private static function uses_action_scheduler(): bool {
		if ( null !== self::$forced ) {
			return self::ACTION_SCHEDULER === self::$forced && function_exists( 'as_schedule_single_action' );
		}

		return self::as_ready();
	}
}
