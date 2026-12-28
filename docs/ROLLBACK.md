# Rollback

For Performant Headless Toolkit 0.1.0 (database schema version 1). Each site keeps its own tables and options; on a multisite network each site is handled the same way.

0.1.0 is the first release, so there is no earlier zip to go back to. Rolling back means deactivating the plugin and, if you want its data gone, deleting it.

## Before you change anything

1. Back up the database. The plugin's tables and options (listed below) are ordinary WordPress data.
2. Keep the zip you are running, so you can put it back.
3. Note the frontend address on the Connection tab. The secret stays in the frontend's `PERFORMANT_HEADLESS_SECRET`.

## Go back to a previous zip

1. Deactivate the plugin (Plugins screen, or `wp plugin deactivate performant-headless-toolkit`). Deactivation stops the plugin's background jobs and keeps all of its data (see below).
2. Replace the plugin folder with the previous zip and activate it. Activation creates any table that is missing and never deletes data. The schema version is stored in `perfheadless_db_version`.
3. Check the Connection tab and send a test call (Test connection).

Do not roll the schema version back by hand. Schema version 1 is the only one in 0.1.0; a later release that adds a version must have its own rollback note.

## What the plugin stores, per site

Tables (with the site's table prefix, for example `wp_`):

- `perfheadless_changes`: the changes waiting to be sent to the frontend and their results.
- `perfheadless_redirects`: the redirects.
- `perfheadless_log`: the event log, which holds the last 30 days, up to 1,000 entries.

Options (from `Lifecycle::OPTIONS`):

- `perfheadless_settings` (the address and the switches)
- `perfheadless_secret` (the secret)
- `perfheadless_db_version`
- `perfheadless_state` (the last table error, if any)
- `perfheadless_redirect_map` and `perfheadless_redirect_version` (the stored redirect list)
- `perfheadless_keep_data` (the "Keep data" choice)
- `perfheadless_path_rules` (the Paths and tags tab)
- `perfheadless_jobs` (job progress)

Also stored: `perfheadless_joblock_*` options, which hold the job locks. Deactivation and uninstall clear them.

Multisite only: the network option `perfheadless_cleaned`, set by `wp performant-headless cleanup --network`.

Scheduled work:

- Action Scheduler actions in the group `perfheadless`, where Action Scheduler is used.
- WP-Cron events whose hook names start with `perfheadless_job_`.

The plugin writes no post, user or term meta.

## What deactivation does

- Unschedules the daily cleanup job and the send job, and clears the job locks.
- While deactivated, nothing is watched, sent or redirected. The preview route and the redirect list are not served, because the plugin is not loaded.
- Keeps every table, option, the secret and the event log.

## What uninstall removes

Deleting the plugin removes, on each site:

- every option in the list above, the secret included, whatever "Keep data" says;
- the scheduled jobs and, where Action Scheduler is used, the group's actions and log lines;
- the three tables, unless the site has "Keep data" ticked. With it ticked, the tables and the event log stay, and the "Keep data" option itself is removed.

On a large network, run `wp performant-headless cleanup --network` first. It does the same for each site, 100 sites at a time, and leaves the plugin inert until it is activated again or deleted.

## Checked against the code

- `src/Lifecycle.php`: `TABLES`, `OPTIONS`, `activate()`, `deactivate()`, `uninstall()`, `clean_site()`.
- `uninstall.php`: runs `Lifecycle::uninstall()` only when WordPress deletes the plugin.
- `src/Core/Jobs.php`: the option, group and hook prefix, and `clear_locks()`.
- `src/Core/Events.php`: the 30-day, 1,000-entry limit.
- `src/Jobs/CleanupJob.php`: the daily 30-day removal of finished changes.
