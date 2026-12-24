import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { labAnswers, labInstall, labRemove } from './utils/lab';

// SPEC F6 (§12 screen.spec): each status-header line shows for its condition, and where two hold the line higher
// in the table wins. Lines tested: grey (not connected, nothing on), green (a switch on), red (Plain permalinks)
// over green, red (last call refused).
const SCREEN = 'tools.php?page=performant-headless-toolkit';
const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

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
		await requestUtils.rest( { method: 'POST', path: '/performant-headless/v1/changes', data: { paths: [ '/' ] } } ).catch( () => undefined );

		await admin.visitAdminPage( SCREEN );
		await expect( page.locator( '[data-perfheadless-notice]' ) ).toContainText( 'The frontend refused the signature.' );
	} );
} );
