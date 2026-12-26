import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli, testsCli } from './utils/debug-log';
import { headlessFixture } from './utils/fixture';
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
			// The subscriber's own REST nonce, so the 403 is the capability check and not a missing nonce.
			const nonceResponse = await context.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' );
			const nonce = ( await nonceResponse.text() ).trim();
			expect( nonce, "the subscriber's REST nonce was obtained" ).not.toBe( '' );
			expect( nonce ).not.toBe( '0' );
			for ( const [ method, path ] of ADMIN_ROUTES ) {
				const response = await context.request.fetch( rest( path ), { method, headers: { 'X-WP-Nonce': nonce }, data: { keep_data: true } } );
				expect( response.status(), `${ method } ${ path } with the subscriber's own nonce` ).toBe( 403 );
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

	test( 'F10: _embed on the preview route embeds three links for a good token and nothing for a bad one', async ( { browser, baseURL, requestUtils } ) => {
		const { draft } = headlessFixture();
		await requestUtils.setupRest();
		await requestUtils.rest( {
			method: 'POST',
			path: '/performant-headless/v1/connection',
			data: { frontend_url: `${ baseURL }/lab-frontend`, secret: 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl', preview_on: true },
		} );
		const token = testsCli(
			`wp eval 'echo ( new Performant\\HeadlessToolkit\\Preview\\Token() )->make( ${ draft }, 1 );'`
		).trim();
		expect( token, 'a token was made' ).not.toBe( '' );
		const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const route = '/performant-headless/v1/preview';

		const good = await context.request.get( rest( route ), { params: { token, _embed: '1' } } );
		expect( good.status() ).toBe( 200 );
		const text = await good.text();
		const body = JSON.parse( text );
		expect( Object.keys( body.post._embedded ).sort() ).toEqual( [ 'author', 'wp:featuredmedia', 'wp:term' ] );
		expect( text ).not.toMatch( /"email"/ );
		expect( text ).not.toContain( 'lab-author@example.test' );

		const bad = await context.request.get( rest( route ), { params: { token: token + 'x', _embed: '1' } } );
		expect( bad.status() ).toBe( 401 );
		expect( await bad.text() ).not.toContain( '_embedded' );
		await context.close();
		testsCli( 'wp option delete perfheadless_settings perfheadless_secret perfheadless_state' );
	} );
} );
