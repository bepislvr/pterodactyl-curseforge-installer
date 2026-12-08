<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Pterodactyl\Repositories\Wings\DaemonFileRepository;
use Pterodactyl\Repositories\Wings\DaemonServerRepository;

/**
 * Has Wings download an archive into the server root in the background, waits for it, checks it, extracts it and
 * deletes it.
 *
 * This class does not validate the URL. Callers must only pass URLs that passed
 * CurseForgeClient::isAllowedDownloadUrl() (the controller does).
 *
 * Messages of the exceptions thrown by pullAndExtract(), and the warnings it returns, are stored in the install job's
 * state (InstallJobStore) until the page has read them. They must therefore never contain data obtained from the
 * CurseForge API (file name, URL, sizes): API terms 3.1. Wings' own messages are cleaned with scrub() for the same reason.
 */
class WingsPackInstaller
{
    /** Seconds between two questions to Wings about a running download. */
    public const POLL_SECONDS = 2;

    /** A download that has not finished this many seconds after it started is cancelled. */
    public const DOWNLOAD_DEADLINE = 1800;

    /** Consecutive failed progress questions to Wings before the panel gives up on the download. */
    public const MAX_POLL_FAILURES = 5;

    /** The panel's own timeout for Wings' extraction (READ: DaemonFileRepository::decompressFile(), 60 * 15). */
    public const EXTRACT_TIMEOUT = 900;

    /** Seconds the panel waits for one answer from Wings (start, progress, cancel). */
    public const REQUEST_TIMEOUT = 30;

    /**
     * Server packs smaller than this (1 MiB) are warned about: a real server with its mods is far larger, so such a
     * pack is almost always a starter that downloads the server files when the server first starts.
     */
    public const SMALL_PACK_BYTES = 1048576;

    /** File endings that count as a start script in the server root. */
    public const START_SCRIPT_EXTENSIONS = ['sh', 'bat', 'cmd'];

    /** Steps reported to the progress callback, in order. */
    public const STEP_DOWNLOADING = 'downloading';
    public const STEP_VERIFYING = 'verifying';
    public const STEP_EXTRACTING = 'extracting';
    public const STEP_CLEANING_UP = 'cleaning_up';

    /** @var \Closure(int):void waits the given number of seconds (replaced in tests) */
    public \Closure $sleep;

    /** @var \Closure():int the current Unix time (replaced in tests) */
    public \Closure $now;

    public function __construct(private DaemonFileRepository $files, private DaemonServerRepository $servers)
    {
        $this->sleep = static function (int $seconds): void {
            sleep($seconds);
        };
        $this->now = static fn (): int => time();
    }

    /**
     * The server's power state as Wings reports it: "offline", "starting", "running" or "stopping".
     *
     * @throws InstallException when Wings cannot be asked
     */
    public function powerState(Server $server): string
    {
        try {
            $details = $this->servers->setServer($server)->getDetails();
        } catch (DaemonConnectionException $e) {
            throw new InstallException('Could not check whether the server is running: ' . $this->daemonMessage($e));
        }
        $state = is_array($details) ? ($details['state'] ?? null) : null;

        return is_string($state) && preg_match('/^[a-z_]{1,20}$/', $state) ? $state : 'unknown';
    }

    /**
     * Refuses when an entry with the archive's name already exists in the server root. Wings overwrites a file of the
     * same name, and a failed download is deleted afterwards; both are only safe when the name was free.
     *
     * Called by the controller before the install starts. Its message names the file, so it is only ever returned in
     * that response, never stored.
     *
     * @throws InstallException
     */
    public function assertNameFree(Server $server, string $fileName): void
    {
        if ($this->rootEntry($this->files->setServer($server), $fileName) !== null) {
            throw new InstallException(sprintf(
                'A file or folder named %s already exists in the server root. Rename or delete it in the Files tab, ' .
                'then try again. Nothing was downloaded.',
                $fileName
            ));
        }
    }

