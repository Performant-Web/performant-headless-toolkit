<?php
/**
 * Test-only headless lab (SPEC §12) for the Playwright dev site. tests/ never ships (.distignore).
 *
 * The spec that needs it copies this file into the tests site's wp-content/mu-plugins and removes it,
 * and wp-content/perfheadless-lab.jsonl, afterwards (tests/e2e/utils/lab.ts). Answers are chosen with
 * the option perfheadless_lab_answers.
 *
 * @package Performant\HeadlessToolkit
 */

require_once WP_PLUGIN_DIR . '/performant-headless-toolkit/tests/lab/Lab.php';

add_action(
	'muplugins_loaded',
	static function () {
		Performant\HeadlessToolkit\Tests\Lab::start( WP_CONTENT_DIR . '/perfheadless-lab.jsonl' );
	}
);

// The stand-in draft page (SPEC §12): calls GET /preview as a logged-out visitor with the token it was
// given and prints the answer, so Playwright can read what the frontend would get.
add_action(
	'parse_request',
	static function () {
		$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '/lab-frontend/api/draft' !== substr( rtrim( $path, '/' ), -strlen( '/lab-frontend/api/draft' ) ) ) {
			return;
		}
		wp_set_current_user( 0 );
		$request = new WP_REST_Request( 'GET', '/performant-headless/v1/preview' );
		$request->set_param( 'token', isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$response = rest_do_request( $request );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<pre id="lab-preview">' . esc_html( $response->get_status() . "\n" . wp_json_encode( $response->get_data() ) ) . '</pre>';
		exit;
	}
);
