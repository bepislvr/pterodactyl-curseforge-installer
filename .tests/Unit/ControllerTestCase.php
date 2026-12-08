<?php

namespace ModpackInstaller\Tests;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\CurseForgeClient;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\InstallJobStore;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ModpackInstallerController;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Client\BlueprintClientLibrary;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\FakeDb;
use Pterodactyl\Models\Server;

/**
 * Shared set-up for tests that drive the controller with a faked CurseForge API and a recording stand-in for
 * Wings. All HTTP is faked; preventStrayRequests() fails the test on any real request.
 */
abstract class ControllerTestCase extends TestCase
{
    use StoredKey;

    protected const API = 'https://api.curseforge.com';
    protected const KEY = 'test-key';

    protected function getEnvironmentSetUp($app): void
    {
        // In memory only; the array store supports locks.
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.key', self::testAppKey());
    }

    protected function setUp(): void
    {
        parent::setUp();
        FakeDb::$data = [];
        $this->seedEncryptedKey(static::KEY);
        $this->afterResponse = new DeferredAfterResponse();
        $this->jobs = new InstallJobStore();
        Http::preventStrayRequests();
    }

    protected static function mod(array $overrides = []): array
    {
        return array_merge([
            'id' => 1001, 'gameId' => 432, 'classId' => 4471, 'name' => 'Test Pack', 'slug' => 'test-pack',
            'summary' => 'A pack.', 'links' => ['websiteUrl' => 'https://www.curseforge.com/minecraft/modpacks/test-pack'],
            'authors' => [['id' => 5, 'name' => 'Someone']], 'downloadCount' => 10, 'allowModDistribution' => true,
            'latestFiles' => [['id' => 2001, 'serverPackFileId' => 2002]],
        ], $overrides);
    }

    protected static function serverPackFile(array $overrides = []): array
    {
        return array_merge([
            'id' => 2002, 'modId' => 1001, 'displayName' => 'Server Pack 1.0', 'fileName' => 'ServerPack-1.0.zip',
            'isServerPack' => true, 'isAvailable' => true,
            'downloadUrl' => 'https://edge.forgecdn.net/files/2002/100/ServerPack-1.0.zip',
        ], $overrides);
    }

    /** A client file that points to a server pack, as it appears in a project's file list. */
    protected static function listedFile(int $id, array $overrides = []): array
    {
        return array_merge([
            'id' => $id, 'modId' => 1001, 'displayName' => "Pack build $id", 'fileName' => "pack-$id.zip",
            'fileDate' => sprintf('2026-01-01T00:%02d:%02dZ', intdiv($id % 3600, 60), $id % 60),
            'gameVersions' => ['1.20.1', 'Forge'], 'isAvailable' => true, 'serverPackFileId' => $id + 100000,
        ], $overrides);
    }

    /** Fake API for project 1001 and its server pack file 2002, and a CDN that answers 200. */
    protected function fakeInstallable(array $modOverrides = [], array $fileOverrides = [], array $extra = []): void
    {
        Http::fake($extra + [
            self::API . '/v1/mods/1001/files/2002' => Http::response(['data' => self::serverPackFile($fileOverrides)]),
            self::API . '/v1/mods/1001/files*' => Http::response(['data' => [self::listedFile(2001, ['serverPackFileId' => 2002])]]),
            self::API . '/v1/mods/1001' => Http::response(['data' => self::mod($modOverrides)]),
            self::API . '/v1/mods/search*' => Http::response(['data' => [self::mod($modOverrides)]]),
            'https://*.forgecdn.net/*' => Http::response('', 200),
        ]);
    }

    /** Runs (or holds) the install jobs of the controllers this test builds. */
    protected DeferredAfterResponse $afterResponse;

    protected InstallJobStore $jobs;

    protected function controller(?RecordingInstaller $installer = null): ModpackInstallerController
    {
        return new ModpackInstallerController(
            new CurseForgeClient(new BlueprintClientLibrary()),
            $installer ?? new RecordingInstaller(),
            $this->jobs,
            $this->afterResponse
        );
    }

    /** GET .../install/status for this server, as the page polls it. */
    protected function jobStatus(Server $server, ?RecordingInstaller $installer = null): array
    {
        return $this->body($this->controller($installer)->installStatus($this->request([]), $server));
    }

    protected function request(array $body): Request
    {
        $request = Request::create('/api/client/extensions/modpackinstaller/servers/x/any', 'POST', $body);
        $request->setUserResolver(fn () => new class {
            public function can(string $permission, mixed $server): bool
            {
                return $permission === 'file.create';
            }
        });

        return $request;
    }

    protected function body(JsonResponse $response): array
    {
        return $response->getData(true);
    }

    /** Requests sent so far, as "METHOD url". */
    protected function sent(): array
    {
        return Http::recorded()->map(fn ($pair) => $pair[0]->method() . ' ' . $pair[0]->url())->all();
    }
}
