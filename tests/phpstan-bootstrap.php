<?php
namespace {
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

// WP-CLI is not a dependency: PHPStan only needs to know the two things Cli uses.
if ( ! class_exists( 'WP_CLI' ) ) {
	class WP_CLI { // phpcs:ignore
		public static function add_command( $name, $callable ) {} // phpcs:ignore
		public static function line( $text = '' ) {} // phpcs:ignore
		public static function warning( $text ) {} // phpcs:ignore
		public static function halt( $code ) {} // phpcs:ignore
	}
}
}

namespace WP_CLI\Utils {
	function format_items( $format, $items, $fields ) {} // phpcs:ignore
}
