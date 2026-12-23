<?php
/**
 * The job that sends the outbox in batches (SPEC F3 "When it is sent").
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Jobs;

use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Changes\Sender;
use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Jobs;
use Performant\HeadlessToolkit\Secret;

defined( 'ABSPATH' ) || exit;

/**
 * Sends up to 5 batches or 20 seconds per run, then starts itself again, or waits for the earliest retry.
 */
class SendJob {

	public const NAME = 'send';

	private const BATCHES    = 5;
	private const TIME_LIMIT = 20;
	private const TIMEOUT    = 10;
	private const STALE_WAIT = 120;

	/**
	 * The connection.
	 *
	 * @var Connection
	 */
	private $connection;

	/**
	 * The sender.
	 *
	 * @var Sender
	 */
	private $sender;

	/**
	 * The outbox.
	 *
	 * @var Outbox
	 */
	private $outbox;

	/**
	 * The clock.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param Connection    $connection The connection.
	 * @param Sender        $sender     The sender.
	 * @param Outbox        $outbox     The outbox.
	 * @param callable|null $clock      Returns a Unix time.
	 */
	public function __construct( Connection $connection, Sender $sender, Outbox $outbox, ?callable $clock = null ) {
		$this->connection = $connection;
		$this->sender     = $sender;
		$this->outbox     = $outbox;
		$this->clock      = $clock ?? 'time';
	}

	/**
	 * The job as the site runs it.
	 */
	public static function for_site(): self {
		$secret     = new Secret();
		$connection = new Connection( $secret );
		$outbox     = new Outbox();

		return new self( $connection, new Sender( $connection, $secret, $outbox ), $outbox );
	}

	/**
	 * Register the job on the runner. Schedules nothing.
	 */
	public static function register(): void {
		Jobs::register(
			self::NAME,
			array(
				'callback'   => static fn( int $deadline ): bool => self::for_site()->run( $deadline ),
				'time_limit' => self::TIME_LIMIT,
			)
		);
	}

	/**
	 * One run.
	 *
	 * @param int $deadline Unix time after which no new batch starts.
	 * @return bool Whether more can be sent now.
	 */
	public function run( int $deadline ): bool {
		if ( ! $this->connection->is_active( 'refresh' ) ) {
			return false;
		}
		$batches = 0;
		while ( $batches < self::BATCHES && $this->now() < $deadline && $this->outbox->has_claimable() ) {
			++$batches;
			if ( ! $this->sender->send_batch( self::TIMEOUT )['ids'] ) {
				// Claimed nothing although something is claimable: do not loop, look again later.
				return $this->wait_and_stop();
			}
		}
		return $this->outbox->has_claimable() ? true : $this->finish();
	}

	/**
	 * Schedule the run at the earliest waiting change, if any. Ends the run.
	 */
	private function finish(): bool {
		$next = $this->outbox->earliest_next_try();
		if ( null !== $next ) {
			Jobs::start_in( self::NAME, max( 1, $next - $this->now() ) );
		}

		return false;
	}

	/**
	 * Ends the run and tries again after the stale wait.
	 */
	private function wait_and_stop(): bool {
		Jobs::start_in( self::NAME, self::STALE_WAIT );

		return false;
	}

	/**
	 * Start the job when changes are unsent and it is neither running nor scheduled.
	 *
	 * @return bool Whether a run was scheduled.
	 */
	public function ensure(): bool {
		$status = Jobs::status( self::NAME );
		if ( $status['running'] || null !== $status['next'] || ! $this->outbox->has_unsent() ) {
			return false;
		}
		if ( $this->outbox->has_claimable() ) {
			return Jobs::start( self::NAME );
		}
		$next = $this->outbox->earliest_next_try();

		return Jobs::start_in( self::NAME, null !== $next ? max( 0, $next - $this->now() ) : self::STALE_WAIT );
	}

	/**
	 * Now.
	 */
	private function now(): int {
		return (int) call_user_func( $this->clock );
	}
}
