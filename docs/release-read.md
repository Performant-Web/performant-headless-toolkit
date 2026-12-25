# Release read: v0.1 against SPEC

Commit read: `0cc3ba0` (main, 2026-12-25). Read: all of `src/`, `uninstall.php`, `performant-headless-toolkit.php`, against SPEC §6, §7 and §8. Test names below were matched by reading; the test run is `bin/check --gate` (see the PR).

## Must never (SPEC §6)

| # | Where it is enforced | What proves it |
| --- | --- | --- |
| 1 Unpublished content only with a valid token | `Preview/Route.php` (token, expiry, `edit_post`), `Preview/Token.php` | `RouteTest::test_expired_and_tampered_and_missing_tokens`, `test_demoted_user_is_forbidden`; `RedirectorTest::test_logged_out_visitor_gets_nothing`. By hand: a bad token returned 401 `perfheadless_token_invalid`. |
| 2 Never make an editor wait | `Changes/Dispatcher.php` (shutdown hook, flush, `Throwable` caught) | `DispatcherTest::test_a_failed_flush_makes_no_call`; e2e `refresh.spec.ts` "the frontend is down: the save is the same and the row is Waiting". By hand: with no route to the frontend, `wp post create` and `post update` returned at once and two Waiting rows appeared. |
| 3 Never output or send the secret | `Secret.php` (only reader), `Rest.php` returns `has_secret` only | `SecretTest::test_the_secret_is_not_exposed`; `ScreenTest::test_a_good_save_never_puts_the_secret_in_the_page`; e2e `secret.spec.ts`. By hand: after saving, the field was empty and the tab said a secret is saved; diagnostics held no secret. |
| 4 Only the saved address, never private or local | `Connection.php` (`check_address`, `check_before_call`), `Core/Http.php` (no redirects, 8 KB) | `ConnectionTest::test_rule_4_refuses_private_and_local_addresses`; `HttpTest::test_a_redirect_is_not_followed`, `test_a_large_body_is_cut` |
| 5 Contact nothing before the owner asks | `Connection::is_active`, `Lifecycle::activate` | `LifecycleTest::test_activation_makes_no_request_and_schedules_nothing_and_is_repeatable`; e2e `fresh-install.spec.ts`, `org/no-outbound.spec.ts`. By hand: activation, uninstall and re-activation made no call. |
| 6 Nothing about non-public content | `Changes/Resolver.php::is_public_post`, `Watcher.php` | `WatcherTest::test_nothing_public_writes_nothing`. By hand: creating a draft added no row. |
| 7 Never fail silently | `Sender.php`, `Core/Events.php`, `Status.php` | `SenderTest::each_answer_gives_its_row`; e2e `screen.spec.ts`. By hand: the failed calls showed the cURL error and the retry time in the status header and the Activity row. |
| 8 No unbounded work | `Outbox.php` (500 unsent collapse, 5,000 rows), `Redirects/Store.php` (5,000), `Events.php` (1,000) | `OutboxTest::more_than_500_unsent_collapse_into_one_all`; `StoreTest::test_the_cap`; `EventsTest::only_the_newest_thousand_remain` |
| 9 Nothing outside its own job | one `add_management_page` in `Admin/Screen.php` | e2e `org/menus.spec.ts`, `org/no-nags.spec.ts`. By hand: one menu entry under Tools. |
| 10 No redirect of non-pages, no editor lockout | `PublicRedirect.php` | e2e `visitors.spec.ts`; `PublicRedirectTest::test_editor_is_left_alone_and_subscriber_is_sent`. By hand (logged out): `/renamed-page/` was redirected; `/robots.txt`, `/feed/` and the REST redirect list answered 200. |

## v0.1 rows (SPEC §7 and the parity table)

