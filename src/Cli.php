<?php
/**
 * WP-CLI: status, test, refresh, list, retry and redirects (SPEC F6).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit;

use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Changes\Resolver;
use Performant\HeadlessToolkit\Changes\Sender;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Jobs\SendJob;
use Performant\HeadlessToolkit\Redirects\Map;
use Performant\HeadlessToolkit\Redirects\OldSlugs;
use Performant\HeadlessToolkit\Redirects\Store;
use WP_CLI;
use WP_Error;

/**
 * Each subcommand is a thin wrapper over a run_* method that calls the same code as the REST routes. The shell
 * user counts as the owner, so there is no capability check (SPEC F6, Must never 5). Nothing prints the secret.
 */
final class Cli {

	private const STATES           = array( 'queued', 'sending', 'sent', 'waiting', 'failed', 'cancelled' );
	private const FORMATS          = array( 'table', 'json', 'csv' );
	private const REDIRECT_COLUMNS = array( 'id', 'source', 'destination', 'permanent', 'origin', 'created' );
	private const COLUMNS          = array( 'id', 'created', 'reason', 'object', 'paths', 'tags', 'state', 'code', 'attempts', 'sent' );

	/**
	 * Most batches one `retry` sends: the table holds 5,000 rows, so this is never the limit in practice.
	 */
	private const MAX_BATCHES = 100;

	/**
	 * The connection.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * The secret store.
	 *
	 * @var Secret
	 */
	private Secret $secret;

	/**
	 * Build with the defaults; tests pass their own.
	 *
	 * @param Connection|null $connection The connection.
	 * @param Secret|null     $secret     The secret store.
	 */
	public function __construct( ?Connection $connection = null, ?Secret $secret = null ) {
		$this->secret     = $secret ?? new Secret();
		$this->connection = $connection ?? new Connection( $this->secret );
	}

	/**
	 * Show the connection, the switches and the change counts.
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-headless status
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Flags.
	 */
	public function status( $args = array(), $assoc = array() ): void {
		$this->finish( $this->run_status( (array) $args, (array) $assoc ) );
	}

	/**
	 * Call the frontend's revalidate and preview routes once each.
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-headless test
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Flags.
	 */
	public function test( $args = array(), $assoc = array() ): void {
		$this->finish( $this->run_test( (array) $args, (array) $assoc ) );
	}

	/**
	 * Tell the frontend to refresh paths or tags now.
	 *
	 * ## OPTIONS
	 *
	 * [<path>...]
	 * : Paths to refresh, each starting with a slash. 25 at most.
	 *
	 * [--tag=<tag>]
	 * : A cache tag to refresh. May be repeated.
	 *
	 * [--all]
	 * : Refresh everything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-headless refresh /hello/ --tag=post-12
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Flags.
	 */
	public function refresh( $args = array(), $assoc = array() ): void {
		$this->finish( $this->run_refresh( (array) $args, (array) $assoc ) );
	}

	/**
	 * List changes, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--state=<state>]
	 * : queued, sending, sent, waiting, failed or cancelled.
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-headless list --state=failed --format=csv
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Flags.
	 */
	public function list_( $args = array(), $assoc = array() ): void {
		$result = $this->run_list( (array) $args, (array) $assoc );
		if ( 0 === $result['code'] && 'table' === ( $assoc['format'] ?? 'table' ) && $result['rows'] ) {
			\WP_CLI\Utils\format_items( 'table', $result['rows'], self::COLUMNS );
			WP_CLI::halt( 0 );
		}
		$this->finish( $result );
	}

	/**
	 * List, add, delete or import redirects.
	 *
	 * ## OPTIONS
	 *
	 * <command>
	 * : list, add, delete, import or import-old-slugs.
	 *
	 * [<source>]
	 * : For add and delete: the path to redirect from.
	 *
	 * [<destination>]
	 * : For add: a path or an http(s) address.
	 *
	 * [--dry-run]
	 * : For import and import-old-slugs: check and print the result, adding nothing. The import file is a CSV with the header source,destination,permanent.
	 *
	 * [--temporary]
	 * : For add: a temporary (302) redirect.
	 *
	 * [--format=<format>]
	 * : For list: table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-headless redirects add /old-page /new-page/ --temporary
	 *     wp performant-headless redirects import redirects.csv --dry-run
	 *     wp performant-headless redirects import-old-slugs --dry-run
	 *
	 * @subcommand redirects
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Flags.
	 */
	public function redirects( $args = array(), $assoc = array() ): void {
		$result = $this->run_redirects( (array) $args, (array) $assoc );
		if ( 0 === $result['code'] && ! empty( $result['rows'] ) ) {
			\WP_CLI\Utils\format_items( 'table', $result['rows'], self::REDIRECT_COLUMNS );
			WP_CLI::halt( 0 );
		}
		$this->finish( $result );
	}

