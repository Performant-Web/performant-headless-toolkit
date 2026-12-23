<?php
/**
 * Covers Redirector: when a preview is handed to the frontend (SPEC F2).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Preview;

use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Preview\Redirector;
use Performant\HeadlessToolkit\Preview\Token;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Tests\Lab;
use Performant\HeadlessToolkit\Tests\LabTestCase;

/**
 * Covers the Redirector class against the lab.
 */
class RedirectorTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	public function set_up() {
		parent::set_up();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		update_option( 'permalink_structure', '/%postname%/' );
		$this->connect( true );
		register_post_type(
			'perf_hidden',
			array(
				'public'       => true,
				'show_in_rest' => false,
			)
		);
	}

	public function tear_down() {
		unregister_post_type( 'perf_hidden' );
		parent::tear_down();
	}

	private function connect( bool $preview ): Connection {
		$connection = new Connection( new Secret(), fn() => array( '93.184.216.34' ) );
		$saved      = $connection->save(
			array(
				'frontend_url' => Lab::url(),
				'secret'       => self::SECRET,
				'preview_on'   => $preview,
			)
		);
		$this->assertNotWPError( $saved );

		return $connection;
	}

	private function visit( int $post_id, bool $preview = true ): void {
		$this->go_to( '/?p=' . $post_id . ( $preview ? '&preview=true' : '' ) );
	}

	private function draft( string $type = 'post' ): int {
		return self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_type'   => $type,
			)
		);
	}

	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	public function test_editor_is_sent_to_the_frontend_with_a_token(): void {
		$id = $this->draft();
		$this->as_role( 'administrator' );
		$user = get_current_user_id();
		$this->visit( $id );
		$target = ( new Redirector() )->target();
		$this->assertNotNull( $target );
		$this->assertStringStartsWith( Lab::url() . '/api/draft?token=', $target );
		$verified = ( new Token() )->verify( rawurldecode( substr( $target, strlen( Lab::url() . '/api/draft?token=' ) ) ) );
		$this->assertSame( $id, $verified['post'] );
		$this->assertSame( $user, $verified['user'] );
		$this->assertSame( array(), Lab::requests() );
	}

	public function test_logged_out_visitor_gets_nothing(): void {
		$id = $this->draft();
		$this->visit( $id );
		$this->assertNull( ( new Redirector() )->target() );
	}

	public function test_subscriber_gets_nothing(): void {
		$id = $this->draft();
		$this->as_role( 'subscriber' );
		$this->visit( $id );
		$this->assertNull( ( new Redirector() )->target() );
	}

	public function test_previews_off_gets_nothing(): void {
		$this->connect( false );
		$id = $this->draft();
		$this->as_role( 'administrator' );
		$this->visit( $id );
		$this->assertNull( ( new Redirector() )->target() );
	}

	public function test_plain_permalinks_get_nothing(): void {
		$id = $this->draft();
		$this->as_role( 'administrator' );
		update_option( 'permalink_structure', '' );
		$this->visit( $id );
		$this->assertNull( ( new Redirector() )->target() );
	}

	public function test_post_type_hidden_from_rest_gets_nothing(): void {
		$id = $this->draft( 'perf_hidden' );
		$this->as_role( 'administrator' );
		$this->visit( $id );
		$this->assertNull( ( new Redirector() )->target() );
	}

	public function test_normal_view_gets_nothing(): void {
		$id = self::factory()->post->create();
		$this->as_role( 'administrator' );
		$this->visit( $id, false );
		$this->assertNull( ( new Redirector() )->target() );
	}

	public function test_no_query_on_our_tables(): void {
		$id = $this->draft();
		$this->as_role( 'administrator' );
		$this->visit( $id );
		global $wpdb;
		$before = $wpdb->num_queries;
		( new Redirector() )->target();
		foreach ( array_slice( $wpdb->queries ?? array(), $before ) as $q ) {
			$this->assertStringNotContainsString( 'perfheadless_', $q[0] );
		}
	}
}
