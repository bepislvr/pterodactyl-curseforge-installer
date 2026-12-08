# CLAUDE.md

Blueprint extension for Pterodactyl: install CurseForge modpack server packs onto a server.
Read `README.md` first for scope. Keep scope small: server packs only; search/browse plus ID/URL/slug input.

## Your job

This scaffold was written from memory without a running panel. Make it actually work.

1. (Done by reading, see Verification record.)
2. (Done, see "Run record (phase 2)".) `blueprint -build` passes on a real panel.
3. (Done 2026-12-03, see "Live CurseForge run".) Tested on Wings with a real CurseForge API key: 3 real packs with server
   packs, one without a server pack, one with downloads disabled.
4. Then work through `.github/TODO.md` (remaining work, with links to the details here). (Search UI runs on the panel
   and was tried with real data.)

## Verification record (phase 1, by reading sources; nothing was run)

Sources: Blueprint docs and framework source (BlueprintFramework/web content/docs, BlueprintFramework/framework
`scripts/commands/extensions/install.sh`, `routes/blueprint.php`, `app/Providers/Blueprint/RouteServiceProvider.php`,
release beta-2026-08), Pterodactyl panel v1.15.2, Wings (main), docs.curseforge.com. None of this was executed
against a running panel. `blueprint -build` has NOT been run.

Confirmed
- Admin controller: namespace `Pterodactyl\Http\Controllers\Admin\Extensions\{identifier}`, class `{identifier}ExtensionController`,
  methods `index` (GET) / `update` (PATCH), route name `admin.extensions.modpackinstaller.index`, view
  `admin.extensions.modpackinstaller.index`, `dbGet($table,$record,$default=null)` / `dbSet($table,$record,$value)`.
- `BlueprintClientLibrary` import path, and it is container-injectable (no constructor dependencies).
- Client router prefix is `/api/client/extensions/modpackinstaller`, so the React URLs
  `/api/client/extensions/modpackinstaller/servers/{uuid}/(resolve|install)` are right. The `blueprint/client-api` group
  binds `{server}` by uuid / uuidShort.
- `DaemonFileRepository::pull($url,$directory,$params)` params `filename`, `use_header`, `foreground` map to Wings
  `file_name`, `use_header`, `foreground`; `decompressFile($root,$file)` exists with a 15 minute timeout.
- Permission constant `Permission::ACTION_FILE_CREATE` = `file.create`; `$user->can($perm, $server)` goes through ServerPolicy.
- CurseForge: `x-api-key` header, `/v1/mods/search` with `gameId`, `classId`, `slug`, `searchFilter`, `sortField`
  (2 = Popularity), `sortOrder`, `index`, `pageSize` (max 50); `/v1/mods/{id}/files/{fileId}/download-url`;
  `serverPackFileId` is a nullable int on File objects.

Corrected
- `conf.yml`: `target` is now `beta-2026-08`. `icon: "icon.jpg"` pointed at a missing file (fatal at install), now empty.
  `dashboard.components` must be a directory, not a file. `requests.app` is symlinked to
  `app/BlueprintFramework/Extensions/modpackinstaller`, it does NOT merge into the panel `app/`.
- PHP classes moved to flat files under `app/` in namespace `Pterodactyl\BlueprintFramework\Extensions\modpackinstaller`
  (written literally; the `{appcontext}` placeholder is broken, see phase 2). The old `Pterodactyl\Services\...` and
  `Pterodactyl\Http\Controllers\...` namespaces would never have been installed. `CurseForgeException` split to its own file for PSR-4.
- `dashboard/components.yml` is now `dashboard/Components.yml` (case matters) with the real schema:
  `Navigation.Routes[]` with `Name`, `Path`, `Type: server`, `Component`, `Permission`, `AdminOnly`. The old
  `Components.Router.Server` shape does not exist. The `.tsx` is wired by Blueprint importing
  `@blueprint/extensions/modpackinstaller/ModpackInstaller` (default export) into `resources/scripts/blueprint/extends/routers/routes.ts`.
  The page URL is `/server/{id}/modpack-installer`.
- Wings pull: the panel's Guzzle timeout is `GUZZLE_TIMEOUT` (default 15s), so a foreground pull through
  `pull()` would time out on real packs. The controller now posts to the same Wings endpoint with a 600s per-request timeout.
  Wings returns 400 with `message` on a failed foreground download; Guzzle/Daemon exceptions are now mapped to
  `{"error": ...}` / 422 (they were uncaught before and would have surfaced as a generic panel error).
- Added: https-only check on the download URL, classId check for numeric project IDs, 401/403 and connection-failure
  handling for CurseForge calls, skip of `isAvailable: false` files.
- Admin view no longer echoes the stored API key into the HTML; blank field keeps the current key.

Unknown at phase 1, since settled by the live run on 2026-12-03 (see "Live CurseForge run")
- Game ID 432 and class ID 4471: confirmed live. They are not stated in the docs (only seen in third-party usage,
  itzg/docker-minecraft-server issue 3591). See "CurseForge ID check".
- `downloadUrl` is null when the author disables distribution: seen live on 2 projects. An empty value is treated as the
  author's refusal (see "Terms compliance").
- `downloadUrl` host and redirect chain: `edge.forgecdn.net` 302 -> `mediafilez.forgecdn.net` 200, seen live.
- Response shapes on real data, installs of 3 real packs, one without a server pack, one with downloads disabled: done.

## Run record (phase 2, 2026-11-12, executed on a test VM)

Setup: Ubuntu 26.04, Pterodactyl panel v1.15.2 per the official docs (nginx, plain http, MariaDB, Redis, pteroq), but
PHP 8.5 from Ubuntu because the ondrej PPA has no 26.04 build (composer constraint `^8.2 || ^8.3` accepts it).
reCAPTCHA disabled in `.env` for scripted logins. Blueprint beta-2026-08 per its docs, developer mode on. No Wings, no Docker.

Fixed by running it
- `{appcontext}` is broken on beta-2026-08: install.sh does `sed "s~{appcontext}~Pterodactyl\BlueprintFramework\Extensions\$identifier~g"`
  and GNU sed treats `\B`, `\E`, `\m` in the replacement as escapes, giving `PterodactylBlueprintFrameworkxtensionsmodpackinstaller`
  (route:list failed with class not found). The namespace is now written literally in `app/*.php` and `routers/client.php`.
- The panel's axios instance (`@/api/http`) has a 20s timeout, so the browser gave up on `/install` long before Wings finished.
  The install call now passes its own 15 minute timeout.
- UI error text used only `response.data.error`, so 403s and validation errors (`{"errors":[{detail}]}`) showed
  "Request failed with status code 422". Now uses the panel's `httpErrorToHuman`, which handles both.
- Clearer messages for a non-https download URL and for Wings extraction errors (no more "(request id: )").

Verified by running
- `blueprint -build` succeeds (only warning: no icon); webpack compiles; `tsc --noEmit` reports no errors in the extension
  (two pre-existing i18n type errors in the stock panel).
- `Permission: "'file.create'"` lands in routes.ts as `permission: 'file.create'`; nav entry shows for the owner and is hidden for
  a subuser without `file.create`, whose direct URL gets the panel's "Access Denied" page.
- `route:list`: admin GET/PATCH and client POST search/resolve/install, client routes with middleware `blueprint/api`,
  `RequireTwoFactorAuthentication`, `blueprint/client-api`, `throttle:api.client`, `AuthenticateServerAccess`.
- PSR-4 autoloads the classes through the `app/BlueprintFramework/Extensions/modpackinstaller` symlink even with
  `composer install --optimize-autoloader` (classes are not in the classmap; PSR-4 fallback works). Container resolves all classes.
- Admin page renders; saving stores `modpackinstaller::api_key`; the key is not echoed; a blank save keeps it.
- Client API through the full HTTP stack: a bad key gives 422 `{"error":"CurseForge rejected the API key (HTTP 403)..."}`
  (real call to api.curseforge.com), a subuser without `file.create` gets 403, unknown server 404, bad input 422 validation.
- Server page in headless Chromium: renders, shows backend errors, and (with the three endpoints mocked in the browser)
  list, server pack badge, load more, debounce, empty state, result click to resolve, version select, install busy state,
  success message, and "no server pack" / "downloads disabled" errors.
- Install controller against a fake Wings on the node address (CurseForge lookup stubbed in a test script): posts
  `/api/servers/{uuid}/files/pull` with `url, root "/", file_name, use_header false, foreground true` and the node's bearer token,
  then `/files/decompress` with `root, file`; `fileName` path traversal is stripped by `basename`; non-https and lookalike
  hosts (`forgecdn.net.evil.com`) are refused; Wings 400s and an unreachable node become 422 `{"error": ...}`.

## Run record (phase 2b, 2026-11-12: Wings, no CurseForge key)

Setup: Docker 29.9.3 (get.docker.com) and Wings v1.13.5 per the official docs on the same VM; location, node
(192.168.178.133, http, :8080) and allocation :25565 created in the admin UI; server "Forge Modpack" from the stock
Forge egg (MC 1.20.1, Java 17 image, egg install completed). No CurseForge API key: nothing was fetched from
curseforge.com except the keyless/fake-key error checks against api.curseforge.com.

Fixed by running it
- Wings never follows redirects (downloader `CheckRedirect` returns `ErrUseLastResponse`) and fails a non-200 with a
  generic 500. `edge.forgecdn.net` answers with `302 -> mediafilez.forgecdn.net` (seen with a keyless HEAD on a made-up
  path). `CurseForgeClient::resolveCdnUrl()` now follows up to 3 redirects on the panel with HEAD; every hop and the final
  URL must pass `isAllowedDownloadUrl()` (https + forgecdn.net/curseforge.com, unchanged), and a non-2xx end becomes a clear
  error. Spaces are sent as `%20`. Checked with `Http::fake()` (off-CDN redirect, http downgrade, relative Location, loop,
  missing Location: all refused or resolved correctly; no request to the off-CDN host).
- The downloaded archive stayed in the server root after extraction (300 MB on the test pack). Now deleted after a
  successful extraction, kept on failure.
- After the 600 s pull timeout the user saw "Download failed", but Wings keeps downloading and leaves the archive
  unextracted (observed: finished at 683 s). cURL errno 28 now gives a message saying so; errno 7 (node unreachable) keeps
  "Download failed".
- nginx 504 at 300 s showed "Request failed with status code 504" although the install finished (observed at 410 s).
  The UI now says the install may still be running.
- Wings calls moved to `WingsPackInstaller` (no behaviour change) so they can be exercised without the controller.

Verified by running
- Wings blocks private destinations (`remote_download_allowlist` empty): pull of http://192.168.178.133:8000/... ->
  "The URL or IP address provided could not be resolved to a valid destination." No request reached the test server.
- With the VM IP temporarily allowlisted in Wings (reverted afterwards), `WingsPackInstaller::pullAndExtract()` against
  `python3 -m http.server`: small pack and a name with spaces (raw and %20) download and extract into the server root,
  owned by `pterodactyl`; a 404 gives "Download failed: An unexpected error was encountered..." (Wings 500).
- ~300 MB zip over LAN: pull 0.2 s, extract ~0.2 s, 0.4 s total, no timeouts.
- Throttled ~300 MB: at 750 KB/s through nginx + PHP-FPM, nginx returned 504 at 300 s, PHP finished the install at
  409.8 s; at 450 KB/s, Guzzle's pull timeout fired at 600.0 s.
- Endpoints with no key and a fake key (CurseForge returned 403) all give 422 `{"error": ...}`; a subuser without
  `file.create` gets 403 on all three endpoints; nav entry hidden for that subuser.