	/**
	 * Send the failed and waiting changes again.
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-headless retry
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Flags.
	 */
	public function retry( $args = array(), $assoc = array() ): void {
		$this->finish( $this->run_retry( (array) $args, (array) $assoc ) );
	}

	/**
	 * Remove the plugin's data from every site of a network, 100 sites at a time. Each site's Keep data is honoured.
	 *
	 * ## OPTIONS
	 *
	 * [--network]
	 * : Required. Run for every site of the network.
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-headless cleanup --network
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Flags.
	 */
	public function cleanup( $args = array(), $assoc = array() ): void {
		$this->finish( $this->run_cleanup( (array) $args, (array) $assoc ) );
	}

	/**
	 * The status lines; always exit 0.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Flags.
	 * @return array{code: int, lines: string[]}
	 */
	public function run_status( array $args, array $assoc ): array {
		unset( $args, $assoc );
		$header = ( new Status( $this->connection ) )->header()['text'];
		if ( ! Lifecycle::ensure() ) {
			return $this->result( 0, array( $header ) );
		}
		$settings = Settings::get();
		$parts    = wp_parse_url( (string) $settings['frontend_url'] );
		$host     = is_array( $parts ) && isset( $parts['host'] ) ? $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) : '';
		$flag     = static fn( string $key ): string => $settings[ $key ] ? 'on' : 'off';
		$counts   = array();
		foreach ( ( new Outbox() )->counts() as $state => $n ) {
			$counts[] = $state . ' ' . $n;
		}
		$call = Settings::state()['last_call'];

