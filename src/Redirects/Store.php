<?php
/**
 * The redirect rules: every row written to or deleted from the redirects table (SPEC F4, §9).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Redirects;

use Performant\HeadlessToolkit\Core\Events;
use Performant\HeadlessToolkit\Lifecycle;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Records a redirect when a published page's path changes, adds and deletes by hand, keeps the cap.
 * Each change that touches a row ends with Map::rebuild().
 */
final class Store {

	public const DEFAULT_CAP = 5000;

	/**
	 * Delete a post's automatic redirects when it is deleted for good (trash fires nothing here).
	 */
	public function register(): void {
		add_action( 'deleted_post', array( $this, 'on_deleted_post' ), 10, 2 );
	}

	/**
	 * The most redirects the table holds.
	 */
	public static function cap(): int {
		return max( 1, (int) apply_filters( 'perfheadless_max_redirects', self::DEFAULT_CAP ) );
	}

	/**
	 * A source as stored: one trailing slash removed.
	 *
	 * @param string $path A path.
	 */
	public static function source( string $path ): string {
		return '/' === substr( $path, -1 ) ? substr( $path, 0, -1 ) : $path;
	}

	/**
	 * The hash a destination is found by: a path without its trailing slash, an address as it is.
	 *
	 * @param string $destination A path or an http(s) address.
	 */
	public static function destination_hash( string $destination ): string {
		return md5( '/' === substr( $destination, 0, 1 ) ? untrailingslashit( $destination ) : $destination );
	}

	/**
	 * Record the path changes of a request, in order (SPEC F4 "Recorded automatically").
	 *
	 * @param array<int, array{0: int, 1: string, 2: string}> $moves    Post id, old path, new path.
	 * @param array<int, array{0: int, 1: string, 2: string}> $children Moves of child pages (F12), recorded after, in four queries however many.
	 */
	public function record_moves( array $moves, array $children = array() ): void {
		if ( ( ! $moves && ! $children ) || ! Lifecycle::ensure() ) {
			return;
		}
		$changed = false;
		foreach ( $moves as $move ) {
			$changed = $this->record_move( (int) $move[0], (string) $move[1], (string) $move[2] ) || $changed;
		}
		$changed = ( $children && $this->record_batch( $children ) ) || $changed;
		if ( $changed ) {
			Map::rebuild();
		}
	}

	/**
	 * One move; true when a row changed.
	 *
	 * @param int    $post_id Post id.
	 * @param string $moved_from     Old path.
	 * @param string $moved_to     New path.
	 */
	private function record_move( int $post_id, string $moved_from, string $moved_to ): bool {
		if ( '' === $moved_to || '' === $moved_from ) {
			return false;
		}
		$changed = $this->make_room( $moved_from, $moved_to );
		$from    = self::source( $moved_from );
		if ( '' === $from ) {
			return $changed;
		}

		return $this->upsert_auto( $post_id, $moved_from, $moved_to, $from ) || $changed;
	}

