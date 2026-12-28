<?php
/**
 * Covers Lifecycle: the tables, activation, deactivation, uninstall and the multisite hooks (SPEC §9, §11, §14).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- schema checks on our own tables.

/**
 * The tables are real ones (the test suite's temporary tables don't show in SHOW TABLES), so each test drops
 * them and deletes our options when it ends.
 */
class LifecycleTest extends WP_UnitTestCase {

	/**
	 * Sites created by a multisite test, deleted in tear_down.
	 *
	 * @var int[]
	 */
	private array $sites = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->wipe();
	}

	public function tear_down() {
		foreach ( $this->sites as $site ) {
			wp_delete_site( $site );
		}
		$this->wipe();
		parent::tear_down();
	}

	public function test_activation_builds_the_redirect_list_only_when_there_are_rows() {
		Lifecycle::activate();
		$this->assertFalse( get_option( 'perfheadless_redirect_map' ) );

		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			$wpdb->prefix . 'perfheadless_redirects',
			array(
				'source_hash'      => md5( '/a' ),
				'source'           => '/a',
				'destination'      => '/b/',
				'destination_hash' => md5( '/b/' ),
				'permanent'        => 1,
				'origin'           => 'manual',
				'object_id'        => 0,
				'created'          => current_time( 'mysql', true ),
			)
		);
		Lifecycle::activate();
		$this->assertStringContainsString( '"count":1', (string) get_option( 'perfheadless_redirect_map' ) );
	}

	public function test_activation_creates_the_three_tables_with_their_columns_and_indexes() {
		Lifecycle::activate();

		$this->assertSame(
			array( 'id', 'created', 'reason', 'object_type', 'object_id', 'paths', 'tags', 'state', 'claimed', 'attempts', 'next_try', 'code', 'kind', 'detail', 'ms', 'sent' ),
			$this->columns( 'perfheadless_changes' )
		);
		$this->assertSame(
			array( 'id', 'source_hash', 'source', 'destination', 'destination_hash', 'permanent', 'origin', 'object_id', 'created' ),
			$this->columns( 'perfheadless_redirects' )
		);
		$this->assertSame( array( 'id', 'created', 'type', 'level', 'message', 'data' ), $this->columns( 'perfheadless_log' ) );

		$this->assertSame(
			array(
				'PRIMARY'        => 'id',
				'state_next_try' => 'state,next_try',
				'object_state'   => 'object_type,object_id,state',
				'created'        => 'created',
			),
			$this->indexes( 'perfheadless_changes' )
		);
		$this->assertSame(
			array(
				'PRIMARY'          => 'id',
				'source_hash'      => 'source_hash',
				'destination_hash' => 'destination_hash',
				'object_id'        => 'object_id',
				'created'          => 'created',
			),
			$this->indexes( 'perfheadless_redirects' )
		);
		$this->assertSame(
			array(
				'PRIMARY' => 'id',
				'created' => 'created',
			),
			$this->indexes( 'perfheadless_log' )
		);
		$this->assertSame( '1', get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertNull( Settings::state()['table_error'] );
	}

	public function test_activation_creates_an_autoloaded_settings_row_so_front_end_loads_never_query_for_it() {
		delete_option( Settings::OPTION );
		Lifecycle::activate();
		$this->assertIsArray( get_option( Settings::OPTION ) );
		$this->assertArrayHasKey( Settings::OPTION, wp_load_alloptions() );
	}

	public function test_activation_makes_no_request_and_schedules_nothing_and_is_repeatable() {
		$requests = 0;
		$spy      = static function ( $pre ) use ( &$requests ) {
			++$requests;
			return $pre;
		};
		add_filter( 'pre_http_request', $spy );

		Lifecycle::activate();
		$before = $this->columns( 'perfheadless_changes' );
		Lifecycle::activate();

		remove_filter( 'pre_http_request', $spy );
		$this->assertSame( 0, $requests );
		$this->assertSame( array( 'perfheadless_job_cleanup' ), $this->our_cron_hooks() );
		$this->assertSame( $before, $this->columns( 'perfheadless_changes' ) );
		$this->assertSame( '1', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_a_table_that_cannot_be_created_stores_the_error_and_no_version() {
		$break = static function ( $query ) {
			return str_contains( $query, 'CREATE TABLE' ) && str_contains( $query, 'perfheadless_log' )
				? str_replace( 'perfheadless_log (', 'perfheadless log (', $query )
				: $query;
		};
		add_filter( 'query', $break );

		Lifecycle::activate();

		remove_filter( 'query', $break );
		$this->assertFalse( get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertNotEmpty( Settings::state()['table_error'] );
		$this->assertFalse( $this->table_exists( 'perfheadless_log' ) );
	}

	public function test_ensure_creates_missing_tables_and_clears_the_error() {
		Settings::update_state( array( 'table_error' => 'old' ) );

		$this->assertTrue( Lifecycle::ensure() );
		$this->assertTrue( $this->table_exists( 'perfheadless_redirects' ) );
		$this->assertNull( Settings::state()['table_error'] );
	}

	public function test_upgrade_on_a_fresh_site_creates_no_table_and_stores_no_version() {
		$this->assertFalse( get_option( Lifecycle::VERSION_OPTION ) );

		Lifecycle::upgrade();

		foreach ( Lifecycle::TABLES as $name ) {
			$this->assertFalse( $this->table_exists( $name ), "$name should wait for ensure()" );
		}
		$this->assertFalse( get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_upgrade_on_a_current_site_changes_no_row_and_no_option() {
		Lifecycle::activate();
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			$wpdb->prefix . 'perfheadless_redirects',
			array(
				'source_hash'      => md5( '/a' ),
				'source'           => '/a',
				'destination'      => '/b/',
				'destination_hash' => md5( '/b/' ),
				'permanent'        => 1,
				'origin'           => 'manual',
				'object_id'        => 0,
				'created'          => current_time( 'mysql', true ),
			)
		);
		$wpdb->insert( // phpcs:ignore WordPress.DB
			$wpdb->prefix . 'perfheadless_changes',
			array(
				'created'     => current_time( 'mysql', true ),
				'reason'      => 'update',
				'object_type' => 'post',
				'object_id'   => 1,
				'paths'       => '["/a/"]',
				'state'       => 'queued',
			)
		);
		$wpdb->insert( // phpcs:ignore WordPress.DB
			$wpdb->prefix . 'perfheadless_log',
			array(
				'created' => current_time( 'mysql', true ),
				'type'    => 'send',
				'level'   => 'info',
				'message' => 'sent',
			)
		);
		update_option( 'perfheadless_path_rules', array( '/a/' ), false );

		$before = $this->snapshot();
		foreach ( $before as $rows ) {
			$this->assertCount( 1, $rows, 'each table must hold the row this test put there' );
		}
		$options_before = array(
			get_option( Settings::OPTION ),
			get_option( 'perfheadless_path_rules' ),
			get_option( Lifecycle::VERSION_OPTION ),
		);

		Lifecycle::upgrade();
		Lifecycle::upgrade();

		$this->assertSame( $before, $this->snapshot() );
		$this->assertSame(
			$options_before,
			array(
				get_option( Settings::OPTION ),
				get_option( 'perfheadless_path_rules' ),
				get_option( Lifecycle::VERSION_OPTION ),
			)
		);
		$this->assertSame( '1', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_upgrade_runs_on_admin_init() {
		$this->assertNotFalse( has_action( 'admin_init', array( Lifecycle::class, 'upgrade' ) ) );
	}

	public function test_deactivation_unschedules_our_events_and_keeps_everything_else() {
		Lifecycle::activate();
		update_option( 'perfheadless_secret', 'x', false );
		wp_schedule_event( time(), 'daily', 'perfheadless_job_cleanup' );
		wp_schedule_single_event( time() + 60, 'perfheadless_job_send', array( 1 ) );
		wp_schedule_single_event( time() + 60, 'someone_elses_hook' );

		Lifecycle::deactivate();

		$this->assertSame( array(), $this->our_cron_hooks() );
		$this->assertNotFalse( wp_next_scheduled( 'someone_elses_hook' ) );
		wp_clear_scheduled_hook( 'someone_elses_hook' );
		$this->assertTrue( $this->table_exists( 'perfheadless_changes' ) );
		$this->assertSame( 'x', get_option( 'perfheadless_secret' ) );
		$this->assertSame( '1', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_uninstall_removes_every_option_table_and_event() {
		$this->store_everything();

		Lifecycle::uninstall();

		$this->assertSame( array(), $this->our_options() );
		$this->assertSame( array(), $this->our_cron_hooks() );
		foreach ( Lifecycle::TABLES as $name ) {
			$this->assertFalse( $this->table_exists( $name ), $name );
		}
	}

	public function test_uninstall_with_keep_data_keeps_the_tables_and_still_deletes_the_secret() {
		$this->store_everything();
		update_option( Lifecycle::KEEP_DATA_OPTION, '1', false );

		Lifecycle::uninstall();

		foreach ( Lifecycle::TABLES as $name ) {
			$this->assertTrue( $this->table_exists( $name ), $name );
		}
		$this->assertFalse( get_option( 'perfheadless_secret' ) );
		$this->assertSame( array(), $this->our_options() );
	}

	public function test_uninstall_with_keep_data_deletes_the_path_rules() {
		update_option( 'perfheadless_path_rules', array( 'post' => array( 'paths' => array( '/x/' ) ) ), false );
		update_option( Lifecycle::KEEP_DATA_OPTION, '1', false );

		Lifecycle::uninstall();

		$this->assertFalse( get_option( 'perfheadless_path_rules' ) );
	}

	/**
	 * A new site gets its tables when it is created; deleting it drops them.
	 *
	 * @group multisite
	 */
	public function test_a_new_site_gets_its_tables_and_a_deleted_site_loses_them() {
		$this->skip_without_multisite();
		$this->network_activate();

		$site = $this->new_site();
		switch_to_blog( $site );
		$this->assertTrue( $this->table_exists( 'perfheadless_changes' ) );
		$this->assertSame( '1', get_option( Lifecycle::VERSION_OPTION ) );
		$prefix = $GLOBALS['wpdb']->prefix;
		restore_current_blog();

		wp_delete_site( $site );
		$this->sites = array();
		foreach ( Lifecycle::TABLES as $name ) {
			$this->assertFalse( $this->table_exists_named( $prefix . $name ), $name );
		}
	}

	/**
	 * A site that existed before network activation has no tables until ensure() runs on it.
	 *
	 * @group multisite
	 */
	public function test_a_site_from_before_activation_gets_its_tables_from_ensure() {
		$this->skip_without_multisite();
		$site = $this->new_site();
		$this->network_activate();

		switch_to_blog( $site );
		$this->assertFalse( $this->table_exists( 'perfheadless_changes' ) );
		$this->assertTrue( Lifecycle::ensure() );
		$this->assertTrue( $this->table_exists( 'perfheadless_changes' ) );
		restore_current_blog();
	}

	/**
	 * Network uninstall over three sites, and the skipped walk while the network is marked cleaned.
	 *
	 * @group multisite
	 */
	public function test_network_uninstall_cleans_every_site_and_skips_the_walk_once_cleaned() {
		$this->skip_without_multisite();
		$sites = array( get_current_blog_id(), $this->new_site(), $this->new_site() );
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			$this->store_everything();
			restore_current_blog();
		}

		update_site_option( Lifecycle::CLEANED_OPTION, 1 );
		Lifecycle::uninstall();
		$this->assertFalse( get_site_option( Lifecycle::CLEANED_OPTION ) );
		switch_to_blog( $sites[1] );
		$this->assertTrue( $this->table_exists( 'perfheadless_changes' ), 'the walk was skipped' );
		restore_current_blog();

		Lifecycle::uninstall();
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			$this->assertSame( array(), $this->our_options(), "site $site" );
			$this->assertFalse( $this->table_exists( 'perfheadless_log' ), "site $site" );
			restore_current_blog();
		}
	}

	/**
	 * Create the tables, every option (Keep data off) and an event on the current site.
	 */
	private function store_everything(): void {
		Lifecycle::activate();
		foreach ( Lifecycle::OPTIONS as $option ) {
			if ( false === get_option( $option ) ) {
				update_option( $option, Lifecycle::KEEP_DATA_OPTION === $option ? '0' : 'x', false );
			}
		}
		wp_schedule_event( time(), 'daily', 'perfheadless_job_cleanup' );
	}

	/**
	 * Cleanup over three sites, one keeping its data; then the network reads as cleaned.
	 *
	 * @group multisite
	 */
	public function test_cleanup_network_honours_keep_data_and_marks_the_network_cleaned() {
		$this->skip_without_multisite();
		$sites = array( get_current_blog_id(), $this->new_site(), $this->new_site() );
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			$this->store_everything();
			restore_current_blog();
		}
		switch_to_blog( $sites[1] );
		update_option( Lifecycle::KEEP_DATA_OPTION, '1', false );
		restore_current_blog();

		$result = ( new \Performant\HeadlessToolkit\Cli() )->run_cleanup( array(), array( 'network' => true ) );
		$this->assertSame( 0, $result['code'] );
		$this->assertTrue( (bool) get_site_option( Lifecycle::CLEANED_OPTION ) );
		foreach ( $sites as $i => $site ) {
			switch_to_blog( $site );
			$this->assertFalse( get_option( 'perfheadless_secret' ), "site $site" );
			$this->assertSame( 1 === $i, $this->table_exists( 'perfheadless_log' ), "site $site" );
			$this->assertFalse( Lifecycle::ensure(), "site $site" );
			restore_current_blog();
		}

		Lifecycle::activate();
		$this->assertFalse( get_site_option( Lifecycle::CLEANED_OPTION ) );
	}

	/**
	 * The walk reports each page and counts every site.
	 *
	 * @group multisite
	 */
	public function test_cleanup_network_counts_the_sites_and_reports_each_page() {
		$this->skip_without_multisite();
		$this->new_site();
		$pages  = array();
		$total  = count( get_sites( array( 'fields' => 'ids' ) ) );
		$record = static function ( int $first, int $last ) use ( &$pages ) {
			$pages[] = array( $first, $last );
		};
		$this->assertSame( $total, Lifecycle::cleanup_network( $record ) );
		$this->assertSame( array( array( 1, $total ) ), $pages );
	}

	/**
	 * A network one site longer than a page: the walk takes two pages, reports both and cleans every site.
	 *
	 * @group multisite
	 */
	public function test_cleanup_network_walks_a_second_page_and_cleans_every_site() {
		$this->skip_without_multisite();
		$page  = ( new \ReflectionClassConstant( Lifecycle::class, 'SITES_PER_PAGE' ) )->getValue();
		$total = $page + 1;
		$ids   = $this->all_site_ids();
		$count = count( $ids );
		while ( $count < $total ) {
			$this->new_site();
			$ids   = $this->all_site_ids();
			$count = count( $ids );
		}
		foreach ( $ids as $id ) {
			switch_to_blog( (int) $id );
			foreach ( Lifecycle::OPTIONS as $option ) {
				update_option( $option, Lifecycle::KEEP_DATA_OPTION === $option ? '0' : 'x', false );
			}
			restore_current_blog();
		}

		$pages  = array();
		$record = static function ( int $first, int $last ) use ( &$pages ) {
			$pages[] = array( $first, $last );
		};
		$this->assertSame( $total, Lifecycle::cleanup_network( $record ) );
		$this->assertSame( array( array( 1, $page ), array( $page + 1, $total ) ), $pages );
		foreach ( $ids as $id ) {
			switch_to_blog( (int) $id );
			$this->assertSame( array(), $this->our_options(), "site $id" );
			restore_current_blog();
		}
	}

	private function all_site_ids(): array {
		return get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
	}

	private function skip_without_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs in the multisite suite.' );
		}
	}

	private function network_activate(): void {
		$active = (array) get_site_option( 'active_sitewide_plugins', array() );
		$active[ plugin_basename( PERFHEADLESS_FILE ) ] = time();
		update_site_option( 'active_sitewide_plugins', $active );
		Lifecycle::activate();
	}

	private function new_site(): int {
		$site          = (int) self::factory()->blog->create();
		$this->sites[] = $site;
		return $site;
	}

	/**
	 * Drop our tables and delete our options on every site, and our network options.
	 */
	private function wipe(): void {
		global $wpdb;
		$ids = is_multisite() ? get_sites( array( 'fields' => 'ids' ) ) : array( get_current_blog_id() );
		foreach ( $ids as $id ) {
			if ( is_multisite() ) {
				switch_to_blog( (int) $id );
			}
			foreach ( Lifecycle::TABLES as $name ) {
				$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $name );
			}
			foreach ( array_merge( Lifecycle::OPTIONS, $this->our_options() ) as $option ) {
				delete_option( $option );
			}
			wp_clear_scheduled_hook( 'perfheadless_job_cleanup' );
			wp_clear_scheduled_hook( 'perfheadless_job_send', array( 1 ) );
			if ( is_multisite() ) {
				restore_current_blog();
			}
		}
		delete_site_option( Lifecycle::CLEANED_OPTION );
		delete_site_option( 'active_sitewide_plugins' );
	}

	/**
	 * Every row of our three tables on the current site, in id order.
	 *
	 * @return array<string, array>
	 */
	private function snapshot(): array {
		global $wpdb;
		$rows = array();
		foreach ( Lifecycle::TABLES as $name ) {
			$rows[ $name ] = $wpdb->get_results( 'SELECT * FROM ' . $wpdb->prefix . $name . ' ORDER BY id', ARRAY_A );
		}
		return $rows;
	}

	/**
	 * A table's column names, in order.
	 *
	 * @param string $name Table name without the prefix.
	 * @return string[]
	 */
	private function columns( string $name ): array {
		global $wpdb;
		return $wpdb->get_col( 'SHOW COLUMNS FROM ' . $wpdb->prefix . $name );
	}

	/**
	 * Each index's columns, comma-separated, keyed by index name.
	 *
	 * @param string $name Table name without the prefix.
	 * @return array<string, string>
	 */
	private function indexes( string $name ): array {
		global $wpdb;
		$found = array();
		foreach ( $wpdb->get_results( 'SHOW INDEX FROM ' . $wpdb->prefix . $name ) as $row ) {
			$found[ $row->Key_name ] = isset( $found[ $row->Key_name ] ) ? $found[ $row->Key_name ] . ',' . $row->Column_name : $row->Column_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
		return $found;
	}

	/**
	 * Whether one of our tables exists on the current site.
	 *
	 * @param string $name Table name without the prefix.
	 */
	private function table_exists( string $name ): bool {
		return $this->table_exists_named( $GLOBALS['wpdb']->prefix . $name );
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 */
	private function table_exists_named( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Our options on the current site, read from the database.
	 *
	 * @return string[]
	 */
	private function our_options(): array {
		global $wpdb;
		wp_cache_flush();
		return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", 'perfheadless\_%' ) );
	}

	/**
	 * Our WP-Cron hooks on the current site.
	 *
	 * @return string[]
	 */
	private function our_cron_hooks(): array {
		$hooks = array();
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( str_starts_with( (string) $hook, 'perfheadless_' ) ) {
					$hooks[] = $hook;
				}
			}
		}
		return $hooks;
	}

	public function test_reactivation_with_a_queued_change_also_schedules_the_send_job() {
		Lifecycle::activate();
		( new \Performant\HeadlessToolkit\Changes\Outbox() )->add_manual( array( '/' ), array(), false );
		Lifecycle::deactivate();
		$this->assertSame( array(), $this->our_cron_hooks() );

		Lifecycle::activate();

		$hooks = $this->our_cron_hooks();
		sort( $hooks );
		$this->assertSame( array( 'perfheadless_job_cleanup', 'perfheadless_job_send' ), $hooks );
	}

	public function test_deactivation_and_uninstall_leave_no_job_and_no_lock() {
		Lifecycle::activate();
		add_option( 'perfheadless_joblock_send', time(), '', false );
		Lifecycle::deactivate();
		$this->assertSame( array(), $this->our_cron_hooks() );
		$this->assertNotContains( 'perfheadless_joblock_send', $this->our_options() );

		Lifecycle::activate();
		add_option( 'perfheadless_joblock_send', time(), '', false );
		Lifecycle::uninstall();
		$this->assertSame( array(), $this->our_cron_hooks() );
		$this->assertSame( array(), $this->our_options() );
	}

	public function test_uninstall_deletes_our_action_scheduler_actions_logs_and_group_and_no_one_elses() {
		global $wpdb;
		$created = $this->action_scheduler_tables();
		$ours    = $this->as_group( 'perfheadless' );
		$theirs  = $this->as_group( 'someone_else' );
		$this->as_action( 'perfheadless_job_cleanup', 'canceled', $ours );
		$this->as_action( 'someone_else_hook', 'pending', $theirs );

		Lifecycle::uninstall();

		$groups = $wpdb->get_col( "SELECT slug FROM {$wpdb->prefix}actionscheduler_groups" );
		$hooks  = $wpdb->get_col( "SELECT hook FROM {$wpdb->prefix}actionscheduler_actions" );
		$logs   = $wpdb->get_col( "SELECT action_id FROM {$wpdb->prefix}actionscheduler_logs" );
		$this->drop_action_scheduler_tables( $created );

		$this->assertSame( array( 'someone_else' ), array_values( array_intersect( $groups, array( 'perfheadless', 'someone_else' ) ) ) );
		$this->assertSame( array( 'someone_else_hook' ), $hooks );
		$this->assertCount( 1, $logs );
	}

	public function test_uninstall_without_action_scheduler_tables_does_nothing_there() {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}actionscheduler_groups" );
		Lifecycle::uninstall();
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'actionscheduler_groups' ) ) );
	}

	/**
	 * Make the three Action Scheduler tables the cleanup touches, as far as it uses them, unless they exist.
	 *
	 * @return bool Whether this test made them.
	 */
	private function action_scheduler_tables(): bool {
		global $wpdb;
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'actionscheduler_groups' ) ) ) {
			return false;
		}
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}actionscheduler_groups ( group_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, slug VARCHAR(255) NOT NULL )" );
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}actionscheduler_actions ( action_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, hook VARCHAR(191) NOT NULL, status VARCHAR(20) NOT NULL, group_id BIGINT UNSIGNED NOT NULL DEFAULT 0 )" );
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}actionscheduler_logs ( log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, action_id BIGINT UNSIGNED NOT NULL, message TEXT NOT NULL )" );
		return true;
	}

	/**
	 * Drop the tables action_scheduler_tables() made; delete the rows of the real ones.
	 *
	 * @param bool $created Whether this test made them.
	 */
	private function drop_action_scheduler_tables( bool $created ): void {
		global $wpdb;
		foreach ( array( 'groups', 'actions', 'logs' ) as $name ) {
			if ( $created ) {
				$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}actionscheduler_{$name}" );
			}
		}
		if ( ! $created ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}actionscheduler_groups WHERE slug = 'someone_else'" );
			$wpdb->query( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE hook = 'someone_else_hook'" );
		}
	}

	/**
	 * Insert a group.
	 *
	 * @param string $slug Group slug.
	 */
	private function as_group( string $slug ): int {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'actionscheduler_groups', array( 'slug' => $slug ) );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Insert an action and one log line for it.
	 *
	 * @param string $hook   Hook.
	 * @param string $status Status.
	 * @param int    $group  Group id.
	 */
	private function as_action( string $hook, string $status, int $group ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'actionscheduler_actions',
			array(
				'hook'     => $hook,
				'status'   => $status,
				'group_id' => $group,
			)
		);
		$id = (int) $wpdb->insert_id;
		$wpdb->insert(
			$wpdb->prefix . 'actionscheduler_logs',
			array(
				'action_id' => $id,
				'message'   => 'x',
			)
		);
		return $id;
	}
}
