<?php
/**
 * Covers the plugin on a sub-folder network: each site's own connection, tables and switches (SPEC §11).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Changes\Resolver;
use Performant\HeadlessToolkit\Changes\Sender;
use Performant\HeadlessToolkit\Changes\Watcher;
use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\PublicRedirect;
use Performant\HeadlessToolkit\Secret;
use WP_REST_Request;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- our own tables.

/**
 * The main site plus a site at /shop/. Every test is skipped on a single site.
 */
class MultisiteTest extends LabTestCase {


	/**
	 * A valid secret made of one letter, so the two sites' differ.
	 *
	 * @param string $letter The letter.
	 */
	private static function secret( string $letter ): string {
		return str_repeat( $letter, 64 );
	}

	/**
	 * Sites made by a test, deleted in tear_down.
	 *
	 * @var int[]
	 */
	private array $sites = array();

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		// Our tables are real ones here: DDL cannot live in the suite's temporary-table transaction.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->wipe();
		$this->set_permalink_structure( '/%postname%/' );
	}

	public function tear_down() {
		foreach ( $this->sites as $site ) {
			wp_delete_site( $site );
		}
		if ( is_multisite() ) {
			$this->wipe();
		}
		$_SERVER['REQUEST_METHOD'] = 'GET';
		Resolver::flush();
		parent::tear_down();
	}

	private function wipe(): void {
		global $wpdb;
		foreach ( get_sites( array( 'fields' => 'ids' ) ) as $id ) {
			switch_to_blog( (int) $id );
			foreach ( Lifecycle::TABLES as $name ) {
				$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $name );
			}
			foreach ( Lifecycle::OPTIONS as $option ) {
				delete_option( $option );
			}
			restore_current_blog();
		}
		delete_site_option( 'active_sitewide_plugins' );
	}

	/**
	 * A site with pretty permalinks.
	 *
	 * @param string $path Its path.
	 */
	private function shop( string $path = '/shop/' ): int {
		$id            = (int) self::factory()->blog->create( array( 'path' => $path ) );
		$this->sites[] = $id;
		switch_to_blog( $id );
		$this->set_permalink_structure( '/%postname%/' );
		restore_current_blog();
		return $id;
	}

	/**
	 * Connect the current site to its own lab address with the given switches and secret.
	 *
	 * @param string              $secret   Secret.
	 * @param array<string, bool> $switches Switches to set.
	 */
	private function connect( string $secret, array $switches = array() ): void {
		$saved = ( new Connection( new Secret(), static fn() => array() ) )->save(
			array_merge(
				array(
					'frontend_url' => Lab::url(),
					'secret'       => $secret,
				),
				$switches
			)
		);
		$this->assertNotWPError( $saved );
	}

	private function count_rows( string $table ): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}{$table}" );
	}

	private function table_exists( string $name ): bool {
		global $wpdb;
		$table = $wpdb->prefix . $name;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Publish a post through a registered watcher and flush it, as shutdown would.
	 *
	 * @param string $slug Post name.
	 */
	private function publish( string $slug ): void {
		Resolver::flush();
		$watcher = new Watcher();
		$watcher->register();
		self::factory()->post->create( array( 'post_name' => $slug ) );
		$watcher->flush();
		remove_action( 'shutdown', array( $watcher, 'flush' ), 5 );
	}

	private function get_redirects() {
		wp_set_current_user( 0 );
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/performant-headless/v1/redirects' ) );
	}

	/**
	 * Each site keeps its own connection and switches (SPEC §11).
	 *
	 * @group multisite
	 */
	public function test_each_site_has_its_own_connection_and_switches() {
		$shop = $this->shop();

		switch_to_blog( $shop );
		$this->connect(
			self::secret( 's' ),
			array(
				'refresh_on'         => true,
				'preview_on'         => true,
				'public_redirect_on' => true,
			)
		);
		$this->assertTrue( Settings::get()['refresh_on'] );
		restore_current_blog();

		$this->assertFalse( get_option( Settings::OPTION ) );
		$this->assertFalse( get_option( Secret::OPTION ) );

		$this->connect( self::secret( 'm' ) );
		( new Connection( new Secret() ) )->disconnect();
		$this->assertFalse( ( new Secret() )->exists() );

		switch_to_blog( $shop );
		$this->assertTrue( ( new Secret() )->exists() );
		$this->assertSame( Lab::url(), Settings::get()['frontend_url'] );
		$this->assertTrue( ( new Connection( new Secret() ) )->is_active( 'public_redirect' ) );
		restore_current_blog();
	}

	/**
	 * A change on the shop is its own row, with the home path removed, signed with its own secret.
	 *
	 * @group multisite
	 */
	public function test_a_change_on_the_shop_is_its_own_row_path_and_signed_call() {
		$shop = $this->shop();
		Lifecycle::ensure();
		$this->connect( self::secret( 'm' ), array( 'refresh_on' => true ) );

		switch_to_blog( $shop );
		Lifecycle::ensure();
		$this->connect( self::secret( 's' ), array( 'refresh_on' => true ) );
		Lab::answer( '/api/revalidate', array( '200' ) );
		$this->publish( 'hello' );
		$secret = new Secret();
		$this->assertSame( 1, $this->count_rows( 'perfheadless_changes' ) );
		global $wpdb;
		$paths = json_decode( (string) $wpdb->get_var( "SELECT paths FROM {$wpdb->prefix}perfheadless_changes" ), true );
		$this->assertContains( '/hello/', $paths );
		$this->assertNotContains( '/shop/hello/', $paths );

		$sender = new Sender( new Connection( $secret, static fn() => array() ), $secret, new Outbox() );
		$sender->send_batch( 5 );
		$requests = Lab::requests();
		$this->assertCount( 1, $requests );
		$this->assertSame( 'POST', $requests[0]['method'] );
		$this->assertSame( Lab::url() . '/api/revalidate', $requests[0]['url'] );
		$this->assertStringContainsString( '/shop/', $requests[0]['url'] );
		$sent = $requests[0]['headers']['X-Performant-Signature'];
		$time = (int) json_decode( $requests[0]['body'], true )['sent'];
		$this->assertSame( $secret->sign( $requests[0]['body'], $time ), $sent );
		restore_current_blog();

		$this->assertSame( 0, $this->count_rows( 'perfheadless_changes' ) );
		$this->assertNotSame( ( new Secret() )->sign( $requests[0]['body'], $time ), $sent, "the main site's secret does not verify it" );
	}

	/**
	 * The public redirect removes the shop's home path (SPEC F5).
	 *
	 * @group multisite
	 */
	public function test_the_public_redirect_removes_the_shops_home_path() {
		$shop = $this->shop();
		switch_to_blog( $shop );
		$this->connect( self::secret( 's' ), array( 'public_redirect_on' => true ) );
		$frontend = Lab::url();
		$cases    = array(
			'/shop/hello/?a=1' => '/hello/?a=1',
			'/shop/'           => '/',
		);
		foreach ( $cases as $uri => $expected ) {
			$this->go_to( $uri );
			$_SERVER['REQUEST_URI']    = $uri;
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$this->assertSame( $frontend . $expected, ( new PublicRedirect() )->target(), $uri );
		}
		restore_current_blog();
	}

	/**
	 * A redirect recorded on the shop stays on the shop.
	 *
	 * @group multisite
	 */
	public function test_a_redirect_recorded_on_the_shop_stays_on_the_shop() {
		$shop = $this->shop();
		$this->connect( self::secret( 'm' ), array( 'redirects_on' => true ) );
		Lifecycle::ensure();

		switch_to_blog( $shop );
		Lifecycle::ensure();
		$this->connect( self::secret( 's' ), array( 'redirects_on' => true ) );
		Resolver::flush();
		$watcher = new Watcher();
		$watcher->register();
		$id = self::factory()->post->create( array( 'post_name' => 'hello' ) );
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => 'hello-2',
			)
		);
		$watcher->flush();
		remove_action( 'shutdown', array( $watcher, 'flush' ), 5 );
		$this->assertSame( 1, $this->count_rows( 'perfheadless_redirects' ) );
		$list = $this->get_redirects()->get_data();
		$this->assertSame( 1, $list->count );
		restore_current_blog();

		$this->assertSame( 0, $this->count_rows( 'perfheadless_redirects' ) );
		$main = $this->get_redirects();
		$this->assertSame( 200, $main->get_status() );
		$this->assertSame( 0, $main->get_data()->count );
	}

	/**
	 * A site without tables gets them only when something is written (SPEC §11).
	 *
	 * @group multisite
	 */
	public function test_a_site_without_tables_gets_them_only_when_something_is_written() {
		$site = $this->shop( '/lazy/' );
		switch_to_blog( $site );
		$switches = array(
			'refresh_on'         => true,
			'public_redirect_on' => true,
			'redirects_on'       => true,
		);
		$this->connect( self::secret( 's' ), $switches );
		$this->assertFalse( get_option( Lifecycle::VERSION_OPTION ) );

		ob_start();
		$this->go_to( '/lazy/hello/' );
		$_SERVER['REQUEST_URI']    = '/lazy/hello/';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertNotNull( ( new PublicRedirect() )->target() );
		$this->assertSame( 200, $this->get_redirects()->get_status() );
		$this->assertSame( '', ob_get_clean() );
		$this->assertFalse( $this->table_exists( 'perfheadless_changes' ) );
		$this->assertFalse( get_option( Lifecycle::VERSION_OPTION ) );

		$this->publish( 'hello' );
		foreach ( Lifecycle::TABLES as $name ) {
			$this->assertTrue( $this->table_exists( $name ), $name );
		}
		$this->assertSame( '1', (string) get_option( Lifecycle::VERSION_OPTION ) );
		restore_current_blog();
	}
}
