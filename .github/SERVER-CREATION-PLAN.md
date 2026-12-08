# Plan: admin-only "Create server from modpack" (scoping, 2026-12-08)

Status: **planning only**. No feature code exists. Nothing on the panel, Wings or any server was changed while
writing this. This file is in `.github/`, so `blueprint -export` leaves it out (see `.claude/CLAUDE.md`, "Exports leave
out dev-only files"). Tracked as item 16 in [TODO.md](TODO.md).

Scope of the first version: on the extension's admin page a **root admin** picks a modpack (existing search/resolve),
an owner, a node and allocation, the egg, and RAM/disk/CPU limits, and types a server name. The extension creates the
server with the panel's `ServerCreationService`, waits until the egg install has finished, then runs the existing pack
install. It stops there: the admin checks the start script and accepts the EULA by hand. Users creating their own
servers is out of scope.

Evidence labels. The task asked for RAN or INFERRED. Reading source code is neither, so this file also uses the
`.claude/CLAUDE.md` convention:
- **RAN**: executed on 2026-12-08 (a command, a registry request, or a live call through the extension).
- **READ**: source read on 2026-12-08. Panel files are from `/var/www/pterodactyl` on the test VM (v1.15.3,
  `config/app.php` version `1.15.3`). Wings files are from a clone of `pterodactyl/wings` tag `v1.13.6` (commit 4ff4cae)
  in a scratch folder, because the VM has only the Wings binary (`wings version` RAN: `v1.13.6`).
- **INFERRED**: reasoned from the above, not checked.

Ways of working used: no sudo, nothing written on the panel or Wings. One side effect: the live check in section 10
logged in to the test panel as its admin user, so the panel has one new login session and activity log entry (RAN).

---

## 1. ServerCreationService and AssignmentService inputs

`Pterodactyl\Services\Servers\ServerCreationService::handle(array $data, ?DeploymentObject $deployment = null): Server`
(READ: `app/Services/Servers/ServerCreationService.php:52`). Constructed by the container. No deployment object in this
design (the admin picks the node and allocation).

| Key in `$data` | Value in this feature | Required by | Notes |
|---|---|---|---|
| `name` | typed by the admin | model rule `required\|string\|min:1\|max:191` | Must not be prefilled from the pack name (section 7) |
| `description` | `''` or a fixed text of ours | model rule `string` | Never the pack summary |
| `owner_id` | picked user | `required\|integer\|exists:users,id` | |
| `node_id` | picked node | `required\|exists:nodes,id` | Filled from the allocation if empty |
| `allocation_id` | picked free allocation | `required\|bail\|unique:servers\|exists:allocations,id` | See "not validated" below |
| `allocation_additional` | not used | optional | |
| `egg_id` | the modpack egg (section 9) | `required\|exists:eggs,id` | `nest_id` is filled from the egg if empty |
| `memory`, `disk` (MiB), `cpu` (%) | admin's limits | `required\|numeric\|min:0` | 0 = unlimited; the form should not offer 0 |
| `swap` | `0` | `required\|numeric\|min:-1` | |
| `io` | `500` | `required\|numeric\|between:10,1000` | Panel admin form default |
| `threads` | `null` | `nullable\|regex` | |
| `oom_disabled` | default `true` | | Model default |
| `startup` | the egg's startup command | `required\|string` | |
| `image` | one of the egg's `docker_images` (Java choice, section 10) | `required\|string\|max:191\|regex` | Rule does not check it is in the egg's list: we must |
| `environment` | `['START_SCRIPT' => ...]` | egg variable rules | Validated by `VariableValidatorService` at admin level |
| `database_limit`, `backup_limit` | admin's value, default 0 | `present\|nullable\|integer\|min:0` | |
| `allocation_limit` | 0 | `sometimes` | |
| `skip_scripts` | `true` (section 9) | `sometimes\|boolean` | |
| `start_on_completion` | **`false`, always** | not a model field | Passed to Wings `create()`; default false (READ :97-99). Starting would hit the EULA |
| `external_id` | `null` | `nullable\|unique` | Never the pack ID (section 7) |

Validation it already does (READ):
- Egg variables through `VariableValidatorService::setUserLevel(USER_LEVEL_ADMIN)->handle()` (all variables, not only
  user-editable ones); throws `ValidationException`.
- `Server::$validationRules` (READ: `app/Models/Server.php:153-176`), run on save by `Model::saving` (READ:
  `app/Models/Model.php:46-48`); a failure throws `DataValidationException`.
- DB writes run in one transaction (server row, allocation assignment, variables). If the Wings `create` call fails
  with `DaemonConnectionException`, it force-deletes the server and rethrows (READ :96-104). So a Wings failure at
  creation is already rolled back by the panel.

Not validated by the service, so the extension must check (READ, compared with the panel's own
`app/Http/Requests/Admin/ServerFormRequest.php`):
- The allocation belongs to the chosen node and is free (`server_id IS NULL`). The service only checks
  `unique:servers` on `allocation_id` and then runs `UPDATE allocations SET server_id` (READ :167-177). The panel's admin
  form adds `Rule::exists('allocations','id')->where(node_id = ?, server_id IS NULL)`; the extension's form request should
  copy those rules (or extend `ServerFormRequest`).
- Node capacity (memory/disk overallocation) is checked only for automatic deployment (`FindViableNodesService`), not
  for a picked node. Same as the panel's own admin form. (READ)
- Node maintenance mode, owner state, image in the egg's list: not checked. (READ)

`Pterodactyl\Services\Allocations\AssignmentService::handle(Node $node, array $data): void` (READ:
`app/Services/Allocations/AssignmentService.php`). Inputs: `allocation_ip` (IP, hostname or CIDR /25-/32, resolved
with `gethostbyname`, IPv4 only), `allocation_ports` (array of `"25565"` or `"25565-25570"` strings), optional
`allocation_alias`. Checks: CIDR range, port 1025-65535, ranges of at most 1000 ports, port syntax. It uses
`insertIgnore` and returns nothing, so an existing allocation is silently skipped and the caller must look the row up
afterwards (`node_id`, `ip`, `port`) and check `server_id IS NULL`. (READ)

Recommendation: **v1 offers only existing free allocations.** Creating allocations is something the panel's node page
already does; adding it means a second write path with the `insertIgnore` lookup quirk. Optional in a later step.
(INFERRED)

## 2. Knowing when the egg install has finished

Panel side (READ):
- A new server row gets `status = 'installing'` (`Server::STATUS_INSTALLING`).
- Wings reports the result to `POST /api/remote/servers/{uuid}/install` with `successful` (and `reinstall`)
  (`ServerInstallController::store`, :53-86). Success sets `status = null`; failure sets `install_failed` (or
  `reinstall_failed`); a suspended server stays `suspended`. In every case `installed_at` is set to now. It then fires
  `Events\Server\Installed`, which by default emails the owner (`pterodactyl.email.send_install_notification`, default true).
- `Server::isInstalled()` is false for `installing` and `install_failed`. `reinstall_failed` counts as installed.
- The client API refuses servers that are not installed (`validateCurrentState()` in `AuthenticateServerAccess`); root
  admins pass only on the routes listed in its `$except`. So the existing server-page install cannot run on a server
  that is still installing (INFERRED: our routes are not in `$except`). The new admin flow calls Wings directly and
  must check the status itself.

Wings side (READ: `router/router_system.go:60-125`, `server/install.go:39-75`):
- `POST /api/servers` returns at once; creation runs in a goroutine: `CreateEnvironment()` (creates the container,
  pulling the runtime image if needed), then `Install()`.
- With `skip_scripts = true` Wings runs no install container and immediately reports `successful: true`.
- Wings' power state during an install is `offline` (`SetState(ProcessOfflineState)` at the end; the install runs in a
  separate container), so the existing `powerState() === 'offline'` check does **not** detect a running install. Use
  the panel `status`. (READ + INFERRED)
