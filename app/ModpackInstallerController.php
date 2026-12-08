<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Pterodactyl\Models\Permission;
use Pterodactyl\Models\Server;

class ModpackInstallerController extends ClientApiController
{
    /**
     * Seconds an install lock (and slot) lives if the job dies without releasing it, and the job's PHP time limit.
     * Longer than the longest job: download deadline (WingsPackInstaller::DOWNLOAD_DEADLINE, 1800 s) + extraction
     * (WingsPackInstaller::EXTRACT_TIMEOUT, 900 s) + the short Wings calls around them (see JobLimitsTest).
     */
    public const INSTALL_LOCK_SECONDS = 3000;

    /** The job's PHP time limit, set when it starts after the response. */
    public const JOB_TIME_LIMIT = self::INSTALL_LOCK_SECONDS;

    /**
     * Installs that may run at the same time on the whole panel. Each job keeps a PHP-FPM worker busy after the
     * response until Wings has finished, and the worker pool is shared with the rest of the panel.
     */
    public const MAX_CONCURRENT_INSTALLS = 2;

    public function __construct(
        private CurseForgeClient $curseforge,
        private WingsPackInstaller $installer,
        private InstallJobStore $jobs,
        private AfterResponse $afterResponse,
    ) {
        parent::__construct();
    }

    /** Look up a modpack by ID/URL/slug and list installable (server pack) versions. */
    public function resolve(Request $request, Server $server): JsonResponse
    {
        $this->requirePermission($request, $server);
        $data = $request->validate(['query' => 'required|string|max:255']);

        try {
            $mod = $this->curseforge->resolveModpack($data['query']);
            $files = $this->curseforge->serverPackFiles($mod['id']);
        } catch (CurseForgeException $e) {
            return $this->curseForgeError($e);
        }

        if ($files['versions'] === []) {
            return $this->noStore(new JsonResponse([
                'error' => $files['truncated']
                    ? sprintf(
                        'No server pack was found in the first %d files of this modpack. It has more files than this '
                        . 'extension checks, so an older server pack may exist; it cannot be installed from here.',
                        $files['filesChecked']
                    )
                    : 'This modpack has no server pack. Only packs with an official server pack are supported.',
            ], 422));
        }

        // Loader and Java fit against this server's egg and image: warnings only, shown before the install starts. They
        // quote names from CurseForge, so they live in this response only.
        $eggName = (string) ($server->egg?->name ?? '');
        $image = is_string($server->image ?? null) ? $server->image : null;
        $versions = array_map(fn (array $v) => $v + ['fitWarnings' => LoaderCheck::warnings($v['gameVersions'], $eggName, $image)], $files['versions']);

        return $this->noStore(new JsonResponse([
            'modpack' => $mod,
            'versions' => $versions,
            // True when the pack has more files than one lookup reads: older server packs may be missing.
            'filesTruncated' => $files['truncated'],
            'filesChecked' => $files['filesChecked'],
        ]));
    }

    /** Browse/search modpacks (most popular first). Paginated with index/page_size. */
    public function search(Request $request, Server $server): JsonResponse
    {
        $this->requirePermission($request, $server);
        $data = $request->validate([
            'query' => 'nullable|string|max:100',
            'index' => 'nullable|integer|min:0|max:9950',
            'page_size' => 'nullable|integer|min:1|max:50',
        ]);

        try {
            $result = $this->curseforge->searchModpacks(
                $data['query'] ?? '',
                (int) ($data['index'] ?? 0),
                (int) ($data['page_size'] ?? 20)
            );
        } catch (CurseForgeException $e) {
            return $this->curseForgeError($e);
        }

        return $this->noStore(new JsonResponse($result));
    }

    /**
     * Start an install: the checks, the CurseForge lookup and the file name check happen in this request; the
     * download, extraction and cleanup run after the response has been sent (AfterResponse). Answers 202 with a job
     * ID; the page then polls installStatus(). Every answer carries Cache-Control: no-store: it can hold CurseForge
     * data such as the file name (API terms 3.1).
     */
    public function install(Request $request, Server $server): JsonResponse
    {
        return $this->noStore($this->startInstall($request, $server));
    }