    /**
     * Download the archive into the server root, check its size, extract it and delete it.
     *
     * $expectedSize is the size CurseForge lists for the file; when given, a download of any other size is removed
     * without being extracted. $progress receives (step, percent or null) as the install goes on. Returns warnings for
     * things to check after a successful install.
     *
     * @param (\Closure(string,?int):void)|null $progress
     *
     * @return list<string>
     *
     * @throws InstallException with a user-readable message that contains no CurseForge data
     */
    public function pullAndExtract(Server $server, string $url, string $fileName, ?int $expectedSize = null, ?\Closure $progress = null): array
    {
        $report = $progress ?? static function (string $step, ?int $percent): void {
        };
        $scrub = fn (string $message): string => self::scrub($message, $url, $fileName);
        $repo = $this->files->setServer($server);

        // Checked again here: the name may have been taken since the controller looked.
        if ($this->rootEntry($repo, $fileName) !== null) {
            throw new InstallException('A file or folder with the archive\'s name appeared in the server root before ' .
                'the download started. Rename or delete it in the Files tab, then try again. Nothing was downloaded.');
        }

        $report(self::STEP_DOWNLOADING, 0);
        $download = $this->startPull($repo, $server, $url, $fileName, $scrub);
        $this->waitForPull($repo, $server, $download, $fileName, $report);

        $report(self::STEP_VERIFYING, null);
        $entry = $this->rootEntry($repo, $fileName);
        if ($entry === null) {
            throw new InstallException('The download failed on the node: the archive did not appear in the server ' .
                'root. Please try again.');
        }
        $size = is_numeric($entry['size'] ?? null) ? (int) $entry['size'] : null;
        if ($expectedSize !== null && $size !== $expectedSize) {
            $this->tryDelete($repo, $fileName);

            throw new InstallException('The download is incomplete or has the wrong size, so it was removed and ' .
                'nothing was extracted. Please try again.');
        }

        // The install can take many minutes; extracting into a server that was started meanwhile could corrupt it.
        $state = $this->powerState($server);
        if ($state !== 'offline') {
            $this->tryDelete($repo, $fileName);

            throw new InstallException('The server was started while the pack was downloading, so nothing was ' .
                'extracted and the download was removed. Stop the server (Console tab), then start the install again.');
        }

        $report(self::STEP_EXTRACTING, null);
        // decompressFile() has its own 15 minute timeout.
        try {
            $repo->decompressFile('/', $fileName);
        } catch (DaemonConnectionException $e) {
            // Kept on failure so the user can inspect or extract it by hand.
            throw new InstallException('Extraction failed: ' . $scrub($this->daemonMessage($e)) . ' The downloaded ' .
                'archive was kept in the server root; files extracted before the error also stay.');
        }

        // The archive is no longer needed and would otherwise use the server's disk quota (often hundreds of MB).
        $report(self::STEP_CLEANING_UP, null);
        $cleanup = [];
        try {
            $repo->deleteFiles('/', [$fileName]);
        } catch (DaemonConnectionException $e) {
            // The pack is installed; a leftover archive is not worth failing the install for, but the user should
            // know it is there. Wings 1.13.6+ refuses deletes of names on the egg's file denylist, for example.
            $cleanup[] = 'The pack was installed, but the downloaded archive could not be removed from the server root (' .
                $scrub($this->daemonMessage($e)) . '). Delete the .zip file in the Files tab.';
        }

        return [...$this->setupWarnings($repo, $expectedSize), ...$cleanup];
    }

    /**
     * The server root as Wings lists it (the server's own files).
     *
     * @return array<int,array<string,mixed>>
     *
     * @throws InstallException
     */
    public function rootEntries(Server $server): array
    {
        try {
            $entries = $this->files->setServer($server)->getDirectory('/');
        } catch (DaemonConnectionException $e) {
            throw new InstallException('Could not read the server\'s files: ' . $this->daemonMessage($e));
        }

        return is_array($entries) ? $entries : [];
    }