- If `CreateEnvironment()` fails, Wings logs and returns **without** calling the panel, so the server stays
  `installing` forever. Same if Wings restarts mid-install. (READ :103-106)

Most reliable way to wait (INFERRED):
1. Poll the server row (`status`, `installed_at`) every 2-3 s from the background run (section 3), never in an HTTP
   request. `status === null && installed_at !== null` = done; `install_failed` = failed.
2. Deadline: 15 minutes (the first image pull of a Java yolk can be slow), then report "still installing; check the
   server's console", and leave the server.
3. The browser polls a short status endpoint every 2-3 s. No request lasts more than a few seconds, so nginx's 300 s
   does not matter.
4. Websocket events (`install started/completed`) exist, but listening to them from PHP adds a client for little gain.

## 3. Fit with item 11 (background job + progress polling)

What the panel has (RAN/READ):
- `QUEUE_CONNECTION=redis`, `CACHE_DRIVER=redis` (RAN: grep of those keys in `.env`).
- One worker, `pteroq.service`: `php artisan queue:work --queue=high,standard,low --sleep=3 --tries=3`, no `--timeout`,
  so Laravel's default of 60 s applies (RAN: unit file; READ: `WorkCommand` default `--timeout=60`). Redis
  `retry_after` is 90 s (READ: `config/queue.php`).
- The panel's own jobs (`Schedule\RunTaskJob`, `RevokeSftpAccessJob`) are short.

Consequences for a queued job (INFERRED):
- An install takes from under 1 s to over 10 minutes (measured 35-69 s for 176-231 MB). On the shared worker it would
  be killed at 60 s and retried up to 3 times unless the job sets `$timeout` and `$tries = 1`. Even then it blocks the
  **only** worker, so users' scheduled tasks wait behind it.
- `retry_after` (90 s) shorter than the job means another worker, if an operator runs more than one, picks the same job
  again while it runs: a second download into the same server.
- A failed job's payload is written to the `failed_jobs` table. Anything in the job's constructor is then stored
  permanently (section 7).
- A separate queue (`modpackinstaller`) with its own worker avoids blocking, but every operator must add a systemd unit.

Recommended design, one engine for both flows (INFERRED):
- **`InstallRun`**: an in-process background run started by a normal request. The controller validates, takes the
  locks, writes an initial status, returns `202 {runId}` and registers the work with `app()->terminating(...)`.
  Laravel sends the response first (Symfony `Response::send()` calls `fastcgi_finish_request()`, READ:
  `vendor/symfony/http-foundation/Response.php:409-412`), then runs the callback in the same PHP-FPM worker. nginx is
  done with the request, so its 300 s no longer applies. `set_time_limit(1800)`. PHP-FPM `request_terminate_timeout` is
  unset (READ: pool config) and by default not applied after the response is finished
  (`request_terminate_timeout_track_finished = no`).
- **Steps**: `check the pack with CurseForge (distribution, server pack, size) -> [create server -> wait for egg
  install ->] CDN check -> pull in the background -> poll Wings -> verify size -> decompress -> delete archive -> checks
  (section 8)`. A pack CurseForge refuses is refused before any server exists. The bracketed steps exist only in the admin flow; the
  existing server-page install uses the same engine without them, so item 11 and this feature share one design.
