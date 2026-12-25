# Roadmap

**Now: v0.1, then v0.2.** v0.2 issues do not wait for a v0.1 release (Mike, 2026-12-25): the planner fills this repo's queue from both, and the developer takes the highest-priority, then oldest, pickable issue (factory DECISIONS rows 90, 94 and 108).

## v0.1

The free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4.

**Build order:** Milestone 1: `Lifecycle`, both tables, the headless lab (§12), `Connection`, `Secret`, `ConnectionCheck`, `Rest`, the Connection tab and the status header's first lines (F1, part of F6). Milestone 2: refresh (F3) with the Activity tab and the example revalidate handler. Milestone 3: preview (F2) with the example draft handler. Milestone 4: redirects and visitors (F4, F5) with the Redirects tab and the example redirect lookup. Milestone 5: WP-CLI, Copy diagnostics, the multisite suite (F6). Each milestone adds its own status-header lines. Open question 1 touches milestones 2 to 4 (the examples); 2 touches milestone 2; 3 touches milestone 3; 4 touches milestone 4; 6 touches milestone 1 and holds nothing up, because the check before each call is built either way.

## v0.2

The **later** items of SPEC §4 and §7, written as F7 to F12 in SPEC §8b (scope in §7, components in §9b, budget in §10b, tests in §12b). Nothing in v0.2 changes v0.1's text, makes an outside connection, adds a dependency or stores personal data.

**Build order** (after the v0.1 milestones; a v0.2 milestone may start once the v0.1 code it extends exists in `main`): Milestone 6: `SwitchConstants` (F11), which extends F1's "active". Milestone 7: `Changes\Rules`, `Admin\RulesTab` and the Resolver's use of them (F7), which extend F3. Milestone 8: term redirects (F8) and `Redirects\OldSlugs` with its WP-CLI command (F9), which extend F4. Milestone 9: `Changes\Children` (F12), which extends F3 and F4. Milestone 10: `Preview\Embed` (F10), which extends F2. Open question 7 touches milestone 8; 8 touches milestone 10.

## Next

Feedback from the first users, then the decisions the owner has not taken (rewriting URLs in content, a build hook, an email on repeated failure, the address or secret in `wp-config.php`; listed in the v0.2 pull request), then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
