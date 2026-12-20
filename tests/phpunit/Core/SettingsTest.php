<?php
/**
 * Covers Core\Settings: the autoloaded settings option and the autoload-off run state option (SPEC §9, §10).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Core;

use Performant\HeadlessToolkit\Core\Settings;
use WP_UnitTestCase;

/**
 * Covers Settings::get(), update(), state() and update_state().
 */
class SettingsTest extends WP_UnitTestCase {

	/**
	 * Remove both options so each test starts from a site with nothing stored.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
	}

	public function test_defaults_are_returned_when_nothing_is_stored() {
		$expected = array(
			'frontend_url'       => '',
			'revalidate_route'   => '/api/revalidate',
			'preview_route'      => '/api/draft',
			'preview_on'         => false,
			'refresh_on'         => false,
			'redirects_on'       => false,
			'public_redirect_on' => false,
			'has_secret'         => false,
		);
		$this->assertSame( $expected, Settings::get() );
	}

	public function test_reading_writes_nothing() {
		Settings::get();
		Settings::state();
		$this->assertFalse( get_option( Settings::OPTION ) );
		$this->assertFalse( get_option( Settings::STATE_OPTION ) );
	}

	public function test_update_coerces_types_and_drops_unknown_keys() {
		Settings::update(
			array(
				'refresh_on' => '1',
				'bogus'      => 1,
			)
		);

		$settings = Settings::get();
		$this->assertTrue( $settings['refresh_on'] );
		$this->assertArrayNotHasKey( 'bogus', $settings );
		$this->assertArrayNotHasKey( 'bogus', get_option( Settings::OPTION ) );
	}

	public function test_update_keeps_keys_it_was_not_given() {
		Settings::update( array( 'frontend_url' => 'https://example.test' ) );
		Settings::update( array( 'preview_on' => true ) );

		$settings = Settings::get();
		$this->assertSame( 'https://example.test', $settings['frontend_url'] );
		$this->assertTrue( $settings['preview_on'] );
	}

	public function test_settings_option_is_autoloaded() {
		Settings::update( array( 'refresh_on' => true ) );
		$this->assertArrayHasKey( Settings::OPTION, wp_load_alloptions() );
	}

	public function test_state_option_is_not_autoloaded() {
		Settings::update_state( array( 'secret_set' => 1700000000 ) );
		$this->assertArrayNotHasKey( Settings::STATE_OPTION, wp_load_alloptions() );
	}

	public function test_state_defaults_when_nothing_is_stored() {
		$expected = array(
			'last_call'   => null,
			'last_sent'   => null,
			'secret_set'  => null,
			'table_error' => null,
		);
		$this->assertSame( $expected, Settings::state() );
	}

	public function test_state_round_trips_each_key() {
		$call = array(
			'kind'  => 'change',
			'code'  => 200,
			'error' => '',
			'time'  => 1700000100,
		);
		Settings::update_state(
			array(
				'last_call'   => $call,
				'last_sent'   => 1700000200,
				'secret_set'  => 1700000300,
				'table_error' => 'Table missing',
			)
		);

		$state = Settings::state();
		$this->assertSame( $call, $state['last_call'] );
		$this->assertSame( 1700000200, $state['last_sent'] );
		$this->assertSame( 1700000300, $state['secret_set'] );
		$this->assertSame( 'Table missing', $state['table_error'] );
	}

	public function test_state_null_clears_one_key() {
		Settings::update_state(
			array(
				'table_error' => 'Table missing',
				'last_sent'   => 1700000200,
			)
		);
		Settings::update_state( array( 'table_error' => null ) );

		$state = Settings::state();
		$this->assertNull( $state['table_error'] );
		$this->assertSame( 1700000200, $state['last_sent'] );
	}

	public function test_corrupt_settings_value_reads_as_defaults() {
		update_option( Settings::OPTION, 'not an array' );
		$this->assertFalse( Settings::get()['refresh_on'] );
		$this->assertSame( '/api/draft', Settings::get()['preview_route'] );
	}

	public function test_corrupt_state_value_reads_as_defaults() {
		update_option( Settings::STATE_OPTION, '{not json' );
		$expected = array(
			'last_call'   => null,
			'last_sent'   => null,
			'secret_set'  => null,
			'table_error' => null,
		);
		$this->assertSame( $expected, Settings::state() );
	}

	public function test_both_autoloaded_values_stay_under_the_budget() {
		$longest = array(
			'frontend_url'       => 'https://' . str_repeat( 'a', 187 ) . '.test',
			'revalidate_route'   => '/' . str_repeat( 'r', 99 ),
			'preview_route'      => '/' . str_repeat( 'p', 99 ),
			'preview_on'         => true,
			'refresh_on'         => true,
			'redirects_on'       => true,
			'public_redirect_on' => true,
			'has_secret'         => true,
		);
		Settings::update( $longest );
		update_option( 'perfheadless_db_version', '1' );

		$size = strlen( maybe_serialize( get_option( Settings::OPTION ) ) )
			+ strlen( maybe_serialize( get_option( 'perfheadless_db_version' ) ) );
		$this->assertLessThan( 800, $size );
	}
}
