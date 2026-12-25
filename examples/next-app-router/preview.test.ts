import { test } from 'node:test';
import assert from 'node:assert/strict';
import { previewUrl, readPreview } from './lib/performant-headless.ts';

type Call = [ string, RequestInit | undefined ];

function fake( status: number, body: unknown ) {
	const calls: Call[] = [];
	const fetchFn = async ( url: string | URL | Request, init?: RequestInit ) => {
		calls.push( [ String( url ), init ] );
		return new Response( typeof body === 'string' ? body : JSON.stringify( body ), { status } );
	};
	return { calls, fetchFn: fetchFn as typeof fetch };
}

const good = { post: { id: 123 }, path: '/hello/', expires: 1900000000 };

test( 'previewUrl builds the route and encodes the token', () => {
	assert.equal(
		previewUrl( 'https://cms.example/', 'a.b' ),
		'https://cms.example/wp-json/performant-headless/v1/preview?token=a.b'
	);
	assert.match( previewUrl( 'https://cms.example', 'a+b/c' ), /token=a%2Bb%2Fc$/ );
	assert.throws( () => previewUrl( '', 'a.b' ), /WORDPRESS_URL is not set/ );
} );

test( 'a 200 gives the post, path and expiry, with one uncached call', async () => {
	const { calls, fetchFn } = fake( 200, good );
	const p = await readPreview( 'a.b', 'https://cms.example', fetchFn );
	assert.deepEqual( p, { ok: true, ...good } );
	assert.equal( calls.length, 1 );
	assert.equal( calls[ 0 ][ 1 ]?.cache, 'no-store' );
} );

test( 'an expired token is told apart', async () => {
	const { fetchFn } = fake( 401, { code: 'perfheadless_token_expired' } );
	assert.deepEqual( await readPreview( 'a.b', 'https://cms.example', fetchFn ), {
		ok: false,
		expired: true,
		status: 401,
	} );
} );

test( 'every other answer is a plain failure', async ( t ) => {
	const answers: Array< [ number, unknown ] > = [
		[ 401, { code: 'perfheadless_token_invalid' } ],
		[ 403, {} ],
		[ 404, {} ],
		[ 500, {} ],
		[ 200, { ...good, path: '//evil.example' } ],
		[ 200, { ...good, path: 'https://evil.example/' } ],
		[ 200, 'not json' ],
	];
	// One subtest per answer, so a broken check names every case it lets through.
	for ( const [ status, body ] of answers ) {
		await t.test( `${ status } ${ JSON.stringify( body ) }`, async () => {
			const p = await readPreview( 'a.b', 'https://cms.example', fake( status, body ).fetchFn );
			assert.deepEqual( p, { ok: false, expired: false, status } );
		} );
	}
	const thrown = ( async () => {
		throw new Error( 'down' );
	} ) as typeof fetch;
	assert.deepEqual( await readPreview( 'a.b', 'https://cms.example', thrown ), {
		ok: false,
		expired: false,
		status: 0,
	} );
} );

test( 'no token means no call and a 401', async () => {
	for ( const token of [ undefined, '' ] ) {
		const { calls, fetchFn } = fake( 200, good );
		assert.deepEqual( await readPreview( token, 'https://cms.example', fetchFn ), {
			ok: false,
			expired: false,
			status: 401,
		} );
		assert.equal( calls.length, 0 );
	}
} );
