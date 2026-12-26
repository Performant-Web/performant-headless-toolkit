import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { testsCli } from './utils/debug-log';
import { labInstall, labRemove } from './utils/lab';

const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';
const CLASSIC = 'wp-content/mu-plugins/perfheadless-classic-editor.php';
const CLASSIC_SRC = 'wp-content/plugins/performant-headless-toolkit/tests/e2e/fixtures/classic-editor.php';

/** What the lab's draft page printed: the status line, then the JSON. */
async function answer( page: Page ) {
	await expect( page.locator( '#lab-preview' ) ).toBeVisible();
	const [ status, json ] = ( await page.locator( '#lab-preview' ).innerText() ).split( '\n' );
	return { status: Number( status ), body: JSON.parse( json ) };
}

test.describe( 'Preview', () => {
	test.beforeEach( async ( { requestUtils, baseURL } ) => {
		testsCli( 'wp option delete perfheadless_settings perfheadless_secret perfheadless_state' );
		labInstall();
		await requestUtils.setupRest();
		testsCli( "wp rewrite structure '/%postname%/' --hard && wp rewrite flush --hard || true" );
		await requestUtils.rest( {
			method: 'POST',
			path: '/performant-headless/v1/connection',
			data: { frontend_url: `${ baseURL }/lab-frontend`, secret: SECRET, preview_on: true },
		} );
		await requestUtils.deleteAllPosts();
	} );
	test.afterEach( () => {
		testsCli( `rm -f ${ CLASSIC }` );
		labRemove();
	} );

	async function previewInNewTab( page: Page ) {
		const popup = page.context().waitForEvent( 'page' );
		await page.getByRole( 'button', { name: 'View', exact: true } ).click();
		await page.getByRole( 'menuitem', { name: /^Preview/ } ).click();
		const tab = await popup;
		await tab.waitForLoadState();
		return tab;
	}

	test( 'block editor: a never-saved draft', async ( { admin, editor, page } ) => {
		await admin.createNewPost( { title: 'Hello' } );
		await editor.setContent( '<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->' );
		const tab = await previewInNewTab( page );
		await tab.waitForURL( /\/lab-frontend\/api\/draft\?token=/ );
		const { status, body } = await answer( tab );
		expect( status ).toBe( 200 );
		expect( body.post.status ).toBe( 'draft' );
		expect( body.post.title.rendered ).toBe( 'Hello' );
		expect( body.path ).toBe( '/hello/' );
	} );

	test( 'block editor: a published post with unsaved changes', async ( { admin, editor, page } ) => {
		await admin.createNewPost( { title: 'Old' } );
		await editor.publishPost();
		// The preview lays the editor's autosave over the post only when it is newer, in whole seconds (WordPress's own rule).
		// Without this, an autosave made in the second of the publish looks the same age and the preview shows 'Old'.
		await page.waitForTimeout( 1100 );
		await editor.canvas.getByRole( 'textbox', { name: 'Add title' } ).fill( 'New' );
		const tab = await previewInNewTab( page );
		const { status, body } = await answer( tab );
		expect( status ).toBe( 200 );
		expect( body.post.title.rendered ).toBe( 'New' );
	} );

	test( 'classic editor: a draft', async ( { admin, page } ) => {
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ CLASSIC_SRC } ${ CLASSIC }` );
		await admin.visitAdminPage( 'post-new.php' );
		await page.locator( '#title' ).fill( 'Hello' );
		const popup = page.context().waitForEvent( 'page' );
		await page.locator( '#post-preview' ).click();
		const tab = await popup;
		await tab.waitForURL( /\/lab-frontend\/api\/draft\?token=/ );
		const { status, body } = await answer( tab );
		expect( status ).toBe( 200 );
		expect( body.post.title.rendered ).toBe( 'Hello' );
		expect( body.path ).toBe( '/hello/' );
	} );
} );
