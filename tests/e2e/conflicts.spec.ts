import { existsSync, readFileSync } from 'node:fs';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';
import { labAnswers, labInstall, labRemove, labRequests } from './utils/lab';

// SPEC §11 conflict set: WPGraphQL, Yoast SEO and LiteSpeed Cache. None ships with the dev site: bin/dev installs
// them only with CONFLICT_PLUGINS=on (.dev.env, off by default). With the key on, a block whose plugin isn't active
// fails naming it; without it, the block skips and says so (QUALITY §8.1). Classic Editor's preview is in preview.spec.ts.
const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

const active = ( slug: string ) => wpCli( `plugin is-active ${ slug } && echo yes` ).trim() === 'yes';

/** CONFLICT_PLUGINS of the running stack: the environment, else what bin/dev up saved, else .dev.env. */
function conflictPluginsOn(): boolean {
	if ( process.env.CONFLICT_PLUGINS ) {
		return process.env.CONFLICT_PLUGINS === 'on';
	}
	const file = [ '.dev.state', '.dev.env' ].find( ( f ) => existsSync( f ) );
	return !! file && /^CONFLICT_PLUGINS=on\s*$/m.test( readFileSync( file, 'utf8' ) );
}

/** Run the block only with its plugin active; with CONFLICT_PLUGINS=on, a missing plugin is a failure, not a skip. */
function needs( slug: string, name: string ): void {
	if ( conflictPluginsOn() ) {
		expect( active( slug ), `${ name } (${ slug }) is not active, but CONFLICT_PLUGINS=on` ).toBe( true );
		return;
	}
	test.skip( ! active( slug ), `${ name } is not active on this site (CONFLICT_PLUGINS=on in .dev.env runs it)` );
}

test.describe( '§11 conflicts', () => {
	test.beforeAll( async ( { requestUtils, baseURL } ) => {
		testsCli( 'wp option delete perfheadless_settings perfheadless_secret perfheadless_state || true' );
		labInstall();
		labAnswers( { '/api/revalidate': [ '200' ] } );
		testsCli( "wp rewrite structure '/%postname%/' --hard && wp rewrite flush --hard || true" );
		await requestUtils.setupRest();
		await requestUtils.rest( {
			method: 'POST',
			path: '/performant-headless/v1/connection',
			data: { frontend_url: `${ baseURL }/lab-frontend`, secret: SECRET, preview_on: true, refresh_on: true, public_redirect_on: true },
		} );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: '/performant-headless/v1/connection' } );
		labRemove();
	} );

	test( 'WPGraphQL: its endpoint is not redirected', async ( { browser, baseURL } ) => {
		needs( 'wp-graphql', 'WPGraphQL' );
		const visitor = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const response = await visitor.request.post( '/graphql', { data: { query: '{ __typename }' }, maxRedirects: 0 } );
		expect( response.status() ).toBe( 200 );
		expect( await response.text() ).not.toContain( 'perfheadless' );
		await visitor.close();
	} );

	test( 'Yoast SEO: a slug change sends the same paths', async ( { requestUtils } ) => {
		needs( 'wordpress-seo', 'Yoast SEO' );
		const post = await requestUtils.createPost( { title: 'Yoast path post', slug: 'yoast-path-post', status: 'publish' } );
		testsCli( 'wp eval \'Performant\\HeadlessToolkit\\Core\\Jobs::cancel( "send" );\'' );
		await requestUtils.rest( { method: 'POST', path: `/wp/v2/posts/${ post.id }`, data: { title: 'Yoast path post 2' } } );
		testsCli( 'wp eval \'Performant\\HeadlessToolkit\\Core\\Jobs::run( "send" );\'' );
		const calls = labRequests().filter( ( r ) => r.lab_route === '/api/revalidate' );
		expect( calls.length ).toBeGreaterThan( 0 );
		expect( JSON.parse( calls[ calls.length - 1 ].body ).paths ).toContain( '/yoast-path-post/' );
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ post.id }`, params: { force: true } } );
	} );

	test( 'LiteSpeed Cache with page caching on: the preview hand-over and the visitor redirect are still made', async ( {
		browser,
		baseURL,
		page,
		requestUtils,
	} ) => {
		needs( 'litespeed-cache', 'LiteSpeed Cache' );
		// Page caching is off on a fresh install; SPEC §11 tests with it on.
		testsCli( 'wp litespeed-option set cache true || wp option update litespeed.conf.cache 1' );

		const draft = await requestUtils.createPost( { title: 'LiteSpeed preview', status: 'draft' } );
		const preview = await page.request.get( `/?p=${ draft.id }&preview=true`, { maxRedirects: 0 } );
		expect( preview.status() ).toBe( 302 );
		expect( preview.headers().location ).toMatch( new RegExp( `^${ baseURL }/lab-frontend/api/draft\\?token=` ) );
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ draft.id }`, params: { force: true } } );

		const visitor = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const response = await visitor.request.get( '/hello-world/', { maxRedirects: 0 } );
		expect( response.status() ).toBe( 302 );
		expect( response.headers().location ).toBe( `${ baseURL }/lab-frontend/hello-world/` );
		await visitor.close();
		testsCli( 'wp litespeed-option set cache false || wp option update litespeed.conf.cache 0' );
	} );
} );
