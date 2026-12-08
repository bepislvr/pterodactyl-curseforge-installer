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

    private const KEYS = ['id', 'state', 'step', 'percent', 'message', 'warnings', 'startedAt', 'updatedAt'];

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

    public function start(Server $server, string $id): void
    {
        $now = ($this->now)();
        $this->write($server, [
            'id' => $id, 'state' => self::RUNNING, 'step' => 'starting', 'percent' => null,
            'message' => null, 'warnings' => [], 'startedAt' => $now, 'updatedAt' => $now,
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
        $this->write($server, $job, self::FINISHED_TTL);
    }

    /**
     * What the status endpoint reports. A finished job is deleted once it has been read; a running job that has
     * stopped sending heartbeats is reported as failed and deleted. Returns null when there is no job.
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
            $job['message'] = 'The install stopped unexpectedly on the panel. Check the Files tab before trying again. ' .
                'A new install on this server may be refused for up to an hour, until the old one\'s lock expires.';
            $job['warnings'] = [];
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
