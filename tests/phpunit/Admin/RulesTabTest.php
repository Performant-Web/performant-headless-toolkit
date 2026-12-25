<?php
/**
 * Covers Admin\RulesTab: the states, the save, the refusal as typed, the preview and the budget (SPEC F7, §10b).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Admin;

use Performant\HeadlessToolkit\Admin\RulesTab;
use Performant\HeadlessToolkit\Admin\Screen;
use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Changes\Resolver;
use Performant\HeadlessToolkit\Changes\Rules;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Tests\Lab;
use Performant\HeadlessToolkit\Tests\LabTestCase;

// phpcs:disable WordPress.Security.NonceVerification, WordPress.NamingConventions.PrefixAllGlobals -- tests post forms by hand.

/**
 * Drives the Paths and tags tab the way a form post and a page load do.
 */
class RulesTabTest extends LabTestCase {

	/**
	 * SQL of ours seen while rendering.
	 *
	 * @var string[]
	 */
	private array $ours = array();

	public function set_up() {
		parent::set_up();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Rules::OPTION );
		update_option( 'permalink_structure', '/blog/%postname%/' );
		Rules::flush();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_POST = array();
		$_GET  = array();
		remove_filter( 'query', array( $this, 'collect' ) );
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

	private function connect( bool $refresh = true ): void {
		update_option(
			Settings::OPTION,
			array(
				'frontend_url' => Lab::url(),
				'refresh_on'   => $refresh,
			)
		);
		( new Secret() )->store( str_repeat( 'a', 64 ) );
	}

	private function html( ?Screen $screen = null ): string {
		$_GET = array( 'tab' => 'rules' );
		ob_start();
		( $screen ?? new Screen() )->render();
		return (string) ob_get_clean();
	}

	private function box( string $paths, string $tags = '' ): array {
		return array(
			'paths' => $paths,
			'tags'  => $tags,
		);
	}

	private function make_post( string $name, string $date ): void {
		self::factory()->post->create(
			array(
				'post_name' => $name,
				'post_date' => $date,
			)
		);
	}

	private function save( array $rules ): Screen {
		$_POST    = array(
			'perfheadless_action' => 'perfheadless_rules_save',
			'rules'               => $rules,
			'_wpnonce'            => wp_create_nonce( 'perfheadless_rules_save' ),
		);
		$_REQUEST = $_POST;
		$screen   = new Screen();
		$screen->load();
		return $screen;
	}

	public function test_not_connected_shows_the_empty_state_and_no_form(): void {
		$html = $this->html();
		$this->assertStringContainsString( 'Not connected yet.', $html );
		$this->assertStringNotContainsString( 'perfheadless_rules_save', $html );
	}

	public function test_connected_with_no_rules_shows_the_text_and_a_row_per_type(): void {
		$this->connect();
		$html = $this->html();
		$this->assertStringContainsString( 'No extra paths or tags. Every change sends', $html );
		$this->assertSame( count( Resolver::post_types() ), substr_count( $html, '[paths]"' ) );
		$this->assertStringNotContainsString( 'Refresh is off', $html );
	}

	public function test_refresh_off_says_the_rules_are_not_used(): void {
		$this->connect( false );
		$this->assertStringContainsString( 'Refresh is off, so these rules are not used now.', $this->html() );
	}

	public function test_a_rule_of_an_untracked_type_is_disabled_and_kept_on_save(): void {
		$this->connect();
		update_option(
			Rules::OPTION,
			array(
				'gone' => array(
					'paths' => array( '/gone/{id}/' ),
					'tags'  => array(),
				),
			)
		);
		$html = $this->html();
		$this->assertMatchesRegularExpression( '/name="rules\[gone\]\[paths\]"[^>]* disabled>/', $html );
		$this->assertStringContainsString( 'This post type is not tracked now', $html );

		$this->save( array( 'post' => $this->box( '/blog/{slug}/' ) ) );
		$stored = Rules::get();
		$this->assertSame( array( '/gone/{id}/' ), $stored['gone']['paths'] );
		$this->assertSame( array( '/blog/{slug}/' ), $stored['post']['paths'] );
	}

	public function test_a_refusal_names_the_line_keeps_the_typed_text_and_stores_nothing(): void {
		$this->connect();
		$html = $this->html( $this->save( array( 'post' => $this->box( '/x/{nope}/' ) ) ) );
		$this->assertStringContainsString( 'Posts, Paths line 1: Use only {id}, {type}, {slug}, {path}, {parent_path}, {year} and {month}', $html );
		$this->assertStringContainsString( '>/x/{nope}/</textarea>', $html );
		$this->assertFalse( get_option( Rules::OPTION, false ) );
	}

	public function test_a_valid_save_stores_and_previews_the_newest_post(): void {
		$this->connect();
		$this->make_post( 'old', '2020-01-01 00:00:00' );
		$this->make_post( 'hello', '2024-01-01 00:00:00' );
		$html = $this->html( $this->save( array( 'post' => $this->box( "  /blog/{slug}/ \n\n", "post-{id}\n" ) ) ) );
		$this->assertStringContainsString( 'Saved.', $html );
		$this->assertSame( array( '/blog/{slug}/' ), Rules::get()['post']['paths'] );
		$this->assertMatchesRegularExpression( '#Example for [^<]*: /blog/hello/, post-\d+<#', $html );
	}

	public function test_a_type_with_a_rule_and_no_posts_says_so(): void {
		$this->connect();
		$this->save( array( 'page' => $this->box( '/p/{slug}/' ) ) );
		$this->assertStringContainsString( 'No published Pages yet.', $this->html() );
	}

	public function test_a_subscriber_is_refused_with_403(): void {
		$this->connect();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		try {
			$this->save( array( 'post' => $this->box( '/a/' ) ) );
			$this->fail( 'A subscriber must be refused.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
		$this->assertFalse( get_option( Rules::OPTION, false ) );
	}

	public function test_twenty_rules_render_in_two_queries_of_ours_or_fewer(): void {
		$this->connect();
		$rules = array();
		for ( $i = 1; $i <= 20; $i++ ) {
			$rules[ 'type' . $i ] = array(
				'paths' => array( '/t' . $i . '/{id}/' ),
				'tags'  => array( 't' . $i ),
			);
		}
		update_option( Rules::OPTION, $rules, false );
		wp_cache_flush();
		wp_get_theme()->get( 'Name' );
		get_site_option( 'active_sitewide_plugins' );
		add_filter( 'query', array( $this, 'collect' ) );
		ob_start();
		( new RulesTab( new Connection( new Secret() ) ) )->render();
		ob_end_clean();
		$this->assertLessThanOrEqual( 2, count( $this->ours ), implode( "\n", $this->ours ) );
	}
}
