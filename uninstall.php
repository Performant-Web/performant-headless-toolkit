<?php
/**
 * Uninstall: Lifecycle removes what SPEC §9's stored-data table says uninstall removes (SPEC §14).
 *
 * @package Performant\HeadlessToolkit
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// On a PHP or WordPress too old for the plugin, it never ran and stored nothing.
if ( ! Performant\HeadlessToolkit\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\HeadlessToolkit\Autoloader::register( __DIR__ . '/src' );

call_user_func( array( 'Performant\\HeadlessToolkit\\Lifecycle', 'uninstall' ) );
