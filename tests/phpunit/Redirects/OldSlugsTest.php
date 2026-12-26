<?php
/**
 * Covers OldSlugs: the batches of old-slug pairs (SPEC F9, §10b).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Redirects;

use Performant\HeadlessToolkit\Cli;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Redirects\OldSlugs;
use WP_UnitTestCase;

/**
 * Reads old slugs by post ID, 200 at a time, and makes no request.
 */
class OldSlugsTest extends WP_UnitTestCase {

	public function set_up() {
		Lifecycle::ensure();
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
	}

	/**
	 * Published posts, each with one old slug.
	 *
	 * @param int $count How many.
	 * @return int[]
	 */
	private function posts( int $count ): array {
		$ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$id    = self::factory()->post->create(
				array(
					'post_name'   => 'new-' . $i,
					'post_status' => 'publish',
				)
			);
			$ids[] = $id;
			add_post_meta( $id, '_wp_old_slug', 'old-' . $i );
		}
		return $ids;
	}

	public function test_450_posts_are_read_in_three_batches_by_id() {
		$ids   = $this->posts( 450 );
		$old   = new OldSlugs();
		$seen  = array();
		$last  = 0;
		$sizes = array();
		while ( true ) {
			$batch = $old->pairs( $last );
			if ( ! $batch['items'] ) {
				break;
			}
			$sizes[] = count( $batch['items'] );
			$last    = $batch['last_id'];
			$seen    = array_merge( $seen, array_column( $batch['items'], 'post_id' ) );
		}
		$this->assertSame( array( 200, 200, 50 ), $sizes );
		$this->assertSame( $ids, $seen );
	}

	public function test_a_pair_has_the_old_and_current_path() {
		$id    = $this->posts( 1 )[0];
		$batch = ( new OldSlugs() )->pairs( 0 );
		$this->assertSame(
			array(
				'post_id'     => $id,
				'old_slug'    => 'old-0',
				'source'      => '/old-0/',
				'destination' => '/new-0/',
			),
			$batch['items'][0]
		);
		$this->assertSame( 'new-0', get_post( $id )->post_name, 'the stored post is not touched' );
	}

	public function test_the_command_makes_no_request_and_writes_the_list_once() {
		$this->posts( 5 );
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'spy', 'no' );
			}
		);
		$writes = 0;
		add_action(
			'update_option_perfheadless_redirect_map',
			static function () use ( &$writes ) {
				++$writes;
			}
		);
		add_action(
			'add_option_perfheadless_redirect_map',
			static function () use ( &$writes ) {
				++$writes;
			}
		);
		$r = ( new Cli() )->run_redirects( array( 'import-old-slugs' ), array() );
		$this->assertSame( 0, $r['code'] );
		$this->assertSame( 0, $requests );
		$this->assertSame( 1, $writes );
	}
}
