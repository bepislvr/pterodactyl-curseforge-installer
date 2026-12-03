<?php

namespace ModpackInstaller\Tests;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\InstallException;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ModpackInstallerController;
use Pterodactyl\Models\Server;

/** One install per server at a time. */
class InstallLockTest extends ControllerTestCase
{
    private const INSTALL = ['mod_id' => 1001, 'server_pack_file_id' => 2002];

    private function isLocked(Server $server): bool
    {
        // A lock that can be taken was free; give it back at once.
        $probe = Cache::lock(ModpackInstallerController::installLockKey($server), 5);
        if ($probe->get()) {
            $probe->release();

            return false;
        }

        return true;
    }

    public function test_the_lock_name_is_made_of_the_server_uuid_only(): void
    {
        $server = new Server();
        $server->uuid = '11111111-2222-3333-4444-555555555555';

        $this->assertSame('modpackinstaller:install-lock:11111111-2222-3333-4444-555555555555', ModpackInstallerController::installLockKey($server));
        $this->assertSame(1800, ModpackInstallerController::INSTALL_LOCK_SECONDS);
    }

    public function test_a_second_install_on_the_same_server_is_refused_while_the_first_runs(): void
    {
        $this->fakeInstallable();
        $server = new Server();
        $first = new RecordingInstaller();
        $secondInstaller = new RecordingInstaller();
        $second = null;
        $sentBefore = null;
        $first->during = function () use (&$second, &$sentBefore, $secondInstaller, $server) {
            $this->assertTrue($this->isLocked($server));
            $sentBefore = count($this->sent());
            $second = $this->controller($secondInstaller)->install($this->request(self::INSTALL), $server);
        };

        $response = $this->controller($first)->install($this->request(self::INSTALL), $server);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(422, $second->getStatusCode());
        $this->assertSame(
            'An installation is already running on this server. Wait for it to finish, then check the Files tab.',
            $this->body($second)['error']
        );
        $this->assertSame([], $secondInstaller->calls);
        // The refused install made no CurseForge request at all.
        $this->assertCount($sentBefore, $this->sent());
    }

    public function test_another_server_is_not_affected(): void
    {
        $this->fakeInstallable();
        $server = new Server();
        $other = new Server();
        $other->uuid = '00000000-0000-0000-0000-000000000002';
        $first = new RecordingInstaller();
        $second = null;
        $first->during = function () use (&$second, $other) {
            $second = $this->controller()->install($this->request(self::INSTALL), $other);
        };

        $this->controller($first)->install($this->request(self::INSTALL), $server);

        $this->assertSame(200, $second->getStatusCode());
    }

    public function test_the_lock_is_released_after_a_successful_install(): void
    {
        $this->fakeInstallable();
        $server = new Server();

        $this->assertSame(200, $this->controller()->install($this->request(self::INSTALL), $server)->getStatusCode());
        $this->assertFalse($this->isLocked($server));
        $this->assertSame(200, $this->controller()->install($this->request(self::INSTALL), $server)->getStatusCode());
    }

    public function test_the_lock_is_released_when_curseforge_refuses(): void
    {
        Http::fake([self::API . '/*' => Http::response('', 429, ['Retry-After' => '10'])]);
        $server = new Server();

        $this->assertSame(422, $this->controller()->install($this->request(self::INSTALL), $server)->getStatusCode());
        $this->assertFalse($this->isLocked($server));
    }

    public function test_the_lock_is_released_when_the_node_fails(): void
    {
        $this->fakeInstallable();
        $server = new Server();
        $installer = new RecordingInstaller();
        $installer->fail = new InstallException('Download failed: boom');

        $response = $this->controller($installer)->install($this->request(self::INSTALL), $server);

        $this->assertSame('Download failed: boom', $this->body($response)['error']);
        $this->assertFalse($this->isLocked($server));
    }

    public function test_the_lock_is_released_when_something_unexpected_is_thrown(): void
    {
        $this->fakeInstallable();
        $server = new Server();
        $installer = new RecordingInstaller();
        $installer->fail = new \LogicException('bug');

        try {
            $this->controller($installer)->install($this->request(self::INSTALL), $server);
            $this->fail('The exception was swallowed.');
        } catch (\LogicException $e) {
            $this->assertFalse($this->isLocked($server));
        }
    }

    public function test_lookups_and_searches_are_not_blocked_by_a_running_install(): void
    {
        $this->fakeInstallable();
        $server = new Server();
        $installer = new RecordingInstaller();
        $statuses = [];
        $installer->during = function () use (&$statuses, $server) {
            $statuses[] = $this->controller()->search($this->request(['query' => 'abc']), $server)->getStatusCode();
            $statuses[] = $this->controller()->resolve($this->request(['query' => '1001']), $server)->getStatusCode();
        };

        $this->controller($installer)->install($this->request(self::INSTALL), $server);

        $this->assertSame([200, 200], $statuses);
    }

    public function test_no_lock_is_taken_without_permission(): void
    {
        $server = new Server();
        $request = $this->request(self::INSTALL);
        $request->setUserResolver(fn () => new class {
            public function can(string $permission, mixed $server): bool
            {
                return false;
            }
        });

        try {
            $this->controller()->install($request, $server);
            $this->fail('An install without file.create was not refused.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertFalse($this->isLocked($server));
        Http::assertNothingSent();
    }
}
