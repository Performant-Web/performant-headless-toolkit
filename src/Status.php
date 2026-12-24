<?php
/**
 * The status header: the first matching line of SPEC F6's table (milestone 1's lines).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit;

use Performant\HeadlessToolkit\Admin\Screen;
use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Core\Settings;

/**
 * Reads current data only, so each line clears as soon as its cause does. Returns plain text; the screen escapes it.
 * Returns the Activity link and whether "Retry all" shows; the screen renders them.
 */
final class Status {

	/**
	 * Guide per line key. Empty until a guide exists: the screen then shows no "Learn more" link.
	 */
	public const GUIDES = array(
		'tables'       => '',
		'permalinks'   => '',
		'signature'    => '',
		'route'        => '',
		'redirect'     => '',
		'address'      => '',
		'redirect_cap' => '',
		'failed'       => '',
		'waiting'      => '',
	);

	private const SWITCHES = array( 'preview_on', 'refresh_on', 'redirects_on', 'public_redirect_on' );

	/**
	 * The connection.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * The changes.
	 *
	 * @var Outbox
	 */
	private Outbox $outbox;

	/**
	 * The counts, once read.
	 *
	 * @var array<string, int>|null
	 */
	private ?array $counts = null;

	/**
	 * Constructor.
	 *
	 * @param Connection  $connection The connection.
	 * @param Outbox|null $outbox     The changes, for the amber lines.
	 */
	public function __construct( Connection $connection, ?Outbox $outbox = null ) {
		$this->connection = $connection;
		$this->outbox     = $outbox ?? new Outbox();
	}

	/**
	 * The shared facts of the diagnostics block and Site Health (SPEC F6, CORE C8).
	 *
	 * @param bool $full False for Site Health's shorter list.
	 * @return array<string, string>
	 */
	public function facts( bool $full = true ): array {
		return ( new Diagnostics( $this->connection, $this->header(), $this->counts ) )->facts( $full );
	}

	/**
	 * The plain-text diagnostics block. Built only when asked for.
	 */
	public function diagnostics(): string {
		return ( new Diagnostics( $this->connection, $this->header(), $this->counts ) )->text();
	}

	/**
	 * Our section of Site Health → Info (the debug_information filter).
	 *
	 * @param array<string, mixed> $info WordPress's sections.
	 * @return array<string, mixed>
	 */
	public function site_health( array $info ): array {
		$info['performant-headless-toolkit'] = array(
			'label'  => __( 'Performant Headless Toolkit', 'performant-headless-toolkit' ),
			'fields' => ( new Diagnostics( $this->connection, $this->header(), $this->counts ) )->fields(),
		);

		return $info;
	}

	/**
	 * Changes per state, read once per instance (the screen asks twice: the header and the foot).
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		$this->counts ??= $this->outbox->counts();

		return $this->counts;
	}

	/**
	 * The counts if the header has read them, else null (no query).
	 *
	 * @return array<string, int>|null
	 */
	public function known_counts(): ?array {
		return $this->counts;
	}

	/**
	 * The first matching line.
	 *
	 * @return array{colour: string, text: string, fix: string, guide: string, link: string, retry_all: bool}
	 */
	public function header(): array {
		$state = Settings::state();

		if ( ! Lifecycle::is_cleaned() && null !== $state['table_error'] && '' !== $state['table_error'] ) {
			/* translators: %s: the database error. */
			return $this->line( 'red', sprintf( __( "The plugin's tables could not be created: %s", 'performant-headless-toolkit' ), $state['table_error'] ), '', 'tables' );
		}

		$connected = $this->connection->is_connected();
		if ( $connected ) {
			if ( '' === (string) get_option( 'permalink_structure' ) ) {
				return $this->line(
					'red',
					__( "Permalinks are set to Plain, so page addresses can't be worked out. Previews, refreshes and redirects are paused.", 'performant-headless-toolkit' ),
					__( 'Choose another structure in Settings → Permalinks.', 'performant-headless-toolkit' ),
					'permalinks'
				);
			}

			$call = $this->call_line( $state['last_call'] );
			if ( null !== $call ) {
				return $call;
			}

			$pending = $this->pending_line();
			if ( null !== $pending ) {
				return $pending;
			}
		}

		// Redirects are recorded connected or not, so this line needs no connection (SPEC F6).
		$store = new Redirects\Store();
		if ( $store->count() >= Redirects\Store::cap() ) {
			return $this->line(
				'amber',
				/* translators: %s: the most redirects allowed. */
				sprintf( __( '%s redirects is the limit. New ones are not being added.', 'performant-headless-toolkit' ), number_format_i18n( Redirects\Store::cap() ) ),
				__( 'Delete some on the Redirects tab, or raise the limit with the perfheadless_max_redirects filter.', 'performant-headless-toolkit' ),
				'redirect_cap'
			);
		}

		if ( ! $connected ) {
			return $this->line( 'grey', __( "Not connected yet. Enter your frontend's address and a shared secret. Nothing is sent until you switch a feature on.", 'performant-headless-toolkit' ), '', 'address' );
		}

		return $this->connected_line( $state['last_sent'] );
	}

