<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Support\Facades\Cache;

/**
 * Admin-only "create a server from a modpack" (roadmap item 16).
 *
 * In the request: every check that can refuse (input, egg, owner, node, allocation, image, the panel-wide cap, the
 * CurseForge lookup, the archive's file list), then the server is created with the panel's own service and the
 * request answers 202 with a run ID. After the response (AfterResponse, same PHP process): wait for the egg install,
 * then the Part 2 background install, then set the start script. The server is never started and the EULA is never
 * accepted. If anything fails after creation, the server is kept and the admin can delete it (deleteServer()).
 */
class ServerCreationRun
{
    /** Longest wait for the panel to report the egg install as finished (the first image pull can be slow). */
    public const EGG_INSTALL_DEADLINE = 900;

    public const EGG_POLL_SECONDS = 3;

    /** PHP time limit of the run, and TTL of its lock and slot: egg install + the longest pack install + margin. */
    public const RUN_TIME_LIMIT = self::EGG_INSTALL_DEADLINE + ModpackInstallerController::INSTALL_LOCK_SECONDS + 300;

    /** Fixed text of ours for the server's description (never the pack's summary). */
    public const DESCRIPTION = 'Created by the Modpack Installer extension.';

    /** @var \Closure(int):void */
    public \Closure $sleep;

    /** @var \Closure():int */
    public \Closure $now;

    public function __construct(
        private CurseForgeClient $curseforge,
        private WingsPackInstaller $installer,
        private PanelGateway $panel,
        private CreateRunStore $runs,
        private AfterResponse $afterResponse,
        private ZipListing $zip,
        private ModpackEgg $egg,
    ) {
        $this->sleep = static function (int $seconds): void {
            sleep($seconds);
        };
        $this->now = static fn (): int => time();
    }

    /**
     * @param array{mod_id:int,server_pack_file_id:int,name:string,owner:string,node_id:int,allocation_id:int,memory:int,disk:int,cpu:int,image:string,confirm_bootstrap:bool} $in
     *
     * @return array{0:int,1:array<string,mixed>} HTTP status and body
     */
    public function start(array $in): array
    {
        $egg = $this->egg->current();
        if ($egg === null) {
            return self::refuse('Import the "Modpack server pack" egg first (button above).');
        }
        $name = trim($in['name']);
        if ($name === '') {
            return self::refuse('Type a name for the server.');
        }
        $owner = $this->panel->owner(trim($in['owner']));
        if ($owner === null) {
            return self::refuse('No user with that username or e-mail address exists.');
        }
        $node = $this->panel->node($in['node_id']);
        if ($node === null) {
            return self::refuse('That node does not exist.');
        }
        if ($node['maintenance']) {
            return self::refuse('That node is in maintenance mode.');
        }
        // ServerCreationService does not check these two (READ): the allocation must be on the chosen node and free.
        $allocation = $this->panel->allocation($in['allocation_id']);
        if ($allocation === null || $allocation['node_id'] !== $node['id']) {
            return self::refuse('That allocation does not exist on the chosen node.');
        }
        if ($allocation['server_id'] !== null) {
            return self::refuse('That allocation is already used by another server.');
        }
        if (!in_array($in['image'], $egg['images'], true)) {
            return self::refuse('Choose one of the egg\'s Java images.');
        }

        // The panel-wide cap is shared with server-page installs; taken before any CurseForge request.
        [$slotName, $slot] = $this->takeSlot() ?? [null, null];
        if ($slot === null) {
            return self::refuse(sprintf('%d modpack installs are already running on this panel. Try again shortly.', ModpackInstallerController::MAX_CONCURRENT_INSTALLS));
        }

        $handedOver = false;
        try {
            [$status, $body, $handedOver] = $this->checkAndCreate($in, $name, $owner, $node, $allocation, $egg, $slotName, $slot);

            return [$status, $body];
        } finally {
            if (!$handedOver) {
                $slot->release();
            }
        }
    }