- **Wings background pull** instead of `foreground: true` (READ: `router/router_server_files.go:294-372`,
  `router/downloader/downloader.go`): `POST /files/pull` with `foreground: false` returns `202 {identifier}`;
  `GET /files/pull` lists `{Identifier, Progress}` (0..1, from the CDN's `Content-Length`); a finished or failed download
  disappears from the list; `DELETE /files/pull/{id}` cancels. Wings allows 3 downloads per server and gives each 12 h.
  Success is then decided as today: the file is in the root listing with the expected `fileLength`.
- **Status** in the cache (Redis), key `modpackinstaller:run:<runId>`, TTL 1 h, refreshed by a heartbeat every poll.
  It holds only our own values: phase code, percent, server ID, our own message codes, start time and heartbeat time.
  The run keeps CurseForge data (URL, file name, size) in PHP memory only. Status endpoint:
  `GET .../runs/{runId}` (admin flow: admin route; server flow: client route with `file.create`).
- A heartbeat older than 60 s means the worker died (FPM restart, crash): the status endpoint reports "stopped
  unexpectedly" and releases nothing by itself; the locks expire with their TTLs.
- Keeps the existing limits: per-server lock, at most 2 runs on the panel. Each run still holds one PHP-FPM worker for
  its whole length (`pm.max_children = 5` on the test VM), as today.

Alternative if the owner prefers the queue: a dedicated queue plus a documented second worker unit, `tries = 1`,
`timeout` 1800, `retry_after` above that, job constructor holding only our IDs, and `failed()` cleanup. More setup for
every operator; same engine otherwise.

To decide before item 11 is built: listed at the end.

## 4. Admin-only form and routes in Blueprint

READ: `app/Providers/Blueprint/RouteServiceProvider.php`, `routes/blueprint.php`, `routes/blueprint/web.php`,
`app/Http/Kernel.php`, `app/Http/Middleware/AdminAuthenticate.php`.
- The admin page routes are `/admin/extensions/modpackinstaller` with methods `index` (GET), `update` (PATCH),
  `post` (POST), `put` (PUT) and `delete` (`DELETE /{target}/{id}`), under the middleware
  `web, auth.session, RequireTwoFactorAuthentication, AdminAuthenticate`. `AdminAuthenticate` throws 403 unless
  `$request->user()->root_admin`. So anything on these routes is root-admin only already.
- `requests.routers.web` routes are mounted at `/extensions/modpackinstaller/...` with only the `blueprint` group:
  cookies, session, CSRF, bindings. **No authentication at all.** Admin routes there need
  `->middleware(['auth', 'auth.session', RequireTwoFactorAuthentication::class, AdminAuthenticate::class])` on the group.
- Client routes (`blueprint/client-api`) are user routes; putting admin actions there relies on a per-controller
  `root_admin` check. Not recommended.

Recommendation (INFERRED):
- The create form is part of the existing admin Blade page (a second card). Submitting it is a POST to the admin
  controller's `post()` method (root-admin by Blueprint's middleware), which starts the run and redirects to the page
  with the run ID.
- JSON endpoints the page needs (search, resolve, node allocations, users, run status, "delete this server" after a
  failure) go into a new `routers/web.php`, in one group with the four middleware above, plus an explicit
  `abort_unless($request->user()?->root_admin, 403)` in the controller constructor as a second guard (a typo in the group
  must not open the routes).
- Proof required in the implementation PR: `route:list` on the panel shows the middleware on every new route; HTTP tests
  as guest (redirect/401), normal user (403), subuser (403), root admin without 2FA when the panel requires it (blocked),
  root admin (200). Plus a PHPUnit test that walks the route file and fails on any route without `AdminAuthenticate`.
- The panel has no finer admin roles in 1.15.3 (`root_admin` only, READ), so "admin-only" and "root-admin-only" are the same.

## 5. Egg and Java images

Recommendation: one egg shipped with the extension (section 9), using **`ghcr.io/pterodactyl/yolks`**, the registry
the panel's own stock eggs use (READ: all 5 Minecraft eggs in `database/Seeders/eggs/minecraft/` list
`ghcr.io/pterodactyl/yolks:java_8, _11, _16, _17, _21, _25`; Sponge lacks 17).
- Tags (RAN, anonymous registry manifest requests on 2026-12-08): `java_8`, `java_11`, `java_16`, `java_17`, `java_21`,
  `java_25` all answer 200 on **both** `ghcr.io/pterodactyl/yolks` and `ghcr.io/ptero-eggs/yolks`.
- `pterodactyl/yolks` `java/25/Dockerfile` is `FROM eclipse-temurin:25-jdk`, last changed 2026-01-13; `ptero-eggs/yolks`
  is `FROM eclipse-temurin:25-jdk-noble` with `tini`, last changed 2025-12-21 (RAN: GitHub contents/commits API).
- So the extension does not need the community registry. Using the official one keeps it aligned with the stock eggs.

What item 14 would add later: set per pack the start script variable and the image (both on the server, our values);
per-loader extras (JVM args files such as `user_jvm_args.txt`, which Forge/NeoForge start scripts read) are the
pack's own files and stay untouched. See sections 9-11.

## 6. Pack install fails after the server was created

| Option | What happens | Risks |
|---|---|---|
| A. Leave the server, show the failure, offer **Delete this server** and **Try the pack install again** (recommended) | Server stays with empty or partial root; admin decides | Orphan servers if the admin walks away. The owner may already have the "server installed" email (sent when the egg install finishes, before the pack). Mitigation: the run status names the server; description set to our fixed text "Created by the modpack installer; pack install did not finish." until success (our own text, not API data) |
| B. Automatic rollback (delete) | `ServerDeletionService` removes the server and its Wings data | Destructive automation. A background download may still be writing: must cancel it first (`DELETE /files/pull/{id}`). If Wings is unreachable, deletion fails or needs `withForce()`, which removes the panel row and leaves files on the node. Removes evidence of what went wrong. The owner got an email for a server that vanished |
| C. Leave it, say nothing more | Server stays | Orphans with no hint |

