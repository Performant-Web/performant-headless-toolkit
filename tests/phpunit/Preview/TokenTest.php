<?php
/**
 * Covers Token: make and verify (SPEC F2 "The token").
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests\Preview;

use Performant\HeadlessToolkit\Preview\Token;
use WP_UnitTestCase;

/**
 * Covers the Token class.
 */
class TokenTest extends WP_UnitTestCase {

	/**
	 * The fixed clock.
	 *
	 * @var int
	 */
	private int $now = 1800000000;

	private function token(): Token {
		return new Token( fn() => $this->now );
	}

	private function b64( string $s ): string {
		return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	public function test_round_trip_and_expiry_edges(): void {
		$t     = $this->token();
		$token = $t->make( 123, 7 );
		$this->assertSame(
			array(
				'post'    => 123,
				'user'    => 7,
				'expires' => $this->now + 900,
			),
			$t->verify( $token )
		);
		$this->now += 900;
		$this->assertIsArray( $t->verify( $token ) );
		$this->now += 1;
		$this->assertSame( 'perfheadless_token_expired', $t->verify( $token )->get_error_code() );
	}

	public function test_payload_is_json_in_order(): void {
		$payload = explode( '.', $this->token()->make( 123, 7 ) )[0];
		$this->assertSame( '{"v":1,"p":123,"u":7,"e":' . ( $this->now + 900 ) . '}', base64_decode( strtr( $payload, '-_', '+/' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reading our own payload.
	}

	/**
	 * Segment and position (-1 for last) of the character to change.
	 *
	 * @return array<string, array<int, int>>
	 */
	public function changed_characters(): array {
		return array(
			'payload first' => array( 0, 0 ),
			'payload last'  => array( 0, -1 ),
			'sig first'     => array( 1, 0 ),
			'sig last'      => array( 1, -1 ),
		);
	}

	/**
	 * A changed character in either segment makes the token invalid.
	 *
	 * @dataProvider changed_characters
	 * @param int $seg Segment.
	 * @param int $pos Position, -1 for last.
	 */
	public function test_changed_character_is_invalid( int $seg, int $pos ): void {
		$t     = $this->token();
		$parts = explode( '.', $t->make( 123, 7 ) );
		$pos   = -1 === $pos ? strlen( $parts[ $seg ] ) - 1 : $pos;
		$char  = $parts[ $seg ][ $pos ];

		$parts[ $seg ][ $pos ] = 'A' === $char ? 'B' : 'A';
		$this->assertSame( 'perfheadless_token_invalid', $t->verify( implode( '.', $parts ) )->get_error_code() );
	}

	public function test_malformed_tokens_are_invalid(): void {
		$t     = $this->token();
		$valid = $t->make( 123, 7 );
		foreach ( array( '', 'nodot', $valid . '.' . $valid, '.x', 'x.', 'a$b.c$d', '!!!.???' ) as $bad ) {
			$this->assertSame( 'perfheadless_token_invalid', $t->verify( $bad )->get_error_code(), $bad );
		}
	}

	public function test_signed_payload_with_other_version_is_invalid(): void {
		$t       = $this->token();
		$payload = $this->b64( '{"v":2,"p":123,"u":7,"e":' . ( $this->now + 900 ) . '}' );
		$key     = hash_hmac( 'sha256', 'perfheadless-preview-' . get_current_blog_id(), wp_salt( 'auth' ) );
		$token   = $payload . '.' . $this->b64( hash_hmac( 'sha256', $payload, $key, true ) );
		$this->assertSame( 'perfheadless_token_invalid', $t->verify( $token )->get_error_code() );
	}

	/**
	 * Filter value and the seconds that result.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function ttls(): array {
		return array(
			'120'  => array( 120, 120 ),
			'30'   => array( 30, 900 ),
			'4000' => array( 4000, 900 ),
			'abc'  => array( 'abc', 900 ),
		);
	}

	/**
	 * The TTL filter is used when valid and ignored otherwise.
	 *
	 * @dataProvider ttls
	 * @param mixed $filtered What the filter returns.
	 * @param int   $expected Seconds used.
	 */
	public function test_ttl_filter( $filtered, int $expected ): void {
		add_filter( 'perfheadless_preview_ttl', fn() => $filtered );
		$t = $this->token();
		$this->assertSame( $this->now + $expected, $t->verify( $t->make( 1, 1 ) )['expires'] );
	}

	/**
	 * A token made on one site fails on another.
	 *
	 * @group multisite
	 */
	public function test_token_from_another_site_is_invalid(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$t     = $this->token();
		$token = $t->make( 123, 7 );
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		$code = $t->verify( $token )->get_error_code();
		restore_current_blog();
		$this->assertSame( 'perfheadless_token_invalid', $code );
	}
}