		return $this->result(
			0,
			array(
				'Connection: ' . ( $this->connection->is_connected() && '' !== $host ? $host : 'not connected' ),
				sprintf( 'Switches: preview %s, refresh %s, redirects %s, visitors %s', $flag( 'preview_on' ), $flag( 'refresh_on' ), $flag( 'redirects_on' ), $flag( 'public_redirect_on' ) ),
				'Changes: ' . implode( ', ', $counts ),
				is_array( $call ) && isset( $call['kind'] ) ? sprintf( 'Last call: %s %d at %s', $call['kind'], (int) ( $call['code'] ?? 0 ), wp_date( 'Y-m-d H:i:s', (int) ( $call['time'] ?? 0 ) ) ) : 'Last call: none',
				$header,
			)
		);
	}

	/**
	 * The two test calls, one line each; exit 0 when both answered as expected.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Flags.
	 * @return array{code: int, lines: string[]}
	 */
	public function run_test( array $args, array $assoc ): array {
		unset( $args, $assoc );
		Lifecycle::ensure();
		$checked = ( new ConnectionCheck( $this->connection, $this->secret ) )->run();
		if ( is_wp_error( $checked ) ) {
			return $this->result( 1, array( ( new Status( $this->connection ) )->header()['text'] ) );
		}

		return $this->result( $checked[0]['ok'] && $checked[1]['ok'] ? 0 : 1, array_column( $checked, 'line' ) );
	}

	/**
	 * A hand-made refresh, in the same order as POST /changes.
	 *
	 * @param string[]             $args  Paths.
	 * @param array<string, mixed> $assoc Flags: tag, all.
	 * @return array{code: int, lines: string[]}
	 */
	public function run_refresh( array $args, array $assoc ): array {
		$refused = $this->refusal();
		if ( $refused ) {
			return $refused;
		}
		$all   = isset( $assoc['all'] );
		$lists = Resolver::manual( $args, (array) ( $assoc['tag'] ?? array() ), $all );
		if ( is_wp_error( $lists ) ) {
			return $this->result( 2, array( $lists->get_error_message() ) );
		}
		$outbox = new Outbox();
		$id     = $outbox->add_manual( $lists['paths'], $lists['tags'], $all );
		$sent   = $id ? ( new Sender( $this->connection, $this->secret, $outbox ) )->send_change( $id, 10 ) : null;
		$row    = $sent ? $sent['row'] : null;
		if ( ! $row ) {
			return $this->result( 1, array( ( new Status( $this->connection ) )->header()['text'] ) );
		}
		if ( 'waiting' === $row['state'] ) {
			SendJob::for_site()->ensure();
		}

		return $this->result( 'sent' === $row['state'] ? 0 : 1, array( $this->change_line( $row ) ) );
	}

	/**
	 * The changes as rows; `lines` holds csv or json output, `rows` the table's.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Flags: state, format.
	 * @return array{code: int, lines: string[], rows: array<int, array<string, string>>}
	 */
	public function run_list( array $args, array $assoc ): array {
		unset( $args );
		$state  = $assoc['state'] ?? null;
		$format = (string) ( $assoc['format'] ?? 'table' );
		$out    = array(
			'code'  => 0,
			'lines' => array(),
			'rows'  => array(),
		);
		if ( ! Lifecycle::ensure() ) {
			return array_merge( $out, $this->result( 1, array( ( new Status( $this->connection ) )->header()['text'] ) ) );
		}
		if ( null !== $state && ! in_array( $state, self::STATES, true ) ) {
			return array_merge( $out, $this->result( 2, array( 'Unknown state ' . $state . '.' ) ) );
		}
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			return array_merge( $out, $this->result( 2, array( 'Unknown format ' . $format . '.' ) ) );
		}
		$out['rows'] = $this->rows( $state );
		if ( 'json' === $format ) {
			$out['lines'] = array( (string) wp_json_encode( $out['rows'] ) );
		} elseif ( 'csv' === $format ) {
			$out['lines'] = explode( "\n", rtrim( $this->csv( $out['rows'] ), "\n" ) );
		} elseif ( ! $out['rows'] ) {
			$out['lines'] = array( 'No changes.' );
		}

		return $out;
	}

	/**
	 * Cleanup of a whole network: refused without --network and on a single site.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Flags.
	 * @return array{code: int, lines: string[]}
	 */
	public function run_cleanup( array $args, array $assoc ): array {
		if ( empty( $assoc['network'] ) ) {
			return $this->result( 2, array( __( "Add --network to remove the plugin's data from every site of this network.", 'performant-headless-toolkit' ) ) );
		}
		if ( ! is_multisite() ) {
			return $this->result( 2, array( __( 'cleanup --network is for a multisite network. On a single site, delete the plugin from the Plugins screen.', 'performant-headless-toolkit' ) ) );
		}
		$lines = array();
		$count = Lifecycle::cleanup_network(
			static function ( int $first, int $last ) use ( &$lines ): void {
				/* translators: 1: first site number, 2: last site number. */
				$lines[] = sprintf( __( 'Cleaned sites %1$d–%2$d.', 'performant-headless-toolkit' ), $first, $last );
			}
		);
		/* translators: %d: number of sites. */
		$lines[] = sprintf( _n( "Removed the plugin's data from %d site. Delete the plugin, or activate it again to start over.", "Removed the plugin's data from %d sites. Delete the plugin, or activate it again to start over.", $count, 'performant-headless-toolkit' ), $count );

		return $this->result( 0, $lines );
	}

	/**
	 * The redirects subcommands; `rows` holds the table's rows for a list.
	 *
	 * @param string[]             $args  The subcommand, then its arguments.
	 * @param array<string, mixed> $assoc Flags: temporary, format.
	 * @return array{code: int, lines: string[], rows?: array<int, array<string, string>>}
	 */
	public function run_redirects( array $args, array $assoc ): array {
		$command = (string) array_shift( $args );
		if ( ! in_array( $command, array( 'list', 'add', 'delete', 'import', 'import-old-slugs' ), true ) ) {
			return $this->result( 2, array( 'Unknown redirects command ' . $command . '.' ) );
		}
		if ( ! Lifecycle::ensure() ) {
			return $this->result( 1, array( ( new Status( $this->connection ) )->header()['text'] ) );
		}
		if ( 'list' === $command ) {
			return $this->redirects_list( (string) ( $assoc['format'] ?? 'table' ) );
		}
		if ( 'add' === $command ) {
			return $this->redirects_add( (string) ( $args[0] ?? '' ), (string) ( $args[1] ?? '' ), isset( $assoc['temporary'] ) );
		}

		if ( 'import-old-slugs' === $command ) {
			return $this->redirects_old_slugs( isset( $assoc['dry-run'] ) );
		}

		if ( 'import' === $command ) {
			return $this->redirects_import( (string) ( $args[0] ?? '' ), isset( $assoc['dry-run'] ) );
		}

		return $this->redirects_delete( (string) ( $args[0] ?? '' ) );
	}

	/**
	 * Add a redirect for each old slug WordPress stores, 200 posts at a time (SPEC F9).
	 *
	 * @param bool $dry_run Check only.
	 * @return array{code: int, lines: string[]}
	 */
	private function redirects_old_slugs( bool $dry_run ): array {
		$old   = new OldSlugs();
		$store = new Store();
		$lines = array();
		$added = 0;
		$skips = 0;
		$seen  = array();
		$last  = 0;
		$found = false;
		$code  = 0;
		do {
			$batch = $old->pairs( $last );
			$last  = $batch['last_id'];
			foreach ( $batch['items'] as $item ) {
				$found = true;
				$error = $this->old_slug_row( $old, $store, $item, $dry_run, $seen, $added );
				if ( null === $error ) {
					++$added;
					continue;
				}
				if ( $error instanceof WP_Error && 'perfheadless_redirect_cap' === $error->get_error_code() ) {
					$lines[] = $error->get_error_message();
					$code    = 1;
					break 2;
				}
				++$skips;
				$lines[] = sprintf( 'Post %d, old slug %s: %s', $item['post_id'], $item['old_slug'], is_wp_error( $error ) ? $error->get_error_message() : $error );
			}
		} while ( $batch['items'] );
		if ( $added > 0 && ! $dry_run ) {
			Map::rebuild();
		}
		if ( ! $found ) {
			$lines[] = 'No old slugs found.';
		} elseif ( 0 === $code ) {
			$lines[] = sprintf( $dry_run ? 'Would add %d redirects. Skipped %d.' : 'Added %d redirects. Skipped %d.', $added, $skips );
		}

		return $this->result( $code, $lines );
	}

	/**
	 * One old slug: null when added (or would be), else the reason or error.
	 *
	 * @param OldSlugs            $old     The reader.
	 * @param Store               $store   The store.
	 * @param array<string,mixed> $item    The pair.
	 * @param bool                $dry_run Check only.
	 * @param array<string,bool>  $seen    Sources met so far in a dry run.
	 * @param int                 $added   Rows added so far.
	 * @return string|WP_Error|null
	 */
	private function old_slug_row( OldSlugs $old, Store $store, array $item, bool $dry_run, array &$seen, int $added ) {
		$reason = $old->skip_reason( $item );
		if ( '' !== $reason ) {
			return $reason;
		}
		if ( ! $dry_run ) {
			$result = $store->add_auto( (int) $item['post_id'], (string) $item['source'], (string) $item['destination'] );

			return is_wp_error( $result ) ? $result : null;
		}
		$error = $store->check( (string) $item['source'], (string) $item['destination'] );
		$key   = Store::source( (string) $item['source'] );
		if ( ! $error && ( isset( $seen[ $key ] ) || null !== $store->find( (string) $item['source'] ) ) ) {
			return __( 'A redirect from this address already exists', 'performant-headless-toolkit' );
		}
		if ( ! $error && $store->count() + $added >= Store::cap() ) {
			/* translators: %s: the number of redirects allowed. */
			return new WP_Error( 'perfheadless_redirect_cap', sprintf( __( '%s redirects is the limit. Delete some, or raise it with the perfheadless_max_redirects filter.', 'performant-headless-toolkit' ), number_format_i18n( Store::cap() ) ) );
		}
		if ( $error ) {
			return $error;
		}
		$seen[ $key ] = true;

		return null;
	}

	/**
	 * Import a CSV of redirects, one row at a time, rebuilding the list once at the end.
	 *
	 * @param string $file   Path to the CSV.
	 * @param bool   $dry_run Check only.
	 * @return array{code: int, lines: string[]}
	 */
	private function redirects_import( string $file, bool $dry_run ): array {
		if ( '' === $file || ! file_exists( $file ) ) {
			return $this->result( 2, array( 'File not found: ' . $file . '.' ) );
		}
		$handle = is_file( $file ) ? @fopen( $file, 'r' ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- one row at a time; a failure is reported below.
		if ( ! $handle ) {
			return $this->result( 1, array( 'Can\'t read ' . $file . '.' ) );
		}
		$header = fgetcsv( $handle, 0, ',', '"', '' );
		$cells  = is_array( $header ) ? array_map( static fn( $c ) => strtolower( trim( (string) preg_replace( '/^\xEF\xBB\xBF/', '', (string) $c ) ) ), $header ) : array();
		if ( array( 'source', 'destination' ) !== $cells && array( 'source', 'destination', 'permanent' ) !== $cells ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return $this->result( 2, array( 'The first line must be source,destination,permanent.' ) );
		}
		$out = $this->import_rows( $handle, $dry_run );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( $out['added'] > 0 && ! $dry_run ) {
			Map::rebuild();
		}
		$out['lines'][] = $dry_run
			? sprintf( 'Would add %d redirects. Skipped %d.', $out['added'], $out['skipped'] )
			: sprintf( 'Added %d redirects. Skipped %d.', $out['added'], $out['skipped'] );

		return $this->result( 0, $out['lines'] );
	}

	/**
	 * The data rows of an import, after the header.
	 *
	 * @param resource $handle  The open file.
	 * @param bool     $dry_run Check only.
	 * @return array{added: int, skipped: int, lines: string[]}
	 */
	private function import_rows( $handle, bool $dry_run ): array {
		$store = new Store();
		$out   = array(
			'added'   => 0,
			'skipped' => 0,
			'lines'   => array(),
		);
		$seen  = array();
		$line  = 1;
		while ( true ) {
			$row = fgetcsv( $handle, 0, ',', '"', '' );
			if ( false === $row ) {
				break;
			}
			++$line;
			if ( array( null ) === $row ) {
				continue;
			}
			$source = trim( (string) ( $row[0] ?? '' ) );
			$perm   = trim( (string) ( $row[2] ?? '' ) );
			$error  = $this->import_row( $store, $source, trim( (string) ( $row[1] ?? '' ) ), $perm, $dry_run, $seen, $out['added'] );
			if ( null === $error ) {
				++$out['added'];
				continue;
			}
			++$out['skipped'];
			$out['lines'][] = sprintf( 'Line %d: %s: %s', $line, $source, $error );
		}

		return $out;
	}

	/**
	 * One row: null when it was added (or would be), else the reason it was skipped.
	 *
	 * @param Store              $store       The store.
	 * @param string             $source      Source cell.
	 * @param string             $destination Destination cell.
	 * @param string             $perm        Permanent cell.
	 * @param bool               $dry_run     Check only.
	 * @param array<string,bool> $seen        Sources met so far in a dry run.
	 * @param int                $added       Rows added so far.
	 */
	private function import_row( Store $store, string $source, string $destination, string $perm, bool $dry_run, array &$seen, int $added ): ?string {
		if ( ! in_array( $perm, array( '', '0', '1' ), true ) ) {
			return 'permanent must be 1 or 0';
		}
		if ( ! $dry_run ) {
			$result = $store->add( $source, $destination, '0' === $perm, false );

			return is_wp_error( $result ) ? $result->get_error_message() : null;
		}
		$error = $store->check( $source, $destination );
		$key   = Store::source( $source );
		if ( ! $error && ( isset( $seen[ $key ] ) || null !== $store->find( $source ) ) ) {
			return __( 'A redirect from this address already exists', 'performant-headless-toolkit' );
		}
		if ( ! $error && $store->count() + $added >= Store::cap() ) {
			/* translators: %s: the number of redirects allowed. */
			return sprintf( __( '%s redirects is the limit. Delete some, or raise it with the perfheadless_max_redirects filter.', 'performant-headless-toolkit' ), number_format_i18n( Store::cap() ) );
		}
		if ( $error ) {
			return $error->get_error_message();
		}
		$seen[ $key ] = true;

		return null;
	}

	/**
	 * Every redirect, highest id first, read 500 at a time (the cap is 5,000).
	 *
	 * @param string $format table, json or csv.
	 * @return array{code: int, lines: string[], rows?: array<int, array<string, string>>}
	 */
	private function redirects_list( string $format ): array {
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			return $this->result( 2, array( 'Unknown format ' . $format . '.' ) );
		}
		$store = new Store();
		$rows  = array();
		for ( $page = 1; $page <= 10; $page++ ) {
			$got = $store->by_id( $page, 500 );
			foreach ( $got as $row ) {
				$rows[] = array(
					'id'          => (string) $row['id'],
					'source'      => (string) $row['source'],
					'destination' => (string) $row['destination'],
					'permanent'   => (string) (int) $row['permanent'],
					'origin'      => (string) $row['origin'],
					'created'     => (string) $row['created'],
				);
			}
			if ( count( $got ) < 500 ) {
				break;
			}
		}
		if ( 'json' === $format ) {
			return $this->result( 0, array( (string) wp_json_encode( $rows ) ) );
		}
		if ( 'csv' === $format ) {
			return $this->result( 0, explode( "\n", rtrim( $this->csv( $rows, self::REDIRECT_COLUMNS ), "\n" ) ) );
		}
		if ( ! $rows ) {
			return $this->result( 0, array( __( "No redirects yet. One is added when you change a published page's address, or add your own.", 'performant-headless-toolkit' ) ) );
		}

		return array_merge( $this->result( 0, array() ), array( 'rows' => $rows ) );
	}

	/**
	 * Add one redirect; every refusal exits 2, a missing table 1.
	 *
	 * @param string $source      Source path.
	 * @param string $destination Destination.
	 * @param bool   $temporary   Whether it is a 302.
	 * @return array{code: int, lines: string[]}
	 */
	private function redirects_add( string $source, string $destination, bool $temporary ): array {
		$id = ( new Store() )->add( $source, $destination, $temporary );
		if ( is_wp_error( $id ) ) {
			return $this->result( 'perfheadless_table_missing' === $id->get_error_code() ? 1 : 2, array( $id->get_error_message() ) );
		}

		return $this->result( 0, array( sprintf( 'Added redirect %d: %s → %s (%s).', $id, Store::source( $source ), $destination, $temporary ? 'temporary' : 'permanent' ) ) );
	}

	/**
	 * Delete the redirect from a source; none there exits 2.
	 *
	 * @param string $source Source path.
	 * @return array{code: int, lines: string[]}
	 */
	private function redirects_delete( string $source ): array {
		$store = new Store();
		$id    = $store->find( $source );
		if ( null === $id || ! $store->delete( $id ) ) {
			return $this->result( 2, array( 'No redirect from ' . $source . '.' ) );
		}

		return $this->result( 0, array( 'Deleted the redirect from ' . $source . '.' ) );
	}

	/**
	 * Failed and waiting changes back to queued, then sent in batches here.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Flags.
	 * @return array{code: int, lines: string[]}
	 */
	public function run_retry( array $args, array $assoc ): array {
		unset( $args, $assoc );
		$refused = $this->refusal();
		if ( $refused ) {
			return $refused;
		}
		$outbox = new Outbox();
		$outbox->retry_unsent_and_failed();
		$sender = new Sender( $this->connection, $this->secret, $outbox );
		$lines  = array();
		$code   = 0;
		for ( $i = 0; $i < self::MAX_BATCHES; $i++ ) {
			$batch = $sender->send_batch( 10 );
			if ( ! $batch['ids'] ) {
				break;
			}
			$row     = $outbox->find( $batch['ids'][0] );
			$lines[] = 'ok' === $batch['kind']
				? sprintf( 'Sent %d changes (%d, %d ms)', count( $batch['ids'] ), $batch['code'], (int) ( $row['ms'] ?? 0 ) )
				: sprintf( 'Stopped: %s (%d) %s', (string) $batch['kind'], $batch['code'], (string) ( $row['detail'] ?? '' ) );
			if ( 'ok' !== $batch['kind'] ) {
				$code = 1;
				break;
			}
		}
		if ( $outbox->has_unsent() ) {
			SendJob::for_site()->ensure();
		}

		return $this->result( $code, $lines ? $lines : array( 'Nothing to retry.' ) );
	}

	/**
	 * The exit 1 for a missing table, an unconnected site or refresh off; null when clear to go.
	 *
	 * @return array{code: int, lines: string[]}|null
	 */
	private function refusal(): ?array {
		if ( ! Lifecycle::ensure() ) {
			return $this->result( 1, array( ( new Status( $this->connection ) )->header()['text'] ) );
		}
		if ( ! $this->connection->is_connected() ) {
			return $this->result( 1, array( __( 'Connect a frontend first.', 'performant-headless-toolkit' ) ) );
		}
		if ( ! $this->connection->is_active( 'refresh' ) ) {
			return $this->result( 1, array( __( "Switch on 'Tell the frontend when content changes' on the Connection tab.", 'performant-headless-toolkit' ) ) );
		}

		return null;
	}

	/**
	 * Every row of a state, newest first, read 500 at a time (the table holds 5,000 at most).
	 *
	 * @param string|null $state A state, or null for all.
	 * @return array<int, array<string, string>>
	 */
	private function rows( ?string $state ): array {
		$outbox = new Outbox();
		$rows   = array();
		for ( $page = 1; $page <= 10; $page++ ) {
			$got = $outbox->page( $state, $page, 500 );
			foreach ( $got['rows'] as $row ) {
				$rows[] = $this->flatten( $row );
			}
			if ( count( $rows ) >= $got['total'] || ! $got['rows'] ) {
				break;
			}
		}

		return $rows;
	}

	/**
	 * One row as the ten columns, all strings.
	 *
	 * @param array<string, mixed> $row A decoded row.
	 * @return array<string, string>
	 */
	private function flatten( array $row ): array {
		$none = null === $row['code'];

		return array(
			'id'       => (string) $row['id'],
			'created'  => (string) $row['created'],
			'reason'   => (string) $row['reason'],
			'object'   => 'none' === $row['object_type'] ? '' : $row['object_type'] . ':' . $row['object_id'],
			'paths'    => implode( ' ', $row['paths'] ),
			'tags'     => implode( ' ', $row['tags'] ),
			'state'    => (string) $row['state'],
			'code'     => $none ? '' : (string) $row['code'],
			'attempts' => (string) $row['attempts'],
			'sent'     => (string) ( $row['sent'] ?? '' ),
		);
	}

	/**
	 * Rows as csv, header first.
	 *
	 * @param array<int, array<string, string>> $rows    Rows.
	 * @param string[]                          $columns The header.
	 */
	private function csv( array $rows, array $columns = self::COLUMNS ): string {
		$handle = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- an in-memory stream, so fputcsv() does the quoting.
		if ( false === $handle ) {
			return '';
		}
		fputcsv( $handle, $columns, ',', '"', '\\' );
		foreach ( $rows as $row ) {
			fputcsv( $handle, array_values( $row ), ',', '"', '\\' );
		}
		rewind( $handle );
		$text = (string) stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.

		return $text;
	}

	/**
	 * "Change 5: failed, No revalidate route… (404, 12 ms)".
	 *
	 * @param array<string, mixed> $row The change.
	 */
	private function change_line( array $row ): string {
		$detail = '' === (string) $row['detail'] ? '' : ', ' . $row['detail'];

		return sprintf( 'Change %d: %s%s (%s, %d ms)', $row['id'], $row['state'], $detail, null === $row['code'] ? 'no answer' : $row['code'], (int) $row['ms'] );
	}

	/**
	 * A result.
	 *
	 * @param int      $code  Exit code.
	 * @param string[] $lines Lines to print.
	 * @return array{code: int, lines: string[]}
	 */
	private function result( int $code, array $lines ): array {
		return array(
			'code'  => $code,
			'lines' => $lines,
		);
	}

	/**
	 * Print the lines (as warnings when the command failed) and exit.
	 *
	 * @param array{code: int, lines: string[]} $result A run_* result.
	 */
	private function finish( array $result ): void {
		foreach ( $result['lines'] as $line ) {
			if ( 0 === $result['code'] ) {
				WP_CLI::line( $line );
			} else {
				WP_CLI::warning( $line );
			}
		}
		WP_CLI::halt( $result['code'] );
	}
}