Notes (READ/INFERRED):
- A failure during creation (Wings `create` unreachable) is already rolled back by the panel (section 1).
- Egg install failure (`install_failed`): option A as well; "try again" means the panel's own Reinstall, which with
  `skip_scripts` the 1.15.3 panel allows only from a failed state (`Server::canBeReinstalled()`, READ).
- "Delete this server" uses the panel's `ServerDeletionService` without force, after a typed confirmation of the server
  name, and only for a server this run created (run status holds the server ID).

## 7. Storing CurseForge API data (terms 3.1)

Where API data could end up in the panel, and the rule for each (INFERRED unless marked):
| Place | Risk | Rule |
|---|---|---|
| `servers.name` | Prefilling the name field with the pack name would store API text | Empty field, typed by the admin. The page may show the pack name next to it, never copy it in |
| `servers.description` | Pack summary | Empty or our fixed text (section 6) |
| `servers.external_id` | Pack ID | Always `null` |
| Egg variables | A `PACK_ID`, `FILE_ID`, `MC_VERSION` or `LOADER` variable | None. The only variable is `START_SCRIPT`, whose value comes from the Wings listing of the server's own files, not from the API |
| `servers.image` | Derived from the pack's game version | One of our six fixed tags, chosen by our mapping and shown to the admin. Agree with the owner that this is our own value, but it is **derived** from API data; flagged so the owner decides explicitly |
| Run status in the cache | URL, file name, pack name, fileLength | Only phase codes, percent from Wings, our message codes, server ID |
| Queue payload / `failed_jobs` | Constructor arguments are stored, `failed_jobs` permanently | Avoided by the in-process design (section 3). With a queue: our IDs only, owner to decide whether project/file IDs typed or clicked by the admin count |
| Laravel log | An uncaught exception in the background run is logged by the panel's handler | Catch everything in the run; messages without API text; test with the existing log listener in `TermsComplianceTest` |
| Activity log | Logging "created server from pack X" | Log only our event name and the server ID, or nothing |
| Email | Install notification contains the server name only | Fine, name is the admin's |
| Server files | The pack itself; the archive name | Existing open question 1 for CurseForge (terms table row 2) |
| Wings log | Wings logs the download URL | Known, unchanged |
| Browser | Admin page state | Memory only, no storage APIs (existing rule) |

## 8. Refusing unrunnable packs in this flow

What PR #12 checks (READ: `app/WingsPackInstaller.php:167-205`): size under 1 MiB (from `fileLength`, known before the
download) and, after extraction, a root `manifest.json` without any `.sh`, `.bat` or `.cmd`.

In this flow the server root starts empty, so the PR #12 limitation ("an old start script hides the warning") does not
apply and the check is exact. (INFERRED)

Proposal:
1. **Before creating the server**: only `fileLength` is known. Under 1 MiB = bootstrap pack (Craftoria). Not refused:
   such packs do run, but they download from other hosts on first start. Require an extra checkbox "I understand this
   pack downloads its server files from other websites on first start". Owner decides (open question 4).
2. **Manifest format cannot be seen before extraction** with the current tools: Wings has no "list archive" endpoint
   (READ: router has `decompress`, no listing of archive contents). Options:
   - a. Create the server, extract, then run the manifest check; on a manifest-format pack, stop with a clear error
     and offer delete (section 6). Costs a server creation and a full download. (recommended for v1)
   - b. Read the zip's central directory with an HTTP `Range` request on the CDN URL (last ~64 KB) before creating
     anything. Avoids the wasted server, but adds a CDN request per pack, needs a small zip parser, and depends on
     the CDN honouring `Range` (not checked). Data stays in memory. Owner decides (open question 5).
3. **After extraction**: reuse `setupWarnings()`'s listing logic, but in this flow a manifest without a start script, or
   a root with no `.sh` file at all (mods/configs only), is an **error** ("not runnable as a server; needs a loader")
   instead of a warning. Also refuse when the root holds exactly one folder and nothing else (pack zipped inside a
   subfolder; moving files up is out of scope).

## 9. One generic "Modpack server pack" egg

Design (INFERRED unless marked):
- Name "Modpack server pack (CurseForge Modpack Installer)", PTDL_v2 JSON shipped in `app/eggs/modpack-server.json`
  (the `app/` folder is symlinked into the panel; PSR-4 ignores `.json`). Author must be an e-mail address (READ:
  `Egg::$validationRules` `author: required|string|email`); use the repository's no-reply address.
- `docker_images`: `Java 8/11/16/17/21/25` -> `ghcr.io/pterodactyl/yolks:java_N` (section 5).
- `startup`: `bash ./{{START_SCRIPT}}`. The yolks entrypoint turns `{{VAR}}` into `${VAR}` and runs
  `exec env ${PARSED}` (RAN: read of `pterodactyl/yolks` `java/entrypoint.sh` via the GitHub API). `bash ./x` does not
  need the exec bit.
- Variable `START_SCRIPT`: default `start.sh`, rules `required|string|max:64|regex:/^[A-Za-z0-9._-]+\.sh$/` (no slash,
  no path traversal), `user_viewable` true, `user_editable` false.
- `config.files`, `config.startup` (`done: ")! For help, type "`), `config.stop: "stop"`: copied from the stock Vanilla
  egg (server.properties `server-ip`/`server-port`/`query.port`).
- Install script: `#!/bin/ash\nmkdir -p /mnt/server` on `ghcr.io/pterodactyl/installers:alpine`. Servers created by the
  feature use `skip_scripts = true`, so it never runs for them; it exists so a manual reinstall is harmless.
- Why one egg: server packs bring or bootstrap their own loader; a loader egg's installer would put its own, possibly
  different, loader version next to it.

