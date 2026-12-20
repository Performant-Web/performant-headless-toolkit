<?php
/**
 * The shared secret: stored, replaced, deleted and used to sign calls to the frontend (SPEC F1, §13).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit;

use LogicException;
use Performant\HeadlessToolkit\Core\Settings;

/**
 * The only class that reads the secret. It never returns it, and it holds no copy: each call reads the option.
 */
final class Secret {

	public const OPTION = 'perfheadless_secret';

	/**
	 * The refusal text shown when a value breaks the rule. Translated where it is shown.
	 */
	public const RULE_MESSAGE = 'Use 32 to 128 characters, without spaces';

	/**
	 * Printable ASCII without spaces, 32 to 128 characters. D stops a trailing newline from passing.
	 */
	private const PATTERN = '/^[\x21-\x7E]{32,128}$/D';

	/**
	 * Returns the current time in seconds. Tests pass a fixed clock; the default is the real one.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Build the signer.
	 *
	 * @param callable|null $clock Returns the current Unix time; defaults to time().
	 */
	public function __construct( ?callable $clock = null ) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * Whether a value meets the rule (SPEC F1).
	 *
	 * @param string $value The value offered.
	 */
	public function is_valid( string $value ): bool {
		return 1 === preg_match( self::PATTERN, $value );
	}

	/**
	 * Save a valid secret, not autoloaded, and record when it was set. An invalid value is refused and nothing is stored.
	 *
	 * @param string $value The new secret.
	 * @return bool False when the value breaks the rule.
	 */
	public function store( string $value ): bool {
		if ( ! $this->is_valid( $value ) ) {
			return false;
		}

		update_option( self::OPTION, $value, false );
		Settings::update( array( 'has_secret' => true ) );
		Settings::update_state( array( 'secret_set' => $this->now() ) );

		return true;
	}

	/**
	 * Whether a secret is saved, read from the autoloaded settings without a query.
	 */
	public function exists(): bool {
		return true === Settings::get()['has_secret'];
	}

	/**
	 * Remove the secret and clear what the settings say about it.
	 */
	public function delete(): void {
		delete_option( self::OPTION );
		Settings::update( array( 'has_secret' => false ) );
		Settings::update_state( array( 'secret_set' => null ) );
	}

	/**
	 * The value of the X-Performant-Signature header for a body: t=<time>,v1=<HMAC-SHA256 of "<time>.<body>">.
	 *
	 * @param string   $body The request body, exactly as it is sent.
	 * @param int|null $time The Unix time to sign with; defaults to the clock.
	 * @throws LogicException When no secret is saved; callers check exists() first.
	 */
	public function sign( string $body, ?int $time = null ): string {
		$key = get_option( self::OPTION, '' );
		if ( ! is_string( $key ) || '' === $key ) {
			throw new LogicException( 'No secret is saved.' );
		}

		$time ??= $this->now();

		return 't=' . $time . ',v1=' . hash_hmac( 'sha256', $time . '.' . $body, $key );
	}

	/**
	 * The current time from the clock.
	 */
	private function now(): int {
		return (int) call_user_func( $this->clock );
	}
}