	/**
	 * F4's steps 1 to 3 for many moves at once: one delete, one update, one read, one insert.
	 * The moves must not depend on each other (child pages of one page). True when a row changed.
	 *
	 * @param array<int, array{0: int, 1: string, 2: string}> $moves Post id, old path, new path.
	 */
	private function record_batch( array $moves ): bool {
		global $wpdb;
		$table = Lifecycle::table( 'perfheadless_redirects' );
		$rows  = array();
		foreach ( $moves as $move ) {
			$from = self::source( (string) $move[1] );
			if ( '' !== $from && '' !== (string) $move[2] && self::source( (string) $move[2] ) !== $from ) {
				$rows[ md5( $from ) ] = array( (int) $move[0], $from, (string) $move[2], (string) $move[1] );
			}
		}
		if ( ! $rows ) {
			return false;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- our own table; the SQL is built from placeholders only.
		$new_hashes = array();
		$old_hashes = array();
		$set_dest   = '';
		$set_hash   = '';
		$args       = array();
		$hash_args  = array();
		foreach ( $rows as $row ) {
			$new_hashes[] = md5( self::source( $row[2] ) );
			$old_hash     = self::destination_hash( $row[3] );
			$old_hashes[] = $old_hash;
			$set_dest    .= ' WHEN %s THEN %s';
			$args[]       = $old_hash;
			$args[]       = $row[2];
			$set_hash    .= ' WHEN %s THEN %s';
			$hash_args[]  = $old_hash;
			$hash_args[]  = self::destination_hash( $row[2] );
		}
		$in      = implode( ',', array_fill( 0, count( $rows ), '%s' ) );
		$deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE source_hash IN ({$in})", array_merge( array( $table ), $new_hashes ) ) );
		$moved   = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET destination = CASE destination_hash{$set_dest} END, destination_hash = CASE destination_hash{$set_hash} END WHERE destination_hash IN ({$in})",
				array_merge( array( $table ), $args, $hash_args, $old_hashes )
			)
		);
		// The rows that exist and the row count in one read.
		$known = $wpdb->get_results( $wpdb->prepare( "SELECT source_hash AS k FROM %i WHERE source_hash IN ({$in}) UNION ALL SELECT CONCAT('#', COUNT(*)) FROM %i", array_merge( array( $table ), array_keys( $rows ), array( $table ) ) ), ARRAY_N );
		$total = 0;
		$exist = array();
		foreach ( (array) $known as $found ) {
			if ( '#' === substr( $found[0], 0, 1 ) ) {
				$total = (int) substr( $found[0], 1 );
			} else {
				$exist[ $found[0] ] = true;
			}
		}
		$room    = max( 0, self::cap() - $total );
		$values  = array();
		$refused = null;
		foreach ( $rows as $hash => $row ) {
			if ( ! isset( $exist[ $hash ] ) && $room-- <= 0 ) {
				$refused = $refused ?? $row;
				continue;
			}
			$values[] = $wpdb->prepare( "(%s,%s,%s,%s,1,'auto',%d,%s)", $hash, $row[1], $row[2], self::destination_hash( $row[2] ), $row[0], gmdate( 'Y-m-d H:i:s' ) );
		}
		if ( $values ) {
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (source_hash, source, destination, destination_hash, permanent, origin, object_id, created) VALUES ', $table ) . implode( ',', $values ) . ' ON DUPLICATE KEY UPDATE source = VALUES(source), destination = VALUES(destination), destination_hash = VALUES(destination_hash), permanent = 1, origin = \'auto\', object_id = VALUES(object_id), created = VALUES(created)' );
		}
		// phpcs:enable
		if ( $refused ) {
			Events::record(
				'redirect',
				array(
					'source'      => $refused[3],
					'destination' => $refused[2],
				),
				'warning',
				'Redirect not added: the redirect limit is reached.'
			);
		}

		return $deleted > 0 || $moved > 0 || (bool) $values;
	}

	/**
	 * Steps 1 and 2 of a move: drop the row the new path's address already has, then point every
	 * row that went to the old path at the new one. True when a row changed.
	 *
	 * @param string $moved_from Old path.
	 * @param string $moved_to   New path.
	 */
	private function make_room( string $moved_from, string $moved_to ): bool {
		global $wpdb;
		$table = Lifecycle::table( 'perfheadless_redirects' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- our own table.
		$deleted = (int) $wpdb->delete( $table, array( 'source_hash' => md5( self::source( $moved_to ) ) ) );
		$moved   = $wpdb->update(
			$table,
			array(
				'destination'      => $moved_to,
				'destination_hash' => self::destination_hash( $moved_to ),
			),
			array( 'destination_hash' => self::destination_hash( $moved_from ) )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return $deleted > 0 || ( is_int( $moved ) && $moved > 0 );
	}

	/**
	 * Step 3 of a move: the old path becomes an automatic row, unless the cap is reached.
	 * False when it was refused (and the warning recorded).
	 *
	 * @param int    $post_id    Post id.
	 * @param string $moved_from Old path.
	 * @param string $moved_to   New path.
	 * @param string $from       The old path, normalised.
	 */
	private function upsert_auto( int $post_id, string $moved_from, string $moved_to, string $from ): bool {
		global $wpdb;
		$table = Lifecycle::table( 'perfheadless_redirects' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- our own table.
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE source_hash = %s', $table, md5( $from ) ) );
		if ( ! $id && $this->count() >= self::cap() ) {
			Events::record(
				'redirect',
				array(
					'source'      => $moved_from,
					'destination' => $moved_to,
				),
				'warning',
				'Redirect not added: the redirect limit is reached.'
			);
			return false;
		}
		$row = array(
			'source_hash'      => md5( $from ),
			'source'           => $from,
			'destination'      => $moved_to,
			'destination_hash' => self::destination_hash( $moved_to ),
			'permanent'        => 1,
			'origin'           => 'auto',
			'object_id'        => $post_id,
			'created'          => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( $id ) {
			$wpdb->update( $table, $row, array( 'id' => $id ) );
		} else {
			$wpdb->insert( $table, $row );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return true;
	}

	/**
	 * A post was deleted for good.
	 *
	 * @param int   $post_id Post id.
	 * @param mixed $post    The post (unused).
	 */
	public function on_deleted_post( $post_id, $post = null ): void {
		unset( $post );
		global $wpdb;
		// Never creates a table: a post is deleted on every site, with or without redirects.
		if ( (int) get_option( Lifecycle::VERSION_OPTION, 0 ) < Lifecycle::DB_VERSION ) {
			return;
		}
		$suppressed = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table.
		$gone = $wpdb->delete(
			Lifecycle::table( 'perfheadless_redirects' ),
			array(
				'origin'    => 'auto',
				'object_id' => (int) $post_id,
			)
		);
		$wpdb->suppress_errors( $suppressed );
		if ( $gone ) {
			Map::rebuild();
		}
	}

	/**
	 * Add a redirect by hand.
	 *
	 * @param string $source    Path to redirect from.
	 * @param string $destination Path or http(s) address.
	 * @param bool   $temporary Whether it is temporary (302).
	 * @param bool   $rebuild   False to leave the list for the caller to rebuild (an import).
	 * @return int|WP_Error The new id.
	 */
	public function add( string $source, string $destination, bool $temporary, bool $rebuild = true ) {
		return $this->insert( $source, $destination, $temporary ? 0 : 1, 'manual', 0, $rebuild );
	}

	/**
	 * Add an automatic, permanent redirect for a post (an old slug WordPress stored, SPEC F9).
	 *
	 * @param int    $post_id     The post the row belongs to.
	 * @param string $source      Path to redirect from.
	 * @param string $destination Path to redirect to.
	 * @param bool   $rebuild     False to leave the list for the caller to rebuild.
	 * @return int|WP_Error The new id.
	 */
	public function add_auto( int $post_id, string $source, string $destination, bool $rebuild = false ) {
		return $this->insert( $source, $destination, 1, 'auto', $post_id, $rebuild );
	}

	/**
	 * The checks and the insert behind add() and add_auto().
	 *
	 * @param string $source      Path to redirect from.
	 * @param string $destination Path or http(s) address.
	 * @param int    $permanent   1 for a 301, 0 for a 302.
	 * @param string $origin      manual or auto.
	 * @param int    $object_id   The post id for an auto row, else 0.
	 * @param bool   $rebuild     Whether to rebuild the list.
	 * @return int|WP_Error The new id.
	 */
	private function insert( string $source, string $destination, int $permanent, string $origin, int $object_id, bool $rebuild ) {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return new WP_Error( 'perfheadless_table_missing', __( 'The redirects table is missing.', 'performant-headless-toolkit' ), array( 'status' => 500 ) );
		}
		$from  = self::source( $source );
		$error = $this->check( $source, $destination );
		if ( $error ) {
			return $error;
		}
		$table = Lifecycle::table( 'perfheadless_redirects' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table.
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE source_hash = %s', $table, md5( $from ) ) ) ) {
			return new WP_Error( 'perfheadless_redirect_exists', __( 'A redirect from this address already exists', 'performant-headless-toolkit' ), array( 'status' => 409 ) );
		}
		$cap = self::cap();
		if ( $this->count() >= $cap ) {
			/* translators: %s: the number of redirects allowed. */
			$message = sprintf( __( '%s redirects is the limit. Delete some, or raise it with the perfheadless_max_redirects filter.', 'performant-headless-toolkit' ), number_format_i18n( $cap ) );
			return new WP_Error( 'perfheadless_redirect_cap', $message, array( 'status' => 409 ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table.
		$wpdb->insert(
			$table,
			array(
				'source_hash'      => md5( $from ),
				'source'           => $from,
				'destination'      => $destination,
				'destination_hash' => self::destination_hash( $destination ),
				'permanent'        => $permanent,
				'origin'           => $origin,
				'object_id'        => $object_id,
				'created'          => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( $rebuild ) {
			Map::rebuild();
		}

		return $id;
	}

	/**
	 * The refusal for a bad source or destination, or null; add() runs it first.
	 *
	 * @param string $source      Path to redirect from.
	 * @param string $destination Path or http(s) address.
	 */
	public function check( string $source, string $destination ): ?WP_Error {
		$from = self::source( $source );

		return $this->check_source( $source, $from ) ?? $this->check_destination( $destination, $from );
	}

	/**
	 * Delete one redirect.
	 *
	 * @param int $id Row id.
	 * @return bool False when there was no such row.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table.
		$gone = (int) $wpdb->delete( Lifecycle::table( 'perfheadless_redirects' ), array( 'id' => $id ) ) > 0;
		if ( $gone ) {
			Map::rebuild();
		}

		return $gone;
	}

	/**
	 * The id of the redirect from a source, or null.
	 *
	 * @param string $source A path, with or without its trailing slash.
	 */
	public function find( string $source ): ?int {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE source_hash = %s', Lifecycle::table( 'perfheadless_redirects' ), md5( self::source( $source ) ) ) );

		return $id ? (int) $id : null;
	}

	/**
	 * One page of rows, highest id first (for WP-CLI).
	 *
	 * @param int $page     Page number, 1 or more.
	 * @param int $per_page Rows a page.
	 * @return array<int, array<string, mixed>>
	 */
	public function by_id( int $page, int $per_page ): array {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', Lifecycle::table( 'perfheadless_redirects' ), $per_page, ( max( 1, $page ) - 1 ) * $per_page ), ARRAY_A );

		return (array) $rows;
	}

	/**
	 * One page of redirects for the Redirects tab, newest first (by created, then id).
	 *
	 * @param string $search   Part of a source; '' lists all.
	 * @param int    $page     Page number, 1 or more; a page past the last shows the last.
	 * @param int    $per_page Rows a page.
	 * @return array{rows: array<int, array<string, mixed>>, total: int, page: int}
	 */
	public function page( string $search, int $page, int $per_page = 50 ): array {
		global $wpdb;
		$empty = array(
			'rows'  => array(),
			'total' => 0,
			'page'  => 1,
		);
		if ( ! Lifecycle::ensure() ) {
			return $empty;
		}
		$per_page = max( 1, $per_page );
		$table    = Lifecycle::table( 'perfheadless_redirects' );
		$where    = '' === $search ? '' : $wpdb->prepare( 'WHERE source LIKE %s', '%' . $wpdb->esc_like( $search ) . '%' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our own table; $where is prepared above.
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} {$where}" );
		$page  = min( max( 1, $page ), max( 1, (int) ceil( $total / $per_page ) ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} {$where} ORDER BY created DESC, id DESC LIMIT %d OFFSET %d", $per_page, ( $page - 1 ) * $per_page ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array(
			'rows'  => (array) $rows,
			'total' => $total,
			'page'  => $page,
		);
	}

	/**
	 * Refuse a bad source.
	 *
	 * @param string $source As given.
	 * @param string $from   Normalised.
	 */
	private function check_source( string $source, string $from ): ?WP_Error {
		if ( '/' !== substr( $source, 0, 1 ) || '' === $from || '/' === $from || false !== strpbrk( $source, '?#' ) || strlen( $source ) > 1024 ) {
			return new WP_Error( 'perfheadless_bad_source', __( 'Enter a path like /old-page', 'performant-headless-toolkit' ), array( 'status' => 400 ) );
		}
		return null;
	}

	/**
	 * Refuse a bad destination.
	 *
	 * @param string $destination As given.
	 * @param string $from        The normalised source.
	 */
	private function check_destination( string $destination, string $from ): ?WP_Error {
		$is_path = '/' === substr( $destination, 0, 1 ) && '//' !== substr( $destination, 0, 2 );
		$parts   = $is_path ? array() : wp_parse_url( $destination );
		$is_url  = is_array( $parts ) && ! empty( $parts['host'] ) && in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true );
		if ( ( ! $is_path && ! $is_url ) || strlen( $destination ) > 2000 ) {
			return new WP_Error( 'perfheadless_bad_destination', __( 'Enter a path like /new-page/ or an address starting with https://', 'performant-headless-toolkit' ), array( 'status' => 400 ) );
		}
		if ( $is_path && untrailingslashit( $destination ) === $from ) {
			return new WP_Error( 'perfheadless_bad_destination', __( 'The source and the destination are the same address.', 'performant-headless-toolkit' ), array( 'status' => 400 ) );
		}
		return null;
	}

	/**
	 * How many rows the table holds; 0 when the table is missing.
	 */
	public function count(): int {
		global $wpdb;
		if ( ! Lifecycle::ensure() ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Lifecycle::table( 'perfheadless_redirects' ) ) );
	}
}