    /** @return array{0:int,1:array<string,mixed>,2:bool} status, body, whether the job took over the slot */
    private function checkAndCreate(array $in, string $name, array $owner, array $node, array $allocation, array $egg, string $slotName, object $slot): array
    {
        try {
            $download = $this->curseforge->serverPackDownload($in['mod_id'], $in['server_pack_file_id']);
        } catch (DistributionDisabledException $e) {
            return [422, ['error' => $e->getMessage(), 'distributionDisabled' => true, 'projectUrl' => $e->projectUrl], false];
        } catch (CurseForgeException $e) {
            return [422, ['error' => $e->getMessage()], false];
        }
        if (!CurseForgeClient::isAllowedDownloadUrl($download['url'])) {
            return [422, ['error' => 'Refusing to download from an unexpected location: ' . CurseForgeClient::describeUrl($download['url'])], false];
        }

        // Read the archive's file list before anything is created. Only a manifest confirmed by this read refuses
        // (owner's decision, 2026-12-08). If the list cannot be read (no Range support, an archive this reader does not
        // handle, a network error), creation goes ahead and the check after the install decides instead.
        $contentsNote = null;
        try {
            $kind = ZipListing::classify($this->zip->names($download['url']));
        } catch (\Throwable $e) {
            $kind = ['manifestFormat' => false, 'rootStartScripts' => 0];
            $contentsNote = 'The pack\'s contents could not be checked before creating the server ('
                . ($e instanceof InstallException ? rtrim($e->getMessage(), '.') : 'unexpected error') . '). They are '
                . 'checked after the install instead: if the pack turns out to be in CurseForge\'s client format, the '
                . 'run says so and offers to delete the server.';
        }
        if ($kind['manifestFormat']) {
            return [422, ['error' => 'This server pack is in CurseForge\'s client format (a manifest.json and no start script): it ' .
                'contains the mod list, not a runnable server, so a server would not start from it. No server was created.'], false];
        }
        $bootstrap = $download['fileLength'] !== null && $download['fileLength'] < WingsPackInstaller::SMALL_PACK_BYTES;
        if ($bootstrap && !$in['confirm_bootstrap']) {
            return [422, ['error' => 'This server pack is very small (under 1 MiB): it is a starter that downloads the real server ' .
                'files from other websites (for example GitHub or mod hosts) when the server first starts. Those downloads are ' .
                'outside this extension\'s control. Tick the confirmation box to create the server anyway. No server was created.',
                'needsBootstrapConfirm' => true], false];
        }

        try {
            $server = $this->panel->createServer([
                'name' => $name,
                'description' => self::DESCRIPTION,
                'owner_id' => $owner['id'],
                'egg_id' => $egg['id'],
                'nest_id' => $egg['nest_id'],
                'node_id' => $node['id'],
                'allocation_id' => $allocation['id'],
                'allocation_additional' => [],
                'environment' => ['START_SCRIPT' => ''],
                'startup' => $egg['startup'],
                'image' => $in['image'],
                // The egg's install runs (it does nearly nothing); the run waits for it before installing the pack.
                'skip_scripts' => false,
                'start_on_completion' => false,
                'memory' => $in['memory'],
                'swap' => 0,
                'disk' => $in['disk'],
                'io' => 500,
                'cpu' => $in['cpu'],
                'threads' => null,
                'oom_disabled' => true,
                'database_limit' => 0,
                'allocation_limit' => 0,
                'backup_limit' => 0,
                'external_id' => null,
            ]);
        } catch (\Throwable $e) {
            // The panel's service rolls a failed creation back itself (READ: ServerCreationService). Its validation
            // messages are about our own input, so they are shown.
            $detail = $e instanceof \Illuminate\Validation\ValidationException ? ' ' . implode(' ', $e->validator->errors()->all()) : '';

            return [422, ['error' => 'The panel could not create the server.' . $detail], false];
        }

        // Nobody can start a server-page install yet (the server is still installing), so this lock is free.
        $lockName = 'modpackinstaller:install-lock:' . $server['uuid'];
        $lock = Cache::lock($lockName, self::RUN_TIME_LIMIT);
        $lock->get();

        $runId = bin2hex(random_bytes(8));
        $this->runs->start($runId, $server['id'], $server['identifier'], $in['image'], [[$lockName, $lock->owner()], [$slotName, $slot->owner()]], $contentsNote === null);

        $url = $download['url'];
        $fileName = basename($download['fileName']);
        $size = $download['fileLength'];
        $this->afterResponse->run(function () use ($runId, $server, $url, $fileName, $size, $lock, $slot): void {
            $this->job($runId, $server['id'], $url, $fileName, $size, $lock, $slot);
        });

        return [202, ['status' => 'started', 'runId' => $runId, 'serverId' => $server['id'], 'serverIdentifier' => $server['identifier'],
            'contentsChecked' => $contentsNote === null, 'contentsNote' => $contentsNote], true];
    }

