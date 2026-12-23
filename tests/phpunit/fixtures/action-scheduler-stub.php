<?php
/**
 * A stand-in for the Action Scheduler functions Jobs uses, for stacks without the library (tests only).
 *
 * In-memory actions. While $running is true, next-scheduled answers true, as Action Scheduler does for an
 * action in progress.
 *
 * @package Performant\HeadlessToolkit
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO, Generic.Files.OneObjectStructurePerFile, WordPress.Files.FileName, WordPress.NamingConventions.PrefixAllGlobals, Universal.Classes.RequireFinalClass -- a test-only stand-in.

if ( ! class_exists( 'Perfheadless_AS_Stub' ) ) {
	/**
	 * The in-memory actions.
	 */
	class Perfheadless_AS_Stub {

		/**
		 * Pending actions: hook => times.
		 *
		 * @var array<string, int[]>
		 */
		public static array $pending = array();

		/**
		 * Whether the action is reported as in progress.
		 *
		 * @var bool
		 */
		public static bool $running = false;

		/**
		 * Forget everything.
		 */
		public static function reset(): void {
			self::$pending = array();
			self::$running = false;
		}
	}
}

if ( ! function_exists( 'as_schedule_single_action' ) ) {
	function as_schedule_single_action( $time, $hook ) {
		Perfheadless_AS_Stub::$pending[ $hook ][] = (int) $time;
		return 1;
	}
}
if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
	function as_schedule_recurring_action( $time, $interval, $hook ) {
		return as_schedule_single_action( $time, $hook );
	}
}
if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
	function as_unschedule_all_actions( $hook = '' ) {
		if ( '' === $hook ) {
			Perfheadless_AS_Stub::$pending = array();
		} else {
			unset( Perfheadless_AS_Stub::$pending[ $hook ] );
		}
	}
}
if ( ! function_exists( 'as_next_scheduled_action' ) ) {
	function as_next_scheduled_action( $hook ) {
		if ( Perfheadless_AS_Stub::$running ) {
			return true;
		}
		return ! empty( Perfheadless_AS_Stub::$pending[ $hook ] ) ? min( Perfheadless_AS_Stub::$pending[ $hook ] ) : false;
	}
}
