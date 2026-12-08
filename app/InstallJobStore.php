<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/**
 * The state of a server's install job, kept in the panel's cache while the job runs and until the page has read the
 * result once.
 *
 * Only our own values are stored (API terms 3.1): a random job ID, the state, the step, a percentage from Wings, the
 * times, and messages written by this extension. Never the pack, the file, its name, URL or size. write() drops any
 * other key, and TermsComplianceTest checks the stored value for CurseForge data.
 */
class InstallJobStore
{
    public const RUNNING = 'running';
    public const INSTALLED = 'installed';
    public const FAILED = 'failed';

    public const STEPS = ['starting', WingsPackInstaller::STEP_DOWNLOADING, WingsPackInstaller::STEP_VERIFYING,
        WingsPackInstaller::STEP_EXTRACTING, WingsPackInstaller::STEP_CLEANING_UP, 'done'];

    /** A running job's state lives this long without an update (longer than the longest possible job). */
    public const RUNNING_TTL = 3600;

    /** A finished job's result waits this long for the page to read it, then it is gone. */
    public const FINISHED_TTL = 600;

    /**
     * A running job whose last update is older than this is reported as stopped: the PHP process that ran it has died.
     * Extraction is one blocking Wings call of up to 15 minutes, so it gets more time.
     */
    public const STALE_SECONDS = 120;
    public const STALE_SECONDS_EXTRACTING = 960;

    /** `locks`: names and random owner tokens of the job's install lock and slot. Never returned by the endpoint. */
    private const KEYS = ['id', 'state', 'step', 'percent', 'message', 'warnings', 'startedAt', 'updatedAt', 'locks'];

    /** The only lock names a job state may release. */
    private const LOCK_NAME = '/^modpackinstaller:install-(lock:[0-9a-f-]{36}|slot:\d{1,2})$/';

    /** @var \Closure():int */
    public \Closure $now;

    public function __construct()
    {
        $this->now = static fn (): int => time();
    }

    /** Cache key for a server's job. Contains the server's UUID and nothing else. */
    public static function key(Server $server): string
    {
        return 'modpackinstaller:job:' . $server->uuid;
    }

    /** @param list<array{0:string,1:string}> $locks the job's lock and slot: [name, owner token] each */
    public function start(Server $server, string $id, array $locks = []): void
    {
        $now = ($this->now)();
        $this->write($server, [
            'id' => $id, 'state' => self::RUNNING, 'step' => 'starting', 'percent' => null,
            'message' => null, 'warnings' => [], 'startedAt' => $now, 'updatedAt' => $now,
            'locks' => array_values(array_filter($locks, static fn ($l) => is_array($l) && count($l) === 2
                && is_string($l[0]) && preg_match(self::LOCK_NAME, $l[0]) && is_string($l[1]) && $l[1] !== '')),
        ], self::RUNNING_TTL);
    }

    /** Records progress, and doubles as the heartbeat. Ignored when another job has taken over the server's state. */
    public function progress(Server $server, string $id, string $step, ?int $percent): void
    {
        $job = $this->raw($server);
        if ($job === null || $job['id'] !== $id || $job['state'] !== self::RUNNING) {
            return;
        }
        $job['step'] = in_array($step, self::STEPS, true) ? $step : $job['step'];
        $job['percent'] = $percent === null ? null : max(0, min(100, $percent));
        $job['updatedAt'] = ($this->now)();
        $this->write($server, $job, self::RUNNING_TTL);
    }

    /** @param list<string> $warnings */
    public function finish(Server $server, string $id, string $state, ?string $message, array $warnings = []): void
    {
        $job = $this->raw($server);
        if ($job === null || $job['id'] !== $id) {
            return;
        }
        $job['state'] = $state === self::INSTALLED ? self::INSTALLED : self::FAILED;
        $job['step'] = 'done';
        $job['percent'] = null;
        $job['message'] = $message;
        $job['warnings'] = array_values(array_filter($warnings, 'is_string'));
        $job['updatedAt'] = ($this->now)();
        // The job releases its own locks; nothing left to release.
        $job['locks'] = [];
        $this->write($server, $job, self::FINISHED_TTL);
    }

    /**
     * What the status endpoint reports. A finished job is deleted once it has been read; a running job that has
     * stopped sending heartbeats is reported as failed, its install lock and slot are released, and it is deleted.
     * Returns null when there is no job.
     *
     * Releasing goes by the owner tokens the job stored: a lock that has meanwhile expired and been taken by a new
     * install has another owner and is left alone. If no one reads the status, the locks still expire with their TTL.
     */
    public function take(Server $server): ?array
    {
        $job = $this->raw($server);
        if ($job === null) {
            return null;
        }

        if ($job['state'] === self::RUNNING) {
            $limit = $job['step'] === WingsPackInstaller::STEP_EXTRACTING ? self::STALE_SECONDS_EXTRACTING : self::STALE_SECONDS;
            if (($this->now)() - $job['updatedAt'] <= $limit) {
                return $job;
            }
            $job['state'] = self::FAILED;
            $job['step'] = 'done';
            $job['percent'] = null;
            $job['message'] = 'The install stopped unexpectedly on the panel. Check the Files tab before trying again: ' .
                'delete a leftover .zip archive of the pack there, or the next install will refuse to overwrite it.';
            $job['warnings'] = [];
            foreach (is_array($job['locks'] ?? null) ? $job['locks'] : [] as $held) {
                if (is_array($held) && is_string($held[0] ?? null) && preg_match(self::LOCK_NAME, $held[0]) && is_string($held[1] ?? null)) {
                    Cache::restoreLock($held[0], $held[1])->release();
                }
            }
        }

        Cache::forget(self::key($server));

        return $job;
    }

    private function raw(Server $server): ?array
    {
        $job = Cache::get(self::key($server));

        return is_array($job) && is_string($job['id'] ?? null) && is_string($job['state'] ?? null) ? $job : null;
    }

    private function write(Server $server, array $job, int $ttl): void
    {
        Cache::put(self::key($server), array_intersect_key($job, array_flip(self::KEYS)), $ttl);
    }
}
