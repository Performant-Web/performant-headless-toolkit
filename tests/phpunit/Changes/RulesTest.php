<?php
/**
 * Covers Changes\Rules (SPEC §8b F7, §9b).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Changes;

use Performant\HeadlessToolkit\Changes\Resolver;
use Performant\HeadlessToolkit\Changes\Rules;
use Performant\HeadlessToolkit\Lifecycle;
use WP_UnitTestCase;

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, Generic.Commenting.DocComment.MissingShort, Squiz.Commenting.FunctionComment.MissingParamTag, Universal.NamingConventions.NoReservedKeywordParameterNames -- short test arrays and data providers.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the log table.

/**
 * Checks, storing and expanding.
 */
class RulesTest extends WP_UnitTestCase {

	public function set_up() {
		global $wpdb;
		Lifecycle::ensure();
		parent::set_up();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}perfheadless_log" );
		$this->set_permalink_structure( '/%postname%/' );
		Resolver::flush();
		Rules::flush();
	}

	public function tear_down() {
		Resolver::flush();
		Rules::flush();
		parent::tear_down();
	}

	private function rule( array $paths, array $tags = array(), string $type = 'post' ): array {
		return array(
			$type => array(
				'paths' => $paths,
				'tags'  => $tags,
			),
		);
	}

	/**
	 * @dataProvider refusals
	 */
	public function test_refusals_return_their_reason_and_store_nothing( array $rules, string $reason, string $list, int $line ) {
		$result = Rules::save( $rules );
		$this->assertWPError( $result );
		$this->assertSame( 'perfheadless_bad_rule', $result->get_error_code() );
		$this->assertSame( $reason, $result->get_error_message() );
		$this->assertSame( $list, $result->get_error_data()['list'] );
		$this->assertSame( $line, $result->get_error_data()['line'] );
		$this->assertFalse( get_option( Rules::OPTION ) );
	}

	public function refusals(): array {
		$many  = array_map( fn( $i ) => "/p$i/", range( 1, 11 ) );
		$types = array();
		for ( $i = 0; $i < 21; $i++ ) {
			$types[ "t$i" ] = array();
		}
		return array(
			'unknown placeholder' => array( array( 'post' => array( 'paths' => array( '/x/{nope}/' ) ) ), 'Use only {id}, {type}, {slug}, {path}, {parent_path}, {year} and {month}', 'paths', 1 ),
			'no leading slash'    => array( array( 'post' => array( 'paths' => array( '/ok/', 'x/{id}/' ) ) ), 'A path starts with /', 'paths', 2 ),
			'query string'        => array( array( 'post' => array( 'paths' => array( '/x/?y={id}/' ) ) ), 'A path has no ?, # or spaces', 'paths', 1 ),
			'eleven paths'        => array( array( 'post' => array( 'paths' => $many ) ), 'At most 10 patterns per list', 'paths', 11 ),
			'tag with a space'    => array( array( 'post' => array( 'tags' => array( 'a b' ) ) ), 'A tag is 1 to 256 characters with no spaces', 'tags', 1 ),
			'path in a tag'       => array( array( 'post' => array( 'tags' => array( 'x{path}' ) ) ), 'Use only {id}, {type}, {slug}, {path}, {parent_path}, {year} and {month}', 'tags', 1 ),
			'untracked type'      => array( array( 'nope' => array( 'paths' => array( '/x/' ) ) ), 'This post type is not tracked now', '', 0 ),
			'21 types'            => array( $types, 'At most 20 post types can have a rule', '', 0 ),
		);
	}

	public function test_save_then_empty_boxes_deletes_the_option() {
		$saved = Rules::save( $this->rule( array( ' /blog/{slug}/ ', '' ), array( 'slug-{slug}' ) ) );
		$this->assertSame( array( 'post' => array( 'paths' => array( '/blog/{slug}/' ), 'tags' => array( 'slug-{slug}' ) ) ), $saved );
		$this->assertSame( $saved, get_option( Rules::OPTION ) );

		$this->assertSame( array(), Rules::save( $this->rule( array(), array() ) ) );
		$this->assertFalse( get_option( Rules::OPTION ) );
	}

	public function test_a_stored_rule_for_an_untracked_type_stays() {
		register_post_type( 'book', array( 'public' => true ) );
		Resolver::flush();
		$this->assertIsArray( Rules::save( $this->rule( array( '/b/{slug}/' ), array(), 'book' ) ) );
		unregister_post_type( 'book' );
		Resolver::flush();
		$this->assertIsArray( Rules::save( $this->rule( array( '/c/{slug}/' ), array(), 'book' ) ) );
	}

	public function test_parent_path_expands_with_and_without_a_parent() {
		Rules::save( $this->rule( array( '{parent_path}/team/{slug}/' ), array( 'y{year}-{month}-{id}-{type}' ), 'page' ) );
		$parent = self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'about' ) );
		$child  = get_post( self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'us', 'post_parent' => $parent, 'post_date' => '2026-03-05 10:00:00' ) ) );
		$alone  = get_post( self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'us' ) ) );

		$this->assertSame( array( '/about/team/us/' ), Rules::extras( $child )['paths'] );
		$this->assertSame( array( 'y2026-03-' . $child->ID . '-page' ), Rules::extras( $child )['tags'] );
		$this->assertSame( array( '/team/us/' ), Rules::extras( $alone )['paths'] );
	}

	public function test_a_bad_expansion_is_skipped_with_one_event() {
		global $wpdb;
		Rules::save( $this->rule( array( '/{slug}/x/' ) ) );
		$post            = get_post( self::factory()->post->create() );
		$post->post_name = '';

		$this->assertSame( array(), Rules::extras( $post )['paths'] );
		$this->assertSame( array(), Rules::extras( $post )['paths'] );
		$this->assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}perfheadless_log WHERE type = 'rule'" ) );
	}
}
