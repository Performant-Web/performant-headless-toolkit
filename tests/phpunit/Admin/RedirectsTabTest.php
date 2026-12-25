<?php
/**
 * Covers Admin\RedirectsTab: the list, search, add, delete, the address and the budget (SPEC F4, F6, §10).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Admin;

use Performant\HeadlessToolkit\Admin\Screen;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Redirects\Store;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Tests\Lab;
use Performant\HeadlessToolkit\Tests\LabTestCase;

// phpcs:disable WordPress.Security.NonceVerification, WordPress.NamingConventions.PrefixAllGlobals, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tests post forms by hand and seed our own table.

/**
 * Drives the Redirects tab the way a form post and a page load do.
 */
class RedirectsTabTest extends LabTestCase {

	/**
	 * The redirects table.
	 *
	 * @var string
	 */
	private string $table = '';

	public function set_up() {
		global $wpdb;
		Lifecycle::ensure(); // DDL commits, so before the transaction starts.
		parent::set_up();
		$this->table = $wpdb->prefix . 'perfheadless_redirects';
		$wpdb->query( "DELETE FROM {$this->table}" );
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
		update_option( 'permalink_structure', '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_POST = array();
		$_GET  = array();
		parent::tear_down();
	}

	private function post( array $fields, bool $nonce = true ): Screen {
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

	private function html( ?Screen $screen = null, array $get = array() ): string {
		$_GET = array( 'tab' => 'redirects' ) + $get;
		ob_start();
		( $screen ?? new Screen() )->render();

		return (string) ob_get_clean();
	}

	private function add( string $source, string $destination, bool $temporary = false ): Screen {
		$fields = array(
			'perfheadless_action' => 'perfheadless_redirect_add',
			'source'              => $source,
			'destination'         => $destination,
		);
		if ( $temporary ) {
			$fields['temporary'] = '1';
		}

		return $this->post( $fields );
	}

	private function seed( int $count, string $prefix = '/r' ): void {
		global $wpdb;
		$values = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$source   = $prefix . $i;
			$created  = gmdate( 'Y-m-d H:i:s', 1700000000 + $i );
			$values[] = $wpdb->prepare( '(%s, %s, %s, %s, 1, %s, 0, %s)', md5( $source ), $source, '/x', Store::destination_hash( '/x' ), 'manual', $created );
		}
		$wpdb->query( "INSERT INTO {$this->table} (source_hash, source, destination, destination_hash, permanent, origin, object_id, created) VALUES " . implode( ',', $values ) );
	}

	private function connect(): void {
		update_option(
			Settings::OPTION,
			array(
				'frontend_url' => Lab::url(),
				'redirects_on' => true,
			)
		);
		( new Secret() )->store( str_repeat( 'a', 64 ) );
	}

	public function test_no_rows_shows_the_empty_state(): void {
		$this->assertStringContainsString( 'No redirects yet. One is added when you change a published page&#039;s address, or add your own.', $this->html() );
	}

	public function test_adding_by_hand_shows_the_row(): void {
		$html = $this->html( $this->add( '/old-page/', '/new-page/', true ) );
		$this->assertStringContainsString( 'Redirect added.', $html );
		$this->assertMatchesRegularExpression( '#>/old-page<button.*data-colname="Destination">/new-page/</td>.*data-colname="Kind">Temporary</td>.*data-colname="Origin">By hand</td>#s', $html );
		$this->assert_list_table_labels( $html, 1 );
	}

	public function test_adding_twice_marks_from_and_keeps_the_typed_values(): void {
		$this->add( '/old-page/', '/new-page/' );
		$html = $this->html( $this->add( '/old-page/', '/other/' ) );
		$this->assertStringContainsString( 'A redirect from this address already exists', $html );
		$this->assertMatchesRegularExpression( '/id="perfheadless-source"[^>]*value="\/old-page\/"[^>]*aria-invalid="true"/', $html );
		$this->assertStringContainsString( 'value="/other/"', $html );
	}

	public function test_a_bad_source_shows_the_stores_message(): void {
		$html = $this->html( $this->add( 'old', '/new/' ) );
		$this->assertStringContainsString( 'Enter a path like /old-page', $html );
		$this->assertStringContainsString( 'aria-invalid="true"', $html );
	}

	public function test_sixty_rows_page_at_fifty_newest_first(): void {
		$this->seed( 60 );
		$one = $this->html();
		$this->assertSame( 50, substr_count( $one, 'perfheadless_redirect_delete" />' ) );
		$this->assertLessThan( strpos( $one, '>/r59<' ), strpos( $one, '>/r60<' ) );
		$this->assertStringNotContainsString( '>/r10<', $one );
		$two = $this->html( null, array( 'paged' => '2' ) );
		$this->assertSame( 10, substr_count( $two, 'perfheadless_redirect_delete" />' ) );
		$this->assertStringContainsString( '>/r10<', $two );
	}

	public function test_search_filters_and_paging_keeps_it(): void {
		$this->seed( 60, '/old' );
		$this->seed( 2, '/new' );
		$html = $this->html( null, array( 's' => 'old' ) );
		$this->assertStringNotContainsString( '>/new1<', $html );
		$this->assertStringContainsString( 's=old', $html );
		$this->assertStringContainsString( 'paged=2', $html );
		$this->assertStringContainsString( 'No redirects match your search.', $this->html( null, array( 's' => 'nothing' ) ) );
	}

	public function test_delete_removes_the_row_and_a_second_post_says_it_is_gone(): void {
		$this->seed( 1 );
		global $wpdb;
		$id     = (int) $wpdb->get_var( "SELECT id FROM {$this->table}" );
		$fields = array(
			'perfheadless_action' => 'perfheadless_redirect_delete',
			'id'                  => (string) $id,
		);
		$this->assertStringContainsString( 'Redirect deleted.', $this->html( $this->post( $fields ) ) );
		$this->assertSame( 0, ( new Store() )->count() );
		$this->assertStringContainsString( 'That redirect no longer exists.', $this->html( $this->post( $fields ) ) );
	}

	public function test_a_subscriber_gets_403_and_a_bad_nonce_dies(): void {
		$this->seed( 1 );
		global $wpdb;
		$fields = array(
			'perfheadless_action' => 'perfheadless_redirect_delete',
			'id'                  => (string) $wpdb->get_var( "SELECT id FROM {$this->table}" ),
		);
		try {
			$this->post( $fields, false );
			$this->fail( 'A bad nonce must die.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 1, ( new Store() )->count() );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		try {
			$this->post( $fields );
			$this->fail( 'A subscriber must be refused.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
		$this->assertSame( 1, ( new Store() )->count() );
	}

	public function test_the_list_address_shows_only_when_published(): void {
		$this->assertStringContainsString( 'The list isn&#039;t published.', $this->html() );
		$this->connect();
		$html = $this->html();
		$this->assertStringContainsString( 'The list is published at <code>', $html );
		$this->assertStringContainsString( 'performant-headless/v1/redirects', $html );
	}

	public function test_five_thousand_rows_render_in_eight_queries_or_fewer(): void {
		global $wpdb;
		$this->seed( 5000 );
		$_GET   = array( 'tab' => 'redirects' );
		$screen = new Screen();
		// WordPress's own reads (the theme, the network's plugins; it loads the latter on every request) are not ours to count (SPEC §10).
		wp_get_theme()->get( 'Name' );
		get_site_option( 'active_sitewide_plugins' );
		$before = $wpdb->num_queries;
		ob_start();
		$screen->render();
		ob_end_clean();
		$this->assertLessThanOrEqual( 8, $wpdb->num_queries - $before );
	}
}
