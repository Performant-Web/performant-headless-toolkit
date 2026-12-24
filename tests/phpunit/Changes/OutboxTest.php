<?php
/**
 * Covers Outbox: storing, merging, collapsing, claiming, the retry schedule (SPEC F3).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Changes;

use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Lifecycle;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the changes table.

/**
 * Covers the Outbox class, with a movable clock.
 */
class OutboxTest extends WP_UnitTestCase {

	/**
	 * The movable clock.
	 *
	 * @var int
	 */
	private int $now = 1800000000;

	/**
	 * The changes table.
	 *
	 * @var string
	 */
	private string $table = '';

	public function set_up() {
		parent::set_up();
		global $wpdb;
		// Real tables, not the suite's temporary ones: Lifecycle::ensure() checks SHOW TABLES.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->table = $wpdb->prefix . 'perfheadless_changes';
		$this->drop_tables();
		Lifecycle::ensure();
	}

	public function tear_down() {
		$this->drop_tables();
		parent::tear_down();
	}

	private function drop_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $name );
		}
		delete_option( Lifecycle::VERSION_OPTION );
	}

	private function outbox(): Outbox {
		return new Outbox( fn() => $this->now );
	}

	private function change( int $id, array $paths = array( '/a' ), array $tags = array(), string $reason = 'save' ): array {
		return array(
			'reason'      => $reason,
			'object_type' => 'post',
			'object_id'   => $id,
			'paths'       => $paths,
			'tags'        => $tags,
		);
	}

	private function rows(): array {
		global $wpdb;
		return $wpdb->get_results( "SELECT * FROM {$this->table} ORDER BY id", ARRAY_A );
	}

	private function seed( string $state, int $n = 1, array $extra = array() ): array {
		global $wpdb;
		$ids = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$wpdb->insert(
				$this->table,
				array_merge(
					array(
						'created'     => gmdate( 'Y-m-d H:i:s', $this->now ),
						'reason'      => 'save',
						'object_type' => 'post',
						'object_id'   => 1000 + $i,
						'paths'       => '[]',
						'tags'        => '[]',
						'state'       => $state,
					),
					$extra
				)
			);
			$ids[] = $wpdb->insert_id;
		}
		return $ids;
	}

	private function ts( int $secs ): string {
		return gmdate( 'Y-m-d H:i:s', $this->now + $secs );
	}

	public function test_write_then_merge_newest_first_and_sending_is_not_merged() {
		$o = $this->outbox();
		$this->assertSame( 1, $o->write( array( $this->change( 123, array( '/old' ), array( 't1' ) ) ) ) );
		$this->assertSame( 'queued', $this->rows()[0]['state'] );

		$o->write( array( $this->change( 123, array( '/new' ), array( 't2' ), 'trash' ) ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( array( '/new', '/old' ), json_decode( $rows[0]['paths'] ) );
		$this->assertSame( array( 't2', 't1' ), json_decode( $rows[0]['tags'] ) );
		$this->assertSame( 'trash', $rows[0]['reason'] );

		global $wpdb;
		$wpdb->update( $this->table, array( 'state' => 'sending' ), array( 'id' => $rows[0]['id'] ) );
		$o->write( array( $this->change( 123 ) ) );
		$this->assertCount( 2, $this->rows() );
	}

	public function test_unsent_all_swallows_new_changes() {
		$all = array(
			'reason'      => 'all',
			'object_type' => 'none',
		);
		$this->seed( 'queued', 1, $all );
		$this->assertSame( 0, $this->outbox()->write( array( $this->change( 5 ) ) ) );
		$this->assertCount( 1, $this->rows() );
	}

	public function test_more_than_500_unsent_collapse_into_one_all() {
		$this->seed( 'waiting', 500 );
		$o = $this->outbox();
		$o->write( array( $this->change( 99999 ) ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'all', $rows[0]['reason'] );
		$this->assertSame( '["\/"]', $rows[0]['paths'] );
		$this->assertSame( '[]', $rows[0]['tags'] );
		$this->assertSame( 'queued', $rows[0]['state'] );
		$this->assertSame( 'Replaced 501 waiting changes', $rows[0]['detail'] );
		$this->assertSame( 0, $o->write( array( $this->change( 7 ) ) ) );
	}

	public function test_manual_all_keeps_finished_rows_and_the_cap_trims_oldest_finished() {
		$this->seed( 'sent' );
		$this->seed( 'failed' );
		$this->seed( 'queued', 2 );
		$id = $this->outbox()->add_manual( array(), array(), true );
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( array( 'sent', 'failed', 'queued' ), array_column( $this->rows(), 'state' ) );

		global $wpdb;
		$wpdb->query( "DELETE FROM {$this->table}" );
		$this->seed( 'sent', 12 );
		$first_ids = array_column( $this->rows(), 'id' );
		add_filter( 'perfheadless_max_rows', fn() => 10 );
		$this->outbox()->write( array( $this->change( 1 ) ) );
		$rows = $this->rows();
		$this->assertCount( 10, $rows );
		$this->assertNotContains( $first_ids[0], array_column( $rows, 'id' ) );
		$this->assertSame( 'queued', end( $rows )['state'] );
	}

	public function test_claim_limits_stale_sending_and_future_waiting() {
		$paths = fn( int $from ) => wp_json_encode( array_map( fn( $i ) => "/p{$i}", range( $from, $from + 39 ) ) );
		$ids   = array();
		foreach ( array( 0, 40, 80 ) as $from ) {
			$extra = array(
				'paths'     => $paths( $from ),
				'object_id' => $from + 1,
			);
			$ids   = array_merge( $ids, $this->seed( 'queued', 1, $extra ) );
		}
		$o     = $this->outbox();
		$taken = $o->claim();
		$this->assertSame( array( $ids[0], $ids[1] ), array_map( 'intval', array_column( $taken, 'id' ) ) );
		$this->assertCount( 40, $taken[0]['paths'] );
		$this->assertSame( 'queued', $this->rows()[2]['state'] );

		global $wpdb;
		$wpdb->query( "DELETE FROM {$this->table}" );
		$big = $this->seed( 'queued', 1, array( 'paths' => wp_json_encode( array_map( fn( $i ) => "/x{$i}", range( 1, 25 ) ) ) ) );
		$this->assertCount( 1, $o->claim( 10, 10 ) );

		$wpdb->query( "DELETE FROM {$this->table}" );
		$stale = $this->seed( 'sending', 1, array( 'claimed' => $this->ts( -121 ) ) );
		$extra = array(
			'claimed'   => $this->ts( -119 ),
			'object_id' => 2,
		);
		$fresh = $this->seed( 'sending', 1, $extra );
		$extra = array(
			'next_try'  => $this->ts( 10 ),
			'object_id' => 3,
		);
		$later = $this->seed( 'waiting', 1, $extra );
		$got   = array_map( 'intval', array_column( $o->claim(), 'id' ) );
		$this->assertSame( $stale, $got );
		$this->assertNotContains( $fresh[0], $got );
		$this->assertNotContains( $later[0], $got );
	}

	public function test_retry_schedule_then_failed_then_retry_and_ok() {
		$o      = $this->outbox();
		$id     = $this->seed( 'queued' )[0];
		$expect = array( array( 0, 60 ), array( 1, 300 ), array( 2, 1800 ), array( 3, 7200 ) );
		foreach ( $expect as $step ) {
			$this->assertCount( 1, $o->claim() );
			$o->record( array( $id ), 'retryable', 503, 'busy', 12 );
			$row = $this->rows()[0];
			$this->assertSame( 'waiting', $row['state'] );
			$this->assertSame( $step[0], (int) $row['attempts'] );
			$this->assertSame( $this->ts( $step[1] ), $row['next_try'] );
			$this->now = (int) strtotime( $row['next_try'] . ' UTC' );
		}
		$this->assertCount( 1, $o->claim() );
		$o->record( array( $id ), 'retryable', 503, 'busy', 12 );
		$row = $this->rows()[0];
		$this->assertSame( 'failed', $row['state'] );
		$this->assertSame( 4, (int) $row['attempts'] );
		$this->assertSame( 'retryable', $row['kind'] );

		$this->assertSame( 1, $o->retry( array( $id ) ) );
		$row = $this->rows()[0];
		$this->assertSame( array( 'queued', 0, null ), array( $row['state'], (int) $row['attempts'], $row['next_try'] ) );

		$o->claim();
		$o->record( array( $id ), 'ok', 200, '', 30 );
		$row = $this->rows()[0];
		$this->assertSame( array( 'sent', '200', '30' ), array( $row['state'], $row['code'], $row['ms'] ) );
	}

	public function test_a_refusal_fails_the_change_and_counts_report_every_state() {
		$o  = $this->outbox();
		$id = $this->seed( 'queued' )[0];
		$o->claim();
		$o->record( array( $id ), 'refused', 401, str_repeat( 'x', 300 ), 5 );
		$row = $this->rows()[0];
		$this->assertSame( 'failed', $row['state'] );
		$this->assertSame( 255, strlen( $row['detail'] ) );
		$counts = $o->counts();
		$this->assertSame( 1, $counts['failed'] );
		$this->assertSame( 0, $counts['queued'] );
		$this->assertFalse( $o->has_unsent() );
	}

	public function test_a_change_for_one_object_costs_at_most_three_queries() {
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->outbox()->write( array( $this->change( 321 ) ) );
		$this->assertLessThanOrEqual( 3, $wpdb->num_queries - $before );
	}

	public function test_delete_finished_before_takes_old_finished_rows_up_to_the_limit() {
		global $wpdb;
		foreach ( array( 'sent', 'sent', 'sent', 'queued' ) as $state ) {
			$wpdb->insert(
				$this->table,
				array(
					'created'     => '2020-01-01 00:00:00',
					'reason'      => 'save',
					'object_type' => 'post',
					'paths'       => '[]',
					'tags'        => '[]',
					'state'       => $state,
				)
			);
		}

		$this->assertSame( 2, $this->outbox()->delete_finished_before( '2021-01-01 00:00:00', 2 ) );
		$this->assertSame( 1, $this->outbox()->delete_finished_before( '2021-01-01 00:00:00', 1000 ) );
		$this->assertSame( 0, $this->outbox()->delete_finished_before( '2021-01-01 00:00:00', 1000 ) );
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table} WHERE state = 'queued'" ) );
	}

	public function test_page_is_newest_by_id_first_with_the_total_and_pages_of_fifty() {
		$ids = $this->seed( 'sent', 51 );
		$o   = $this->outbox();

		$one = $o->page( null, 1 );
		$this->assertCount( 50, $one['rows'] );
		$this->assertSame( 51, $one['total'] );
		$this->assertSame( (string) $ids[50], (string) $one['rows'][0]['id'] );

		$two = $o->page( null, 2 );
		$this->assertCount( 1, $two['rows'] );
		$this->assertSame( (string) $ids[0], (string) $two['rows'][0]['id'] );
		$this->assertSame( 2, $o->page( null, 9 )['page'] );
	}

	public function test_page_filters_by_state_and_treats_an_unknown_state_as_all() {
		$this->seed( 'sent', 2 );
		$this->seed( 'failed', 1, array( 'paths' => '["/a"]' ) );
		$o = $this->outbox();

		$failed = $o->page( 'failed', 1 );
		$this->assertSame( 1, $failed['total'] );
		$this->assertSame( 'failed', $failed['rows'][0]['state'] );
		$this->assertSame( array( '/a' ), $failed['rows'][0]['paths'] );
		$this->assertSame( 3, $o->page( 'bogus', 1 )['total'] );
	}

	public function test_latest_waiting_detail_is_the_newest_waiting_rows_and_null_with_none() {
		$o = $this->outbox();
		$this->assertNull( $o->latest_waiting_detail() );
		$this->seed( 'waiting', 1, array( 'detail' => 'HTTP 502' ) );
		$this->seed( 'waiting', 1, array( 'detail' => 'HTTP 503' ) );
		$this->seed( 'failed', 1, array( 'detail' => 'HTTP 401' ) );
		$this->assertSame( 'HTTP 503', $o->latest_waiting_detail() );
	}

	public function test_claim_with_only_id_takes_just_that_change() {
		$ids   = array_merge( $this->seed( 'queued' ), $this->seed( 'queued' ) );
		$taken = $this->outbox()->claim( 100, 100, $ids[1] );
		$this->assertSame( array( $ids[1] ), array_map( 'intval', array_column( $taken, 'id' ) ) );
		$this->assertSame( array( 'queued', 'sending' ), array_column( $this->rows(), 'state' ) );
	}

	public function test_waiting_now_makes_every_waiting_row_due_and_leaves_other_states_alone() {
		$due    = $this->seed( 'waiting', 1, array( 'next_try' => $this->ts( -10 ) ) )[0];
		$future = $this->seed(
			'waiting',
			1,
			array(
				'next_try'  => $this->ts( 600 ),
				'object_id' => 2,
			)
		)[0];
		$queued = $this->seed( 'queued' )[0];
		$this->assertSame( 2, $this->outbox()->waiting_now() );
		$next = array_column( $this->rows(), 'next_try', 'id' );
		$this->assertSame( $this->ts( 0 ), $next[ $due ] );
		$this->assertSame( $this->ts( 0 ), $next[ $future ] );
		$this->assertNull( $next[ $queued ] );
		$this->assertSame( 'queued', $this->rows()[2]['state'] );
	}
}
