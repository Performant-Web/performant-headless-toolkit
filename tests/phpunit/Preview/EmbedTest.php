<?php
/**
 * Covers Embed and the _embed branch of GET /preview (SPEC F10).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Preview;

use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Events;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Preview\Token;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Tests\Lab;
use Performant\HeadlessToolkit\Tests\LabTestCase;
use WP_REST_Request;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own REST globals.

/**
 * Dispatches through WP_REST_Server against the lab.
 */
class EmbedTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	public function tear_down() {
		Lifecycle::activate();
		parent::tear_down();
	}

	public function set_up() {
		parent::set_up();
		// The log table is a real one here: dbDelta() cannot make a temporary table.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::activate();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		$this->set_permalink_structure( '/%postname%/' );
		$connection = new Connection( new Secret(), fn() => array( '93.184.216.34' ) );
		$this->assertNotWPError(
			$connection->save(
				array(
					'frontend_url' => Lab::url(),
					'secret'       => self::SECRET,
					'preview_on'   => true,
				)
			)
		);
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		wp_set_current_user( 0 );
	}

	private function get( string $token, array $params = array() ) {
		global $wp_rest_server;
		$request = new WP_REST_Request( 'GET', '/performant-headless/v1/preview' );
		$request->set_param( 'token', $token );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $wp_rest_server->dispatch( $request );
	}

	/**
	 * A draft with an author, an image and two categories.
	 *
	 * @return array{0: int, 1: int, 2: int, 3: int} Post, token user, author, image.
	 */
	private function full_post(): array {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$author = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_email' => 'secret-author@example.org',
			)
		);
		self::factory()->post->create( array( 'post_author' => $author ) );
		$image = self::factory()->attachment->create_object( 'a.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$cats  = array( self::factory()->category->create(), self::factory()->category->create() );
		$id    = self::factory()->post->create(
			array(
				'post_status'   => 'draft',
				'post_name'     => 'hello',
				'post_author'   => $author,
				'post_category' => $cats,
			)
		);
		set_post_thumbnail( $id, $image );
		return array( $id, $editor, $author, $image );
	}

	private function embed( int $id, int $user ): array {
		$res = $this->get( ( new Token() )->make( $id, $user ), array( '_embed' => '1' ) );
		$this->assertSame( 200, $res->get_status() );
		return $res->get_data();
	}

	public function test_embeds_three_links_and_drops_the_rest(): void {
		list( $id, $editor, $author ) = $this->full_post();
		$data                         = $this->embed( $id, $editor );
		$embedded                     = $data['post']['_embedded'];
		$this->assertEqualsCanonicalizing( array( 'author', 'wp:featuredmedia', 'wp:term' ), array_keys( $embedded ), wp_json_encode( $embedded ) );
		$this->assertCount( 1, $embedded['author'] );
		$this->assertCount( 1, $embedded['wp:featuredmedia'] );
		$this->assertCount( 2, array_merge( ...$embedded['wp:term'] ) );
		foreach ( array( 'replies', 'version-history', 'predecessor-version', 'wp:attachment', 'up' ) as $rel ) {
			$this->assertArrayNotHasKey( $rel, $data['post']['_links'] );
		}
		$this->assertStringNotContainsString( 'secret-author@example.org', wp_json_encode( $data ) );
		$this->assertSame( $author, $embedded['author'][0]['id'] );
	}

	public function test_without_embed_or_with_zero_the_body_is_plain(): void {
		list( $id, $editor ) = $this->full_post();
		$token               = ( new Token() )->make( $id, $editor );
		$plain               = wp_json_encode( $this->get( $token )->get_data() );
		$this->assertSame( $plain, wp_json_encode( $this->get( $token, array( '_embed' => '0' ) )->get_data() ) );
		$this->assertStringNotContainsString( '_embedded', $plain );
	}

	public function test_bad_tokens_get_no_embed(): void {
		list( $id, $editor ) = $this->full_post();
		$now                 = time();
		$expired             = ( new Token( fn() => $now - 901 ) )->make( $id, $editor );
		$res                 = $this->get( $expired, array( '_embed' => '1' ) );
		$this->assertSame( 401, $res->get_status() );
		$this->assertStringNotContainsString( '_embedded', wp_json_encode( $res->get_data() ) );
		$res = $this->get( 'nope', array( '_embed' => '1' ) );
		$this->assertSame( 401, $res->get_status() );
	}

	public function test_plugin_link_is_dropped(): void {
		list( $id, $editor ) = $this->full_post();
		$add                 = static function ( $response ) {
			$response->add_link( 'perfheadless-test', 'http://example.org/x', array( 'embeddable' => true ) );
			return $response;
		};
		add_filter( 'rest_prepare_post', $add );
		$data = $this->embed( $id, $editor );
		remove_filter( 'rest_prepare_post', $add );
		$this->assertStringNotContainsString( 'perfheadless-test', wp_json_encode( $data ) );
	}

	public function test_deleted_image_and_missing_author(): void {
		global $wpdb;
		list( $id, $editor, , $image ) = $this->full_post();
		wp_delete_attachment( $image, true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test makes the author id dangle.
		$wpdb->update( $wpdb->posts, array( 'post_author' => 999999 ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		$embedded = $this->embed( $id, $editor )['post']['_embedded'] ?? array();
		$this->assertArrayNotHasKey( 'wp:featuredmedia', $embedded );
		$this->assertArrayNotHasKey( 'author', $embedded );
	}

	public function test_a_fault_gives_the_plain_body_and_one_event(): void {
		list( $id, $editor ) = $this->full_post();
		$boom                = static function () {
			throw new \RuntimeException( 'secret content' );
		};
		$count               = count( Events::latest( 50 ) );
		add_filter( 'rest_prepare_user', $boom );
		$res = $this->get( ( new Token() )->make( $id, $editor ), array( '_embed' => '1' ) );
		remove_filter( 'rest_prepare_user', $boom );
		$this->assertSame( 200, $res->get_status() );
		$this->assertArrayNotHasKey( '_embedded', $res->get_data()['post'] );
		$events = Events::latest( 50 );
		$this->assertCount( $count + 1, $events );
		$this->assertSame( 'preview', $events[0]['type'] );
		$this->assertSame(
			array(
				'kind' => 'embed',
				'code' => 'RuntimeException',
			),
			$events[0]['data']
		);
	}

	public function test_no_table_of_ours_and_no_http(): void {
		list( $id, $editor ) = $this->full_post();
		$seen                = array();
		$spy                 = static function ( $query ) use ( &$seen ) {
			$seen[] = $query;
			return $query;
		};
		add_filter( 'query', $spy );
		$this->embed( $id, $editor );
		remove_filter( 'query', $spy );
		foreach ( $seen as $query ) {
			$this->assertStringNotContainsString( 'perfheadless_', $query );
		}
		$this->assertSame( array(), Lab::requests() );
	}
}