Import only on a button click (READ: `app/Services/Eggs/Sharing/EggImporterService.php`, `EggUpdateImporterService.php`,
`EggParserService.php`):
- `EggImporterService::handle(UploadedFile $file, int $nestId)` parses (PTDL_v1/v2 only), then creates the egg and its
  variables in one transaction, with a new UUID each time. Wrap the shipped file as
  `new UploadedFile($path, 'modpack-server.json', 'application/json', null, true)` (test mode, since it is not an HTTP
  upload; INFERRED, to verify in a test).
- Admin page: "Install the modpack egg" button, nest picker defaulting to the nest named "Minecraft". Store the egg's
  ID with `dbSet('modpackinstaller', 'egg_id', ...)` (our value). If that egg still exists, the button becomes "Update
  the modpack egg" and uses `EggUpdateImporterService::handle($egg, $file)` (updates fields and variables in place).
  Never import a second copy silently.
- Uninstall: Blueprint's `remove.sh` deletes files, routes and views, and runs an optional `private/remove.sh`; it does
  not touch database rows (READ: `scripts/commands/extensions/remove.sh`, no settings or eggs handling). So the egg
  stays and servers using it keep working; the extension's `settings` rows also stay, **including the encrypted
  CurseForge key**. The README should tell admins to press "Remove the saved key" before uninstalling (terms row 5).
  No `remove.sh` is proposed: deleting an egg that servers use is refused by the panel anyway.

Detecting the start script (INFERRED; after extraction, from the Wings root listing):
1. Collect root files ending in `.sh` (case-insensitive). No `.sh` at all -> refuse (section 8).
2. Exactly one -> use it.
3. Several -> rank: `startserver.sh`, `ServerStart.sh`, `start.sh`, `start-server.sh`, `server-start.sh`,
   `launch.sh`, `LaunchServer.sh`, then `run.sh` last (NeoForge/Forge 1.17+ installers write `run.sh`, which a pack's own
   start script usually calls after installing the loader). Never pick names like `install*.sh`. Show the pick and the
   other candidates; the admin confirms or changes it before the variable is saved.
4. Save with `StartupModificationService` at admin level (`environment.START_SCRIPT`). Wings syncs the server
   configuration from the panel before each start (READ: `server/power.go:179`), so the new value applies at the
   first start.

Known risks for start scripts (INFERRED): CRLF line endings (bash fails on `\r`), scripts that set `-Xmx` above the
container's memory (OOM kill), scripts that ask for EULA input on the console. The run reports them only as text; none
is fixed automatically.

## 10. Java choice from the pack's game versions

Live check (RAN 2026-12-08, through the extension's own `/resolve` and `/search` endpoints on the test panel, logged
in as the panel admin, summaries printed only, nothing saved). 13 CurseForge API calls in total: 4 resolves
(SkyFactory 4: 2, Craftoria: 3, Tensura Neo Otherworld: 2, Prominence II: 4) and 2 searches (1 each, one returned 0
results).

| Pack (project ID) | Files with a server pack | Distinct `gameVersions` over those files |
|---|---|---|
| SkyFactory 4 (296062) | 12 of 13 | `1.12`, `1.12.2` |
| Craftoria (1039252) | 70 of 73 | `1.21`, `1.21.1`, `NeoForge` |
| Tensura Neo Otherworld (1478248) | 23 of 40 | `1.21.1`, `NeoForge` |
| Prominence II: Hasturian Era (466901) | 122 of 132 | `1.20`, `1.20.1`, `Fabric` |

Findings:
- The Minecraft version is in the `gameVersions` of the **main file that carries `serverPackFileId`**, which `/resolve`
  already returns, so the Java choice needs no extra API call. (RAN)
- **Not checked: the server pack file's own record.** `/v1/mods/{id}/files/{serverPackFileId}` is fetched only at install
  and its `gameVersions` are not exposed by the extension. Checking it needs the key outside the extension, which needs
  sudo on the VM (owner to-do). The plan does not depend on it.
- Family entries such as `1.12` and `1.20` appear next to the exact version. Rule: take strings matching
  `^\d+\.\d+(\.\d+)?$`, choose the highest by numeric comparison. (RAN for the data, rule INFERRED)
- The documented `sortableGameVersions[].gameVersionTypeId` could tell versions from loaders more robustly; not checked
  live (INFERRED from the File schema).

