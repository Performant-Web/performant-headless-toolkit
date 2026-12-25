import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { headlessFixture, headlessFixtureRemove } from './utils/fixture';

// SPEC F7's main flow: the Paths and tags tab is a plain form, so it runs with JavaScript off.
const TAB = 'tools.php?page=performant-headless-toolkit&tab=rules';
const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

test.use( { javaScriptEnabled: false } );

test.describe( 'Paths and tags tab (F7)', () => {
	test.beforeAll( async ( { requestUtils, baseURL } ) => {
		testsCli( 'wp option delete perfheadless_settings perfheadless_secret perfheadless_state perfheadless_path_rules || true' );
		testsCli( "wp rewrite structure '/%postname%/' --hard && wp rewrite flush --hard || true" );
		headlessFixture();
		await requestUtils.setupRest();
		await requestUtils.rest( {
			method: 'POST',
			path: '/performant-headless/v1/connection',
			data: { frontend_url: `${ baseURL }/lab-frontend`, secret: SECRET, refresh_on: true, preview_on: false, redirects_on: false, public_redirect_on: false },
		} );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: '/performant-headless/v1/connection' } );
		testsCli( 'wp option delete perfheadless_path_rules || true' );
		headlessFixtureRemove();
	} );

	test( 'saves a rule with its preview, and refuses a bad path keeping what was typed', async ( { admin, page } ) => {
		await admin.visitAdminPage( TAB );
		const paths = page.getByRole( 'textbox', { name: /^Paths\s+Posts$/ } );

		await paths.fill( '/blog/{slug}/' );
		await page.locator( '#submit' ).click();
		await expect( page.getByText( 'Saved.' ) ).toBeVisible();
		await expect( page.locator( '.perfheadless-rules-preview' ).first() ).toContainText( '/blog/' );

		await paths.fill( 'x/{id}/' );
		await page.locator( '#submit' ).click();
		await expect( page.getByText( 'Posts, Paths line 1: A path starts with /' ) ).toBeVisible();
		await expect( paths ).toHaveValue( 'x/{id}/' );
	} );
} );
