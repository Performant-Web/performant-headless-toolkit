import { testsCli } from './debug-log';

const FIXTURE = 'wp-content/plugins/performant-headless-toolkit/tests/e2e/fixtures/headless-lab.php';
const MU = 'wp-content/mu-plugins/perfheadless-lab.php';
const LOG = 'wp-content/perfheadless-lab.jsonl';

export type LabRequest = {
	method: string;
	url: string;
	headers: Record< string, string >;
	body: string;
	lab_route: string | null;
};

/** Install the lab (headless-lab.php) with an empty log. */
export function labInstall(): void {
	testsCli( `mkdir -p wp-content/mu-plugins && cp ${ FIXTURE } ${ MU } && rm -f ${ LOG }` );
}

/** Remove the lab, its log and its answers option. */
export function labRemove(): void {
	testsCli( `rm -f ${ MU } ${ LOG } && wp option delete perfheadless_lab_answers || true` );
}

/** Choose the answers per route, e.g. { '/api/revalidate': [ '429-then-200' ] }. */
export function labAnswers( answers: Record< string, string[] > ): void {
	const json = JSON.stringify( answers ).replace( /'/g, "'\\''" );
	testsCli( `wp option update perfheadless_lab_answers '${ json }' --format=json --autoload=no` );
}

/** Every request the site made since the lab was installed. */
export function labRequests(): LabRequest[] {
	return testsCli( `cat ${ LOG } 2>/dev/null || true` )
		.split( '\n' )
		.filter( Boolean )
		.map( ( line ) => JSON.parse( line ) );
}
