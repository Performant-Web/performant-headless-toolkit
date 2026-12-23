<?php
/**
 * Covers CleanupJob (SPEC §9 "Tables").
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Jobs;

use Performant\HeadlessToolkit\Jobs\CleanupJob;
use Performant\HeadlessToolkit\Lifecycle;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the changes table.

/**
 * Covers the CleanupJob class.
 */
class CleanupJobTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::ensure();
		$this->table_query( 'DELETE FROM %s' );
	}

	public function tear_down() {
		$this->table_query( 'DELETE FROM %s' );
		parent::tear_down();
	}

	private function table_query( string $sql ) {
		global $wpdb;
		return $wpdb->query( sprintf( $sql, $wpdb->prefix . 'perfheadless_changes' ) );
	}

	private function row( string $state, int $days ): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'perfheadless_changes',
			array(
				'created'     => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS - 60 ),
				'reason'      => 'save',
				'object_type' => 'post',
				'object_id'   => 1,
				'paths'       => '["/"]',
				'tags'        => '[]',
				'state'       => $state,
				'attempts'    => 0,
			)
		);
	}

	public function test_only_old_finished_rows_are_deleted() {
		global $wpdb;
		foreach ( array( 'sent', 'failed', 'cancelled', 'queued', 'waiting' ) as $state ) {
			$this->row( $state, 31 );
		}
		$this->row( 'sent', 29 );

		( new CleanupJob() )->run( time() + 20 );

		$left = $wpdb->get_col( 'SELECT state FROM ' . $wpdb->prefix . 'perfheadless_changes ORDER BY id' );
		$this->assertSame( array( 'queued', 'waiting', 'sent' ), $left );
	}

	public function test_deletes_come_in_slices_of_at_most_1000() {
		global $wpdb;
		for ( $i = 0; $i < 2500; $i++ ) {
			$this->row( 'sent', 40 );
		}
		$deletes = array();
		$spy     = static function ( $query ) use ( &$deletes ) {
			if ( str_starts_with( $query, 'DELETE FROM' ) ) {
				$deletes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $spy );

		( new CleanupJob() )->run( time() + 20 );

		remove_filter( 'query', $spy );
		$this->assertCount( 3, $deletes );
		foreach ( $deletes as $sql ) {
			$this->assertStringContainsString( 'LIMIT 1000', $sql );
		}
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'perfheadless_changes' ) );
	}
}
