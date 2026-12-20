<?php
/**
 * The event log: one row per thing worth telling the owner (SPEC §9; CORE C6).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Core;

use Performant\HeadlessToolkit\Lifecycle;

/**
 * Writes, trims and reads {prefix}perfheadless_log. Every write also trims, so the 30 days and the 1,000 rows
 * hold without a job. A missing table is never an error: nothing is written and nothing is shown.
 */
final class Events {

	public const MAX_ROWS = 1000;

	public const MAX_DAYS = 30;

	/**
	 * Record one event.
	 *
	 * @param string               $type    Short kind, such as http.
	 * @param array<string, mixed> $data    Details; never a secret, a token, a body or a signature.
	 * @param string               $level   info or failure.
	 * @param string               $message One line for the owner.
	 */
	public static function record( string $type, array $data = array(), string $level = 'info', string $message = '' ): void {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return;
		}
		$table      = Lifecycle::table( 'perfheadless_log' );
		$suppressed = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, a write.
		$inserted = $wpdb->insert(
			$table,
			array(
				'created' => gmdate( 'Y-m-d H:i:s' ),
				'type'    => substr( $type, 0, 20 ),
				'level'   => substr( $level, 0, 10 ),
				'message' => substr( $message, 0, 255 ),
				'data'    => (string) wp_json_encode( $data ),
			)
		);
		if ( $inserted ) {
			self::trim( $table, (int) $wpdb->insert_id );
		}
		$wpdb->suppress_errors( $suppressed );
	}

	/**
	 * Record a failure.
	 *
	 * @param string               $type    Short kind.
	 * @param string               $message One line for the owner.
	 * @param array<string, mixed> $data    Details.
	 */
	public static function failure( string $type, string $message, array $data = array() ): void {
		self::record( $type, $data, 'failure', $message );
	}

	/**
	 * The newest rows, newest first.
	 *
	 * @param int $n How many at most.
	 * @return array<int, array<string, mixed>> Rows with id, created, type, level, message and data (decoded).
	 */
	public static function latest( int $n ): array {
		global $wpdb;
		if ( $n < 1 || ! Lifecycle::ensure() ) {
			return array();
		}
		$suppressed = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table; a screen read, nothing to cache.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', Lifecycle::table( 'perfheadless_log' ), $n ), ARRAY_A );
		$wpdb->suppress_errors( $suppressed );
		if ( ! is_array( $rows ) ) {
			return array();
		}
		foreach ( $rows as &$row ) {
			$decoded     = json_decode( (string) $row['data'], true );
			$row['data'] = is_array( $decoded ) ? $decoded : array();
		}

		return $rows;
	}

	/**
	 * One DELETE: rows older than 30 days, and rows beyond the newest 1,000 (ids only grow).
	 *
	 * @param string $table  Full table name.
	 * @param int    $newest Id of the row just written.
	 */
	private static function trim( string $table, int $newest ): void {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::MAX_DAYS * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created < %s OR id <= %d', $table, $cutoff, $newest - self::MAX_ROWS ) );
	}
}
