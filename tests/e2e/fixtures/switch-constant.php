<?php
/**
 * Test-only: owns the "Send visitors to the frontend" switch with a wp-config.php-style constant (SPEC F11).
 * tests/ never ships (.distignore); tests/e2e/connect.spec.ts copies this into mu-plugins and removes it.
 *
 * @package Performant\HeadlessToolkit
 */

if ( ! defined( 'PERFHEADLESS_PUBLIC_REDIRECT_ON' ) ) {
	define( 'PERFHEADLESS_PUBLIC_REDIRECT_ON', true );
}
