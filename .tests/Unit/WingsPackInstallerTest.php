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

    /** Seconds on the installer's clock; its sleep() advances it, so deadlines pass at once. */
    private int $clock = 1_800_000_000;

    /**
     * A fake Wings: the background pull (POST starts it, GET lists running downloads, DELETE cancels it) through a
     * Guzzle mock handler, and a server root listing that changes as files are pulled, extracted and deleted.
     */
    private function files(): object
    {
        return new class extends DaemonFileRepository {
            /** @var array<int,array{name:string,size:int}> */
            public array $root = [];
            /** Size of the file the download writes (null: it writes nothing). Written when the download starts. */
            public ?int $pulledSize = null;
            /** @var array<int,string> */
            public array $log = [];
            /** @var array<int,array> every request to the pull endpoints */
            public array $pulls = [];
            /** Thrown by the POST that starts the download. */
            public ?\Throwable $startError = null;
            /** Body of the POST's answer (Wings 1.13.6 answers 202 {"identifier": ...}). */
            public string $startBody = '{"identifier":"9b0f3c1e-1111-4222-8333-444455556666"}';
            /** Progress values the GET reports while the download runs; when used up, the download is gone (done). */
            public array $progress = [];
            /** When true, the download never finishes. */
            public bool $endless = false;
            /** @var array<int,bool> per GET, in order: true = that request fails */
            public array $pollFails = [];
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
                    $method = $request->getMethod();
                    $this->pulls[] = ['method' => $method, 'uri' => (string) $request->getUri(), 'json' => json_decode((string) $request->getBody(), true), 'timeout' => $options['timeout'] ?? null];
                    if ($method === 'POST') {
                        $this->log[] = 'pull';
                        if ($this->startError !== null) {
                            throw $this->startError;
                        }
                        if ($this->pulledSize !== null) {
                            $this->root[] = ['name' => json_decode((string) $request->getBody(), true)['file_name'], 'size' => $this->pulledSize, 'directory' => false];
                        }

                        return new PsrResponse(202, [], $this->startBody);
                    }
                    if ($method === 'DELETE') {
                        $this->log[] = 'cancel';
                        $this->endless = false;
                        $this->progress = [];

                        return new PsrResponse(204);
                    }
                    $this->log[] = 'poll';
                    if (array_shift($this->pollFails)) {
                        throw new ConnectException('cURL error 7', $request);
                    }
                    $downloads = [['Identifier' => 'someone-elses-download', 'Progress' => 0.9]];
                    if ($this->endless || $this->progress !== []) {
                        $downloads[] = ['Identifier' => '9b0f3c1e-1111-4222-8333-444455556666', 'Progress' => $this->endless ? 0.1 : array_shift($this->progress)];
                    }

                    return new PsrResponse(200, [], json_encode(['downloads' => $downloads]));
                }]);

                return new Client(['handler' => HandlerStack::create($mock)]);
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

    /** @param mixed $details Wings' server details, or a Closure returning them (called on every request) */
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

                return $this->details instanceof \Closure ? ($this->details)() : $this->details;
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
        $installer = new WingsPackInstaller($files, $servers ?? $this->servers());
        $installer->sleep = function (int $seconds): void {
            $this->clock += $seconds;
        };
        $installer->now = fn (): int => $this->clock;

        return $installer;
    }

    private function server(): Server
    {
        return new Server();
    }

    private const DOWNLOAD_ID = '9b0f3c1e-1111-4222-8333-444455556666';

    public function test_a_clean_install_pulls_in_the_background_waits_checks_extracts_and_deletes(): void
    {
        $files = $this->files();
        $files->pulledSize = self::BIG;
        $files->progress = [0.0, 0.4];

        $warnings = $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, self::BIG);

        $this->assertSame([], $warnings);
        $this->assertSame(['list /', 'pull', 'poll', 'poll', 'poll', 'list /', 'decompress ' . self::FILE, 'delete ' . self::FILE, 'list /'], $files->log);
        $uri = '/api/servers/00000000-0000-0000-0000-000000000001/files/pull';
        $this->assertSame(['POST', $uri], [$files->pulls[0]['method'], $files->pulls[0]['uri']]);
        $this->assertSame(
            ['url' => self::URL, 'root' => '/', 'file_name' => self::FILE, 'use_header' => false, 'foreground' => false],
            $files->pulls[0]['json']
        );
        foreach ($files->pulls as $request) {
            $this->assertSame(WingsPackInstaller::REQUEST_TIMEOUT, $request['timeout']);
        }
        $this->assertSame(['GET', $uri], [$files->pulls[1]['method'], $files->pulls[1]['uri']]);
        $this->assertSame([], $files->root);
    }

    public function test_progress_is_reported_step_by_step(): void
    {
        $files = $this->files();
        $files->pulledSize = self::BIG;
        $files->progress = [0.0, 0.257, 0.999, 1.7];
        $steps = [];

        $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, self::BIG, function (string $step, ?int $percent) use (&$steps) {
            $steps[] = [$step, $percent];
        });

        $this->assertSame([
            ['downloading', 0], ['downloading', 0], ['downloading', 25], ['downloading', 99], ['downloading', 100],
            ['verifying', null], ['extracting', null], ['cleaning_up', null],
        ], $steps);
    }

    public function test_without_an_expected_size_the_size_is_not_checked(): void
    {
        $files = $this->files();
        $files->pulledSize = 99;

        $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE);

        $this->assertContains('decompress ' . self::FILE, $files->log);
    }

    public function test_assert_name_free_names_the_file_in_its_refusal(): void
    {
        $files = $this->files();
        $files->root = [['name' => self::FILE, 'size' => 5, 'directory' => false]];

        try {
            $this->installer($files)->assertNameFree($this->server(), self::FILE);
            $this->fail('An existing file was not protected.');
        } catch (InstallException $e) {
            $this->assertSame(
                'A file or folder named ServerPack-1.0.zip already exists in the server root. Rename or delete it in '
                . 'the Files tab, then try again. Nothing was downloaded.',
                $e->getMessage()
            );
        }
        $this->assertSame(['list /'], $files->log);

        $files->root = [['name' => 'serverpack-1.0.zip', 'size' => 5], ['name' => self::FILE . '.bak', 'size' => 5]];
        $this->installer($files)->assertNameFree($this->server(), self::FILE);
    }

    public function test_a_name_taken_in_the_meantime_is_left_alone_and_nothing_is_downloaded(): void
    {
        $files = $this->files();
        $files->root = [['name' => self::FILE, 'size' => 5, 'directory' => false]];

        try {
            $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 1234);
            $this->fail('An existing file was not protected.');
        } catch (InstallException $e) {
            $this->assertStringContainsString('appeared in the server root before the download started', $e->getMessage());
            $this->assertStringNotContainsString(self::FILE, $e->getMessage());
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

    public function test_a_download_wings_refuses_to_start_reports_its_message_without_the_url_or_file_name(): void
    {
        $files = $this->files();
        $files->startError = new RequestException('400', new PsrRequest('POST', 'http://node/api'), new PsrResponse(400, [], json_encode([
            'error' => 'Could not fetch ' . self::URL . ' into ' . self::FILE . ': destination not allowed.',
        ])));

        try {
            $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 1234);
            $this->fail('A refused download was not reported.');
        } catch (InstallException $e) {
            $this->assertSame(
                'The download could not be started on the node: Could not fetch the archive into the archive: destination not allowed.',
                $e->getMessage()
            );
        }
        $this->assertSame(['list /', 'pull'], $files->log);
    }

    public function test_a_start_without_a_download_id_is_reported(): void
    {
        foreach (['', '{}', '{"identifier":5}', '{"identifier":"../x"}', 'not json'] as $body) {
            $files = $this->files();
            $files->startBody = $body;
            try {
                $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 1234);
                $this->fail("A start answer of '$body' was accepted.");
            } catch (InstallException $e) {
                $this->assertSame('The node did not confirm the download. Please try again.', $e->getMessage());
            }
        }
    }

    public function test_a_download_past_the_deadline_is_cancelled_and_removed(): void
    {
        $files = $this->files();
        $files->pulledSize = 300; // the partial file Wings has written so far
        $files->endless = true;
        $start = $this->clock;

        try {
            $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 1234);
            $this->fail('A stuck download was not ended.');
        } catch (InstallException $e) {
            $this->assertSame(
                'The download did not finish within 30 minutes, so it was cancelled and the partial download was removed. '
                . 'Nothing was extracted. Please try again later.',
                $e->getMessage()
            );
        }
        $this->assertSame($start + WingsPackInstaller::DOWNLOAD_DEADLINE, $this->clock);
        $this->assertSame(['cancel', 'delete ' . self::FILE], array_slice($files->log, -2));
        $cancel = $files->pulls[array_key_last($files->pulls)];
        $this->assertSame(['DELETE', '/api/servers/00000000-0000-0000-0000-000000000001/files/pull/' . self::DOWNLOAD_ID], [$cancel['method'], $cancel['uri']]);
        $this->assertNotContains('decompress ' . self::FILE, $files->log);
        $this->assertSame([], $files->root);
    }

    public function test_the_deadline_is_thirty_minutes_and_polls_are_two_seconds_apart(): void
    {
        $this->assertSame(1800, WingsPackInstaller::DOWNLOAD_DEADLINE);
        $this->assertSame(2, WingsPackInstaller::POLL_SECONDS);

        $files = $this->files();
        $files->endless = true;
        try {
            $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 1234);
        } catch (InstallException $e) {
        }
        $this->assertSame(1800 / 2 - 1, count(array_keys($files->log, 'poll', true)));
    }

    public function test_a_node_that_stops_answering_ends_the_wait_and_deletes_nothing(): void
    {
        $files = $this->files();
        $files->pulledSize = 300;
        $files->endless = true;
        $files->pollFails = [false, true, true, true, true, true];

        try {
            $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 1234);
            $this->fail('Lost contact was not reported.');
        } catch (InstallException $e) {
            $this->assertStringStartsWith('Lost contact with the node during the download.', $e->getMessage());
        }
        $this->assertSame(['list /', 'pull', 'poll', 'poll', 'poll', 'poll', 'poll', 'poll'], $files->log);
        $this->assertCount(1, $files->root, 'Wings may still be writing the file; it is left alone.');
    }

    public function test_a_few_failed_progress_questions_do_not_end_the_wait(): void
    {
        $files = $this->files();
        $files->pulledSize = self::BIG;
        $files->progress = [0.1, 0.2, 0.3];
        $files->pollFails = [true, true, true, true, false, true, true, true, true, false];

        $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, self::BIG);

        $this->assertContains('decompress ' . self::FILE, $files->log);
    }

    public function test_a_failed_progress_question_still_sends_a_heartbeat_with_the_last_percent(): void
    {
        $files = $this->files();
        $files->pulledSize = self::BIG;
        $files->progress = [0.3, 0.6];
        $files->pollFails = [false, true, true, false];
        $steps = [];

        $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, self::BIG, function (string $step, ?int $percent) use (&$steps) {
            $steps[] = [$step, $percent];
        });

        $this->assertSame([['downloading', 0], ['downloading', 30], ['downloading', 30], ['downloading', 30], ['downloading', 60]], array_slice($steps, 0, 5));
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
                'The download is incomplete or has the wrong size, so it was removed and nothing was extracted. Please try again.',
                $e->getMessage()
            );
        }
        $this->assertSame(['list /', 'pull', 'poll', 'list /', 'delete ' . self::FILE], $files->log);
        $this->assertSame([], $files->root);
    }

    public function test_a_download_that_never_appears_is_reported(): void
    {
        $files = $this->files();
        $files->pulledSize = null;

        $this->expectExceptionMessage('The download failed on the node: the archive did not appear in the server root. Please try again.');
        $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 1234);
    }

    public function test_a_server_started_during_the_download_is_not_extracted_into(): void
    {
        $files = $this->files();
        $files->pulledSize = self::BIG;
        $files->progress = [0.5];

        try {
            $this->installer($files, $this->servers(['state' => 'running']))->pullAndExtract($this->server(), self::URL, self::FILE, self::BIG);
            $this->fail('Extraction into a running server was not refused.');
        } catch (InstallException $e) {
            $this->assertStringStartsWith('The server was started while the pack was downloading', $e->getMessage());
        }
        $this->assertSame(['list /', 'pull', 'poll', 'poll', 'list /', 'delete ' . self::FILE], $files->log);
        $this->assertSame([], $files->root);
    }

    public function test_a_failed_extraction_keeps_the_archive(): void
    {
        $files = $this->files();
        $files->pulledSize = 10;
        $files->decompressError = self::wingsError(400, ['error' => 'archive ' . self::FILE . ' is corrupt']);

        try {
            $this->installer($files)->pullAndExtract($this->server(), self::URL, self::FILE, 10);
            $this->fail('A failed extraction was not reported.');
        } catch (InstallException $e) {
            $this->assertSame('Extraction failed: archive the archive is corrupt The downloaded archive was kept in the '
                . 'server root; files extracted before the error also stay.', $e->getMessage());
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
            'The pack was installed, but the downloaded archive could not be removed from the server root (This file is '
            . 'on the egg\'s denylist.). Delete the .zip file in the Files tab.',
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

    public function test_scrub_removes_the_url_and_the_file_name_in_both_spellings(): void
    {
        $url = 'https://mediafilez.forgecdn.net/files/2002/100/Server%20Pack.zip';

        $this->assertSame(
            'x the archive y the archive z the archive',
            WingsPackInstaller::scrub("x $url y Server Pack.zip z Server%20Pack.zip", $url, 'Server Pack.zip')
        );
        $this->assertSame('nothing to do', WingsPackInstaller::scrub('nothing to do', '', ''));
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

    /** The size is not named: the warning is stored until the page reads it, and the size comes from CurseForge. */
    private static function smallWarning(): string
    {
        return "This server pack is very small (under 1 MiB), so it is probably only a starter that downloads the real server "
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
        $this->assertSame([self::smallWarning()], $this->installPack([self::file('startserver.sh'), self::file('server-setup-config.yaml')], 7806));
        $this->assertSame([self::smallWarning()], $this->installPack([self::file('start.sh')], 812));
        $this->assertSame([self::smallWarning()], $this->installPack([self::file('start.sh')], WingsPackInstaller::SMALL_PACK_BYTES - 1));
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
        $this->assertSame(self::smallWarning(), $warnings[0]);
        $this->assertSame(self::MANIFEST_WARNING, $warnings[1]);
        $this->assertStringContainsString('could not be removed from the server root (denied)', $warnings[2]);
    }

    public function test_a_root_that_cannot_be_listed_after_extraction_does_not_fail_the_install(): void
    {
        $files = $this->files();
        $files->listErrorAfterExtract = self::wingsError(500, ['error' => 'busy']);

        $warnings = $this->installPack([self::file('manifest.json')], 5000, $files);

        $this->assertSame([self::smallWarning()], $warnings, 'The size warning still comes; the manifest check is skipped.');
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
        $this->assertSame(['list /', 'pull', 'poll', 'list /', 'decompress ' . self::FILE], $files->log);
    }
}
