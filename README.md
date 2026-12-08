# Modpack Installer (Pterodactyl / Blueprint extension)

Installs Minecraft modpack server packs from CurseForge, using the CurseForge API. Adds a "Modpack Installer" page to
each server in Pterodactyl. A user searches for a Minecraft modpack (or pastes a CurseForge modpack URL, slug or
project ID), picks a version, and the extension has the server's own node (Wings) download the modpack's official
**server pack** from CurseForge onto that server and extract it.
It downloads the server pack only from CurseForge's CDN. Some server packs (bootstrap types, such as Craftoria's) download further files from other hosts when the server is first started; the extension does not control that.

This extension is an independent project. It is **not affiliated with, endorsed by or sponsored by CurseForge or
Overwolf**. "CurseForge" is used only to say which service it talks to. See [Terms and compliance](#terms-and-compliance).

**NOT AN OFFICIAL MINECRAFT PRODUCT. NOT APPROVED BY OR ASSOCIATED WITH MOJANG OR MICROSOFT.**

**Status: v0.1. Builds and runs on Pterodactyl panel 1.15.3 + Blueprint beta-2026-08 + Wings 1.13.6.** Tested against the
live CurseForge API on 2026-12-03 on panel 1.15.2: search, installs of 3 real packs, a pack without a server pack, a pack
with downloads disabled, and the permission check. On panel 1.15.3 the build, the test suite and the install of one real
pack were re-run. See `.claude/CLAUDE.md` ("Live CurseForge run").

## Scope (deliberately small)

- Only modpacks that ship an official server pack (`serverPackFileId` set).
- Input is a search (most popular first, paginated), or a project ID, slug or URL as a fallback.
- Nothing is requested from CurseForge when the page opens. Typing searches after a pause from 3 characters; the
  Search button (or Enter) searches right away, and with an empty box lists the most popular packs.
- Search results and the version view show the pack's authors and a link to its CurseForge page.
- Packs whose author has disabled third-party distribution are not downloaded. The page says so and links to the
  pack's CurseForge page for a manual download.
- The "server pack" badge in search results only reflects the pack's `latestFiles`; it can be absent for a pack that has older server packs. Selecting a pack checks the file list, up to 250 files (5 requests of 50). For a pack with more files, older server packs can be missing from the version list; if none is found in the first 250, the error says so.
- No loader installation or startup command changes on the server page. The server pack's own scripts/egg handle
  that. The version list warns (never blocks) when the pack's loader or Minecraft version does not fit the server's
  egg or Java image; a pack that names no loader gives no loader warning.
- Admins only: [create a server from a modpack](#admin-create-a-server-from-a-modpack) on the extension's admin page.

## Admin: create a server from a modpack

Root administrators can create a new server from a modpack on the extension's admin page (Admin > Extensions >
Modpack Installer). Normal users never see this; the endpoints carry the panel's admin middleware.

1. **Import the egg** with the "Import egg" button (nothing imports it otherwise). It goes into the Minecraft nest as
   "Modpack server pack": an install script that does nothing, a startup command `bash ./{{START_SCRIPT}}`, and the
   images `ghcr.io/pterodactyl/yolks` Java 8, 11, 16, 17, 21 and 25. Pressing the button again updates it in place.
   **Uninstalling the extension does not remove the egg**; delete it under Admin > Nests > Minecraft if no server uses it.
2. **Fill in the form**: the pack (search, or URL/slug/ID). The picked pack is shown as a "Selected pack" card (name,
   authors, Minecraft version and loader of the chosen version, link to its CurseForge page); the search box is emptied
   and hidden while a pack is selected, and "Change pack" brings it back. Only the pack on the card can be submitted.
   Then the version, a server name you type (never taken from the
   pack), the owner (username or e-mail), the node, a free allocation on that node (no new allocations are made), RAM,
   disk and CPU limits, and the Java image. The image is proposed from the pack's Minecraft version (1.16.5 and older:
   Java 8; 1.17.x: 16; 1.18 to 1.20.4: 17; 1.20.5 to 1.21.x: 21; 26.1 and newer: 25) and can be changed.
