import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { forgetOurOptions, outboundLogger, outboundRequests, runDueCron } from './utils/debug-log';
import { setPluginStatus } from './utils/main-flow';

// Must never 5 (§12 fresh-install.spec): on a fresh install, activation, a post published and a visit to
// every tab make no outbound request from our files. Loopbacks to the site itself are not outbound.
const OURS = 'plugins/performant-headless-toolkit/';
const TABS = [ 'connection', 'activity', 'redirects' ];

test.describe( 'Fresh install (Must never 5)', () => {
	test.afterAll( async ( { requestUtils } ) => {
		outboundLogger( 'off' );
		await setPluginStatus( requestUtils, 'active' );
	} );

	test( 'activation, a published post and every tab send nothing off the site', async ( { admin, page, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'inactive' );
		forgetOurOptions();
		outboundLogger( 'on' );

		await setPluginStatus( requestUtils, 'active' );
		const post = await requestUtils.createPost( { title: 'Fresh install post', content: 'Hello.', status: 'publish' } );
		for ( const tab of TABS ) {
			await admin.visitAdminPage( `tools.php?page=performant-headless-toolkit&tab=${ tab }` );
			await expect( page.locator( '[data-perfheadless-notice]' ) ).toBeVisible();
		}
		runDueCron();

		const requests = outboundRequests();
		const ours = requests.filter( ( r ) => ! r.loopback && r.callers.some( ( file ) => file.startsWith( OURS ) ) );
		expect( ours, 'outbound requests made from our files' ).toEqual( [] );

		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ post.id }`, params: { force: true } } );
	} );
} );
