<?php
/**
 * The facts behind Copy diagnostics and Site Health → Info (SPEC F6, CORE C8).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit;

use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Core\Events;
use Performant\HeadlessToolkit\Core\Jobs;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Jobs\CleanupJob;
use Performant\HeadlessToolkit\Jobs\SendJob;
use Performant\HeadlessToolkit\Redirects\Map;

/**
 * Plain text, one `Key: value` per fact. Never the frontend's address or host, the secret, or a log line's
 * message or data (they can hold a host, path, tag or token): the facts are chosen here, one by one.
 */
final class Diagnostics {

	/**
	 * The facts Site Health shows; WordPress's own sections already cover the rest.
	 */
	public const SITE_HEALTH_KEYS = array( 'Plugin', 'Database version', 'Connected', 'Switches', 'Constants', 'Keep data', 'Permalinks', 'Flush function', 'Job runner', 'SendJob', 'CleanupJob', 'Changes', 'Last call', 'Redirects', 'Problems' );

	/**
	 * Build with the connection and the status header's current line.
	 *
	 * @param Connection                                                                    $connection The connection.
	 * @param array{colour: string, text: string, fix: string, guide: string, link: string} $header     The header line.
	 * @param array<string, int>|null                                                       $counts     Changes per state, when the screen has them already.
	 */
	public function __construct( private Connection $connection, private array $header, private ?array $counts = null ) {}

	/**
	 * The facts, in the order of the block.
	 *
	 * @param bool $full False for the short list Site Health needs (no plugins, theme or log).
	 * @return array<string, string>
	 */
	public function facts( bool $full = true ): array {
		self::prime();
		// The theme is read before the jobs: the send job's lock read clears WordPress's cache of missing options.
		$theme = $full ? $this->theme() : '';
		$facts = $this->environment() + $this->plugin() + $this->work();
		if ( $full ) {
			$facts += array(
				'Active plugins' => $this->plugins(),
				'Theme'          => $theme,
				'Log (last 20)'  => $this->log(),
			);
		}

		return $facts;
	}

	/**
	 * One query for the options that are not autoloaded, instead of one each (the screen's budget).
	 */
	public static function prime(): void {
		wp_prime_option_caches( array( Lifecycle::KEEP_DATA_OPTION, Map::MAP_OPTION, Jobs::LOCK_PREFIX . SendJob::NAME ) );
	}

	/**
	 * The block.
	 */
	public function text(): string {
		$lines = array( '### Performant Headless Toolkit diagnostics' );
		foreach ( $this->facts() as $key => $value ) {
			$lines[] = $key . ':' . ( '' === $value ? '' : ' ' . $value );
		}

		return implode( "\n", $lines );
	}

	/**
	 * The Site Health section's fields.
	 *
	 * @return array<string, array{label: string, value: string, private: bool}>
	 */
	public function fields(): array {
		$fields = array();
		foreach ( array_intersect_key( $this->facts( false ), array_flip( self::SITE_HEALTH_KEYS ) ) as $key => $value ) {
			$fields[ sanitize_key( $key ) ] = array(
				'label'   => $key,
				'value'   => $value,
				'private' => false,
			);
		}

		return $fields;
	}

	/**
	 * Items 1 and 2: the site and its software.
	 *
	 * @return array<string, string>
	 */
	private function environment(): array {
		global $wpdb;
		$home   = wp_parse_url( home_url() );
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';

		return array(
			'Site'       => ( $home['scheme'] ?? '' ) . '://' . ( $home['host'] ?? '' ),
			'WordPress'  => get_bloginfo( 'version' ),
			'PHP'        => PHP_VERSION,
			'Database'   => sanitize_text_field( (string) $wpdb->db_server_info() ),
			'Web server' => '' === $server ? 'unknown' : $server,
			'Multisite'  => $this->yes( is_multisite() ),
		);
	}

	/**
	 * Items 3 to 5: the plugin, the connection and the permalinks.
	 *
	 * @return array<string, string>
	 */
	private function plugin(): array {
		$settings = Settings::get();
		$switches = array(
			'preview'   => 'preview_on',
			'refresh'   => 'refresh_on',
			'redirects' => 'redirects_on',
			'visitors'  => 'public_redirect_on',
		);
		$on       = array();
		foreach ( $switches as $name => $key ) {
			$on[] = $name . ' ' . ( SwitchConstants::effective( $key, (bool) $settings[ $key ] ) ? 'on' : 'off' );
		}
		$structure = (string) get_option( 'permalink_structure' );

		return array(
			'Plugin'           => PERFHEADLESS_VERSION,
			'Database version' => (string) get_option( Lifecycle::VERSION_OPTION, 'none' ),
			'Connected'        => $this->yes( $this->connection->is_connected() ),
			'Switches'         => implode( ', ', $on ),
			'Constants'        => $this->constants(),
			'Keep data'        => $this->yes( (bool) get_option( Lifecycle::KEEP_DATA_OPTION ) ),
			'Permalinks'       => '' === $structure ? 'Plain' : $structure,
			'Flush function'   => $this->yes( function_exists( 'fastcgi_finish_request' ) ),
		);
	}

