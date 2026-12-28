<?php
/**
 * The changes table: add, merge, collapse, claim, record, retry, cancel (SPEC F3, §9).
 * Every read and write of {prefix}perfheadless_changes that F3 needs goes through here.
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Changes;

use Performant\HeadlessToolkit\Lifecycle;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- our own table; every value is cast or prepared, and an IN list has one %d per id.

/**
 * The outbox of changes waiting for the frontend.
 */
class Outbox {

	private const MAX_LIST     = 25;
	private const MAX_UNSENT   = 500;
	private const DEFAULT_ROWS = 5000;
	public const PAGE_SIZE     = 50;
	private const STALE_SECS   = 120;
	private const UNSENT       = "'queued','sending','waiting'";
	private const DONE         = "'sent','cancelled','failed'";
	private const STATES       = array( 'queued', 'sending', 'waiting', 'sent', 'failed', 'cancelled' );

	/**
	 * The clock.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param callable|null $clock Returns a Unix time; tests pass the lab's.
	 */
	public function __construct( ?callable $clock = null ) {
		$this->clock = $clock ?? 'time';
	}

	/**
	 * Store a request's changes (SPEC F3 "Storing").
	 *
	 * @param array<int, array<string, mixed>> $changes Each: reason, object_type, object_id, paths, tags.
	 * @return int Rows inserted or merged.
	 */
	public function write( array $changes ): int {
		if ( ! $changes || ! Lifecycle::ensure() ) {
			return 0;
		}
		$written = 0;
		foreach ( $changes as $change ) {
			$written += $this->write_one( $change ) ? 1 : 0;
		}
		if ( $written > 0 ) {
			$this->enforce_limits();
		}

		return $written;
	}

	/**
	 * A hand-made refresh: always its own row.
	 *
	 * @param string[] $paths Paths.
	 * @param string[] $tags  Tags.
	 * @param bool     $all   Refresh everything: drops every other unsent change first.
	 * @return int The new row's id, 0 when the table is unavailable.
	 */
	public function add_manual( array $paths, array $tags, bool $all ): int {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return 0;
		}
		if ( $all ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE state IN (' . self::UNSENT . ')', $this->table() ) );
		}
		$id = $this->insert( $all ? 'all' : 'manual', 'none', 0, $all ? array( '/' ) : $paths, $all ? array() : $tags );
		$this->enforce_limits();

