# TODO

Remaining work for Claude and the code. Details, evidence and decisions stay in [CLAUDE.md](../CLAUDE.md); each item
links to them. Owner-only decisions and actions (questions for CurseForge, naming, snapshots, merges) are not tracked
here: they go in the "Owner to-do" block at the end of every task report.

This file lives in `.github/` on purpose: `blueprint -export` copies `dev/*` and zips `./*`, which skip top-level dot
folders, so it never ships in a `.blueprint` package (checked with a real export on 2026-12-03). A `TODO.md` in the
repo root would.

Status: **in review** (PR open), **next**, **planned**, **deferred** (waits for the owner), **idea** (not planned).
Size: **S** about a session or less, **M** a few sessions, **L** a design question first.
Update this file in the same PR that changes an item's status.

## Planned PRs (in this order, one at a time; each waits for the owner's "merge PR N")

| # | Item | Status | Size | PR | Details |
|---|---|---|---|---|---|
| 1 | Install robustness: stopped server only, 2-install cap, size checks, partial-download cleanup, existing-file refusal, delete-failure warning (follow-up d), thumbnail hosts | in review; live test passed 2026-12-03 (case 2 at `starting`, accepted by the owner; see item 6) | M | [#9](https://github.com/bepislvr/pterodactyl-curseforge-installer/pull/9) | [Install robustness](../CLAUDE.md#install-robustness-2026-12-03-pr-2-of-the-audit-plan) |
| 2 | Export hook removal (review group B): delete `private/export.sh` and the `developerEscalateExportScript` flag; move `tests/` so a plain `blueprint -export` leaves it out; prove it with a real export (no test folder, no root script, no `.github/`) | next | S | PR 3 of the plan | [Open items](../CLAUDE.md#open-items-audit-of-main-594bf03-and-the-test-vm-2026-12-03-decisions-of-the-same-day), [Exports exclude tests/](../CLAUDE.md#exports-exclude-tests-2026-11-13-verified-on-the-test-panel) |
| 3 | Key encryption (review #12): `Crypt` on save, decrypt on read, read old plaintext values, `DecryptException` = "re-enter the key", removal still deletes the row; migration tests; before merge, show the ID check passing on the test panel without printing the key | planned | M | PR 4 of the plan | [Open items](../CLAUDE.md#open-items-audit-of-main-594bf03-and-the-test-vm-2026-12-03-decisions-of-the-same-day) |
| 4 | Unrunnable-pack warning (follow-up a): warn, never block, when the root has `manifest.json` and no start script, or the archive is under about 1 MB | planned | S | PR 5 of the plan | [Live CurseForge run](../CLAUDE.md#live-curseforge-run-2026-12-03-real-api-key) (follow-up a) |

## Verification still to do (tests only, no code)

| # | Item | Status | Size | PR | Details |
|---|---|---|---|---|---|
| 5 | A real pack through the browser, nginx and PHP-FPM, then a server start after install (EULA, Java image, startup command). Accepting the EULA stays the user's own action | deferred by the owner | M | none; record in CLAUDE.md | [Open items](../CLAUDE.md#open-items-audit-of-main-594bf03-and-the-test-vm-2026-12-03-decisions-of-the-same-day) ("Not yet verified") |
| 6 | Later check: live refusal with Wings reporting `running`. Not verified live: the 2026-12-03 test only reached `starting`, and why the simulated start never became `running` is unknown. The owner accepted `starting` for PR #9 | later; ask before running | S | none; record in CLAUDE.md | [Install robustness](../CLAUDE.md#install-robustness-2026-12-03-pr-2-of-the-audit-plan) (live test, case 2) |
| 7 | Half-extracted state after a failed extraction: reproduce on a temp server | deferred | S | none | [Open items](../CLAUDE.md#open-items-audit-of-main-594bf03-and-the-test-vm-2026-12-03-decisions-of-the-same-day) ("Not yet verified") |
| 8 | PHP-FPM under load with the 2-install cap (`pm.max_children = 5` on the test VM) | deferred | S | none | [Open items](../CLAUDE.md#open-items-audit-of-main-594bf03-and-the-test-vm-2026-12-03-decisions-of-the-same-day) ("Not yet verified") |
| 9 | How often search shows `hasServerPack: false` for a pack that has a server pack (costs API calls; needs the owner's go-ahead) | idea | S | none | [Search endpoint](../CLAUDE.md#search-endpoint-phase-3-endpoint-and-ui-run-on-the-panel-not-against-real-curseforge-data) |
| 10 | Check that the weekly report in issue #4 (next run Monday 2026-12-07) picks up the live ID confirmation of 2026-12-03; its 2026-11-30 report still says class 4471 "Unknown" | planned | S | none | [CurseForge ID check](../CLAUDE.md#curseforge-id-check-2026-11-13-tested-with-httpfake-only), issue [#4](https://github.com/bepislvr/pterodactyl-curseforge-installer/issues/4) |

## Roadmap (not planned yet)

| # | Item | Status | Size | PR | Details |
|---|---|---|---|---|---|
| 11 | Poll Wings for pull status instead of a blocking foreground pull; fixes packs over about 1 GB hitting nginx's 300 s (follow-up b) | idea | L | none | [Roadmap](../CLAUDE.md#roadmap-after-it-works) item 3, [Live CurseForge run](../CLAUDE.md#live-curseforge-run-2026-12-03-real-api-key) (follow-up b) |
| 12 | Optional backup before install, using Pterodactyl's backup service | idea | L | none | [Roadmap](../CLAUDE.md#roadmap-after-it-works) item 1 |
| 13 | Optional wipe of the server root, with confirmation and a disk-space check | idea | L | none | [Roadmap](../CLAUDE.md#roadmap-after-it-works) item 2 |
| 14 | Per-egg handling: Java version, startup command for Forge/NeoForge/Fabric. The roadmap text says "accept EULA", but that must stay the user's own action: at most a prompt the user confirms | idea | L | none | [Roadmap](../CLAUDE.md#roadmap-after-it-works) item 4 |
| 15 | Fewer CurseForge calls, without caching (the terms forbid it) | idea | M | none | [Roadmap](../CLAUDE.md#roadmap-after-it-works) item 5, [Terms compliance](../CLAUDE.md#terms-compliance-2026-11-14) row 3 |
