import { revalidatePath, revalidateTag } from 'next/cache';
import {
	parseChange,
	revalidateCalls,
	verifySignature,
} from '../../../lib/performant-headless';

export async function POST( request: Request ) {
	const raw = await request.text();

	// Signature first: a caller without it learns nothing about the body rules.
	// An unset secret is refused like any bad signature.
	if (
		! verifySignature(
			raw,
			request.headers.get( 'x-performant-signature' ),
			process.env.PERFORMANT_HEADLESS_SECRET
		)
	) {
		return Response.json( { revalidated: false }, { status: 401 } );
	}

	const change = parseChange( raw );
	if ( ! change ) {
		return Response.json( { revalidated: false }, { status: 400 } );
	}

	for ( const call of revalidateCalls( change ) ) {
		if ( call[ 0 ] === 'tag' ) {
			revalidateTag( call[ 1 ], { expire: 0 } );
		} else if ( call[ 2 ] === 'layout' ) {
			revalidatePath( call[ 1 ], 'layout' );
		} else {
			revalidatePath( call[ 1 ] );
		}
	}

	return Response.json( { revalidated: true } );
}
