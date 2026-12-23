<?php
/**
 * Covers Secret: storing, validating, deleting and signing (SPEC F1, Must never 3).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Secret;
use WP_UnitTestCase;

/**
 * Covers the Secret class.
 */
class SecretTest extends WP_UnitTestCase {

	private const NOW = 1700000000;

	/**
	 * Start from a site with nothing stored.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
	}

	private function secret(): Secret {
		return new Secret( static fn() => self::NOW );
	}

	private function fixture(): array {
		return json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/signatures.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_fixture_cases_sign_to_their_signature() {
		$fixture = $this->fixture();
		$this->assertGreaterThanOrEqual( 4, count( $fixture['cases'] ) );
		$secret = $this->secret();
		$this->assertTrue( $secret->store( $fixture['secret'] ) );

		foreach ( $fixture['cases'] as $case ) {
			$this->assertSame( $case['signature'], $secret->sign( $case['body'], $case['time'] ) );
		}
	}

	public function test_sign_defaults_to_the_clock() {
		$secret = $this->secret();
		$secret->store( str_repeat( 'a', 32 ) );
		$this->assertStringStartsWith( 't=' . self::NOW . ',v1=', $secret->sign( '{}' ) );
	}

	public function test_invalid_values_are_refused_and_nothing_is_stored() {
		$secret = $this->secret();
		$values = array(
			str_repeat( 'a', 31 ),
			str_repeat( 'a', 129 ),
			str_repeat( 'a', 15 ) . ' ' . str_repeat( 'a', 16 ),
			str_repeat( 'a', 31 ) . 'é',
			str_repeat( 'a', 31 ) . "\n",
			str_repeat( 'a', 32 ) . "\n",
			str_repeat( 'a', 128 ) . "\n",
		);
		foreach ( $values as $value ) {
			$this->assertFalse( $secret->is_valid( $value ) );
			$this->assertFalse( $secret->store( $value ) );
		}
		$this->assertFalse( get_option( Secret::OPTION ) );
		$this->assertFalse( $secret->exists() );
		$this->assertNull( Settings::state()['secret_set'] );
	}

	public function test_valid_values_are_stored_with_autoload_off() {
		$secret = $this->secret();
		foreach ( array( 32, 128 ) as $length ) {
			$this->assertTrue( $secret->store( str_repeat( 'b', $length ) ) );
			$this->assertArrayNotHasKey( Secret::OPTION, wp_load_alloptions( true ) );
			$this->assertTrue( $secret->exists() );
			$this->assertTrue( Settings::get()['has_secret'] );
			$this->assertSame( self::NOW, Settings::state()['secret_set'] );
		}
	}

	public function test_delete_removes_the_secret() {
		$secret = $this->secret();
		$secret->store( str_repeat( 'c', 40 ) );
		$secret->delete();
		$this->assertFalse( get_option( Secret::OPTION ) );
		$this->assertFalse( $secret->exists() );
		$this->assertNull( Settings::state()['secret_set'] );
	}

	public function test_sign_without_a_secret_throws() {
		$this->expectException( \LogicException::class );
		$this->secret()->sign( '{}' );
	}

	public function test_the_secret_is_not_exposed() {
		$value  = 'Zq9-unique-secret-value-for-leak-test';
		$secret = $this->secret();
		$secret->store( $value );

		$this->assertStringNotContainsString( $value, var_export( $secret, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		$this->assertStringNotContainsString( $value, print_r( $secret, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		$this->assertStringNotContainsString( $value, wp_json_encode( Settings::get() ) );
		$this->assertStringNotContainsString( $value, wp_json_encode( Settings::state() ) );
	}
}
