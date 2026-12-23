import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SCREEN = 'tools.php?page=performant-headless-toolkit&tab=redirects';

test.describe( 'Redirects tab', () => {
	test.beforeEach( () => {
		testsCli( 'wp eval "Performant\\HeadlessToolkit\\Lifecycle::ensure(); global \\$wpdb; \\$wpdb->query( \'TRUNCATE TABLE \' . \\$wpdb->prefix . \'perfheadless_redirects\' );"' );
	} );

	test( 'adds a redirect, shows it, deletes it and shows the empty state', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByText( 'No redirects yet.' ) ).toBeVisible();

		await page.getByRole( 'textbox', { name: 'From' } ).fill( '/old-page' );
		await page.getByRole( 'textbox', { name: 'To', exact: true } ).fill( '/new-page/' );
		await page.getByRole( 'button', { name: 'Add redirect' } ).click();
		await expect( page.getByText( 'Redirect added.' ) ).toBeVisible();

		const rows = page.locator( 'table.wp-list-table tbody tr' );
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( '/old-page' );
		await expect( rows.first() ).toContainText( '/new-page/' );

		await rows.first().getByRole( 'button', { name: 'Delete' } ).click();
		await expect( page.getByText( 'Redirect deleted.' ) ).toBeVisible();
		await expect( page.getByText( 'No redirects yet.' ) ).toBeVisible();
	} );
} );
