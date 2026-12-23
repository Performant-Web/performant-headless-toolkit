<?php
/**
 * The daily job that removes finished changes older than 30 days (SPEC §9 "Tables").
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Jobs;

use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Core\Jobs;
use Performant\HeadlessToolkit\Lifecycle;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes sent, failed and cancelled rows in slices of 1,000 until the deadline. Unsent rows are never touched.
 */
class CleanupJob {

	public const NAME = 'cleanup';

	private const DAYS  = 30;
	private const SLICE = 1000;

	/**
	 * The outbox.
	 *
	 * @var Outbox
	 */
	private $outbox;

	/**
	 * Constructor.
	 *
	 * @param Outbox|null $outbox The outbox.
	 */
	public function __construct( ?Outbox $outbox = null ) {
		$this->outbox = $outbox ?? new Outbox();
	}

	/**
	 * Register the job on the runner. Schedules nothing.
	 */
	public static function register(): void {
		Jobs::register(
			self::NAME,
			array(
				'callback'   => static fn( int $deadline ): bool => ( new self() )->run( $deadline ),
				'time_limit' => 20,
			)
		);
	}

	/**
	 * One run.
	 *
	 * @param int $deadline Unix time after which no new slice starts.
	 * @return bool Whether rows may remain.
	 */
	public function run( int $deadline ): bool {
		if ( ! Lifecycle::ensure() ) {
			return false;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::DAYS * DAY_IN_SECONDS );
		do {
			$deleted = $this->outbox->delete_finished_before( $cutoff, self::SLICE );
		} while ( self::SLICE === $deleted && time() < $deadline );

		return self::SLICE === $deleted;
	}
}
