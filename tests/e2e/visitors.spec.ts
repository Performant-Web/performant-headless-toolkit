import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { labInstall, labRemove } from './utils/lab';

// SPEC F5 / P6 / Must never 10 (§12 visitors.spec): with "send visitors to the frontend" on, a logged-out visitor's
// page request gets a 302 to the frontend with the same path and query; files, feeds, robots.txt, sitemaps, the
// REST API, the login screen and the admin are never redirected; a signed-in editor is not redirected.
const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

test.describe( 'Send visitors to the frontend (F5)', () => {
	test.beforeAll( async ( { requestUtils, baseURL } ) => {
		testsCli( 'wp option delete perfheadless_settings perfheadless_secret perfheadless_state || true' );
		labInstall();
		await requestUtils.setupRest();
		testsCli( "wp rewrite structure '/%postname%/' --hard && wp rewrite flush --hard || true" );
		await requestUtils.rest( {
			method: 'POST',
			path: '/performant-headless/v1/connection',
			data: { frontend_url: `${ baseURL }/lab-frontend`, secret: SECRET, public_redirect_on: true },
		} );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: '/performant-headless/v1/connection' } );
		labRemove();
	} );

	test( 'pages go to the frontend with their path and query; nothing else does', async ( { browser, baseURL } ) => {
		const visitor = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const get = ( path: string ) => visitor.request.get( path, { maxRedirects: 0 } );

		const page = await get( '/hello-world/?utm=1' );
		expect( page.status() ).toBe( 302 );
		expect( page.headers().location ).toBe( `${ baseURL }/lab-frontend/hello-world/?utm=1` );

		for ( const path of [ '/feed/', '/robots.txt', '/wp-sitemap.xml', '/wp-json/wp/v2/posts', '/wp-login.php', '/wp-content/uploads/missing.pdf' ] ) {
			const response = await get( path );
			expect( response.headers().location ?? '', `${ path } is not redirected to the frontend` ).not.toContain( '/lab-frontend' );
		}
		const post = await visitor.request.post( '/', { maxRedirects: 0 } );
		expect( post.headers().location ?? '', 'a POST is not redirected' ).not.toContain( '/lab-frontend' );
		const admin = await get( '/wp-admin/' );
		expect( admin.headers().location ?? '' ).toContain( 'wp-login.php' );
		await visitor.close();
	} );

	test( 'a signed-in editor is not redirected', async ( { page } ) => {
		const response = await page.request.get( '/hello-world/', { maxRedirects: 0 } );
		expect( response.headers().location ?? '' ).not.toContain( '/lab-frontend' );
	} );
} );
