<?php

namespace ModpackInstaller\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use PHPUnit\Framework\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\InstallException;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\WingsPackInstaller;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Pterodactyl\Repositories\Wings\DaemonFileRepository;
use Pterodactyl\Repositories\Wings\DaemonServerRepository;
use Psr\Http\Message\ResponseInterface;

/**
 * WingsPackInstaller against a scripted Wings: what it asks the node to do, in which order, and what it reports.
 * No network: the pull goes through a Guzzle mock handler, the other calls through a fake file repository.
 */
class WingsPackInstallerTest extends TestCase
{
    private const URL = 'https://mediafilez.forgecdn.net/files/2002/100/ServerPack-1.0.zip';
    private const FILE = 'ServerPack-1.0.zip';
    /** A normal server pack size (well above SMALL_PACK_BYTES). */
    private const BIG = 184729659;

    private const MANIFEST_WARNING = 'The server root has a manifest.json file but no start script (.sh, .bat or .cmd). '
        . 'The pack may be in CurseForge\'s client format and may need extra setup before it can start, such as installing '
        . 'the mod loader and the mods it lists. Check its CurseForge page for server instructions.';

    /** A fake file repository: a server root listing that changes as files are pulled and deleted. */
    private function files(): object
    {
        return new class extends DaemonFileRepository {
            /** @var array<int,array{name:string,size:int}> */
            public array $root = [];
            /** Size of the file the pull "writes" (null: the pull writes nothing). */
            public ?int $pulledSize = null;
            /** @var array<int,string> */
            public array $log = [];
            /** @var array<int,array> */
            public array $pulls = [];
            public ?\Throwable $pullError = null;
            public ?DaemonConnectionException $deleteError = null;
            public ?DaemonConnectionException $decompressError = null;
            public ?DaemonConnectionException $listError = null;
            /** Thrown by listings made after the archive was extracted. */
            public ?DaemonConnectionException $listErrorAfterExtract = null;
            /** @var array<int,array> entries the extraction "writes" into the root */
            public array $extracted = [];
            public bool $didExtract = false;

            public function getHttpClient(array $headers = []): Client
            {
                $mock = new MockHandler([function ($request, $options) {
                    $this->log[] = 'pull';
                    $this->pulls[] = ['uri' => (string) $request->getUri(), 'json' => json_decode((string) $request->getBody(), true), 'timeout' => $options['timeout'] ?? null];
                    if ($this->pulledSize !== null) {
                        $this->root[] = ['name' => self::fileFrom($request), 'size' => $this->pulledSize, 'directory' => false];
                    }
                    if ($this->pullError !== null) {
                        throw $this->pullError;
                    }

                    return new PsrResponse(200);
                }]);

                return new Client(['handler' => HandlerStack::create($mock)]);
            }

            private static function fileFrom($request): string
            {
                return json_decode((string) $request->getBody(), true)['file_name'];
            }

            public function getDirectory(string $path): array
            {
                $this->log[] = 'list ' . $path;
                if ($this->listError !== null) {
                    throw $this->listError;
                }
                if ($this->didExtract && $this->listErrorAfterExtract !== null) {
                    throw $this->listErrorAfterExtract;
                }

                return $this->root;
            }

            public function deleteFiles(?string $root, array $files): ResponseInterface
            {
                $this->log[] = 'delete ' . implode(',', $files);
                if ($this->deleteError !== null) {
                    throw $this->deleteError;
                }
                $this->root = array_values(array_filter($this->root, fn ($e) => !in_array($e['name'], $files, true)));

                return new PsrResponse(204);
            }

            public function decompressFile(?string $root, string $file): ResponseInterface
            {
                $this->log[] = 'decompress ' . $file;
                if ($this->decompressError !== null) {
                    throw $this->decompressError;
                }
                $this->didExtract = true;
                array_push($this->root, ...$this->extracted);

                return new PsrResponse(204);
            }
        };
    }

    private function servers(mixed $details = ['state' => 'offline'], ?DaemonConnectionException $error = null): DaemonServerRepository
    {
        return new class($details, $error) extends DaemonServerRepository {
            public function __construct(private mixed $details, private ?DaemonConnectionException $error)
            {
            }

            public function getDetails(): array
            {
                if ($this->error !== null) {
                    throw $this->error;
                }

                return $this->details;
            }
        };
    }

    private static function wingsError(int $status, array $body): DaemonConnectionException
    {
        $request = new PsrRequest('POST', 'http://node/api');

        return new DaemonConnectionException(new RequestException('Wings said no', $request, new PsrResponse($status, [], json_encode($body))));
    }