- The panel's client API rate limit (256/min per user) returned 429 when two browser suites ran back to back.

## Search endpoint (phase 3; endpoint and UI run on the panel, not against real CurseForge data)

`POST .../servers/{server}/search` with `query` (optional, max 100), `index` (0-9950), `page_size` (1-50, default 20).
Same `file.create` check and `{"error": ...}`/422 shape as the other endpoints. Backend `CurseForgeClient::searchModpacks()`
calls `/v1/mods/search` with gameId 432, classId 4471, sortField 2 (Popularity) desc, `searchFilter`, `index`, `pageSize`, and
returns only `id, name, slug, summary, thumbnailUrl (https on CurseForge hosts only, since PR #9), downloadCount, hasServerPack` plus paging info.
`hasServerPack` is derived from `latestFiles[].serverPackFileId`, which is only a short list, so false is not proof of absence.
The React page debounces input (400 ms), ignores stale responses, shows loading/empty/error states, and a result click calls
the existing `/resolve` flow with the project ID. Since 2026-11-14 it requests nothing on page load and searches while
typing only from 3 characters (see "Terms compliance"). `pagination.totalCount` is in the documented Pagination schema
(READ in docs.curseforge.com; search and pagination PASSED live on 2026-12-03). Still not measured: how often
`hasServerPack` is false for a pack that does have a server pack.

## CurseForge ID check (2026-11-13; tested with Http::fake() only)

Status of game ID 432 / class ID 4471: **confirmed against the live API on 2026-12-03** (`checkIds()` returned `ok`;
see "Live CurseForge run").

- Defined once, as `CurseForgeClient::GAME_ID_MINECRAFT` and `CurseForgeClient::CLASS_ID_MODPACKS`. Nothing else may hardcode them.
- `CurseForgeClient::checkIds(?string $apiKey)` calls `GET /v1/games/432` and `GET /v1/categories?gameId=432&classesOnly=true`
  and returns an `IdCheckResult` (`status` + `message`), never throws. Statuses: `ok`; `mismatch` (game is not Minecraft,
  class 4471 missing, or not named Modpacks / not `isClass` / other gameId; names a `modpacks`-slug class under another ID
  if one exists); `unexpected` (no data); `auth` (401/403); `unreachable` (connection error/timeout, 10 s / 5 s connect);
  `http_error` (other non-200); `no_key`. Messages quote what CurseForge returned, never the key.
- Runs when an admin saves a non-blank key, after the key is stored (never blocks saving). The result is rendered in the
  save response as a success or warning alert (escaped). It is not put in the session (changed 2026-11-14: it quotes
  names CurseForge returned, and API data must not be stored). A blank save skips it.
- Assumed response shapes (from the Core API schema, not seen live): Game `{id,name,slug}`, Category `{id,gameId,name,slug,isClass}`.
  The game passes on slug `minecraft` or name `Minecraft`; the class on slug `modpacks` or name `Modpacks`.
- Tests: `.tests/` (named `tests/` until PR 3) is a dev-only harness (Orchestra Testbench 10 / Laravel 12 since 2026-12-03, PHPUnit 11;
  stubs for the Blueprint libraries and panel base classes in `.tests/stubs`). Not part of the extension: install/`-build` do not
  install it, and exports leave it out (see "Exports leave out dev-only files").
  `composer install -d .tests && .tests/vendor/bin/phpunit -c .tests/phpunit.xml`. `Http::preventStrayRequests()` is on, so no test
  reaches the network. Covers: correct response, wrong class name, class missing (with and without a Modpacks class elsewhere),
  not-a-class, wrong game, 401/403 on either call, network failure, 503, non-JSON, odd field types, stored vs given key, no key,
  and the admin save (key stored in every case, success/warning rendered, HTML escaped, key not echoed, blank save sends nothing,
  nothing from CurseForge in the session, key removal).
- To confirm for real: save a real key on the admin page and read the alert. Then update the status above.

## Exports leave out dev-only files (2026-12-03, PR 3; verified on the test panel)

How Blueprint exports (READ: `scripts/commands/developer/export.sh`, beta-2026-08): it runs `cp -r dev/* tmp/` and then
`zip -r extension.zip ./* -x ".dist/*" -x ".git/*" -x ".gitkeep"`. Neither glob matches top-level names starting with
a dot, so top-level dot folders never reach the package. Everything else in the dev folder does.

Current layout (since PR 3): all dev-only files live in top-level dot folders.
- `.tests/`: the PHPUnit harness (was `tests/`). Same depth as before, so its relative paths (`../app/`, `../admin/`,
  `dirname(__DIR__, 2)`) are unchanged. Run: `composer install -d .tests && .tests/vendor/bin/phpunit -c .tests/phpunit.xml`.
