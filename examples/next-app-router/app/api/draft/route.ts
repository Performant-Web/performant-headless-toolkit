import { cookies, draftMode } from 'next/headers';
import { redirect } from 'next/navigation';
import { PREVIEW_COOKIE, readPreview } from '../../../lib/performant-headless';

export async function GET( request: Request ) {
	const token = new URL( request.url ).searchParams.get( 'token' ) ?? undefined;
	const preview = await readPreview( token, process.env.WORDPRESS_URL );

	// Anything but a valid link: switch nothing on.
	if ( ! preview.ok || ! token ) {
		return new Response( null, { status: 401 } );
	}

	( await cookies() ).set( PREVIEW_COOKIE, token, {
		httpOnly: true,
		secure: true,
		sameSite: 'lax',
		path: '/',
		expires: new Date( preview.expires * 1000 ),
	} );
	( await draftMode() ).enable();

	// Only the path WordPress gave, never anything from the query string.
	redirect( preview.path );
}
