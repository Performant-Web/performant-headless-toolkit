<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\HeadlessToolkit
 */

define( 'WP_UNINSTALL_PLUGIN', 'performant-headless-toolkit/performant-headless-toolkit.php' );

// Action Scheduler is optional (CORE C5): Core\Jobs calls it only when it is loaded.
if ( ! function_exists( 'as_schedule_single_action' ) ) {
	function as_schedule_single_action( $timestamp, $hook, $args = array(), $group = '' ) {} // phpcs:ignore
	function as_schedule_recurring_action( $timestamp, $interval, $hook, $args = array(), $group = '' ) {} // phpcs:ignore
	function as_unschedule_all_actions( $hook = '', $args = array(), $group = '' ) {} // phpcs:ignore
	function as_next_scheduled_action( $hook, $args = null, $group = '' ) {} // phpcs:ignore
}