| Row | Class | What proves it |
| --- | --- | --- |
| Connect (F1) | `Connection`, `Secret`, `Admin/ConnectionTab`, `Rest` | `ConnectionTest::test_a_save_writes_the_secret_exactly_once`; e2e `connect.spec.ts` |
| Test connection | `ConnectionCheck` | `ConnectionCheckTest::expected_answers_make_two_signed_requests` |
| Preview (F2) | `Preview/Redirector`, `Route`, `Token` | `RedirectorTest::test_editor_is_sent_to_the_frontend_with_a_token`; e2e `preview.spec.ts`. By hand: the preview link of a draft redirected away; the REST route refused a bad token. |
| Refresh (F3) | `Changes/*`, `Jobs/SendJob` | `DispatcherTest::test_post_123_is_sent_with_the_exact_paths_and_tags`; e2e `refresh.spec.ts`. By hand: a publish and an update each gave a row with paths and tags. |
| Refresh everything / a path | `Dispatcher::send_manual`, `Admin/ActivityTab` | `RestTest::refresh_everything_drops_the_other_unsent_changes`; e2e `activity.spec.ts` |
| Redirects (F4) | `Redirects/Store`, `Map`, `Admin/RedirectsTab` | `StoreTest::test_a_rename_records_one_row_and_the_map`; `RestTest::redirect_list_is_public_with_etag_and_304`; e2e `redirects.spec.ts`. By hand: renaming `sample-page` added `/sample-page` to `/renamed-page/`; the list was 404 while off and showed it once on. |
| CSV import | `Cli::redirects_import` | `CliTest::import_the_spec_case_adds_two_and_rebuilds_once` |
| Send visitors (F5) | `PublicRedirect` | `PublicRedirectTest::test_visitor_is_sent_with_path_and_query`; e2e `visitors.spec.ts` |
| Example handlers | `ConnectionTab::render_examples`, `examples/next-app-router/` | `FrontendCodeTest::each_example_file_is_shown_escaped_in_order_and_closed`; `performant-headless.test.ts` |
| WP-CLI | `Cli` | `CliTest::refresh_sends_the_paths`; by hand: `wp performant-headless status` |
| Copy diagnostics, Site Health | `Diagnostics`, `Admin/Foot`, `Status::site_health` | `StatusTest::diagnostics_holds_the_facts_and_none_of_the_private_things`. There is no `DiagnosticsTest` file. |
| Parity rows "not doing" (theme pages hidden, telemetry, GraphQL) | none of this code exists | read: no such code in `src/` |

## Security look

Routes, the Connection/Activity/Redirects form handlers (the only ones; there is no admin-post or ajax handler) and WP-CLI were read for capability, nonce, input checks, escaping and prepared SQL. Admin REST routes use `manage_options` (filterable); the screen's handlers check the action, then the capability, then the nonce. Public routes are the preview (the signed token is the permission) and the redirect list (404 while off). WP-CLI has no capability check, as is usual for a shell. Multisite: settings, tokens, tables and the list are per site. No defect that a non-admin can use was found. Tests: `RestTest::subscriber_gets_403_and_logged_out_401`, `ScreenTest::test_a_save_without_a_valid_nonce_changes_nothing`, `ScreenTest::test_a_subscriber_cannot_save`, e2e `permissions.spec.ts`, `org/security.spec.ts`.

Observations from the read (not proven by running):
- Rule 4's blocked ranges do not list the IPv6 transition ranges `64:ff9b::/96` and `2002::/16`. Only the owner can save the address.
- After an automatic redirect row is recorded, unpublishing the page (not deleting) leaves the row in the public redirect list.
- The `refresh` WP-CLI docblock says `--tag` may be repeated; WP-CLI may keep only the last value. Not tested.

## Used by hand

Dev site, Chrome (devtools), admin signed in. Frontend `https://www.example.com`; the sandbox has no network, so calls to it failed with cURL error 7, which exercised the retry path rather than a 2xx.

| Flow | 1280 px | 390 px |
| --- | --- | --- |
| Activate | Clean; one menu entry under Tools; "Not connected yet" line. | Not separately checked. |
| Connection: save address, generate secret, switch on Preview and Refresh | Saved; header "Connected to www.example.com"; each switch's line names the address. The Secret hint shows literal backticks. | Screen readable, no sideways scroll (`scrollWidth` 390). |
| Activity | Two Waiting rows with title, paths, tags, retry time. Header line is amber with the error. Empty Actions column while rows are Waiting. | Column names appear as one wrapped row above the data and the cells have no labels. The "Refresh a path" input runs off the right edge. See #145. |
| Redirects | Automatic row for the renamed page; add form, search, Delete. | Same table problem as Activity. See #145. |
| Preview | Draft preview link redirected; bad token gave 401. | Not checked. |
| Refresh everything / a path / Retry buttons | Buttons shown. Not pressed: no frontend to answer. | Buttons wrap fine. |
| Visitors redirect | Logged-out `/renamed-page/` redirected; robots.txt and feed not. | Not applicable. |
| Deactivate, `wp plugin uninstall --skip-delete`, activate again | No `perfheadless` options or tables left after uninstall; re-activation gave a fresh "not connected" status. | Not applicable. |

Nothing moved while loading. The only console error was `ERR_NAME_NOT_RESOLVED` (admin-bar avatar).

## Found

- #145: tables unlabelled and one input cut off at 390 px; backticks in the Secret hint.

## Not checked

- A real 2xx from a frontend, Test connection against a live app, and Retry/Refresh buttons with an answering frontend (no network in the sandbox).
- The block editor's Preview button in a browser, and the 390 px width of the Preview flow.
- Multisite in a browser; the Playwright script by hand was not committed (browser driven by devtools).
- Screenshots were looked at but are not committed.
- No test was run to prove the observations above.
