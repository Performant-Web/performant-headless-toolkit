<?php
/**
 * Decides where a request's changes are sent: in the request after the response, or by SendJob (SPEC §8 F3 "When it is sent").
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Changes;

use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Events;
use Performant\HeadlessToolkit\Jobs\SendJob;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Status;
use Throwable;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on shutdown at priority 10, after Watcher::flush(). An editor's save never waits for the frontend
 * (Must never 2): a call is made only after the response has gone, or in cron, WP-CLI or the job's own request.
 */
class Dispatcher {

	private const MAX_IN_REQUEST = 100;

	/**
	 * Replaces the flush function in tests.
	 *
	 * @var callable|null
	 */
	private static $flush_spy = null;

	/**
	 * The watcher that wrote this request's changes.
	 *
	 * @var Watcher
	 */
	private $watcher;

	/**
	 * The connection, built on first use.
	 *
	 * @var Connection|null
	 */
	private $connection;

	/**
	 * The sender, built on first use.
	 *
	 * @var Sender|null
	 */
	private $sender;

	/**
	 * The job, built on first use.
	 *
	 * @var SendJob|null
	 */
	private $job;

	/**
	 * Constructor.
	 *
	 * @param Watcher         $watcher    The watcher.
	 * @param Connection|null $connection Tests pass one.
	 * @param Sender|null     $sender     Tests pass one.
	 * @param SendJob|null    $job        Tests pass one.
	 */
	public function __construct( Watcher $watcher, ?Connection $connection = null, ?Sender $sender = null, ?SendJob $job = null ) {
		$this->watcher    = $watcher;
		$this->connection = $connection;
		$this->sender     = $sender;
		$this->job        = $job;
	}

	/**
	 * The 409 for a site that is not connected or has refresh off; null when a hand-made action may go ahead.
	 *
	 * @param Connection $connection The connection.
	 */
	public static function refusal( Connection $connection ): ?WP_Error {
		if ( ! $connection->is_connected() ) {
			return new WP_Error( 'perfheadless_not_connected', __( 'Connect a frontend first.', 'performant-headless-toolkit' ), array( 'status' => 409 ) );
		}
		if ( ! $connection->is_active( 'refresh' ) ) {
			return new WP_Error( 'perfheadless_refresh_off', __( "Switch on 'Tell the frontend when content changes' on the Connection tab.", 'performant-headless-toolkit' ), array( 'status' => 409 ) );
		}

		return null;
	}

	/**
	 * A hand-made refresh, sent alone in this request (10-second timeout); the REST route and the screen share it.
	 *
	 * @param array<int, mixed> $paths      The paths asked for.
	 * @param array<int, mixed> $tags       The tags asked for.
	 * @param bool              $all        Whether everything is refreshed.
	 * @param Connection        $connection The connection.
	 * @param Secret            $secret     The secret store.
	 * @return array<string, mixed>|WP_Error The change's row, or the error.
	 */
	public static function send_manual( array $paths, array $tags, bool $all, Connection $connection, Secret $secret ) {
		$lists = Resolver::manual( $paths, $tags, $all );
		if ( is_wp_error( $lists ) ) {
			return $lists;
		}
		$outbox = new Outbox();
		$id     = $outbox->add_manual( $lists['paths'], $lists['tags'], $all );
		$sent   = $id ? ( new Sender( $connection, $secret, $outbox ) )->send_change( $id, 10 ) : array( 'row' => null );
		$row    = $sent['row'];
		if ( ! $row ) {
			$line = ( new Status( $connection ) )->header();

			return new WP_Error( 'perfheadless_no_table', $line['text'], array( 'status' => 500 ) );
		}
		if ( 'waiting' === $row['state'] ) {
			SendJob::for_site()->ensure();
		}

		return $row;
	}

	/**
	 * Hook onto shutdown, after Watcher::flush() at priority 5.
	 */
	public function register(): void {
		add_action( 'shutdown', array( $this, 'dispatch' ), 10 );
	}

	/**
	 * Replace the flush function (tests); null restores the default.
	 *
	 * @param callable|null $spy The replacement.
	 */
	public static function use_flush( ?callable $spy ): void {
		self::$flush_spy = $spy;
	}

	/**
	 * The function that ends the response early, null when there is none.
	 */
	public static function flush_function(): ?callable {
		if ( null !== self::$flush_spy ) {
			return self::$flush_spy;
		}
		return function_exists( 'fastcgi_finish_request' ) ? 'fastcgi_finish_request' : null;
	}

	/**
	 * Choose, first match, what to do with the changes this request wrote.
	 */
	public function dispatch(): void {
		try {
			if ( 0 === $this->watcher->written() || ! $this->connection()->is_active( 'refresh' ) ) {
				return;
			}
			$this->route();
		} catch ( Throwable $e ) {
			Events::failure( 'dispatch', $e->getMessage() );
			try {
				$this->job()->ensure();
			} catch ( Throwable $inner ) {
				Events::failure( 'dispatch', $inner->getMessage() );
			}
		}
	}

	/**
	 * Branches 2 to 5 of the F3 table.
	 */
	private function route(): void {
		if ( ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) || $this->watcher->written() > self::MAX_IN_REQUEST ) {
			$this->job()->ensure();
			return;
		}
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$this->send( 10 );
			return;
		}
		$flush = self::flush_function();
		if ( null !== $flush && true === call_user_func( $flush ) ) {
			$this->send( 3 );
			return;
		}
		$this->job()->ensure();
	}

	/**
	 * Send one batch here, then let the job take what remains.
	 *
	 * @param int $timeout Seconds the call may take.
	 */
	private function send( int $timeout ): void {
		$this->sender()->send_batch( $timeout );
		$this->job()->ensure();
	}

	/**
	 * The connection.
	 */
	private function connection(): Connection {
		if ( null === $this->connection ) {
			$this->connection = new Connection( new Secret() );
		}
		return $this->connection;
	}

	/**
	 * The sender.
	 */
	private function sender(): Sender {
		if ( null === $this->sender ) {
			$this->sender = new Sender( $this->connection(), new Secret(), new Outbox() );
		}
		return $this->sender;
	}

	/**
	 * The job.
	 */
	private function job(): SendJob {
		if ( null === $this->job ) {
			$this->job = SendJob::for_site();
		}
		return $this->job;
	}
}
