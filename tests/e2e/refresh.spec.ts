import { test, expect, type Admin, type Editor } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { runDueCron, testsCli } from './utils/debug-log';
import { headlessFixture, headlessFixtureRemove, type HeadlessFixture } from './utils/fixture';
import { labAnswers, labInstall, labRemove, labRequests } from './utils/lab';

// SPEC F3's main flow and Must never 2 (§12): an editor saves a published post, the frontend is told
// with one signed call, and the Activity tab shows the result; with the frontend down the save is the same.
const ACTIVITY = 'tools.php?page=performant-headless-toolkit&tab=activity';
const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

type Row = { id: string; object_id: string; state: string };

/** The newest change row (by id), or null. */
function newestRow(): Row | null {
	const out = testsCli(
		`wp eval 'global $wpdb; echo wp_json_encode( $wpdb->get_row( "SELECT id, object_id, state FROM {$wpdb->prefix}perfheadless_changes ORDER BY id DESC LIMIT 1" ) );'`
	);
	return JSON.parse( out ) as Row | null;
}

/**
 * The newest row's state (or "no row") after running what is due, as WP-Cron would, and the send job once,
 * as its runner would: Action Scheduler, when active, can hold a run made during setup for its stale wait.
 */
function stateAfterDueJobs(): string {
	runDueCron();
	testsCli( `wp eval 'Performant\\HeadlessToolkit\\Core\\Jobs::run( "send" );'` );
	return newestRow()?.state ?? 'no row';
}

/** The revalidate calls the lab logged. */
function revalidateCalls() {
	return labRequests().filter( ( r ) => r.method === 'POST' && r.lab_route === '/api/revalidate' );
}

/** Change a post's title in the block editor and save; returns the save request's REST status. */
async function editTitle( page: Page, admin: Admin, editor: Editor, id: number, title: string ): Promise< number > {
	await admin.editPost( id );
	await editor.canvas.getByRole( 'textbox', { name: 'Add title' } ).fill( title );
	const saved = page.waitForResponse(
		( r ) => r.request().method() !== 'GET' && new RegExp( `/wp/v2/posts/${ id }(\\?|&|$)` ).test( decodeURIComponent( r.url() ) )
	);
	await page.getByRole( 'region', { name: 'Editor top bar' } ).getByRole( 'button', { name: /^(Update|Save)$/ } ).click();
	const status = ( await saved ).status();
	await expect( page.locator( '.components-snackbar', { hasText: 'Post updated.' } ) ).toBeVisible();
	return status;
}

test.describe( 'Refresh on publish (F3)', () => {
	let fixture: HeadlessFixture;

	test.beforeAll( async ( { requestUtils, baseURL } ) => {
		testsCli( 'wp option delete perfheadless_settings perfheadless_secret perfheadless_state || true' );
		labInstall();
		testsCli( "wp rewrite structure '/%postname%/' --hard && wp rewrite flush --hard || true" );
		fixture = headlessFixture();
		await requestUtils.setupRest();
		await requestUtils.rest( {
			method: 'POST',
			path: '/performant-headless/v1/connection',
			data: { frontend_url: `${ baseURL }/lab-frontend`, secret: SECRET, refresh_on: true, preview_on: false, redirects_on: false, public_redirect_on: false },
		} );
	} );

	test.beforeEach( () => {
		testsCli( 'wp eval "Performant\\HeadlessToolkit\\Lifecycle::ensure(); global \\$wpdb; \\$wpdb->query( \'TRUNCATE TABLE \' . \\$wpdb->prefix . \'perfheadless_changes\' );"' );
		// A retry an earlier run scheduled for later would hold back this test's send until then.
		testsCli( `wp eval 'Performant\\HeadlessToolkit\\Core\\Jobs::cancel( "send" );'` );
		testsCli( 'rm -f wp-content/perfheadless-lab.jsonl' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: '/performant-headless/v1/connection' } );
		labRemove();
		headlessFixtureRemove();
	} );

	test( 'the frontend answers 200: one signed call and a Sent row', async ( { admin, editor, page } ) => {
		labAnswers( { '/api/revalidate': [ '200' ] } );
		const id = fixture.posts[ 0 ];
		const title = `Lab post 1 ${ Date.now() }`;

		await editTitle( page, admin, editor, id, title );
		const callsAfterDueJobs = () => {
			stateAfterDueJobs();
			return revalidateCalls().length;
		};
		await expect.poll( callsAfterDueJobs, { timeout: 30_000 } ).toBe( 1 );
		expect( newestRow()?.state ).toBe( 'sent' );

		const calls = revalidateCalls();
		expect( calls ).toHaveLength( 1 );
		const body = JSON.parse( calls[ 0 ].body );
		expect( body.paths ).toEqual( expect.arrayContaining( [ '/lab-post-1/', '/', '/category/lab-news/' ] ) );
		expect( body.tags ).toEqual( expect.arrayContaining( [ `post-${ id }`, 'type-post' ] ) );
		expect( Object.keys( calls[ 0 ].headers ).map( ( h ) => h.toLowerCase() ) ).toContain( 'x-performant-signature' );

		await admin.visitAdminPage( ACTIVITY );
		const row = page.locator( 'table.wp-list-table tbody tr' ).first();
		await expect( row ).toContainText( title );
		await expect( row ).toContainText( 'Sent' );
		await expect( row.locator( 'td' ).nth( 5 ) ).toContainText( '200' );
	} );

	test( 'the frontend is down: the save is the same and the row is Waiting', async ( { admin, editor, page, requestUtils } ) => {
		const id = fixture.posts[ 1 ];

		await requestUtils.rest( { method: 'POST', path: '/performant-headless/v1/connection', data: { refresh_on: false } } );
		const baseline = await editTitle( page, admin, editor, id, `Lab post 2 off ${ Date.now() }` );

		await requestUtils.rest( { method: 'POST', path: '/performant-headless/v1/connection', data: { refresh_on: true } } );
		labAnswers( { '/api/revalidate': [ 'refused' ] } );
		const title = `Lab post 2 ${ Date.now() }`;
		const status = await editTitle( page, admin, editor, id, title );
		expect( status ).toBe( baseline );

		await expect.poll( stateAfterDueJobs, { timeout: 30_000 } ).toBe( 'waiting' );
		expect( newestRow()?.object_id ).toBe( String( id ) );

		await admin.visitAdminPage( ACTIVITY );
		const row = page.locator( 'table.wp-list-table tbody tr' ).first();
		await expect( row ).toContainText( title );
		await expect( row ).toContainText( 'Will retry at' );
		await expect( page.locator( '[data-perfheadless-notice]' ) ).toContainText( "The frontend isn't answering" );
	} );
} );
