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
     * Seconds an install lock lives if the request dies without releasing it. Longer than the longest install
     * the panel waits for (download 600 s + extraction 900 s).
     */
    public const INSTALL_LOCK_SECONDS = 1800;

    /**
     * Installs that may run at the same time on the whole panel. Each one keeps a PHP-FPM worker busy until Wings
     * has finished, and the worker pool is shared with the rest of the panel.
     */
    public const MAX_CONCURRENT_INSTALLS = 2;

    public function __construct(
        private CurseForgeClient $curseforge,
        private WingsPackInstaller $installer,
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

        return $this->noStore(new JsonResponse([
            'modpack' => $mod,
            'versions' => $files['versions'],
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
     * Download the server pack into the server's root and extract it. Every answer, success or error, carries
     * Cache-Control: no-store: it can hold CurseForge data such as the file name (API terms 3.1).
     */
    public function install(Request $request, Server $server): JsonResponse
    {
        return $this->noStore($this->installResponse($request, $server));
    }

    private function installResponse(Request $request, Server $server): JsonResponse
    {
        $this->requirePermission($request, $server);
        $data = $request->validate([
            'mod_id' => 'required|integer|min:1',
            'server_pack_file_id' => 'required|integer|min:1',
        ]);

        // One install per server at a time. The lock holds nothing but the server's UUID (in its name) and
        // Laravel's random owner token: no CurseForge data. It is taken before any CurseForge request is made.
        $lock = Cache::lock(self::installLockKey($server), self::INSTALL_LOCK_SECONDS);
        if (!$lock->get()) {
            return new JsonResponse([
                'error' => 'An installation is already running on this server. Wait for it to finish, then check the Files tab.',
            ], 422);
        }

        try {
            // At most MAX_CONCURRENT_INSTALLS on the whole panel. Each slot is a lock with a fixed name and no
            // CurseForge data, like the per-server lock.
            $slot = $this->takeInstallSlot();
            if ($slot === null) {
                return new JsonResponse([
                    'error' => sprintf(
                        '%d modpack installs are already running on this panel. Try again shortly.',
                        self::MAX_CONCURRENT_INSTALLS
                    ),
                ], 422);
            }

            try {
                return $this->runInstall($server, (int) $data['mod_id'], (int) $data['server_pack_file_id']);
            } finally {
                $slot->release();
            }
        } finally {
            $lock->release();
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

    private function takeInstallSlot(): ?Lock
    {
        for ($i = 0; $i < self::MAX_CONCURRENT_INSTALLS; $i++) {
            $slot = Cache::lock(self::installSlotKey($i), self::INSTALL_LOCK_SECONDS);
            if ($slot->get()) {
                return $slot;
            }
        }

        return null;
    }

    private function runInstall(Server $server, int $modId, int $serverPackFileId): JsonResponse
    {
        // Extracting into a running server can corrupt its world and files. Checked with Wings before any
        // CurseForge request, so a refusal costs no API calls.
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

        // A large pack can take longer than PHP's execution limit.
        @set_time_limit(900);

        try {
            $warnings = $this->installer->pullAndExtract($server, $download['url'], $fileName, $download['fileLength']);
        } catch (InstallException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 422);
        }

        return new JsonResponse(['status' => 'installed', 'file' => $fileName, 'warnings' => $warnings]);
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
