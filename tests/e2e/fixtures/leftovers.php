<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\HeadlessToolkit
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfheadless_like  = '%' . $wpdb->esc_like( 'perfheadless' ) . '%';
$perfheadless_found = array();
$perfheadless_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfheadless_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfheadless_found[] = $where . ':' . $name;
	}
};

$perfheadless_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfheadless_sites as $perfheadless_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfheadless_site );
	}
	$perfheadless_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfheadless_like ) );
	$perfheadless_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfheadless_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfheadless_hooks ) {
		foreach ( array_keys( (array) $perfheadless_hooks ) as $perfheadless_hook ) {
			if ( false !== strpos( (string) $perfheadless_hook, 'perfheadless' ) ) {
				$perfheadless_found[] = 'cron:' . $perfheadless_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfheadless_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfheadless' ) . '%' ) );
	$perfheadless_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfheadless_groups ) ) ) ) {
		$perfheadless_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfheadless_groups} WHERE slug LIKE %s", $perfheadless_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfheadless_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfheadless_like ) );
}
$perfheadless_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfheadless_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfheadless*' ) as $perfheadless_path ) {
	$perfheadless_found[] = 'uploads:' . basename( (string) $perfheadless_path );
}

$perfheadless_found = array_values( array_unique( $perfheadless_found ) );
sort( $perfheadless_found );
echo wp_json_encode( $perfheadless_found );
