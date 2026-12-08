<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Support\Facades\Cache;

/**
 * State of an admin "create a server from a modpack" run, in the panel's cache, keyed by a random run ID.
 *
 * Only our own values (API terms 3.1): IDs, state, step, percent, our messages, the server's panel ID and short
 * identifier, the chosen image tag and start script (from the server's own files), times, and the run's lock names
 * with their random owner tokens. Never the pack, file, URL or size. write() drops any other key.
 *
 * Unlike a server-page install, a finished run is not deleted when read: a failed run must stay readable so the
 * admin can delete the server it created. It expires FINISHED_TTL after the end.
 */
class CreateRunStore
{
    public const RUNNING = 'running';
    public const DONE = 'done';
    public const FAILED = 'failed';

    public const STEPS = ['creating', 'waiting_for_egg_install', WingsPackInstaller::STEP_DOWNLOADING,
        WingsPackInstaller::STEP_VERIFYING, WingsPackInstaller::STEP_EXTRACTING, WingsPackInstaller::STEP_CLEANING_UP,
        'configuring', 'done'];

    public const RUNNING_TTL = 7200;
    public const FINISHED_TTL = 3600;
    public const STALE_SECONDS = InstallJobStore::STALE_SECONDS;
    public const STALE_SECONDS_EXTRACTING = InstallJobStore::STALE_SECONDS_EXTRACTING;

    private const KEYS = ['id', 'state', 'step', 'percent', 'message', 'warnings', 'serverId', 'serverIdentifier',
        'image', 'startScript', 'deletable', 'contentsChecked', 'startedAt', 'updatedAt', 'locks'];

    private const LOCK_NAME = '/^modpackinstaller:install-(lock:[0-9a-f-]{36}|slot:\d{1,2})$/';

    /** @var \Closure():int */
    public \Closure $now;

    public function __construct()
    {
        $this->now = static fn (): int => time();
    }

    public static function key(string $runId): string
    {
        return 'modpackinstaller:create:' . $runId;
    }

    public static function validId(string $runId): bool
    {
        return (bool) preg_match('/^[0-9a-f]{16}$/', $runId);
    }

    /** @param list<array{0:string,1:string}> $locks */
    public function start(string $runId, int $serverId, string $identifier, string $image, array $locks, bool $contentsChecked = true): void
    {
        $now = ($this->now)();
        $this->write($runId, [
            'id' => $runId, 'state' => self::RUNNING, 'step' => 'waiting_for_egg_install', 'percent' => null,
            'message' => null, 'warnings' => [], 'serverId' => $serverId, 'serverIdentifier' => $identifier,
            'image' => $image, 'startScript' => null, 'deletable' => false, 'contentsChecked' => $contentsChecked,
            'startedAt' => $now, 'updatedAt' => $now,
            'locks' => array_values(array_filter($locks, static fn ($l) => is_array($l) && count($l) === 2
                && is_string($l[0]) && preg_match(self::LOCK_NAME, $l[0]) && is_string($l[1]) && $l[1] !== '')),
        ], self::RUNNING_TTL);
    }

    public function progress(string $runId, string $step, ?int $percent): void
    {
        $run = $this->raw($runId);
        if ($run === null || $run['state'] !== self::RUNNING) {
            return;
        }
        $run['step'] = in_array($step, self::STEPS, true) ? $step : $run['step'];
        $run['percent'] = $percent === null ? null : max(0, min(100, $percent));
        $run['updatedAt'] = ($this->now)();
        $this->write($runId, $run, self::RUNNING_TTL);
    }

    /** @param list<string> $warnings */
    public function finish(string $runId, bool $ok, string $message, array $warnings = [], ?string $startScript = null, bool $deletable = false): void
    {
        $run = $this->raw($runId);
        if ($run === null) {
            return;
        }
        $run['state'] = $ok ? self::DONE : self::FAILED;
        $run['step'] = 'done';
        $run['percent'] = null;
        $run['message'] = $message;
        $run['warnings'] = array_values(array_filter($warnings, 'is_string'));
        $run['startScript'] = $startScript !== null && preg_match(StartScriptDetector::VALUE_PATTERN, $startScript) ? $startScript : null;
        $run['deletable'] = !$ok && $deletable;
        $run['updatedAt'] = ($this->now)();
        $run['locks'] = [];
        $this->write($runId, $run, self::FINISHED_TTL);
    }

    /**
     * The run as the status endpoint reports it. A running run without a heartbeat is marked failed (its server can
     * then be deleted) and its own locks are released by owner token.
     */
    public function get(string $runId): ?array
    {
        $run = $this->raw($runId);
        if ($run === null || $run['state'] !== self::RUNNING) {
            return $run;
        }
        $limit = $run['step'] === WingsPackInstaller::STEP_EXTRACTING ? self::STALE_SECONDS_EXTRACTING : self::STALE_SECONDS;
        if (($this->now)() - $run['updatedAt'] <= $limit) {
            return $run;
        }
        foreach (is_array($run['locks'] ?? null) ? $run['locks'] : [] as $held) {
            if (is_array($held) && is_string($held[0] ?? null) && preg_match(self::LOCK_NAME, $held[0]) && is_string($held[1] ?? null)) {
                Cache::restoreLock($held[0], $held[1])->release();
            }
        }
        $run['locks'] = [];
        $run['state'] = self::FAILED;
        $run['step'] = 'done';
        $run['percent'] = null;
        $run['message'] = 'The run stopped unexpectedly on the panel. The server was kept; check it, or delete it below.';
        $run['deletable'] = true;
        $run['updatedAt'] = ($this->now)();
        $this->write($runId, $run, self::FINISHED_TTL);

        return $run;
    }

    public function forget(string $runId): void
    {
        Cache::forget(self::key($runId));
    }

    private function raw(string $runId): ?array
    {
        if (!self::validId($runId)) {
            return null;
        }
        $run = Cache::get(self::key($runId));

        return is_array($run) && is_string($run['id'] ?? null) && is_string($run['state'] ?? null) ? $run : null;
    }

    private function write(string $runId, array $run, int $ttl): void
    {
        Cache::put(self::key($runId), array_intersect_key($run, array_flip(self::KEYS)), $ttl);
    }
}
