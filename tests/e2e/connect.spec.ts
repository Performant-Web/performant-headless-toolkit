import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { labAnswers, labInstall, labRemove, labRequests } from './utils/lab';

const SCREEN = 'tools.php?page=performant-headless-toolkit';
const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

test.describe( 'Connection tab', () => {
	test.beforeEach( () => {
		testsCli( 'wp option delete perfheadless_settings perfheadless_secret perfheadless_state' );
		labInstall();
	} );
	test.afterEach( () => labRemove() );

	test( 'save, test and disconnect', async ( { admin, page, baseURL } ) => {
		const restBodies: string[] = [];
		page.on( 'response', async ( response ) => {
			if ( /wp-json\/|rest_route=/.test( response.url() ) ) {
				restBodies.push( await response.text().catch( () => '' ) );
			}
		} );

		await admin.visitAdminPage( SCREEN );
		await expect( page.locator( '[data-perfheadless-notice]' ) ).toContainText( 'Not connected yet' );

		await page.getByLabel( 'Frontend address' ).fill( `${ baseURL }/lab-frontend` );
		await page.getByLabel( 'Secret' ).fill( SECRET );
		await page.locator( '#submit.button-primary' ).click();

		await expect( page.getByText( 'A secret is saved' ) ).toBeVisible();
		await expect( page.locator( '[data-perfheadless-notice]' ) ).toContainText( 'Nothing is switched on yet' );
		for ( const name of [ 'preview_on', 'refresh_on', 'redirects_on', 'public_redirect_on' ] ) {
			await expect( page.locator( `input[name="${ name }"]` ) ).not.toBeChecked();
		}
		// Reload with a GET: a debug plugin such as Query Monitor lists the save's own SQL on the page that answers the post.
		await admin.visitAdminPage( `${ SCREEN }&tab=connection` );
		await expect( page.getByText( 'A secret is saved' ) ).toBeVisible();
		expect( await page.content() ).not.toContain( SECRET );
		expect( restBodies.join( '' ) ).not.toContain( SECRET );

		labAnswers( { '/api/revalidate': [ '200' ], '/api/draft': [ '401' ] } );
		await page.getByRole( 'button', { name: 'Test connection' } ).click();
		await expect( page.getByText( 'The frontend accepted a signed test call.' ) ).toBeVisible();
		await expect( page.getByText( 'The preview route is there and asks for a token.' ) ).toBeVisible();
		const calls = labRequests().filter( ( r ) => r.lab_route );
		expect( calls.map( ( r ) => r.method ) ).toEqual( [ 'POST', 'GET' ] );

		await page.getByRole( 'button', { name: 'Disconnect' } ).click();
		await expect( page.getByText( 'Disconnected. The secret and the address were deleted.' ) ).toBeVisible();
		await expect( page.locator( '[data-perfheadless-notice]' ) ).toContainText( 'Not connected yet' );
	} );

	test( 'a constant owns a switch: shown on, disabled, and a save keeps it', async ( { admin, page, baseURL } ) => {
		const mu = 'wp-content/mu-plugins/perfheadless-switch-constant.php';
		const src = 'wp-content/plugins/performant-headless-toolkit/tests/e2e/fixtures/switch-constant.php';
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ src } ${ mu }` );
		try {
			await admin.visitAdminPage( SCREEN );
			await page.getByLabel( 'Frontend address' ).fill( `${ baseURL }/lab-frontend` );
			await page.getByLabel( 'Secret' ).fill( SECRET );
			await page.locator( '#submit.button-primary' ).click();
			await expect( page.getByText( 'A secret is saved' ) ).toBeVisible();

			const box = page.locator( 'input[name="public_redirect_on"]' );
			await expect( box ).toBeChecked();
			await expect( box ).toBeDisabled();
			await expect( page.getByText( 'Set in wp-config.php' ) ).toBeVisible();
			await page.locator( '#submit.button-primary' ).click();
			await expect( box ).toBeChecked();
		} finally {
			testsCli( `rm -f ${ mu }` );
		}
	} );
} );