3. **Checks before anything is created**: the allocation must be on the chosen node and free; the pack must have a
   server pack and allow third-party downloads; the archive's file list is read from CurseForge's CDN (HTTP Range
   requests for the zip directory only) and a pack in CurseForge's client format (a root `manifest.json` and no start
   script) is refused. If the list cannot be read (the CDN ignores Range requests, a network error, an archive the
   reader does not handle), the server is created anyway, the form says the pack could not be checked up front, and the
   check after the install decides: a client-format pack then ends the run as failed with the delete button. A very small pack (under 1 MiB, a starter that downloads the real server from other websites on
   first start) needs a ticked confirmation.
4. **The run**: the server is created with the panel's own service, the panel's (empty) egg install runs and the run
   waits for it (up to 15 minutes; a failed egg install stops the run), then the pack is installed as on the server page
   (background download with progress), then the start script is detected in the server root. Rule: a file
   (not a folder) directly in the root whose name, ignoring case, is one of these known start names: `startserver.sh`,
   `serverstart.sh`, `start.sh`, `start-server.sh`, `start_server.sh`, `server-start.sh`, `server_start.sh`,
   `launch.sh`, `launchserver.sh`, `launch-server.sh`, `run.sh`, `runserver.sh`, `run-server.sh` (and ending in a
   lower-case `.sh`, as the egg variable requires). Other scripts (helpers such as `Install.sh`, `settings.sh`,
   `install_java.sh`) are never candidates. Exactly one known start name found: it is set as the egg's "Start script"
   variable (SkyFactory 4: `ServerStart.sh`; Prominence II: `start.sh`). None, or more than one: the variable stays
   empty and the page says to set it on the server's Startup page.
5. **The server is never started and the Minecraft EULA is never accepted.** Starting it, and accepting the EULA, stay
   the owner's own actions. If any step after creation fails, the server is kept and the page offers a "Delete this
   server" button (type the server's name to confirm). It is never deleted automatically.

The server gets no CurseForge data: its name is typed by the admin, its description is a fixed line of ours, and the
start script variable comes from the server's own files. The run's state in the panel's cache holds only our own values
(IDs, step, our messages) and expires an hour after the run ends.

## Layout

| Path | Purpose |
|---|---|
| `conf.yml` | Blueprint extension manifest |
| `admin/` | Admin page for the CurseForge API key |
| `app/CurseForgeClient.php` | CurseForge API wrapper (namespace `Pterodactyl\BlueprintFramework\Extensions\modpackinstaller`, symlinked by Blueprint) |
| `app/CurseForgeException.php` | CurseForge errors shown to the user as `{"error": ...}` |
| `app/ModpackInstallerController.php` | `search`, `resolve` and `install` endpoints |
| `app/ApiKeyStore.php` | Reads and writes the API key, encrypted with the panel's `APP_KEY`; encrypts a key saved as plain text by older versions |
| `app/IdCheckResult.php` | Result of the game/class ID check run when an admin saves an API key |
| `app/DistributionDisabledException.php` | Raised when the author has disabled third-party distribution; carries the project page URL |
| `app/WingsPackInstaller.php` | Has Wings pull the archive into the server root, extract it, then delete the archive |
| `app/InstallException.php` | Download or extraction errors from Wings, shown to the user as `{"error": ...}` |
| `routers/client.php` | Server-scoped routes |
| `routers/web.php` | Admin-only JSON routes for server creation (`/extensions/modpackinstaller/admin/...`); every route sits in one group with the panel's admin middleware |
| `app/AdminCreateController.php`, `app/ServerCreationRun.php`, `app/CreateRunStore.php` | Admin server creation: endpoints, the run (checks, create, wait for the egg install, install, start script), its state |
| `app/PanelGateway.php` | The panel models and services the creation flow uses (users, nodes, allocations, eggs, server create/delete, startup variable) |
| `app/ModpackEgg.php`, `app/eggs/modpack-server.json` | The "Modpack server pack" egg and its import/update |
| `app/ZipListing.php` | Reads a server pack's file list from the CDN with Range requests (manifest-format check before creating a server) |
| `app/JavaPicker.php`, `app/LoaderCheck.php`, `app/StartScriptDetector.php` | Java image from the Minecraft version; loader/Java fit warnings; start script detection |
| `private/remove.sh`, `private/forget-settings.php` | Removal hook: on `blueprint -remove`, deletes the extension's own settings rows (the saved key). Runs as the web server user |
| `dashboard/` | React page and `Components.yml` registration (this directory is `dashboard.components`) |
| `.tests/` | Dev-only PHPUnit harness (`Http::fake()`, no network): `composer install -d .tests && .tests/vendor/bin/phpunit -c .tests/phpunit.xml` |
| `.tests/browser/` | Dev-only browser test of the admin create form: the real view rendered by PHPUnit, headless Chromium (`playwright-core`), every request faked. `npm ci --prefix .tests/browser && npm test --prefix .tests/browser` (needs the PHPUnit harness installed, and once `npx --prefix .tests/browser playwright-core install chromium-headless-shell`) |
| `.claude/CLAUDE.md` | Project instructions for Claude Code, and the record of what was tested and decided |
| `.github/TODO.md` | Remaining work |

