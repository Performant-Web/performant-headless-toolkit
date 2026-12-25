<?php
/**
 * Which switch a wp-config.php constant owns (SPEC F11). Reads defined() and constant() only: no query, no option.
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit;

/**
 * Static and stateless. A constant owns its switch only when it is a real boolean.
 */
final class SwitchConstants {

	private const SWITCHES = array( 'preview_on', 'refresh_on', 'redirects_on', 'public_redirect_on' );

	/**
	 * The constant's name for a switch, like PERFHEADLESS_REFRESH_ON.
	 *
	 * @param string $key The switch key, like refresh_on.
	 */
	public static function name( string $key ): string {
		return 'PERFHEADLESS_' . strtoupper( $key );
	}

	/**
	 * The constant's value when it is defined and a real boolean, else null.
	 *
	 * @param string $key The switch key.
	 */
	public static function owner( string $key ): ?bool {
		if ( ! in_array( $key, self::SWITCHES, true ) || ! defined( self::name( $key ) ) ) {
			return null;
		}
		$value = constant( self::name( $key ) );

		return is_bool( $value ) ? $value : null;
	}

	/**
	 * Every owned switch with the constant's value.
	 *
	 * @return array<string, bool>
	 */
	public static function owned(): array {
		$owned = array();
		foreach ( self::SWITCHES as $key ) {
			$value = self::owner( $key );
			if ( null !== $value ) {
				$owned[ $key ] = $value;
			}
		}

		return $owned;
	}

	/**
	 * Names of the constants that are defined but not a boolean.
	 *
	 * @return string[]
	 */
	public static function wrong(): array {
		$wrong = array();
		foreach ( self::SWITCHES as $key ) {
			if ( defined( self::name( $key ) ) && null === self::owner( $key ) ) {
				$wrong[] = self::name( $key );
			}
		}

		return $wrong;
	}

	/**
	 * The value in force: the constant's when it owns the switch, else the stored one.
	 *
	 * @param string $key The switch key.
	 * @param bool   $stored The stored value.
	 */
	public static function effective( string $key, bool $stored ): bool {
		return self::owner( $key ) ?? $stored;
	}

	/**
	 * The effective value of a switch, read from the saved settings.
	 *
	 * @param string $key The switch key.
	 */
	public static function effective_setting( string $key ): bool {
		$owner = self::owner( $key );

		return $owner ?? (bool) Core\Settings::get()[ $key ];
	}
}
