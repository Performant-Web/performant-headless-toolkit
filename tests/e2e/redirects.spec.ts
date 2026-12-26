import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';
import { headlessFixture } from './utils/fixture';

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

	test( 'term case (F8): renaming a category slug lists the old address as an automatic redirect', async ( { admin, page } ) => {
		const { renamed_term: term } = headlessFixture();
		try {
			await admin.visitAdminPage( 'term.php', `taxonomy=category&tag_ID=${ term }&post_type=post` );
			await page.locator( '#slug' ).fill( 'fresh' );
			await page.getByRole( 'button', { name: 'Update' } ).click();
			await expect( page.locator( '#message' ) ).toBeVisible();

			await admin.visitAdminPage( 'tools.php', 'page=performant-headless-toolkit&tab=redirects' );
			const row = page.locator( 'table.wp-list-table tbody tr' ).filter( { has: page.locator( 'td.column-source', { hasText: /^\/category\/latest/ } ) } );
			await expect( row ).toHaveCount( 1 );
			await expect( row.locator( 'td.column-destination' ) ).toHaveText( '/category/fresh/' );
			await expect( row.locator( 'td.column-origin' ) ).toHaveText( 'Automatic' );
		} finally {
			wpCli( `term update category ${ term } --slug=latest` );
		}
	} );

	test( 'page tree case (F12): renaming About lists its page, child and grandchild', async ( { admin, page } ) => {
		testsCli( "wp rewrite structure '/%postname%/' --hard || true" );
		const { about } = headlessFixture();
		try {
			wpCli( `post update ${ about } --post_name=company` );

			await admin.visitAdminPage( 'tools.php', 'page=performant-headless-toolkit&tab=redirects' );
			const rows = page.locator( 'table.wp-list-table tbody tr' );
			await expect( rows ).toHaveCount( 3 );
			const expected: [ string, string ][] = [
				[ '/about', '/company/' ],
				[ '/about/team', '/company/team/' ],
				[ '/about/team/jo', '/company/team/jo/' ],
			];
			for ( const [ from, to ] of expected ) {
				const row = rows.filter( { has: page.locator( 'td.column-destination', { hasText: new RegExp( `^${ to.replace( /\//g, '\\/' ) }$` ) } ) } );
				await expect( row ).toHaveCount( 1 );
				await expect( row.locator( 'td.column-source' ) ).toContainText( from );
				await expect( row.locator( 'td.column-destination' ) ).toHaveText( to );
				await expect( row.locator( 'td.column-origin' ) ).toHaveText( 'Automatic' );
			}
		} finally {
			wpCli( `post update ${ about } --post_name=about` );
		}
	} );
} );
