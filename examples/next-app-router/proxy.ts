// Sends old addresses to their new ones using the redirect list WordPress publishes.
// Copy to the root of your Next.js app. A failed or missing list serves the page as usual.
import { NextResponse, type NextRequest } from 'next/server';
import {
	REDIRECTS_TAG,
	findRedirect,
	parseRedirects,
	redirectsUrl,
} from './lib/performant-headless';

export async function proxy( request: NextRequest ) {
	let list = null;
	try {
		const res = await fetch( redirectsUrl( process.env.WORDPRESS_URL ?? '' ), {
			next: { tags: [ REDIRECTS_TAG ] },
		} );
		if ( res.status === 200 ) {
			list = parseRedirects( await res.json() );
		}
	} catch {
		list = null;
	}
	const hit = list ? findRedirect( list, request.nextUrl.pathname ) : null;
	if ( ! hit ) {
		return NextResponse.next();
	}
	return NextResponse.redirect( new URL( hit.destination, request.url ), hit.status );
}

export const config = {
	matcher: [ '/((?!_next/static|_next/image|api/|favicon.ico).*)' ],
};
