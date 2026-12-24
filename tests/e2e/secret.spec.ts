import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { labAnswers, labInstall, labRemove, labRequests } from './utils/lab';

// P8 / Must never 3 (§12 secret.spec): the secret is in no page, REST response, diagnostics block, CLI output,
// or request the site makes (header or body); calls carry a signature made with it.
const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';
const TABS = [ 'connection', 'activity', 'redirects' ];

test.describe( 'The secret is never output or sent (Must never 3)', () => {
	test.beforeAll( async ( { requestUtils, baseURL } ) => {
		testsCli( 'wp option delete perfheadless_settings perfheadless_secret perfheadless_state || true' );
		labInstall();
		labAnswers( { '/api/revalidate': [ '200' ], '/api/draft': [ '401' ] } );
		testsCli( "wp rewrite structure '/%postname%/' --hard && wp rewrite flush --hard || true" );
		await requestUtils.setupRest();
		await requestUtils.rest( {
			method: 'POST',
			path: '/performant-headless/v1/connection',
			data: { frontend_url: `${ baseURL }/lab-frontend`, secret: SECRET, refresh_on: true, preview_on: true },
		} );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: '/performant-headless/v1/connection' } );
		labRemove();
	} );

	test( 'appears in no page, REST response, diagnostics block, CLI output or request', async ( { admin, page, requestUtils } ) => {
		const seen: string[] = [];
		page.on( 'response', async ( response ) => {
			if ( /wp-json\/|rest_route=/.test( response.url() ) ) {
				seen.push( await response.text().catch( () => '' ) );
			}
		} );

		for ( const tab of TABS ) {
			await admin.visitAdminPage( `tools.php?page=performant-headless-toolkit&tab=${ tab }` );
			expect( await page.content(), `the ${ tab } tab` ).not.toContain( SECRET );
			expect( await page.locator( '#perfheadless-diagnostics' ).inputValue(), `diagnostics on ${ tab }` ).not.toContain( SECRET );
		}
		await page.getByRole( 'button', { name: 'Test connection' } ).click().catch( () => undefined );

		const status = await requestUtils.rest( { path: '/performant-headless/v1/status' } );
		seen.push( JSON.stringify( status ) );
		seen.push( JSON.stringify( await requestUtils.rest( { path: '/performant-headless/v1/changes' } ).catch( () => '' ) ) );
		seen.push( JSON.stringify( await requestUtils.rest( { path: '/performant-headless/v1/redirects' } ).catch( () => '' ) ) );
		expect( seen.join( '\n' ), 'REST responses' ).not.toContain( SECRET );

		const cli = [ 'status', 'test', 'list', 'redirects list' ].map( ( c ) => testsCli( `wp performant-headless ${ c } 2>&1 || true` ) ).join( '\n' );
		expect( cli, 'CLI output' ).not.toContain( SECRET );
		const diagnostics = testsCli(
			`wp eval 'echo ( new Performant\\HeadlessToolkit\\Status( new Performant\\HeadlessToolkit\\Connection( new Performant\\HeadlessToolkit\\Secret() ) ) )->diagnostics();'`
		);
		expect( diagnostics.length, 'the diagnostics block was built' ).toBeGreaterThan(0);
		expect( diagnostics ).not.toContain( SECRET );

		const requests = labRequests().filter( ( r ) => r.lab_route );
		expect( requests.length, 'the lab saw our calls' ).toBeGreaterThan( 0 );
		for ( const request of requests ) {
			expect( JSON.stringify( request.headers ) + request.body + request.url, `${ request.method } ${ request.url }` ).not.toContain( SECRET );
		}
	} );
} );
