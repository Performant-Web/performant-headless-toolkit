<?php
/**
 * Covers Admin\ActivityTab: the refresh buttons, Retry, the refresh-off state (SPEC F3, F6).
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

// phpcs:disable WordPress.Security.NonceVerification, WordPress.NamingConventions.PrefixAllGlobals, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tests post forms by hand and seed our own table.

/**
 * Drives the Activity tab's form posts and page loads.
 */
class ActivityTabTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	/**
	 * The changes table.
	 *
	 * @var string
	 */
	private string $table = '';

	public function set_up() {
		global $wpdb;
		Lifecycle::ensure(); // DDL commits, so before the transaction starts.
		parent::set_up();
		$this->table = $wpdb->prefix . 'perfheadless_changes';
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

	private function act( string $action, string $field, string $value ): Screen {
		return $this->post(
			array(
				'perfheadless_action' => $action,
				$field                => $value,
			)
		);
	}

	private function connect( bool $refresh = true ): void {
		$fields = array(
			'perfheadless_action' => 'perfheadless_save',
			'frontend_url'        => Lab::url(),
			'secret'              => self::SECRET,
			'revalidate_route'    => '/api/revalidate',
			'preview_route'       => '/api/draft',
		);
		if ( $refresh ) {
			$fields['refresh_on'] = '1';
		}
		$this->post( $fields );
		$_POST    = array();
		$_REQUEST = array();
	}

	private function html( Screen $screen ): string {
		$_GET = array( 'tab' => 'activity' );
		ob_start();
		$screen->render();

		return (string) ob_get_clean();
	}

	private function seed( int $n, string $state ): array {
		global $wpdb;
		$ids = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$wpdb->insert(
				$this->table,
				array(
					'created'     => gmdate( 'Y-m-d H:i:s' ),
					'reason'      => 'manual',
					'object_type' => 'none',
					'object_id'   => 0,
					'paths'       => '["/a/"]',
					'tags'        => '[]',
					'state'       => $state,
				)
			);
			$ids[] = (int) $wpdb->insert_id;
		}

		return $ids;
	}

	private function states(): array {
		global $wpdb;
		return $wpdb->get_col( "SELECT state FROM {$this->table} ORDER BY id" );
	}

	public function test_refresh_everything_sends_one_all_request_and_says_so(): void {
		$this->connect();
		$this->seed( 1, 'queued' );
		Lab::answer( '/api/revalidate', array( '200' ) );
		$html = $this->html( $this->post( array( 'perfheadless_action' => 'perfheadless_refresh_all' ) ) );

		$this->assertCount( 1, Lab::requests() );
		$body = json_decode( Lab::requests()[0]['body'], true );
		$this->assertSame( 'all', $body['event'] );
		$this->assertSame( array( '/' ), $body['paths'] );
		$this->assertEmpty( $body['tags'] ?? array() );
		$this->assertStringContainsString( 'Refresh sent.', $html );
		$this->assertNotContains( 'queued', $this->states() );
	}

	public function test_a_bad_path_stores_nothing_and_keeps_the_typed_path(): void {
		$this->connect();
		$html = $this->html( $this->act( 'perfheadless_refresh_path', 'path', 'hello' ) );

		$this->assertSame( array(), $this->states() );
		$this->assertCount( 0, Lab::requests() );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'value="hello"', $html );
	}

	public function test_a_path_the_frontend_refuses_shows_not_sent_and_the_state(): void {
		$this->connect();
		Lab::answer( '/api/revalidate', array( '500' ) );
		$html = $this->html( $this->act( 'perfheadless_refresh_path', 'path', '/hello/' ) );

		$this->assertStringContainsString( 'Refresh not sent.', $html );
		$this->assertCount( 1, Lab::requests() );
	}

	public function test_retry_all_requeues_every_failed_row(): void {
		$this->connect();
		$this->seed( 2, 'failed' );
		$html = $this->html( $this->post( array( 'perfheadless_action' => 'perfheadless_retry_all' ) ) );

		$this->assertStringContainsString( '2 changes will be sent again.', $html );
		$this->assertSame( array( 'queued', 'queued' ), $this->states() );
	}

	public function test_retry_requeues_only_its_row(): void {
		$this->connect();
		$ids  = $this->seed( 2, 'failed' );
		$html = $this->html( $this->act( 'perfheadless_retry', 'id', (string) $ids[0] ) );

		$this->assertStringContainsString( '1 change will be sent again.', $html );
		$this->assertSame( array( 'queued', 'failed' ), $this->states() );
	}

	public function test_retry_all_with_nothing_failed_says_so(): void {
		$this->connect();
		$html = $this->html( $this->post( array( 'perfheadless_action' => 'perfheadless_retry_all' ) ) );
		$this->assertStringContainsString( 'No failed changes to retry.', $html );
	}

	public function test_buttons_and_retry_links_show_only_while_refresh_is_active(): void {
		$this->connect();
		$this->seed( 1, 'failed' );
		$on = $this->html( new Screen() );
		$this->assertStringContainsString( 'Refresh everything', $on );
		$this->assertStringContainsString( 'Refresh a path', $on );
		$this->assertStringContainsString( 'value="perfheadless_retry"', $on );

		$this->connect( false );
		$off = $this->html( new Screen() );
		$this->assertStringNotContainsString( 'Refresh everything', $off );
		$this->assertStringNotContainsString( 'perfheadless_retry', $off );
		$this->assertStringContainsString( 'Refresh is off', $off );
	}

	public function test_a_posted_action_with_refresh_off_is_refused_and_changes_nothing(): void {
		$this->connect( false );
		$this->seed( 1, 'failed' );
		$html = $this->html( $this->post( array( 'perfheadless_action' => 'perfheadless_retry_all' ) ) );

		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'Switch on', $html );
		$this->assertSame( array( 'failed' ), $this->states() );
	}

	public function test_a_bad_nonce_dies_and_a_subscriber_gets_403(): void {
		$this->connect();
		try {
			$this->post( array( 'perfheadless_action' => 'perfheadless_refresh_all' ), false );
			$this->fail( 'Expected wp_die.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( array(), Lab::requests() );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		try {
			$this->post( array( 'perfheadless_action' => 'perfheadless_retry_all' ) );
			$this->fail( 'Expected wp_die.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
	}

	public function test_the_header_links_to_failed_changes_and_offers_retry_all(): void {
		$this->connect();
		$this->seed( 3, 'failed' );
		$html = $this->html( new Screen() );
		$this->assertStringContainsString( 'Show failed changes', $html );
		$this->assertStringContainsString( 'state=failed', $html );
		$this->assertGreaterThanOrEqual( 2, substr_count( $html, 'value="perfheadless_retry_all"' ) );

		$this->connect( false );
		$off = $this->html( new Screen() );
		$this->assertStringContainsString( 'Show failed changes', $off );
		$this->assertStringNotContainsString( 'perfheadless_retry_all', $off );
	}

	public function test_every_activity_cell_is_labelled_with_its_column(): void {
		$this->connect();
		$this->seed( 2, 'failed' );
		$this->assert_list_table_labels( $this->html( new Screen() ), 2 );

		$this->connect( false );
		$this->assert_list_table_labels( $this->html( new Screen() ), 2 );
	}
}
