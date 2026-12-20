# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle`, both tables, the headless lab (§12), `Connection`, `Secret`, `ConnectionCheck`, `Rest`, the Connection tab and the status header's first lines (F1, part of F6). Milestone 2: refresh (F3) with the Activity tab and the example revalidate handler. Milestone 3: preview (F2) with the example draft handler. Milestone 4: redirects and visitors (F4, F5) with the Redirects tab and the example redirect lookup. Milestone 5: WP-CLI, Copy diagnostics, the multisite suite (F6). Each milestone adds its own status-header lines. Open question 1 touches milestones 2 to 4 (the examples); 2 touches milestone 2; 3 touches milestone 3; 4 touches milestone 4; 6 touches milestone 1 and holds nothing up, because the check before each call is built either way.

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
