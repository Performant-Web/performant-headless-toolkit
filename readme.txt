=== Performant Headless Toolkit ===
Contributors: performantweb
Tags: headless, nextjs, preview, revalidation, redirects
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Preview drafts, refresh changed pages and keep old links working on a headless Next.js frontend. Signed calls, a log of each one, no account.

== Description ==

To connect your frontend, open Tools → Headless Toolkit. Enter the frontend's address, save a secret (use Generate, or run `openssl rand -hex 32`), and put the same value in the frontend's environment as PERFORMANT_HEADLESS_SECRET. Then use Test connection to check both ends. Nothing is sent until you switch a feature on or press Test connection.

== External services ==

This plugin connects only to the frontend address you saved, and only for the features you switch on. The frontend is your own site; its terms and privacy policy are yours.

The change call: while "Refresh the frontend when content changes" is on, when public content changes, and when you use "Refresh everything", "Refresh a path", Retry, `wp performant-headless refresh` or `wp performant-headless retry`, the plugin sends a POST to your revalidate route. It carries the word `change` or `all`, the paths and tags of the public content that changed, and the time, signed with HMAC-SHA256; the secret itself is never sent. A busy, failing or unreachable frontend is retried four times (after 1 minute, 5 minutes, 30 minutes and 2 hours); a refusal is not retried.

The test call: only after you press Test connection (or run `wp performant-headless test`), the plugin makes two requests to the frontend address you saved: a signed POST to your revalidate route with a test body (the word `test` and empty lists), and a GET to your preview route without a token. They carry no content and no personal data, and are never retried.

Preview: while "Preview" is on, an editor who presses Preview is sent to your frontend's preview route with a link that opens that one draft for 15 minutes. Your frontend then reads the draft from `GET /wp-json/performant-headless/v1/preview` with that link's token; without a valid token it gets only an error.

Visitors: while "Send visitors to the frontend" is on, a visitor of the WordPress address is sent to the same path and query on your frontend (302 by default). Your frontend then sees that browser's request, as any site does.

The redirect list: while "Publish the list of old and new addresses" is on, `GET /wp-json/performant-headless/v1/redirects` gives anyone the old and new addresses of public pages and the redirects you added.

The preview link carries the editor's WordPress user id inside a signed token that expires after 15 minutes; it goes to the frontend through the editor's own browser. No other personal data is sent. Nothing is sent to us or to anyone else, and there is no account with us.

== Privacy ==

The plugin stores no personal data. Its tables hold the paths and tags of changed public content, the redirects (old and new addresses) and an event log of its own calls. The preview link's user id lives only in the signed link and in the frontend's cookie. Nothing is sent to us.

== Frequently Asked Questions ==

= Why did my change reach the frontend a few minutes late? =

Changes are sent by a background job, so saving never waits for your frontend. The job is queued at once and starts when your site's scheduler next runs, which can be a minute or more. Without Action Scheduler, WordPress's own scheduler starts it on the next page request, so a quiet site can wait until someone visits. If `DISABLE_WP_CRON` is set, the job waits for your server's own cron.

= My frontend can't read previews or the redirect list =

A security plugin, or any plugin that closes the REST API to logged-out requests, also closes the two routes your frontend reads: the preview route and the redirect list. Allow the `performant-headless/v1` namespace in that plugin's settings.

= How do I set up previews on my frontend? =