	/**
	 * The names of the constants that own a switch.
	 */
	private function constants(): string {
		$names = array_map( array( SwitchConstants::class, 'name' ), array_keys( SwitchConstants::owned() ) );

		return $names ? implode( ', ', $names ) : 'none';
	}

	/**
	 * Items 6 to 8: the jobs, the changes, the redirects and the problem.
	 *
	 * @return array<string, string>
	 */
	private function work(): array {
		$counts = array();
		foreach ( ( $this->counts ?? ( new Outbox() )->counts() ) as $state => $n ) {
			$counts[] = $state . ' ' . $n;
		}
		$call      = Settings::state()['last_call'];
		$redirects = $this->redirects();
		$problem   = $this->problem();
		// Last: the send job's lock read clears WordPress's cache of missing options, so any option read after it is a query.
		$send = $this->job( SendJob::NAME, true );

		return array(
			'Job runner' => function_exists( 'as_schedule_single_action' ) ? 'Action Scheduler' : 'WP-Cron',
			'SendJob'    => $send,
			'CleanupJob' => $this->job( CleanupJob::NAME, false ),
			'Changes'    => implode( ', ', $counts ),
			'Last call'  => is_array( $call ) && isset( $call['kind'], $call['time'] )
				? sanitize_key( (string) $call['kind'] ) . ' ' . (int) ( $call['code'] ?? 0 ) . ' ' . $this->time( (int) $call['time'] )
				: 'none',
			'Redirects'  => (string) $redirects,
			'Problems'   => $problem,
		);
	}

	/**
	 * A job's state.
	 *
	 * @param string $name    The job.
	 * @param bool   $running Whether "running" is a possible answer.
	 */
	private function job( string $name, bool $running ): string {
		if ( $running ) {
			$status = Jobs::status( $name, false );
			if ( $status['running'] ) {
				return 'running';
			}
			$next = $status['next'];
		} else {
			$next = Jobs::next_run( $name ); // The lock read is a query the screen's budget can't spare.
		}

		return null === $next ? 'not scheduled' : 'scheduled ' . $this->time( $next );
	}

	/**
	 * The stored list's count; 0 when there is none.
	 */
	private function redirects(): int {
		$body = json_decode( (string) get_option( Map::MAP_OPTION, '' ), true );

		return is_array( $body ) && isset( $body['count'] ) ? (int) $body['count'] : 0;
	}

	/**
	 * The header's line with its fix when it is red or amber, else "none". Addresses are left out.
	 */
	private function problem(): string {
		if ( ! in_array( $this->header['colour'], array( 'red', 'amber' ), true ) ) {
			return 'none';
		}
		$text = trim( $this->header['text'] . ' ' . $this->header['fix'] );
		$host = (string) wp_parse_url( (string) Settings::get()['frontend_url'], PHP_URL_HOST );
		if ( '' !== $host ) {
			$text = str_ireplace( $host, '[address]', $text );
		}

		return (string) preg_replace( '#https?://\S+#i', '[address]', $text );
	}

	/**
	 * Name and version of each active plugin, one per line.
	 */
	private function plugins(): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$all   = get_plugins();
		$lines = array();
		foreach ( $active as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$lines[] = '  ' . $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
			}
		}

		return $lines ? "\n" . implode( "\n", $lines ) : 'none';
	}

	/**
	 * The theme's name and version.
	 */
	private function theme(): string {
		$theme = wp_get_theme();

		return $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' );
	}

	/**
	 * The last 20 log lines: time, kind, level and code. Never the message or the rest of the data.
	 */
	private function log(): string {
		$lines = array();
		foreach ( Events::latest( 20 ) as $row ) {
			$code = isset( $row['data']['code'] ) && is_scalar( $row['data']['code'] ) ? preg_replace( '/[^\w.-]/', '', (string) $row['data']['code'] ) : '';
			/* A plain concatenation: the code is optional. */
			$lines[] = '  ' . $row['created'] . ' UTC ' . $row['type'] . ' ' . $row['level'] . ( '' === $code ? '' : ' ' . substr( (string) $code, 0, 40 ) );
		}

		return $lines ? "\n" . implode( "\n", $lines ) : 'none';
	}

	/**
	 * A time in UTC.
	 *
	 * @param int $timestamp Unix time.
	 */
	private function time( int $timestamp ): string {
		return gmdate( 'Y-m-d H:i:s', $timestamp ) . ' UTC';
	}

	/**
	 * Yes or no.
	 *
	 * @param bool $value The fact.
	 */
	private function yes( bool $value ): string {
		return $value ? 'yes' : 'no';
	}
}
