<?php
/**
 * Activation, upgrade, deactivation and uninstall, and the per-site tables (SPEC §9, §11, §14; CORE C12, C13).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit;

use Performant\HeadlessToolkit\Core\ActionSchedulerStore;
use Performant\HeadlessToolkit\Core\Jobs;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Jobs\SendJob;

/**
 * Owns the three tables and everything the plugin stores: creates them on activation and on demand, runs the
 * migrations, and removes what SPEC §9's stored-data table says uninstall removes. Never runs on a front-end
 * page load and never makes a request.
 */
final class Lifecycle {

	/**
	 * The schema version this code expects. Each number above the stored one has a migration below.
	 */
	public const DB_VERSION = 1;

	public const VERSION_OPTION = 'perfheadless_db_version';

	public const KEEP_DATA_OPTION = 'perfheadless_keep_data';

	public const CLEANED_OPTION = 'perfheadless_cleaned';

	/**
	 * Table names without the site's prefix.
	 */
	public const TABLES = array( 'perfheadless_changes', 'perfheadless_redirects', 'perfheadless_log' );

	/**
	 * Per-site options removed on uninstall, whatever Keep data says (SPEC §9).
	 */
	public const OPTIONS = array(
		'perfheadless_settings',
		'perfheadless_secret',
		'perfheadless_db_version',
		'perfheadless_state',
		'perfheadless_redirect_map',
		'perfheadless_redirect_version',
		'perfheadless_keep_data',
		'perfheadless_path_rules',
		Jobs::OPTION,
	);

	/**
	 * Sites handled per get_sites() call during a network uninstall (SPEC §14).
	 */
	private const SITES_PER_PAGE = 100;

	/**
	 * Hook up the admin-side work and the multisite site hooks.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'upgrade' ) );
		add_action( 'admin_init', array( self::class, 'add_privacy_text' ) );
		add_action( 'wp_initialize_site', array( self::class, 'initialize_site' ), 20 );
		// Before core drops the site's tables at priority 10, so our options can still be deleted.
		add_action( 'wp_uninitialize_site', array( self::class, 'uninitialize_site' ), 5 );
	}

	/**
	 * Activation: the current site's tables only; other sites of a network get theirs through ensure() (SPEC §11).
	 */
	public static function activate(): void {
		if ( is_multisite() ) {
			delete_site_option( self::CLEANED_OPTION );
		}
		if ( self::migrate( 0 ) && self::has_redirects() ) {
			Redirects\Map::rebuild();
		}
		// An autoloaded settings row, so a front-end request never queries for a missing option (SPEC §10: +0 queries).
		if ( false === get_option( Settings::OPTION ) ) {
			Settings::update( array() );
		}
		Jobs::daily( 'cleanup' );
		SendJob::for_site()->ensure();
	}

	/**
	 * Whether the redirects table holds a row (a re-activation with kept data).
	 */
	private static function has_redirects(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a one-row existence check.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', self::table( 'perfheadless_redirects' ) ) );
	}

	/**
	 * Deactivation: stop the jobs, keep everything stored (SPEC §14).
	 */
	public static function deactivate(): void {
		self::unschedule_all();
		Jobs::clear_locks();
	}

	/**
	 * Keep the data when the plugin is deleted, or not. The one setter, for the screen and the REST route.
	 *
	 * @param bool $keep Whether to keep it.
	 */
	public static function set_keep_data( bool $keep ): void {
		update_option( self::KEEP_DATA_OPTION, $keep, false );
	}

	/**
	 * Make sure this site's tables exist at the current schema version. The one call made before writing to a
	 * table, and on load of the screen and WP-CLI; never on a front-end page load.
	 *
	 * @return bool Whether the tables exist.
	 */
	public static function ensure(): bool {
		if ( self::is_cleaned() ) {
			return false;
		}
		$stored = (int) get_option( self::VERSION_OPTION, 0 );
		if ( $stored >= self::DB_VERSION ) {
			return true;
		}

		return self::migrate( $stored );
	}