- `.claude/CLAUDE.md`: this file (was `CLAUDE.md` in the root, which shipped in every package). The Claude Code docs
  (READ 2026-12-03, https://code.claude.com/docs/en/memory) list "`./CLAUDE.md` or `./.claude/CLAUDE.md`" as the project
  instructions location. **Confirmed by the owner on 2026-12-03:** in a new Claude Code session in the repo, the context
  command lists `.claude/CLAUDE.md` under memory files, so it loads at launch. (An earlier headless `claude -p` test was
  inconclusive because its control, a root `CLAUDE.md`, was not loaded either.) `.claude/settings.local.json` is gitignored.
- `.github/TODO.md`: remaining work.
- No export hook: `private/export.sh`, `data.directory: "private"` and the `developerEscalateExportScript` flag (which ran
  the hook as root) are gone. `conf.yml` has `flags: ""` and `data.directory: ""`.

Real export of the PR 3 branch (RAN 2026-12-03, `.blueprint/dev` = branch, `.blueprint/tmp` created empty first and
removed after): 20 entries: `admin/` (`controller.php`, `view.blade.php`), `app/` (7 PHP files), `dashboard/`
(`Components.yml`, `ModpackInstaller.tsx`), `routers/client.php`, `conf.yml`, `LICENSE`, `README.md`, `SECURITY.md`. No
entry starting with a dot, and none matching tests, CLAUDE, TODO, private, export.sh, vendor or composer; no `.sh` file.
After exporting, check: `unzip -Z1 modpackinstaller.blueprint | grep -E '^\.|tests|CLAUDE|TODO|private'` prints nothing.

Leftover on panels that installed an older build: `.blueprint/extensions/modpackinstaller/private/export.sh` stays after
`-build` (seen on the test panel 2026-12-03). No Blueprint command runs it outside `-export` of the dev folder, and the
dev folder no longer has it.

Blueprint's `tmp` folder, both ways (not ours):
- After `-export`, Blueprint leaves an empty `.blueprint/tmp`, and the next `-build` then copies the dev folder into
  `tmp/dev/` and fails with "Extension configuration file not found". That failure removes `tmp`; the build after it works.
- `-export` fails when `.blueprint/tmp` is missing (RAN 2026-12-03: "cp: target 'tmp/': No such file or directory", then
  FATAL, nothing packaged).
- So: before `-export`, create it empty as www-data (`sudo -u www-data mkdir .blueprint/tmp`); after `-export`, delete
  the package if not needed and `rmdir` the empty `tmp` so the next `-build` works.

History: from 2026-11-13 to PR 3, `tests/` was removed from exports by `private/export.sh`, run as root through the
`developerEscalateExportScript` flag, with path and identifier safety checks (see git history of this file). That
design still shipped `CLAUDE.md` and the hook itself. A real export of the PR #9 branch (RAN 2026-12-03, 23 entries)
showed `.github/` left out by the dot-folder rule, which is what PR 3 builds on.

## Terms compliance (2026-11-14)

Compliance pass against the CurseForge 3rd Party API Terms and Conditions. Not legal advice. No real CurseForge API
call was made; all API behaviour was tested with `Http::fake()`.

Sources, fetched as raw pages with curl and read in full on 2026-11-14 (READ; quotes below are exact):
- T: CurseForge 3rd Party API Terms and Conditions ("Modified on: Wed, 14 Aug, 2024"),
  https://support.curseforge.com/en/support/solutions/articles/9000207405-curse-forge-3rd-party-api-terms-and-conditions
  The page text has no printed section numbers; they come from its numbered list (1 Definitions, 2 Use of Platform API,
  3 Restrictions and Obligations of Developer, 4 Representations and Warranties, 5 Intellectual Property Rights,
  6 No Warranty, 7 Indemnification, 8 Term and Termination, 9 Effects of Termination, 10 Survival, 11 Publicity,
  12 Miscellaneous). The first paragraph of section 3 (3.1) letters two items "(d)" and two items "(e)".
- A: About the CurseForge API and How to Apply for a Key ("Modified on: Tue, 3 Dec, 2024"),
  https://support.curseforge.com/support/solutions/articles/9000208346-about-the-curseforge-api-and-how-to-apply-for-a-key
  Its link "3rd Party Developers API Terms of Service" points to T. There is no separate document behind that name.
- D: Project Distribution Toggle ("Modified on: Thu, 31 Oct, 2024"),
  https://support.curseforge.com/en/support/solutions/articles/9000207877-project-distribution-toggle
  It names no API field. `allowModDistribution` ("Is mod allowed to be distributed", boolean or null) is from the
  Mod schema on docs.curseforge.com.
- The application form itself (forms.monday.com) was not opened.

| # | Requirement (exact quote) | Where it matters | Status | Evidence / fix |
|---|---|---|---|---|
| 1 | T 3.1: Developer shall not "save or cache any data obtained through the API or SDK" | `app/CurseForgeClient.php` (all calls), `app/ModpackInstallerController.php`, `admin/controller.php`, `dashboard/ModpackInstaller.tsx` | Compliant after fix, for API responses | Was not compliant in one place: the ID check result (game and class names from CurseForge) was flashed to the session. Now rendered in the save response. Whole repo searched: no Cache, DB, Log, Storage, file or browser-storage call touches API data; the only stored value is the API key. JSON responses now send `Cache-Control: no-store`. `TermsComplianceTest` and `AdminSaveTest` fail on any write (RAN). |
| 2 | T 3.1, same quote, applied to the server pack file itself | `app/WingsPackInstaller.php` | **Unclear: needs CurseForge's answer** | The file is saved to the user's own server on request; that is the product. Behaviour unchanged. |
| 3 | T 2.3: "Upon the External App exceeding a certain quota, to be decided and updated from time to time" | `dashboard/ModpackInstaller.tsx` (search), `CurseForgeClient::get()` | Compliant after fix (quota itself is not published) | Was: one search on every page load and on every typing pause. Now: no request on page load; typing searches from 3 characters after 400 ms; Search button or Enter otherwise; an identical in-flight search is not sent twice. Calls per action: search 1, lookup 2, install 2, key save 2. No retry loops anywhere (READ). 429 gives a message with `Retry-After` and is not retried (RAN with fakes). |
| 4 | T 2.2: the API Key "is non-transferable and may not be shared with any third party. Developer may not disclose the API Key to any third party" | `admin/controller.php`, `admin/view.blade.php`, `CurseForgeClient::http()`, README | Compliant in code; distribution model needs the user's decision | No key in the repo. Entered per installation, never echoed, sent only to `api.curseforge.com` (test asserts it is not sent to the CDN hosts), not logged. Stored in the `settings` table, encrypted with the panel's APP_KEY since PR 4 (see "Key encryption"; was plain text, documented). Whether every panel admin applying for their own key is what CurseForge expects: ask CurseForge. |
| 5 | T 9: on termination "promptly delete or destroy all copies of any API Key" | `admin/controller.php` | Compliant after fix | The admin page could not remove a key (a blank save kept it). Added "Remove the saved key" (`dbForget`). Database backups are the operator's job. |
| 6 | D: authors choose whether "3rd party developers can or cannot distribute your project information and files"; A: reviewers look at "How it takes Authors' consent when it comes to third party distribution of their creations" | `CurseForgeClient::resolveModpack()`, `serverPackDownload()`, `searchModpacks()` | Compliant after fix | Was: `allowModDistribution` unused; on a missing `downloadUrl` the code made a second attempt through `/download-url`. Now: explicit `false` is refused at lookup and again at install (before the file is looked up), with a link to the project page; an empty `downloadUrl` is refused the same way and the second attempt is gone. Search results flag such packs and clicking one makes no request. RAN with fakes. Real API behaviour for such packs: not seen. |
| 7 | T 3.1: shall not "circumvent any security mechanisms of the Platform, Platform API and/or any SDK" | whole repo | Compliant | No scraping, no guessed URL patterns, no user-agent override (READ: the only hosts contacted are `api.curseforge.com` and, by HEAD, the CDN URL the API returned). |
| 8 | T 3.1: shall not "conceal your identity or geographic location when accessing the API, including accessing the API through a proxy server or VPN" | deployment, README | Unclear: operator's responsibility | The code sets no proxy. A panel whose outgoing traffic goes through a proxy or VPN would breach this. Stated in the README. |
| 9 | T 3.1: shall not "remove or obscure any copyright or other notices from the Platform, Platform API and/or any SDK" | extraction, UI | Compliant | Server packs are extracted unchanged. UI now shows authors and a link to the project page. |
| 10 | T 3.1: shall not "rent, lease, modify, copy, loan, transfer, sublicense, distribute or create derivative works of the Platform, Platform API and/or any SDK" | repo contents | Compliant | The repo contains no CurseForge code, SDK or documentation copy. Files are not re-hosted or mirrored; the archive is deleted after extraction (RAN earlier on Wings) and kept only if extraction fails. |
| 11 | T 3.1: shall not use the API "in order build any product or service that competes, directly or indirectly, with CF, CurseForge for Studios, or the Platform"; T 1: an External App must provide "substantial functionality above and beyond the functionality and materials provided through the Platform API" | the project as a whole | **Unclear: CurseForge's judgement** | Not something code can settle. |
| 12 | T 3.1: "All Platform APIs and SDKs must be used in accordance with applicable documentation." | `CurseForgeClient.php` | Compliant as far as READ | Endpoints, parameters and the 50 / 10,000 paging limits match docs.curseforge.com. |
| 13 | T 3.2(d): no External App shall "include, or transmit any virus, worm, adware, malware, or other malicious software" | install flow | Unclear | The extension passes on files CurseForge hosts and does not scan them; it does not verify hashes (Wings has no checksum endpoint). |
| 14 | T 12 (Relationship of Parties): neither party "shall hold itself out as an agent, legal representative, partner, subsidiary, joint venturer, servant or employee of the other"; T 11: Overwolf may reference the Developer and the app | README, admin view, page footer, `conf.yml` name | Compliant after fix | Added a non-affiliation line to the README, the admin page and the page footer. No logos are used. Renamed from "CurseForge Modpack Installer" to "Modpack Installer" on 2026-12-08 (owner's decision; identifier `modpackinstaller` unchanged), see "Key removal note and rename". |
| 15 | T 4(b): "all information provided to Overwolf by Developer is accurate and correct, and will be promptly updated" | README, the submitted application | Needs the user | README corrected (it contradicted itself about Wings testing, and suggested checking the terms without saying what they require). The application text was not available to compare with the code. |

Changes made in this pass (all RAN through PHPUnit with faked HTTP unless marked):
- `CurseForgeClient`: `rateLimitMessage()`; `authorNames()`, `projectUrl()` (https on curseforge.com only, else built
  from the slug), `distributionDisabled()`; `resolveModpack()` and `serverPackDownload()` refuse disabled projects with
  `DistributionDisabledException`; `/download-url` fallback removed; the 401/403 message no longer blames only the key.
- `ModpackInstallerController`: error body gains `distributionDisabled` and `projectUrl`; `Cache-Control: no-store`.
- Admin: result rendered without the session; key removal; non-affiliation line.
- React page: no request on page load, 3-character minimum, Search button, duplicate in-flight search dropped, authors
  and CurseForge links, manual-download message with link, footer line, labels and `role="alert"`.
- Tests: `TermsComplianceTest` (15 tests) and four more cases in `AdminSaveTest`. The persistence test uses real file
  cache, file session and file log drivers in a private storage directory, listens for cache, database and log events,
  and searches every stored file for marker strings from the faked responses and for the key. One test proves the
  detector notices a cache write and a log line.

Not covered by tests: the React page's request behaviour (no JS test runner in this repo; checked by type check and by
reading), Wings' own logging of the download URL, and anything about real CurseForge responses.

Open items that code cannot settle:
1. Does saving a server pack onto the user's own server count as "save or cache any data obtained through the API"
   (T 3.1), or as distribution beyond what the author's toggle allows? (CurseForge)
2. Is one key per panel installation, applied for by each administrator, the model CurseForge expects, given T 2.2? (CurseForge)
3. Quota: what volume is acceptable (T 2.3)? (CurseForge)
4. Does CurseForge see this as competing or as lacking "substantial functionality" (row 11)? (CurseForge)
5. Extension name beginning with "CurseForge" (user). **Decided 2026-12-08: renamed to "Modpack Installer".**
6. Whether a missing `downloadUrl` should stay a hard refusal; removing the `/download-url` attempt is the cautious
   reading and may refuse packs that the API would have served (user, after real-key testing). **Decided 2026-12-03:
   it stays a hard refusal** (see "Decided 2026-12-03" under "Open items").
7. The text of the submitted application versus this code (user).

## Panel dependency advisories (2026-12-03, read only)

`composer audit --locked` (with `--no-plugins --no-scripts`) on the `composer.lock` of the pterodactyl/panel tags.
- v1.15.2: 48 advisories at about 18:20 UTC, 60 at 19:43 UTC. The lockfile did not change. In between, Packagist
  published a batch of laravel/framework advisories (18 reported 2026-12-03 between 18:00 and 18:55 UTC), so
  laravel/framework went from 10 to 22. Every other package count was the same in both runs.
- v1.15.3 (2026-11-30, "security release"): its `composer.lock` and `composer.json` are byte-identical to v1.15.2, so
  it has the same 60 advisory IDs (1 critical, 13 high, 23 medium, 6 low, 17 unrated).
- All 60 are in Pterodactyl's own dependencies, not in this extension, which adds no PHP dependencies. Operators
  cannot clear them by updating the panel to 1.15.3. The reason to upgrade to 1.15.3 is its code fix
  (`DatabaseRepository`, "Fixes unescaped wildcard"). The README requires panel 1.15.3+ and Wings 1.13.0+ (raised from 1.12.3+ on 2026-12-08, see "Wings CVEs").
- No open pterodactyl/panel PR or issue updates these dependencies (searched 2026-12-03).
- Wings v1.13.6 (2026-12-01, no release notes) adds egg file-denylist checks to the file endpoints and to compression.
  The live CurseForge run below used Wings 1.13.5.

## Wings CVEs (2026-12-08; READ: GitHub advisory API)

Prompted by the weekly report of 2026-12-07 (issue #4), which asked whether CVE-2026-52855 affects the README minimum.
Fixed Wings versions per the GitHub advisories:
- CVE-2026-54593 / GHSA-8r6w-3qq5-4p4r (high; subuser upload without `file.create`): Wings 1.12.2 (panel 1.12.3). The
  README used to cite it as the reason for Wings 1.12.3+, which was wrong.
- CVE-2026-52855 / GHSA-pfvc-3p5h-x7h6 (critical; node secrets exposed through egg config-file templating): Wings 1.12.3.
- CVE-2026-52856 / GHSA-ghrq-5wpp-hxx5 (high; SFTP handshake denial of service): Wings 1.13.0.
- CVE-2026-52857 / GHSA-q6hh-gp44-4hcm (medium; parsed config files can make Wings run out of memory): Wings 1.13.0.
  Added to the README list on 2026-12-08 (owner's decision).
- Re-checked 2026-12-08 against the repository advisories (RAN: `gh api repos/pterodactyl/wings/security-advisories`
  and, for CVE-2026-54593, `repos/pterodactyl/panel/security-advisories`). All four match. Quirk: the 52855 advisory
  gives the vulnerable range as "< 1.12.2" but the patched version as 1.12.3.
Owner decided 2026-12-08: the README requires Wings 1.13.0+. None of these is in the extension's own code path; tested
versions are 1.13.5 and 1.13.6 only.

## Key removal note and rename (2026-12-08, branch key-removal-and-rename)

- Uninstalling leaves the settings rows. READ (`scripts/commands/extensions/remove.sh`, beta-2026-08 on the test
  panel): `blueprint -remove` deletes the extension's files, views, routes and `private/` folder, and touches no
  database rows; `database.migrations` is read from the stored `conf.yml` but never used during removal. So
  `modpackinstaller::api_key` stays in `settings`. README "Uninstalling" and a note on the admin page now say to press
  "Remove the saved key" first (terms T 9).
- Removal hook that exists (READ): if `.blueprint/extensions/<id>/private/remove.sh` exists (the extension's
  `data.directory` is copied to `private/`), `remove.sh` runs it with `su "$WEBUSER"` (www-data on the test panel,
  `.blueprintrc`), **not as root**; there is no escalation flag for removal (install.sh has
  `developerEscalateInstallScript` for `install.sh` only; `update.sh` also runs as the web user).
- When it runs (READ): only `RemoveExtension` in `remove.sh` calls it, reached only through `blueprint -remove`
  (`blueprint.sh:460`). `-build` runs `blueprint -add`, whose `install.sh` runs `update.sh` (not `remove.sh`) for an
  installed extension. `-upgrade` does `rm -rf .blueprint` and runs the release's `scripts/updater/update.sh`
  (READ on GitHub, `release/beta-2026-08`: copies files, checks Node), no extension hook. `-wipe` deletes only
  `.blueprint/dev` and dist types.
- Owner's decision 2026-12-08: use the hook, since it runs as the web user and only on removal. Added
  `private/remove.sh` (one `php` call with an echo fallback) and `private/forget-settings.php`, which boots the panel
  and calls Blueprint's own `dbForgetAll('modpackinstaller')` (READ: `BlueprintBaseLibrary.php:175`, deletes keys
  `LIKE 'modpackinstaller::%'`). It prints record names only, has `--dry-run`, and does no file or shell operations.
  `conf.yml` `data.directory: "private"`, `flags: ""` (no escalation). `RemovalHookTest` (7 tests, RAN) covers own
  rows only (not `modpackinstallerx::` or other extensions), dry run, nothing to delete, no values printed, the shell
  script's exact content, forbidden operations, and that `private/` holds only these two files. The README/admin
  notes stay as the fallback. Not run on the panel (it would delete the key); `blueprint -query` would now show the
  "extension scripts" warning (READ: `query.sh:36-40`). The plain run was not done on the panel (it would delete the
  key). Dry run on the panel (RAN 2026-12-08, owner's go-ahead, as www-data, filtered to the name line):
  `modpackinstaller: would delete settings records: api_key`. `RemovalHookTest` also runs the real script as its own
  PHP process in a fake panel folder with and without `--dry-run` (8 tests; breaking the flag fails it, RAN).
- No test was added for the note itself: it would only test wording.
- Build on the test panel (RAN 2026-12-08, owner's go-ahead): `.blueprint/dev` backed up to
  `/var/www/pterodactyl/.blueprint/dev.bak-20261208-part1`, replaced by `git archive 6a2077d`; no `tmp`/`lock`;
  `blueprint -build` passed; `tsc --noEmit` shows only the 2 known stock errors; `.env` still 640 after Blueprint's
  ownership reset; the installed `private/` holds `remove.sh` and `forget-settings.php` (the old `export.sh` leftover
  is gone). Headless Chromium: admin page title "Pterodactyl - Modpack Installer", heading "Modpack Installer",
  uninstall note shown. The server page could not be opened: the panel has no servers. Evidence instead: the built
  `routes.ts` has `name: 'Modpack Installer'` and no built asset contains the old title (RAN). Later check: TODO item 17,
  done 2026-12-08 in the item 11 live check (title "Part2 temp | Modpack Installer").
- Test counts: the full-suite assertion total fell from 3045 to 1920 with the new test class, while every class run
  alone has the same count as before (RAN). Cause (READ): Laravel/Testbench add Mockery's expectation count, which
  carries over between tests, to each test's assertions; the plain PHPUnit test class changes that carry-over.
- `.env` (RAN): was `www-data www-data 644` on the test panel; `chmod 640` on 2026-12-08 with the owner's go-ahead (owner
  unchanged). After it: `artisan --version` as www-data works, login page 200, pteroq active (RAN). Pterodactyl's install guide (READ,
  pterodactyl/documentation `content/docs/v1/panel/getting-started.mdx`) creates it with `cp .env.example .env` and
  runs `chown -R www-data:www-data /var/www/pterodactyl/*`, which skips dotfiles, and sets no mode. README suggests
  owner root, group the web server user, mode 640, and mentions the dotfile gap.
- Rename: `conf.yml` `name`, admin heading and README title are "Modpack Installer". The server page title was
  already "Modpack Installer". Identifier, routes, classes, settings keys and the repository name are unchanged.
  Remaining "CurseForge" mentions are about the API, links, credits and the non-affiliation line.

## Weekly report follow-ups (2026-12-08)

From the 2026-12-07 report on issue #4 (Low findings):
- Finding 3 (roadmap still said "accept EULA"): roadmap item 4 reworded.
- Finding 4 (check-then-act gap on the archive name): accepted risk, no code change. The root listing before the pull
  and the pull itself are not atomic. If the same user creates a file with the archive's exact name in between and the
  download then fails, the cleanup after the failed download deletes that file. Needs `file.create` on that server, a
  precise race and a failed download, and only affects the user's own server.
- Finding 5 (`/install` answers without `Cache-Control: no-store`): fixed. `install()` now wraps every answer, success
  and error, in `noStore()`. `InstallNoStoreTest` (6 tests, RAN) covers success, server lock busy, slots full, running
  server, unreachable node and failed download; removing the wrap fails all 6.
- Finding 6 (thumbnail `<img src>` had no client-side guard): fixed. `safeThumbnailUrl()` in the React page allows https
  on forgecdn.net / curseforge.com only, like the backend's `isAllowedDownloadUrl()`; anything else shows the empty
  placeholder. Checked by reading (no JS test runner).
- The report's two Medium findings (terms date check and PHPUnit/composer audit could not run) are about the scheduled
  run's own permissions and network, not the code.

Pre-merge check of PR #14 (head 4c9ab33), 2026-12-08:
| Step | Result | Evidence |
|---|---|---|
| Head and diff | 4c9ab33; 6 files, +152/-9 | RAN |
| PHPUnit, clean worktree | 325 tests, 3045 assertions pass; `TermsComplianceTest` + `InstallNoStoreTest` 23 pass; `composer audit --locked -d .tests`: no advisories | RAN |
| Break check | without the `noStore()` wrap exactly the 6 `InstallNoStoreTest` tests fail; restored, all pass, `git status` clean | RAN |
| `blueprint -build` (panel 1.15.3) | PASSED: exit 0, webpack compiled, no warnings; `lock` and `tmp` gone afterwards. First attempt was stopped partway and left a stale lock (lesson 3 under "Panel 1.15.3 upgrade") | RAN |
| `tsc --noEmit` | only the 2 known stock errors (`Translate.tsx`, `i18n.ts`); none in the extension | RAN |
| `route:list` | the 3 client routes (search, resolve, install). The admin path shows 5 routes (GET, PATCH, POST, PUT, DELETE), not the 2 in the phase 2 record: Blueprint's own admin routing, not changed by this PR | RAN |
| Wings | `wings version` (there is no `--version` flag): v1.13.6 | RAN |
| CurseForge terms "Modified on" | T 14 Aug 2024 2:54 PM, A 3 Dec 2024 12:06 PM, D 31 Oct 2024 11:21 AM: all unchanged, page titles match | RAN (curl) |

Browser check through nginx (2026-12-08, PR #14 build; counts toward TODO item 5, without a server start). Headless
Chromium (Playwright's headless shell, `playwright-core` driving it) logged in as the admin; temp server "PR14 temp"
(stock Forge egg like "Forge Modpack", `skip_scripts`, new allocation 25566, never started):
- Page load on "Forge Modpack": renders, footer present, no console errors, 0 extension requests on load. RAN.
- Run 1 FAILED: the Install button opens `window.confirm()` (`dashboard/ModpackInstaller.tsx:213`). Playwright dismisses
  dialogs that have no handler, so `confirm()` returned false and no `/install` request was sent. The script waited
  960 s for a response and failed. The root stayed empty and the server stayed offline (RAN). Calls: search 1 + lookup
  about 3, install 0 (INFERRED). Lesson: browser scripts must handle the confirm dialog and log progress per step.
- Run 2 PASSED (dialog text checked, then accepted). One search ("craftoria"): 200, `Cache-Control: no-store, private`,
  9 results, all 9 thumbnail `src` https on `media.forgecdn.net`. Lookup: 200, `no-store, private`, 70 versions,
  default "Craftoria - 1.37.0 (1.21.1, NeoForge)". Install: **200 in 1.4 s, `Cache-Control: no-store, private`**.
  Page: success "Installed Craftoria-Server-1.37.0.zip. ..." and exactly one warning, the size warning ("7.6 KB").
  No error text, no console errors. Root afterwards: `README.md`, `server-icon.png`, `server-setup-config.yaml`,
  `startserver.bat`, `startserver.sh` (archive removed), server `offline`. RAN.
- CurseForge calls (INFERRED from the code, no listener on the live panel): run 2 about 6 (search 1, lookup about 3,
  install 2); both runs about 10.
- Cleanup (RAN): root emptied (5 entries), temp server and allocation 25566 deleted with the panel's services; Wings
  volume and container gone; before/after snapshot identical (nodes, Forge egg, users, servers, allocations,
  subusers, 1 settings row, "Forge Modpack" `offline`). No raw API responses were kept.
- Panel left on the PR #14 build. `.blueprint/dev` holds `git archive 4c9ab33`; the previous dev folder was kept in
  `/var/www/pterodactyl/.blueprint/dev.bak-20261208` until the merge.

Merged as PR #14 (squash, 0c53108, 2026-12-08, head 8d2c946; branch kept). After the merge (RAN): main's tree equals the
PR head; `.blueprint/dev` (50 files) differs from main only in `README.md`, `.claude/CLAUDE.md` and `.github/TODO.md`,
all docs, so no rebuild. `/var/www/pterodactyl/.blueprint/dev.bak-20261208` was deleted on 2026-12-08 with the
owner's OK (RAN; `.blueprint/dev` and `.blueprint/dev.bak-20261208-part1` checked unchanged by file hashes).

## Live CurseForge run (2026-12-03, real API key)

Setup: the test VM from phase 2b (panel v1.15.2, Blueprint beta-2026-08, Wings 1.13.5), running the uncommitted
`review-fixes` code. The admin's saved key was used server-side only; it was never printed or stored. Each case went
through `ModpackInstallerController` in the panel process (permission check, install lock, CurseForge checks, CDN
redirect check, Wings pull/extract/delete), so the browser and nginx layers were skipped. Installs went into a temporary
server (Forge egg, `skip_scripts`, never started), and the root was emptied and confirmed empty between packs. Afterwards
the temporary server and its allocation were deleted with the panel's services. A before/after snapshot of
nodes, users, servers, allocations and subusers was identical. Only summaries were kept; no API response was saved.

ID check: `checkIds()` against the live API returned `ok` (game 432 = Minecraft, class 4471 = Modpacks). CONFIRMED.

| Case | Pack (project ID) | Result | Evidence |
|---|---|---|---|
| Search and pagination | popular p1/p2, query, index 9950, nonsense query | PASSED: 20 per page, no p1/p2 overlap, `hasMore` false at 9950, 0 results without error | RAN |
| 1 Install | Tensura Neo Otherworld (1478248), 176 MB | PASSED: installed in 51.1 s, archive removed. Contents are manifest format (`manifest.json`, `overrides/`), not a runnable server | RAN |
| 2 Install | SkyFactory 4 (296062), 231 MB | PASSED: installed in 69.4 s wall clock (0.7 s CDN HEADs, ~68.7 s download + extract + delete), runnable layout (`ServerStart.sh`, Forge installer) | RAN |
| 2 Timeouts | same | Fits: nginx `fastcgi_read_timeout 300`, pull 600 s, browser 15 min, `set_time_limit(900)`, no FPM `request_terminate_timeout` | INFERRED |
| 3 Install | Craftoria (1039252), 7,806 bytes | PASSED: installed in 0.9 s, archive removed. API `fileLength` = CDN `Content-Length` = 7,806. Contents: a bootstrapper (`startserver.sh` downloads ServerStarter from GitHub on first run) | RAN |
| 4 No server pack | FTB Evolution 2 (1731757) | PASSED: 422 "This modpack has no server pack…" | RAN |
| 5a Downloads disabled, lookup | NightfallCraft (1354886) | PASSED: 422 refusal with `distributionDisabled` and `projectUrl` after 1 call; no file list requested | RAN |
| 5b Downloads disabled, direct `/install` | same, server pack file ID 9330273 | PASSED: same refusal after 1 call, before any file lookup; no CDN request, nothing sent to Wings | RAN |
| 6 Permission | subuser without `file.create` | PASSED: 403 on resolve and install, 0 CurseForge calls, no CDN request | RAN |

Confirmed on real data (RAN):
- `downloadUrl` is on `edge.forgecdn.net`. Redirect chain: HEAD `edge.forgecdn.net` -> 302 (no `Content-Length`) ->
  HEAD `mediafilez.forgecdn.net` -> 200 with `Content-Length`, which equalled the API's `fileLength` on all 3 files. One
  hop, inside the allowlist and the 3-redirect limit.
- Projects with `allowModDistribution=false` that have a server pack return `downloadUrl: null` (2 projects seen).
- The resolve call costs 1 + one call per 50 files (Craftoria: 73 files, 3 calls).
- CurseForge API calls for the whole run: 27 (ID check 2, search 5, candidate scan 2, Craftoria size check 1,
  case 1 4, case 2 4, case 3 5, case 4 2, case 5a 1, case 5b 1, case 6 0). No 429 was seen.

Known limitations / follow-ups:
- a) Some files marked `isServerPack` are not runnable as is. Tensura is in manifest format; Craftoria is a 7.8 KB
  bootstrapper that downloads the server from GitHub on first run. Possible follow-up: show a warning when the extracted
  root has `manifest.json` and no server start script, or when the server pack is under ~1 MB. Not for this PR.
  Implemented in PR 5 (see "Unrunnable-pack warning").
- b) Measured ~3.5 MB/s from the CDN on this VM, so packs over ~1 GB exceed nginx's 300 s and the UI shows "may still be
  running". This puts a number on the existing timeout limitation (see roadmap item 3, polling Wings).
- c) The extension downloads the server pack only from CurseForge's CDN, but bootstrap packs (Craftoria) download
  further files from other hosts (GitHub, mod hosts) when the server is first started. The extension does not
  control that. Stated in the README.
- d) On Wings 1.13.6 the delete endpoint refuses paths on the egg's file denylist. If an egg denylists the archive's
  file name, the post-extraction delete fails, `WingsPackInstaller` ignores that, and the extension still reports
  success with the archive left in the server root. It should report a warning that the archive was left behind.
  Fixed in PR #9: the install now returns a warning (see "Install robustness").
  None of the 14 eggs on the test panel has a denylist, so this was not seen; it follows from reading the 1.13.6 code.