The three dot folders are dev-only. `blueprint -export` skips top-level dot folders, so they are never in a
`.blueprint` package, and no export hook or root script is needed. The package holds `admin/`, `app/`, `dashboard/`,
`private/`, `routers/`, `conf.yml`, `LICENSE`, `README.md` and `SECURITY.md`.

## Install (dev)

Requires Pterodactyl panel **1.15.3 or newer** (security release) and Wings **1.13.0 or newer**. Older Wings versions
have known security flaws: CVE-2026-54593 (subusers could upload without `file.create`, the permission this extension
relies on; fixed in Wings 1.12.2), CVE-2026-52855 (node secrets exposed through egg configuration files; fixed in 1.12.3),
CVE-2026-52856 (SFTP denial of service; fixed in 1.13.0) and CVE-2026-52857 (configuration files can make Wings run out of
memory; fixed in 1.13.0). Tested with Wings 1.13.6.

1. Install Blueprint on your panel and enable developer mode.
2. Copy this repo into the panel's Blueprint dev folder (`.blueprint/dev`), then run `blueprint -build`.
3. Open Admin > Extensions > Modpack Installer and enter **your own** CurseForge API key (apply for one
   with CurseForge; do not use someone else's). Saving checks the hardcoded game ID (432, Minecraft) and class ID
   (4471, Modpacks) against CurseForge and shows the result; a warning does not stop the key from being saved.
   The same page can remove the saved key.
4. Open a server and use the "Modpack Installer" page.

## Uninstalling

**Press "Remove the saved key" on the admin page (Admin > Extensions > Modpack Installer) before you remove the
extension.** Blueprint's `blueprint -remove modpackinstaller` deletes the extension's files, but not its rows in the
panel's `settings` table. The CurseForge API terms require you to "promptly delete or destroy all copies of any API
Key" when your access ends.

The extension also ships a removal hook, `private/remove.sh`. Blueprint runs it only for `blueprint -remove`, as the
web server user (not root), and it deletes this extension's own `settings` rows (keys starting with
`modpackinstaller::`) through Blueprint's `dbForgetAll()`. It deletes no files. Rebuilds, updates and
`blueprint -upgrade` do not run it. Blueprint lists the extension as using "extension scripts" because of this hook.
Removing the key on the admin page first still matters: if the hook fails, the key stays.

To check that the key is gone, query the panel database (the database is named `panel` in Pterodactyl's install
guide; use yours):

```bash
mysql -u root -p panel -e "SELECT \`key\` FROM settings WHERE \`key\` LIKE 'modpackinstaller::%';"
```

It should print nothing. If it still lists `modpackinstaller::api_key` after the extension is gone, delete that row.
Database backups and VM snapshots taken while a key was saved still contain it (encrypted); delete those too.

## API (all under `/api/client/extensions/modpackinstaller/servers/{server}`)