Default mapping (the owner's proposal; INFERRED as correct for vanilla requirements; the admin sees it and can change it):
| Minecraft version | Image |
|---|---|
| 1.16.5 and older | `java_8` (Forge 1.12.2 needs exactly 8) |
| 1.17.x | `java_16` |
| 1.18 to 1.20.4 | `java_17` |
| 1.20.5 to 1.21.x | `java_21` |
| 26.1 and newer | `java_25` |
| no version found | admin must choose |

Is the chosen tag "storing CurseForge data"? It is one of our six values and the admin confirms it. Agreed it is not
API data as such, but it is derived from it (section 7); the owner should say so explicitly.

## 11. Loader check and mismatch warning

Live (RAN, same calls as section 10): `NeoForge` and `Fabric` appear as plain strings in `gameVersions`. SkyFactory 4
(a Forge 1.12.2 pack) lists **no loader at all**, so a missing loader means "unknown", not "vanilla". `Forge` and
`Quilt` were not seen live (INFERRED to appear the same way on newer packs).

Warning for installs onto existing servers (server page, before extraction; INFERRED):
- Data: the pack's `gameVersions` from `/resolve` (no extra call); the server's egg name and `image`.
- Loader: map the egg name by whole words: `NeoForge`, `Forge` (but not inside `NeoForge`), `Fabric`, `Quilt`,
  `Paper`/`Spigot`/`Purpur`, `Vanilla`. Warn when both are known and differ, e.g. "This pack is for NeoForge, but the
  server uses the Forge egg." The modpack egg matches every loader.
- Java: parse `java_(\d+)` from the image; warn when it differs from the mapping in section 10 (for 1.12.2 any Java
  above 8 is a likely crash; for 1.21 anything below 21 fails).
- Shown with the version picker, before the install button; warning only, never blocking (same as PR #12).

Admin-only "switch this server to the modpack egg" (sketch; INFERRED):
- Admin page action on an existing server, server stopped (existing power check): `StartupModificationService` at
  admin level with `egg_id` = modpack egg, `docker_image` = mapped Java, `startup` = egg startup,
  `environment.START_SCRIPT` = detected script, `skip_scripts` = true (READ: the service accepts these keys,
  `app/Services/Servers/StartupModificationService.php:29-90`).
- Old loader files a stock egg leaves (READ: stock Forge egg install script): `libraries/`, `unix_args.txt` (symlink),
  `user_jvm_args.txt`, `run.sh`, `run.bat`, the jar named by `SERVER_JARFILE` (default `server.jar`), any
  `forge-*.jar`. Paper/Vanilla eggs: `server.jar`, plus `cache/`, `versions/`, `libraries/` created at first start
  (INFERRED). Removing them belongs to item 13 (wipe, with confirmation); worlds, `server.properties`, `ops.json`,
  whitelists and `eula.txt` must never be touched. Until item 13 exists, the switch only lists these files.

Out of scope: installing a loader. It would need the exact loader version (not in the server pack's file data; it is in
a client pack's `manifest.json` `minecraft.modLoaders[].id`, which means reading pack content), and downloads from
`maven.neoforged.net`, `maven.minecraftforge.net`, `meta.fabricmc.net`/`maven.fabricmc.net`, `meta.quiltmc.org`,
`piston-meta.mojang.com`/`piston-data.mojang.com` and `libraries.minecraft.net`. Manifest-format packs would also need
every mod fetched through the CurseForge API, each with its own distribution setting, which the quota question already
makes doubtful.

## 12. What the full flow produces per pack type

| Pack type (example) | Before creation | After the flow | Admin still does |
|---|---|---|---|
| Full pack with loader and start script (SkyFactory 4, 1.12.2, 231 MB) | Java 8 proposed; no warning | Server with the pack, `START_SCRIPT = ServerStart.sh`, `java_8` image, stopped. RAN earlier: runnable layout (`ServerStart.sh`, Forge installer) | Accept the EULA; first start runs the Forge installer, which downloads from Forge's maven and Mojang (INFERRED) |
| Bootstrap pack (Craftoria, 1.21.1 NeoForge, 7.8 KB) | Java 21; size under 1 MiB: confirmation checkbox | `START_SCRIPT = startserver.sh` (RAN earlier: root has `startserver.sh`, `startserver.bat`, `server-setup-config.yaml`), `java_21` | Accept the EULA; first start downloads the server and mods from GitHub and other hosts, outside the extension's control |
| Mods/configs without a loader or script | Java from version; nothing to see yet | Refused after extraction: no `.sh`; offer delete or keep | Install a loader by hand, or delete |
| Manifest format (Tensura Neo Otherworld, 1.21.1 NeoForge, 176 MB) | Java 21; nothing to see yet (unless option 8b) | Refused after extraction: `manifest.json`, no start script (RAN earlier: root `overrides/`, `profileImage/`, `manifest.json`, `modlist.html`); offer delete or keep | Not runnable without loader + mod downloads (out of scope) |

## Files to add or change (implementation, later)

| File | Change |
|---|---|
| `app/InstallRun.php` (new) | The step engine (section 3); in-memory CurseForge data; status writes |
| `app/RunStatus.php` (new) | Cache status: allowed fields only, heartbeat, TTL |
| `app/WingsPackInstaller.php` | Background pull, `GET /files/pull` polling, cancel; root listing helpers shared with the start-script detection; manifest/no-script as error mode |
| `app/ServerCreator.php` (new) | Builds `$data`, checks allocation/node/image/egg, calls `ServerCreationService`, waits for the install status |
| `app/StartScriptDetector.php`, `app/JavaVersionPicker.php`, `app/LoaderCheck.php` (new) | Sections 9-11, pure functions |
| `app/eggs/modpack-server.json` (new) | The egg |
| `app/EggInstaller.php` (new) | Import/update through the panel services; stores `egg_id` |
| `app/AdminCreateController.php` (new) | JSON endpoints for the admin page |
| `routers/web.php` (new), `conf.yml` (`requests.routers.web`) | Admin-only routes with the four middleware |
| `admin/controller.php`, `admin/view.blade.php` | Egg card, create form, run progress, failure actions |
| `app/ModpackInstallerController.php`, `routers/client.php`, `dashboard/ModpackInstaller.tsx` | Item 11: start run + status endpoint for the server page; mismatch warnings |
| `README.md` | Feature, egg, uninstall note about the key and the egg |
| `.tests/...` | Section below; stubs for `ServerCreationService`, `StartupModificationService`, `ServerDeletionService`, `EggImporterService`, `EggUpdateImporterService`, `Egg`, `Node`, `Allocation`, `User` |
| `.claude/CLAUDE.md`, `.github/TODO.md` | Records and status |

## Test plan

Unit/feature tests (PHPUnit in `.tests/`, `Http::preventStrayRequests()` as today):
- Admin routes: every route in `routers/web.php` has `AdminAuthenticate`; guest, user, subuser get refused; root admin passes.
- Creation input: allocation on another node, taken allocation, image not in the egg, missing name, name not typed
  (empty), limits 0, node in maintenance; `start_on_completion` is always false; `external_id` always null.
- Terms: after a full fake run, no API marker string in the server row, variables, cache, session, logs, files
  (extend `TermsComplianceTest`); run status holds only allowed keys.
- Run engine: create -> installing -> done; `install_failed`; still `installing` at the deadline; Wings create failure
  (panel rollback path); download disappears without a file (failure), wrong size, decompress error, delete failure;
  heartbeat lost; lock and 2-run cap; a refused pack (distribution disabled, no server pack) creates no server.
- Start-script detection: each name in the ranking, several candidates, `run.sh` only, none, `.SH` case, folders named
  `x.sh`, single subfolder.
- Java mapping: boundary versions (1.16.5, 1.17, 1.17.1, 1.18, 1.20.4, 1.20.5, 1.21.11, 26.1, 26.2), family entries,
  loader strings, no version.
- Loader check: NeoForge vs Forge word match, unknown loader, image without `java_`.
- Egg: import, update instead of duplicate, stored egg deleted -> import again; the shipped JSON passes `EggParserService`
  and `Egg::$validationRules`.
- Each change broken on purpose once, as in earlier PRs.

Live test on the test VM (needs the owner's go-ahead and sudo steps one at a time, per the usual rules):
1. Snapshot of nodes, eggs, users, servers, allocations, subusers, settings rows (before/after must match, except the egg
   if the owner wants to keep it).
2. Build the branch; import the egg through the button.
3. Create from SkyFactory 4 on a free allocation (as with earlier temp servers): expect `ServerStart.sh`, `java_8`,
   server `offline`, never started.
4. Create from Craftoria: checkbox required; `startserver.sh`, `java_21`.
5. Create from Tensura: refused after extraction; then "Delete this server" from the page.
6. Failure path: Wings stopped during the download (owner decides whether that is acceptable on the VM) or a
   too-small disk limit; check the run reports it and the server stays.
7. A non-admin user and a subuser get 403 on every new route; the page is not reachable.
8. One pack through the browser with nginx in front, to show polling avoids the 300 s limit (ties to TODO item 5).
9. Count CurseForge calls (expected: 1 + one per 50 files for resolve, 2 for install, per pack).
10. Cleanup: delete every server created, their allocations stay as they were, delete the imported egg if not kept,
    compare the snapshot.

## Effort estimate (INFERRED)

| Part | Size |
|---|---|
| Run engine + background pull + status endpoint (item 11, shared) | M-L, 3-4 sessions |
| Egg file, import/update button, tests | S, 1 session |
| Admin create form, validation, creation, waiting for install | M, 2-3 sessions |
| Start-script detection, Java mapping, refusal rules | S, 1 session |
| Failure actions (delete, retry) | S, 1 session |
| Mismatch warnings on the server page | S, 1 session |
| Live test and records | S-M, 1-2 sessions |
| Switch-to-modpack-egg (needs item 13 for file removal) | M, later |

About 9-13 sessions for the first version without the egg switch. Suggested PR order: (1) item 11 engine for the
existing install, (2) egg + import, (3) admin creation, (4) warnings.

## Open questions for the owner

1. Run engine: in-process after the response (recommended) or a queued job with a separate worker that operators must
   set up?
2. Does the Java image tag derived from the pack's game version count as our own value (section 10)?
3. With a queue design only: may project and file IDs sit in the queue payload and possibly in `failed_jobs`?
4. Bootstrap packs (under 1 MiB) in the create flow: allow with a checkbox, or refuse?
5. Manifest packs: detect after extraction and offer delete (8a), or read the zip index with a CDN `Range` request first (8b)?
6. On failure after creation: option A (leave, offer delete/retry), as recommended?
7. New allocations: leave out of v1 (recommended) or add with `AssignmentService`?
8. Which nest should the egg go into by default ("Minecraft", or a new "Modpacks" nest)?
9. Should the egg stay on the panel after uninstalling the extension (no `remove.sh`), as proposed?
10. May the page show the pack name next to the empty server-name field (display only)?

## Decide before item 11 is built

- Question 1 (engine). It fixes where status lives and whether pteroq is involved.
- Status schema: the exact allowed fields, TTL and heartbeat interval, so both flows and the terms test share them.
- Whether the server-page install moves to the background pull at the same time (recommended: yes, one engine) and how
  the browser recovers a run after a reload (run ID in the URL, not in browser storage).
- Whether the 2-run cap and per-server lock stay as they are when runs no longer occupy an nginx request.
- The policy for a lost heartbeat: what the user is told, and whether the archive is cleaned up on the next run.

## Decisions taken in item 11 (2026-12-08)

The owner answered question 1 (in-process after the response; Wings downloads in the background; the browser polls a
short status endpoint) and question 2 (the Java image tag is our own value). Question 3 no longer applies (no queue).
For the rest of "Decide before item 11 is built", the plan's own recommendations were taken, with these details
(the code is the reference: `app/InstallJobStore.php`, `app/WingsPackInstaller.php`, `app/AfterResponse.php`):
- **Engine**: `AfterResponse::run()` registers the job with `app()->terminating()`. Same as section 3.
- **Status schema**: key `modpackinstaller:job:<server uuid>` (one job per server; the per-server lock already allows
  only one), not `run:<runId>`. Fields, and only these: `id` (16 random hex characters), `state` (`running`,
  `installed`, `failed`), `step` (`starting`, `downloading`, `verifying`, `extracting`, `cleaning_up`, `done`), `percent`,
  `message`, `warnings`, `startedAt`, `updatedAt`, and `locks` (names and Laravel's random owner tokens of the job's
  lock and slot; never returned by the endpoint). Messages are our own sentences, not codes; Wings' messages are scrubbed
  of the URL and file name. TTL 1 h while running, 10 min after the end.
- **"Delete it when the job ends"**: the result is kept until the status endpoint has returned it once (or 10 min),
  so the page can show it; then it is deleted. The locks are released when the job ends.
- **Recovery after a reload**: the page asks the status endpoint once on load (no CurseForge call). No run ID in the URL
  is needed, because the status is per server.
- **Heartbeat**: every Wings progress poll (2 s), also a failed one. Stale after 120 s, or 960 s while extracting
  (one blocking Wings call of up to 15 min). A stale job is reported as "stopped unexpectedly", its own lock and slot
  are released (by the owner tokens stored in the job state, so a lock a newer install holds is left alone), and its
  state is deleted. Unread, the locks expire on their own (TTL 3000 s, also the job's PHP time limit; longest job about
  2837 s: 1800 s download deadline + 900 s extraction + the short Wings calls).
  A leftover archive is not cleaned up by the next run; the name check refuses the next install until the user deletes it.
- **Cap and lock**: unchanged (2 installs per panel, 1 per server), now held until the job ends rather than the request.
- **Server-page install** moved to the engine in the same PR (recommended: one engine).
- Download deadline 30 min, then `DELETE /files/pull/{id}` and the partial file is deleted. 5 failed polls in a row:
  stop waiting, delete nothing. Power state is checked again before extraction.
- The `installing` / `install_failed` refusal is added to the server-page install (Wings reports `offline` during an egg
  install); section 2's wait-for-egg-install remains for the admin flow.
- Small-pack warning no longer names the size ("under 1 MiB"), because warnings are now stored in the job state and
  the size comes from CurseForge. The delete-failure warning no longer names the file for the same reason.

## Decisions taken in item 16 (2026-12-08)

The owner's Part 3 prompt settled the open points; the code is the reference (`app/ServerCreationRun.php`,
`app/AdminCreateController.php`, `routers/web.php`, `app/eggs/modpack-server.json`).
- **Form** on the extension's admin page (vanilla JS in `admin/view.blade.php`, no build step), backed by JSON routes in
  Blueprint's web router. That router has no auth of its own (READ: `RouteServiceProvider`, group `blueprint`), so
  every route sits in one group with `auth`, `auth.session`, `RequireTwoFactorAuthentication` and `AdminAuthenticate`;
  the controller checks `root_admin` again. `AdminRoutesTest` fails on a route without them.
- **Egg import** only through Blueprint's admin POST route (`post()` in `admin/controller.php`, the "Import egg"
  button), into the nest named "Minecraft" (Q8). Its ID is kept as setting `egg_id` (our value). A second press updates
  it in place (`EggUpdateImporterService`); an ID that no longer points at our egg counts as not imported.
- **Egg**: PTDL_v2, author `bepislvr@users.noreply.github.com` (the panel requires an e-mail), install script `mkdir -p
  /mnt/server` only, config copied from the stock Vanilla egg (server.properties port, done line, `stop`),
  `START_SCRIPT` with rules `nullable|string|max:64|regex:/^[A-Za-z0-9._-]{1,61}\.sh$/`, not user-editable, so the server
  can be created with it empty and users cannot point the startup at another file.
- **Allocation**: must exist, be on the chosen node and have no server (ServerCreationService checks neither). Node in
  maintenance is refused.
- **Order of checks**: input, egg, owner, node, allocation, image (from the egg's list), panel-wide slot, then the
  CurseForge lookup (2 calls + CDN HEADs), then the archive's file list (1 or 2 CDN Range requests), then the pack-type
  rules, then creation. No server exists until all have passed.
- **Manifest detection before creation**: the zip central directory is read with Range requests (`bytes=-65557`, then
  the directory if it starts earlier; ZIP64 handled; caps of 4 MiB directory and 100,000 entries). Only a manifest this
  read confirms refuses. Changed 2026-12-08 (owner): any other failure (no 206, unreadable or too large archive, network
  error) does not refuse; the 202 answer carries `contentsChecked: false` and a `contentsNote` the form shows, the run
  state keeps `contentsChecked`, and after the install the run checks the new server's root: a root `manifest.json` file
  without a start script (folders do not count) ends the run as failed and deletable, with the start script untouched.
- **Bootstrap**: `fileLength` under 1 MiB needs `confirm_bootstrap`; the first attempt answers 422 with
  `needsBootstrapConfirm` and the page shows the checkbox.
- **Server data**: name typed by the admin, description our fixed line, `external_id` null, `START_SCRIPT` empty,
  `skip_scripts` false (the egg's empty install runs, which is what the run waits for), `start_on_completion` false,
  swap 0, io 500, OOM killer disabled, no databases/backups/extra allocations.
- **Run**: state key `modpackinstaller:create:<runId>` with our fields only (`CreateRunStore::KEYS`); TTL 2 h running,
  1 h after the end, not deleted when read (a failed run must stay readable for the delete button). Egg install wait:
  poll every 3 s, `installed` = status null and `installed_at` set, `install_failed` stops, 15 min deadline stops. Then the
  power state check, the Part 2 install, start script detection. Locks: the server's install lock and one shared slot,
  TTL = PHP time limit = 900 + 3000 + 300 s; a stale run (no heartbeat for 120 s, 960 s extracting) releases them by
  owner token and becomes deletable.
- **Delete button**: only for a failed run (`deletable`), only after the exact server name is typed, through the panel's
  `ServerDeletionService` (not forced), under the server's install lock.
- **Loader/Java check** on the server page: `fitWarnings[]` per version in `/resolve`, from the main file's
  `gameVersions` against the server's egg name and image. Shown under the version select; never blocks; not stored.
  Whether the server pack file's own `gameVersions` should be used instead is the owner's optional check (not run).

## Found along the way (not part of this feature)

- Done in #17: README note on `.env` (root:www-data 640); the test panel's `.env` is now 640.
- Done: the "PR14 temp" server was removed in the PR #14 cleanup. The test panel has no servers since 2026-12-08.
