import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
	parseChange,
	revalidateCalls,
	verifySignature,
} from './lib/performant-headless.ts';

const here = dirname( fileURLToPath( import.meta.url ) );
const fixture = JSON.parse(
	readFileSync( join( here, '../../tests/fixtures/signatures.json' ), 'utf8' )
);
const secret: string = fixture.secret;
const cases: Array< { time: number; body: string; signature: string } > = fixture.cases;

test( 'fixture signatures verify inside the 300 second window only', () => {
	for ( const c of cases ) {
		assert.equal( verifySignature( c.body, c.signature, secret, c.time ), true );
		assert.equal( verifySignature( c.body, c.signature, secret, c.time + 300 ), true );
		assert.equal( verifySignature( c.body, c.signature, secret, c.time + 301 ), false );
		assert.equal( verifySignature( c.body, c.signature, secret, c.time - 301 ), false );
	}
} );

test( 'a changed body, secret, or header is refused', () => {
	for ( const c of cases ) {
		const ok = ( body: string, header: string | null, s: string | undefined ) =>
			verifySignature( body, header, s, c.time );
		assert.equal( ok( '[' + c.body.slice( 1 ), c.signature, secret ), false );
		assert.equal( ok( c.body, c.signature, 'another-secret' ), false );
		assert.equal( ok( c.body, c.signature, '' ), false );
		assert.equal( ok( c.body, c.signature, undefined ), false );
		assert.equal( ok( c.body, null, secret ), false );
		assert.equal( ok( c.body, c.signature.toUpperCase().replace( 'T=', 't=' ).replace( 'V1=', 'v1=' ), secret ), false );
		assert.equal( ok( c.body, c.signature.replace( /t=\d+/, 't=abc' ), secret ), false );
	}
} );

test( 'parseChange accepts fixture bodies and refuses other shapes', () => {
	for ( const c of cases ) {
		assert.deepEqual( parseChange( c.body ), JSON.parse( c.body ) );
	}
	const bad = [
		'not json',
		'[]',
		'{"event":"publish","paths":[],"tags":[],"sent":1}',
		'{"event":"change","paths":"/","tags":[],"sent":1}',
		'{"event":"change","paths":[],"tags":[1],"sent":1}',
		'{"event":"change","paths":[],"tags":[]}',
	];
	for ( const body of bad ) {
		assert.equal( parseChange( body ), null, body );
	}
} );

test( 'revalidateCalls lists the calls the route makes', () => {
	assert.deepEqual( revalidateCalls( parseChange( cases[ 1 ].body )! ), [
		[ 'path', '/blog/hello/' ],
		[ 'path', '/category/news/' ],
		[ 'tag', 'post-12' ],
		[ 'tag', 'term-3' ],
	] );
	assert.deepEqual( revalidateCalls( parseChange( cases[ 2 ].body )! ), [ [ 'path', '/', 'layout' ] ] );
	assert.deepEqual(
		revalidateCalls( parseChange( '{"event":"test","paths":[],"tags":[],"sent":1}' )! ),
		[]
	);
} );

function files( dir: string ): string[] {
	return readdirSync( dir ).flatMap( ( name ) => {
		const path = join( dir, name );
		return statSync( path ).isDirectory() ? files( path ) : [ path ];
	} );
}

test( 'examples import only node:, next/ or relative paths, and hold no secret', () => {
	const shipped = files( here ).filter( ( f ) => ! f.endsWith( '.test.ts' ) );
	assert.ok( shipped.length >= 3 );
	for ( const file of shipped ) {
		const text = readFileSync( file, 'utf8' );
		assert.equal( text.includes( secret ), false, file );
		for ( const m of text.matchAll( /from\s+'([^']+)'/g ) ) {
			assert.match( m[ 1 ], /^(node:|next\/|\.{1,2}\/)/, `${ file }: ${ m[ 1 ] }` );
		}
	}
} );
