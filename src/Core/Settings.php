<?php
/**
 * Typed settings and run state, each in one option (SPEC §9; CORE C2).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Core;

/**
 * Reads and writes perfheadless_settings (autoloaded, so "connected" costs no query) and perfheadless_state
 * (one JSON object, autoload off, read only by admin code). Validation of the address and routes belongs to
 * Connection; this class stores what it is given, after type coercion.
 */
final class Settings {

	public const OPTION = 'perfheadless_settings';

	public const STATE_OPTION = 'perfheadless_state';

	/**
	 * Defaults for every key in perfheadless_settings (SPEC F1). The default's type decides the coercion.
	 */
	private const DEFAULTS = array(
		'frontend_url'       => '',
		'revalidate_route'   => '/api/revalidate',
		'preview_route'      => '/api/draft',
		'preview_on'         => false,
		'refresh_on'         => false,
		'redirects_on'       => false,
		'public_redirect_on' => false,
		'has_secret'         => false,
	);

	/**
	 * Defaults for the run state. Each key is null when nothing has happened yet.
	 */
	private const STATE_DEFAULTS = array(
		'last_call'   => null,
		'last_sent'   => null,
		'secret_set'  => null,
		'table_error' => null,
	);

	/**
	 * Fields kept from a stored last call.
	 */
	private const CALL_FIELDS = array( 'kind', 'code', 'error', 'time' );

	/**
	 * The stored settings, merged over the defaults.
	 *
	 * @return array<string, string|bool>
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		return self::coerce( array_merge( self::DEFAULTS, array_intersect_key( $stored, self::DEFAULTS ) ) );
	}

	/**
	 * Merge the known keys of $changes into the stored settings and save them, autoloaded.
	 *
	 * @param array<string, mixed> $changes Keys to change; unknown keys are dropped.
	 */
	public static function update( array $changes ): void {
		$merged = array_merge( self::get(), array_intersect_key( $changes, self::DEFAULTS ) );

		update_option( self::OPTION, self::coerce( $merged ), true );
	}

	/**
	 * The run state, merged over its defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$raw     = get_option( self::STATE_OPTION, '' );
		$decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $decoded ) ) {
			return self::STATE_DEFAULTS;
		}

		return self::clean_state( array_merge( self::STATE_DEFAULTS, array_intersect_key( $decoded, self::STATE_DEFAULTS ) ) );
	}

	/**
	 * Merge the known keys of $changes into the run state and save it (autoload off). A null value clears a key.
	 *
	 * @param array<string, mixed> $changes Keys to change; unknown keys are dropped.
	 */
	public static function update_state( array $changes ): void {
		$merged = array_merge( self::state(), array_intersect_key( $changes, self::STATE_DEFAULTS ) );

		update_option( self::STATE_OPTION, wp_json_encode( self::clean_state( $merged ) ), false );
	}

	/**
	 * Give every key its default's type. A value that isn't a scalar falls back to the default.
	 *
	 * @param array<string, mixed> $values Values keyed like DEFAULTS.
	 * @return array<string, string|bool>
	 */
	private static function coerce( array $values ): array {
		foreach ( self::DEFAULTS as $key => $default ) {
			$value = isset( $values[ $key ] ) && is_scalar( $values[ $key ] ) ? $values[ $key ] : $default;

			$values[ $key ] = is_bool( $default ) ? (bool) $value : (string) $value;
		}

		return $values;
	}

	/**
	 * Give each run-state key its type: a call is kept to its known fields, timestamps are integers.
	 *
	 * @param array<string, mixed> $state Run state keyed like STATE_DEFAULTS.
	 * @return array<string, mixed>
	 */
	private static function clean_state( array $state ): array {
		$call = $state['last_call'];

		return array(
			'last_call'   => is_array( $call ) ? array_intersect_key( $call, array_flip( self::CALL_FIELDS ) ) : null,
			'last_sent'   => is_numeric( $state['last_sent'] ) ? (int) $state['last_sent'] : null,
			'secret_set'  => is_numeric( $state['secret_set'] ) ? (int) $state['secret_set'] : null,
			'table_error' => is_string( $state['table_error'] ) ? $state['table_error'] : null,
		);
	}
}