    private function installer(object $files, ?DaemonServerRepository $servers = null): WingsPackInstaller
    {
        return new WingsPackInstaller($files, $servers ?? $this->servers());
    }

    private function server(): Server
    {
        return new Server();
    }

    public function test_a_clean_install_pulls_checks_the_size_extracts_and_deletes(): void
    {
        $files = $this->files();
        $files->pulledSize = self::BIG;

        $warnings = $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, self::BIG);

        $this->assertSame([], $warnings);
        $this->assertSame(['list /', 'pull', 'list /', 'decompress ' . self::FILE, 'delete ' . self::FILE, 'list /'], $files->log);
        $this->assertSame('/api/servers/00000000-0000-0000-0000-000000000001/files/pull', $files->pulls[0]['uri']);
        $this->assertSame(
            ['url' => self::URL, 'root' => '/', 'file_name' => self::FILE, 'use_header' => false, 'foreground' => true],
            $files->pulls[0]['json']
        );
        $this->assertSame(WingsPackInstaller::PULL_TIMEOUT, $files->pulls[0]['timeout']);
        $this->assertSame([], $files->root);
    }

    public function test_without_an_expected_size_the_size_is_not_checked(): void
    {
        $files = $this->files();
        $files->pulledSize = 99;

        $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE);

        $this->assertSame(['list /', 'pull', 'decompress ' . self::FILE, 'delete ' . self::FILE, 'list /'], $files->log);
    }

    public function test_an_existing_file_of_the_same_name_is_left_alone_and_nothing_is_downloaded(): void
    {
        $files = $this->files();
        $files->root = [['name' => self::FILE, 'size' => 5, 'directory' => false]];

        try {
            $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 1234);
            $this->fail('An existing file was not protected.');
        } catch (InstallException $e) {
            $this->assertSame(
                'A file or folder named ServerPack-1.0.zip already exists in the server root. Rename or delete it in '
                . 'the Files tab, then try again. Nothing was downloaded.',
                $e->getMessage()
            );
        }
        $this->assertSame(['list /'], $files->log);
        $this->assertSame([['name' => self::FILE, 'size' => 5, 'directory' => false]], $files->root);
    }

    public function test_a_name_that_only_looks_similar_does_not_block(): void
    {
        $files = $this->files();
        $files->root = [['name' => 'serverpack-1.0.zip', 'size' => 5], ['name' => self::FILE . '.bak', 'size' => 5]];
        $files->pulledSize = 10;

        $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 10);

        $this->assertContains('decompress ' . self::FILE, $files->log);
        $this->assertCount(2, $files->root);
    }

    public function test_a_failed_download_removes_the_partial_file_and_reports_wings_message(): void
    {
        $files = $this->files();
        $files->pulledSize = 300; // Wings wrote part of the file before failing.
        $request = new PsrRequest('POST', 'http://node/api');
        $files->pullError = new RequestException('400', $request, new PsrResponse(400, [], json_encode([
            'message' => 'An error was encountered while trying to download this file. Please try again later.',
        ])));

        try {
            $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 1234);
            $this->fail('A failed download was not reported.');
        } catch (InstallException $e) {
            $this->assertSame(
                'Download failed: An error was encountered while trying to download this file. Please try again later.',
                $e->getMessage()
            );
        }
        $this->assertSame(['list /', 'pull', 'delete ' . self::FILE], $files->log);
        $this->assertSame([], $files->root);
    }

    public function test_a_failed_cleanup_after_a_failed_download_still_reports_the_download_error(): void
    {
        $files = $this->files();
        $files->pullError = new RequestException('500', new PsrRequest('POST', 'http://node/api'), new PsrResponse(500, [], '{}'));
        $files->deleteError = self::wingsError(404, ['error' => 'not found']);

        $this->expectExceptionMessage('Download failed: could not complete the transfer on the node. Please try again.');
        $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 1234);
    }

    public function test_a_timed_out_download_is_left_to_wings_and_nothing_is_deleted(): void
    {
        $files = $this->files();
        $files->pullError = new ConnectException('cURL error 28', new PsrRequest('POST', 'http://node/api'), null, ['errno' => 28]);

        try {
            $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 1234);
            $this->fail('A timeout was not reported.');
        } catch (InstallException $e) {
            $this->assertStringContainsString('The download continues on the node', $e->getMessage());
        }
        $this->assertSame(['list /', 'pull'], $files->log);
    }

    public function test_a_download_of_the_wrong_size_is_removed_and_not_extracted(): void
    {
        $files = $this->files();
        $files->pulledSize = 1000;

        try {
            $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 1234);
            $this->fail('A size mismatch was not reported.');
        } catch (InstallException $e) {
            $this->assertSame(
                'The downloaded file is 1000 bytes, but CurseForge lists 1234 bytes for it, so it was not extracted and '
                . 'has been removed. Please try again.',
                $e->getMessage()
            );
        }
        $this->assertSame(['list /', 'pull', 'list /', 'delete ' . self::FILE], $files->log);
        $this->assertSame([], $files->root);
    }

    public function test_a_download_that_never_appears_is_reported(): void
    {
        $files = $this->files();
        $files->pulledSize = null;

        $this->expectExceptionMessage('Download failed: ServerPack-1.0.zip did not appear in the server root.');
        $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 1234);
    }

    public function test_a_failed_extraction_keeps_the_archive(): void
    {
        $files = $this->files();
        $files->pulledSize = 10;
        $files->decompressError = self::wingsError(400, ['error' => 'archive is corrupt']);

        try {
            $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 10);
            $this->fail('A failed extraction was not reported.');
        } catch (InstallException $e) {
            $this->assertSame('Extraction failed: archive is corrupt', $e->getMessage());
        }
        $this->assertNotContains('delete ' . self::FILE, $files->log);
        $this->assertSame(self::FILE, $files->root[0]['name']);
    }

    public function test_an_archive_that_cannot_be_deleted_gives_a_warning_not_an_error(): void
    {
        $files = $this->files();
        $files->pulledSize = self::BIG;
        $files->deleteError = self::wingsError(400, ['error' => 'This file is on the egg\'s denylist.']);

        $warnings = $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, self::BIG);

        $this->assertSame([
            'The pack was installed, but the downloaded archive ServerPack-1.0.zip could not be removed from the server '
            . 'root (This file is on the egg\'s denylist.). Delete it in the Files tab.',
        ], $warnings);
        $this->assertContains('decompress ' . self::FILE, $files->log);
    }

    public function test_an_unreadable_server_root_stops_before_downloading(): void
    {
        $files = $this->files();
        $files->listError = self::wingsError(502, []);

        try {
            $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 10);
            $this->fail('An unreadable root was not reported.');
        } catch (InstallException $e) {
            $this->assertSame("Could not read the server's files: could not complete the transfer on the node. Please try again.", $e->getMessage());
        }
        $this->assertSame(['list /'], $files->log);
    }

    public function test_power_state_is_read_from_wings(): void
    {
        foreach (['offline', 'starting', 'running', 'stopping'] as $state) {
            $this->assertSame($state, $this->installer($this->files(), $this->servers(['state' => $state]))->powerState($this->server()));
        }
    }

    public function test_an_odd_power_state_is_reported_as_unknown(): void
    {
        foreach ([[], ['state' => null], ['state' => 5], ['state' => 'Running <b>'], ['state' => str_repeat('a', 30)]] as $details) {
            $this->assertSame('unknown', $this->installer($this->files(), $this->servers($details))->powerState($this->server()));
        }
    }

    public function test_an_unreachable_node_gives_a_clear_power_state_error(): void
    {
        $servers = $this->servers([], self::wingsError(502, ['error' => 'node is down']));

        $this->expectException(InstallException::class);
        $this->expectExceptionMessage('Could not check whether the server is running: node is down');
        $this->installer($this->files(), $servers)->powerState($this->server());
    }
    // ---- packs that probably need extra setup (warnings only) --------------------------------------------------

    private static function file(string $name, int $size = 100): array
    {
        return ['name' => $name, 'size' => $size, 'directory' => false];
    }

    private static function dir(string $name): array
    {
        return ['name' => $name, 'size' => 4096, 'directory' => true];
    }

    private static function smallWarning(string $size): string
    {
        return "This server pack is very small ($size), so it is probably only a starter that downloads the real server "
            . 'files from other websites when the server first starts. The pack may need extra setup before it can '
            . 'start: check its CurseForge page for server instructions.';
    }

    /** Install a pack of $size bytes whose archive extracts to $entries, and return the warnings. */
    private function installPack(array $entries, int $size = self::BIG, ?object $files = null): array
    {
        $files ??= $this->files();
        $files->pulledSize = $size;
        $files->extracted = $entries;

        return $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, $size);
    }

    public function test_a_manifest_without_a_start_script_gives_a_warning(): void
    {
        // The layout of Tensura Neo Otherworld's server pack (seen live on 2026-12-03).
        $warnings = $this->installPack([self::dir('overrides'), self::dir('profileImage'), self::file('manifest.json', 25429), self::file('modlist.html', 26800)]);

        $this->assertSame([self::MANIFEST_WARNING], $warnings);
    }

    public function test_a_manifest_with_a_start_script_is_fine(): void
    {
        foreach (['start.sh', 'ServerStart.SH', 'run.bat', 'startserver.cmd'] as $script) {
            $this->assertSame([], $this->installPack([self::file('manifest.json'), self::file($script), self::dir('mods')]), $script);
        }
    }

    public function test_a_normal_server_pack_without_a_manifest_gives_no_warning(): void
    {
        $this->assertSame([], $this->installPack([self::dir('mods'), self::dir('config'), self::file('forge-installer.jar', 7000000)]));
    }

    public function test_the_manifest_check_ignores_case_but_not_folders(): void
    {
        $this->assertSame([self::MANIFEST_WARNING], $this->installPack([self::file('Manifest.JSON')]));
        $this->assertSame([], $this->installPack([self::dir('manifest.json')]), 'A folder named manifest.json is not a manifest.');
        $this->assertSame(
            [self::MANIFEST_WARNING],
            $this->installPack([self::file('manifest.json'), self::dir('start.sh'), self::file('start.sh.txt'), self::file('readme.md')]),
            'Only a file whose name ends in .sh, .bat or .cmd counts as a start script.'
        );
    }

    public function test_a_start_script_already_in_the_root_counts_too(): void
    {
        // The check looks at the whole root after extraction, so a script the server already had also counts.
        $files = $this->files();
        $files->root = [self::file('start.sh')];

        $this->assertSame([], $this->installPack([self::file('manifest.json')], self::BIG, $files));
    }

    public function test_a_very_small_pack_gives_a_warning(): void
    {
        // Craftoria's server pack was 7,806 bytes: a starter that downloads the server on first start.
        $this->assertSame([self::smallWarning('7.6 KB')], $this->installPack([self::file('startserver.sh'), self::file('server-setup-config.yaml')], 7806));
        $this->assertSame([self::smallWarning('812 bytes')], $this->installPack([self::file('start.sh')], 812));
        $this->assertSame([self::smallWarning('1024.0 KB')], $this->installPack([self::file('start.sh')], WingsPackInstaller::SMALL_PACK_BYTES - 1));
    }

    public function test_the_size_threshold_is_one_mebibyte(): void
    {
        $this->assertSame(1048576, WingsPackInstaller::SMALL_PACK_BYTES);
        $this->assertSame([], $this->installPack([self::file('start.sh')], WingsPackInstaller::SMALL_PACK_BYTES));
    }

    public function test_without_a_listed_size_there_is_no_size_warning(): void
    {
        $files = $this->files();
        $files->pulledSize = 10;
        $files->extracted = [self::file('start.sh')];

        $this->assertSame([], $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE));
    }

    public function test_all_warnings_together_and_the_install_still_succeeds(): void
    {
        $files = $this->files();
        $files->deleteError = self::wingsError(400, ['error' => 'denied']);

        $warnings = $this->installPack([self::file('manifest.json')], 5000, $files);

        $this->assertCount(3, $warnings);
        $this->assertSame(self::smallWarning('4.9 KB'), $warnings[0]);
        $this->assertSame(self::MANIFEST_WARNING, $warnings[1]);
        $this->assertStringContainsString('could not be removed from the server root (denied)', $warnings[2]);
    }

    public function test_a_root_that_cannot_be_listed_after_extraction_does_not_fail_the_install(): void
    {
        $files = $this->files();
        $files->listErrorAfterExtract = self::wingsError(500, ['error' => 'busy']);

        $warnings = $this->installPack([self::file('manifest.json')], 5000, $files);

        $this->assertSame([self::smallWarning('4.9 KB')], $warnings, 'The size warning still comes; the manifest check is skipped.');
        $this->assertSame('list /', end($files->log));
    }

    public function test_nothing_is_checked_when_the_install_fails(): void
    {
        $files = $this->files();
        $files->decompressError = self::wingsError(400, ['error' => 'bad archive']);
        $files->pulledSize = 5000;
        $files->extracted = [self::file('manifest.json')];

        try {
            $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 5000);
            $this->fail('A failed extraction must throw.');
        } catch (\Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\InstallException $e) {
            $this->assertStringStartsWith('Extraction failed: ', $e->getMessage());
        }
        $this->assertSame(['list /', 'pull', 'list /', 'decompress ' . self::FILE], $files->log);
    }
}
