# TODO

Remaining work for Claude and the code. Details, evidence and decisions stay in [CLAUDE.md](../.claude/CLAUDE.md); each item
links to them. Owner-only decisions and actions (questions for CurseForge, naming, snapshots, merges) are not tracked
here: they go in the "Owner to-do" block at the end of every task report.

This file lives in `.github/` on purpose: `blueprint -export` copies `dev/*` and zips `./*`, which skip top-level dot
folders, so it never ships in a `.blueprint` package (checked with real exports on 2026-12-03). A `TODO.md` in the
repo root would. The same rule keeps `.tests/` and `.claude/CLAUDE.md` out.

Status: **in review** (PR open), **next**, **planned**, **deferred** (waits for the owner), **idea** (not planned).
Size: **S** about a session or less, **M** a few sessions, **L** a design question first.
Update this file in the same PR that changes an item's status.

## Planned PRs (in this order, one at a time; each waits for the owner's "merge PR N")

Done: install robustness, merged as [#9](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/9) on 2026-12-03 (its live `running` check is item 6).
Done: export hook removal (item 2), merged as [#10](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/10) on 2026-12-03. `.tests/`, `.claude/CLAUDE.md` and `.github/` stay out of exports; the owner confirmed `.claude/CLAUDE.md` loads as a memory file.
Done: key encryption (item 3), merged as [#11](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/11) on 2026-12-04; the ID check passed with the encrypted key after the merge.
Done: unrunnable-pack warning (item 4), merged as [#12](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/12) on 2026-12-04; live on Tensura (manifest warning) and Craftoria (size warning).

Done: item 10, checked 2026-12-08. The weekly report of 2026-12-07 on issue [#4](https://github.com/bepislvr/pterodactyl-curseforge-installer/issues/4) records the live ID confirmation of 2026-12-03. Its Low findings 3-6 and the Wings minimum (now 1.13.0+) were handled in [#14](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/14), merged on 2026-12-08 ([details](../.claude/CLAUDE.md#weekly-report-follow-ups-2026-12-08)).

Done: key-removal note, removal hook, `.env` permission note and rename to "Modpack Installer", merged as [#17](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/17) on 2026-12-08 ([details](../.claude/CLAUDE.md#key-removal-note-and-rename-2026-12-08-branch-key-removal-and-rename)).

Done: item 11, background install with progress, merged as [#18](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/18) on 2026-12-08 ([details](../.claude/CLAUDE.md#background-install-2026-12-08-branch-background-install)).

Done: item 16, admin server creation, merged as [#19](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/19) on 2026-12-08 ([details](../.claude/CLAUDE.md#server-creation-2026-12-08-branch-server-creation)).

In review: item 18, selected-pack card on the create form ([#22](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/22), branch `selected-pack-card`, [details](../.claude/CLAUDE.md#selected-pack-card-2026-12-08-item-18-branch-selected-pack-card)). Built and checked on the test panel (look-ups only).

## Verification still to do (tests only, no code)

| # | Item | Status | Size | PR | Details |
|---|---|---|---|---|---|
| 5 | A server start after install (EULA, Java image, startup command). Accepting the EULA stays the user's own action. The browser + nginx + PHP-FPM half is done: Craftoria installed through the page on 2026-12-08 ([details](../.claude/CLAUDE.md#weekly-report-follow-ups-2026-12-08)) | deferred by the owner | M | none; record in CLAUDE.md | [Open items](../.claude/CLAUDE.md#open-items-audit-of-main-594bf03-and-the-test-vm-2026-12-03-decisions-of-the-same-day) ("Not yet verified") |
| 6 | Later check: live refusal with Wings reporting `running`. Not verified live: the 2026-12-03 test only reached `starting`, and why the simulated start never became `running` is unknown. The owner accepted `starting` for PR #9 | later; ask before running | S | none; record in CLAUDE.md | [Install robustness](../.claude/CLAUDE.md#install-robustness-2026-12-03-pr-2-of-the-audit-plan) (live test, case 2) |
| 7 | Half-extracted state after a failed extraction: reproduce on a temp server | deferred | S | none | [Open items](../.claude/CLAUDE.md#open-items-audit-of-main-594bf03-and-the-test-vm-2026-12-03-decisions-of-the-same-day) ("Not yet verified") |
| 8 | PHP-FPM under load with the 2-install cap (`pm.max_children = 5` on the test VM) | deferred | S | none | [Open items](../.claude/CLAUDE.md#open-items-audit-of-main-594bf03-and-the-test-vm-2026-12-03-decisions-of-the-same-day) ("Not yet verified") |
| 9 | How often search shows `hasServerPack: false` for a pack that has a server pack (costs API calls; needs the owner's go-ahead) | idea | S | none | [Search endpoint](../.claude/CLAUDE.md#search-endpoint-phase-3-endpoint-and-ui-run-on-the-panel-not-against-real-curseforge-data) |
| 17 | Server page title "Modpack Installer" in a browser, on a temp server | done 2026-12-08: the page title was "Part2 temp \| Modpack Installer" during the item 11 live check | S | [#18](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/18) | [Background install](../.claude/CLAUDE.md#background-install-2026-12-08-branch-background-install) (live check) |

## Roadmap (not planned yet)

| # | Item | Status | Size | PR | Details |
|---|---|---|---|---|---|
| 11 | Poll Wings for pull status instead of a blocking foreground pull; fixes packs over about 1 GB hitting nginx's 300 s (follow-up b) | done, merged as [#18](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/18) (2026-12-08) | L | [#18](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/18) | [Background install](../.claude/CLAUDE.md#background-install-2026-12-08-branch-background-install), [plan](SERVER-CREATION-PLAN.md#decisions-taken-in-item-11-2026-12-08) |
| 12 | Optional backup before install, using Pterodactyl's backup service | idea | L | none | [Roadmap](../.claude/CLAUDE.md#roadmap-after-it-works) item 1 |
| 13 | Optional wipe of the server root, with confirmation and a disk-space check | idea | L | none | [Roadmap](../.claude/CLAUDE.md#roadmap-after-it-works) item 2 |
| 14 | Per-egg handling: Java version, startup command for Forge/NeoForge/Fabric. Accepting the EULA must stay the user's own action: at most a prompt the user confirms | idea | L | none | [Roadmap](../.claude/CLAUDE.md#roadmap-after-it-works) item 4 |
| 15 | Fewer CurseForge calls, without caching (the terms forbid it) | idea | M | none | [Roadmap](../.claude/CLAUDE.md#roadmap-after-it-works) item 5, [Terms compliance](../.claude/CLAUDE.md#terms-compliance-2026-11-14) row 3 |
| 16 | Admin-only "Create server from modpack": root admin picks pack, owner, node/allocation, egg and limits; the extension creates the server, waits for the egg install, then installs the pack. Ships one generic "Modpack server pack" egg. Startup command check and EULA stay manual. Shares its run engine with item 11 | done, merged as [#19](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/19) (2026-12-08) | L | [#19](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/19) (plan: [#15](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/15)) | [SERVER-CREATION-PLAN.md](SERVER-CREATION-PLAN.md) (design, open questions; the run engine is item 11's) |

## Server creation follow-ups (item 16)

Improvements to the admin "Create a server from a modpack" form (`admin/view.blade.php`, `app/AdminCreateController.php`,
`app/ServerCreationRun.php`), added by the owner on 2026-12-08 after item 16 was merged.

| # | Item | Status | Size | PR | Details |
|---|---|---|---|---|---|
| 18 | A. Pack search is misleading when a pack is already selected. Once a pack is picked, show it as a "selected pack" card (name, author, Minecraft version, loader) with a "Change pack" button; clear or collapse the search box and results; never allow submitting with search text that differs from the selected pack. | in review (branch `selected-pack-card`; built and checked on the test panel) | S | [#22](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/22) | [Server creation](../.claude/CLAUDE.md#server-creation-2026-12-08-branch-server-creation) |
| 19 | B. Owner picker: a searchable dropdown. After 2 typed characters, list matching accounts (username or email) to pick by click or keyboard. Admin-only lookup, limited results. Check first whether the panel's own admin user search (used by the stock "Create server" page) can be reused. | planned | M | none | [Server creation](../.claude/CLAUDE.md#server-creation-2026-12-08-branch-server-creation) |
| 20 | C. Options missing compared with the panel's own "Create server" page: description (admin-typed, never from CurseForge), additional allocations, swap, block IO weight, CPU pinning, OOM killer toggle, feature limits (databases, allocations, backups), startup command override. Keep "start server when installed" off and hidden (EULA); egg stays the modpack egg. When building this, list stock page vs ours and say why anything is left out. | planned | M | none | [Server creation](../.claude/CLAUDE.md#server-creation-2026-12-08-branch-server-creation), [plan](SERVER-CREATION-PLAN.md#decisions-taken-in-item-16-2026-12-08) (current fixed values: decision "Server data") |
