<?php
/**
 * Plugin entry point.
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle::register();
		$watcher = new Changes\Watcher();
		$watcher->register();
		( new Changes\Dispatcher( $watcher ) )->register();
		( new Redirects\Store() )->register();
		Jobs\SendJob::register();
		Jobs\CleanupJob::register();
		( new Rest() )->register();
		( new Preview\Redirector() )->register();
		( new PublicRedirect() )->register();
		if ( is_admin() ) {
			( new Admin\Screen() )->register();
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfheadless_loaded' );
	}
}
