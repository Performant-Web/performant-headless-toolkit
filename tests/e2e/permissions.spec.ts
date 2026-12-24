import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

// SPEC F6 (§12 permissions.spec): every admin route of ours (the screen's tabs and the REST routes the
// screen's actions share code with) refuses a subscriber with 403 and a logged-out request with 401.
// The nonce-level refusals are in org/security.spec.ts.
const TABS = [ 'connection', 'activity', 'redirects' ];
const ADMIN_ROUTES: [ string, string ][] = [
	[ 'POST', '/performant-headless/v1/connection' ],
	[ 'DELETE', '/performant-headless/v1/connection' ],
	[ 'POST', '/performant-headless/v1/connection/test' ],
	[ 'GET', '/performant-headless/v1/status' ],
	[ 'POST', '/performant-headless/v1/settings' ],
	[ 'POST', '/performant-headless/v1/redirects' ],
	[ 'DELETE', '/performant-headless/v1/redirects/1' ],
	[ 'POST', '/performant-headless/v1/changes' ],
	[ 'POST', '/performant-headless/v1/changes/retry' ],
];
const rest = ( path: string ) => `/?rest_route=${ path }`;

test.describe( 'Permissions (F6)', () => {
	test( 'a logged-out request gets 401 from every admin route, and the screen sends it to the login', async ( { browser, baseURL } ) => {
		const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		for ( const [ method, path ] of ADMIN_ROUTES ) {
			const response = await context.request.fetch( rest( path ), { method, data: { keep_data: true } } );
			expect( response.status(), `${ method } ${ path }` ).toBe( 401 );
		}
		for ( const tab of TABS ) {
			const response = await context.request.get( `/wp-admin/tools.php?page=performant-headless-toolkit&tab=${ tab }`, { maxRedirects: 0 } );
			expect( response.status(), `tab ${ tab }` ).toBe( 302 );
			expect( response.headers().location ).toContain( 'wp-login.php' );
		}
		await context.close();
	} );

	test( 'a subscriber gets 403 from every admin route and cannot open the screen', async ( { browser, baseURL } ) => {
		wpCli( 'user create e2e_perm_sub e2e_perm_sub@example.test --role=subscriber --user_pass=e2e-sub-pass-123' );
		try {
			const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
			const page = await context.newPage();
			await submitLoginForm( page, 'e2e_perm_sub', 'e2e-sub-pass-123' );
			await page.goto( '/wp-admin/profile.php' );
			const nonce = await page.evaluate( async () => {
				const w = window as unknown as { wpApiSettings?: { nonce: string } };
				return w.wpApiSettings?.nonce ?? '';
			} );
			const headers = nonce ? { 'X-WP-Nonce': nonce } : undefined;
			for ( const [ method, path ] of ADMIN_ROUTES ) {
				const response = await context.request.fetch( rest( path ), { method, headers, data: { keep_data: true } } );
				expect( [ 401, 403 ], `${ method } ${ path }` ).toContain( response.status() );
				if ( nonce ) {
					expect( response.status(), `${ method } ${ path } with the subscriber's own nonce` ).toBe( 403 );
				}
			}
			for ( const tab of TABS ) {
				const response = await context.request.get( `/wp-admin/tools.php?page=performant-headless-toolkit&tab=${ tab }` );
				expect( response.status(), `tab ${ tab }` ).toBe( 403 );
			}
			await context.close();
		} finally {
			wpCli( 'user delete e2e_perm_sub --yes' );
		}
	} );
} );
