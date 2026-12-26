import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe, wpCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';
import { submitLoginForm } from '../utils/login';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
const REST: string[] = [
	'/performant-headless/v1',
	'/performant-headless/v1/connection',
	'/performant-headless/v1/connection/test',
	'/performant-headless/v1/status',
	'/performant-headless/v1/settings',
	'/performant-headless/v1/preview',
	'/performant-headless/v1/redirects',
	'/performant-headless/v1/redirects/(?P<id>\\d+)',
	'/performant-headless/v1/rules',
	'/performant-headless/v1/changes',
	'/performant-headless/v1/changes/retry',
];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [];

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	// The routes with a method each. Bodies are empty: a refused request must not get as far as reading one.
	// Two are public on purpose and not here: GET /preview (the preview token is the permission, Must never 1)
	// and GET /redirects (the list the frontend reads with no credentials, SPEC §9). preview.spec.ts and
	// redirects.spec.ts check what they answer.
	const CALLS: [ string, string ][] = [
		[ 'POST', '/wp-json/performant-headless/v1/connection' ],
		[ 'DELETE', '/wp-json/performant-headless/v1/connection' ],
		[ 'POST', '/wp-json/performant-headless/v1/connection/test' ],
		[ 'GET', '/wp-json/performant-headless/v1/status' ],
		// Settings needs keep_data; WordPress checks a required argument before the permission, so a bodyless call answers 400. The query string makes the request valid and leaves the refusal to be tested.
		[ 'POST', '/wp-json/performant-headless/v1/settings?keep_data=true' ],
		[ 'POST', '/wp-json/performant-headless/v1/redirects' ],
		[ 'DELETE', '/wp-json/performant-headless/v1/redirects/1' ],
		[ 'GET', '/wp-json/performant-headless/v1/rules' ],
		[ 'PUT', '/wp-json/performant-headless/v1/rules' ],
		[ 'POST', '/wp-json/performant-headless/v1/changes' ],
		[ 'POST', '/wp-json/performant-headless/v1/changes/retry' ],
	];

	test( 'refuse anonymous users', async ( { browser, baseURL } ) => {
		const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		for ( const [ method, path ] of CALLS ) {
			const response = await context.request.fetch( path, { method } );
			expect( [ 401, 403 ], `${ method } ${ path }` ).toContain( response.status() );
		}
		await context.close();
	} );

	test( 'refuse an administrator with a missing or wrong nonce', async ( { page } ) => {
		for ( const [ method, path ] of CALLS ) {
			const missing = await page.request.fetch( path, { method } );
			expect( missing.status(), `${ method } ${ path } without a nonce` ).toBe( 401 );
			const wrong = await page.request.fetch( path, { method, headers: { 'X-WP-Nonce': 'abcdef1234' } } );
			expect( wrong.status(), `${ method } ${ path } with a wrong nonce` ).toBe( 403 );
		}
	} );

	test( 'refuse a subscriber who has a valid nonce', async ( { browser, baseURL } ) => {
		wpCli( 'user create e2e_sub e2e_sub@example.test --role=subscriber --user_pass=e2e-sub-pass-123' );
		try {
			const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
			const page = await context.newPage();
			await submitLoginForm( page, 'e2e_sub', 'e2e-sub-pass-123' );
			const probe = await context.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=wp_rest' );
			const nonce = ( ( await probe.json() ) as Probe ).nonce;
			expect( nonce, 'the subscriber has a REST nonce' ).not.toBe( '' );
			for ( const [ method, path ] of CALLS ) {
				const response = await context.request.fetch( path, { method, headers: { 'X-WP-Nonce': nonce } } );
				expect( response.status(), `${ method } ${ path }` ).toBe( 403 );
			}
			await context.close();
		} finally {
			wpCli( 'user delete e2e_sub --yes' );
		}
	} );
} );
