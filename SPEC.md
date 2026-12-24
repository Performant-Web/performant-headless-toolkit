# SPEC: Performant Headless Toolkit

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-headless-toolkit` (free on WordPress.org when checked 2026-12-06; recheck before submission) |
| Status | draft |
| Category | site-health-performance |
| Last updated | 2026-12-19 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`). Pretty permalinks: with Plain permalinks the plugin can be connected, and its features stay paused and say why |
| Research | factory `research/performant-headless-toolkit.md` (figures of 2026-12-06), rechecked in §4 and §16 |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfheadless_` (options, hooks, tables); REST `performant-headless/v1`; namespace `Performant\HeadlessToolkit`; CLI `wp performant-headless` |

## 1. One-liner

Preview drafts, refresh changed pages and keep old links working on a headless Next.js frontend. Signed calls, a log of each one, no account.

(141 characters.)

## 2. The problem and who has it

On a headless site, visitors never load a WordPress page: a separate Next.js app (the frontend) reads the content and draws the site. Three things WordPress does by itself then stop working. The Preview button shows the WordPress theme, not the real site. A published change doesn't appear until the frontend's cache runs out or someone redeploys. And when a page's address changes, the old address breaks, because WordPress's own old-address redirect only runs when a visitor asks WordPress for the page. Each team writes this glue by hand, per project, and finds out it broke when an editor complains.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Developer or agency building the headless site | Connect WordPress to the frontend without writing and maintaining glue code | Three small route handlers to copy; a plain HTTP contract; works with the REST API or WPGraphQL; a test button that says what is wrong |
| Editor | See the draft on the real site, and see a published change right away | Preview opens the frontend; Update shows on the site within seconds; saving never hangs |
| Site owner | Know the two halves of the site are in step | One screen: connected or not, the last calls with their results, what failed and why |

## 3. Evidence: the pains we fix

This category has no low-star reviews to quote: the four plugins in the factory research have 65 ratings between them, none of them one or two stars (§4). So the pains below come from support threads, a public discussion, changelogs and what the plugins' own pages say they do, each read on the date in §16.

| # | Pain | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | A published change doesn't show on the frontend until its cache runs out. Developers ask for a call from WordPress when content changes, and write it by hand | [discussion: on-demand revalidation for a headless WordPress framework](https://github.com/wpengine/faustjs/discussions/842); [a host's tutorial that has the developer add a must-use plugin by hand](https://docs.pantheon.io/nextjs/wordpress-revalidation-tutorial) | F3: a signed call with the changed paths and tags, at the end of the save |
| P2 | Preview links are easy to break. One plugin's changelog records fixes for a 404 on previews, missing query arguments, missing slashes, frontends in a subfolder, autosave not running, and custom post types | [Faust.js plugin changelog](https://cdn.jsdelivr.net/wp/faustwp/trunk/CHANGELOG.md) | F2: WordPress builds the preview as it always does, then hands the browser to the frontend with a signed link; each of those cases is a test (§12) |
| P3 | The glue is tied to one framework, one data layer or one host. A user asks whether a plugin only works on its maker's hosting, and gets no answer; that plugin's App Router preview guide uses WPGraphQL and a signed-in client | [thread: "Is it only for WP Engine hosted websites?"](https://wordpress.org/support/topic/is-it-only-for-wp-engine-hosted-websites/); [post previews guide](https://wpengine.com/builders/post-previews-in-the-app-router-with-faust-js) | A plain HTTP contract (§9) that any frontend can implement, on any host; the REST API or WPGraphQL; no npm package to install |
| P4 | A failed call leaves no trace. The two plugins that call a frontend on publish list no log and no retry on their pages | [On-Demand Revalidation](https://wordpress.org/plugins/on-demand-revalidation/), [HeadlessNext Connector](https://wordpress.org/plugins/headlessnext-connector/) | Every change is a row with its result; a failed call is retried four times, then shown with its cause and a Retry button (F3, STANDARDS N10) |
| P5 | The small plugins are not kept up. Three of the six plugins read carry WordPress.org's notice that they haven't been tested with the latest three major releases | [Headless Mode](https://wordpress.org/plugins/headless-mode/), [JAMstack Deployments](https://wordpress.org/plugins/wp-jamstack-deployments/), [On-Demand Revalidation](https://wordpress.org/plugins/on-demand-revalidation/) | Tested on the current WordPress on every release (STANDARDS §6.3) |
| P6 | Sending visitors to the frontend breaks things it shouldn't touch: a link to a PDF in `wp-content` ends in a 404 on the frontend | [thread: "Headless Settings Not Working"](https://wordpress.org/support/topic/headless-settings-not-working/) (not resolved) | F5 redirects page requests only. Files, the REST API, feeds, robots.txt and sitemaps are never redirected, and content is never rewritten |
| P7 | When a slug changes, the old address breaks on the frontend. WordPress's own old-slug redirect runs only while WordPress answers a "not found" page request, which a headless site's visitors never make. None of the six plugin pages lists a redirect from a changed address to the new one | [`wp_old_slug_redirect()`](https://developer.wordpress.org/reference/functions/wp_old_slug_redirect/) | F4: a redirect is recorded when a saved change moves a published page, and served as a list the frontend reads |
| P8 | The shared secret travels in every call: as a bearer token in one plugin's example handlers, in a header of its own in another | [On-Demand Revalidation's handlers](https://github.com/dexerto/on-demand-revalidation), [HeadlessNext Connector](https://wordpress.org/plugins/headlessnext-connector/) | Must never 3: calls carry a signature made with the secret, never the secret |

## 4. Competitors and our angle

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [WPGraphQL](https://wordpress.org/plugins/wp-graphql/) | 30,000+ | 2026-12-04 (API, 12-06); "2 days ago" on the page copy of 2026-12-18 | 4.9/5 (48: 46 five-star, 1 four, 1 three, 0 two, 0 one) | The GraphQL API most headless sites use; a canonical plugin on WordPress.org | A data layer, not glue: its page lists no handoff of previews to a frontend, no calls on publish and no redirects. Offers opt-in usage tracking |
| [Headless Mode](https://wordpress.org/plugins/headless-mode/) | 2,000+ | 2024-07-18 (API, 12-06); "2 years ago" on the page copy of 2026-11-04 | 5.0/5 (6, all five-star) | One job done simply: redirects visitors to the frontend and lets the REST API, WPGraphQL and logged-in users through | Set up with a line in `wp-config.php`; tested up to WordPress 6.6.11, with WordPress.org's "not tested with the latest 3 major releases" notice; nothing else |
| [Faust.js](https://wordpress.org/plugins/faustwp/) | 1,000+ | 2026-10-26 (API, 12-06); "2 months ago" on the page copy of 2026-12-13 | 5.0/5 (7, all five-star) | The closest product: previews on the frontend, redirects for public routes, URL rewriting in content, a settings page with a frontend address and a secret key | Built to work with the Faust.js npm packages; its App Router preview guide uses WPGraphQL and a signed-in client; its page lists no call on publish and no redirect list. Offers opt-in usage tracking (changelog 1.2.0) |
| [JAMstack Deployments](https://wordpress.org/plugins/wp-jamstack-deployments/) | 1,000+ | 2020-11-30 (API, 12-06); "6 years ago" on the page | 5.0/5 (4, all five-star) | Reviews say it starts a rebuild of a static site through a build hook | Its page lists no features and points to GitHub; tested up to WordPress 5.5.25, with the same notice |
| [On-Demand Revalidation](https://wordpress.org/plugins/on-demand-revalidation/) | 80+ | "8 months ago" (read 2026-12-19) | no ratings | The closest for refreshing: revalidates Next.js paths and tags when a post is updated, with per-post-type paths and tags | No preview, no redirects, no log or retry on its page; tested up to WordPress 6.7.12, with the same notice |
| [HeadlessNext Connector](https://wordpress.org/plugins/headlessnext-connector/) | fewer than 10 | "4 months ago" (read 2026-12-19) | no ratings | A call to a Next.js route on publish, update and delete, sent in the background, with a shared secret | No preview, no redirects, no log or retry on its page |

**Our angle in one sentence:** the three jobs a headless WordPress site loses (preview, refresh, redirects), in one small plugin that works with any Next.js App Router frontend on any host, signs every call, and shows the result of each one.

**Parity with the closest competitor's free version.** Read from the WordPress.org pages and changelogs on the dates in §16 (descriptions only; no plugin was installed). The closest free plugin is Faust.js; the rows of the others are added below it.

| Their free version | Ours | Where |
| --- | --- | --- |
| A settings page with the frontend's address and a secret key | v0.1 | F1 |
| Previews of drafts on the frontend, for every post type (changelog 1.8.0) | v0.1, for post types shown in the REST API | F2 |
| Lets a decoupled frontend authenticate with WordPress (GraphQL mutations and REST endpoints, used by its npm packages) | not doing: nobody signs in through the frontend; a preview is a short-lived signed link | F2, Must never 1 |
| Redirect public route requests to the frontend | v0.1, once the owner switches it on | F5 |
| A filter to leave routes out of that redirect; a filter for its status code; robots.txt and feeds not redirected (changelog 0.8.3, 1.6.0, 1.2.0, 0.7.11) | v0.1 | F5, §9 |
| Rewrite WordPress URLs to frontend URLs in queried content; use the WordPress domain for media URLs | later; v0.1 leaves content as WordPress stores it | §7 |
| Hide "theme" admin pages | not doing: the plugin changes nothing in the admin outside its own screen | Must never 9 |
| Remove unregistered menu locations (opt-in, changelog 1.4.0); block sets (1.1.0) | not doing: neither is part of preview, refresh or redirects | — |
| Opt-in anonymous usage data (changelog 1.2.0) | not doing: no telemetry of any kind | STANDARDS N4 |
| *Headless Mode:* redirect every visitor to the frontend; let the REST API, WPGraphQL and logged-in users through | v0.1 | F5 |
| *Headless Mode:* set up by a constant in `wp-config.php`; filters to let a request or a user through | v0.1: a switch on our screen and the filter `perfheadless_public_redirect`; a constant later | F5, §9 |
| *On-Demand Revalidation:* revalidate paths and tags when a post is updated | v0.1 | F3 |
| *On-Demand Revalidation:* taxonomy terms; the old permalink when it changes | v0.1 | F3, F4 |
| *On-Demand Revalidation:* custom paths and tags per post type, with placeholders | later; v0.1 has sensible paths and tags and the filter `perfheadless_change` | §9 |
| *On-Demand Revalidation:* purge Cloudflare's cache | not doing: another service and another account | — |
| *On-Demand Revalidation:* a "Disable scheduled revalidation" option | not doing: nothing is scheduled unless a call failed | F3 |
| *HeadlessNext Connector:* a call on publish, update and delete that doesn't delay publishing; a secret; a settable route | v0.1 | F1, F3 |
| *JAMstack Deployments:* start a full rebuild through a build hook (from its reviews) | later | §7 |
| *WPGraphQL:* a GraphQL API | not doing: the frontend reads content through the REST API or WPGraphQL, whichever the site already has | — |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | Headless Toolkit |
| Tags (up to 5) | headless, nextjs, preview, revalidation, redirects |
| Other phrases for the readme | headless wordpress preview nextjs; nextjs on demand revalidation wordpress; wpgraphql preview; faust.js alternative; headless wordpress redirects; draft mode wordpress |

How these were chosen: the category's plugins are named for "headless"; "preview", "revalidation" and "redirects" are the three jobs in the words Next.js's own documentation uses. `nextjs` names a product we work with (NAMING rule 4). The first four readme phrases are the factory research's seed searches. Volumes were not measured (METHOD.md, known limits).

## 6. Must never

On top of STANDARDS §1. Checked against §4: none leaves the product worse than the category's free norm. Rule 1 replaces a competitor's login flow with a signed link; rule 3 is stricter than the two plugins that send the secret itself, and costs the frontend a few lines that the examples provide.

1. **Show unpublished content to anyone without a valid preview token.** The preview route is the only route of ours that returns unpublished content, and only for a token that verifies, hasn't expired, and whose user can still edit that post. A token is made only for a signed-in user who can edit the post, lasts 15 minutes, and opens one post (F2).
2. **Make an editor wait for the frontend, or fail a save because of it.** No call is made before the save's response has been handed to the web server. A frontend that is slow, down or wrong never changes what the save returns (F3).
3. **Output or send the secret.** It is never in a page, a REST response, a log, Copy diagnostics, WP-CLI output or an example file, and never in a request: calls carry an HMAC signature made with it.
4. **Call any address but the one the owner saved, or a private or local one.** Every call goes to the saved frontend address plus a saved route. The plugin has its own rule for where that address may point (F1 rule 4: no loopback, private, link-local, unique-local, unspecified or multicast address), applied to the looked-up address when it is saved and again before each call, and it also runs WordPress's `wp_http_validate_url()`. Redirects are never followed; 8 KB of an answer is read at most (STANDARDS §3.4).
5. **Contact anything before the owner asks.** Activation makes no request. Nothing is sent, served or redirected until the owner has saved a frontend and switched that feature on. The one exception is Test connection, which the owner presses and which needs only a connected site. The only host ever contacted is the frontend's (outbound-request test, STANDARDS N4).
6. **Send anything about content that isn't public.** A change call names only paths and tags of posts and terms that are public now or were public just before the change. Drafts, private posts and post types that aren't tracked (§8, "Words used below") never cause a call.
7. **Fail silently** (STANDARDS N10). Every change has a row with its state, the answer's code and the fix.
8. **Do unbounded work** (STANDARDS N8). Both tables have row caps; a long outage ends in one "refresh everything" call, not thousands (F3).
9. **Change anything outside its own job.** No content is rewritten, no theme or admin screen is hidden, and nothing appears in the admin outside our one screen (STANDARDS N1, N2, N9).
10. **Redirect what isn't a page, or lock an editor out.** F5 never redirects a signed-in user who can edit posts, a request that isn't GET or HEAD, a feed, robots.txt, a sitemap, the REST API, the GraphQL endpoint, the admin, the login screen or a file.

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| Connect one frontend: address, secret, two routes, a test | yes |
| Preview: the WordPress Preview button opens the frontend, with a signed 15-minute link | yes, for post types shown in the REST API |
| Refresh: a signed call with the changed paths and tags when public content changes; retries; a log; "Refresh everything" and "Refresh a path" | yes |
| Redirects: recorded when a save changes a published page's own path, added by hand, imported from a CSV with WP-CLI; served as a list in the shape Next.js documents | yes, up to 5,000 |
| Send visitors of the WordPress address to the frontend | yes, when the owner switches it on |
| Example route handlers for the Next.js App Router, shown on our screen | yes |
| WP-CLI, Copy diagnostics, Site Health info | yes |

The plugin does the whole job for one site with one frontend, and all of it is free: no account, no card, nothing sent to us.

**Not doing (v1), and why:**
- **More than one frontend.** One address keeps the destination of every call obvious. A staging copy of the site connects to its own frontend.
- **Rewriting URLs in content, or changing permalinks to the frontend's address.** It changes what every other reader of the content gets (feeds, the REST API, other plugins). Frontends already map the WordPress address to their own; later, as a switch, from support requests.
- **Hiding theme screens, cleaning menu locations, block sets.** Not part of the three jobs (Must never 9).
- **A frontend other than a Next.js App Router app.** The contract in §9 is plain HTTP, so any frontend can implement it; v0.1 ships and tests examples for the App Router only.
- **Adding to the WPGraphQL schema.** A WPGraphQL site gets the post's id from the preview route and asks its own API for the draft.
- **A full rebuild through a build hook; per-post-type paths and tags on the screen; redirects for changed term addresses; importing the old slugs WordPress already stores; a constant in `wp-config.php` in place of the screen; `_embed` on the preview route; an email when calls keep failing:** each is small and waits for a support request. The filters in §9 cover the first needs.
- **Changes that don't save a post.** Stock and price changes made by an order, or a menu or a site title edited, send no call in v0.1; "Refresh everything" covers them by hand. The same goes for the child pages of a page whose slug changed: their addresses change without a save, so v0.1 refreshes and redirects the saved page only. "Refresh everything" refreshes the children, and their redirects are added by hand or with the WP-CLI import.

## 8. User flows and acceptance criteria

Each flow says where its code lives (namespace `Performant\HeadlessToolkit`, under `src/`; frontend examples under `examples/next-app-router/`), its empty and error states, and what it leaves out. Capability for every admin screen, admin route and action: `manage_options` (filter `perfheadless_capability`). v0.1 is done when every box is ticked.

**Build order.** Milestone 1: `Lifecycle`, both tables, the headless lab (§12), `Connection`, `Secret`, `ConnectionCheck`, `Rest`, the Connection tab and the status header's first lines (F1, part of F6). Milestone 2: refresh (F3) with the Activity tab and the example revalidate handler. Milestone 3: preview (F2) with the example draft handler. Milestone 4: redirects and visitors (F4, F5) with the Redirects tab and the example redirect lookup. Milestone 5: WP-CLI, Copy diagnostics, the multisite suite (F6). Each milestone adds its own status-header lines. Open question 1 touches milestones 2 to 4 (the examples); 2 touches milestone 2; 3 touches milestone 3; 4 touches milestone 4; 6 touches milestone 1 and holds nothing up, because the check before each call is built either way.

**Words used below.**
- *The frontend* is the one app at the saved address. *Connected* means an address and a secret are saved.
- A feature is *active* when the site is connected, the feature's switch is on, and permalinks are not Plain. Every hook of a feature that isn't active returns at once.
- A *path* is the path of a permalink with the home URL's own path taken off the front, starting with `/`, exactly as WordPress builds it. With a home URL of `https://cms.example.com/wp`, the permalink `https://cms.example.com/wp/blog/hello/` has the path `/blog/hello/`.
- A post type is *tracked* when WordPress calls it viewable (`is_post_type_viewable()`: its own types such as posts and pages when they are public, and any other type that is publicly queryable) **and** its `public` setting is true; attachments are never tracked. So pages are tracked, and a custom type that is publicly queryable but not public is not. The filter `perfheadless_post_types` receives the tracked type names and may remove some or add others. A *public post* is a post whose status is `publish` and whose type is tracked. A *public term* is a term of a public, publicly queryable taxonomy other than `post_format` (filter `perfheadless_taxonomies`).
- A *change* is a row of the changes table. A *change call* is one signed POST to the frontend's revalidate route. A change is *unsent* while its state is `queued`, `sending` or `waiting`.
- *The flush function* is PHP's `fastcgi_finish_request()`, which hands the response to the web server and lets the request go on working.
- *The status header* is the coloured line above the tabs (F6).

