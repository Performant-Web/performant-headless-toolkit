<?php
/**
 * The frontend connection: address rules, routes, switches, "connected" and "active", Disconnect (SPEC F1).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit;

use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Jobs\SendJob;
use WP_Error;

/**
 * Owns what the owner saved about the frontend. Callers ask it before every call (SPEC Must never 4).
 */
final class Connection {

	private const SWITCHES = array( 'preview_on', 'refresh_on', 'redirects_on', 'public_redirect_on' );

	private const ROUTES = array( 'revalidate_route', 'preview_route' );

	/**
	 * Ranges refused by rule 4: address, prefix length (SPEC F1).
	 */
	private const BLOCKED = array(
		array( '127.0.0.0', 8 ),
		array( '10.0.0.0', 8 ),
		array( '172.16.0.0', 12 ),
		array( '192.168.0.0', 16 ),
		array( '100.64.0.0', 10 ),
		array( '169.254.0.0', 16 ),
		array( '0.0.0.0', 8 ),
		array( '224.0.0.0', 4 ),
		array( '::1', 128 ),
		array( '::', 128 ),
		array( 'fe80::', 10 ),
		array( 'fc00::', 7 ),
		array( 'ff00::', 8 ),
	);

	/**
	 * The secret store.
	 *
	 * @var Secret
	 */
	private $secret;

	/**
	 * Returns every IPv4 and IPv6 address of a name.
	 *
	 * @var callable
	 */
	private $resolver;

	/**
	 * Build with the secret and an optional resolver (tests pass a fake).
	 *
	 * @param Secret        $secret   The secret store.
	 * @param callable|null $resolver Takes a host, returns string[] of addresses.
	 */
	public function __construct( Secret $secret, ?callable $resolver = null ) {
		$this->secret   = $secret;
		$this->resolver = $resolver ?? array( self::class, 'dns_lookup' );
	}

	/**
	 * The saved settings.
	 *
	 * @return array<string, string|bool>
	 */
	public function settings(): array {
		return Settings::get();
	}

	/**
	 * An address and a secret are saved. No query.
	 */
	public function is_connected(): bool {
		return '' !== Settings::get()['frontend_url'] && $this->secret->exists();
	}

	/**
	 * A feature is connected, switched on, and the site has pretty permalinks (SPEC §8).
	 *
	 * @param string $feature preview, refresh, redirects or public_redirect.
	 */
	public function is_active( string $feature ): bool {
		$key = $feature . '_on';
		if ( ! in_array( $key, self::SWITCHES, true ) || ! $this->is_connected() ) {
			return false;
		}

		return SwitchConstants::effective_setting( $key ) && '' !== (string) get_option( 'permalink_structure' );
	}

	/**
	 * The address of a saved route.
	 *
	 * @param string $route revalidate or preview.
	 */
	public function url_for( string $route ): string {
		$settings = Settings::get();
		$key      = $route . '_route';

		return in_array( $key, self::ROUTES, true ) ? $settings['frontend_url'] . $settings[ $key ] : '';
	}