	/**
	 * The amber line for failed, then waiting, changes. One count query.
	 *
	 * @return array{colour: string, text: string, fix: string, guide: string, link: string, retry_all: bool}|null
	 */
	private function pending_line(): ?array {
		$counts = $this->counts();

		if ( $counts['failed'] > 0 ) {
			$line = $this->line(
				'amber',
				sprintf(
					/* translators: %s: the number of changes. */
					_n( '%s change could not be sent to the frontend.', '%s changes could not be sent to the frontend.', $counts['failed'], 'performant-headless-toolkit' ),
					number_format_i18n( $counts['failed'] )
				),
				'',
				'failed'
			);
			$line['link']      = Screen::activity_url( 'failed' );
			$line['retry_all'] = $this->connection->is_active( 'refresh' );

			return $line;
		}

		if ( $counts['waiting'] > 0 ) {
			$detail = $this->outbox->latest_waiting_detail();
			$next   = $this->outbox->earliest_next_try();
			$when   = '';
			if ( null !== $next ) {
				$today = wp_date( 'Y-m-d', $next ) === wp_date( 'Y-m-d' );
				$when  = wp_date( $today ? get_option( 'time_format' ) : get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next );
			}
			$changes = sprintf(
				/* translators: %s: the number of changes. */
				_n( '%s change is waiting', '%s changes are waiting', $counts['waiting'], 'performant-headless-toolkit' ),
				number_format_i18n( $counts['waiting'] )
			);

			return $this->line(
				'amber',
				sprintf(
					/* translators: 1: the code or error the frontend answered with, 2: "n changes are waiting", 3: the time of the next try. */
					__( "The frontend isn't answering (%1\$s). %2\$s; next try at %3\$s.", 'performant-headless-toolkit' ),
					null === $detail ? __( 'no answer', 'performant-headless-toolkit' ) : $detail,
					$changes,
					'' === $when ? __( 'soon', 'performant-headless-toolkit' ) : $when
				),
				'',
				'waiting'
			);
		}

		return null;
	}

	/**
	 * The red line for the last call's kind, if it has one.
	 *
	 * @param array<string, mixed>|null $call The last call.
	 * @return array{colour: string, text: string, fix: string, guide: string, link: string, retry_all: bool}|null
	 */
	private function call_line( ?array $call ): ?array {
		$kind  = is_array( $call ) && isset( $call['kind'] ) ? (string) $call['kind'] : '';
		$error = is_array( $call ) && isset( $call['error'] ) ? (string) $call['error'] : '';

		switch ( $kind ) {
			case 'refused':
				return $this->line(
					'red',
					__( 'The frontend refused the signature.', 'performant-headless-toolkit' ),
					__( 'Check that PERFORMANT_HEADLESS_SECRET on the frontend matches the secret saved here, and that both servers\' clocks are right.', 'performant-headless-toolkit' ),
					'signature'
				);
			case 'no_route':
				return $this->line(
					'red',
					/* translators: %s: the revalidate address and route. */
					sprintf( __( 'No revalidate route at %s.', 'performant-headless-toolkit' ), $this->connection->url_for( 'revalidate' ) ),
					__( 'Add the route handler from the Connection tab, or correct the route.', 'performant-headless-toolkit' ),
					'route'
				);
			case 'redirected':
				return $this->line(
					'red',
					/* translators: %s: the address the frontend redirected to. */
					sprintf( __( 'The frontend answered with a redirect to %s.', 'performant-headless-toolkit' ), $error ),
					__( 'Save that address on the Connection tab.', 'performant-headless-toolkit' ),
					'redirect'
				);
			case 'unsafe':
				return $this->line( 'red', $error, '', 'address' );
		}

		return null;
	}

	/**
	 * The green or grey line of a connected site.
	 *
	 * @param int|null $last_sent When the last change was sent.
	 * @return array{colour: string, text: string, fix: string, guide: string, link: string, retry_all: bool}
	 */
	private function connected_line( ?int $last_sent ): array {
		$settings = Settings::get();
		$host     = $this->host( (string) $settings['frontend_url'] );
		$on       = false;
		foreach ( self::SWITCHES as $key ) {
			$on = $on || $settings[ $key ];
		}

		if ( ! $on ) {
			/* translators: %s: the frontend host. */
			return $this->line( 'grey', sprintf( __( 'Connected to %s. Nothing is switched on yet.', 'performant-headless-toolkit' ), $host ), '', '' );
		}

		if ( null === $last_sent ) {
			/* translators: %s: the frontend host. */
			return $this->line( 'green', sprintf( __( 'Connected to %s. No changes sent yet.', 'performant-headless-toolkit' ), $host ), '', '' );
		}

		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		return $this->line(
			'green',
			/* translators: 1: the frontend host, 2: the date of the last change sent. */
			sprintf( __( 'Connected to %1$s. Last change sent %2$s.', 'performant-headless-toolkit' ), $host, wp_date( $format, $last_sent ) ),
			'',
			''
		);
	}

	/**
	 * The host of an address, with its port when it has one. Never the path.
	 *
	 * @param string $url The frontend address.
	 */
	private function host( string $url ): string {
		$parts = wp_parse_url( $url );
		$host  = is_array( $parts ) && isset( $parts['host'] ) ? $parts['host'] : '';

		return isset( $parts['port'] ) ? $host . ':' . $parts['port'] : $host;
	}

	/**
	 * Build a line; the guide is the value of the key, '' when none exists yet.
	 *
	 * @param string $colour red, amber, green or grey.
	 * @param string $text   What is wrong or true.
	 * @param string $fix    What to do.
	 * @param string $key    A key of GUIDES, or ''.
	 * @return array{colour: string, text: string, fix: string, guide: string, link: string, retry_all: bool}
	 */
	private function line( string $colour, string $text, string $fix, string $key ): array {
		return array(
			'colour'    => $colour,
			'text'      => $text,
			'fix'       => $fix,
			'guide'     => self::GUIDES[ $key ] ?? '',
			'link'      => '',
			'retry_all' => false,
		);
	}
}
