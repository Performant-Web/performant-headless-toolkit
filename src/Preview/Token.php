<?php
/**
 * Preview tokens: make and verify (SPEC F2 "The token").
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Preview;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A signed, short-lived claim that one user may preview one post. Nothing is stored.
 */
final class Token {

	private const DEFAULT_TTL = 900;

	/**
	 * The clock.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param callable|null $clock Returns a Unix time; tests move it.
	 */
	public function __construct( ?callable $clock = null ) {
		$this->clock = $clock ?? 'time';
	}

	/**
	 * Make a token for a user and a post.
	 *
	 * @param int $post_id The post.
	 * @param int $user_id The user who may preview it.
	 */
	public function make( int $post_id, int $user_id ): string {
		$json    = wp_json_encode(
			array(
				'v' => 1,
				'p' => $post_id,
				'u' => $user_id,
				'e' => (int) ( $this->clock )() + $this->ttl(),
			)
		);
		$payload = self::encode( (string) $json );

		return $payload . '.' . self::encode( $this->sign( $payload ) );
	}

	/**
	 * Check a token. The signature is checked before the payload is read.
	 *
	 * @param string $token The token as received.
	 * @return array{post: int, user: int, expires: int}|WP_Error
	 */
	public function verify( string $token ) {
		$invalid = new WP_Error( 'perfheadless_token_invalid', 'The preview link is not valid.' );
		$parts   = explode( '.', $token );
		if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
			return $invalid;
		}

		$signature = self::decode( $parts[1] );
		if ( null === $signature || ! hash_equals( $this->sign( $parts[0] ), $signature ) ) {
			return $invalid;
		}

		$json = self::decode( $parts[0] );
		$data = null === $json ? null : json_decode( $json, true );
		if ( ! is_array( $data ) || 1 !== ( $data['v'] ?? null ) ) {
			return $invalid;
		}
		foreach ( array( 'p', 'u', 'e' ) as $key ) {
			if ( ! isset( $data[ $key ] ) || ! is_int( $data[ $key ] ) || $data[ $key ] < 1 ) {
				return $invalid;
			}
		}

		if ( (int) ( $this->clock )() > $data['e'] ) {
			return new WP_Error( 'perfheadless_token_expired', 'The preview link has expired. Preview again from WordPress.' );
		}

		return array(
			'post'    => $data['p'],
			'user'    => $data['u'],
			'expires' => $data['e'],
		);
	}

	/**
	 * Seconds a token lives: the filter, ignored unless a whole number from 60 to 3,600.
	 */
	private function ttl(): int {
		$ttl = apply_filters( 'perfheadless_preview_ttl', self::DEFAULT_TTL );

		return is_int( $ttl ) && $ttl >= 60 && $ttl <= 3600 ? $ttl : self::DEFAULT_TTL;
	}

	/**
	 * The raw HMAC of a payload segment, keyed per site so a token from one site fails on another.
	 *
	 * @param string $payload The encoded payload.
	 */
	private function sign( string $payload ): string {
		$key = hash_hmac( 'sha256', 'perfheadless-preview-' . get_current_blog_id(), wp_salt( 'auth' ) );

		return hash_hmac( 'sha256', $payload, $key, true );
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $data Raw bytes.
	 */
	private static function encode( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- not obfuscation.
	}

	/**
	 * Decode base64url without padding; null when the text isn't base64url.
	 *
	 * @param string $text Encoded text.
	 */
	private static function decode( string $text ): ?string {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]+$/', $text ) ) {
			return null;
		}
		$raw = base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- not obfuscation.

		// Reject a non-canonical last character (its unused bits), so one token has one spelling.
		return false === $raw || self::encode( $raw ) !== $text ? null : $raw;
	}
}