    /** After the response. Stores only our own values; every message is scrubbed of the URL and file name. */
    private function job(string $runId, int $serverId, string $url, string $fileName, ?int $size, object $lock, object $slot): void
    {
        @set_time_limit(self::RUN_TIME_LIMIT);
        ignore_user_abort(true);
        $clean = static fn (string $text): string => WingsPackInstaller::scrub($text, $url, $fileName);
        try {
            $this->waitForEggInstall($runId, $serverId);
            $server = $this->panel->server($serverId);
            if ($server === null) {
                $this->runs->finish($runId, false, 'The server was deleted while the run was waiting for it.');

                return;
            }
            if (($state = $this->installer->powerState($server)) !== 'offline') {
                throw new InstallException(sprintf('The server is %s. The pack was not installed.', $state === 'unknown' ? 'not stopped' : $state));
            }

            $warnings = $this->installer->pullAndExtract($server, $url, $fileName, $size,
                fn (string $step, ?int $percent) => $this->runs->progress($runId, $step, $percent));

            $this->runs->progress($runId, 'configuring', null);
            $root = $this->installer->rootEntries($server);
            // The check after the install (as in PR #12), on the new server's root: a client-format pack is a failed
            // run, with the delete button, and the start script variable is not touched.
            if (ZipListing::classify(self::rootNames($root))['manifestFormat']) {
                $this->runs->finish($runId, false, 'The pack was installed, but it is in CurseForge\'s client format: the ' .
                    'server root has a manifest.json and no start script, so the server will not start from it. The server ' .
                    'was kept and not started; delete it below, or set it up by hand.', array_map($clean, $warnings), null, true);

                return;
            }
            $candidates = StartScriptDetector::candidates($root);
            if (count($candidates) === 1) {
                $this->panel->setStartScript($serverId, $candidates[0]);
                $message = sprintf('Done. The start script variable was set to %s. The server was not started: check it, then ' .
                    'start it from its console; accepting the Minecraft EULA stays the owner\'s own action.', $candidates[0]);
                $this->runs->finish($runId, true, $message, array_map($clean, $warnings), $candidates[0]);
            } else {
                $message = sprintf('Done, but %s, so the start script variable was left empty. Set "Start script" on the server\'s ' .
                    'Startup page (Admin > Servers > the server > Startup) to the pack\'s start script before starting it. The ' .
                    'server was not started; accepting the Minecraft EULA stays the owner\'s own action.',
                    $candidates === [] ? 'no known start script was found in the server root' : sprintf('%d possible start scripts were found', count($candidates)));
                $this->runs->finish($runId, true, $message, array_map($clean, $warnings));
            }
        } catch (InstallException $e) {
            $this->runs->finish($runId, false, $clean($e->getMessage()) . ' The server was kept; delete it below or fix it by hand.', [], null, true);
        } catch (\Throwable $e) {
            // Not logged: the exception could carry the URL or the file name.
            $this->runs->finish($runId, false, 'The run stopped because of an unexpected error on the panel. The server was kept; ' .
                'delete it below or fix it by hand.', [], null, true);
        } finally {
            $slot->release();
            $lock->release();
        }
    }

