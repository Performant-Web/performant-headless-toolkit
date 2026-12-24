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

export const PREVIEW_COOKIE = 'perfheadless_preview';
export const PREVIEW_EXPIRED =
	'This preview link has expired. Press Preview again in WordPress.';

export type Preview =
	| { ok: true; post: Record< string, unknown >; path: string; expires: number }
	| { ok: false; expired: boolean; status: number };

export function previewUrl( wordpressUrl: string, token: string ): string {
	if ( ! wordpressUrl ) {
		throw new Error( 'WORDPRESS_URL is not set' );
	}
	const base = wordpressUrl.replace( /\/+$/, '' );
	return `${ base }/wp-json/performant-headless/v1/preview?token=${ encodeURIComponent( token ) }`;
}

function isObject( value: unknown ): value is Record< string, unknown > {
	return typeof value === 'object' && value !== null && ! Array.isArray( value );
}

/**
 * Reads a draft from WordPress with a preview token. Takes the cookie value as an
 * argument so this file needs nothing from Next.js. In a Server Component:
 *
 *   const { isEnabled } = await draftMode();
 *   const token = ( await cookies() ).get( PREVIEW_COOKIE )?.value;
 *   if ( isEnabled ) {
 *     const p = await readPreview( token, process.env.WORDPRESS_URL );
 *     if ( ! p.ok && p.expired ) { /* show PREVIEW_EXPIRED *\/ }
 *   }
 */
export async function readPreview(
	token: string | undefined,
	wordpressUrl: string | undefined,
	fetchFn: typeof fetch = fetch
): Promise< Preview > {
	if ( ! token ) {
		return { ok: false, expired: false, status: 401 };
	}
	let response: Response;
	try {
		response = await fetchFn( previewUrl( wordpressUrl ?? '', token ), {
			cache: 'no-store',
			headers: { accept: 'application/json' },
		} );
	} catch {
		return { ok: false, expired: false, status: 0 };
	}
	const failed = { ok: false as const, expired: false, status: response.status };
	let data: unknown;
	try {
		data = await response.json();
	} catch {
		return failed;
	}
	if ( ! isObject( data ) ) {
		return failed;
	}
	if ( response.status === 401 && data.code === 'perfheadless_token_expired' ) {
		return { ok: false, expired: true, status: 401 };
	}
	// The path must be one of WordPress's own (a single leading slash), so the
	// redirect can never leave the frontend, even after a wrong answer.
	if (
		response.status === 200 &&
		isObject( data.post ) &&
		typeof data.path === 'string' &&
		/^\/(?![/\\])/.test( data.path ) &&
		Number.isInteger( data.expires )
	) {
		return { ok: true, post: data.post, path: data.path, expires: data.expires as number };
	}
	return failed;
}

export const REDIRECTS_TAG = 'redirects';

export type RedirectMap = Record< string, { destination: string; permanent: boolean } >;

export function redirectsUrl( wordpressUrl: string ): string {
	if ( ! wordpressUrl ) {
		throw new Error( 'WORDPRESS_URL is not set' );
	}
	const base = wordpressUrl.replace( /\/+$/, '' );
	return `${ base }/wp-json/performant-headless/v1/redirects`;
}

// One bad entry makes the whole list unusable: half a list is worse than none.
export function parseRedirects( body: unknown ): RedirectMap | null {
	if ( ! isObject( body ) || ! isObject( body.redirects ) ) {
		return null;
	}
	const valid = Object.values( body.redirects ).every(
		( entry ) =>
			isObject( entry ) &&
			typeof entry.destination === 'string' &&
			typeof entry.permanent === 'boolean'
	);
	return valid ? ( body.redirects as RedirectMap ) : null;
}

export function findRedirect(
	map: RedirectMap,
	pathname: string
): { destination: string; status: 307 | 308 } | null {
	const key =
		pathname.length > 1 && pathname.endsWith( '/' ) ? pathname.slice( 0, -1 ) : pathname;
	if ( ! Object.hasOwn( map, key ) ) {
		return null;
	}
	const entry = map[ key ];
	return { destination: entry.destination, status: entry.permanent ? 308 : 307 };
}
