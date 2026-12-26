=== Performant Headless Toolkit ===
Tags: headless, nextjs, preview, revalidation, redirects
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Preview drafts, refresh changed pages and keep old links working on a headless Next.js frontend. Signed calls, a log of each one, no account.

== Description ==

Performant Headless Toolkit is in development and not yet released.

To connect your frontend, open Tools → Headless Toolkit. Enter the frontend's address, save a secret (use Generate, or run `openssl rand -hex 32`), and put the same value in the frontend's environment as PERFORMANT_HEADLESS_SECRET. Then use Test connection to check both ends. Nothing is sent until you switch a feature on.

== External services ==

This plugin connects only to the frontend address you saved, and only for the features you switch on. The frontend is your own site; its terms and privacy policy are yours.

The change call: while "Refresh the frontend when content changes" is on, when public content changes, and when you use "Refresh everything", "Refresh a path", Retry, `wp performant-headless refresh` or `wp performant-headless retry`, the plugin sends a POST to your revalidate route. It carries the word `change` or `all`, the paths and tags of the public content that changed, and the time, signed with HMAC-SHA256; the secret itself is never sent. A busy, failing or unreachable frontend is retried four times (after 1 minute, 5 minutes, 30 minutes and 2 hours); a refusal is not retried.

The test call: only after you press Test connection (or run `wp performant-headless test`), the plugin makes two requests to the frontend address you saved: a signed POST to your revalidate route with a test body (the word `test` and empty lists), and a GET to your preview route without a token. They carry no content and no personal data, and are never retried.

Preview: while "Preview" is on, an editor who presses Preview is sent to your frontend's preview route with a link that opens that one draft for 15 minutes. Your frontend then reads the draft from `GET /wp-json/performant-headless/v1/preview` with that link's token; without a valid token it gets only an error.

Visitors: while "Send visitors to the frontend" is on, a visitor of the WordPress address is sent to the same path and query on your frontend (302). Your frontend then sees that browser's request, as any site does.

The redirect list: while "Publish the list of old and new addresses" is on, `GET /wp-json/performant-headless/v1/redirects` gives anyone the old and new addresses of public pages and the redirects you added.

The preview link carries the editor's WordPress user id inside a signed token that expires after 15 minutes; it goes to the frontend through the editor's own browser. No other personal data is sent. Nothing is sent to us or to anyone else, and there is no account with us.

== Frequently Asked Questions ==

= Why did my change reach the frontend a few minutes late? =

Changes are sent by a background job, so saving never waits for your frontend. The job is queued at once and starts when your site's scheduler next runs, which can be a minute or more. Without Action Scheduler, WordPress's own scheduler starts it on the next page request, so a quiet site can wait until someone visits. If `DISABLE_WP_CRON` is set, the job waits for your server's own cron.

= My frontend can't read previews or the redirect list =

A security plugin, or any plugin that closes the REST API to logged-out requests, also closes the two routes your frontend reads: the preview route and the redirect list. Allow the `performant-headless/v1` namespace in that plugin's settings.

= How do I set up previews on my frontend? =

Set `WORDPRESS_URL` (your WordPress address) in the frontend's environment and copy `app/api/draft/route.ts` and `lib/performant-headless.ts` from `examples/next-app-router/` in the plugin's source repository. The route reads the draft with the preview link's token, keeps the token in an HTTP-only cookie until the link expires, switches Draft Mode on, and sends the editor to the page's path.

= How do I send old addresses to the new ones on my frontend? =

Set `WORDPRESS_URL` in the frontend's environment, switch on "Publish the list of old and new addresses" in the plugin's settings, and copy `proxy.ts` and `lib/performant-headless.ts` from `examples/next-app-router/` in the plugin's source repository to your app's root and `lib/`. The frontend fetches the list with the tag `redirects`, so a change in WordPress reaches it at once. A page is served as usual when WordPress is down or the list is off. To add redirects from the old slugs WordPress already stores for your published posts, run `wp performant-headless redirects import-old-slugs` (add `--dry-run` to see what it would do first).

= Uninstalling on a large network =

Deleting the plugin from a network removes each site's data in one request, which can be too much for a very large network. Run `wp performant-headless cleanup --network` first: it does for each site what uninstall does (a site with "Keep data" keeps its tables), 100 sites at a time. Until you delete the plugin or activate it again, the plugin does nothing on the network and its screen shows one line saying the data was removed.

= Can I set the switches in wp-config.php? =

Yes. Define `PERFHEADLESS_PREVIEW_ON`, `PERFHEADLESS_REFRESH_ON`, `PERFHEADLESS_REDIRECTS_ON` or `PERFHEADLESS_PUBLIC_REDIRECT_ON` as `true` or `false` (a real boolean, not `'yes'` or `1`). A constant owns its switch: the screen shows it on or off, disabled, and saving never changes the saved value. The site must still be connected on the screen: the address and the secret have no constant, and a constant never connects the site.

= Which Next.js version do the example files use? =