Wings v1.13.6 re-test (2026-12-03): Wings upgraded from 1.13.5 to 1.13.6 on the test VM (binary checksum verified
against the release's published SHA-256; 1.13.5 kept as `/usr/local/bin/wings-1.13.5.bak`). Same setup and cleanup as
above, on a fresh temporary server.
- Case 1 (Tensura Neo Otherworld): PASSED, installed in 35.5 s, same 4 top-level entries, archive removed. RAN.
- Case 3 (Craftoria): PASSED, installed in 0.5 s, same 5 files and sizes, archive removed. RAN.
- Same redirect chain and `Content-Length` values as on 1.13.5. 9 CurseForge API calls. Before/after panel snapshot
  identical. Pull and decompress handlers are unchanged in 1.13.6 (READ: v1.13.5..v1.13.6 diff); the only change on
  the extension's path is the denylist check on delete (follow-up d).

## Panel 1.15.3 upgrade (2026-12-03, test VM)

Panel upgraded from 1.15.2 to 1.15.3 on the phase 2b test VM (Blueprint beta-2026-08, Wings 1.13.6), after a fresh
Proxmox snapshot. Steps, in order:
1. `artisan down`.
2. Downloaded `v1.15.3/panel.tar.gz` (explicit version URL, not `latest`). `sha256sum -c` against the release asset digest
   `0d15913f…ded68935` gave OK.
3. Unpacked it over the panel, then ran `chmod -R 755 storage/* bootstrap/cache`.
4. `composer install --no-dev --optimize-autoloader`, `view:clear`, `config:clear`, `migrate --seed --force` (the
   seeder updated the stock eggs).
5. Backed up `.blueprint/dev` with `cp -a`.
6. Checked that `blueprint.zip/api/latest` and branch `release/beta-2026-08` (a9ffcc9) both said beta-2026-08, then
   ran `blueprint -upgrade` (same release).
7. `blueprint -build` failed; the retry passed (see lesson 2).
8. `chown`, `queue:restart`, `artisan up`.

| Check | Result | Evidence |
|---|---|---|
| Panel / Blueprint version | `1.15.3` / `beta-2026-08` | RAN |
| `blueprint -upgrade` | "Update finished!", exit 0; `.blueprint/dev` kept (41 files, equal to main) | RAN |
| First `blueprint -build` | FAILED: "Extension configuration file not found or detected." | RAN |
| Second `blueprint -build` (owner's go-ahead) | PASSED (only the no-icon warning) | RAN |
| Extension | 3 client routes; page entry has `permission: 'file.create'`; live `app/*.php` equal to main; saved key still set | RAN |
| Wings / pteroq | panel reaches Wings `v1.13.6`; `pteroq` active; login page HTTP 200 | RAN |
| PHPUnit | 260 tests, 777 assertions pass | RAN |
| Case 1, Tensura Neo Otherworld (1478248), fresh temp server | PASSED: installed in 34.9 s, same 4 root entries, archive removed, 4 CurseForge calls, same CDN chain (`edge` 302 -> `mediafilez` 200, 184,729,659 bytes) | RAN |
| Cleanup | root emptied; temp server and allocation 25566 deleted; volume gone; before/after panel snapshot identical; Forge Modpack `offline` and unchanged | RAN |

Only case 1 was re-run on 1.15.3. The other cases in "Live CurseForge run" ran on 1.15.2.

Lessons for future panel upgrades:
1. `blueprint -upgrade` takes the panel out of maintenance mode by itself. Its installer asks "maintenance while
   installing? (Y/n)" and ends with "Put application into production", so the panel went live (about 15 s here) with
   the extension removed: `-upgrade` deletes `.blueprint/extensions/*`, so its symlinks point nowhere until a build.
   Run `blueprint -build` straight after `-upgrade`, or `artisan down` again first, or expect a short live window
   without the extension.
2. `blueprint -build` after `-upgrade` can fail on a leftover `.blueprint/tmp`, the same as the known `-export` quirk
   (see "Exports leave out dev-only files"). Cause (READ): the release tree ships `blueprint/tmp/.gitkeep`, and `-upgrade` moves
   it to `.blueprint/tmp`. `-build` then runs `cp -r .blueprint/dev .blueprint/tmp`, which copies into `tmp/dev/`, finds
   no `tmp/conf.yml`, fails, and deletes `tmp`, so the next build works. Before building, check that `.blueprint/tmp`
   does not exist. If it does and holds only `.gitkeep`, remove it. Do not create it: an existing `tmp` is what breaks
   the build.
3. Stopping a tool call does not stop a sudo command that has already started (RAN 2026-12-08). A `blueprint -build`
   stopped partway leaves `/var/www/pterodactyl/.blueprint/lock` behind (an empty root file) and a half-installed
   extension: new PHP and routes, old compiled frontend. The next build then waits on that lock forever
   (`scripts/libraries/lock.sh` `lock_wait`, a 5 s loop, 0% CPU). Fix used: check that no other blueprint, webpack,
   yarn or node build process runs and that the lock is the stale file, then `sudo rm /var/www/pterodactyl/.blueprint/lock`;
   the waiting build continues by itself and reinstalls everything.

## Install robustness (2026-12-03, PR 2 of the audit plan)

What changed:
- **Server must be stopped.** `WingsPackInstaller::powerState()` asks Wings (`DaemonServerRepository::getDetails()`).
  Any state but `offline` is refused before any CurseForge request. Odd values count as "unknown" and are refused;
  an unreachable node is a clear 422.
- **At most 2 installs on the panel** (`MAX_CONCURRENT_INSTALLS`). Each holds a cache lock slot,
  `modpackinstaller:install-slot:<n>`, taken after the per-server lock. A third install gets "try again shortly" and
  makes no Wings or CurseForge call. `TermsComplianceTest` now allows exactly two cache entries during an install
  (the per-server lock and one slot), each holding only Laravel's expiry and owner token.
- **Sizes.** `CurseForgeClient::resolveCdn()` returns the final hop's `Content-Length`. `serverPackDownload()` refuses
  when it differs from the file's `fileLength`, and skips the check when either is missing. After the pull,
  `WingsPackInstaller` compares the downloaded file's size in the Wings listing with `fileLength`. On a mismatch it
  deletes the file and does not extract.
- **No overwriting.** Before pulling, the server root is listed. If an entry with the archive's exact name exists, the
  install is refused. Reason (READ, Wings 1.13.6 `downloader.go`, `filesystem.go`): Wings truncates an existing file of
  that name, and a failed download leaves its partial file. With the guard, deleting the file after a failed download
  (review #8) cannot hit a file the user owned. A cURL errno 28 timeout still deletes nothing, because Wings keeps
  downloading.
- **Delete failure (follow-up d)** after extraction: the install still succeeds, and `warnings[]` in the response
  explains it. The page shows warnings in yellow.
- **Thumbnails** must pass `isAllowedDownloadUrl()` (https on forgecdn.net or curseforge.com), or are null.
- Wings calls per install: list, pull, list (when `fileLength` is known), decompress, delete, plus 1 for the power
  state. CurseForge calls are unchanged.

Tests (RAN): 290 tests, 891 assertions. New: `WingsPackInstallerTest` (15, against a scripted Wings through stubs of
the panel's `DaemonFileRepository`, `DaemonServerRepository` and `DaemonConnectionException` in `tests/stubs`, now `.tests/stubs`) and
`InstallRobustnessTest` (15). Each change was broken on purpose once (7 variants) and the tests caught every one.
The Wings fields used (`state` from getDetails; `name`, `size`, `directory` from list-directory) were checked
read-only against Wings 1.13.6 on the test VM. RAN.

Live test on Wings (2026-12-03, owner's go-ahead; panel 1.15.3, Wings 1.13.6, PR #9 code built on the panel). Same setup
as "Live CurseForge run": a fresh temp server (Forge egg, `skip_scripts`, port 25566), calls through
`ModpackInstallerController::install()` in the panel process, root emptied between cases, then the server and its
allocation deleted with the panel's services.

| Case | Result | Evidence |
|---|---|---|
| 1 Normal install, Tensura Neo Otherworld (1478248, file 9651898) | PASSED: 200 `warnings: []` in 35.1 s; root holds the same 4 entries as before (`overrides/`, `profileImage/`, `manifest.json`, `modlist.html`), archive removed; server still `offline` | RAN |
| 2 Server not stopped | PASSED for `starting`: 422 "The server is starting. Stop it first (Console tab)..." with 0 CurseForge calls and 0 CDN requests. `running` was not reached live (see below) | RAN |
| 3 File with the archive's name already in the root | PASSED: 422 "A file or folder named TNO-SERVER-1.1.3c.zip already exists..."; the 73-byte file has the same SHA-256 before and after, and is the only root entry | RAN |
| Cleanup | volume and container gone; before/after panel snapshot identical (nodes, Forge egg, users, servers, allocations, subusers; Forge Modpack `offline`, startup unchanged) | RAN |

- Case 2 setup: Minecraft was never started and no EULA was accepted. The temp server's startup command was replaced
  by a shell line that prints the egg's "done" text and sleeps, synced to Wings, then started; it was killed after
  the check. Wings reported `starting` and never `running`: the console log showed only the image's `java -version`
  output, not the startup line, so the done text was never seen. Cause not investigated. The code treats every state
  but `offline` the same (`$state !== 'offline'`); `running` and `stopping` are covered by `InstallRobustnessTest` only.
  Wings wrote `server.properties` (53 B, the egg's config parser) on start; no `eula.txt` appeared.
- CurseForge API calls (RAN, counted per response by an HTTP client event listener): case 1: 2, case 2: 0, case 3: 2,
  total 4. CDN HEAD requests: 4 (2 each in cases 1 and 3, same chain `edge` 302 -> `mediafilez` 200, 184,729,659 bytes).
- Case 3 makes its 2 API calls and 2 CDN HEADs before refusing: the file name comes from the file lookup, and the root
  is listed only in `pullAndExtract()`.

## Key encryption (2026-12-03, PR 4 of the audit plan)

What changed:
- `app/ApiKeyStore.php` is the only code that reads or writes the key. `save()` stores `"enc:v1:" .
  Crypt::encryptString($key)` through Blueprint's `dbSet()` (Laravel's encrypter: AES-256-CBC with a MAC, keyed by the
  panel's `APP_KEY`, a fresh IV per save). `get()` decrypts. `forget()` deletes the row (`dbForget`), whatever it holds.
- Migration: a stored value without the `enc:v1:` prefix is a plaintext key from an older version. `get()` (and
  `status()`) re-saves it encrypted, then returns it. So the first search, lookup, install, ID check or admin-page view
  after upgrading encrypts it. No install script is needed.
- A value with the prefix that does not decrypt (`DecryptException`, most likely a changed `APP_KEY`) is UNREADABLE:
  treated as no usable key, never deleted or overwritten by reading, never sent anywhere. The client API answers
  422 "The saved CurseForge API key cannot be read (the panel's APP_KEY may have changed). Ask an administrator to
  enter it again." The admin page shows a warning, offers removal, and a new save replaces it.
- `CurseForgeClient` and the admin controller both build an `ApiKeyStore` from their Blueprint library. The admin
  view says the key is encrypted with the panel's APP_KEY.
- Not changed: the key is still decrypted in PHP memory for each CurseForge call, and anyone with the database and
  `.env` (APP_KEY) can decrypt it.
- Rolling back to code before this change would send `enc:v1:...` as the key: CurseForge would refuse it (401/403) until
  the key is entered again. (INFERRED)

Tests (RAN): 308 tests. New: `ApiKeyStoreTest` (13: format, fresh IV per save, admin and client library share the
record, plaintext migration through `get()`, `status()`, a search and an install, missing/empty/odd values, another
APP_KEY, garbage after the prefix, the unreadable and no-key messages, removal in every state). `AdminSaveTest` +4
(opening the page migrates and never shows the key, a migrated key passes the ID check, an unreadable key is reported
and can be replaced or removed). `CheckIdsTest` +1 (plaintext key passes the check and is encrypted). Every existing
test that reads the stored key now goes through `StoredKey::storedKey()`, which requires the `enc:v1:` format and fails
if any `dbSet()` write (logged by the fake store in `FakeDb::$writes`) ever held the key in plain text. The test bases
set a fixed test APP_KEY. Eight deliberate breakages (plaintext save, no migration, unreadable used as plaintext or
deleted, no-op removal, admin saving plaintext, client reading the raw value, lost unreadable message) are each caught;
the admin-plaintext one only after adding the write log.

Live migration on the test panel (RAN 2026-12-03, branch built on panel 1.15.3, key never printed):
- Before: the one settings row `modpackinstaller::api_key` held the key in plain text.
- `ApiKeyStore::get()` in the panel process returned the same key; afterwards the row starts with `enc:v1:`, no longer
  contains the key, decrypts to the same key, is still the only row for the extension, `status()` is ok, and a second
  read changes nothing. (A rollback that writes the original row back if any check failed was ready; it was not needed.)
- `CurseForgeClient::checkIds()` with no key passed, so with the stored, decrypted key: status `ok`. 2 CurseForge API
  calls (RAN, counted per response).
- Plaintext copies afterwards (RAN, key fed to grep on stdin, counts only): 0 settings rows, 0 files in panel `storage/`
  and `bootstrap/cache`, 0 files under `/var/lib/mysql` (data, undo and redo files), 0 Redis keys. Proxmox snapshots
  taken before the migration still hold the plaintext key (INFERRED).

## Unrunnable-pack warning (2026-12-04, PR 5 of the audit plan)

What changed (`WingsPackInstaller::setupWarnings()`, called after a successful extraction and archive delete):
- Size: when CurseForge's `fileLength` (already checked against the download) is below `SMALL_PACK_BYTES` = 1 MiB
  (1,048,576 bytes), warn: "This server pack is very small (7.6 KB), so it is probably only a starter that downloads
  the real server files from other websites when the server first starts. The pack may need extra setup before it can
  start: check its CurseForge page for server instructions." No `fileLength`: no size warning.
- Manifest: one more `list /` after the delete. A file (not a folder) named `manifest.json` (any case) and no file
  ending in `.sh`, `.bat` or `.cmd` gives: "The server root has a manifest.json file but no start script (.sh, .bat or
  .cmd). The pack may be in CurseForge's client format and may need extra setup before it can start, such as
  installing the mod loader and the mods it lists. Check its CurseForge page for server instructions."
- Warnings only: the install always succeeds. If the listing fails, the manifest check is skipped silently. Order in
  `warnings[]`: size, manifest, then the delete-failure warning. The page already shows `warnings[]` in yellow.
- Limits (by design): the root check sees files that were in the root before the install (an old start script hides
  the warning), and a pack extracted into a subfolder is not looked into. Wings calls per install: +1 listing.

Tests (RAN): 319 tests. `WingsPackInstallerTest` +11 (Tensura's real layout warns; manifest with `start.sh`,
`ServerStart.SH`, `run.bat` or `startserver.cmd` does not; no manifest; case-insensitive name; folders and `start.sh.txt`
do not count; a script already in the root counts; Craftoria's 7,806 bytes, 812 bytes and 1 MiB - 1 warn with "7.6 KB",
"812 bytes", "1024.0 KB"; exactly 1 MiB does not; no `fileLength`; all three warnings together; a failed listing after
extraction; nothing checked when extraction fails). The fake Wings now adds `extracted` entries on decompress. Three
existing tests moved from tiny sizes to a real pack size. Nine deliberate breakages (off-by-one threshold, 1,000,000
instead of 1 MiB, no size warning, no manifest warning, scripts never recognised, case-sensitive names, folders counted,
listing failure failing the install, delete warning dropped) are each caught.

Live check on Wings (RAN 2026-12-04, panel 1.15.3, Wings 1.13.6, branch built; fresh temp server with the usual setup,
root emptied between packs, server and allocation deleted after; before/after panel snapshot identical, Forge Modpack
`offline`, still 1 settings row):
| Pack | Result | CurseForge calls |
|---|---|---|
| Tensura Neo Otherworld (1478248, file 9651898), 184,729,659 bytes | 200 in 37.7 s; exactly one warning, the manifest one; root `overrides/`, `profileImage/`, `manifest.json`, `modlist.html` | 2 |
| Craftoria (1039252, file 8874371, Craftoria-Server-1.37.0.zip), 7,806 bytes | 200 in 0.7 s; exactly one warning, the size one ("7.6 KB"); root `README.md`, `server-icon.png`, `server-setup-config.yaml`, `startserver.bat`, `startserver.sh` (so no manifest warning) | 2 |
CurseForge API calls in total: 4 (RAN, counted per response); CDN HEAD requests: 4 (same `edge` 302 -> `mediafilez`
200 chain). Plus 2 for the post-merge ID check of PR #11. A normal runnable pack (no warning) was not re-run live;
that case is covered by unit tests only.

## Background install (2026-12-08, branch background-install)

Item 11 / roadmap 3, with the owner's answers to the plan (in-process after the response, Wings background pull, the
browser polls). Decisions and the status schema: `.github/SERVER-CREATION-PLAN.md`, "Decisions taken in item 11".

What changed:
- `POST /install` does the quick part in the request: permission, validation, refusal when the server's `status` is
  `installing` or `install_failed` (Wings reports `offline` during an egg install), per-server lock, slot, power state,
  CurseForge lookup and CDN check, URL check, `assertNameFree()` (its message names the file, so it is only ever in this
  response). Then it writes the job state and answers `202 {status, jobId, file}`.
- The job runs after the response through `AfterResponse` (`app()->terminating()`), in the same PHP-FPM worker:
  `WingsPackInstaller::pullAndExtract()` with `foreground: false`, polling `GET /files/pull` every 2 s, deadline 30 min
  (then `DELETE /files/pull/{id}` and the partial file is deleted), 5 failed polls in a row = stop waiting and delete
  nothing, size check, power state again, decompress, delete, setup warnings. Locks are released when the job ends.
- `GET /install/status` (`file.create`, same server, `no-store`): the job state from `InstallJobStore`, a finished job
  reported once then deleted; a running job without a heartbeat for 120 s (960 s while extracting) is reported as
  stopped and deleted. No CurseForge request.
- Job state: our own fields only (`InstallJobStore::KEYS`), messages free of CurseForge data: WingsPackInstaller writes
  generic texts, scrubs Wings' messages (`scrub()`), and the controller scrubs again. The small-pack warning no longer
  names the size; the delete-failure warning no longer names the file.
- Page: start request with a 60 s timeout, then polls every 2 s and shows the step and percent; one status request on
  page load picks up a running job. The 504 "may still be running" path is gone.
- Lock TTL 1800 -> 3000 s; the job sets `set_time_limit(JOB_TIME_LIMIT)` = 3000 s when it starts (the old 900 s is
  gone). Longest job (READ, tested as arithmetic): 15 + 30 + 1800 + 2 + 30 + 15 + 15 + 900 + 15 + 15 = 2837 s.
  PHP-FPM `request_terminate_timeout` is unset on the test VM (READ: `www.conf:392`).
- A process that dies mid-job: the job state stores its lock and slot names with Laravel's owner tokens. The first
  status read after the heartbeat limit reports the job as stopped and releases exactly those two locks
  (`Cache::restoreLock(name, owner)->release()`, only our lock names). Unread, locks expire after 3000 s, the running
  state after 3600 s, a finished result after 600 s.

Tests (RAN): 377 tests. New `InstallJobTest` (28: time limit set by the job and covering the longest job, locks
expiring unread, stale detection freeing the server and slot so a new install starts, a lock a newer install holds or
a foreign lock name left alone, lock tokens never in the status answer, unread result and dead running state expiring
by time travel; each state, read once, 10 min result TTL, heartbeat limits, old job
cannot overwrite a newer one, field allow-list, `installing` / `install_failed` refused before any lock, Wings or
CurseForge request, status needs `file.create`, per-server isolation, status makes no outside request, cap with two
held jobs, nothing scheduled on refusal). `WingsPackInstallerTest` rewritten for the background pull (deadline,
lost contact, heartbeat on failed polls, start refused or unconfirmed, server started during download, scrub).
`TermsComplianceTest` +5 (job state is the only cache write allowed and holds no canary, status answers in every state
hold no canary, failure messages and warnings that name the file or URL are scrubbed, two detector self-tests).
Test doubles: `DeferredAfterResponse` runs the job at once or holds it. Fifteen deliberate breakages (installing
refusal removed, locks released at handover, file name stored, no scrub, no cancel or no delete at the deadline, result
kept after read, status without permission or cacheable, stale never detected, no heartbeat on failed poll, no power
re-check, extra field stored, foreground pull, locks not released after a throwable) are each caught, and eight more
for the time limit and locks (stale not releasing, force-release of any owner, no lock-name check, 900 s limit, no
limit, result without TTL, lock TTL 1800, lock tokens not stored).

Build (RAN 2026-12-08, owner's go-ahead): `dev.bak-20261208-part1` deleted; `.blueprint/dev` backed up to
`/var/www/pterodactyl/.blueprint/dev.bak-20261208-part2` and replaced by `git archive e52ff60` (58 files, identical);
no `tmp`/`lock` before or after; `blueprint -build` passed; `tsc --noEmit` only the 2 known stock errors; `.env` still
640; `route:list` shows the 4 client routes including `GET .../install/status`.

Live check through Chromium (Playwright headless shell) + nginx + PHP-FPM (RAN 2026-12-08). Before snapshot: 1 node,
4 nests, 14 eggs, 2 users, 0 servers, allocation 25565 only, 0 subusers, 1 settings row. Temp server 9 "Part2 temp"
(stock "Forge Minecraft" egg 1, `skip_scripts`, owner user 1, `yolks:java_17`, never started) on new allocation 9
(port 25566).
- Page load: exactly one extension request (`install/status`, state `none`). Page title "Part2 temp | Modpack
  Installer" (settles TODO item 17). Confirm dialog text checked, then accepted.
- Craftoria 1.37.0: `/install` 202 in 0.93 s, result 2.1 s later, one warning (small pack, "under 1 MiB"); root: the
  5 pack files, no archive. Root then emptied; listing before the next pack: `[]`, server `offline`.
- SkyFactory 4 4.2.4 (about 231 MB): `/install` 202 in 0.92 s; "downloading" with 24 distinct percentages (4 to 98%)
  from 2.0 s to 50.5 s after the answer; extracting at 50.5 s; installed at 52.5 s. Verifying and cleaning up were
  each shorter than one 2 s poll. Reload at 12%: 0.1 s later the page showed "downloading (12%)" again and kept
  polling. After a reload the success text is "Installed the server pack." (the file name lives only in the page that
  started the install). No warnings; root afterwards: the runnable SkyFactory layout (`ServerStart.sh`, Forge
  installer, `mods/`, ...), no archive. All 28 status answers and every other answer had `no-store, private`.
- No console errors. CurseForge calls (INFERRED from the code): Craftoria about 6 (search 1, lookup 1 + 2 file pages
  for 73 files, install 2), SkyFactory 4 about 5 (search 1, lookup 1 + 1 for 13 files, install 2); about 11 in total.
  Status requests make none.
- Cleanup: root emptied (18 entries), server 9 and allocation 9 deleted with the panel's services by their recorded
  IDs; after snapshot identical to the before snapshot (`diff` empty, same md5). No raw API responses were kept.
- Not shown live: a pack over 300 s (skipped by the owner), the 30 min deadline, lost contact and a dead PHP worker
  (unit tests only).

## Server creation (2026-12-08, branch server-creation)

Item 16 / Part 3, with the owner's decisions from the Part 3 prompt. Design and details: `.github/SERVER-CREATION-PLAN.md`,
"Decisions taken in item 16".

What changed:
- Admin page: an "Import egg" card (Blueprint admin POST route, the only import path) and a "Create a server from a
  modpack" form (vanilla JS, values inserted with `textContent`). JSON endpoints in `routers/web.php` (Blueprint's web
  router has no auth: one group with `auth`, `auth.session`, 2FA, `AdminAuthenticate`, plus a `root_admin` check in
  `AdminCreateController`).
- `ServerCreationRun`: all refusals before creation (allocation on the node and free, manifest format from the zip
  directory read by Range requests, bootstrap confirmation, no server pack, distribution disabled, cap), then
  `ServerCreationService`, 202 with a run ID; after the response: wait for the egg install (15 min), power state, the
  Part 2 install, start script detection (`StartScriptDetector`; one = set via `StartupModificationService` at admin
  level, none/several = left empty with a message). Rule (READ, owner-approved 2026-12-08): candidates are root files
  (not folders) whose name, ignoring case, is in `StartScriptDetector::NAMES` (startserver, serverstart, start,
  start-server, start_server, server-start, server_start, launch, launchserver, launch-server, run, runserver,
  run-server, each `.sh`) and match the egg variable's pattern (lower-case `.sh`). Helpers (Install.sh, settings.sh,
  install_java.sh, ...) are not in the list, so they never count. Exactly one candidate is set; zero or two or more
  leave the variable empty. Real layouts from part B (SkyFactory 4 -> ServerStart.sh, Prominence II -> start.sh,
  Craftoria -> startserver.sh, Tensura -> none) and two-known-names cases are in `PackChecksTest`; the run's
  none/several message in `ServerCreationTest`. `test_the_list_of_start_names_is_exactly_this` pins the list. Never starts the server, never touches the EULA. A failed run keeps
  the server; `deleteServer()` needs a failed run and the typed name.
- Range read failure (owner, 2026-12-08): only a manifest confirmed by the Range read refuses. Any other failure
  creates the server with `contentsChecked: false` and a note on the form; after the install, a root `manifest.json`
  without a start script fails the run (deletable, start script untouched). ZIP64 (READ + tests): the reader follows the
  ZIP64 locator and end record when the classic end record holds 0xFFFF / 0xFFFFFFFF; more than 100,000 entries or a
  directory over 4 MiB, a ZIP64 marker without its records, or a garbled end record throw, so they take the "could not
  be checked" path. The end record is the last signature whose comment length reaches the file's end.
- Egg `app/eggs/modpack-server.json` ("Modpack server pack", 6 yolks images, `bash ./{{START_SCRIPT}}`; install
  container `ghcr.io/pterodactyl/installers:alpine`, the same as the stock Minecraft eggs).
- Server page: `/resolve` versions gain `fitWarnings[]` (loader vs egg name, Minecraft version vs Java image), shown
  under the version select; never blocks, never stored.
- Shared cap: creation takes the same 2 panel-wide slots as server-page installs.

Tests (RAN): 468 tests, 4178 assertions after the Range change (460 before it). New: `ServerCreationTest` (32), `AdminRoutesTest` (7), `ModpackEggTest` (8),
`PackChecksTest` (23), `ZipListingTest` (14, real zips and hand-made ZIP64 through a fake Range-capable CDN), `FitWarningsTest` (3),
`TermsComplianceTest` +4 (server data, run state, status answer and refusals hold no canary; detector self-test).
Test doubles: `FakePanel`, `FakeZipListing`, middleware stubs. 31 deliberate breakages (allocation checks, pack-type
rules, server name/description from the pack, install_failed, deadline, automatic delete, delete without name or for a
good run, scrub, locks, two start scripts, skip_scripts, image list, route middleware, a route outside the group,
controller guard, egg import on page load / duplicate / for non-root, extra run field, stale detection, fit warning,
Java table, 200 instead of 206, zip host check, scripts in folders, user-editable variable, unshared cap) are each
caught; the 200-instead-of-206 one only after adding a test with a bogus Content-Range. Eight more for the Range change
(unchecked pack refused again, no after-install manifest check, such a run not deletable, folders read as files,
`contentsChecked` always true, ZIP64 ignored, no entry cap, no comment-length check) are each caught, the last two only
after a folder-named-`start.sh` test and a hand-built comment (libzip refuses a comment holding the signature).

Live check, first part (RAN 2026-12-08, build b6c8774): before snapshot (node 2, 14 eggs, 0 servers, allocation 2 =
25565 only, 1 settings row); allocation 10 (25566) created; "Import egg" made egg 15 in the Minecraft nest (alert
shown, button became "Update egg"); Tensura Neo Otherworld refused with 422 "client format ... No server was created."
after 0.9 s, and afterwards no P3 server, allocations 2 and 10 free, no `modpackinstaller:*` key in Redis. Found: the
form selected `java_25` while its hint proposed `java_21`, because `lookup()` called `versionChanged()` before
`loadOptions()` rebuilt the image list. Stopped before creating servers; fixed in the view (order swapped) with a
source-order test that fails on the old view (RAN). Needs a rebuild before the creations.

Live check, second part (RAN 2026-12-08, rebuilt with a24a7de: `blueprint -build` passed, `tsc` only the 2 stock
errors; the browser script refused to press Create unless the selected image and the hint both named the expected one):
| Server (ID, allocation) | Form before Create | Database after | Times |
|---|---|---|---|
| P3 SkyFactory (10, allocation 2 = 25565) | `java_8` selected, hint `java_8` | image `java_8`, `START_SCRIPT=ServerStart.sh`, egg 15, our description, `external_id` null | 202 in 1.0 s; egg install wait about 58 s; download about 46 s; done at 109 s; no warnings |
| P3 Craftoria (11, allocation 10 = 25566) | `java_21` selected, hint `java_21`; first Create 422 with the starter text and the box shown, second (box ticked) 202 | image `java_21`, `START_SCRIPT=startserver.sh` | 202 in 0.6 s; egg install wait about 64 s; done at 72 s; one warning (small pack) |
Both `offline` afterwards (client API `resources`), never started; no EULA touched. Redis afterwards: only the two
`modpackinstaller:create:<runId>` run states (locks released). Every admin endpoint answered `no-store, private`.
Server page of P3 SkyFactory (modpack egg, Java 8), lookups only, 0 install requests: Craftoria showed exactly "This pack
is for Minecraft 1.21.1, which usually runs on Java 21, but this server's image uses Java 8. The pack may not start;
an administrator may need to change the server's Docker image." (no loader warning: the modpack egg runs any loader);
SkyFactory 4 showed none. CurseForge API calls (INFERRED from the code): SkyFactory 4 creation 4, Craftoria creation 7
(lookup 3, two create attempts 2 each), the two server-page lookups 5; 16 in this part, 20 with the Tensura part,
28 with part B. Cleanup pending the owner's go-ahead.

Cleanup (RAN 2026-12-08, owner's go-ahead, each script accepting only the recorded IDs and checking name/usage first):
servers 10 and 11 deleted with `ServerDeletionService` (both `offline` before), allocation 10 with
`AllocationDeletionService`, egg 15 with `EggDeletionService` (0 servers using it; its 1 variable went with it), the
`modpackinstaller::egg_id` row (only `api_key` left), and the two run states (`Cache::forget`). After snapshot identical
to the before snapshot (`diff` empty, same md5). Wings volumes were not checked separately. The panel's `.blueprint/dev`
holds a24a7de (later commits change docs only); `dev.bak-20261208-part3` is kept until the merge.
Merged as PR #19 (squash, 3e0b33f, 2026-12-08). After the merge (RAN): main's tree equals the PR head;
`dev.bak-20261208-part3` deleted (owner's go-ahead); `.blueprint/dev` (79 files) differs from main only in
`.claude/CLAUDE.md` and `.github/TODO.md` (dev-only docs, not shipped), so no rebuild; branch `server-creation`
deleted locally and on GitHub.
The Range question is settled (part B: mediafilez.forgecdn.net answers 206 with Content-Range).

## Selected-pack card (2026-12-08, item 18, branch selected-pack-card)

Owner's item A of the create-form to-dos (`.github/TODO.md` item 18). Only `admin/view.blade.php` changed; no backend change
(READ: `/admin/resolve` already returns `modpack.{id,name,authors,projectUrl}` and per version `minecraft`, `loaders`).

What changed:
- After a lookup the pack is shown as a "Selected pack" card (`#mpi-selected`, inside `#mpi-form`): name, "by" authors
  ("Author not listed" when empty), Minecraft version and loader of the selected version ("not found" / "not named by
  the pack" when missing), a "CurseForge page" link only for `https://(www.)curseforge.com/...`, and "Change pack".
  All values set with `textContent`.
- While a pack is selected the search (`#mpi-search-block`: box, buttons, results) is emptied and hidden. "Change pack"
  (`changePack()`) clears the selection, shows an empty search and focuses it. A failed lookup also clears the selection.
- `create()` refuses, with "Select a pack first: search, then pick one from the list." and no request, unless a pack
  is selected, no lookup is running, the search is hidden and its box is empty. It always sends `state.pack.id`.
- One lookup at a time (`state.busy`); search results that arrive after a pick are dropped. When a run ends (done,
  failed or unknown) the form goes back to an empty search; the delete box is unchanged.

Tests (RAN): 474 PHPUnit tests (+3 in `ModpackEggTest`: no card without the egg; the card's elements, with the card
inside the form and the search outside it; the script's guard lines). New dev-only browser test `.tests/browser/`
(`playwright-core` 1.56.1 pinned, Node's `node:test`): PHPUnit renders the real view (`MPI_DUMP_VIEW=1` writes
`.tests/browser/out/admin.html`, gitignored), headless Chromium loads it and every request is faked (unknown requests
and page errors fail the test). 9 cases: nothing requested on load; card after a pick with search hidden and empty;
card follows the version; Change pack (empty, focused search; Create sends nothing; searching again works); lookup by
ID with a non-https link hidden; failed lookup; second click during a lookup ignored; Create refuses with search text or
an open search and otherwise sends the card's pack; search hidden during a run and back empty after it. HTML in names
and authors renders as text. Run: `npm ci --prefix .tests/browser && npm test --prefix .tests/browser` (about 6 s).
Six deliberate breakages (search not hidden, box not cleared, create guard removed, Change pack keeping the pack, card
not following the version, no busy flag) each fail it; Change pack keeping the pack only after adding "searching again
works" (with the pack kept, `search()` returns early). First run hung: a locator never matched and Playwright's 30 s
default wait outlived the test; now 5 s per step and `--test-timeout=60000`.

Live check (RAN 2026-12-08, owner's go-ahead): panel state before: no servers, egg 16 "Modpack server pack" and the
`modpackinstaller::egg_id` row present (imported after the item 16 cleanup, not by this session), allocation 2 free.
`.blueprint/dev` backed up to `/var/www/pterodactyl/.blueprint/dev.bak-20261208-item18`, replaced by `git archive afcaf99`
(83 files, identical), `blueprint -build` passed (only the no-icon warning), `tsc` only the 2 stock errors, `.env` still
640. Headless Chromium as the admin, `/create` and `/runs` blocked at the browser as a safety net (never hit):
| Check | Result |
|---|---|
| Page load | 0 extension requests; title "Pterodactyl - Modpack Installer" |
| Search "SkyFactory 4", pick it | card "SkyFactory 4", "by darkosto, Blargerist, Firstnecron", 1.12.2, "not named by the pack", CurseForge link; search block and box hidden, box empty, results empty; version 4.2.4, image java_8 |
| Oldest of 12 versions (4.0.1) | card still 1.12.2 / not named (same for all its versions, so "card follows the version" is shown by the browser test only) |
| Change pack | form hidden, search shown, box empty and focused, card emptied, Create hidden |
| Type "Craftoria" (no search), press Create (scripted click) | 0 requests, 0 dialogs, red "Select a pack first: search, then pick one from the list." |
| Look up 1039252 | card "Craftoria", "by TeamAOE", 1.21.1, NeoForge; version 1.37.0, image java_21; search hidden and empty |
Extension requests: search 1, resolve 2, options 2, all 200 with `no-store`; no console errors. CurseForge API calls
(INFERRED from the code): search 1, SkyFactory 4 lookup 2, Craftoria lookup 3 (73 files), 6 in total. No server was
created. Snapshot (`state3.php`: P3 servers, the modpack egg, allocations, extension settings and cache keys) before
and after: identical (`diff` empty, same md5). The backup is kept until the merge.

## Open items (audit of main 594bf03 and the test VM, 2026-12-03; decisions of the same day)

**Remaining work for Claude/code is tracked in `.github/TODO.md`** (status, size, planned PR, link back here). This
section keeps the details, decisions and history; update both when an item changes. Owner-only items are not kept in
a file: they are listed in an "Owner to-do" block at the end of every task report.

Evidence: RAN = executed, READ = code or docs read, INFERRED = reasoned. "Review #n" = the 13 fixes from the
2026-11-14 review (session transcript; groups A/B/C). Only group A (#1-5, #10) shipped, in PR #6. Groups B and C were
never run until the PRs below.

Planned PRs, in this order, one at a time (each waits for the owner's merge):
1. Docs (this PR): README accuracy, stale CLAUDE.md notes, the Mojang line, the author, the PHP-FPM note, this section.
2. Install robustness: merged as PR #9 (eb685d3, 2026-12-03; see "Install robustness" above).
3. Export hook removal (review group B, approved 2026-11-14 and again 2026-12-03): delete `private/export.sh` and the
   `developerEscalateExportScript` flag, and rename `tests/` so a plain `blueprint -export` leaves it out. Prove it with
   a real export: no test folder and no root script in the package. Implemented on branch `export-hook-removal`, with
   `CLAUDE.md` moved to `.claude/CLAUDE.md` so it no longer ships either (see "Exports leave out dev-only files").
   Merged as PR #10 (2026-12-03), with the owner's go-ahead.
4. Key encryption (review #12). Merged as PR #11 (7303c53, 2026-12-04); after the merge the panel built from main
   still passed the ID check with the encrypted key (RAN, 2 calls). The key is stored by Blueprint's `dbSet()` as PHP `serialize()`d plaintext in
   `settings` (RAN: the stored value contains the key verbatim). Use Laravel `Crypt` on save and decrypt on read, keep
   reading old plaintext values, and treat a `DecryptException` as "no key, re-enter". "Remove the saved key" must still
   delete the row. Add tests for migrating a plaintext key. Before merging, show on the test panel that the saved key
   still works after migration (the ID check passes; the key is never printed). See "Key encryption" above.
5. Unrunnable-pack warning (follow-up a): warn, never block, when the root has `manifest.json` and no start script, or
   the archive is under about 1 MB. Merged as PR #12 (9a4c52b, 2026-12-04; see "Unrunnable-pack warning").

Not yet verified (tests, no code; deferred by the owner):
- A real pack through the browser, nginx and PHP-FPM (the live run called the controller in-process), and a server
  start after install (EULA, Java image, startup command). Accepting the EULA must stay the user's own action.
- Half-extracted state after a failed extraction: Wings 1.13.6 checks disk space, then writes entry by entry with no
  rollback (READ: `server/filesystem/compress.go`, `router/router_server_files.go:490-502`). Documented in the README;
  not reproduced.
- PHP-FPM: `pm.max_children = 5` on the test VM (RAN: `/etc/php/8.5/fpm/pool.d/www.conf:127`). Each install holds a
  worker for up to 900 s. Documented in the README; PR 2 adds the 2-install cap. Not load-tested.
- Packs over about 1 GB pass nginx's 300 s at the measured ~3.5 MB/s. The real fix is roadmap item 3 (polling Wings),
  implemented on branch `background-install`; live check pending.

Owner's own items:
- Questions for CurseForge (T 3.1 saving, distribution classification, key per installation, quota, competing or
  "substantial functionality", bootstrap packs): see "Open items that code cannot settle" under "Terms compliance".
  The owner will send them. No answer recorded yet.
- Mojang's usage guidelines also say to "make it clear" who is responsible for the product, who the publisher is, and
  whom to contact, adding that "chat and forum links are not acceptable methods". The README names the repository and
  SECURITY.md, but no contact method; the owner decides what to add.

Decided 2026-12-03:
- Author in `conf.yml`: "bepis" (PR 1).
- Mojang line: "NOT AN OFFICIAL MINECRAFT PRODUCT. NOT APPROVED BY OR ASSOCIATED WITH MOJANG OR MICROSOFT." in the
  README, the admin view and the page footer (PR 1). Source: Minecraft Usage Guidelines, "Prominently include the
  disclaimer similar to the following: “NOT AN OFFICIAL MINECRAFT [PRODUCT/SERVICE/EVENT/etc.]. NOT APPROVED BY OR
  ASSOCIATED WITH MOJANG OR MICROSOFT” on your product, listing, description, website/webpage, and all other related
  materials." Read from the Internet Archive copy of https://www.minecraft.net/en-us/usage-guidelines captured
  2026-12-03 19:05 UTC, because minecraft.net did not answer from the test VM. The page shows no "last updated" date.
- Bootstrap packs fetching from other hosts (follow-up c): the README line is enough. PR 5's warning covers the UI.
- Missing `downloadUrl` stays a hard refusal (terms open item 6). Live evidence (RAN, "Live CurseForge run"): the 2
  projects seen with `allowModDistribution=false` that have a server pack both returned `downloadUrl: null`, so an
  empty URL matches the author's refusal on real data. No `/download-url` attempt and no other way to get the file.
- PR #9 may merge with case 2 of its live test reaching only `starting`; a live `running` check is a later item
  (`.github/TODO.md` item 6).
- Review #13: done except the docs fixes in PR 1. Optional polish (Space on a result, `aria-live`) is not planned.

Done 2026-12-03:
- Secret scanning and push protection turned on (RAN: `security_and_analysis`); 0 secret-scanning alerts.
- Cleanup: merged branches deleted locally and on GitHub; `/usr/local/bin/wings-1.13.5.bak` removed (Wings 1.13.6
  still active); the leftover `python3 -m http.server` on 192.168.178.133:8000 stopped (port closed); `/tmp` test and
  build leftovers and old session folders removed; `.blueprint/dev` synced to 594bf03. `/etc/sudoers.d/claude-test`
  kept on purpose (the owner still uses the VM).
- Issue #4 (weekly check): the routine's prompt has no stale references. The 2026-11-30 report (main 9e6f537) predates
  PRs #5-#7, so its findings on LICENSE, the install lock, the `basename` null check, the website, live ID
  confirmation, branch protection, Dependabot, SECURITY.md and the README minimum versions are resolved.
- Review #1-5 and #10 (PR #6); #6 and #7 (PR #3, with "no cache" instead of the short cache, and the `/download-url`
  fallback removed, so its 403 message is obsolete); #9 (activity log) skipped on purpose.
- No stored API data: the only `Cache::` use is the install lock (`ModpackInstallerController.php:95`); no Log,
  Storage, session, DB or browser-storage writes in app/admin/routers/dashboard (READ). `TermsComplianceTest` has 17
  tests and passes.
- No proxy or VPN (RAN): no proxy variables for the shell or for PHP as www-data, none in the panel `.env`, no
  tun/wg/VPN interface or service, no NAT redirect, and the default route goes straight to the LAN gateway.
- Key copies on the VM (RAN, counts only): 1 DB row, 0 in Redis, 0 in 95 panel storage/log/cache files, binlog and
  general log off, no SQL dumps. Proxmox snapshots taken after the key was saved also hold it (INFERRED). On
  termination: remove the key on the admin page and delete those snapshots.
- Repo: public, MIT, main protected (PR required, admins included, no force push or delete), private vulnerability
  reporting on, Dependabot alerts on (0 open, 22 fixed), 0 advisories, no releases or tags, no workflows.

## Conventions

Test panel rules (owner, 2026-12-08):
- The test panel has no servers since 2026-12-08: the owner deleted "Forge Modpack" by accident, and "PR14 temp" and
  allocation 25566 were the PR #14 check's planned cleanup. Allocation 25565 exists, unassigned. Create temp servers for
  live checks only as a task describes, after asking.
- "Confirm Forge Modpack is unchanged" means: compare the before and after panel snapshots.
- Only one Claude session changes the test panel at a time. Before creating or deleting anything on the panel, check
  that no other session is doing panel work, and tell the owner if one is.
- Temp servers and allocations are deleted only by the exact IDs recorded when they were created; show the owner
  those IDs before deleting.

Code rules:

- Never expose the API key to the browser. All CurseForge calls stay server-side.
- Never pass user-supplied URLs to Wings. Only URLs returned by CurseForge on allowed hosts.
- Require `file.create` permission on every endpoint.
- Errors returned to the UI are `{ "error": "<message>" }` with HTTP 422.
- **No caching or storing of CurseForge API data.** Nothing from an API response may be written to the cache, the
  database, files, the session, logs, queue payloads or browser storage. No automatic retries, and no API request that
  is not started by a user action. `.tests/Unit/TermsComplianceTest.php` enforces this; keep it passing.
- Honour the author's distribution setting at lookup and at install. Never look for another way to get a file that
  CurseForge does not hand out (no scraping, no guessed URLs, no spoofed user agent).
- Do not try to engineer around a CurseForge term. If a term blocks a feature, stop and ask the user.

## Roadmap (after it works)

1. Optional "backup before install" using Pterodactyl's backup service.
2. Optional wipe of the server root (with confirmation and disk-space check).
3. Poll Wings for pull status instead of a blocking `foreground` pull. Done, merged as #18 (see "Background install").
4. Per-egg handling: set Java version, adjust startup command for Forge/NeoForge/Fabric. Accepting the EULA stays the
   user's own action: at most a prompt the user confirms, never automatic.
5. Fewer CurseForge calls, without caching (the API terms forbid saving or caching API data; see "Terms compliance").
