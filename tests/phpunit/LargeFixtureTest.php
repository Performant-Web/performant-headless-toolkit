<?php
/**
 * Covers SPEC §10's budgets at 5,000 changes and 5,000 redirects (tests/fixtures/headless-large.php).
 *
 * Group `large`: left out of the default run (phpunit.xml.dist); `bin/check --full` and the nightly run it.
 * The server times are asserted only when PERFHEADLESS_NIGHTLY=1; otherwise they are recorded.
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use Performant\HeadlessToolkit\Admin\Screen;
use Performant\HeadlessToolkit\Changes\Resolver;
use Performant\HeadlessToolkit\Changes\Watcher;
use Performant\HeadlessToolkit\Cli;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Redirects\Map;
use Performant\HeadlessToolkit\Secret;
use WP_REST_Request;

// phpcs:disable WordPress.Security.NonceVerification, WordPress.DB -- tests set GET by hand and count our own queries.

/**
 * Seeds the large fixture once per test (rolled back after) and measures.
 *
 * @group large
 */
class LargeFixtureTest extends LabTestCase {

	/**
	 * SQL of ours run since the collector started.
	 *
	 * @var string[]
	 */
	private array $ours = array();

	public function set_up() {
		Lifecycle::ensure(); // DDL commits, so before the transaction starts.
		parent::set_up();
		global $wpdb;
		foreach ( array( 'changes', 'redirects' ) as $name ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'perfheadless_' . $name ) );
		}
		delete_option( Secret::OPTION );
		update_option(
			Settings::OPTION,
			array(
				'frontend_url' => Lab::url(),
				'redirects_on' => true,
			)
		);
		( new Secret() )->store( str_repeat( 'a', 64 ) );
		update_option( 'permalink_structure', '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->ours = array();
		add_filter( 'query', array( $this, 'collect' ) );
	}

	public function tear_down() {
		remove_filter( 'query', array( $this, 'collect' ) );
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * Keep the SQL that names one of our tables or options.
	 *
	 * @param string $sql The query.
	 */
	public function collect( $sql ) {
		if ( str_contains( (string) $sql, 'perfheadless_' ) ) {
			$this->ours[] = (string) $sql;
		}

		return $sql;
	}

	private function seed(): void {
		$counts = require dirname( __DIR__ ) . '/fixtures/headless-large.php';
		$this->assertSame( 5000, $counts['changes'] );
		$this->assertSame( 5000, $counts['redirects'] );
	}

	/**
	 * Fail a time over its limit in the nightly; otherwise record it.
	 *
	 * @param string $what  What was timed.
	 * @param float  $ms    Milliseconds.
	 * @param int    $limit Limit in milliseconds.
	 */
	private function judge( string $what, float $ms, int $limit ): void {
		fwrite( STDERR, sprintf( "\n[large] %s: %.1f ms (limit %d)\n", $what, $ms, $limit ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		if ( '1' === getenv( 'PERFHEADLESS_NIGHTLY' ) ) {
			$this->assertLessThan( $limit, $ms, "{$what} is over its budget." );
		}
	}

	private function tab( string $tab, array $get = array() ): array {
		global $wpdb;
		$_GET = array( 'tab' => $tab ) + $get;
		wp_get_theme()->get( 'Name' );
		get_site_option( 'active_sitewide_plugins' );
		$this->ours = array();
		$start      = hrtime( true );
		ob_start();
		( new Screen() )->render();
		$html = (string) ob_get_clean();
		return array( $html, ( hrtime( true ) - $start ) / 1e6, count( $this->ours ) );
	}

	public function test_get_redirects_costs_two_queries(): void {
		$this->seed();
		$this->ours = array();
		$start      = hrtime( true );
		$response   = rest_do_request( new WP_REST_Request( 'GET', '/performant-headless/v1/redirects' ) );
		$ms         = ( hrtime( true ) - $start ) / 1e6;
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 5000, $response->get_data()->count );
		$this->assertLessThanOrEqual( 2, count( $this->ours ), implode( "\n", $this->ours ) );
		$this->judge( 'GET /redirects', $ms, 100 );
	}

	public function test_a_rebuild_costs_three_queries(): void {
		$this->seed();
		delete_option( Map::VERSION_OPTION );
		$this->ours = array();
		$start      = hrtime( true );
		$this->assertTrue( Map::rebuild() );
		$ms = ( hrtime( true ) - $start ) / 1e6;
		$this->assertLessThanOrEqual( 3, count( $this->ours ), implode( "\n", $this->ours ) );
		$this->judge( 'Rebuild', $ms, 200 );
	}

	public function test_each_tab_costs_eight_queries_and_paginates_at_fifty(): void {
		$this->seed();
		foreach ( array( 'redirects', 'activity' ) as $tab ) {
			foreach ( array( 1, 100 ) as $page ) {
				list( $html, $ms, $queries ) = $this->tab( $tab, array( 'paged' => $page ) );
				$this->assertLessThanOrEqual( 8, $queries, "{$tab} page {$page}:\n" . implode( "\n", $this->ours ) );
				$primary = 'activity' === $tab ? 'when' : 'source';
				$this->assertSame( 50, substr_count( $html, '<tr><td class="column-' . $primary . ' column-primary"' ), "{$tab} page {$page} shows 50 rows." );
				$this->judge( "{$tab} tab page {$page}", $ms, 300 );
			}
		}
	}

	public function test_pages_run_from_the_newest_id_down(): void {
		$this->seed();
		list( $html ) = $this->tab( 'redirects', array( 'paged' => 1 ) );
		$this->assertStringContainsString( '>/old-5000<', $html );
		list( $html ) = $this->tab( 'redirects', array( 'paged' => 100 ) );
		$this->assertStringContainsString( '>/old-1<', $html );
		list( $html ) = $this->tab( 'activity', array( 'paged' => 100 ) );
		$this->assertStringContainsString( '/large-1/', $html );
		$this->assertStringNotContainsString( '/large-51/', $html );
	}

	/**
	 * Rename a page and run the shutdown work; the SQL of ours and the time it took.
	 *
	 * @param int    $id   The page.
	 * @param string $slug The new slug.
	 * @return array{0: int, 1: float}
	 */
	private function rename( int $id, string $slug ): array {
		remove_all_actions( 'pre_post_update' ); // Watchers of earlier saves must not read twice.
		$watcher = new Watcher();
		$watcher->register();
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => $slug,
			)
		);
		$this->ours = array();
		$start      = hrtime( true );
		$watcher->flush();
		$ms = ( hrtime( true ) - $start ) / 1e6;
		remove_action( 'shutdown', array( $watcher, 'flush' ), 5 );
		// CORE's own log rows are not counted (SPEC §10).
		$this->ours = array_values( array_filter( $this->ours, static fn( string $sql ): bool => ! str_contains( $sql, 'perfheadless_log' ) ) );
		return array( count( $this->ours ), $ms );
	}

	public function test_renaming_the_page_with_250_children_handles_200_for_four_more_queries(): void {
		global $wpdb;
		$this->set_permalink_structure( '/%postname%/' );
		Resolver::flush();
		Settings::update( array( 'refresh_on' => false ) ); // The redirects are what is counted (SPEC §10b).
		$parent = $this->seed_tree();
		$kids   = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d ORDER BY ID ASC", $parent ) ) );
		$this->assertCount( 250, $kids );
		$this->assertSame( range( $kids[0], $kids[0] + 249 ), $kids, 'The fixture ids are consecutive.' );
		$alone = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'large-alone',
				'post_status' => 'publish',
			)
		);
		$base  = $this->rename( $alone, 'large-alone-renamed' );
		$moved = $this->rename( $parent, 'large-tree-renamed' );
		$this->assertLessThanOrEqual( $base[0] + 4, $moved[0], implode( "\n", $this->ours ) );

		$table = Lifecycle::table( 'perfheadless_redirects' );
		$rows  = array_map( 'intval', $wpdb->get_col( "SELECT object_id FROM {$table} WHERE origin = 'auto' AND object_id IN (" . implode( ',', $kids ) . ') ORDER BY object_id ASC' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$this->assertSame( array_slice( $kids, 0, 200 ), $rows, 'The 200 lowest ids are handled.' );
		$this->judge( 'Rename a page with 250 children', $moved[1], 200 );
	}

	/**
	 * The large fixture's page with 250 children.
	 */
	private function seed_tree(): int {
		$counts = require dirname( __DIR__ ) . '/fixtures/headless-large.php';
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'perfheadless_redirects' ) ); // 5,000 rows is the cap: leave room for the 200 new ones.
		return $counts['children_parent'];
	}

	public function test_import_old_slugs_reads_batches_of_200_by_id_and_writes_the_list_once(): void {
		global $wpdb;
		$ids = array();
		for ( $i = 1; $i <= 450; $i++ ) {
			$id    = self::factory()->post->create( array( 'post_name' => "large-post-{$i}" ) );
			$ids[] = $id;
			add_post_meta( $id, '_wp_old_slug', "large-old-{$i}" );
		}
		$reads  = array();
		$writes = 0;
		$spy    = function ( $sql ) use ( &$reads, &$writes ) {
			if ( str_contains( (string) $sql, '_wp_old_slug' ) && str_contains( (string) $sql, 'ORDER BY' ) && preg_match( '/ID > (\d+).*ORDER BY\s+\S*ID ASC\s+LIMIT 0, 200/s', (string) $sql, $m ) ) {
				$reads[] = (int) $m[1];
			}
			if ( preg_match( '/^\s*(INSERT|UPDATE)\b.*' . preg_quote( Map::MAP_OPTION, '/' ) . '/s', (string) $sql ) ) {
				++$writes;
			}
			return $sql;
		};
		add_filter( 'query', $spy );
		$start  = hrtime( true );
		$result = ( new Cli() )->run_redirects( array( 'import-old-slugs' ), array() );
		$ms     = ( hrtime( true ) - $start ) / 1e6;
		remove_filter( 'query', $spy );

		$this->assertSame( 0, $result['code'], implode( "\n", $result['lines'] ) );
		$this->assertSame( 'Added 450 redirects. Skipped 0.', end( $result['lines'] ) );
		$this->assertSame( array( 0, $ids[199], $ids[399], $ids[449] ), $reads, 'Batches of 200 by ID ascending, until one is empty.' );
		$this->assertSame( 1, $writes, 'The stored list is written once.' );
		$this->judge( 'import-old-slugs over 450 posts', $ms, 5000 );
	}
}