The example files for the App Router (the revalidate route and its signature check, in the plugin's source repository under `examples/next-app-router/`) are written for Next.js 16 (their `package.json` pins `^16.0.0`), which has the two-argument `revalidateTag()`.

== Changelog ==

= 0.1.0 =
* Previews: add `&_embed=1` to the preview request to get the post's author, featured image and terms in the same answer, as the previewing editor may see them.
* When a page's address changes, its public child pages get redirects too (200 at most, filter `perfheadless_max_children`), and their addresses are refreshed.
* A "Paths and tags" tab: extra paths and tags per post type, with placeholders and an example for your newest post.
* Admin tables read at 390 px: each cell is labelled with its column, the Refresh a path field fits the screen, and the Secret hint shows its command as plain text.
* Admin tables at 390 px: the first heading stays visible, so the other headings no longer hide.
* The foot of the screen on every tab: "Keep data when the plugin is deleted" and a Copy diagnostics block to paste when you ask for help (no frontend address, no secret, no paths or tokens), also in Site Health → Info. `POST /settings` sets Keep data.
* In development.
* WP-CLI: `performant-headless redirects import-old-slugs [--dry-run]` adds a redirect for each old slug WordPress stores for published posts.
* readme: External services lists every call and route.
* Examples: `proxy.ts` sends old addresses to their new ones from the published redirect list (307 or 308), with a Node test of the redirect reader.
* Readme: say that the preview link carries the editor's user id.
* Two admin REST routes: a hand-made refresh of chosen paths and tags (or everything), sent at once, and Retry for failed changes.
* Activation creates the plugin's tables (changes, redirects, event log); uninstall removes everything it stored, keeping the tables only with "Keep data". Multisite: each site gets its own tables.
* Changes are sent by a background job (up to 5 batches or 20 seconds a run, then it starts itself again); a daily job removes finished changes older than 30 days. Activation schedules the daily job; deactivation and uninstall stop the jobs, and uninstall deletes the plugin's rows from Action Scheduler's tables.
* A save never waits for the frontend: after the response has gone the changes are sent in that same request, and where the response cannot be ended early (or on a bulk import or a very large save) the background job sends them.
* WP-CLI: `performant-headless cleanup --network` removes the plugin's data from every site of a network.
* Tools → Headless Toolkit has an Activity tab: the changes newest first, 50 a page, filtered by state; it opens first once the site is connected. While refresh is on it has Refresh everything, Refresh a path and Retry buttons, and the status line for failed changes links to them with Retry all.
* The Activity tab shows the title of a trashed post, and of a post whose type is excluded from search, instead of "(deleted)".
* The status header turns amber when changes could not be sent to the frontend (with a link to them and Retry all), or when the frontend isn't answering and changes are waiting to be sent.
* Tools → Headless Toolkit has a Redirects tab: the redirects newest first, 50 a page, searchable by source, with Delete and a form to add one (works without JavaScript).
* With "Send visitors to the frontend" on, a visitor of the WordPress address is sent to the same page on your frontend (302). Editors, feeds, robots.txt, sitemaps, files, wp-admin, and non-page requests stay on WordPress; filters `perfheadless_public_redirect` and `perfheadless_public_redirect_status` adjust it.
* The frontend can ask WordPress for a draft: `GET /performant-headless/v1/preview?token=` answers a valid preview link with the post as its editor sees it (the editor's newer autosave included) and the path it will have; anything else gets a plain error, and nothing is shown without a valid link.
* The frontend can read the redirect list: `GET /performant-headless/v1/redirects` answers anyone while redirects are switched on, with an ETag and a 304 for an unchanged list. The list is rebuilt after any change to the redirects (and on activation when some are kept) and the frontend is told when it changes.
* When a published page's address changes, a permanent redirect from the old address to the new one is recorded (whether or not the site is connected), without chains or loops; deleting a post for good removes its automatic redirects. At most 5,000 redirects (filter `perfheadless_max_redirects`); one over the limit is skipped and noted in the event log, and the status header says the limit is reached.
* Examples: the Next.js draft handler (`app/api/draft/route.ts`) and the preview reader in `lib/performant-headless.ts`, with a Node test.
* Admins can add and delete redirects through `POST /performant-headless/v1/redirects` and `DELETE /performant-headless/v1/redirects/<id>`.
* Previews: an editor who previews a post of a type shown in the REST API is sent to the frontend's preview route with a signed link that works for 15 minutes, for that post only. Nothing is stored.
* WP-CLI: `wp performant-headless status`, `test`, `refresh [<path>…] [--tag=<tag>…] [--all]`, `list [--state=<state>] [--format=table|json|csv]`, `retry` and `redirects list|add|delete` and `redirects import <file> [--dry-run]` (a CSV with the header `source,destination,permanent`; rows that fail the redirect rules or repeat a source are skipped and listed with their line number; the list is rebuilt once). Exit 0 on success, 1 when a call failed, the site is not connected, refresh is off or a table is missing, 2 for a refused argument; nothing prints the secret.
* Frontend example for Next.js (App Router): a revalidate route that checks the signature and the time (401), refuses a body that isn't a change (400), and refreshes the paths and tags sent, with a Node test on the same signature fixture as the plugin's.
* Connection tab: a closed "Frontend code" section shows the example Next.js files, read-only, each with a Copy button. It appears only where the `examples/` folder is present (a source checkout), not in the release zip yet.
