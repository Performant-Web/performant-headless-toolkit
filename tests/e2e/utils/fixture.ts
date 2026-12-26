import { testsCli } from './debug-log';

const FILE = 'wp-content/plugins/performant-headless-toolkit/tests/fixtures/headless.php';

/** The ids the product fixture (tests/fixtures/headless.php, SPEC §12) returns. */
export type HeadlessFixture = {
	posts: number[];
	categories: number[];
	page: number;
	child_page: number;
	post_types: string[];
	about: number;
	team: number;
	jo: number;
	renamed_post: number;
	renamed_term: number;
	author: number;
	image: number;
	draft: number;
};

/** Create the fixture if it is missing and return its ids. Running it again creates nothing. */
export function headlessFixture(): HeadlessFixture {
	const out = testsCli(
		`wp eval 'echo wp_json_encode( require ABSPATH . "${ FILE }" );'`
	);
	return JSON.parse( out ) as HeadlessFixture;
}

/** Delete what the fixture created (its afterAll). */
export function headlessFixtureRemove(): void {
	testsCli(
		`PERFHEADLESS_FIXTURE_REMOVE=1 wp eval 'require ABSPATH . "${ FILE }";'`
	);
}