    /** Ask Wings to download in the background; returns Wings' download identifier. */
    private function startPull(DaemonFileRepository $repo, Server $server, string $url, string $fileName, \Closure $scrub): string
    {
        try {
            $response = $repo->getHttpClient()->post(
                sprintf('/api/servers/%s/files/pull', $server->uuid),
                [
                    'json' => [
                        'url' => $url,
                        'root' => '/',
                        'file_name' => $fileName,
                        'use_header' => false,
                        'foreground' => false,
                    ],
                    'timeout' => self::REQUEST_TIMEOUT,
                ]
            );
        } catch (GuzzleException $e) {
            throw new InstallException('The download could not be started on the node: ' . $scrub($this->wingsMessage($e)));
        }

        $body = json_decode((string) $response->getBody(), true);
        $id = is_array($body) ? ($body['identifier'] ?? null) : null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9-]{1,64}$/', $id)) {
            throw new InstallException('The node did not confirm the download. Please try again.');
        }

        return $id;
    }

    /**
     * Polls Wings until the download is no longer in its list of running downloads (finished or failed; Wings drops
     * both). Cancels it at the deadline.
     */
    private function waitForPull(DaemonFileRepository $repo, Server $server, string $download, string $fileName, \Closure $report): void
    {
        $deadline = ($this->now)() + self::DOWNLOAD_DEADLINE;
        $failures = 0;
        $percent = 0;
        while (true) {
            ($this->sleep)(self::POLL_SECONDS);

            if (($this->now)() >= $deadline) {
                $this->cancelPull($repo, $server, $download);
                // The name was free before the download, so this can only be the partial download.
                $this->tryDelete($repo, $fileName);

                throw new InstallException(sprintf(
                    'The download did not finish within %d minutes, so it was cancelled and the partial download was ' .
                    'removed. Nothing was extracted. Please try again later.',
                    intdiv(self::DOWNLOAD_DEADLINE, 60)
                ));
            }

            try {
                $response = $repo->getHttpClient()->get(
                    sprintf('/api/servers/%s/files/pull', $server->uuid),
                    ['timeout' => self::REQUEST_TIMEOUT]
                );
            } catch (GuzzleException $e) {
                if (++$failures >= self::MAX_POLL_FAILURES) {
                    // Wings may still be downloading; leave whatever it writes alone.
                    throw new InstallException('Lost contact with the node during the download. The download may still ' .
                        'finish on the node: check the Files tab before trying again.');
                }
                // Still a heartbeat: the job is alive even while Wings does not answer (each try can take 30 s).
                $report(self::STEP_DOWNLOADING, $percent);
                continue;
            }
            $failures = 0;

            $body = json_decode((string) $response->getBody(), true);
            $running = null;
            foreach (is_array($body['downloads'] ?? null) ? $body['downloads'] : [] as $item) {
                if (is_array($item) && ($item['Identifier'] ?? null) === $download) {
                    $running = $item;
                    break;
                }
            }
            if ($running === null) {
                return;
            }

            $fraction = is_numeric($running['Progress'] ?? null) ? (float) $running['Progress'] : 0.0;
            $percent = (int) max(0, min(100, floor($fraction * 100)));
            $report(self::STEP_DOWNLOADING, $percent);
        }
    }

    private function cancelPull(DaemonFileRepository $repo, Server $server, string $download): void
    {
        try {
            $repo->getHttpClient()->delete(
                sprintf('/api/servers/%s/files/pull/%s', $server->uuid, $download),
                ['timeout' => self::REQUEST_TIMEOUT]
            );
        } catch (GuzzleException $e) {
            // Wings ends every download after 12 hours on its own; the user is told it was cancelled.
        }
    }

    /**
     * Warnings, never errors, for packs that will probably not start as they are: a very small archive (a starter
     * that downloads the server later), or a server root with manifest.json and no start script (CurseForge's
     * client format). Both are guesses from what is visible after extraction, so they only inform the user.
     *
     * @param int|null $size the archive's size as CurseForge lists it (checked against the download before this)
     *
     * @return list<string>
     */
    private function setupWarnings(DaemonFileRepository $repo, ?int $size): array
    {
        $warnings = [];
        if ($size !== null && $size < self::SMALL_PACK_BYTES) {
            // No exact size: this text is stored until the page reads it, and the size comes from CurseForge.
            $warnings[] = 'This server pack is very small (under 1 MiB), so it is probably only a starter that downloads ' .
                'the real server files from other websites when the server first starts. The pack may need extra setup ' .
                'before it can start: check its CurseForge page for server instructions.';
        }

        // Best effort: if the root cannot be listed now, the install has still succeeded.
        try {
            $entries = $repo->getDirectory('/');
        } catch (DaemonConnectionException $e) {
            return $warnings;
        }

        $hasManifest = false;
        $hasStartScript = false;
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (!is_array($entry) || !is_string($entry['name'] ?? null) || ($entry['directory'] ?? false)) {
                continue;
            }
            $name = strtolower($entry['name']);
            $hasManifest = $hasManifest || $name === 'manifest.json';
            $hasStartScript = $hasStartScript
                || in_array(pathinfo($name, PATHINFO_EXTENSION), self::START_SCRIPT_EXTENSIONS, true);
        }
        if ($hasManifest && !$hasStartScript) {
            $warnings[] = 'The server root has a manifest.json file but no start script (.sh, .bat or .cmd). The pack may ' .
                'be in CurseForge\'s client format and may need extra setup before it can start, such as installing the ' .
                'mod loader and the mods it lists. Check its CurseForge page for server instructions.';
        }

        return $warnings;
    }

    /**
     * Removes the download URL and the file name (both CurseForge data) from a message, e.g. one Wings wrote, before
     * it can be stored in the job state.
     */
    public static function scrub(string $message, string $url, string $fileName): string
    {
        $replace = [];
        foreach ([$url, rawurlencode($fileName), $fileName] as $secret) {
            if ($secret !== '') {
                $replace[$secret] = 'the archive';
            }
        }
        // Longest first, so the URL is replaced before the file name inside it.
        uksort($replace, fn ($a, $b) => strlen($b) <=> strlen($a));

        return strtr($message, $replace);
    }

    /** The server root's directory entry with exactly this name, or null. */
    private function rootEntry(DaemonFileRepository $repo, string $fileName): ?array
    {
        try {
            $entries = $repo->getDirectory('/');
        } catch (DaemonConnectionException $e) {
            throw new InstallException('Could not read the server\'s files: ' . self::scrub($this->daemonMessage($e), '', $fileName));
        }
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (is_array($entry) && ($entry['name'] ?? null) === $fileName) {
                return $entry;
            }
        }

        return null;
    }

    /** Delete a file in the server root, ignoring failure (used to clean up after an error). */
    private function tryDelete(DaemonFileRepository $repo, string $fileName): void
    {
        try {
            $repo->deleteFiles('/', [$fileName]);
        } catch (DaemonConnectionException $e) {
            // Nothing more to do; the error that led here is what the user needs to see.
        }
    }

    /** Wings' own message from a DaemonConnectionException, or the exception's message. */
    private function daemonMessage(DaemonConnectionException $e): string
    {
        $prev = $e->getPrevious();

        return $prev instanceof GuzzleException ? $this->wingsMessage($prev) : $e->getMessage();
    }

    /** Pull a human message out of a Wings error response (it uses "error" or "message"). */
    private function wingsMessage(GuzzleException $e): string
    {
        if ($e instanceof RequestException && $e->hasResponse()) {
            $body = json_decode((string) $e->getResponse()->getBody(), true);
            $msg = is_array($body) ? ($body['error'] ?? $body['message'] ?? null) : null;
            if ($msg) {
                return (string) $msg;
            }
        }

        return 'could not complete the transfer on the node. Please try again.';
    }
}