	/**
	 * Check an address against the five rules, in order.
	 *
	 * @param string $url             The address as typed.
	 * @param string $revalidate_route The route rule 5 joins to it.
	 * @return string|WP_Error The normalized address, or the first rule's error.
	 */
	public function check_address( string $url, string $revalidate_route ) {
		$url   = trim( $url );
		$parts = strlen( $url ) <= 200 && false === strpbrk( $url, "?#@ \t\r\n" ) ? wp_parse_url( $url ) : false;
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return $this->error( 'bad_address', 'Enter an address like https://www.example.com' );
		}

		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		$own    = $this->home_host() === $host;
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && $own ) ) {
			return $this->error( 'not_https', 'Use an https address' );
		}

		$address = $scheme . '://' . $host . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . untrailingslashit( $parts['path'] ?? '' );
		if ( $this->home_address() === $address ) {
			return $this->error( 'own_site', 'This is the address of this WordPress site. Enter the address of the frontend.' );
		}

		$unsafe = $this->check_safe( $address, $revalidate_route );

		return is_wp_error( $unsafe ) ? $unsafe : $address;
	}

	/**
	 * Rules 4 and 5 on the saved address with a fresh lookup. Run before every call.
	 *
	 * SPEC §15 item 6: the lookup is not tied to the request that follows; this check runs immediately before it.
	 *
	 * @return true|WP_Error
	 */
	public function check_before_call() {
		$settings = Settings::get();
		if ( '' === $settings['frontend_url'] ) {
			return $this->error( 'not_connected', 'No frontend address is saved.' );
		}

		return $this->check_safe( (string) $settings['frontend_url'], (string) $settings['revalidate_route'] );
	}

	/**
	 * Validate and store the form. Nothing is stored when any field fails.
	 *
	 * @param array<string, mixed> $input frontend_url, secret, the two routes and the four switches; absent keys keep their value.
	 * @return array<string, string|bool>|WP_Error The saved settings (never the secret), or the first failing field's error.
	 */
	public function save( array $input ) {
		$saved = Settings::get();
		$input = array_diff_key( $input, SwitchConstants::owned() ); // A constant owns its switch: a save never changes the stored value (F11).
		$new   = array_merge( $saved, array_intersect_key( $input, $saved ) );
		$route = (string) $new['revalidate_route'];

		$address = $this->check_address( (string) $new['frontend_url'], self::valid_route( $route ) ? $route : (string) $saved['revalidate_route'] );
		if ( is_wp_error( $address ) ) {
			return $this->field( $address, 'frontend_url' );
		}

		$secret = isset( $input['secret'] ) && is_string( $input['secret'] ) ? $input['secret'] : '';
		if ( ( '' === $secret && ! $this->secret->exists() ) || ( '' !== $secret && ! $this->secret->is_valid( $secret ) ) ) {
			return $this->field( $this->error( 'bad_secret', Secret::RULE_MESSAGE ), 'secret' );
		}

		foreach ( self::ROUTES as $key ) {
			if ( ! self::valid_route( (string) $new[ $key ] ) ) {
				return $this->field( $this->error( 'bad_route', 'Use a path like /api/revalidate, with letters, digits, /, -, _ and . only' ), $key );
			}
		}

		$changes = array( 'frontend_url' => $address );
		foreach ( self::ROUTES as $key ) {
			$changes[ $key ] = (string) $new[ $key ];
		}
		foreach ( self::SWITCHES as $key ) {
			$changes[ $key ] = filter_var( $new[ $key ], FILTER_VALIDATE_BOOLEAN );
		}

		$stored     = $this->store( $changes, $secret );
		$refresh_on = SwitchConstants::effective( 'refresh_on', (bool) $changes['refresh_on'] );
		$this->send_what_waits( $refresh_on );
		if ( SwitchConstants::effective( 'refresh_on', ! empty( $saved['refresh_on'] ) ) && ! $refresh_on ) {
			( new Outbox() )->cancel_unsent();
		}

		return $stored;
	}

	/**
	 * After a save with refresh on: waiting changes are due now and the send job starts (SPEC F3). Skipped on a site
	 * that has no tables yet, which has nothing to send.
	 *
	 * @param bool $refresh_on Whether the saved form has refresh on.
	 */
	private function send_what_waits( bool $refresh_on ): void {
		if ( ! $refresh_on || ! $this->is_active( 'refresh' ) || (int) get_option( Lifecycle::VERSION_OPTION, 0 ) < 1 ) {
			return;
		}
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true ); // The tables may be missing: then there is nothing to send.
		( new Outbox() )->waiting_now();
		SendJob::for_site()->ensure();
		$wpdb->suppress_errors( $quiet );
	}

	/**
	 * Forget the frontend: delete the secret and the address, switch everything off, cancel unsent changes. No request.
	 */
	public function disconnect(): void {
		$this->secret->delete();
		Settings::update( array_merge( array( 'frontend_url' => '' ), array_fill_keys( self::SWITCHES, false ) ) );
		Settings::update_state( array( 'last_call' => null ) );

		( new Outbox() )->cancel_unsent();
	}

	/**
	 * Write a validated form. Save() has already required an address and a secret, so a switch can be on here.
	 *
	 * @param array<string, string|bool> $changes Settings to store.
	 * @param string                     $secret  A new secret, or '' to keep the saved one.
	 * @return array<string, string|bool>
	 */
	private function store( array $changes, string $secret ): array {
		if ( '' !== $secret ) {
			$this->secret->store( $secret );
		}

		Settings::update( $changes );
		Settings::update_state( array( 'last_call' => null ) );

		return Settings::get();
	}

	/**
	 * Rules 4 and 5 for an address already normalized.
	 *
	 * @param string $address The address.
	 * @param string $route   The revalidate route.
	 * @return true|WP_Error
	 */
	private function check_safe( string $address, string $route ) {
		$host = strtolower( (string) wp_parse_url( $address, PHP_URL_HOST ) );
		if ( $host !== $this->home_host() ) {
			$addresses = $this->addresses( $host );
			if ( ! $addresses ) {
				return $this->error( 'host_not_found', $host . ' could not be found.' );
			}
			foreach ( $addresses as $ip ) {
				if ( self::is_blocked( $ip ) ) {
					return $this->error( 'private_address', $host . ' is a private or local address. The frontend must be on a public address.' );
				}
			}
		}

		if ( ! wp_http_validate_url( $address . $route ) ) {
			return $this->error( 'wp_refused', 'WordPress does not allow requests to ' . $address . '. For a frontend on your own machine, see the guide.' );
		}

		return true;
	}

	/**
	 * The addresses of a host: an IP literal as it is, a name looked up.
	 *
	 * @param string $host Host in lower case; IPv6 in brackets.
	 * @return string[]
	 */
	private function addresses( string $host ): array {
		$bare = trim( $host, '[]' );
		if ( false !== filter_var( $bare, FILTER_VALIDATE_IP ) ) {
			return array( $bare );
		}

		return array_values( array_filter( (array) call_user_func( $this->resolver, $host ), 'is_string' ) );
	}

	/**
	 * Whether an address is in a refused range. An unparsable one is refused.
	 *
	 * @param string $ip IPv4 or IPv6 address.
	 */
	private static function is_blocked( string $ip ): bool {
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return true;
		}
		if ( 16 === strlen( $packed ) && str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return self::is_blocked( (string) inet_ntop( substr( $packed, 12 ) ) );
		}

		foreach ( self::BLOCKED as list( $base, $bits ) ) {
			$net = (string) inet_pton( $base );
			if ( strlen( $net ) === strlen( $packed ) && self::same_prefix( $packed, $net, $bits ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the first $bits bits of two packed addresses are equal.
	 *
	 * @param string $a    Packed address.
	 * @param string $b    Packed address of the same length.
	 * @param int    $bits Prefix length.
	 */
	private static function same_prefix( string $a, string $b, int $bits ): bool {
		$bytes = intdiv( $bits, 8 );
		if ( substr( $a, 0, $bytes ) !== substr( $b, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;

		return ( ord( $a[ $bytes ] ) & $mask ) === ( ord( $b[ $bytes ] ) & $mask );
	}

	/**
	 * Production resolver: every A and AAAA record of a name.
	 *
	 * @param string $host Host name.
	 * @return string[]
	 */
	private static function dns_lookup( string $host ): array {
		$records = dns_get_record( $host, DNS_A | DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$found   = array();
		foreach ( is_array( $records ) ? $records : array() as $record ) {
			$found[] = (string) ( $record['ip'] ?? $record['ipv6'] ?? '' );
		}

		return array_values( array_filter( $found ) );
	}

	/**
	 * Whether a route is a path of 100 characters at most with the allowed characters.
	 *
	 * @param string $route The route.
	 */
	private static function valid_route( string $route ): bool {
		return strlen( $route ) <= 100 && 1 === preg_match( '#^/[A-Za-z0-9/_.-]*$#', $route );
	}

	/**
	 * This site's home URL normalized like an accepted address: lower-case scheme and host, no trailing slash.
	 */
	private function home_address(): string {
		$home = (array) wp_parse_url( home_url() );

		return strtolower( (string) ( $home['scheme'] ?? '' ) ) . '://' . $this->home_host() . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . untrailingslashit( (string) ( $home['path'] ?? '' ) );
	}

	/**
	 * This site's host in lower case.
	 */
	private function home_host(): string {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Build one of our errors.
	 *
	 * @param string $code    Code without the prefix.
	 * @param string $message Message.
	 */
	private function error( string $code, string $message ): WP_Error {
		return new WP_Error( 'perfheadless_' . $code, $message );
	}

	/**
	 * Mark an error with the form field and a 400 status.
	 *
	 * @param WP_Error $error The error.
	 * @param string   $field Form key.
	 */
	private function field( WP_Error $error, string $field ): WP_Error {
		$error->add_data(
			array(
				'status' => 400,
				'field'  => $field,
			)
		);

		return $error;
	}
}
