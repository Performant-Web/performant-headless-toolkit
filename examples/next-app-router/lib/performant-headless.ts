// Helpers for the Headless Toolkit revalidate route. Imports only Node.
import { createHmac, timingSafeEqual } from 'node:crypto';

export type Change = {
	event: 'change' | 'all' | 'test';
	paths: string[];
	tags: string[];
	sent: number;
};

export type RevalidateCall =
	| [ 'path', string ]
	| [ 'path', string, 'layout' ]
	| [ 'tag', string ];

// Calls further than this many seconds from our clock are refused (replay guard).
const MAX_SKEW = 300;

export function verifySignature(
	rawBody: string,
	header: string | null,
	secret: string | undefined,
	now: number = Math.floor( Date.now() / 1000 )
): boolean {
	if ( ! secret || ! header ) {
		return false;
	}
	const match = /^t=(\d+),v1=([0-9a-f]{64})$/.exec( header );
	if ( ! match ) {
		return false;
	}
	const time = Number( match[ 1 ] );
	if ( ! Number.isSafeInteger( time ) || Math.abs( now - time ) > MAX_SKEW ) {
		return false;
	}
	const expected = createHmac( 'sha256', secret )
		.update( `${ match[ 1 ] }.${ rawBody }` )
		.digest();
	const given = Buffer.from( match[ 2 ], 'hex' );
	return given.length === expected.length && timingSafeEqual( given, expected );
}

function isStringArray( value: unknown ): value is string[] {
	return Array.isArray( value ) && value.every( ( item ) => typeof item === 'string' );
}

export function parseChange( rawBody: string ): Change | null {
	let data: unknown;
	try {
		data = JSON.parse( rawBody );
	} catch {
		return null;
	}
	if ( typeof data !== 'object' || data === null || Array.isArray( data ) ) {
		return null;
	}
	const body = data as Record< string, unknown >;
	if (
		( body.event !== 'change' && body.event !== 'all' && body.event !== 'test' ) ||
		! isStringArray( body.paths ) ||
		! isStringArray( body.tags ) ||
		! Number.isInteger( body.sent )
	) {
		return null;
	}
	return body as Change;
}

export function revalidateCalls( change: Change ): RevalidateCall[] {
	if ( change.event === 'all' ) {
		return [ [ 'path', '/', 'layout' ] ];
	}
	if ( change.event === 'test' ) {
		return [];
	}
	return [
		...change.paths.map( ( path ): RevalidateCall => [ 'path', path ] ),
		...change.tags.map( ( tag ): RevalidateCall => [ 'tag', tag ] ),
	];
}
