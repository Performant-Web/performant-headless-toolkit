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
}
