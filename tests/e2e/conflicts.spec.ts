import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';
import { labAnswers, labInstall, labRemove, labRequests } from './utils/lab';

// SPEC §11 conflict set: WPGraphQL, Yoast SEO and LiteSpeed Cache. None ships with the dev site (bin/dev installs
// them only behind .dev.env keys, off by default), so each block runs only when its plugin is active and says
// so when it doesn't. Classic Editor's preview is in preview.spec.ts.
const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

const active = ( slug: string ) => wpCli( `plugin is-active ${ slug } && echo yes` ).trim() === 'yes';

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
			data: { frontend_url: `${ baseURL }/lab-frontend`, secret: SECRET, refresh_on: true, public_redirect_on: true },
		} );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: '/performant-headless/v1/connection' } );
		labRemove();
	} );

	test( 'WPGraphQL: its endpoint is not redirected', async ( { browser, baseURL } ) => {
		test.skip( ! active( 'wp-graphql' ), 'WPGraphQL is not active on this site' );
		const visitor = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const response = await visitor.request.post( '/graphql', { data: { query: '{ __typename }' }, maxRedirects: 0 } );
		expect( response.status() ).toBe( 200 );
		expect( await response.text() ).not.toContain( 'perfheadless' );
		await visitor.close();
	} );

	test( 'Yoast SEO: a slug change sends the same paths', async ( { requestUtils } ) => {
		test.skip( ! active( 'wordpress-seo' ), 'Yoast SEO is not active on this site' );
		const post = await requestUtils.createPost( { title: 'Yoast path post', slug: 'yoast-path-post', status: 'publish' } );
		testsCli( 'wp eval \'Performant\\HeadlessToolkit\\Core\\Jobs::cancel( "send" );\'' );
		await requestUtils.rest( { method: 'POST', path: `/wp/v2/posts/${ post.id }`, data: { title: 'Yoast path post 2' } } );
		testsCli( 'wp eval \'Performant\\HeadlessToolkit\\Core\\Jobs::run( "send" );\'' );
		const calls = labRequests().filter( ( r ) => r.lab_route === '/api/revalidate' );
		expect( calls.length ).toBeGreaterThan( 0 );
		expect( JSON.parse( calls[ calls.length - 1 ].body ).paths ).toContain( '/yoast-path-post/' );
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ post.id }`, params: { force: true } } );
	} );

	test( 'LiteSpeed Cache: the visitor redirect is still made', async ( { browser, baseURL } ) => {
		test.skip( ! active( 'litespeed-cache' ), 'LiteSpeed Cache is not active on this site' );
		const visitor = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const response = await visitor.request.get( '/hello-world/', { maxRedirects: 0 } );
		expect( response.status() ).toBe( 302 );
		expect( response.headers().location ).toBe( `${ baseURL }/lab-frontend/hello-world/` );
		await visitor.close();
	} );
} );
