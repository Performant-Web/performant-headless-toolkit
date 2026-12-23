import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SCREEN = 'tools.php?page=performant-headless-toolkit';
const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEF0123456789abcdefghijkl';

test.describe( 'Activity tab', () => {
	test.beforeEach( () => {
		testsCli( 'wp option delete perfheadless_settings perfheadless_secret perfheadless_state' );
		testsCli( 'wp eval "Performant\\HeadlessToolkit\\Lifecycle::ensure(); global \\$wpdb; \\$wpdb->query( \'TRUNCATE TABLE \' . \\$wpdb->prefix . \'perfheadless_changes\' );"' );
	} );

	test( 'opens by default when connected, newest first, and filters by state', async ( { admin, page, baseURL } ) => {
		await admin.visitAdminPage( SCREEN );
		await page.getByLabel( 'Frontend address' ).fill( `${ baseURL }/lab-frontend` );
		await page.getByLabel( 'Secret' ).fill( SECRET );
		await page.locator( 'input[name="refresh_on"]' ).check();
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.getByText( 'A secret is saved' ) ).toBeVisible();

		testsCli(
			'wp eval "global \\$wpdb; foreach ( array( \'sent\', \'failed\', \'sent\' ) as \\$i => \\$s ) { \\$wpdb->insert( \\$wpdb->prefix . \'perfheadless_changes\', array( \'created\' => gmdate( \'Y-m-d H:i:s\' ), \'reason\' => \'manual\', \'object_type\' => \'none\', \'object_id\' => 0, \'paths\' => wp_json_encode( array( \'/row-\' . \\$i . \'/\' ) ), \'tags\' => \'[]\', \'state\' => \\$s ) ); }"'
		);

		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( 'table.wp-list-table tbody tr' );
		await expect( rows ).toHaveCount( 3 );
		await expect( rows.first() ).toContainText( '/row-2/' );
		await expect( rows.last() ).toContainText( '/row-0/' );

		await page.getByRole( 'link', { name: /^Failed/ } ).click();
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( '/row-1/' );
	} );
} );