Set `WORDPRESS_URL` (your WordPress address) in the frontend's environment and copy `app/api/draft/route.ts` and `lib/performant-headless.ts` from `examples/next-app-router/` in [the plugin's source repository](https://github.com/Performant-Web/performant-headless-toolkit/tree/main/examples/next-app-router). The example files are not in the plugin's zip. The route reads the draft with the preview link's token, keeps the token in an HTTP-only cookie until the link expires, switches Draft Mode on, and sends the editor to the page's path.

= How do I send old addresses to the new ones on my frontend? =

Set `WORDPRESS_URL` in the frontend's environment, switch on "Publish the list of old and new addresses" in the plugin's settings, and copy `proxy.ts` and `lib/performant-headless.ts` from `examples/next-app-router/` in [the plugin's source repository](https://github.com/Performant-Web/performant-headless-toolkit/tree/main/examples/next-app-router) to your app's root and `lib/`. The frontend fetches the list with the tag `redirects`, so a change in WordPress reaches it at once. A page is served as usual when WordPress is down or the list is off. To add redirects from the old slugs WordPress already stores for your published posts, run `wp performant-headless redirects import-old-slugs` (add `--dry-run` to see what it would do first).

= Uninstalling on a large network =

Deleting the plugin from a network removes each site's data in one request, which can be too much for a very large network. Run `wp performant-headless cleanup --network` first: it does for each site what uninstall does (a site with "Keep data" keeps its tables), 100 sites at a time. Until you delete the plugin or activate it again, the plugin does nothing on the network and its screen shows one line saying the data was removed.

= Can I set the switches in wp-config.php? =

Yes. Define `PERFHEADLESS_PREVIEW_ON`, `PERFHEADLESS_REFRESH_ON`, `PERFHEADLESS_REDIRECTS_ON` or `PERFHEADLESS_PUBLIC_REDIRECT_ON` as `true` or `false` (a real boolean, not `'yes'` or `1`). A constant owns its switch: the screen shows it on or off, disabled, and saving never changes the saved value. The site must still be connected on the screen: the address and the secret have no constant, and a constant never connects the site.

= Which Next.js version do the example files use? =

The example files for the App Router (the revalidate route and its signature check, in [the plugin's source repository](https://github.com/Performant-Web/performant-headless-toolkit/tree/main/examples/next-app-router) under `examples/next-app-router/`) are written for Next.js 16 (their `package.json` pins `^16.0.0`), which has the two-argument `revalidateTag()`.

= How do I go back to an earlier version? =

Back up your database first. Then deactivate the plugin: its background jobs stop, and its settings, tables and secret stay. To go back to an earlier version, put that version's zip in place and activate it; activation only creates tables that are missing and never deletes data. Version 0.1.0 is the first release, so there is no earlier zip: to remove the plugin, delete it, which also removes its settings and secret, and its tables and event log unless "Keep data when the plugin is deleted" is ticked.

== Screenshots ==

1. Connection: the frontend address, the secret and Test connection.
2. Activity: the changes sent to the frontend, filtered by state, with Retry.
3. Redirects: old and new addresses, searchable, with a form to add one.
4. Paths and tags: extra paths and tags for each post type.

== Changelog ==

= Unreleased =
* Release checks: the zip passes Plugin Check in every category, with no errors, and leaves out the internal review notes.

= 0.1.0 =
* First release. Connect a Next.js frontend with a shared secret, then use Test connection to check both ends.
* Refresh: when public content changes, the frontend is told which pages and tags changed, so it can show the new version. Saving never waits for the frontend; a background job sends the changes.
* A failed change is retried after 1 minute, 5 minutes, 30 minutes and 2 hours. A refusal by the frontend is not retried.
* Activity tab: the changes newest first, 50 a page, filtered by state, with Refresh everything, Refresh a path and Retry buttons.
* The status header turns amber when changes could not be sent, or are waiting because the frontend is not answering, with a link to them and Retry all.
* Paths and tags tab: send extra paths and tags for each post type, with an example for your newest post.
* Previews: an editor who previews a post is sent to your frontend with a signed link that works for 15 minutes, for that post only. Nothing is stored. The frontend can add `_embed=1` to the preview request to get the post's author, featured image and terms in the same answer.
* The frontend can ask WordPress for a draft with the preview link's token. A bad or expired token gets an error, and nothing is shown without a valid link.
* Redirects: when a published page's address changes, a permanent redirect from the old address to the new one is recorded, without chains or loops. When a public category's or tag's address changes, its old address is redirected too. Deleting a post for good removes its automatic redirects. Up to 5,000 redirects are kept; the status header says when the limit is reached.
* When a page's address changes, its public child pages get redirects too (up to 200 by default), and their addresses are refreshed.
* Redirects tab: the redirects newest first, 50 a page, searchable by source, with Delete and a form to add one.
* Redirect list: the frontend can read the list of old and new addresses. An unchanged list answers with an ETag and 304, and the frontend is told when the list changes.
* Send visitors to the frontend (302 by default): a visitor of your WordPress address is sent to the same page on your frontend. Editors, feeds, robots.txt, sitemaps, files and wp-admin stay on WordPress.
* The switches can be set in wp-config.php with PERFHEADLESS_PREVIEW_ON, PERFHEADLESS_REFRESH_ON, PERFHEADLESS_REDIRECTS_ON and PERFHEADLESS_PUBLIC_REDIRECT_ON.
* Connection tab: a "Frontend code" section shows the example Next.js files, read-only, each with a Copy button. It appears only in a source checkout, where the examples folder is present.
* WP-CLI: status, test, refresh, list, retry, redirects (list, add, delete, import, import-old-slugs) and cleanup --network. The secret is never printed.
* Copy diagnostics, at the foot of every tab and in Site Health → Info: the facts to paste when you ask for help, with no frontend address, secret, paths or tokens. "Keep data when the plugin is deleted" is on the same screen.
* Multisite: each site has its own settings, tables and redirects.
* Activation creates the plugin's tables. Uninstall removes the plugin's options, tables, scheduled jobs and Action Scheduler rows, and always deletes the secret. With "Keep data" ticked, the tables and the event log stay.
* A daily job removes finished changes and log entries older than 30 days. Deactivation stops the jobs and keeps all data.
* Admin tables work on a 390 px screen: each cell is labelled with its column.
