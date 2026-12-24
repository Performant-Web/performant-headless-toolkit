<?php
/**
 * Covers Route: GET /preview (SPEC F2 "From the frontend back to WordPress").
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Preview;

use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Preview\Token;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Tests\Lab;
use Performant\HeadlessToolkit\Tests\LabTestCase;
use WP_REST_Request;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own REST globals.

/**
 * Dispatches through WP_REST_Server against the lab.
 */
class RouteTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	public function set_up() {
		parent::set_up();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		$this->set_permalink_structure( '/%postname%/' );
		$this->connect( true );
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		wp_set_current_user( 0 );
	}

	private function connect( bool $preview ): void {
		$connection = new Connection( new Secret(), fn() => array( '93.184.216.34' ) );
		$this->assertNotWPError(
			$connection->save(
				array(
					'frontend_url' => Lab::url(),
					'secret'       => self::SECRET,
					'preview_on'   => $preview,
				)
			)
		);
	}

	private function editor(): int {
		return self::factory()->user->create( array( 'role' => 'editor' ) );
	}

	private function get( string $token ) {
		global $wp_rest_server;
		$request = new WP_REST_Request( 'GET', '/performant-headless/v1/preview' );
		if ( '' !== $token ) {
			$request->set_param( 'token', $token );
		}
		return $wp_rest_server->dispatch( $request );
	}

	private function post( array $args = array() ): int {
		return self::factory()->post->create(
			$args + array(
				'post_status' => 'draft',
				'post_title'  => 'Hello',
				'post_name'   => 'hello',
			)
		);
	}

	public function test_draft_is_answered_logged_out(): void {
		$user  = $this->editor();
		$id    = $this->post();
		$token = ( new Token() )->make( $id, $user );
		$res   = $this->get( $token );
		$data  = $res->get_data();
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( $id, $data['post']['id'] );
		$this->assertSame( 'draft', $data['post']['status'] );
		$this->assertSame( 'Hello', $data['post']['title']['rendered'] );
		$this->assertSame( '/hello/', $data['path'] );
		$this->assertSame( ( new Token() )->verify( $token )['expires'], $data['expires'] );
		$headers = $res->get_headers();
		$this->assertSame( 'no-store', $headers['Cache-Control'] );
		$this->assertSame( 'noindex', $headers['X-Robots-Tag'] );
		$this->assertSame( array(), Lab::requests() );
	}

	public function test_newer_autosave_is_shown_and_stored_post_is_not_changed(): void {
		$user = $this->editor();
		$id   = $this->post(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Old',
			)
		);
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2020-01-01 00:00:00' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		$auto = wp_insert_post(
			array(
				'post_type'         => 'revision',
				'post_status'       => 'inherit',
				'post_parent'       => $id,
				'post_author'       => $user,
				'post_name'         => $id . '-autosave-v1',
				'post_title'        => 'New',
				'post_content'      => 'Newer',
				'post_modified_gmt' => '2021-01-01 00:00:00',
				'post_modified'     => '2021-01-01 00:00:00',
			)
		);
		$this->assertNotWPError( $auto );
		wp_set_current_user( 0 );
		$before = get_current_user_id();
		$res    = $this->get( ( new Token() )->make( $id, $user ) );
		$this->assertSame( 'New', $res->get_data()['post']['title']['rendered'] );
		$this->assertSame( $before, get_current_user_id() );
		$this->assertSame( 'Old', get_post( $id )->post_title );
		$this->assertSame( 'Old', get_the_title( $id ) );
	}

	public function test_expired_and_tampered_and_missing_tokens(): void {
		$user  = $this->editor();
		$id    = $this->post();
		$now   = time();
		$token = ( new Token( fn() => $now - 901 ) )->make( $id, $user );
		$res   = $this->get( $token );
		$this->assertSame( 401, $res->get_status() );
		$this->assertSame( 'perfheadless_token_expired', $res->get_data()['code'] );

		$good    = ( new Token() )->make( $id, $user );
		$flipped = substr( $good, 0, -2 ) . ( 'A' === substr( $good, -2, 1 ) ? 'B' : 'A' ) . substr( $good, -1 );
		$res     = $this->get( $flipped );
		$this->assertSame( 'perfheadless_token_invalid', $res->get_data()['code'] );
		$this->assertSame( 401, $res->get_status() );

		$res = $this->get( '' );
		$this->assertSame( 401, $res->get_status() );
		$this->assertSame( 'perfheadless_token_invalid', $res->get_data()['code'] );
	}

	public function test_demoted_user_is_forbidden(): void {
		$user = $this->editor();
		$id   = $this->post();
		$tok  = ( new Token() )->make( $id, $user );
		( new \WP_User( $user ) )->set_role( 'subscriber' );
		$res = $this->get( $tok );
		$this->assertSame( 403, $res->get_status() );
		$this->assertSame( 'perfheadless_forbidden', $res->get_data()['code'] );
	}

	public function test_trashed_and_deleted_posts_are_not_found(): void {
		$user = $this->editor();
		$id   = $this->post();
		$tok  = ( new Token() )->make( $id, $user );
		wp_trash_post( $id );
		$this->assertSame( 'perfheadless_not_found', $this->get( $tok )->get_data()['code'] );
		wp_delete_post( $id, true );
		$res = $this->get( $tok );
		$this->assertSame( 404, $res->get_status() );
		$this->assertSame( 'perfheadless_not_found', $res->get_data()['code'] );
	}

	public function test_previews_off_is_404(): void {
		$user = $this->editor();
		$tok  = ( new Token() )->make( $this->post(), $user );
		$this->connect( false );
		$res = $this->get( $tok );
		$this->assertSame( 404, $res->get_status() );
		$this->assertSame( 'perfheadless_preview_off', $res->get_data()['code'] );
	}

	public function test_filter_can_add_to_the_body(): void {
		$user = $this->editor();
		$tok  = ( new Token() )->make( $this->post(), $user );
		add_filter(
			'perfheadless_preview_response',
			static function ( array $body ): array {
				$body['x'] = 1;
				return $body;
			}
		);
		$this->assertSame( 1, $this->get( $tok )->get_data()['x'] );
	}

	/**
	 * SPEC F2: a token from site A sent to site B's route is 401 perfheadless_token_invalid.
	 *
	 * Site B has previews on, so the answer comes from the token check and not from preview_off.
	 *
	 * @group multisite
	 */
	public function test_token_from_another_site_is_401_on_this_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$user  = $this->editor();
		$token = ( new Token() )->make( $this->post(), $user );
		$other = (int) self::factory()->blog->create();
		try {
			switch_to_blog( $other );
			$this->connect( true );
			$res = $this->get( $token );
		} finally {
			restore_current_blog();
			wp_delete_site( $other );
		}
		$this->assertSame( 401, $res->get_status() );
		$this->assertSame( 'perfheadless_token_invalid', $res->get_data()['code'] );
	}

	public function test_reads_none_of_our_tables(): void {
		$user = $this->editor();
		$tok  = ( new Token() )->make( $this->post(), $user );
		$seen = array();
		$spy  = static function ( $query ) use ( &$seen ) {
			$seen[] = $query;
			return $query;
		};
		add_filter( 'query', $spy );
		$this->get( $tok );
		remove_filter( 'query', $spy );
		$this->assertNotEmpty( $seen );
		foreach ( $seen as $query ) {
			$this->assertStringNotContainsString( 'perfheadless_', $query );
		}
		$this->assertSame( array(), Lab::requests() );
	}

	/**
	 * Permalink structures that put the name in different places.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function structures(): array {
		return array(
			'trailing slash' => array( '/%postname%/' ),
			'none'           => array( '/%postname%' ),
			'dated'          => array( '/%year%/%postname%/' ),
		);
	}

	/**
	 * The preview path equals the published one.
	 *
	 * @dataProvider structures
	 * @param string $structure The permalink structure.
	 */
	public function test_path_is_the_one_publishing_would_give( string $structure ): void {
		$this->set_permalink_structure( $structure );
		$user = $this->editor();
		$id   = $this->post();
		$path = $this->get( ( new Token() )->make( $id, $user ) )->get_data()['path'];
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( wp_parse_url( get_permalink( $id ), PHP_URL_PATH ), $path );
	}

	public function test_child_page_untitled_draft_and_custom_type_paths(): void {
		$user   = $this->editor();
		$parent = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_status' => 'publish',
			)
		);
		$child  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'team',
				'post_parent' => $parent,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( '/about/team/', $this->get( ( new Token() )->make( $child, $user ) )->get_data()['path'] );

		$untitled = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => '',
				'post_name'   => '',
			)
		);
		$path     = $this->get( ( new Token() )->make( $untitled, $user ) )->get_data()['path'];
		wp_update_post(
			array(
				'ID'          => $untitled,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( wp_parse_url( get_permalink( $untitled ), PHP_URL_PATH ), $path );

		register_post_type(
			'perf_book',
			array(
				'public'       => true,
				'show_in_rest' => true,
			)
		);
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		flush_rewrite_rules();
		$book = self::factory()->post->create(
			array(
				'post_type'   => 'perf_book',
				'post_name'   => 'dune',
				'post_status' => 'draft',
			)
		);
		$data = $this->get( ( new Token() )->make( $book, $user ) )->get_data();
		$this->assertSame( '/perf_book/dune/', $data['path'] );
		unregister_post_type( 'perf_book' );
	}
}
