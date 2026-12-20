<?php
/**
 * Covers Secret: storing, validating, deleting and signing with the shared secret (SPEC F1, §12, §13).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use LogicException;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Secret;
use WP_UnitTestCase;

/**
 * The signature fixture is shared with the examples' test, so both sides agree on the format.
 */
class SecretTest extends WP_UnitTestCase {

	private const CLOCK_TIME = 1767225600;

	/**
	 * Remove the secret and the settings so each test starts from a site with nothing stored.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( Secret::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE_OPTION );
	}

	/**
	 * A Secret whose clock always reads the fixed time.
	 */
	private function secret(): Secret {
		return new Secret( static fn(): int => self::CLOCK_TIME );
	}

	/**
	 * The shared fixture: a test secret and cases of time, body and expected header value.
	 *
	 * @return array<string, mixed>
	 */
	private function fixture(): array {
		$json = file_get_contents( dirname( __DIR__ ) . '/fixtures/signatures.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return json_decode( (string) $json, true );
	}

	public function test_every_fixture_case_signs_to_its_expected_signature() {
		$fixture = $this->fixture();
		$this->assertNotEmpty( $fixture['cases'] );

		$secret = $this->secret();
		$this->assertTrue( $secret->store( $fixture['secret'] ) );

		foreach ( $fixture['cases'] as $case ) {
			$this->assertSame(
				$case['signature'],
				$secret->sign( $case['body'], $case['time'] ),
				$case['description']
			);
		}
	}

	public function test_sign_defaults_to_the_clock_time() {
		$fixture = $this->fixture();
		$secret  = $this->secret();
		$secret->store( $fixture['secret'] );

		$body = '{"event":"test"}';
		$this->assertSame( 't=' . self::CLOCK_TIME . ',v1=' . hash_hmac( 'sha256', self::CLOCK_TIME . '.' . $body, $fixture['secret'] ), $secret->sign( $body ) );
	}

	/**
	 * Values the rule refuses are not stored.
	 *
	 * @dataProvider invalid_values
	 *
	 * @param string $value The value offered.
	 */
	public function test_invalid_values_are_refused_and_nothing_is_stored( string $value ) {
		$secret = $this->secret();

		$this->assertFalse( $secret->is_valid( $value ) );
		$this->assertFalse( $secret->store( $value ) );
		$this->assertFalse( get_option( Secret::OPTION ) );
		$this->assertFalse( $secret->exists() );
	}

	/**
	 * Values the rule refuses.
	 *
	 * @return array<string, array<string>>
	 */
	public function invalid_values(): array {
		return array(
			'31 characters'        => array( str_repeat( 'a', 31 ) ),
			'129 characters'       => array( str_repeat( 'a', 129 ) ),
			'a space inside'       => array( str_repeat( 'a', 15 ) . ' ' . str_repeat( 'a', 16 ) ),
			'a non-ASCII letter'   => array( str_repeat( 'a', 31 ) . "\u{00e9}" ),
			'a newline at the end' => array( str_repeat( 'a', 32 ) . "\n" ),
		);
	}

	/**
	 * A stored value is kept out of autoload and sets the state.
	 *
	 * @dataProvider valid_lengths
	 *
	 * @param int $length The length of the value offered.
	 */
	public function test_valid_values_are_stored_with_state_and_no_autoload( int $length ) {
		$value  = str_repeat( 'k', $length );
		$secret = $this->secret();

		$this->assertTrue( $secret->is_valid( $value ) );
		$this->assertTrue( $secret->store( $value ) );
		$this->assertSame( $value, get_option( Secret::OPTION ) );
		$this->assertArrayNotHasKey( Secret::OPTION, wp_load_alloptions() );
		$this->assertTrue( $secret->exists() );

		$settings = Settings::get();
		$this->assertTrue( $settings['has_secret'] );
		$this->assertSame( self::CLOCK_TIME, Settings::state()['secret_set'] );
	}

	/**
	 * Lengths at the two ends of the rule.
	 *
	 * @return array<string, array<int>>
	 */
	public function valid_lengths(): array {
		return array(
			'32 characters'  => array( 32 ),
			'128 characters' => array( 128 ),
		);
	}

	public function test_delete_removes_the_secret_and_clears_its_state() {
		$secret = $this->secret();
		$secret->store( str_repeat( 'k', 32 ) );

		$secret->delete();

		$this->assertFalse( get_option( Secret::OPTION ) );
		$this->assertFalse( $secret->exists() );
		$this->assertFalse( Settings::get()['has_secret'] );
		$this->assertNull( Settings::state()['secret_set'] );
	}

	public function test_sign_without_a_secret_throws() {
		$this->expectException( LogicException::class );

		$this->secret()->sign( '{"event":"test"}' );
	}

	public function test_the_secret_is_not_visible_in_the_object_or_the_settings() {
		$value  = str_repeat( 'Z', 40 );
		$secret = $this->secret();
		$secret->store( $value );

		$this->assertStringNotContainsString( $value, var_export( $secret, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		$this->assertStringNotContainsString( $value, print_r( $secret, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
		$this->assertStringNotContainsString( $value, wp_json_encode( Settings::get() ) );
		$this->assertStringNotContainsString( $value, wp_json_encode( Settings::state() ) );
	}
}
