<?php
/**
 * Plugin Name:       Performant Headless Toolkit
 * Description:       Preview drafts, refresh changed pages and keep old links working on a headless Next.js frontend. Signed calls, a log of each one, no account.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-headless-toolkit
 *
 * @package Performant\HeadlessToolkit
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFHEADLESS_VERSION', '0.1.0' );
define( 'PERFHEADLESS_FILE', __FILE__ );
define( 'PERFHEADLESS_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\HeadlessToolkit\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\HeadlessToolkit\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\HeadlessToolkit\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( 'Performant\\HeadlessToolkit\\Lifecycle', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Performant\\HeadlessToolkit\\Lifecycle', 'deactivate' ) );

add_action( 'plugins_loaded', array( Performant\HeadlessToolkit\Plugin::class, 'boot' ) );
