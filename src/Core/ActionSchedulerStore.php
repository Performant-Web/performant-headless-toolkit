<?php
/**
 * Our rows in Action Scheduler's tables, removed on uninstall (QUALITY §3.1; CORE C5, C12).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Core;

/**
 * Cancelling an action (Jobs::unschedule_all) keeps its row, and Action Scheduler never deletes a group, so a
 * site that ran our jobs would still hold our hook names and our group after uninstall. This removes both, with
 * the log lines of those actions, from the current site's tables. It touches only rows of our group, works
 * whether or not Action Scheduler is loaded, and does nothing when its tables are not there.
 */
final class ActionSchedulerStore {

	/**
	 * Delete our group's actions, their logs and the group.
	 */
	public static function purge(): void {
		global $wpdb;
		$groups  = $wpdb->prefix . 'actionscheduler_groups';
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$logs    = $wpdb->prefix . 'actionscheduler_logs';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a read of whether the tables exist.
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $groups ) ) ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the group's id; Action Scheduler has no call to delete a group.
		$group = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE slug = %s', $groups, Jobs::GROUP ) );
		if ( $group < 1 ) {
			return;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- removing our own rows from Action Scheduler's tables.
		$wpdb->query( $wpdb->prepare( 'DELETE l FROM %i l INNER JOIN %i a ON a.action_id = l.action_id WHERE a.group_id = %d', $logs, $actions, $group ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE group_id = %d', $actions, $group ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE group_id = %d', $groups, $group ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}
}