All endpoints are POST, require the `file.create` server permission, and return errors as
`{"error": "..."}` with HTTP 422 (403 for a missing permission). The CurseForge key never leaves the panel.
Only one install runs per server at a time, and at most 2 on the whole panel; another one gets a 422 until one
finishes. An install is refused (422, before any CurseForge request) unless Wings reports the server as stopped.
Responses carry `Cache-Control: no-store`. When the author has disabled third-party distribution the error body also
has `distributionDisabled: true` and `projectUrl`. A CurseForge rate limit (HTTP 429) is reported as an error that
includes CurseForge's `Retry-After` value; the extension never retries on its own.

| Endpoint | Body | Returns |
|---|---|---|
| `/search` | `query` (optional, max 100), `index` (default 0), `page_size` (1-50, default 20) | `results[]` (`id`, `name`, `slug`, `summary`, `thumbnailUrl` (null unless https on forgecdn.net or curseforge.com), `downloadCount`, `hasServerPack`, `authors`, `projectUrl`, `distributionDisabled`), `index`, `pageSize`, `totalCount`, `hasMore`. Calls CurseForge `/v1/mods/search` with gameId 432, classId 4471, sorted by popularity. |
| `/resolve` | `query` (ID, URL or slug) | `modpack` (`id`, `name`, `slug`, `authors`, `projectUrl`), `versions[]` that have a server pack, `filesChecked`, and `filesTruncated` (true when the pack has more files than the 250 checked). Refused when distribution is disabled. |
| `/install` | `mod_id`, `server_pack_file_id` | `202 {status: "started", jobId, file}` once the checks pass (server stopped and not being installed by the panel, distribution allowed, file name free); the download, extraction and cleanup then run on the panel after the answer. Refusals are `422 {error}`. |
| `GET /install/status` | none | The server's install job: `{state: "none"}`, or `jobId`, `state` (`running`, `installed`, `failed`), `step` (`starting`, `downloading`, `verifying`, `extracting`, `cleaning_up`, `done`), `percent` (download only), `message` (on failure), `warnings[]` (things to check after a successful install: a pack that may need extra setup before it can start, see Known limits, or an archive that could not be removed), `startedAt`. A finished job is reported once, then deleted. Makes no CurseForge request. |

Admin endpoints (root admins only; `auth`, `auth.session`, 2FA and the panel's `AdminAuthenticate` on every route,
plus a `root_admin` check in the controller), under `/extensions/modpackinstaller/admin`: `GET /options` (the egg's
images, nodes with free allocations), `POST /search`, `POST /resolve` (versions with `minecraft`, `suggestedImage`,
`loaders`), `POST /create` (`202 {runId, serverId, serverIdentifier}` or `422 {error}`; `needsBootstrapConfirm` when
a small pack needs the confirmation), `GET /runs/{runId}` and `POST /runs/{runId}/delete-server` (`confirm_name`).

## Verify on a dev panel

`blueprint -build` passes and the admin page, routes, autoloading and server page were checked on a real panel
(see `.claude/CLAUDE.md`, "Run record"). Lookups and installs were run against the live CurseForge API on 2026-12-03 (see
`.claude/CLAUDE.md`, "Live CurseForge run"), but called in the panel process: a real install through the browser, nginx and
PHP-FPM, and starting a server after an install, have not been tested yet.

Note: don't use Blueprint's `{appcontext}` placeholder in this extension. On beta-2026-08 its sed replacement drops the
backslashes, so the namespace is written out literally.