    /**
     * The state of the server's install job. Holds only our own values (InstallJobStore). A finished job's result is
     * returned once and then deleted.
     */
    public function installStatus(Request $request, Server $server): JsonResponse
    {
        $this->requirePermission($request, $server);
        $job = $this->jobs->take($server);
        if ($job === null) {
            return $this->noStore(new JsonResponse(['state' => 'none']));
        }

        return $this->noStore(new JsonResponse([
            'jobId' => $job['id'],
            'state' => $job['state'],
            'step' => $job['step'],
            'percent' => $job['percent'],
            'message' => $job['message'],
            'warnings' => $job['warnings'],
            'startedAt' => $job['startedAt'],
        ]));
    }

    private function startInstall(Request $request, Server $server): JsonResponse
    {
        $this->requirePermission($request, $server);
        $data = $request->validate([
            'mod_id' => 'required|integer|min:1',
            'server_pack_file_id' => 'required|integer|min:1',
        ]);

        // Wings reports a server as "offline" while its egg install runs in a separate container, so the power state
        // check below would not catch it. (The panel's client API middleware also refuses servers that are not
        // installed; this check does not rely on that.) Refused before any lock, Wings or CurseForge request.
        if (in_array($server->status, ['installing', 'install_failed'], true)) {
            return new JsonResponse([
                'error' => $server->status === 'installing'
                    ? 'The panel is still installing this server (egg install). Wait until it has finished, then try again.'
                    : 'The panel\'s install of this server failed. Reinstall the server first, then try again.',
            ], 422);
        }

        // One install per server at a time. The lock holds nothing but the server's UUID (in its name) and
        // Laravel's random owner token: no CurseForge data. It is taken before any CurseForge request is made, and
        // held until the job has finished.
        $lock = Cache::lock(self::installLockKey($server), self::INSTALL_LOCK_SECONDS);
        if (!$lock->get()) {
            return new JsonResponse([
                'error' => 'An installation is already running on this server. Wait for it to finish, then check the Files tab.',
            ], 422);
        }

        // At most MAX_CONCURRENT_INSTALLS on the whole panel. Each slot is a lock with a fixed name and no
        // CurseForge data, like the per-server lock.
        [$slotName, $slot] = $this->takeInstallSlot() ?? [null, null];
        if ($slot === null) {
            $lock->release();

            return new JsonResponse([
                'error' => sprintf(
                    '%d modpack installs are already running on this panel. Try again shortly.',
                    self::MAX_CONCURRENT_INSTALLS
                ),
            ], 422);
        }

        // From here on, the job releases both locks when it ends. Until it has been handed over, this method does.
        $handedOver = false;
        try {
            $response = $this->prepareAndStart($server, (int) $data['mod_id'], (int) $data['server_pack_file_id'], $lock, $slot, [
                [self::installLockKey($server), $lock->owner()],
                [$slotName, $slot->owner()],
            ]);
            $handedOver = $response->getStatusCode() === 202;

            return $response;
        } finally {
            if (!$handedOver) {
                $slot->release();
                $lock->release();
            }
        }
    }

    /** Name of the cache lock that marks a running install on a server. Contains the server's UUID and nothing else. */
    public static function installLockKey(Server $server): string
    {
        return 'modpackinstaller:install-lock:' . $server->uuid;
    }

    /** Name of one of the panel-wide install slots (0 to MAX_CONCURRENT_INSTALLS - 1). */
    public static function installSlotKey(int $slot): string
    {
        return 'modpackinstaller:install-slot:' . $slot;
    }

    /** @return array{0:string,1:Lock}|null the slot's name and lock */
    private function takeInstallSlot(): ?array
    {
        for ($i = 0; $i < self::MAX_CONCURRENT_INSTALLS; $i++) {
            $slot = Cache::lock(self::installSlotKey($i), self::INSTALL_LOCK_SECONDS);
            if ($slot->get()) {
                return [self::installSlotKey($i), $slot];
            }
        }

        return null;
    }