**F1 Connect the frontend.** Code: `Connection` (the address, the routes, the switches and their rules), `Secret` (the only class that reads the secret: it stores it and signs with it), `ConnectionCheck` (the test), the Connection tab of `Admin\Screen`. The tab has one form:

| Field | Stored as | Default | Rules |
| --- | --- | --- | --- |
| Frontend address | `frontend_url` | empty | see below |
| Secret | option `perfheadless_secret` | none | 32 to 128 characters, printable ASCII, no spaces. Write-only: once saved, the field is empty and the tab says "A secret is saved (set <date>)" with Replace |
| Revalidate route | `revalidate_route` | `/api/revalidate` | starts with `/`; letters, digits, `/`, `-`, `_`, `.` only; 100 characters at most |
| Preview route | `preview_route` | `/api/draft` | the same |
| "Open previews on the frontend" | `preview_on` | off | F2 |
| "Tell the frontend when content changes" | `refresh_on` | off | F3 |
| "Publish the redirect list" | `redirects_on` | off | F4 |
| "Send visitors of this WordPress address to the frontend" | `public_redirect_on` | off | F5 |

Under the switches, one line each says exactly what that switch sends or shows, and to whom (the wording of §13).

*The address* is accepted when all five hold, checked in this order, and refused with the message of the first that fails; a refusal stores nothing and makes no request:
1. It parses to a scheme and a host, with an optional port and an optional path, and has no user name, password, query or fragment; 200 characters at most. A trailing slash is removed. ("Enter an address like https://www.example.com".)
2. The scheme is `https`. `http` is accepted only when the host is this site's own host. ("Use an https address".)
3. It is not this site's home URL, compared without trailing slashes and with the host in lower case. ("This is the address of this WordPress site. Enter the address of the frontend.")
4. Our own address rule: the host does not point to a private or local address. An IP address written in the address is taken as it is; a name is looked up for all its IPv4 and IPv6 addresses (`Connection` takes a resolver; in production it is PHP's `dns_get_record()` for A and AAAA records). The address is refused when **any** of them is in one of these ranges ("<host> is a private or local address. The frontend must be on a public address."):

   | Range | What it is |
   | --- | --- |
   | `127.0.0.0/8`, `::1` | loopback |
   | `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16` | private |
   | `100.64.0.0/10` | shared address space |
   | `169.254.0.0/16`, `fe80::/10` | link-local (cloud metadata services live here) |
   | `fc00::/7` | IPv6 unique-local |
   | `0.0.0.0/8`, `::` | unspecified |
   | `224.0.0.0/4`, `ff00::/8` | multicast |
   | `::ffff:0:0/96` | an IPv4 address written as IPv6: judged by the IPv4 address inside |

   A name with no address is refused when the form is saved ("<host> could not be found."); before a call it counts as a connection error (F3, `retryable`). **The one exception:** when the address's host is the same as the home URL's host, compared in lower case, rule 4 is skipped, because that host is this site itself; rule 5 still limits its port. The lab's frontend relies on this exception and on nothing else.
5. WordPress's own check as well: `wp_http_validate_url()` returns the address joined with the revalidate route. Among other things it allows only the ports 80, 443 and 8080, unless host and port are the site's own. ("WordPress does not allow requests to <address>. For a frontend on your own machine, see the guide.")

Rules 4 and 5 run when the form is saved and again immediately before every call, with the name looked up afresh each time. Redirects are never followed, so no second address is ever contacted. The plugin never loosens either rule and has no filter for them. The guide says how to work with a frontend on a developer's own machine: give it the same host name as the WordPress site, and allow its port with WordPress's own filter `http_allowed_safe_ports` on the development site.

*The secret.* The owner pastes one, or presses "Generate", which fills the field with 64 hexadecimal characters made in the browser (`crypto.getRandomValues`), so the server never prints a secret. The field shows what was typed or generated until the form is saved or the page is left; after that it is never shown again. Without JavaScript the owner pastes one; the tab shows the command `openssl rand -hex 32`. A secret that breaks its rule is refused with "Use 32 to 128 characters, without spaces". The same value goes in the frontend's environment as `PERFORMANT_HEADLESS_SECRET`.

*Signing.* `Secret` signs every call to the frontend. The request has `Content-Type: application/json`, `User-Agent: PerformantHeadlessToolkit/<version>` and `X-Performant-Signature: t=<unix time>,v1=<hex>`, where `<hex>` is the HMAC-SHA256 of the string `<unix time>.<request body>` with the secret as the key, in lower-case hexadecimal. The frontend refuses a call whose signature doesn't match or whose time is more than 300 seconds from its own clock.

*Test connection.* A button on the tab (and `wp performant-headless test`). It makes two calls through CORE C7, each with a 10-second timeout, C7's own retries set to 0 and redirects not followed, and shows one line per call:

| Call | Answer | Line shown |
| --- | --- | --- |
| A signed `POST` to the revalidate route with the body `{"event":"test","paths":[],"tags":[],"sent":<unix time>}` | 2xx | "The frontend accepted a signed test call." |
| | 401, 403 | "The frontend refused the signature. Check that PERFORMANT_HEADLESS_SECRET on the frontend matches the secret saved here, and that both servers' clocks are right." |
| | 404, 405 | "No revalidate route at <address and route>. Add the route handler below, or correct the route." |
| | 301, 302, 303, 307, 308 | "The frontend answered with a redirect to <scheme and host of Location>. Save that address instead." |
| | timeout or a DNS, TLS or connection error | "The frontend didn't answer: <error>." |
| | anything else | "The frontend answered <code>." with the first 200 characters of the body |
| A plain `GET` to the preview route, with no token | 401 | "The preview route is there and asks for a token." |
| | 404, 405 | "No preview route at <address and route>. Add the route handler below, or correct the route." |
| | 2xx or 3xx | "The preview route answered without asking for a token. Make sure it checks the token before it switches draft mode on." |
| | anything else, or no answer | "The preview route answered <code>." or "The preview route didn't answer: <error>." |

Before each of the two calls the address is checked again (rules 4 and 5); when one fails, no request is made and the line is that rule's message. The test sends no content and changes no row. The POST's result updates the status header as a change call's would (F3's `kind`), but never the time of the last change sent.

