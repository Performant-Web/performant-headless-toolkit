<?php
/**
 * Covers Core\Events: write, trim and read of the event log (SPEC §9; CORE C6).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Core;

use Performant\HeadlessToolkit\Core\Events;
use Performant\HeadlessToolkit\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Events::record(), failure() and latest().
 */
class EventsTest extends WP_UnitTestCase {

	public function tear_down() {
		Lifecycle::activate();
		parent::tear_down();
	}

	public function set_up() {
		parent::set_up();
		global $wpdb;
		// The log table is a real one here: dbDelta() cannot make a temporary table.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::activate();
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'perfheadless_log' ) ); // phpcs:ignore
	}

	public function test_a_recorded_row_comes_back() {
		Events::record( 'test', array( 'a' => 1 ), 'info', 'Hello' );
		$row = Events::latest( 1 )[0];
		$this->assertSame( 'test', $row['type'] );
		$this->assertSame( 'info', $row['level'] );
		$this->assertSame( 'Hello', $row['message'] );
		$this->assertSame( array( 'a' => 1 ), $row['data'] );
	}

	public function test_failure_uses_the_failure_level() {
		Events::failure( 'test', 'Bad' );
		$this->assertSame( 'failure', Events::latest( 1 )[0]['level'] );
	}

	public function test_only_the_newest_thousand_remain() {
		for ( $i = 1; $i <= 1005; $i++ ) {
			Events::record( 'test', array( 'i' => $i ) );
		}
		$rows = Events::latest( 2000 );
		$this->assertCount( 1000, $rows );
		$this->assertSame( 1005, $rows[0]['data']['i'] );
		$this->assertSame( 6, $rows[999]['data']['i'] );
	}

	public function test_a_row_older_than_thirty_days_goes_on_the_next_write() {
		global $wpdb;
		Events::record( 'old' );
		$wpdb->update( Lifecycle::table( 'perfheadless_log' ), array( 'created' => gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ) ), array( 'type' => 'old' ) ); // phpcs:ignore
		Events::record( 'new' );
		$rows = Events::latest( 10 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'new', $rows[0]['type'] );
	}

	public function test_a_missing_table_is_silent() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Lifecycle::table( 'perfheadless_log' ) ); // phpcs:ignore
		update_option( Lifecycle::VERSION_OPTION, '1' );
		Events::record( 'test' );
		Events::failure( 'test', 'x' );
		$this->assertSame( array(), Events::latest( 5 ) );
	}
}
