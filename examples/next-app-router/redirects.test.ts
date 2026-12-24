import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	findRedirect,
	parseRedirects,
	redirectsUrl,
} from './lib/performant-headless.ts';

const list = {
	'/hello': { destination: '/hello-world/', permanent: true },
	'/old-page': { destination: 'https://other.example/new', permanent: false },
};

test( 'findRedirect answers 308 for permanent and 307 for temporary, with or without one trailing slash', () => {
	assert.deepEqual( findRedirect( list, '/hello' ), { destination: '/hello-world/', status: 308 } );
	assert.deepEqual( findRedirect( list, '/hello/' ), { destination: '/hello-world/', status: 308 } );
	assert.deepEqual( findRedirect( list, '/old-page/' ), { destination: 'https://other.example/new', status: 307 } );
} );

test( 'findRedirect is exact and case-sensitive, and never matches inherited keys', () => {
	for ( const path of [ '/Hello', '/hello//', '/', '/missing', '/__proto__', '/constructor' ] ) {
		assert.equal( findRedirect( list, path ), null, path );
	}
} );

test( 'parseRedirects returns the map for a WordPress answer and null for anything else', () => {
	assert.deepEqual( parseRedirects( { version: 'x', count: 0, redirects: {} } ), {} );
	assert.deepEqual( parseRedirects( { version: 'x', count: 2, redirects: list } ), list );
	const bad: unknown[] = [
		null,
		[],
		{ redirects: [] },
		{ redirects: { '/a': { destination: '/b', permanent: '1' } } },
		{ redirects: { '/a': { permanent: true } } },
	];
	for ( const body of bad ) {
		assert.equal( parseRedirects( body ), null, JSON.stringify( body ) );
	}
} );

test( 'redirectsUrl builds the route from the saved address and refuses an empty one', () => {
	assert.equal(
		redirectsUrl( 'https://wp.example/cms/' ),
		'https://wp.example/cms/wp-json/performant-headless/v1/redirects'
	);
	assert.throws( () => redirectsUrl( '' ), /WORDPRESS_URL is not set/ );
	assert.throws( () => redirectsUrl( undefined as unknown as string ), /WORDPRESS_URL is not set/ );
} );