Suggested steps (Blueprint Docker dev setup: https://blueprint.zip/guides/dev/docker):

```bash
# In the panel webroot, with Blueprint installed
mkdir -p .blueprint/dev
cp -r /path/to/pterodactyl-curseforge-installer/. .blueprint/dev/   # conf.yml must be at the top of dev/
blueprint -build                                                     # watch for errors in routes.ts and PHP
# Admin > Extensions > Modpack Installer: save an API key
# Open a server: /server/<id>/modpack-installer
php artisan route:list | grep modpackinstaller                       # expect search, resolve, install
```

Then check:
- Nothing loads until you type 3 characters or press Search; search debounces and paginates; clicking a result fills the version list.
- Install 2-3 packs with server packs, one without a server pack, one with third-party downloads disabled; each error is a clear message.
- A large pack shows download progress and finishes even when it takes longer than nginx's `fastcgi_read_timeout`
  (the install runs after the answer); reloading the page during an install picks the progress up again.
- A subuser without `file.create` gets 403 and does not see the nav entry.

Confirmed against the live CurseForge API on 2026-12-03: game 432 and class 4471, response shapes on real data, a pack
with distribution disabled (`downloadUrl` is null), the forgecdn redirect chain (`edge.forgecdn.net` 302 to
`mediafilez.forgecdn.net`), and installs of 3 real packs through Wings. Not yet measured: how often the search
results' "server pack" badge misses a pack that has one.

## Known limits

- Authors can disable third-party distribution; those packs are refused at lookup and again at install, with a link
  to the pack's CurseForge page. If CurseForge withholds a file's download URL the pack is refused the same way; the
  extension does not try any other way of getting the file.
- The install runs on the panel after the `/install` answer has been sent, in the same PHP-FPM worker (no queue, no
  extra worker), so nginx's `fastcgi_read_timeout` does not limit it. Wings downloads in the background and the panel
  asks it for progress every 2 s; the page asks the panel every 2 s.
  - A download that has not finished after 30 minutes is cancelled and the partial file removed.
  - If Wings stops answering 5 times in a row, the panel stops waiting and leaves the file to Wings (check the Files tab).
  - Each running install still holds one PHP-FPM worker until it ends (at most 2 installs at a time on the panel).
  - If the PHP worker dies mid-install (PHP-FPM restart), the page reports that the install stopped unexpectedly once
    no progress has been recorded for 2 minutes (16 while extracting), and frees that server and its install slot. If
    nobody opens the page, the locks expire on their own after 50 minutes. A leftover archive must be deleted by hand.
  - Only the extension's own job state is kept (in the panel's cache) while an install runs, and until the page has
    read the result (at most 10 minutes): no CurseForge data. If two people watch the same server, only the first page
    to ask sees the final result.
- Downloads go through Wings, which refuses redirects and private/internal addresses. CurseForge's `edge.forgecdn.net`
  redirects, so the panel resolves CDN redirects first (every hop must be https on forgecdn.net/curseforge.com).
- Search, resolve and install count against the panel's per-user client API rate limit (256 requests/minute by default),
  shared with the rest of the panel UI.
- Extraction can overwrite existing files. The UI warns, but there is no automatic backup yet.
- The downloaded archive is deleted after a successful extraction and kept if extraction fails. If Wings refuses the
  delete (Wings 1.13.6+ applies the egg's file denylist to deletes), the archive stays in the server root and the page
  shows a warning.
- If a file or folder with the archive's name already exists in the server root, the install is refused, so the
  extension never overwrites or deletes a file it did not download. A download of the wrong size is removed. A
  download the panel lost contact with is left to Wings.
- The install is refused while the panel is still installing the server (egg install) or after that install failed:
  Wings reports such a server as stopped, so the power state alone does not catch it. The server must also be stopped
  when extraction starts; if it was started during the download, the download is removed and nothing is extracted.
- The file's size is checked against the size CurseForge lists: against the CDN's `Content-Length` before downloading
  (skipped when the CDN sends none), and against the downloaded file before extracting (a mismatch is removed).
  There is no checksum check: Wings offers no endpoint for one.
- Wings checks free disk space before extracting, then writes the files one by one. If extraction fails partway, the
  files written so far stay in the server root next to the archive; nothing is rolled back.
- Some files CurseForge marks as server packs are not runnable as they are: some are in client manifest format
  (`manifest.json` plus `overrides/`), and some are small starters that download the server from other websites on
  first start. The extension installs them as they are and then shows a warning (never a block) that the pack may need
  extra setup before it can start, when the server root has `manifest.json` but no start script (`.sh`, `.bat` or
  `.cmd`), or when the archive is under 1 MiB. Both are guesses: the root check also sees files that were there
  before the install, and a pack extracted into a subfolder is not looked into.
- Admin server creation counts against the same cap of 2 installs, and holds its PHP-FPM worker for the egg install
  wait as well (up to 15 minutes more). The archive's file list is read with HTTP Range requests (ZIP64 included, up
  to 100,000 entries and a 4 MiB directory); if that fails for any reason, the pack is checked after the install instead. The loader and Java checks use the `gameVersions` of
  the pack's main file, as CurseForge lists it next to the server pack.
