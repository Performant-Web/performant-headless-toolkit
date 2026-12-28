import { request, type FullConfig } from '@playwright/test';
import { RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// Log in once as the administrator (wp-stack's account in CI, see playwright.config.ts;
// admin / password in plain wp-env) and save the session for every test.
export default async function globalSetup( config: FullConfig ) {
	// The specs' `wp eval` calls need our classes: in wp-stack's WP-CLI the plugin may not be active yet.
	testsCli( 'wp plugin is-active performant-headless-toolkit || wp plugin activate performant-headless-toolkit' );
	const { storageState, baseURL } = config.projects[ 0 ].use;
	const requestContext = await request.newContext( { baseURL } );
	const requestUtils = new RequestUtils( requestContext, {
		storageStatePath: typeof storageState === 'string' ? storageState : undefined,
	} );
	await requestUtils.setupRest();
	await requestContext.dispose();
}