    /** Everything that can be refused quickly, then the job. Returns 202 only when the job was handed over. */
    /** @param list<array{0:string,1:string}> $locks names and owner tokens of the lock and slot, for InstallJobStore */
    private function prepareAndStart(Server $server, int $modId, int $serverPackFileId, Lock $lock, Lock $slot, array $locks): JsonResponse
    {
        // Extracting into a running server can corrupt its world and files. Checked with Wings before any
        // CurseForge request, so a refusal costs no API calls. The job checks again before extracting.
        try {
            $state = $this->installer->powerState($server);
        } catch (InstallException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 422);
        }
        if ($state !== 'offline') {
            return new JsonResponse([
                'error' => sprintf(
                    'The server is %s. Stop it first (Console tab), then start the install again. Nothing was downloaded.',
                    $state === 'unknown' ? 'not stopped' : $state
                ),
            ], 422);
        }

        try {
            $download = $this->curseforge->serverPackDownload($modId, $serverPackFileId);
        } catch (CurseForgeException $e) {
            return $this->curseForgeError($e);
        }

        // serverPackDownload() already checked every redirect hop; check the final URL again before it reaches Wings.
        if (!CurseForgeClient::isAllowedDownloadUrl($download['url'])) {
            return new JsonResponse([
                'error' => 'Refusing to download from an unexpected location: ' . CurseForgeClient::describeUrl($download['url']),
            ], 422);
        }

        $fileName = basename($download['fileName']);

        // Refused here, in this response, because the message names the file (CurseForge data must not be stored).
        try {
            $this->installer->assertNameFree($server, $fileName);
        } catch (InstallException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 422);
        }

        // Our own random ID. The URL, file name and size stay in this PHP process's memory only.
        $jobId = bin2hex(random_bytes(8));
        // The locks' names and random owner tokens go with it, so a job found dead can have exactly its own locks
        // released (InstallJobStore::take()).
        $this->jobs->start($server, $jobId, $locks);

        $url = $download['url'];
        $size = $download['fileLength'];
        $installer = $this->installer;
        $jobs = $this->jobs;
        // WingsPackInstaller writes no CurseForge data into its messages and scrubs Wings' own; this second pass makes
        // sure nothing that names the file or its URL reaches the job state.
        $clean = static fn (string $text): string => WingsPackInstaller::scrub($text, $url, $fileName);
        $this->afterResponse->run(static function () use ($installer, $jobs, $server, $jobId, $url, $fileName, $size, $lock, $slot, $clean): void {
            @set_time_limit(self::JOB_TIME_LIMIT);
            ignore_user_abort(true);
            try {
                $warnings = $installer->pullAndExtract(
                    $server,
                    $url,
                    $fileName,
                    $size,
                    static fn (string $step, ?int $percent) => $jobs->progress($server, $jobId, $step, $percent)
                );
                $jobs->finish($server, $jobId, InstallJobStore::INSTALLED, null, array_map($clean, $warnings));
            } catch (InstallException $e) {
                $jobs->finish($server, $jobId, InstallJobStore::FAILED, $clean($e->getMessage()));
            } catch (\Throwable $e) {
                // Not logged: the exception could carry the URL or the file name.
                $jobs->finish($server, $jobId, InstallJobStore::FAILED, 'The install stopped because of an unexpected ' .
                    'error on the panel. Check the Files tab before trying again.');
            } finally {
                $slot->release();
                $lock->release();
            }
        });

        return new JsonResponse(['status' => 'started', 'jobId' => $jobId, 'file' => $fileName], 202);
    }

    /**
     * CurseForge errors as {"error": ...} with HTTP 422. When the author has disabled third-party distribution,
     * the project's CurseForge page is included so the UI can link to it for a manual download.
     */
    private function curseForgeError(CurseForgeException $e): JsonResponse
    {
        $body = ['error' => $e->getMessage()];
        if ($e instanceof DistributionDisabledException) {
            $body['distributionDisabled'] = true;
            $body['projectUrl'] = $e->projectUrl;
        }

        return $this->noStore(new JsonResponse($body, 422));
    }

    /** CurseForge data must not be saved or cached (API terms 3.1): tell browsers and proxies not to store it. */
    private function noStore(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function requirePermission(Request $request, Server $server): void
    {
        if (!$request->user()->can(Permission::ACTION_FILE_CREATE, $server)) {
            abort(403, 'You do not have permission to create files on this server.');
        }
    }
}
