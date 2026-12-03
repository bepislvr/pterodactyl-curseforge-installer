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
        $files->pulledSize = 1234;

        $warnings = $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 1234);

        $this->assertSame([], $warnings);
        $this->assertSame(['list /', 'pull', 'list /', 'decompress ' . self::FILE, 'delete ' . self::FILE], $files->log);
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

        $this->assertSame(['list /', 'pull', 'decompress ' . self::FILE, 'delete ' . self::FILE], $files->log);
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
        $files->pulledSize = 10;
        $files->deleteError = self::wingsError(400, ['error' => 'This file is on the egg\'s denylist.']);

        $warnings = $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 10);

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
}
