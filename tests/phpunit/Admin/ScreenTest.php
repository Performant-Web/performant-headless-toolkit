<?php
/**
 * Covers Admin\Screen: nonce and capability, refused addresses, no secret in the page, script scope (SPEC F1, F6).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Admin;

use Performant\HeadlessToolkit\Admin\Screen;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Tests\Lab;
use Performant\HeadlessToolkit\Tests\LabTestCase;

// phpcs:disable WordPress.Security.NonceVerification, WordPress.NamingConventions.PrefixAllGlobals -- tests post forms by hand.

/**
 * Drives the screen the way a form post does.
 */
class ScreenTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	/**
	 * Set once a case may have created the real plugin tables; tear_down() then drops them, even when the case failed half way.
	 *
	 * @var bool
	 */
	private bool $tables_may_exist = false;

	public function set_up() {
		parent::set_up();
		// WordPress's test case adds these, which would make CREATE TABLE temporary; SHOW TABLES then cannot see the tables. The real tables are dropped in tear_down().
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
		delete_option( Lifecycle::KEEP_DATA_OPTION );
		update_option( 'permalink_structure', '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_POST = array();
		if ( $this->tables_may_exist ) {
			$this->drop_tables();
		}
		parent::tear_down();
	}

	private function post( array $fields, bool $nonce = true ): Screen {
		$this->tables_may_exist = true;

		$action = $fields['perfheadless_action'];
		$_POST  = $fields;
		if ( $nonce ) {
			$_POST['_wpnonce'] = wp_create_nonce( $action );
			$_REQUEST          = $_POST;
		}
		$screen = new Screen();
		$screen->load();

		return $screen;
	}

	private function html( Screen $screen ): string {
		ob_start();
		$screen->render();

		return (string) ob_get_clean();
	}

	private function save_fields( string $url = '' ): array {
		return array(
			'perfheadless_action' => 'perfheadless_save',
			'frontend_url'        => '' === $url ? Lab::url() : $url,
			'secret'              => self::SECRET,
			'revalidate_route'    => '/api/revalidate',
			'preview_route'       => '/api/draft',
		);
	}

	public function test_a_save_without_a_valid_nonce_changes_nothing(): void {
		$this->expectException( \WPDieException::class );
		try {
			$this->post( $this->save_fields(), false );
		} finally {
			$this->assertSame( '', Settings::get()['frontend_url'] );
		}
	}

	private function keep_fields(): array {
		return array(
			'perfheadless_action' => 'perfheadless_keep_data',
			'keep_data'           => '1',
		);
	}

	private function autoload( string $option ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading the options table's own column.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM $wpdb->options WHERE option_name = %s", $option ) );
	}

	public function test_every_tab_has_the_foot(): void {
		foreach ( array( 'connection', 'activity', 'redirects' ) as $tab ) {
			$_GET['tab'] = $tab;
			$html        = $this->html( new Screen() );
			$this->assertStringContainsString( 'name="keep_data"', $html, $tab );
			$this->assertStringContainsString( 'id="perfheadless-diagnostics"', $html, $tab );
			$this->assertStringContainsString( 'Copy diagnostics', $html, $tab );
		}
		unset( $_GET['tab'] );
	}

	public function test_keep_data_is_saved_with_autoload_off_and_cleared(): void {
		$screen = $this->post(
			array(
				'perfheadless_action' => 'perfheadless_keep_data',
				'keep_data'           => '1',
				'tab'                 => 'redirects',
			)
		);
		$this->assertTrue( (bool) get_option( Lifecycle::KEEP_DATA_OPTION ) );
		$this->assertContains( $this->autoload( Lifecycle::KEEP_DATA_OPTION ), array( 'no', 'off' ) );
		$this->assertStringContainsString( 'Saved.', $this->html( $screen ) );

		$this->post( array( 'perfheadless_action' => 'perfheadless_keep_data' ) );
		$this->assertFalse( (bool) get_option( Lifecycle::KEEP_DATA_OPTION ) );
	}

	public function test_keep_data_with_a_bad_nonce_or_a_subscriber_changes_nothing(): void {
		try {
			$this->post( $this->keep_fields(), false );
		} catch ( \WPDieException $e ) {
			unset( $e );
		}
		$this->assertFalse( get_option( Lifecycle::KEEP_DATA_OPTION ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->expectException( \WPDieException::class );
		try {
			$this->post( $this->keep_fields() );
		} finally {
			$this->assertFalse( get_option( Lifecycle::KEEP_DATA_OPTION ) );
		}
	}

	public function test_a_subscriber_cannot_save(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->expectException( \WPDieException::class );
		try {
			$this->post( $this->save_fields() );
		} finally {
			$this->assertSame( '', Settings::get()['frontend_url'] );
		}
	}

	public function test_a_refused_address_shows_its_message_and_stores_nothing(): void {
		$screen = $this->post( $this->save_fields( 'http://203.0.113.10' ) );
		$html   = $this->html( $screen );

		$this->assertStringContainsString( 'Use an https address', $html );
		$this->assertStringContainsString( 'aria-describedby="perfheadless-frontend_url-error"', $html );
		$this->assertStringContainsString( 'value="http://203.0.113.10"', $html );
		$this->assertStringNotContainsString( self::SECRET, $html );
		$this->assertSame( '', Settings::get()['frontend_url'] );
		$this->assertFalse( ( new Secret() )->exists() );
	}

	public function test_a_good_save_never_puts_the_secret_in_the_page(): void {
		$screen = $this->post( $this->save_fields() );
		$html   = $this->html( $screen );

		$this->assertStringContainsString( 'Settings saved.', $html );
		$this->assertStringContainsString( 'A secret is saved', $html );
		$this->assertStringContainsString( 'Replace the secret', $html );
		$this->assertStringNotContainsString( self::SECRET, $html );
		$this->assertStringContainsString( 'Test connection', $html );
	}

	public function test_disconnect_deletes_the_secret_and_the_address(): void {
		$this->post( $this->save_fields() );
		$screen = $this->post( array( 'perfheadless_action' => 'perfheadless_disconnect' ) );

		$this->assertStringContainsString( 'Disconnected. The secret and the address were deleted.', $this->html( $screen ) );
		$this->assertSame( '', Settings::get()['frontend_url'] );
	}

	public function test_the_script_loads_on_our_screen_only(): void {
		$screen = new Screen();
		$screen->add_menu();
		$hook = get_plugin_page_hookname( Screen::SLUG, 'tools.php' );

		$screen->enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( 'perfheadless-connection', 'enqueued' ) );
		$screen->enqueue( $hook );
		$this->assertTrue( wp_script_is( 'perfheadless-connection', 'enqueued' ) );
	}

	private function seed_rows( int $n, string $state = 'sent', array $extra = array() ): array {
		global $wpdb;
		$this->tables_may_exist = true;
		Lifecycle::ensure();
		$ids = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the changes table.
				$wpdb->prefix . 'perfheadless_changes',
				array_merge(
					array(
						'created'     => gmdate( 'Y-m-d H:i:s' ),
						'reason'      => 'update',
						'object_type' => 'post',
						'object_id'   => 900000 + $i,
						'paths'       => '["/a/"]',
						'tags'        => '[]',
						'state'       => $state,
					),
					$extra
				)
			);
			$ids[] = (int) $wpdb->insert_id;
		}
		return $ids;
	}

	/**
	 * Empty the plugin tables now, for a clean start in the middle of a case.
	 */
	private function drop_rows(): void {
		$this->tables_may_exist = true;
		$this->drop_tables();
	}

	/**
	 * Remove the real plugin tables and the version option. Runs from tear_down() too, so a failing case leaves nothing behind.
	 */
	private function drop_tables(): void {
		global $wpdb;
		// Delete the option first: the DROP TABLE statements below commit the test's transaction, so a later ROLLBACK cannot undo the delete.
		delete_option( Lifecycle::VERSION_OPTION );
		// The query filters turn DROP TABLE into DROP TEMPORARY TABLE; they must go before the real tables are dropped. Real tables, not the suite's temporary ones: Lifecycle::ensure() checks SHOW TABLES.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $name ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
		}
	}

	private function connect( bool $refresh = true ): void {
		$fields = $this->save_fields();
		if ( $refresh ) {
			$fields['refresh_on'] = '1';
		}
		$this->post( $fields );
		$_POST    = array();
		$_REQUEST = array();
	}

	private function activity( string $state = '' ): string {
		$_GET = array( 'tab' => 'activity' ) + ( '' === $state ? array() : array( 'state' => $state ) );
		$html = $this->html( new Screen() );
		$_GET = array();
		return $html;
	}

	public function test_the_secret_hint_is_plain_text(): void {
		$this->tables_may_exist = true;
		Lifecycle::ensure();
		$_GET = array( 'tab' => 'connection' );
		$html = $this->html( new Screen() );
		$_GET = array();
		$this->assertStringContainsString( 'Generate one, or run openssl rand -hex 32, and put', $html );
		$this->assertStringNotContainsString( '`openssl', $html ); // The frontend code examples on this page use backticks too.
	}

	public function test_activity_renders_fifty_rows_and_page_links_and_titles(): void {
		$this->drop_rows();
		$this->connect();
		$post = self::factory()->post->create( array( 'post_title' => 'Hello there' ) );
		$this->seed_rows( 50 );
		$this->seed_rows( 1, 'sent', array( 'object_id' => $post ) );
		$html = $this->activity();

		$this->assertSame( 50, substr_count( $html, '<tr><td class="column-when column-primary"' ) );
		$this->assertStringContainsString( 'Hello there', $html );
		$this->assertStringContainsString( 'paged=2', $html );
	}

	public function test_activity_cells_are_labelled_for_narrow_screens(): void {
		$this->drop_rows();
		$this->connect();
		$this->seed_rows( 2 );
		$this->assert_list_table_labels( $this->activity(), 2 );
	}

	public function test_the_path_field_fits_the_screen(): void {
		$this->drop_rows();
		$this->connect();
		$this->assertMatchesRegularExpression( '/<input type="text" id="perfheadless-path"[^>]*style="max-inline-size:100%"/', $this->activity() );
	}

	public function test_a_deleted_post_shows_its_id(): void {
		$this->drop_rows();
		$this->connect();
		$this->seed_rows( 1 );
		$this->assertStringContainsString( '(deleted) #900000', $this->activity() );
	}

	public function test_a_trashed_post_shows_its_title(): void {
		$this->drop_rows();
		$this->connect();
		$post = self::factory()->post->create(
			array(
				'post_title'  => 'Trashed title',
				'post_status' => 'trash',
			)
		);
		$this->seed_rows( 1, 'sent', array( 'object_id' => $post ) );
		$html = $this->activity();

		$this->assertStringContainsString( 'Trashed title', $html );
		$this->assertStringNotContainsString( '(deleted)', $html );
	}

	public function test_a_post_of_a_type_excluded_from_search_shows_its_title(): void {
		$type = 'perfheadless_hidden';
		register_post_type(
			$type,
			array(
				'public'              => true,
				'exclude_from_search' => true,
			)
		);
		try {
			$this->drop_rows();
			$this->connect();
			$post = self::factory()->post->create(
				array(
					'post_type'  => $type,
					'post_title' => 'Hidden type title',
				)
			);
			$this->seed_rows( 1, 'sent', array( 'object_id' => $post ) );
			$html = $this->activity();

			$this->assertStringContainsString( 'Hidden type title', $html );
			$this->assertStringNotContainsString( '(deleted)', $html );
		} finally {
			unregister_post_type( $type );
		}
	}

	public function test_the_empty_states(): void {
		$this->drop_rows();
		$this->connect( false );
		$off = 'Refresh is off. Switch on';
		$this->assertStringContainsString( $off, $this->activity() );
		$this->seed_rows( 1 );
		$this->assertStringContainsString( $off, $this->activity() );
		$this->drop_rows();

		$this->connect();
		$this->assertStringNotContainsString( $off, $this->activity() );
		$this->assertStringContainsString( 'No changes sent yet. Publish or update a page and it appears here.', $this->activity() );
		$this->seed_rows( 1 );
		$this->assertStringContainsString( 'No changes in this state.', $this->activity( 'failed' ) );
	}

	public function test_it_opens_on_activity_when_connected_and_on_connection_otherwise(): void {
		$this->drop_rows();
		$this->assertStringContainsString( 'Frontend address', $this->html( new Screen() ) );
		$this->connect();
		$html = $this->html( new Screen() );
		$this->assertStringContainsString( 'subsubsub', $html );
		$this->assertStringNotContainsString( 'Frontend address', $html );
	}

	public function test_the_tab_makes_eight_queries_or_fewer(): void {
		global $wpdb;
		$this->drop_rows();
		$this->connect();
		$this->seed_rows( 51 );
		$_GET   = array( 'tab' => 'activity' );
		$screen = new Screen();
		// WordPress's own reads (the theme, the network's plugins; it loads the latter on every request) are not ours to count (SPEC §10).
		wp_get_theme()->get( 'Name' );
		get_site_option( 'active_sitewide_plugins' );
		$before = $wpdb->num_queries;
		$this->html( $screen );
		$used = $wpdb->num_queries - $before;
		$_GET = array();
		$this->assertLessThanOrEqual( 8, $used );
	}

	public function test_a_cleaned_network_shows_one_line_and_no_tabs(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs in the multisite suite.' );
		}
		update_site_option( Lifecycle::CLEANED_OPTION, 1 );
		$html = $this->html( new Screen() );
		delete_site_option( Lifecycle::CLEANED_OPTION );
		$this->assertStringContainsString( 'data was removed from this network.', $html );
		$this->assertStringNotContainsString( 'nav-tab', $html );
	}
}
