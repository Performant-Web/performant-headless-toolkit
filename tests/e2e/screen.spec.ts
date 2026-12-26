import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { labAnswers, labInstall, labRemove } from './utils/lab';

// SPEC F6 (§12 screen.spec): each status-header line shows for its condition, and where two hold the line higher
// in the table wins. Lines tested: grey (not connected, nothing on), green (a switch on), red (Plain permalinks)
// over green, red (last call refused).
const SCREEN = 'tools.php?page=performant-headless-toolkit';
const CAP_MU = 'wp-content/mu-plugins/perfheadless-cap.php';
const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

type Rest = { rest: ( options: Record< string, unknown > ) => Promise< unknown > };

async function connect( requestUtils: Rest, baseURL: string | undefined ) {
	const data = { frontend_url: `${ baseURL }/lab-frontend`, secret: SECRET, refresh_on: true };
	await requestUtils.rest( { method: 'POST', path: '/performant-headless/v1/connection', data } );
}

// Written straight to the table so no test waits on the retry clock.
function seedChange( state: 'failed' | 'waiting', detail: string ) {
	const next = 'waiting' === state ? 'gmdate( "Y-m-d H:i:s", time() + 3600 )' : 'null';
	testsCli(
		`wp eval 'global $wpdb; $wpdb->insert( $wpdb->prefix . "perfheadless_changes", array( "created" => gmdate( "Y-m-d H:i:s" ), "reason" => "manual", "object_type" => "none", "object_id" => 0, "paths" => "[\\"/\\"]", "tags" => "[]", "state" => "${ state }", "attempts" => 1, "next_try" => ${ next }, "detail" => "${ detail }" ) );'`
	);
}

test.describe( 'Status header (F6)', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		testsCli( 'wp option delete perfheadless_settings perfheadless_secret perfheadless_state || true' );
		testsCli( "wp rewrite structure '/%postname%/' --hard && wp rewrite flush --hard || true" );
		testsCli( 'wp eval "Performant\\HeadlessToolkit\\Lifecycle::ensure(); global \\$wpdb; \\$wpdb->query( \'TRUNCATE TABLE \' . \\$wpdb->prefix . \'perfheadless_changes\' );"' );
		labInstall();
		await requestUtils.setupRest();
	} );

	test.afterEach( async () => {
		testsCli( "wp rewrite structure '/%postname%/' --hard && wp rewrite flush --hard || true" );
		testsCli( 'wp option delete perfheadless_settings perfheadless_secret perfheadless_state || true' );
		labRemove();
	} );

	test( 'grey, then green, then red over green', async ( { admin, page, requestUtils, baseURL } ) => {
		const notice = page.locator( '[data-perfheadless-notice]' );
		await admin.visitAdminPage( SCREEN );
		await expect( notice ).toContainText( 'Not connected yet' );

		const data = { frontend_url: `${ baseURL }/lab-frontend`, secret: SECRET };
		await requestUtils.rest( { method: 'POST', path: '/performant-headless/v1/connection', data } );
		await admin.visitAdminPage( SCREEN );
		await expect( notice ).toContainText( 'Nothing is switched on yet' );

		await requestUtils.rest( { method: 'POST', path: '/performant-headless/v1/connection', data: { refresh_on: true } } );
		await admin.visitAdminPage( SCREEN );
		await expect( notice ).toContainText( 'Connected to' );
		await expect( notice ).not.toContainText( 'Nothing is switched on yet' );

		testsCli( "wp rewrite structure '' --hard" );
		await admin.visitAdminPage( SCREEN );
		await expect( notice ).toContainText( 'Permalinks are set to Plain' );
	} );

	test( 'the refused-signature line shows for a refused call', async ( { admin, page, requestUtils, baseURL } ) => {
		const data = { frontend_url: `${ baseURL }/lab-frontend`, secret: SECRET, refresh_on: true };
		await requestUtils.rest( { method: 'POST', path: '/performant-headless/v1/connection', data } );
		labAnswers( { '/api/revalidate': [ '401' ] } );
		const sent = await requestUtils.rest( { method: 'POST', path: '/performant-headless/v1/changes', data: { paths: [ '/' ] } } );
		expect( sent ).toBeDefined();

		await admin.visitAdminPage( SCREEN );
		await expect( page.locator( '[data-perfheadless-notice]' ) ).toContainText( 'The frontend refused the signature.' );
		// The refused call also left a failed change; the red line is higher in the table, so it wins over the amber one.
		await expect( page.locator( '[data-perfheadless-notice]' ) ).not.toContainText( 'could not be sent to the frontend' );
	} );

	test( 'the amber line for a failed change, with the count', async ( { admin, page, requestUtils, baseURL } ) => {
		await connect( requestUtils, baseURL );
		seedChange( 'failed', 'HTTP 500' );
		seedChange( 'failed', 'HTTP 500' );
		await admin.visitAdminPage( SCREEN );
		await expect( page.locator( '[data-perfheadless-notice]' ) ).toContainText( '2 changes could not be sent to the frontend.' );
	} );

	test( 'the amber line for a waiting change; a failed one is higher in the table', async ( { admin, page, requestUtils, baseURL } ) => {
		await connect( requestUtils, baseURL );
		seedChange( 'waiting', 'HTTP 503' );
		const notice = page.locator( '[data-perfheadless-notice]' );
		await admin.visitAdminPage( SCREEN );
		await expect( notice ).toContainText( "The frontend isn't answering (HTTP 503). 1 change is waiting" );

		seedChange( 'failed', 'HTTP 500' );
		await admin.visitAdminPage( SCREEN );
		await expect( notice ).toContainText( '1 change could not be sent to the frontend.' );
		await expect( notice ).not.toContainText( "isn't answering" );
	} );

	test( 'the amber line for the redirect limit, connected or not', async ( { admin, page, requestUtils } ) => {
		// A redirect left by an earlier spec would make the add answer 409 (the cap is 1 here), so start empty.
		testsCli( `wp eval 'global $wpdb; $wpdb->query( "DELETE FROM " . $wpdb->prefix . "perfheadless_redirects" );'` );
		testsCli( 'mkdir -p wp-content/mu-plugins' );
		testsCli( `printf '%s' "<?php add_filter( 'perfheadless_max_redirects', fn() => 1 );" > ${ CAP_MU }` );
		try {
			await requestUtils.rest( { method: 'POST', path: '/performant-headless/v1/redirects', data: { source: '/cap-from', destination: '/cap-to' } } );
			await admin.visitAdminPage( SCREEN );
			await expect( page.locator( '[data-perfheadless-notice]' ) ).toContainText( '1 redirects is the limit. New ones are not being added.' );
		} finally {
			testsCli( `rm -f ${ CAP_MU }` );
			testsCli( `wp eval 'global $wpdb; $wpdb->query( "DELETE FROM " . $wpdb->prefix . "perfheadless_redirects" );'` );
		}
	} );
} );
