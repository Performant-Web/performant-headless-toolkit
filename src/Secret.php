<?php
/**
 * The shared secret: store, replace, delete and sign with it (SPEC F1, §13).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit;

use Performant\HeadlessToolkit\Core\Settings;

/**
 * The only class that reads the secret. No method returns it and no property holds it (SPEC Must never 3).
 */
final class Secret {

	public const OPTION = 'perfheadless_secret';

	/**
	 * Shown where a refused value is reported; translate where it is shown.
	 */
	public const RULE_MESSAGE = 'Use 32 to 128 characters, without spaces';

	/**
	 * Returns the current unix time; tests pass a fixed one.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Build with an optional clock.
	 *
	 * @param callable|null $clock Returns the unix time. Defaults to time().
	 */
	public function __construct( ?callable $clock = null ) {
		$this->clock = $clock ?? 'time';
	}

	/**
	 * Whether a value is 32 to 128 printable ASCII characters without spaces.
	 *
	 * @param string $value The candidate secret.
	 */
	public function is_valid( string $value ): bool {
		// \z, not $: PCRE's $ also matches before a final newline, which would let "...\n" through.
		return 1 === preg_match( '/^[\x21-\x7E]{32,128}\z/', $value );
	}

	/**
	 * Save a secret (autoload off). An invalid value is refused and nothing is stored.
	 *
	 * @param string $value The secret.
	 */
	public function store( string $value ): bool {
		if ( ! $this->is_valid( $value ) ) {
			return false;
		}

		// Delete first so a changed autoload flag can't be kept from an earlier save.
		delete_option( self::OPTION );
		add_option( self::OPTION, $value, '', false );
		Settings::update( array( 'has_secret' => true ) );
		Settings::update_state( array( 'secret_set' => (int) call_user_func( $this->clock ) ) );

		return true;
	}

	/**
	 * Whether a secret is saved; reads the autoloaded settings, so no query.
	 */
	public function exists(): bool {
		return (bool) Settings::get()['has_secret'];
	}

	/**
	 * Remove the secret.
	 */
	public function delete(): void {
		delete_option( self::OPTION );
		Settings::update( array( 'has_secret' => false ) );
		Settings::update_state( array( 'secret_set' => null ) );
	}

	/**
	 * The X-Performant-Signature header value for a request body: t=<time>,v1=<hex>.
	 *
	 * @param string   $body The exact request body.
	 * @param int|null $time Unix time; defaults to the clock.
	 * @throws \LogicException When no secret is stored.
	 */
	public function sign( string $body, ?int $time = null ): string {
		$secret = get_option( self::OPTION, '' );
		if ( ! is_string( $secret ) || '' === $secret ) {
			throw new \LogicException( 'No secret is stored; check exists() first.' );
		}

		$time ??= (int) call_user_func( $this->clock );

		return 't=' . $time . ',v1=' . hash_hmac( 'sha256', $time . '.' . $body, $secret );
	}
}
