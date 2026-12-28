<?php
/**
 * Pins what the plugin stores, so the privacy text's "stores no personal data" claim is tested, not hoped for (SPEC §13, §13b).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use Performant\HeadlessToolkit\Changes\Dispatcher;
use Performant\HeadlessToolkit\Changes\Rules;
use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Preview\Route;
use Performant\HeadlessToolkit\Preview\Token;
use Performant\HeadlessToolkit\Secret;
use WP_REST_Request;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- schema and option checks on our own tables.

/**
 * Each test pins one part of the claim. The tables are real ones, so each test drops them and our options when it ends.
 */
class PrivacyTest extends LabTestCase {

	private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

	/**
	 * The exact columns of each table, in order (SPEC §9, §13, §14).
	 */
	private const COLUMNS = array(
		'perfheadless_changes'   => array( 'id', 'created', 'reason', 'object_type', 'object_id', 'paths', 'tags', 'state', 'claimed', 'attempts', 'next_try', 'code', 'kind', 'detail', 'ms', 'sent' ),
		'perfheadless_redirects' => array( 'id', 'source_hash', 'source', 'destination', 'destination_hash', 'permanent', 'origin', 'object_id', 'created' ),
		'perfheadless_log'       => array( 'id', 'created', 'type', 'level', 'message', 'data' ),
	);

	/**
	 * Name parts that would mean a column holds personal data. Matched as whole words split on underscores.
	 */
	private const PERSONAL_WORDS = array( 'email', 'mail', 'ip', 'user', 'author', 'login', 'name', 'cookie', 'agent', 'token' );

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->set_permalink_structure( '/%postname%/' );
		$this->wipe();
	}

	public function tear_down() {
		$this->wipe();
		parent::tear_down();
	}

	public function test_table_columns_are_exactly_the_listed_ones() {
		$this->activate_and_use();
		foreach ( self::COLUMNS as $name => $expected ) {
			$this->assertSame( $expected, $this->columns( $name ), "Columns of {$name}." );
		}
	}

	public function test_no_column_name_says_it_holds_personal_data() {
		$this->activate_and_use();
		foreach ( array_keys( self::COLUMNS ) as $name ) {
			foreach ( $this->columns( $name ) as $column ) {
				$words = explode( '_', $column );
				$this->assertSame( array(), array_intersect( $words, self::PERSONAL_WORDS ), "{$name}.{$column} names a personal-data field." );
			}
		}
	}

	public function test_options_are_only_the_listed_ones() {
		$this->activate_and_use();
		$allowed = Lifecycle::OPTIONS;
		foreach ( $this->our_option_names() as $option ) {
			$this->assertTrue(
				in_array( $option, $allowed, true ) || 0 === strpos( $option, 'perfheadless_joblock_' ),
				"Option {$option} is not in Lifecycle::OPTIONS."
			);
		}
	}

	public function test_a_preview_stores_nothing() {
		$this->activate_and_use();
		$connection = $this->connection( true );
		$post       = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_type'   => 'post',
			)
		);
		$user       = self::factory()->user->create( array( 'role' => 'editor' ) );
		$token      = ( new Token() )->make( $post, $user );
		$before     = $this->snapshot();

		$request = new WP_REST_Request( 'GET', '/performant-headless/v1/preview' );
		$request->set_param( 'token', $token );
		$response = ( new Route( $connection, new Token() ) )->answer( $request );
		$this->assertNotWPError( $response );

		$this->assertSame( $before, $this->snapshot() );
	}

	public function test_the_log_holds_no_body_signature_or_secret() {
		Lifecycle::activate();
		$this->connection( false );
		Lab::answer( '/api/revalidate', array( '200' ) );

		$sent = Dispatcher::send_manual( array( '/privacy-check/' ), array(), false, $this->connection( false ), new Secret() );
		$this->assertIsArray( $sent );
		$this->assertSame( 'sent', $sent['state'] );

		$request = Lab::requests()[0];
		$this->assertNotEmpty( $request['body'] );
		$needles = array( $request['body'], $request['headers']['X-Performant-Signature'], self::SECRET );
		global $wpdb;
		$rows = $wpdb->get_col( 'SELECT data FROM ' . Lifecycle::table( 'perfheadless_log' ) );
		$this->assertNotEmpty( $rows, 'The send wrote a log row.' );
		foreach ( $rows as $data ) {
			foreach ( $needles as $needle ) {
				$this->assertStringNotContainsString( $needle, $data );
			}
		}
	}

	/**
	 * Activate, connect with preview on, save one rule and send one change, so every write path has run.
	 */
	private function activate_and_use(): void {
		Lifecycle::activate();
		$this->connection( true );
		$this->assertNotWPError( Rules::save( array( 'post' => array( 'paths' => array( '/blog/{slug}/' ) ) ) ) );
		Lab::answer( '/api/revalidate', array( '200' ) );
		Dispatcher::send_manual( array( '/privacy-check/' ), array(), false, $this->connection( true ), new Secret() );
	}

	/**
	 * Save a connection to the lab.
	 *
	 * @param bool $preview Whether the preview route is on.
	 */
	private function connection( bool $preview ): Connection {
		$connection = new Connection( new Secret(), fn() => array( '93.184.216.34' ) );
		$saved      = $connection->save(
			array(
				'frontend_url' => Lab::url(),
				'secret'       => self::SECRET,
				'refresh_on'   => true,
				'preview_on'   => $preview,
			)
		);
		$this->assertNotWPError( $saved );

		return $connection;
	}

	/**
	 * Column names of one of our tables, in order.
	 *
	 * @param string $name One of our table names.
	 * @return string[]
	 */
	private function columns( string $name ): array {
		global $wpdb;
		return $wpdb->get_col( 'SHOW COLUMNS FROM ' . Lifecycle::table( $name ) );
	}

	/**
	 * Option names that start with our prefix.
	 *
	 * @return string[]
	 */
	private function our_option_names(): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'perfheadless_' ) . '%' ) );
	}

	/**
	 * Row counts of our three tables and our option names, to compare before and after.
	 *
	 * @return array<string, mixed>
	 */
	private function snapshot(): array {
		global $wpdb;
		$counts = array();
		foreach ( Lifecycle::TABLES as $name ) {
			$counts[ $name ] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table( $name ) );
		}

		return array(
			'rows'    => $counts,
			'options' => $this->our_option_names(),
		);
	}

	/**
	 * Drop our tables and delete our options.
	 */
	private function wipe(): void {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table( $name ) );
		}
		foreach ( $this->our_option_names() as $option ) {
			delete_option( $option );
		}
		delete_site_option( Lifecycle::CLEANED_OPTION );
		wp_clear_scheduled_hook( 'perfheadless_job_cleanup' );
		wp_clear_scheduled_hook( 'perfheadless_job_send', array( 1 ) );
	}
}
