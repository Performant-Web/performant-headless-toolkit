<?php
/**
 * Large half of the product fixture (SPEC §12): 5,000 changes, 5,000 redirects and a page with 250 children.
 *
 * PHPUnit requires this file for the `large` group. It writes both tables directly, in inserts of
 * 500 rows, then rebuilds the redirect list once. Running it again seeds only the table that holds
 * fewer than 5,000 rows.
 *
 * @package Performant\HeadlessToolkit
 */

use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Redirects\Map;
use Performant\HeadlessToolkit\Redirects\Store;

if ( ! function_exists( 'perfheadless_fixture_headless_large' ) ) {

	/**
	 * Seed both tables up to 5,000 rows each, then rebuild the list.
	 *
	 * @return array{changes: int, redirects: int, children_parent: int} Rows each table holds, and the page with 250 children.
	 */
	function perfheadless_fixture_headless_large(): array {
		global $wpdb;
		$total = 5000;
		if ( ! Lifecycle::ensure() ) {
			return array(
				'changes'         => 0,
				'redirects'       => 0,
				'children_parent' => 0,
			);
		}
		$changes   = Lifecycle::table( 'perfheadless_changes' );
		$redirects = Lifecycle::table( 'perfheadless_redirects' );
		// phpcs:disable WordPress.DB -- our own tables, seeded directly (SPEC §10).
		$have_changes   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$changes}" );
		$have_redirects = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$redirects}" );
		// phpcs:enable WordPress.DB
		if ( $have_changes < $total ) {
			perfheadless_fixture_large_insert( $changes, 'created, reason, object_type, object_id, paths, tags, state', $total, 'perfheadless_fixture_large_change' );
		}
		if ( $have_redirects < $total ) {
			perfheadless_fixture_large_insert( $redirects, 'source_hash, source, destination, destination_hash, permanent, origin, object_id, created', $total, 'perfheadless_fixture_large_redirect' );
			Map::rebuild();
		}

		// phpcs:disable WordPress.DB
		return array(
			'changes'         => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$changes}" ),
			'redirects'       => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$redirects}" ),
			'children_parent' => perfheadless_fixture_large_tree(),
		);
		// phpcs:enable WordPress.DB
	}

	/**
	 * The page `large-tree` with 250 published children (ids consecutive), created unless it exists.
	 *
	 * @return int The page's id.
	 */
	function perfheadless_fixture_large_tree(): int {
		$found = get_page_by_path( 'large-tree' );
		if ( $found ) {
			return (int) $found->ID;
		}
		$parent = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Large tree',
				'post_name'   => 'large-tree',
				'post_status' => 'publish',
			)
		);
		for ( $i = 1; $i <= 250; $i++ ) {
			wp_insert_post(
				array(
					'post_type'   => 'page',
					'post_title'  => "Large child {$i}",
					'post_name'   => "c{$i}",
					'post_status' => 'publish',
					'post_parent' => $parent,
				)
			);
		}
		return (int) $parent;
	}

	/**
	 * Insert rows in batches of 500, clearing the table first so the count is exact.
	 *
	 * @param string   $table   Table name.
	 * @param string   $columns Column list.
	 * @param int      $total   Rows.
	 * @param callable $row     Builds the prepared values of row $i.
	 */
	function perfheadless_fixture_large_insert( string $table, string $columns, int $total, callable $row ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB -- our own table, seeded directly (SPEC §10).
		$wpdb->query( "DELETE FROM {$table}" );
		foreach ( array_chunk( range( 1, $total ), 500 ) as $chunk ) {
			$wpdb->query( "INSERT INTO {$table} ({$columns}) VALUES " . implode( ',', array_map( $row, $chunk ) ) );
		}
		// phpcs:enable WordPress.DB
	}

	/**
	 * One changes row: sent, so nothing is waiting to go out.
	 *
	 * @param int $i Row number.
	 */
	function perfheadless_fixture_large_change( int $i ): string {
		global $wpdb;
		return $wpdb->prepare( "(%s, 'save', 'post', %d, %s, '[]', 'sent')", gmdate( 'Y-m-d H:i:s', 1700000000 + $i ), $i, wp_json_encode( array( "/large-{$i}/" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * One redirects row.
	 *
	 * @param int $i Row number.
	 */
	function perfheadless_fixture_large_redirect( int $i ): string {
		global $wpdb;
		$source = "/old-{$i}";
		$dest   = "/new-{$i}/";
		return $wpdb->prepare( "(%s, %s, %s, %s, 1, 'auto', %d, %s)", md5( $source ), $source, $dest, Store::destination_hash( $dest ), $i, gmdate( 'Y-m-d H:i:s', 1700000000 + $i ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}
}

return perfheadless_fixture_headless_large();