    /** Root entry names as ZipListing::classify() reads them: folders end in "/". @return list<string> */
    private static function rootNames(array $entries): array
    {
        $names = [];
        foreach ($entries as $entry) {
            if (is_array($entry) && is_string($entry['name'] ?? null)) {
                $folder = ($entry['directory'] ?? false) === true || ($entry['file'] ?? true) === false;
                $names[] = $entry['name'] . ($folder ? '/' : '');
            }
        }

        return $names;
    }

    /** Polls the server row until the egg install has finished. */
    private function waitForEggInstall(string $runId, int $serverId): void
    {
        $deadline = ($this->now)() + self::EGG_INSTALL_DEADLINE;
        while (true) {
            $state = $this->panel->serverState($serverId);
            if ($state === null) {
                throw new InstallException('The server no longer exists.');
            }
            if ($state['installed']) {
                return;
            }
            if ($state['status'] === 'install_failed') {
                throw new InstallException('The panel\'s install of the server failed (the egg install). The pack was not installed.');
            }
            if (($this->now)() >= $deadline) {
                throw new InstallException(sprintf('The server was still installing after %d minutes, so the pack was not ' .
                    'installed. Check the server\'s console on the node.', intdiv(self::EGG_INSTALL_DEADLINE, 60)));
            }
            $this->runs->progress($runId, 'waiting_for_egg_install', null);
            ($this->sleep)(self::EGG_POLL_SECONDS);
        }
    }

    /**
     * Deletes the server a failed run created, after the admin typed its name. Never for a running or successful run.
     *
     * @return array{0:int,1:array<string,mixed>}
     */
    public function deleteServer(string $runId, string $typedName): array
    {
        $run = $this->runs->get($runId);
        if ($run === null) {
            return self::refuse('This run is no longer known (results are kept for an hour). Delete the server from Admin > Servers.');
        }
        if ($run['state'] !== CreateRunStore::FAILED || $run['deletable'] !== true) {
            return self::refuse('Only a server whose run failed can be deleted here.');
        }
        $state = $this->panel->serverState((int) $run['serverId']);
        if ($state === null) {
            $this->runs->forget($runId);

            return self::refuse('The server no longer exists.');
        }
        if (trim($typedName) !== $state['name']) {
            return self::refuse('Type the server\'s exact name to confirm.');
        }
        $server = $this->panel->server((int) $run['serverId']);
        if ($server === null) {
            return self::refuse('The server no longer exists.');
        }
        $lock = Cache::lock('modpackinstaller:install-lock:' . $server->uuid, 60);
        if (!$lock->get()) {
            return self::refuse('An install is running on this server. Wait for it to end.');
        }
        try {
            $this->panel->deleteServer((int) $run['serverId']);
        } catch (\Throwable $e) {
            return self::refuse('The panel could not delete the server (is the node reachable?). Delete it from Admin > Servers.');
        } finally {
            $lock->release();
        }
        $this->runs->forget($runId);

        return [200, ['deleted' => true]];
    }

    /** @return array{0:string,1:object}|null */
    private function takeSlot(): ?array
    {
        for ($i = 0; $i < ModpackInstallerController::MAX_CONCURRENT_INSTALLS; $i++) {
            $name = ModpackInstallerController::installSlotKey($i);
            $slot = Cache::lock($name, self::RUN_TIME_LIMIT);
            if ($slot->get()) {
                return [$name, $slot];
            }
        }

        return null;
    }

    /** @return array{0:int,1:array{error:string}} */
    private static function refuse(string $message): array
    {
        return [422, ['error' => $message]];
    }
}