		return $id;
	}

	/**
	 * One queued change that refreshes everything, unless one already waits (F3 rule 1; F12).
	 *
	 * @param string $detail Why, shown in the list.
	 * @return int The new row's id, 0 when one already waits or the table is unavailable.
	 */
	public function add_all( string $detail ): int {
		if ( ! Lifecycle::ensure() || $this->exists( "reason = 'all' AND state IN ('queued','waiting')" ) ) {
			return 0;
		}
		$id = $this->insert( 'all', 'none', 0, array( '/' ), array(), $detail );
		$this->enforce_limits();

		return $id;
	}

	/**
	 * Take the next batch: oldest first, within the path and tag limits, at least one change.
	 *
	 * @param int      $max_paths Path limit after duplicates are removed.
	 * @param int      $max_tags  Tag limit.
	 * @param int|null $only_id   Take only this change (a hand-made refresh sent alone).
	 * @return array<int, array<string, mixed>> The rows now `sending`, with paths and tags decoded.
	 */
	public function claim( int $max_paths = 100, int $max_tags = 100, ?int $only_id = null ): array {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return array();
		}
		$table = $this->table();
		$now   = $this->now();
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'queued' WHERE state = 'sending' AND claimed < %s", $table, $this->at( -self::STALE_SECS ) ) );

		$where = $wpdb->prepare( "(state = 'queued' OR (state = 'waiting' AND next_try <= %s))", $now );
		if ( null !== $only_id ) {
			$where .= $wpdb->prepare( ' AND id = %d', $only_id );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, paths, tags FROM %i WHERE {$where} ORDER BY id ASC LIMIT 200", $table ), ARRAY_A );
		$ids  = $this->fit( (array) $rows, $max_paths, $max_tags );
		if ( ! $ids ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'sending', claimed = %s WHERE id IN ({$in}) AND state IN ('queued','waiting')", array_merge( array( $table, $now ), $ids ) ) );
		$taken = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE id IN ({$in}) AND state = 'sending' AND claimed = %s ORDER BY id ASC", array_merge( array( $table ), $ids, array( $now ) ) ), ARRAY_A );

		return array_map( array( $this, 'decode' ), (array) $taken );
	}

	/**
	 * One change's row, lists decoded.
	 *
	 * @param int $id Change id.
	 * @return array<string, mixed>|null Null when there is no such row.
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );

		return $row ? $this->decode( $row ) : null;
	}

	/**
	 * Record a batch's answer in one UPDATE (SPEC F3 answer table, retry schedule).
	 *
	 * @param int[]  $ids    The claimed changes.
	 * @param string $kind   ok, retryable, refused, no_route, redirected, unsafe or other.
	 * @param int    $code   The HTTP status, 0 when no request was made.
	 * @param string $detail Short text for the Activity tab.
	 * @param int    $ms     Milliseconds the call took.
	 */
	public function record( array $ids, string $kind, int $code, string $detail, int $ms ): void {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids || ! Lifecycle::ensure() ) {
			return;
		}
		$list   = implode( ',', $ids );
		$now    = $this->now();
		$detail = mb_substr( $detail, 0, 255 );
		$head   = $wpdb->prepare( 'UPDATE %i SET kind = %s, code = %d, ms = %d, ', $this->table(), $kind, $code, $ms );
		$tail   = " WHERE id IN ({$list}) AND state = 'sending'";

		if ( 'ok' === $kind ) {
			$set = $wpdb->prepare( "state = 'sent', sent = %s, detail = NULL, next_try = NULL", $now );
		} elseif ( 'retryable' === $kind ) {
			$set = $wpdb->prepare( 'detail = %s, ' . $this->retry_sql(), $detail );
		} else {
			$set = $wpdb->prepare( "state = 'failed', detail = %s, next_try = NULL", $detail );
		}
		$wpdb->query( $head . $set . $tail );
	}

	/**
	 * Make every waiting change due now (after a 2xx, and after the Connection form is saved).
	 *
	 * @return int Rows changed.
	 */
	public function waiting_now(): int {
		return $this->update( "next_try = %s WHERE state = 'waiting'", array( $this->now() ) );
	}

	/**
	 * Retry chosen failed changes.
	 *
	 * @param int[] $ids Change ids.
	 * @return int Rows changed.
	 */
	public function retry( array $ids ): int {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );

		return $ids ? $this->requeue( "state = 'failed' AND id IN (" . implode( ',', $ids ) . ')' ) : 0;
	}

	/**
	 * Retry all failed changes.
	 *
	 * @return int Rows changed.
	 */
	public function retry_failed(): int {
		return $this->requeue( "state = 'failed'" );
	}

	/**
	 * Retry the failed and the waiting changes (WP-CLI `retry`).
	 *
	 * @return int Rows changed.
	 */
	public function retry_unsent_and_failed(): int {
		return $this->requeue( "state IN ('failed','waiting')" );
	}

	/**
	 * Disconnect, or refresh switched off: every unsent change is cancelled.
	 *
	 * @return int Rows changed.
	 */
	public function cancel_unsent(): int {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true ); // The table may not exist on a site that never wrote to it.
		$rows  = $this->update( "state = 'cancelled' WHERE state IN (" . self::UNSENT . ')', array() );
		$wpdb->suppress_errors( $quiet );

		return $rows;
	}

	/**
	 * Rows per state, every state present.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		global $wpdb;
		$counts = array_fill_keys( self::STATES, 0 );
		if ( ! Lifecycle::ensure() ) {
			return $counts;
		}
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT state, COUNT(*) AS n FROM %i GROUP BY state', $this->table() ), ARRAY_A ) as $row ) {
			$counts[ $row['state'] ] = (int) $row['n'];
		}

		return $counts;
	}

	/**
	 * One page of changes for the Activity tab, newest first (by id: two rows can share a second).
	 *
	 * @param string|null $state    One of the six states; anything else means all.
	 * @param int         $page     Page number, 1 or more; a page past the last shows the last.
	 * @param int         $per_page Rows a page.
	 * @return array{rows: array<int, array<string, mixed>>, total: int, page: int}
	 */
	public function page( ?string $state, int $page, int $per_page = self::PAGE_SIZE ): array {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return array(
				'rows'  => array(),
				'total' => 0,
				'page'  => 1,
			);
		}
		$per_page = max( 1, $per_page );
		$where    = in_array( $state, self::STATES, true ) ? $wpdb->prepare( 'WHERE state = %s', $state ) : '';
		$table    = $this->table();
		$total    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i {$where}", $table ) );
		$page     = min( max( 1, $page ), max( 1, (int) ceil( $total / $per_page ) ) );
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $table, $per_page, ( $page - 1 ) * $per_page ), ARRAY_A );

		return array(
			'rows'  => array_map( array( $this, 'decode' ), (array) $rows ),
			'total' => $total,
			'page'  => $page,
		);
	}

	/**
	 * Delete finished changes created before a time, at most $limit of them, oldest first.
	 *
	 * @param string $utc   UTC datetime, Y-m-d H:i:s.
	 * @param int    $limit Rows at most.
	 * @return int Rows deleted.
	 */
	public function delete_finished_before( string $utc, int $limit ): int {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return 0;
		}
		$sql = $wpdb->prepare( 'DELETE FROM %i WHERE state IN (' . self::DONE . ') AND created < %s ORDER BY id LIMIT %d', $this->table(), $utc, max( 1, $limit ) );

		return (int) $wpdb->query( $sql );
	}

	/**
	 * Whether any change is unsent.
	 */
	public function has_unsent(): bool {
		return $this->exists( 'state IN (' . self::UNSENT . ')' );
	}

	/**
	 * Whether a batch could be claimed now: a queued change, or a waiting one that is due.
	 */
	public function has_claimable(): bool {
		global $wpdb;

		return $this->exists( $wpdb->prepare( "(state = 'queued' OR (state = 'waiting' AND next_try <= %s))", $this->now() ) );
	}

	/**
	 * When the next waiting change is due.
	 *
	 * @return int|null Unix time, null when none waits.
	 */
	public function earliest_next_try(): ?int {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return null;
		}
		$next = $wpdb->get_var( "SELECT MIN(next_try) FROM {$this->table()} WHERE state = 'waiting' AND next_try IS NOT NULL" );

		return $next ? (int) strtotime( $next . ' UTC' ) : null;
	}

	/**
	 * The newest waiting change's stored answer (the code or the error), for the status header.
	 *
	 * @return string|null Null when none waits or it has no detail.
	 */
	public function latest_waiting_detail(): ?string {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return null;
		}
		$detail = $wpdb->get_var( "SELECT detail FROM {$this->table()} WHERE state = 'waiting' ORDER BY id DESC LIMIT 1" );

		return null === $detail || '' === $detail ? null : (string) $detail;
	}

	/**
	 * Write one change by the first matching rule. Rule 1 and 2 share one lookup.
	 *
	 * @param array<string, mixed> $change The change.
	 * @return bool Whether a row was inserted or merged.
	 */
	private function write_one( array $change ): bool {
		global $wpdb;
		$reason = (string) ( $change['reason'] ?? '' );
		$type   = (string) ( $change['object_type'] ?? 'none' );
		$id     = (int) ( $change['object_id'] ?? 0 );
		$paths  = $this->list( $change['paths'] ?? array() );
		$tags   = $this->list( $change['tags'] ?? array() );

		$same  = 'redirects' === $reason
			? $wpdb->prepare( 'reason = %s', $reason )
			: $wpdb->prepare( 'object_type = %s AND object_id = %d', $type, $id ) . ( 'none' === $type ? $wpdb->prepare( ' AND reason = %s', $reason ) : '' );
		$found = $wpdb->get_row( "SELECT id, reason, paths, tags FROM {$this->table()} WHERE state IN ('queued','waiting') AND (reason = 'all' OR ({$same})) ORDER BY reason = 'all' DESC, id DESC LIMIT 1", ARRAY_A );

		if ( ! $found ) {
			return $this->insert( $reason, $type, $id, $paths, $tags ) > 0;
		}
		if ( 'all' === $found['reason'] ) {
			return false;
		}
		$paths = array_slice( array_values( array_unique( array_merge( $paths, (array) json_decode( $found['paths'], true ) ) ) ), 0, self::MAX_LIST );
		$tags  = array_slice( array_values( array_unique( array_merge( $tags, (array) json_decode( $found['tags'], true ) ) ) ), 0, self::MAX_LIST );
		$wpdb->update(
			$this->table(),
			array(
				'reason' => $reason,
				'paths'  => wp_json_encode( $paths ),
				'tags'   => wp_json_encode( $tags ),
			),
			array( 'id' => (int) $found['id'] )
		);

		return true;
	}

	/**
	 * One count for the call: collapse past 500 unsent, then trim finished rows past the cap.
	 */
	private function enforce_limits(): void {
		global $wpdb;
		$table  = $this->table();
		$row    = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS total, COALESCE(SUM(state IN (' . self::UNSENT . ')), 0) AS unsent FROM %i', $table ), ARRAY_A );
		$total  = (int) ( $row['total'] ?? 0 );
		$unsent = (int) ( $row['unsent'] ?? 0 );

		if ( $unsent > self::MAX_UNSENT ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE state IN (' . self::UNSENT . ')', $table ) );
			$this->insert( 'all', 'none', 0, array( '/' ), array(), "Replaced {$unsent} waiting changes" );
			$total = $total - $unsent + 1;
		}
		$excess = $total - $this->max_rows();
		if ( $excess > 0 ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE state IN (' . self::DONE . ') ORDER BY id ASC LIMIT %d', $table, (int) $excess ) );
		}
	}

	/**
	 * The row cap: perfheadless_max_rows, ignored unless a whole number of 1 or more.
	 */
	private function max_rows(): int {
		$max = apply_filters( 'perfheadless_max_rows', self::DEFAULT_ROWS );

		return ( is_int( $max ) || ( is_string( $max ) && ctype_digit( $max ) ) ) && (int) $max >= 1 ? (int) $max : self::DEFAULT_ROWS;
	}

	/**
	 * Insert a queued row.
	 *
	 * @param string   $reason Reason.
	 * @param string   $type   post, term or none.
	 * @param int      $id     Object id.
	 * @param string[] $paths  Paths.
	 * @param string[] $tags   Tags.
	 * @param string   $detail Optional note.
	 * @return int The id, 0 on failure.
	 */
	private function insert( string $reason, string $type, int $id, array $paths, array $tags, string $detail = '' ): int {
		global $wpdb;
		$row = array(
			'created'     => $this->now(),
			'reason'      => $reason,
			'object_type' => $type,
			'object_id'   => $id,
			'paths'       => wp_json_encode( $this->list( $paths ) ),
			'tags'        => wp_json_encode( $this->list( $tags ) ),
			'state'       => 'queued',
			'attempts'    => 0,
		);
		if ( '' !== $detail ) {
			$row['detail'] = $detail;
		}
		$wpdb->insert( $this->table(), $row );

		return (int) $wpdb->insert_id;
	}

	/**
	 * The ids that fit the limits, oldest first; the first is always taken.
	 *
	 * @param array<int, array<string, string>> $rows      Candidates.
	 * @param int                               $max_paths Path limit.
	 * @param int                               $max_tags  Tag limit.
	 * @return int[]
	 */
	private function fit( array $rows, int $max_paths, int $max_tags ): array {
		$ids   = array();
		$paths = array();
		$tags  = array();
		foreach ( $rows as $row ) {
			$all_paths = $paths + array_flip( (array) json_decode( $row['paths'], true ) );
			$all_tags  = $tags + array_flip( (array) json_decode( $row['tags'], true ) );
			if ( $ids && ( count( $all_paths ) > $max_paths || count( $all_tags ) > $max_tags ) ) {
				break;
			}
			$ids[] = (int) $row['id'];
			$paths = $all_paths;
			$tags  = $all_tags;
		}

		return $ids;
	}

	/**
	 * The SET clause of a retryable answer. MySQL reads the assignments left to right: state sees the claimed
	 * values, attempts too, and next_try sees the new attempts (0 only for a first try, which has a null next_try).
	 */
	private function retry_sql(): string {
		$now = (int) call_user_func( $this->clock );
		$at  = static fn( int $secs ): string => "'" . gmdate( 'Y-m-d H:i:s', $now + $secs ) . "'";

		return "state = CASE WHEN next_try IS NOT NULL AND attempts >= 3 THEN 'failed' ELSE 'waiting' END, "
			. 'attempts = CASE WHEN next_try IS NULL THEN attempts ELSE attempts + 1 END, '
			. 'next_try = CASE WHEN attempts = 0 THEN ' . $at( 60 ) . ' WHEN attempts = 1 THEN ' . $at( 300 )
			. ' WHEN attempts = 2 THEN ' . $at( 1800 ) . ' WHEN attempts = 3 THEN ' . $at( 7200 ) . ' ELSE NULL END';
	}

	/**
	 * Failed or waiting rows back to queued, as a first try.
	 *
	 * @param string $where Condition.
	 * @return int Rows changed.
	 */
	private function requeue( string $where ): int {
		return $this->update( "state = 'queued', attempts = 0, next_try = NULL, code = NULL, kind = NULL, detail = NULL WHERE {$where}", array() );
	}

	/**
	 * Run "UPDATE table SET <rest>".
	 *
	 * @param string            $rest Everything after SET, with placeholders.
	 * @param array<int, mixed> $args Values.
	 * @return int Rows changed.
	 */
	private function update( string $rest, array $args ): int {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return 0;
		}
		$sql = $wpdb->prepare( 'UPDATE %i SET ' . $rest, array_merge( array( $this->table() ), $args ) );

		return (int) $wpdb->query( $sql );
	}

	/**
	 * Whether a row matches a (prepared) condition.
	 *
	 * @param string $condition SQL condition.
	 */
	private function exists( string $condition ): bool {
		global $wpdb;

		return Lifecycle::ensure() && (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE {$condition} LIMIT 1", $this->table() ) );
	}

	/**
	 * Decode a row's lists.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private function decode( array $row ): array {
		$row['paths'] = (array) json_decode( (string) $row['paths'], true );
		$row['tags']  = (array) json_decode( (string) $row['tags'], true );

		return $row;
	}

	/**
	 * A list of strings: unique, 25 at most.
	 *
	 * @param mixed $items Input.
	 * @return string[]
	 */
	private function list( $items ): array {
		return array_slice( array_values( array_unique( array_map( 'strval', (array) $items ) ) ), 0, self::MAX_LIST );
	}

	/**
	 * The table name.
	 */
	private function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'perfheadless_changes';
	}

	/**
	 * Now, UTC.
	 */
	private function now(): string {
		return $this->at( 0 );
	}

	/**
	 * Now plus seconds, UTC.
	 *
	 * @param int $secs Offset.
	 */
	private function at( int $secs ): string {
		return gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->clock ) + $secs );
	}
}