*Frontend code.* Below the form, a closed "Frontend code" section shows the files of `examples/next-app-router/` in read-only text areas with a Copy button each: `app/api/revalidate/route.ts`, `app/api/draft/route.ts`, `lib/performant-headless.ts` (verify a signature, read a preview, read the redirect list) and `proxy.ts` (look a request's path up in the redirect list). They are text: WordPress never runs them, and they hold no secret (they read `PERFORMANT_HEADLESS_SECRET` and `WORDPRESS_URL` from the frontend's environment). The "Learn more" links on the screen come from the single map `Status::GUIDES`; a key with no guide yet shows no link.

*The first save needs both* an address and a secret: a save with no secret given and none stored is refused with the secret's message, so a site is never half connected. Later saves may leave the secret field empty to keep the saved one.

*Disconnect* deletes the secret and the address, switches the four features off, sets every unsent change to `cancelled` and clears the last call kept in `perfheadless_state`. Changes, redirects and the routes stay. It makes no request.

Out of scope: several frontends; setting the connection up from WP-CLI or `wp-config.php`.

- [ ] Given no connection, when the lab's frontend address and a 64-character secret are saved, then the tab says "A secret is saved", the four switches are off, and the secret is in no HTML and no REST response.
- [ ] Given the address `http://203.0.113.10`, `https://203.0.113.10/?x=1` or the site's own home URL, when the form is saved, then it is refused with the message of rule 2, 1 and 3 in that order, nothing is stored and no request is made.
- [ ] Given each of these addresses over `https` (none is the dev site's own host): `127.0.0.2`, `10.0.0.5`, `172.16.0.1`, `192.168.1.1`, `100.64.0.1`, `169.254.169.254`, `0.0.0.0`, `224.0.0.1`, `[::1]`, `[fe80::1]`, `[fc00::1]`, `[fd00::1]`, `[::]`, `[ff02::1]`, `[::ffff:10.0.0.5]`, a lab name that resolves to `10.0.0.5`, and a lab name that resolves to one public and one private address, then each is refused with rule 4's message, nothing is stored and no request is made; a lab name with no address is refused with "could not be found".
- [ ] Given the site's own host with a port that is neither the site's own nor 80, 443 or 8080 (the lab uses 3000), then it is refused with rule 5's message; given the lab's frontend address (the site's own host and port), it is accepted.
- [ ] Given a saved frontend whose name starts resolving to `10.0.0.5` afterwards, when a change is due or Test connection is pressed, then no request is made and the change is `failed` with `kind` `unsafe`.
- [ ] Given a secret of 31 characters, then the form is refused with "Use 32 to 128 characters, without spaces" and nothing is stored.
- [ ] Given the lab answers 200 to the POST and 401 to the GET, when Test connection is pressed with every switch off, then exactly two requests are made, both lines are the first of their group, and the POST's `X-Performant-Signature` verifies against its body with the saved secret.
- [ ] Given each other line of the test table from the lab, then that line is shown.
- [ ] Given a connected site with 2 waiting changes, when Disconnect is pressed, then the option `perfheadless_secret` is gone, `frontend_url` is empty, the four switches are off, both changes are `cancelled`, no request was made, and the status header is the grey empty state even when the last call had been refused and a `failed` change exists.
- [ ] Empty state (not connected): "Not connected yet. Enter your frontend's address and a shared secret. Nothing is sent until you switch a feature on."

**F2 Preview.** Code: `Preview\Token`, `Preview\Redirector`, `Preview\Route`; example `app/api/draft/route.ts`. Active when `preview_on` is on.

*From WordPress to the frontend.* WordPress builds and opens its preview address as it always does (the editor autosaves first). `Preview\Redirector` runs on `template_redirect` at priority 0 and acts only when all of these hold: the request is a preview (`is_preview()`) of a single post; the feature is active; the post's type is shown in the REST API (`show_in_rest`); the current user can `edit_post` it. It then makes a token and answers 302 to `<frontend address><preview route>?token=<token>`, with `Cache-Control: no-store` and `Referrer-Policy: no-referrer`. In every other case it does nothing, and WordPress answers as it would without the plugin.

*The token.* `<payload>.<signature>`, both base64url without padding. The payload is the JSON `{"v":1,"p":<post id>,"u":<user id>,"e":<expiry, unix time>}`; the expiry is 900 seconds after it is made (filter `perfheadless_preview_ttl`, 60 to 3,600). The signature is the HMAC-SHA256 of the payload string with a key only WordPress has: `hash_hmac( 'sha256', 'perfheadless-preview-' . get_current_blog_id(), wp_salt( 'auth' ) )`. The site's id is in the key, so on a multisite network a token made on one site doesn't verify on another. The shared secret is not used, so a frontend's environment can never make a token. Tokens are not stored. Each Preview makes a new one.

*From the frontend back to WordPress.* The frontend's draft handler calls `GET /preview?token=<token>` on WordPress. `Preview\Route` answers with the first line that applies:

| # | Condition | Answer |
| --- | --- | --- |
| 1 | the feature is not active | 404 `perfheadless_preview_off` |
| 2 | no token, a token that doesn't parse, or a signature that doesn't match | 401 `perfheadless_token_invalid` |
| 3 | the expiry has passed | 401 `perfheadless_token_expired` |
| 4 | the post no longer exists, is in the trash, or its type is no longer shown in the REST API | 404 `perfheadless_not_found` |
| 5 | the user no longer exists or can't `edit_post` the post | 403 `perfheadless_forbidden` |
| 6 | otherwise | 200 with the body below |

The 200 body is `{ "post": { … }, "path": "<path>", "expires": <the token's expiry> }`, with `Cache-Control: no-store` and `X-Robots-Tag: noindex`.
- `post` is the post exactly as WordPress's own REST controller for its type prepares it in the `view` context, built while the current user is set to the token's user (and set back afterwards). One difference: when that user has an autosave of the post that is newer than the post (`wp_get_post_autosave()`), its title, content and excerpt take the place of the post's, as WordPress's own preview does. Other fields (meta, the featured image, terms) are the saved post's.
- `path` is the post's path when it is published; otherwise the path it would have if published now (`get_sample_permalink()`).
- `_embed` and `_fields` are ignored in v0.1.

The example draft handler calls the route, and on a 200 keeps the token in an HTTP-only cookie that ends at `expires`, switches Draft Mode on, and redirects to `path` as WordPress returned it, never to anything from the query string. On any other answer it answers 401 and switches nothing on. The example page helper, when Draft Mode is on and the cookie is there, reads the post from the same route; when the token has expired it says "This preview link has expired. Press Preview again in WordPress." A WPGraphQL site takes `post.id` from the answer and asks its own API for the draft with its own credentials.

Out of scope: previews for post types not shown in the REST API (WordPress's own preview stays); signing a user in on the frontend; changing the Preview button or any link in the editor.

- [ ] Given previews are on and an editor previews draft 123 (title "Hello", slug `hello`, permalink structure `/%postname%/`), then the browser gets a 302 to `<frontend address>/api/draft?token=<t>`, and `<t>` verifies with payload `p` 123, `u` the editor's id and `e` 900 seconds ahead.
- [ ] Given that token, when `GET /preview?token=<t>` is requested logged out, then the answer is 200 with `post.id` 123, `post.status` `draft`, `post.title.rendered` "Hello" and `path` `/hello/`, with `Cache-Control: no-store`.
- [ ] Given a published post titled "Old" and the editor's newer autosave titled "New", when the editor previews it, then `post.title.rendered` is "New" in the preview answer and still "Old" at `/wp/v2/posts/<id>`.
- [ ] Given the test clock moved 901 seconds on, then the answer is 401 `perfheadless_token_expired`; given one character of the token changed, 401 `perfheadless_token_invalid`; given, on a multisite network, a token made on site A is sent to site B's route, 401 `perfheadless_token_invalid`.
- [ ] Given the editor is made a subscriber after the token was made, then the answer is 403 `perfheadless_forbidden`; given the post is deleted for good or moved to the trash instead, 404 `perfheadless_not_found`.
- [ ] Given previews are off, then a preview request shows WordPress's own preview and `GET /preview` answers 404 `perfheadless_preview_off` for a valid token.
- [ ] Given a logged-out visitor or a subscriber requests `/?p=123&preview=true`, then no redirect and no token are made, and WordPress answers as it does without the plugin.
- [ ] Given a draft of a post type with `show_in_rest` false, then WordPress's own preview is shown.
- [ ] Given each fix in P2's list as a lab case (a custom post type, a page with a parent, a draft with no title, a permalink structure without a trailing slash, the classic editor and the block editor), then the redirect is made and `path` is the path WordPress would give the post.

**F3 Refresh: tell the frontend what changed.** Code: `Changes\Watcher` (hooks to changes), `Changes\Resolver` (a post or term to its paths and tags), `Changes\Outbox` (the table), `Changes\Sender` (the call and what its answer means), `Changes\Dispatcher` (when to send), `Jobs` (`SendJob`); example `app/api/revalidate/route.ts`. Active when `refresh_on` is on.

*What is watched.* `Watcher` listens whenever the plugin is active and permalinks are not Plain, in memory only, and only for tracked post types and public taxonomies. It hands a changed path to F4 whether or not refresh is on; the rest of this flow happens only while refresh is active.

| Event | Reason stored | The object's path used |
| --- | --- | --- |
| a post's status becomes `publish` from anything else (`transition_post_status`), a scheduled post going live included | `publish` | the path after the save |
| a post that is `publish` before and after is saved (`post_updated`) | `update` | the path after the save, and the path before it when the two differ |
| a post's status leaves `publish` for anything else, the trash included | `unpublish` | the path before the change |
| a public post is deleted without passing through the trash | `delete` | the path before the deletion |
| a public term is edited or deleted (`edited_term`, `delete_term`) | `term` | the term's archive path after the edit, or before the deletion |

"The path before" is read on `pre_post_update`, `wp_trash_post` and `before_delete_post`, before WordPress changes the post. "The path after" is read on `shutdown`, at priority 5, when the request has finished changing the post and its terms; `Resolver` runs then too. A path that changes with no save of the post (only its terms were set, so no path before was read) is not noticed in v0.1. Revisions and autosaves are skipped. Terms added to or removed from a post in the same request are noted on `set_object_terms`. Nothing else is watched (§7).

*Paths and tags.* `Resolver` gives each change its lists, without duplicates, in this order:

| For | Paths (25 at most) | Tags (25 at most) |
| --- | --- | --- |
| a post | its own path or paths from the table above; `/`; the posts page's path when one is set and the type is `post`; the post type's archive path when the type has an archive; the archive path of each public term the post has after the save or lost in it (for a deletion, the terms it had), 20 terms at most, lowest term id first | `post-<id>`; `type-<post type>`; `term-<term id>` for the same terms |
| a term | its archive path | `term-<term id>`; `tax-<taxonomy>` |
| "Refresh a path" | the path the owner typed | none |
| "Refresh everything" | `/` | none; the call's `event` is `all` |

Ancestors of a term are not added; the `type-` tag covers lists the paths miss. The filter `perfheadless_change` may change or empty the lists; a change with no paths and no tags is not stored.

*Storing.* `Watcher` keeps the request's changes in memory, one per object, with the reason of the newest event. On `shutdown` at priority 5, `Outbox` writes them. First match:
1. A change with reason `all` exists in state `queued` or `waiting`: nothing is written (that call will refresh everything anyway).
2. An unsent change for the same object exists in state `queued` or `waiting` (for the redirect list's own change of F4, an unsent change with the reason `redirects`): the new paths and tags are merged into it (cut to 25 each) and its reason becomes the newest event's; its state, `attempts` and `next_try` stay. A change in state `sending` is never merged into: a new row is added.
3. Otherwise a row is added in state `queued`.

Then, if more than 500 changes are unsent, all of them are deleted and replaced by one `queued` change with reason `all`, path `/` and the detail "Replaced <n> waiting changes". "Refresh a path" and "Refresh everything" always add their own row, and "Refresh everything" also deletes every other unsent change.

*When it is sent.* `Dispatcher` runs on `shutdown` at priority 10. First match:

| # | The request | What happens |
| --- | --- | --- |
| 1 | wrote no change | nothing |
| 2 | has `WP_IMPORTING` set, or wrote more than 100 changes | `SendJob` is started; no call is made here |
| 3 | is WP-Cron or WP-CLI | `Sender` sends one batch here, 10-second timeout; `SendJob` is started if more remain |
| 4 | can use the flush function | the flush function is called, then `Sender` sends one batch, 3-second timeout; `SendJob` is started if more remain |
| 5 | otherwise | `SendJob` is started; no call is made here |

"Started" means handed to the job runner (CORE C5) to run as soon as it can. So an editor's save never waits for the frontend (Must never 2): the call is made after the response has gone, or in the job runner's own request.

*A batch.* `Sender` claims `queued` changes, and `waiting` changes whose `next_try` has passed, oldest first, for as long as the merged lists that will go in the body, counted after duplicates are removed, stay within 100 paths and 100 tags (one change at least), by setting them to `sending` in one UPDATE. It builds one body, `{"event":"change","paths":[…],"tags":[…],"sent":<unix time>}` (`event` is `all` when a claimed change has that reason, and then `paths` is `["/"]` and `tags` is empty), has `Secret` sign it (F1) and POSTs it to the revalidate route through CORE C7, with C7's own retries set to 0 and redirects not followed. Every change in the batch gets the same result. When there is nothing to claim, no call is made. A change left in `sending` for more than 2 minutes is treated as `queued` again.

| Answer | `kind` | The batch's changes | Next |
| --- | --- | --- | --- |
| 2xx | `ok` | `sent`, with the code and the milliseconds | Waiting changes get `next_try` now, and `SendJob` is started for them |
| 401, 403 | `refused` | `failed`: "The frontend refused the signature." | Fix: the secret and clock line of F1's test table. No automatic retry |
| 404, 405 | `no_route` | `failed`: "No revalidate route at <address and route>." | Fix: "Add the route handler from the Connection tab, or correct the route." No automatic retry |
| 301, 302, 303, 307, 308 | `redirected` | `failed`: "The frontend answered with a redirect to <scheme and host of Location>." | Fix: "Save that address on the Connection tab." The redirect is not followed. No automatic retry |
| the address fails rule 4 or rule 5 of F1 (checked before each call; no request is made) | `unsafe` | `failed`: that rule's message | No automatic retry |
| 408, 425, 429, 5xx, a timeout, a name that can't be looked up, or a DNS, TLS or connection error | `retryable` | `waiting`, with the code or the error | Retried after 1 minute, 5 minutes, 30 minutes and 2 hours (`attempts` counts the retries made, `next_try` holds the next one); when the fourth retry fails, `failed` with a Retry action |
| anything else | `other` | `failed`, with the code and the first 200 characters of the body | No automatic retry |

`SendJob` (CORE C5; one at a time) sends up to 5 batches or works 20 seconds, whichever comes first, then starts itself again at once when changes it could claim remain, or schedules itself for the earliest `next_try` when only waiting changes remain. Whenever unsent changes exist and `SendJob` is neither running nor scheduled (a request that sent in-request and died, for one), the next visit to our screen or the next change starts it. While permalinks are Plain, `SendJob` ends without sending and without scheduling itself, and unsent changes keep their state; once the structure is fixed, the next visit to our screen or the next change starts it again. It has nothing to cancel: switching `refresh_on` off, or Disconnect, sets every unsent change to `cancelled`. Saving the Connection form gives every waiting change `next_try` now and starts `SendJob`. Retry sets a `failed` change to `queued` with `attempts` 0.

*States of a change.*

| `state` | Shown as | When | Fix shown |
| --- | --- | --- | --- |
| `queued` | Waiting to send | written, not yet claimed | — |
| `sending` | Sending | claimed by a batch | — |
| `sent` | Sent, with the time and milliseconds | the call answered 2xx | — |
| `waiting` | Will retry at <time> | a `retryable` answer, and retries are left | the code or error |
| `failed` | Not sent | a `refused`, `no_route`, `redirected`, `unsafe` or `other` answer, or the fourth retry failed | the answer table's text, and Retry |
| `cancelled` | Cancelled | refresh was switched off, or the site was disconnected, while it was unsent | — |

*What the frontend does.* The example handler reads the raw body, verifies the signature and the time (401 otherwise), answers 400 to a body that isn't the JSON above, then calls `revalidatePath( path )` for each path and `revalidateTag( tag, { expire: 0 } )` for each tag; for `event` `all` it calls `revalidatePath( '/', 'layout' )`; for `event` `test` it calls nothing. It answers 200 with `{ "revalidated": true }`. A frontend that tags its fetches with the tags above refreshes by tag; one that doesn't refreshes by path.

Out of scope: per-post-type paths on the screen; a build hook; changes that don't save a post.

- [ ] Given refresh is off (the default), when a post is published, then no change is written and no request leaves the site.
- [ ] Given refresh is on, the front page shows the latest posts and the lab answers 200, when post 123 (`/hello/`, in category 5 at `/category/news/`) is published in a request that can use the flush function, then exactly one POST is made, after the flush function was called, with `paths` `["/hello/","/","/category/news/"]` and `tags` `["post-123","type-post","term-5"]`, a signature that verifies, and the change is `sent` with code 200.
- [ ] Given the same post's slug is changed to `hello-world` (the redirect list not published), then the POST's `paths` are `["/hello-world/","/hello/","/","/category/news/"]`, its `tags` are unchanged, and the change's reason is `update`.
- [ ] Given a draft is saved, a private post is published privately, or a post is published whose type is a custom (not built-in) type that is publicly queryable but not public, or public but not publicly queryable (so `is_post_type_viewable()` is false), then no change is written.
- [ ] Given a page is published (built-in `page`: public, not publicly queryable, and viewable by `is_post_type_viewable()`), then a change is written, as for a post.
- [ ] Given a page at `/about/` is published, then one change is sent with `paths` `["/about/","/"]` and `tags` `["post-<id>","type-page"]`.
- [ ] Given the lab refuses the connection, when a post is published, then the save's response is what it is with refresh off, the change is `waiting` with `attempts` 0 and `next_try` 60 seconds ahead; and when the lab then answers 200 at the first retry, the change is `sent` and the event log has both calls.
- [ ] Given the lab answers 500 to five calls in a row, then the change is `failed` after the fourth retry and has a Retry action; given 401, it is `failed` at once, with no retry, and the status header is red.
- [ ] Given the lab answers 307 with a `Location` on `10.0.0.1`, then the change is `failed` with the redirect text and exactly one request was made.
- [ ] Given a waiting change for post 123, when the post is saved twice more, then one change for it exists, and one POST carries it when the frontend answers again.
- [ ] Given 500 unsent changes and the lab refusing connections, when one more public post changes, then exactly one unsent change exists, with reason `all`, path `/` and the detail "Replaced 501 waiting changes"; and the next public change writes nothing.
- [ ] Given a request that can't use the flush function and is neither WP-Cron nor WP-CLI, when a post is published, then no POST is made in that request, `SendJob` is started, and the POST is made when the job runs.
- [ ] Given 30 posts in one category are published in one request, then one POST carries all 30 post paths, `/` and the category path (32 paths, 32 tags).
- [ ] Given category 5 is renamed, then one change with reason `term`, `paths` `["/category/news/"]` and `tags` `["term-5","tax-category"]` is sent.
- [ ] Given "Refresh everything" is pressed, then one POST with `event` `all`, `paths` `["/"]` and no tags is made, and the other unsent changes are gone.
- [ ] Empty state of the Activity tab: "No changes sent yet. Publish or update a page and it appears here." With refresh off: "Refresh is off. Switch on 'Tell the frontend when content changes' on the Connection tab."

**F4 Redirects.** Code: `Redirects\Store` (the table and its rules), `Redirects\Map` (the list as JSON), the Redirects tab; example `proxy.ts`. Redirects are recorded whenever the plugin is active on the site and permalinks are not Plain, connected or not; the list is served only while `redirects_on` is active.

A redirect has a *source* (a path), a *destination* (a path, or an `http` or `https` address on another site), and is permanent or temporary. A source is stored without its trailing slash, has no query and no fragment, is never `/`, and is compared exactly, letter case included. A destination is stored as given; a path keeps its trailing slash. For comparing, a destination path is read without its trailing slash.

*Recorded automatically* (origin `auto`, permanent), when a post that is public before and after a save has a different path (compared without trailing slashes). `Watcher` compares the path before with the path after on `shutdown` at priority 5 (F3), so a permalink structure with `%category%` gives the same result from both editors. `Store` then runs these in order, before `Outbox` writes the request's changes.
1. A redirect whose source is the new path is deleted (that address is live again).
2. Every redirect whose destination is the old path gets the new path as its destination (no chains).
3. A redirect from the old path to the new path is added, with the post's id, replacing any redirect with that source.

Deleting a post for good deletes the `auto` redirects that carry its id. Moving it to the trash changes nothing. Changes to drafts, and changed term addresses, record nothing.

*Added by hand* (origin `manual`), on the Redirects tab: source, destination, and "temporary" (off, so permanent). Refused with the reason when: the source doesn't start with `/`, is `/`, has a `?` or `#`, or is longer than 1,024 characters ("Enter a path like /old-page"); the destination is neither a path starting with one `/` nor an `http` or `https` address, or is longer than 2,000 characters; the source and the destination are the same path; a redirect with that source exists ("A redirect from this address already exists"); the cap is reached.

*The cap* is 5,000 redirects (filter `perfheadless_max_redirects`). At the cap no row is added: a hand-made one is refused; for an automatic one, steps 1 and 2 still run, step 3 still replaces a redirect that already has that source, and step 3 is skipped only when it would add a row to a table that is still at the cap after step 1. A skipped one is written to the event log with its two paths, and the status header says so.

*The list.* After any change to the table, and on activation when the table has rows, `Map` rebuilds the list in the same request and stores it: `{"version":"<hash>","count":<n>,"redirects":{"<source>":{"destination":"<destination>","permanent":true|false}}}`. `redirects` is the shape Next.js's redirect guide uses for a redirect map. `GET /redirects` returns the stored list to anyone while the feature is active, with an `ETag` of the version and `Cache-Control: public, max-age=60`; a matching `If-None-Match` gets 304; while the feature isn't active it answers 404 `perfheadless_redirects_off`. When the list changes while both the list and refresh are active, a change with the single tag `redirects` (no path, reason `redirects`) is stored and sent like any other, so a frontend that fetches the list with that tag gets the new one.

The example `proxy.ts` fetches the list with the tag `redirects`, removes one trailing slash from the request's path, looks it up, and answers 308 for a permanent redirect and 307 for a temporary one, as Next.js's guide does.

Out of scope: wildcards and patterns; child pages of a page whose path changed (§7); redirects for term addresses; reading the old slugs WordPress stores; an import on the screen (WP-CLI has one, F6).

- [ ] Given public post 123 at `/hello/`, when its slug becomes `hello-world`, then one redirect exists: source `/hello`, destination `/hello-world/`, permanent, origin `auto`; and the list has `"/hello":{"destination":"/hello-world/","permanent":true}`.
- [ ] Given that, when the slug becomes `hello-there`, then `/hello` and `/hello-world` both have the destination `/hello-there/`.
- [ ] Given that, when the slug becomes `hello` again, then no redirect has the source `/hello`, and `/hello-world` and `/hello-there` both have the destination `/hello/`.
- [ ] Given a draft's slug changes, or a public post is saved with the same path, then the table doesn't change.
- [ ] Given `/old-page` to `/new-page/` is added by hand with "temporary" ticked, then the list has `"/old-page":{"destination":"/new-page/","permanent":false}`; adding the same source again is refused with 409 `perfheadless_redirect_exists`.
- [ ] Given the sources `old`, `/`, `/a?b=1` or the destination `//evil.example`, then each is refused with 400 and its reason.
- [ ] Given the list is not published (the default), then `GET /redirects` answers 404; given it is, 200 with an `ETag`, and 304 when that `ETag` is sent back.
- [ ] Given 5,000 redirects, when a post's path changes, then no redirect is added, the event log has the two paths, and the status header is amber with the cap text.
- [ ] Given post 123 is deleted for good, then no `auto` redirect with its id remains and manual redirects are untouched.
- [ ] Empty state: "No redirects yet. One is added when you change a published page's address, or add your own."

**F5 Send visitors to the frontend.** Code: `PublicRedirect`. Active when `public_redirect_on` is on. It runs on `template_redirect` at priority 1, after F2, reads only the autoloaded settings, and answers `302` (filter `perfheadless_public_redirect_status`: 301, 302, 307 or 308) to the frontend address plus the request's path (the home URL's own path removed) and query string. It does nothing, in this order, when:
1. the feature isn't active;
2. the request's method isn't GET or HEAD;
3. the current user can `edit_posts`;
4. the request is a feed, robots.txt, the favicon, a sitemap (the `sitemap` query variable is set), a trackback or an embed;
5. the request's path is under WordPress's content, includes or admin directory (a missing file there gets WordPress's own "not found" answer);
6. the frontend's host and port are this site's, its address has a path, and the request's full path (the home URL's own path included) is that path or starts with it followed by `/` (no loop);
7. the filter `perfheadless_public_redirect` returns false for the request.

Requests that never reach `template_redirect` are never touched: the REST API, the GraphQL endpoint, the admin, the login screen, WP-Cron, and files the web server serves (Must never 10).

- [ ] Given the switch is off (the default), then a logged-out request for `/hello/` gets the theme's page as without the plugin, with +0 queries of ours.
- [ ] Given it is on, when a logged-out visitor requests `/hello/?utm=1`, then the answer is 302 to `<frontend address>/hello/?utm=1`, with 0 queries of ours.
- [ ] Given WordPress lives at `/cms`, then `/cms/hello/` goes to `<frontend address>/hello/`.
- [ ] Given a signed-in editor, then no redirect is made; given a signed-in subscriber, it is.
- [ ] Given `/feed/`, `/robots.txt`, `/wp-sitemap.xml`, `/wp-json/wp/v2/posts`, `/wp-login.php`, `/wp-admin/`, `/wp-content/uploads/missing.pdf`, or a POST to `/`, then none is redirected.
- [ ] Given the filter `perfheadless_public_redirect` returns false for `/landing/`, then that request is not redirected and others are.

**F6 Screen, WP-CLI, status.** Code: `Admin\Screen` (CORE C3), `Rest`, `Status`, `Cli`. Tools → Headless Toolkit, one screen, rendered by the server. Every action on it (saving the form, Test connection, Disconnect, the refresh and retry buttons, adding and deleting a redirect, Keep data) is a plain form post with a WordPress nonce, handled by `Admin\Screen`, which calls the same code as the matching REST route and then shows the tab again with the result. So the screen works without JavaScript; script adds only Generate, the Copy buttons and opening a row's lists. It opens on the Connection tab until the site is connected, then on Activity.
- **Status header** (`Status`), above the tabs: the first matching line, top to bottom. "The last call" is the last change call or test call, kept in `perfheadless_state`.

| Colour | Condition | Text | Cleared when |
| --- | --- | --- | --- |
| red | a table could not be created (not shown when the network was cleaned, §14) | "The plugin's tables could not be created: <database error>" | creation succeeds (tried again on each visit to the screen) |
| red | connected, and permalinks are Plain | "Permalinks are set to Plain, so page addresses can't be worked out. Previews, refreshes and redirects are paused. Choose another structure in Settings → Permalinks." | the structure changes (read live) |
| red | connected, and the last call's `kind` is `refused` | "The frontend refused the signature." + the fix | a newer call has another `kind` (a 2xx included), or the Connection form is saved, which clears the last call |
| red | connected, and the last call's `kind` is `no_route`, `redirected` or `unsafe` | that line's text and fix from F3 | the same |
| amber | connected, and changes in state `failed` exist | "<n> changes could not be sent to the frontend." with a link to the filtered Activity tab and, while refresh is active, "Retry all" | none is `failed` (retried, or removed after 30 days) |
| amber | connected, and changes in state `waiting` exist | "The frontend isn't answering (<code or error>). <n> changes are waiting; next try at <time>." | none is `waiting` |
| amber | the redirect cap is reached | "5,000 redirects is the limit. New ones are not being added." + the fix (delete some, or raise it with the `perfheadless_max_redirects` filter) | the count is under the cap |
| green | connected, and at least one switch is on | "Connected to <frontend host>. Last change sent <date>." or, with none sent, "Connected to <frontend host>. No changes sent yet." | — |
| grey | connected, every switch off | "Connected to <frontend host>. Nothing is switched on yet." | — |
| grey | otherwise | the F1 empty state | — |

- **Activity tab:** the changes, newest first, 50 a page: When, What (the reason, and the post's or term's title read on the page, or the path for a hand-made refresh), Paths and Tags (counts; the lists on expand), State (the F3 states table), Answer (code and milliseconds, or the error). Filter by state. Row action, while refresh is active: Retry on a `failed` change. Buttons, shown while refresh is active: "Refresh everything", "Refresh a path" (a path field and a button), "Retry all". A hand-made path starts with `/`, has no `?`, `#` or white space, and is 1,024 characters at most; a hand-made tag (WP-CLI and REST only) is 1 to 256 characters with no white space. A hand-made refresh is sent alone, in the request that asked for it (10-second timeout), and its result is shown at once.
- **Redirects tab:** the redirects, newest first, 50 a page: Source, Destination, Kind (Permanent, Temporary), Origin (Automatic, By hand), Added. Search matches part of the source. Row action: Delete. The add form of F4. The list's address, when it is published.
- **Connection tab:** F1.
- **Foot of the screen, every tab:** "Keep data when the plugin is deleted" (off), and Copy diagnostics (CORE C8), also in Site Health → Info: connected or not (never the frontend's address or the secret), the four switches, the permalink structure, whether the flush function is there, counts of changes by state, the last call's `kind`, code and time, the redirect count. The log lines C8 includes carry the time, kind, code and result only, never a path, a tag or a token.

WP-CLI (a person at the shell counts as the owner for Must never 5):
- `wp performant-headless status`: the connection (the frontend's host), the switches, counts of changes by state, the last call.
- `wp performant-headless test`: F1's test; prints the two lines.
- `wp performant-headless refresh [<path>…] [--tag=<tag>…] [--all]`: stores one change (25 paths and 25 tags at most; more is refused, never cut) and sends it in the CLI process.
- `wp performant-headless list [--state=<state>] [--format=table|json|csv]`; columns `id`, `created`, `reason`, `object`, `paths`, `tags`, `state`, `code`, `attempts`, `sent` (`paths` and `tags` are the lists joined with a space).
- `wp performant-headless retry`: sets `failed` and `waiting` changes to `queued` and sends batches until none is left or one fails.
- `wp performant-headless redirects list [--format=table|json|csv]` (columns `id`, `source`, `destination`, `permanent`, `origin`, `created`), `redirects add <source> <destination> [--temporary]`, `redirects delete <source>`, and `redirects import <file> [--dry-run]`: a CSV with the header `source,destination,permanent` (`permanent` optional, `1` or `0`, default `1`), each row checked by F4's rules, a source that already exists skipped; it prints how many were added and each skipped row with its line number and reason, and rebuilds the list once at the end.
- `wp performant-headless cleanup --network` removes the plugin's data from every site of a network, 100 sites at a time (§14).
- Exit codes: 0 when the command finished (`list` and `status` always; `redirects import` with skipped rows; `refresh` and `retry` when every call answered 2xx; `test` when both lines are the first of their group); 1 when a call failed or was left waiting, the site isn't connected, refresh is off for `refresh` or `retry`, a file can't be read, or a table is missing; 2 for a value we check and refuse (a path or tag that breaks F6's rules, `refresh` with nothing to refresh or with more than 25 paths or 25 tags, an unknown `--state` or `--format`, a file that doesn't exist, a redirect that breaks F4's rules in `add`). WP-CLI's own argument errors exit 1 before our code runs.

- [ ] Given a subscriber or a logged-out request, then the screen and every REST route except `GET /preview` and `GET /redirects` answer 403 or 401.
- [ ] Given each line of the status-header table, then the header shows that colour and text, and the higher line wins when two apply.
- [ ] Given 5,000 changes and 5,000 redirects, then both tabs render within §10 and paginate at 50.
- [ ] Given `wp performant-headless list --state=failed --format=csv`, then the output is valid CSV with the ten columns and exactly the `failed` changes.
- [ ] Given a CSV of 3 rows whose second has the source `old`, when `redirects import` runs, then 2 redirects are added, line 3 of the file is printed with its reason, and the exit code is 0.
- [ ] Given a connected site and the lab answering 404, when `wp performant-headless refresh /hello/` runs, then the change is `failed` and the exit code is 1; given `refresh hello`, nothing is stored and the exit code is 2.

## 9. Design

- **Components** (25, one job each; CORE excluded): `Connection` (the address, routes and switches: rules, storage, "active"), `Secret` (the only class that reads the secret: store, replace, delete, sign), `ConnectionCheck` (the two test calls and their lines), `Preview\Token` (make and verify), `Preview\Redirector` (the handoff on `template_redirect`), `Preview\Route` (the preview answer), `Changes\Watcher` (hooks to changes and path changes), `Changes\Resolver` (paths and tags), `Changes\Outbox` (the table: add, merge, collapse, claim, states), `Changes\Sender` (one batch: body, call, answer to states), `Changes\Dispatcher` (when to send), `Redirects\Store` (the table and its rules), `Redirects\Map` (build, store and serve the list), `PublicRedirect` (F5), `Jobs` (the job definitions on CORE C5: `SendJob` and the daily `CleanupJob`), `Admin\Screen` (the menu, the header, the tab switch and the nonce check), `Admin\ConnectionTab` (the Connection tab's form), `Admin\ActivityTab` (the Activity tab: list, buttons, Retry), `Admin\RedirectsTab` (the Redirects tab: list, search, add, delete), `Admin\Foot` (the foot of every tab: Keep data and the diagnostics text area), `Diagnostics` (the facts behind the diagnostics block and Site Health; `Status` hands them on), `Rest` (the routes), `Status` (the status header, the guide links, Site Health info, the diagnostics block's content), `Cli`, `Lifecycle` (activation, migrations, per-site tables, uninstall, the privacy-policy text).
- **The frontend examples** (`examples/next-app-router/`): four files of TypeScript and their tests. They are not components: WordPress never loads them. They are meant to ship in the plugin so the Connection tab can show them; until that section is built they stay out of the release zip (`.distignore`), because the WordPress.org readiness check refuses an `examples/` folder in it.
- **CORE:** C1, C2, C3, C4, C5, C6, C7, C8, C12, C13. How CORE reaches this repo is settled when the repo is created. It is our own code under this plugin's namespace; there is no third-party runtime library.
- **The contract with a frontend,** all of it plain HTTP, so any frontend can implement it:

| Direction | Call | Carries | Expected |
| --- | --- | --- | --- |
| WordPress to frontend | `POST <address><revalidate route>` | the signature header; `{"event":"change"\|"all"\|"test","paths":[…],"tags":[…],"sent":<unix time>}` | 2xx when accepted; 401 for a bad signature |
| Browser to frontend | `GET <address><preview route>?token=<token>` | the token | the frontend calls the next line, then redirects to `path` |
| Frontend to WordPress | `GET <site>/wp-json/performant-headless/v1/preview?token=<token>` | the token | F2's table |
| Frontend to WordPress | `GET <site>/wp-json/performant-headless/v1/redirects` | nothing | F4's list |
| Browser to frontend | `302` from F5 | the same path and query | — |

- **Tables.** `{prefix}perfheadless_changes`, cap 5,000 rows (`perfheadless_max_rows`): the daily `CleanupJob` deletes `sent`, `failed` and `cancelled` rows older than 30 days. A request that wrote a change counts the table once afterwards and, past the cap, deletes the oldest `sent`, `cancelled` and `failed` rows down to it. Unsent rows are bounded by F3's 500 rule, so the cap always holds.

| Column | Type | Values |
| --- | --- | --- |
| `id` | BIGINT UNSIGNED, primary key | |
| `created` | DATETIME (UTC) | |
| `reason` | VARCHAR(10) | `publish`, `update`, `unpublish`, `delete`, `term`, `redirects`, `manual`, `all` |
| `object_type` | VARCHAR(4) | `post`, `term`, `none` |
| `object_id` | BIGINT UNSIGNED | 0 for `none` |
| `paths`, `tags` | TEXT | a JSON array each, 25 entries at most |
| `state` | VARCHAR(10) | `queued`, `sending`, `sent`, `waiting`, `failed`, `cancelled` |
| `claimed` | DATETIME, null | when it was set to `sending` |
| `attempts` | TINYINT | retries made, 0 to 4 |
| `next_try` | DATETIME, null | |
| `code` | SMALLINT, null | the last answer's code |
| `kind` | VARCHAR(10), null | `ok`, `refused`, `no_route`, `redirected`, `unsafe`, `retryable`, `other` |
| `detail` | VARCHAR(255), null | the last error or body excerpt, or the "Replaced" text |
| `ms` | INT UNSIGNED, null | |
| `sent` | DATETIME, null | |

Indexes: (`state`, `next_try`), (`object_type`, `object_id`, `state`), (`created`).

`{prefix}perfheadless_redirects`, cap 5,000 rows (`perfheadless_max_redirects`):

| Column | Type | Values |
| --- | --- | --- |
| `id` | BIGINT UNSIGNED, primary key | |
| `source_hash` | CHAR(32), unique | MD5 of the source |
| `source` | TEXT | F4 |
| `destination` | TEXT | F4 |
| `destination_hash` | CHAR(32) | MD5 of the destination path without its trailing slash; of the whole address for another site |
| `permanent` | TINYINT(1) | 1, 0 |
| `origin` | VARCHAR(6) | `auto`, `manual` |
| `object_id` | BIGINT UNSIGNED | the post for `auto`; 0 for `manual` |
| `created` | DATETIME (UTC) | |

Indexes: (`destination_hash`), (`object_id`), (`created`).

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| The address, the two routes, the four switches, and `has_secret` (so "connected" costs no query) | option `perfheadless_settings` (autoload on; one array) | as F1 | yes |
| The secret | option `perfheadless_secret` (autoload off) | none | yes, always, even with "Keep data" |
| Schema version | option `perfheadless_db_version` (autoload on; CORE C12) | set on activation | yes |
| Run state: the last call's `kind`, code, error and time (change calls and the test's POST); the time of the last 2xx change call ("Last change sent"); when the secret was set; the last table error | option `perfheadless_state` (autoload off, one JSON object) | empty | yes |
| The redirect list as JSON, and its version | options `perfheadless_redirect_map`, `perfheadless_redirect_version` (autoload off) | an empty list | yes |
| Changes | table `{prefix}perfheadless_changes` | empty | yes unless "Keep data" |
| Redirects | table `{prefix}perfheadless_redirects` | empty | yes unless "Keep data" |
| Job progress and `SendJob`'s schedule | CORE C5 | none | yes |
| Event log | CORE C6, 30 days, cap 1,000, in table `{prefix}perfheadless_log` (`id`, `created` UTC, `type` VARCHAR(20), `level` VARCHAR(10), `message` VARCHAR(255), `data` TEXT as a JSON object; index (`created`)) | empty | yes unless "Keep data" |
| Keep data on uninstall | option `perfheadless_keep_data` (autoload off) | off | yes |
| Network cleaned (multisite only) | network option `perfheadless_cleaned` | not set | yes |

There are no transients and no stored tokens.

- **REST**, under `performant-headless/v1`. Admin routes need `manage_options` and the REST nonce; errors use CORE C4's shape. The tabs are rendered by the server, and the screen's own buttons are form posts (F6); the admin routes below do the same actions for scripts and other tools, with the same checks and the same code. 409 codes: `perfheadless_not_connected`, `perfheadless_refresh_off`, `perfheadless_redirect_exists`, `perfheadless_redirect_cap`.

| Method and path | Who | Does | Refuses with |
| --- | --- | --- | --- |
| `GET /preview?token=` | anyone holding a valid token | F2 | F2's table |
| `GET /redirects` | anyone, while the list is published | F4's list, with `ETag` | 404 when not; 304 when unchanged |
| `POST /connection` (`frontend_url`, `secret`, the routes, the switches) | admin | saves the form; a missing `secret` keeps the saved one, and is refused when none is saved | 400 with the field and F1's message; a switch can't be on without an address and a secret (400) |
| `DELETE /connection` | admin | Disconnect | — |
| `POST /connection/test` | admin | F1's test, in this request; returns the two lines | 409 not connected |
| `POST /changes` (`paths`, `tags`, or `all: true`) | admin | a hand-made refresh, sent in this request; returns the change | 400 for a path or tag that breaks F6's rules (`perfheadless_bad_path`, `perfheadless_bad_tag`), nothing to refresh, or more than 25 paths or 25 tags (`perfheadless_too_many`); 409 not connected, 409 refresh off |
| `POST /changes/retry` (`ids`, or `failed: true`) | admin | sets those `failed` changes to `queued` and starts `SendJob` | 409 not connected, 409 refresh off |
| `POST /redirects` (`source`, `destination`, `temporary`) | admin | adds a redirect | 400 with the reason; 409 exists; 409 cap |
| `DELETE /redirects/<id>` | admin | deletes it | 404 |
| `GET /status` | admin | the status header and the counts by state | — |
| `POST /settings` (`keep_data`) | admin | the Keep data box | — |

No route ever returns the secret; `POST /connection` answers with the settings and `has_secret` only.

- **Hooks for developers** (public API, STANDARDS N7). Filters: `perfheadless_capability`; `perfheadless_post_types`, `perfheadless_taxonomies` (what is watched); `perfheadless_change( array $lists, string $reason, WP_Post|WP_Term|null $object )` (`$lists` has `paths` and `tags`); `perfheadless_preview_ttl`; `perfheadless_preview_response( array $body, WP_Post $post )` (it may add fields; it can't be used to answer without a valid token); `perfheadless_public_redirect( bool $redirect )`; `perfheadless_public_redirect_status`; `perfheadless_max_rows`; `perfheadless_max_redirects`. Action: `perfheadless_change_sent( array $change_ids, int $code, string $kind )`, after each batch. No filter changes where calls go or loosens the address check.
- **Admin UI.** One submenu, Tools → Headless Toolkit (STANDARDS N2). Empty, loading and error states are in each flow of §8. No dashboard widget, no admin-bar item, no notice outside the screen, nothing added to the editor or the posts list.
- **Component → flows map.**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Connection.php`, `src/Secret.php`, `src/ConnectionCheck.php` | F1, F3 (signing) | administrator |
| `src/Preview/*` | F2 | administrator, editor, author (previewing); subscriber and logged-out visitor (refused) |
| `src/Changes/Watcher.php`, `Resolver.php`, `Outbox.php` | F3, F4 (path changes) | administrator, editor, author (publishing) |
| `src/Changes/Sender.php`, `Dispatcher.php` | F3, F6 (hand-made refresh, Retry) | administrator, editor (publishing) |
| `src/Redirects/*` | F4 | administrator, editor (changing a slug), logged-out visitor (the list) |
| `src/PublicRedirect.php` | F5 | logged-out visitor, subscriber, editor |
| `src/Jobs/*` | F3, §14 (clean-up) | administrator |
| `src/Admin/Screen.php`, `src/Admin/ActivityTab.php`, `src/Admin/RedirectsTab.php` | F6, and the tabs of F1, F3, F4 | administrator, subscriber (refused) |
| `src/Rest.php` | F1 to F4, F6 | administrator; subscriber and logged-out (refused, the two public routes apart) |
| `src/Status.php` | F6, F1, F3, F4 (the header conditions) | administrator |
| `src/Cli.php` | F6 | shell user |
| `src/Lifecycle.php` | §14 | administrator, network administrator |
| `examples/next-app-router/*` | F1 (shown), F2, F3, F4 (the contract) | developer |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page (active vs inactive), every switch at its default | +0 queries, and no script, style or markup of ours (PR gate); time recorded, judged nightly | QUALITY.md §5, and the org pain suite's front-end check |
| A visitor's request redirected by F5 | 0 queries of ours; no HTTP request | a test on that request |
| A preview request handed to the frontend | 0 queries of ours beyond WordPress's own capability check; no HTTP request | a test on that request |
| `GET /preview` | no table of ours read; no HTTP request | a test on that request |
| Saving a public post with refresh on (the request where the product does its job) | during the save: nothing but memory. On `shutdown`: when the post's path changed, 8 queries of ours or fewer (the redirect rows and the list); 3 queries of ours or fewer per changed object (find an unsent change, write, count the unsent) and one count of the table per request; then, after the flush function, one POST with a 3-second timeout, 3 queries on the changes table (read the candidates, claim them, record the result) with one more when waiting changes exist (their `next_try`), and one write of `perfheadless_state`. CORE's own log and job rows are not counted. Queries WordPress makes inside its own functions are not counted | a test on the save request, using the perf mu-plugin's per-caller query count and a spy on the flush function |
| `SendJob` | 5 batches or 20 seconds; one POST of up to 100 paths and 100 tags per batch, 10-second timeout | job runner test with the lab |
| Idle | nothing is scheduled except the daily `CleanupJob`; `SendJob` exists only while changes are unsent | job runner test |
| `GET /redirects` at 5,000 redirects | 2 queries of ours (the stored list and its version); the body is the stored JSON, not built in the request; under 100 ms server time (nightly) | product fixture |
| Rebuilding the list at 5,000 redirects | 3 queries of ours (read the rows, write the list and its version); under 200 ms (nightly) | product fixture |
| Our screen, 5,000 changes and 5,000 redirects | 8 queries of ours or fewer per tab; under 300 ms server time (nightly) | product fixture `tests/fixtures/headless`, which seeds both tables directly |
| Autoloaded options | the two autoloaded values together under 800 bytes with every field at its longest | autoload test (STANDARDS §4.3) |

## 11. Compatibility

- Versions: the `PRODUCTION_PROFILE.md` floors and matrix (WordPress oldest-supported, most-common, newest).
- Frontend: the examples are written for the Next.js App Router as documented on 2026-12-19 (§16): `await draftMode()`, `revalidatePath( path )`, `revalidateTag( tag, { expire: 0 } )`, `proxy.ts`. The lowest Next.js version they run on is open question 1.
- Runs alongside the factory conflict set, plus: WPGraphQL (its endpoint is never redirected; nothing is added to its schema); Yoast SEO (paths come from WordPress's permalinks, so an SEO plugin changes nothing); LiteSpeed Cache with page caching on (tested: a signed-in editor's preview is still handed over and F5's redirect is still made; the two public routes may be cached as their own headers allow); Classic Editor (preview from the classic editor). A plugin that closes the REST API to logged-out requests also closes the two public routes; the readme's FAQ says to allow the `performant-headless/v1` namespace.
- Multisite: supported. Each site has its own connection, tables and switches. Tables for a new site are created on `wp_initialize_site` and removed on `wp_uninitialize_site`; for a site that existed before network activation, `Lifecycle` creates them the first time our screen is opened, one of our WP-CLI commands runs, or one of our hooks has something to write on that site with no `perfheadless_db_version` (never on a front-end page load). No network screen in v0.1.
- Editors: block and classic; nothing is added to either. Preview works from both because WordPress's own preview request is what gets handed over.
- Themes and builders: none is needed. The theme is still what a signed-in editor sees at the WordPress address.
- WooCommerce: products are a tracked post type, so a product saved in the editor sends its paths and tags like a post. Stock and price changes made by orders are out of scope (§7).

## 12. Tests that prove it

**The headless lab.** The sandbox has no network and no Next.js server, so a dev-only mu-plugin provides: a frontend address on the dev site's own host (`<dev site>/lab-frontend`, which F1's rules accept); recorded answers for its two routes through `pre_http_request` (200, 204, 401, 403, 404, 307 with a `Location` on `10.0.0.1`, 429 then 200, 500, a timeout, a refused connection, a 600 KB body); a stand-in draft page at `/lab-frontend/api/draft` that calls `GET /preview` with the token it was given and prints the answer, for Playwright; a log of every request the site and the browser make; a clock the tests can move (used by `Preview\Token`, `Outbox` and `Secret`); a resolver the tests can set (names that resolve to a public address, to `10.0.0.5`, to one public and one private address, to nothing, and one that changes between two lookups); and a switch that makes the flush function look present or absent to `Dispatcher`. The product fixture `tests/fixtures/headless` creates 12 posts in 2 categories, a page with a child page, a custom post type with an archive, one without REST support, one that is publicly queryable but not public, and, for the large runs, 5,000 changes and 5,000 redirects. The examples are tested with Node's own test runner and no network: `tests/fixtures/signatures.json` holds bodies, times, a test secret and their signatures, and the same file is asserted by PHPUnit (`SecretTest`) and by the examples' test, so both sides agree on the format. A live frontend is never called from CI (QUALITY.md §4); a real Next.js app running the examples is checked by hand before each release (QUALITY.md §7).

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, F3 | PHPUnit `Changes/WatcherTest`, `ResolverTest`, `OutboxTest`, `SenderTest`, `DispatcherTest`; Playwright `refresh.spec` | every F3 criterion; each line of the watch, storing, dispatch and answer tables |
| P2, F2 | PHPUnit `Preview/TokenTest`, `RouteTest`; Playwright `preview.spec` (block and classic editors) | every F2 criterion, the P2 cases included |
| P3 | Node `examples/next-app-router/*.test.ts`; PHPUnit `SecretTest` | the shared signature fixture passes on both sides; the examples import nothing but Next.js and Node |
| P4, Must never 7 | PHPUnit `Changes/SenderTest`; Playwright `activity.spec` | every answer in the lab leaves a row with its state, code and fix; nothing is sent without a row |
| P5 | the matrix (QUALITY.md §6) | the suite passes on the newest WordPress |
| P6, Must never 10, F5 | PHPUnit `PublicRedirectTest`; Playwright `visitors.spec` | every F5 criterion; a request for a file under `wp-content` is never answered by our code |
| P7, F4 | PHPUnit `Redirects/StoreTest`, `MapTest`; Playwright `redirects.spec` | every F4 criterion; no chain and no loop after any sequence of three slug changes |
| P8, Must never 3 | PHPUnit `SecretTest`; Playwright `secret.spec`; the request log | the secret is in no HTML, REST response, log line, diagnostics block, CLI output, request header or body, in any suite |
| Must never 1 | PHPUnit `Preview/RouteTest`; Playwright `permissions.spec` | every line of F2's answer table; no other route of ours returns a draft's title or content |
| Must never 2 | PHPUnit `Changes/DispatcherTest` (a spy on the flush function); Playwright `refresh.spec` with the lab timing out | no POST before the flush call; with no flush function, no POST in the request; the save's response is the same with the frontend down |
| Must never 4 | PHPUnit `ConnectionTest`, `Changes/SenderTest` (one case per range of F1 rule 4, the IPv4-in-IPv6 form, a name resolving to a private address, a name with one public and one private address, a name that turns private after it was saved, the own-host exception, other ports) | each is refused at save and before a call with no request made; the own host passes rule 4 and still meets rule 5; a redirect is never followed; a 600 KB answer is read to 8 KB |
| Must never 5 | the request log; Playwright `fresh-install.spec` | activation, a post published, and a visit to every tab make no outbound request; only the frontend's host appears in any suite |
| Must never 6 | PHPUnit `Changes/WatcherTest` | drafts, private posts and non-public types write no change; no call names their path |
| Must never 8 | large fixture, nightly | the caps hold; 501 unsent changes become one |
| Must never 9 | the org pain suite (`tests/e2e/org/`) | one submenu, no notices, nothing outside our screen; post content read through the REST API is byte-for-byte the same with the plugin active |
| F1 | PHPUnit `ConnectionTest`, `ConnectionCheckTest`; Playwright `connect.spec` | every F1 criterion and each line of the test table |
| F6 | Playwright `screen.spec`, `permissions.spec`; PHPUnit `StatusTest`, `RestTest`, `CliTest` | the status-header table; 400, 401, 403 and 409 answers; exit codes |
| §14 | upgrade and uninstall suites (CORE C12, C14); PHPUnit multisite group | the leftover scan is empty after uninstall; the secret is gone even with "Keep data"; a new site gets its tables and a deleted site leaves nothing |

Edge cases to test, each with its expected result: WordPress in a subdirectory (paths have the home path removed; F5 maps `/cms/x/` to `/x/`); a frontend address with a path (routes and F5's target are built under it; change paths don't include it); a static front page (its path is `/`); a post with 30 categories (20 term paths and tags are sent, lowest ids first); a page whose parent changes (its path changes, so the old path is sent and a redirect is added); a parent page whose slug changes (the parent gets its refresh and its redirect; its child pages get neither, the limit §7 states); a `%category%` permalink structure and a post moved to another category, from the block editor and from the classic editor (both send the old and the new path and add one redirect); a permalink structure with dates (the same); a slug with non-ASCII characters (stored and sent percent-encoded as WordPress builds it); Plain permalinks (the features are paused, the header is red, nothing is written or sent); a post scheduled for later that goes live in WP-Cron (the call is made in that request); 150 posts published in one request (no call in the request, `SendJob` sends them in batches); a secret replaced while changes are waiting (they are sent with the new one at once); two saves of the same post within one second (two calls when both can send, or one merged change when the first is still `queued` or `waiting`); the server's clock 10 minutes off (the frontend answers 401, the fix names the clocks); the job runner on Action Scheduler and on plain WP-Cron (the same results).

## 13. Privacy, security and outside connections

Every connection below exists because the owner saved a frontend and switched that feature on, except the test call, which the owner starts by pressing Test connection on a connected site, whatever the switches (STANDARDS N4). Each is listed in the readme's "External services" section with what is sent. The only outside host is the frontend the owner named.

- **Calls the site makes to the frontend** (all through CORE C7, which logs each to the event log: the frontend's host, the code and the milliseconds; never the body, the signature or a token):

| Call | Started by | What is sent | The secret | Answers and retries |
| --- | --- | --- | --- | --- |
| The change call: `POST` to the revalidate route | a public post or term changing while "Tell the frontend when content changes" is on; "Refresh everything", "Refresh a path", Retry; `wp performant-headless refresh` and `retry` | the word `change` or `all`, the paths and tags of public content that changed, and the time | never sent: an HMAC-SHA256 signature of the time and the body | F3's answer table: four retries (1 minute, 5 minutes, 30 minutes, 2 hours) for a busy, failing or unreachable frontend, none for a refusal |
| The test call: the same `POST` with the word `test` and empty lists, then a `GET` to the preview route with no token | "Test connection"; `wp performant-headless test` | nothing about the site's content | the POST is signed the same way; the GET carries nothing | F1's test table; never retried |

What each answer does (the exact texts are in F3's answer table and F1's test table):

| Answer from the frontend | Change call | Test call |
| --- | --- | --- |
| 2xx | the changes are `sent` | passes |
| 401, 403 | `failed`, no retry; status header red until a call answers 2xx or the connection is saved | "refused the signature", with the fix |
| 404, 405 | `failed`, no retry; status header red | "No … route", with the fix |
| 301, 302, 303, 307, 308 | `failed`, no retry; never followed; status header red | names the host it points to |
| the address fails our address rule or WordPress's check (F1 rules 4 and 5) | `failed`, no retry; no request is made; status header red | the same message; no request is made |
| 408, 425, 429, 5xx, a timeout, a DNS, TLS or connection error | `waiting`: retried after 1 minute, 5 minutes, 30 minutes and 2 hours, then `failed` with a Retry action; status header amber | shown with the code or error; never retried |
| anything else | `failed` with the code and 200 characters of the body, no retry | shown with the code |

- **Where the secret is kept** (STANDARDS §3.6): the option `perfheadless_secret`, autoload off; write-only in the screen and in REST; never in a page, a log, Copy diagnostics, WP-CLI output or a request; compared with `hash_equals()`; deleted on Disconnect and always on uninstall. The preview token is signed with a key derived from WordPress's own salts, not with the secret.
- **Request forgery guard** (STANDARDS §3.4): the destination is always the saved address plus a saved route, both changeable only by an administrator. The address must be `https` (or on the site's own host). The plugin's own rule (F1 rule 4) refuses loopback, private, shared, link-local, IPv6 unique-local, unspecified and multicast addresses, judged on every address the name resolves to, when the address is saved and immediately before every call; it does not depend on what WordPress refuses. `wp_http_validate_url()` runs as well (F1 rule 5). A refused address makes no request. The only exception is the site's own host. Calls use `wp_safe_remote_*` through CORE C7 with timeouts of 3 or 10 seconds, redirects not followed (so no second address is ever contacted), and 8 KB of the answer read at most. No filter of ours changes the destination or loosens either rule.
- **What a browser is sent to:** an editor's browser goes to the frontend's preview route with a token (F2); a visitor's browser goes to the frontend with the same path and query while "Send visitors of this WordPress address to the frontend" is on (F5). The frontend then sees that browser's request, as any site does.
- **What the site serves to whoever asks:** the preview route gives one post's unpublished content to the holder of a valid 15-minute token (Must never 1); the redirect list gives old and new addresses of public pages, and the redirects the owner added, to anyone, while "Publish the redirect list" is on.
- Nothing is ever sent to us. There is no account with us, no card and no email address anywhere in the plugin.
- **Personal data:** none stored. Changes hold paths and tags; redirects hold addresses. A preview token carries a user id and lives in the editor's browser and the frontend's cookie, not in WordPress. No exporter or eraser is needed. `Lifecycle` registers privacy-policy text (CORE C13) saying that the site tells its frontend which public pages changed and may send visitors to it.
- **Security beyond STANDARDS §3:** the two public routes are read-only. The preview route checks the token before it loads a post, answers the same 401 for a missing, malformed or wrongly signed token, and compares signatures with `hash_equals()`. A token can't be widened: the post and the user are inside the signed payload. Redirect sources and destinations are owner input: stored through `$wpdb->prepare()`, escaped on output, and a destination starting with `//` is refused. The frontend's answer is untrusted text: only its code is acted on, and the 200-character excerpt is escaped where it is shown.

## 14. Install, upgrade, deactivate, uninstall

- **Activate:** creates and verifies both tables and sets `perfheadless_db_version` (failure shows on our screen, never a fatal). Registers the hooks; every feature is off. When the redirects table has rows (a reinstall after "Keep data"), it rebuilds the stored list. Makes no request and shows no notice; schedules only the daily `CleanupJob`.
- **Upgrade:** versioned, idempotent migrations keyed on `perfheadless_db_version` (CORE C12); v0.1 is the first version.
- **Deactivate:** stops the jobs. Keeps the tables, the log, the settings and the secret. While deactivated nothing is watched, sent or redirected, and the two public routes don't exist. On reactivation the switches are as they were, and `SendJob` is started if changes are unsent.
- **Uninstall:** drops both tables, the event log, every option and the scheduled jobs; on a site with Action Scheduler it also deletes our group's actions, their log lines and the group row (cancelling keeps them). With "Keep data" ticked, the two tables and the log stay; the secret is deleted regardless.
- **Multisite:** as §11. Uninstall walks the network's sites 100 at a time in the request WordPress gives it. For a network too large to finish that way, the readme says to run `wp performant-headless cleanup --network` first: it does for each site what uninstall does (honouring that site's "Keep data"), then sets the network option `perfheadless_cleaned`. While that option is set, no table is created or tried on any site, every hook of ours returns at once, our screen shows one line in place of the tabs ("The plugin's data was removed from this network. Delete the plugin, or activate it again to start over."), and uninstall skips the walk; uninstall deletes the option, and activating the plugin again clears it.

## 15. Open questions

1. **The lowest Next.js version the examples run on, and how `revalidatePath()` treats a path when the app has a `basePath`.** The documentation read on 2026-12-19 is the current one and gives no version for `proxy.ts` or the two-argument `revalidateTag()`. *The developer pins a Next.js version in the examples' own `package.json` in milestone 2, runs their tests on it, and states the version and the `basePath` answer in the readme.* *Pinned: Next.js 16 (`^16.0.0`) in `examples/next-app-router/package.json`; the `basePath` answer and a run on a real Next.js app are checked by hand before release (§12, QUALITY §7).*
2. **How CORE C5 runs a job "as soon as it can" from `shutdown` on each runner** (Action Scheduler, plain WP-Cron), and how long that is with `DISABLE_WP_CRON` set. *The developer confirms against CORE in milestone 2 and puts the worst case in the readme's FAQ; F3's rules don't change.*
3. **Whether every way of pressing Preview reaches `template_redirect` with `is_preview()` true** on WordPress 6.8 and the newest release: a never-saved draft, a published post with unsaved changes, the classic editor, the block editor's "Preview in new tab". *The developer writes the F2 Playwright test first in milestone 3. If a case doesn't, that case also filters `preview_post_link` to the same handoff address; nothing else in F2 changes.* *Settled in milestone 3: all four cases reach `template_redirect` with `is_preview()` true on the WordPress version in the dev stack (a never-saved draft and a published post with unsaved changes through the block editor's View > Preview, and a draft through the classic editor's Preview button, forced by a test-only filter), so no `preview_post_link` fallback is added. `tests/e2e/preview.spec.ts` keeps checking it.*
4. **Whether Next.js reports a request path with non-ASCII characters in the same percent-encoding WordPress builds.** *The developer confirms with the examples' test in milestone 4; if they differ, the example lookup compares both forms.*
5. **The guide addresses for `Status::GUIDES`.** Until a guide exists its key shows no link.
6. **Whether a call can be tied to the address that was just checked** (cURL's resolve option, reached through WordPress's `http_api_curl` action), so that a name can't answer differently between the check and the call. *Settled in milestone 1 (`Connection`): not tied. cURL's resolve option could carry the checked addresses to one request, but it can't be exercised here (the sandbox has no DNS and no network), so F1's rule stands as written: `check_before_call()` runs immediately before each call with a fresh lookup. Pinning can be added later without changing the callers.*

## 16. Sources

- Faust.js: https://wordpress.org/plugins/faustwp/ (version 1.9.1, installs, ratings by star, requirements, the three headless options, the description; page copy of 2026-12-13). Changelog: https://cdn.jsdelivr.net/wp/faustwp/trunk/CHANGELOG.md (preview fixes in 0.5.2 to 1.8.0, redirect entries, opt-in usage data in 1.2.0; fetched 2026-12-19 as a stored copy of unknown date). Its previews in the App Router: https://wpengine.com/builders/post-previews-in-the-app-router-with-faust-js (WPGraphQL, a signed-in client; fetched 2026-12-19 as a stored copy of unknown date). Last-updated date 2026-10-26 from factory `research/performant-headless-toolkit.md` (API, 2026-12-06).
- Headless Mode: https://wordpress.org/plugins/headless-mode/ (version 0.4.0, installs, ratings, tested up to 6.6.11 with WordPress.org's notice, what it redirects and lets through, the `wp-config.php` line; page copy of 2026-11-04). Last-updated date 2024-07-18 from the factory research.
- WPGraphQL: https://wordpress.org/plugins/wp-graphql/ (version 2.31.0, installs, ratings by star, features, opt-in usage tracking; page copy of 2026-12-18). Last-updated date 2026-12-04 from the factory research; the page copy says "2 days ago".
- JAMstack Deployments: https://wordpress.org/plugins/wp-jamstack-deployments/ (version 1.1.1, installs, ratings, tested up to 5.5.25 with the notice, no features listed; page copy of 2026-12-05).
- On-Demand Revalidation: https://wordpress.org/plugins/on-demand-revalidation/ (version 1.4.0, 80+ installs, no ratings, features and changelog, the notice; read 2026-12-19) and its example handlers at https://github.com/dexerto/on-demand-revalidation (the bearer token; read 2026-12-19 from the repository's README file).
- HeadlessNext Connector: https://wordpress.org/plugins/headlessnext-connector/ (version 1.0.0, fewer than 10 installs, no ratings, features, the secret header; read 2026-12-19 at https://wordpress.org/plugins/?p=348042, which names that slug).
- Support threads: https://wordpress.org/support/topic/headless-settings-not-working/ (July 2023, not resolved; page copy of 2026-11-22) and https://wordpress.org/support/topic/is-it-only-for-wp-engine-hosted-websites/ (April 2023, no replies; read 2026-12-19).
- Discussion asking for on-demand revalidation: https://github.com/wpengine/faustjs/discussions/842 (fetched 2026-12-19 as a stored copy of unknown date). A host's tutorial that adds a must-use plugin by hand: https://docs.pantheon.io/nextjs/wordpress-revalidation-tutorial (page copy of 2026-12-19).
- Next.js Draft Mode (a shared token and a path in the preview address; redirect to the path the CMS returns, not the one in the query; the `__prerender_bypass` cookie): https://nextjs.org/docs/app/guides/draft-mode and https://nextjs.org/docs/app/api-reference/functions/draft-mode (read 2026-12-19).
- Next.js `revalidatePath` (a literal path of up to 1,024 characters; `revalidatePath('/', 'layout')` invalidates everything; in a route handler the path is refreshed on its next visit): https://nextjs.org/docs/app/api-reference/functions/revalidatePath (page copy of 2026-12-18).
- Next.js `revalidateTag` (tags of up to 256 characters, case-sensitive; `{ expire: 0 }` for a call from a webhook; the one-argument form is deprecated): https://nextjs.org/docs/app/api-reference/functions/revalidateTag (read 2026-12-19).
- Next.js redirects (the redirect-map shape with `destination` and `permanent`; 308 and 307; a limit of 1,024 redirects in `next.config.js` on Vercel; Proxy for more): https://nextjs.org/docs/app/guides/redirecting (page copy of 2026-12-18).
- WordPress's address check (the ranges it refuses, the same-host exception, ports 80, 443 and 8080, the filters `http_request_host_is_external` and `http_allowed_safe_ports`): https://developer.wordpress.org/reference/functions/wp_http_validate_url/ (read 2026-12-19). The plugin's own rule does not rely on that list.
- The ranges of F1 rule 4: RFC 1122 (loopback, `0.0.0.0/8`), RFC 1918 (private), RFC 6598 (shared address space), RFC 3927 (IPv4 link-local), RFC 5771 (IPv4 multicast), RFC 4193 (IPv6 unique-local), RFC 4291 (IPv6 loopback, unspecified, link-local, multicast, IPv4-mapped). Cited from the standards; not re-read on 2026-12-19.
- Which post types WordPress calls viewable (its own types by `public`, all others by `publicly_queryable`; the filter of the same name since 5.9): https://developer.wordpress.org/reference/functions/is_post_type_viewable/ (page copy of 2026-12-08).
- WordPress's old-slug redirect (runs on a "not found" request with a name; not for hierarchical post types; 301): https://developer.wordpress.org/reference/functions/wp_old_slug_redirect/ (page copy of 2026-12-18). The preview link filter: https://developer.wordpress.org/reference/hooks/preview_post_link/ (read 2026-12-19).
- The absence of low-star reviews: the ratings by star on the four plugin pages above (65 ratings, none of one or two stars), and factory `research/performant-headless-toolkit.md` (1–2★ share 0%; reviews not scraped for this category).