- Each install keeps one PHP-FPM worker busy for the whole download and extraction (up to 15 minutes). PHP-FPM's
  default pool (`pm.max_children = 5` on Ubuntu/Debian) is shared with the rest of the panel, so the extension runs at
  most 2 installs at once on the whole panel; a third gets "try again shortly". Two running installs still take 2 of
  the 5 workers: raise `pm.max_children` if your panel serves many users.

## Terms and compliance

Use of the CurseForge API is governed by the
[CurseForge 3rd Party API Terms and Conditions](https://support.curseforge.com/en/support/solutions/articles/9000207405-curse-forge-3rd-party-api-terms-and-conditions).
You need your own API key and you are responsible for following those terms. This is a description of what the code
does, not legal advice. **Confirmation from CurseForge that this use is acceptable is still pending** (see the open
question below).

What the extension does:

- Calls the CurseForge API only from the panel's backend, and only after something the user did: a search, a lookup,
  an install, or an administrator saving a key. Nothing is requested when a page opens, and nothing is retried
  automatically. A rate limit (HTTP 429) is shown to the user with CurseForge's `Retry-After` value.
- Keeps the API key on the panel's backend. It is sent only to `api.curseforge.com`, never to the browser, never
  written to logs, and can be removed on the admin page. It is stored in the panel's `settings` table encrypted with
  the panel's `APP_KEY` (Laravel's encrypter). Anyone with both the database and the panel's `.env` can still decrypt
  it, so protect both and their backups. If `APP_KEY` changes, the admin page asks for the key again. A key saved by
  an older version (plain text) is encrypted the first time it is used or the admin page is opened.
- Because the key is encrypted with the panel's `APP_KEY`, the panel's `.env` must not be readable by other local
  users. Suggested: owner root, group the web server user, mode 640, so the panel reads it through the group:
  `chown root:www-data /var/www/pterodactyl/.env && chmod 640 /var/www/pterodactyl/.env` (use `nginx` or `apache`
  instead of `www-data` if that is your panel's user, as in Pterodactyl's install guide). The guide's
  `chown -R www-data:www-data /var/www/pterodactyl/*` does not cover `.env`: the `*` skips files starting with a dot.
- Uses one key per installation. No key ships with this extension. A key is personal: the terms say it "may not be
  shared with any third party".
- Honours authors' distribution settings. If a project has third-party distribution switched off
  (`allowModDistribution` is false), or CurseForge withholds the file's download URL, nothing is downloaded and the
  user is pointed to the project's CurseForge page.
- Shows each pack's authors and links to its CurseForge page.
- Downloads a server pack only on an explicit, confirmed action by a user who may create files on that server, only
  from https URLs on `forgecdn.net` / `curseforge.com` that the API returned, and only onto that user's own server.
  The downloaded archive is deleted after a successful extraction.

What it does not do:

- It does not save or cache data from the API: no cache, no database rows, no files, no session data, no log
  entries, no browser storage. Responses are passed to the page with `Cache-Control: no-store` and kept only in the
  page's memory. Automated tests fail if a search, lookup or install stores anything.
- It does not re-host, mirror or redistribute files, and does not serve them to anyone else.
- It does not scrape curseforge.com, guess download URLs, or work around a refusal.
- It does not change or strip anything inside a server pack, including licence and credit files.

Things that are outside this extension's control, which you should know about:

- Wings writes the download URL to its own log on the node when it starts a download.
- If extraction fails, the downloaded archive stays in the server's files so the user can inspect it.
- The terms forbid reaching the API "through a proxy server or VPN". The panel calls the API directly; do not route
  the panel's outgoing traffic through a proxy or VPN.

Open question, not yet answered by CurseForge: the terms forbid to "save or cache any data obtained through the API".
The whole purpose of this extension is to put a server pack file, on the user's request, onto that user's own server.
Whether that counts as saving API data, or as distribution that needs more than the author's toggle, is for CurseForge
to say.

Licensed under the MIT License; see `LICENSE`.
