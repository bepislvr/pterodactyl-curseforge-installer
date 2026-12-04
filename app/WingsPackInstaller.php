<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Pterodactyl\Repositories\Wings\DaemonFileRepository;
use Pterodactyl\Repositories\Wings\DaemonServerRepository;

/**
 * Has Wings download an archive into the server root and extract it.
 *
 * This class does not validate the URL. Callers must only pass URLs that passed
 * CurseForgeClient::isAllowedDownloadUrl() (the controller does).
 */
class WingsPackInstaller
{
    /** Seconds the panel waits for Wings to finish a foreground download. */
    public const PULL_TIMEOUT = 600;

    /**
     * Server packs smaller than this (1 MiB) are warned about: a real server with its mods is far larger, so such a
     * pack is almost always a starter that downloads the server files when the server first starts.
     */
    public const SMALL_PACK_BYTES = 1048576;

    /** File endings that count as a start script in the server root. */
    public const START_SCRIPT_EXTENSIONS = ['sh', 'bat', 'cmd'];

    public function __construct(private DaemonFileRepository $files, private DaemonServerRepository $servers)
    {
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
     * Download the archive into the server root, check its size, extract it and delete it.
     *
     * $expectedSize is the size CurseForge lists for the file; when given, a download of any other size is
     * removed without being extracted. Returns warnings for things that went wrong after the pack was installed.
     *
     * @return list<string>
     *
     * @throws InstallException with a user-readable message
     */
    public function pullAndExtract(Server $server, string $url, string $fileName, ?int $expectedSize = null): array
    {
        $repo = $this->files->setServer($server);

        // Wings overwrites a file of the same name, and on a failed download this method deletes the file it was
        // writing. Both are only safe when no such file existed before, so refuse instead of touching the user's file.
        if ($this->rootEntry($repo, $fileName) !== null) {
            throw new InstallException(sprintf(
                'A file or folder named %s already exists in the server root. Rename or delete it in the Files tab, ' .
                'then try again. Nothing was downloaded.',
                $fileName
            ));
        }

        // DaemonFileRepository::pull() uses the panel's Guzzle timeout (GUZZLE_TIMEOUT, default 15s),
        // which is too short for a foreground download. Same Wings endpoint, per-request timeout.
        try {
            $repo->getHttpClient()->post(
                sprintf('/api/servers/%s/files/pull', $server->uuid),
                [
                    'json' => [
                        'url' => $url,
                        'root' => '/',
                        'file_name' => $fileName,
                        'use_header' => false,
                        'foreground' => true,
                    ],
                    'timeout' => self::PULL_TIMEOUT,
                ]
            );
        } catch (GuzzleException $e) {
            // cURL error 28: the panel stopped waiting, but Wings keeps downloading in the background and
            // leaves the archive in the server root without extracting it.
            if ($e instanceof TransferException && method_exists($e, 'getHandlerContext')
                && ($e->getHandlerContext()['errno'] ?? null) === 28) {
                throw new InstallException(sprintf(
                    'The node was still downloading %s after %d minutes, so the panel stopped waiting. ' .
                    'The download continues on the node: when %s appears in the Files tab, extract it there.',
                    $fileName,
                    intdiv(self::PULL_TIMEOUT, 60),
                    $fileName
                ));
            }
            // Wings keeps whatever it wrote before the failure. The name was free before the pull (checked
            // above), so this can only be the partial download.
            $this->tryDelete($repo, $fileName);

            throw new InstallException('Download failed: ' . $this->wingsMessage($e));
        }

        if ($expectedSize !== null) {
            $entry = $this->rootEntry($repo, $fileName);
            $size = is_array($entry) && is_numeric($entry['size'] ?? null) ? (int) $entry['size'] : null;
            if ($size !== $expectedSize) {
                $this->tryDelete($repo, $fileName);

                throw new InstallException($size === null
                    ? sprintf('Download failed: %s did not appear in the server root.', $fileName)
                    : sprintf(
                        'The downloaded file is %d bytes, but CurseForge lists %d bytes for it, so it was not ' .
                        'extracted and has been removed. Please try again.',
                        $size,
                        $expectedSize
                    ));
            }
        }

        // decompressFile() has its own 15 minute timeout.
        try {
            $repo->decompressFile('/', $fileName);
        } catch (DaemonConnectionException $e) {
            // DaemonConnectionException wraps the Guzzle error; read Wings' own message from it when there is one.
            throw new InstallException('Extraction failed: ' . $this->daemonMessage($e));
        }

        // The archive is no longer needed and would otherwise use the server's disk quota (often hundreds of MB).
        // On a failed extraction it is kept so the user can inspect or extract it by hand.
        $cleanup = [];
        try {
            $repo->deleteFiles('/', [$fileName]);
        } catch (DaemonConnectionException $e) {
            // The pack is installed; a leftover archive is not worth failing the install for, but the user should
            // know it is there. Wings 1.13.6+ refuses deletes of names on the egg's file denylist, for example.
            $cleanup[] = sprintf(
                'The pack was installed, but the downloaded archive %s could not be removed from the server root (%s). ' .
                'Delete it in the Files tab.',
                $fileName,
                $this->daemonMessage($e)
            );
        }

        return [...$this->setupWarnings($repo, $expectedSize), ...$cleanup];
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
            $warnings[] = sprintf(
                'This server pack is very small (%s), so it is probably only a starter that downloads the real server ' .
                'files from other websites when the server first starts. The pack may need extra setup before it can ' .
                'start: check its CurseForge page for server instructions.',
                self::humanSize($size)
            );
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

    /** "812 bytes", "7.6 KB" (below 1 MiB only; larger packs get no size warning). */
    private static function humanSize(int $bytes): string
    {
        return $bytes < 1024 ? sprintf('%d bytes', $bytes) : sprintf('%.1f KB', $bytes / 1024);
    }

    /** The server root's directory entry with exactly this name, or null. */
    private function rootEntry(DaemonFileRepository $repo, string $fileName): ?array
    {
        try {
            $entries = $repo->getDirectory('/');
        } catch (DaemonConnectionException $e) {
            throw new InstallException('Could not read the server\'s files: ' . $this->daemonMessage($e));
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
