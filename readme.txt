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

Only after you press Test connection, this plugin makes two requests to the frontend address you saved: a signed POST to your revalidate route with a test body, and a GET to your preview route without a token. They carry no content and no personal data. Nothing is sent to us or to anyone else.

== Frequently Asked Questions ==

= Why did my change reach the frontend a few minutes late? =

Changes are sent by a background job, so saving never waits for your frontend. The job is queued at once and starts when your site's scheduler next runs, which can be a minute or more. Without Action Scheduler, WordPress's own scheduler starts it on the next page request, so a quiet site can wait until someone visits. If `DISABLE_WP_CRON` is set, the job waits for your server's own cron.

= Uninstalling on a large network =

Deleting the plugin from a network removes each site's data in one request, which can be too much for a very large network. Run `wp performant-headless cleanup --network` first: it does for each site what uninstall does (a site with "Keep data" keeps its tables), 100 sites at a time. Until you delete the plugin or activate it again, the plugin does nothing on the network and its screen shows one line saying the data was removed.

== Changelog ==

= 0.1.0 =
* In development.
* Two admin REST routes: a hand-made refresh of chosen paths and tags (or everything), sent at once, and Retry for failed changes.
* Activation creates the plugin's tables (changes, redirects, event log); uninstall removes everything it stored, keeping the tables only with "Keep data". Multisite: each site gets its own tables.
* Changes are sent by a background job (up to 5 batches or 20 seconds a run, then it starts itself again); a daily job removes finished changes older than 30 days. Activation schedules the daily job; deactivation and uninstall stop the jobs.
* A save never waits for the frontend: after the response has gone the changes are sent in that same request, and where the response cannot be ended early (or on a bulk import or a very large save) the background job sends them.
* WP-CLI: `performant-headless cleanup --network` removes the plugin's data from every site of a network.
* Tools → Headless Toolkit has an Activity tab: the changes newest first, 50 a page, filtered by state; it opens first once the site is connected.
* Tools → Headless Toolkit has a Redirects tab: the redirects newest first, 50 a page, searchable by source, with Delete and a form to add one (works without JavaScript).
* With "Send visitors to the frontend" on, a visitor of the WordPress address is sent to the same page on your frontend (302). Editors, feeds, robots.txt, sitemaps, files, wp-admin, and non-page requests stay on WordPress; filters `perfheadless_public_redirect` and `perfheadless_public_redirect_status` adjust it.
* The frontend can ask WordPress for a draft: `GET /performant-headless/v1/preview?token=` answers a valid preview link with the post as its editor sees it (the editor's newer autosave included) and the path it will have; anything else gets a plain error, and nothing is shown without a valid link.
* The frontend can read the redirect list: `GET /performant-headless/v1/redirects` answers anyone while redirects are switched on, with an ETag and a 304 for an unchanged list. The list is rebuilt after any change to the redirects (and on activation when some are kept) and the frontend is told when it changes.
* When a published page's address changes, a permanent redirect from the old address to the new one is recorded (whether or not the site is connected), without chains or loops; deleting a post for good removes its automatic redirects. At most 5,000 redirects (filter `perfheadless_max_redirects`); one over the limit is skipped and noted in the event log, and the status header says the limit is reached.
* Admins can add and delete redirects through `POST /performant-headless/v1/redirects` and `DELETE /performant-headless/v1/redirects/<id>`.
* Previews: an editor who previews a post of a type shown in the REST API is sent to the frontend's preview route with a signed link that works for 15 minutes, for that post only. Nothing is stored.
* WP-CLI: `wp performant-headless status`, `test`, `refresh [<path>…] [--tag=<tag>…] [--all]`, `list [--state=<state>] [--format=table|json|csv]`, `retry` and `redirects list|add|delete` and `redirects import <file> [--dry-run]` (a CSV with the header `source,destination,permanent`; rows that fail the redirect rules or repeat a source are skipped and listed with their line number; the list is rebuilt once). Exit 0 on success, 1 when a call failed, the site is not connected, refresh is off or a table is missing, 2 for a refused argument; nothing prints the secret.