	/**
	 * On admin_init: run the migrations of a site that has tables at an older version. A site with none waits for
	 * ensure() (SPEC §11).
	 */
	public static function upgrade(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) > 0 ) {
			self::ensure();
		}
	}

	/**
	 * A new site of the network gets its tables when the plugin is active on the whole network.
	 *
	 * @param \WP_Site $site The new site.
	 */
	public static function initialize_site( $site ): void {
		if ( ! self::is_network_active() ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::ensure();
		restore_current_blog();
	}

	/**
	 * A deleted site loses its tables and options, Keep data or not: the site itself is gone.
	 *
	 * @param \WP_Site $site The site being deleted.
	 */
	public static function uninitialize_site( $site ): void {
		switch_to_blog( (int) $site->blog_id );
		self::clean_site( false );
		restore_current_blog();
	}

	/**
	 * Uninstall: every site's options, jobs and, unless that site keeps its data, its tables (SPEC §14).
	 */
	public static function uninstall(): void {
		if ( ! is_multisite() ) {
			self::clean_site( (bool) get_option( self::KEEP_DATA_OPTION ) );
			return;
		}
		if ( ! get_site_option( self::CLEANED_OPTION ) ) {
			self::clean_network();
		}
		delete_site_option( self::CLEANED_OPTION );
	}

	/**
	 * `wp performant-headless cleanup --network`: what uninstall does for each site, then mark the network cleaned
	 * so nothing of ours runs until the plugin is activated again (SPEC §14). Walks again when already cleaned.
	 *
	 * @param callable|null $progress Called with the first and last site number after each page of sites.
	 * @return int The number of sites walked.
	 */
	public static function cleanup_network( ?callable $progress = null ): int {
		$walked = self::clean_network( $progress );
		update_site_option( self::CLEANED_OPTION, 1 );

		return $walked;
	}

	/**
	 * Whether the network was cleaned and the plugin has not been activated since.
	 */
	public static function is_cleaned(): bool {
		return is_multisite() && (bool) get_site_option( self::CLEANED_OPTION );
	}

	/**
	 * The text suggested for the site's privacy policy (CORE C13, SPEC §13).
	 */
	public static function add_privacy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = __( "This site can tell its headless frontend, at the address the site's owner saved, which public pages changed, so the frontend can show the new version. When the owner switches it on, visitors of this WordPress address are sent to the same address on the frontend. The plugin stores no personal data and sends nothing to its makers.", 'performant-headless-toolkit' );
		wp_add_privacy_policy_content( 'Performant Headless Toolkit', wp_kses_post( wpautop( $text, false ) ) );
	}

	/**
	 * The full name of one of our tables on the current site.
	 *
	 * @param string $name One of TABLES.
	 */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . $name;
	}

	/**
	 * Run the migrations above $from, in order, then record the version. A failure is stored in the run state,
	 * never thrown or shown as a notice (SPEC §14).
	 *
	 * @param int $from The stored schema version.
	 * @return bool Whether the tables exist afterwards.
	 */
	private static function migrate( int $from ): bool {
		$migrations = array(
			1 => array( self::class, 'create_tables' ),
		);
		foreach ( $migrations as $version => $migration ) {
			if ( $version <= $from ) {
				continue;
			}
			$error = $migration();
			if ( null !== $error ) {
				Settings::update_state( array( 'table_error' => $error ) );
				return false;
			}
		}
		update_option( self::VERSION_OPTION, (string) self::DB_VERSION, true );
		Settings::update_state( array( 'table_error' => null ) );

		return true;
	}

	/**
	 * Migration 1: create the three tables with dbDelta() and check each exists. Idempotent.
	 *
	 * @return string|null The database error, or null when every table exists.
	 */
	private static function create_tables(): ?string {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset    = $wpdb->get_charset_collate();
		$suppressed = $wpdb->suppress_errors();
		$error      = null;
		foreach ( require __DIR__ . '/tables.php' as $name => $columns ) {
			$table = self::table( $name );
			dbDelta( "CREATE TABLE {$table} (\n{$columns}\n) {$charset};" );
			$last = (string) $wpdb->last_error;
			if ( ! self::table_exists( $table ) ) {
				/* translators: %s: database table name. */
				$error = '' !== $last ? $last : sprintf( __( 'Table %s is missing', 'performant-headless-toolkit' ), $table );
				break;
			}
		}
		$wpdb->suppress_errors( $suppressed );

		return $error;
	}

	/**
	 * Whether a table exists on the current database.
	 *
	 * @param string $table Full table name.
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a schema check, nothing to cache.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Remove the current site's options and jobs, and its tables unless it keeps its data.
	 *
	 * @param bool $keep_data Whether the tables stay.
	 */
	private static function clean_site( bool $keep_data ): void {
		global $wpdb;
		self::unschedule_all();
		ActionSchedulerStore::purge();
		Jobs::clear_locks();
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		if ( $keep_data ) {
			return;
		}
		foreach ( self::TABLES as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing our own table.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( $name ) ) );
		}
	}

	/**
	 * Clean every site of the network, 100 at a time, each with its own Keep data.
	 *
	 * @param callable|null $progress Called with the first and last site number after each page.
	 * @return int The number of sites walked.
	 */
	private static function clean_network( ?callable $progress = null ): int {
		$offset = 0;
		$walked = 0;
		do {
			$ids = get_sites(
				array(
					'number' => self::SITES_PER_PAGE,
					'offset' => $offset,
					'fields' => 'ids',
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				self::clean_site( (bool) get_option( self::KEEP_DATA_OPTION ) );
				restore_current_blog();
			}
			if ( null !== $progress && array() !== $ids ) {
				$progress( $offset + 1, $offset + count( $ids ) );
			}
			$walked += count( $ids );
			$offset += self::SITES_PER_PAGE;
			$full    = count( $ids ) === self::SITES_PER_PAGE;
		} while ( $full );

		return $walked;
	}

	/**
	 * Unschedule every job of ours on the current site, on both runners.
	 */
	private static function unschedule_all(): void {
		Jobs::unschedule_all();
	}

	/**
	 * Whether the plugin is active on the whole network.
	 */
	private static function is_network_active(): bool {
		$active = (array) get_site_option( 'active_sitewide_plugins', array() );
		return isset( $active[ plugin_basename( PERFHEADLESS_FILE ) ] );
	}
}
