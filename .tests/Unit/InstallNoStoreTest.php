<?php

namespace ModpackInstaller\Tests;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\InstallException;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ModpackInstallerController;
use Pterodactyl\Models\Server;

/**
 * Every /install answer carries Cache-Control: no-store, success and error alike: the success body holds the
 * CurseForge file name, and the API terms (3.1) forbid saving or caching API data.
 */
class InstallNoStoreTest extends ControllerTestCase
{
    private const INSTALL = ['mod_id' => 1001, 'server_pack_file_id' => 2002];

    private static function server(): Server
    {
        $server = new Server();
        $server->uuid = '00000000-0000-0000-0000-000000000042';

        return $server;
    }

    private function assertNoStore(JsonResponse $response, int $status): void
    {
        $this->assertSame($status, $response->getStatusCode());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_successful_install_is_not_stored(): void
    {
        $this->fakeInstallable();

        $response = $this->controller(new RecordingInstaller())->install($this->request(self::INSTALL), self::server());

        $this->assertSame('started', $this->body($response)['status']);
        $this->assertNoStore($response, 202);
    }

    public function test_a_busy_server_lock_is_not_stored(): void
    {
        $lock = Cache::lock(ModpackInstallerController::installLockKey(self::server()), 60);
        $this->assertTrue($lock->get());
        try {
            $response = $this->controller(new RecordingInstaller())->install($this->request(self::INSTALL), self::server());
            $this->assertNoStore($response, 422);
        } finally {
            $lock->release();
        }
    }

    public function test_full_install_slots_are_not_stored(): void
    {
        $slots = [];
        for ($i = 0; $i < ModpackInstallerController::MAX_CONCURRENT_INSTALLS; $i++) {
            $slots[$i] = Cache::lock(ModpackInstallerController::installSlotKey($i), 60);
            $this->assertTrue($slots[$i]->get());
        }
        try {
            $response = $this->controller(new RecordingInstaller())->install($this->request(self::INSTALL), self::server());
            $this->assertNoStore($response, 422);
        } finally {
            foreach ($slots as $slot) {
                $slot->release();
            }
        }
    }

    public function test_a_running_server_refusal_is_not_stored(): void
    {
        $installer = new RecordingInstaller();
        $installer->state = 'running';

        $this->assertNoStore($this->controller($installer)->install($this->request(self::INSTALL), self::server()), 422);
    }

    public function test_an_unreachable_node_is_not_stored(): void
    {
        $installer = new RecordingInstaller();
        $installer->stateFail = new InstallException('Could not check whether the server is running: node is down');

        $this->assertNoStore($this->controller($installer)->install($this->request(self::INSTALL), self::server()), 422);
    }

    public function test_a_failed_download_is_not_stored(): void
    {
        $this->fakeInstallable();
        $installer = new RecordingInstaller();
        $installer->fail = new InstallException('Download failed: node said no');

        $this->assertNoStore($this->controller($installer)->install($this->request(self::INSTALL), self::server()), 202);

        $status = $this->controller($installer)->installStatus($this->request([]), self::server());
        $this->assertSame('Download failed: node said no', $this->body($status)['message']);
        $this->assertNoStore($status, 200);
    }

    public function test_every_status_answer_is_not_stored(): void
    {
        $this->fakeInstallable();
        $this->afterResponse->hold = true;
        $this->controller()->install($this->request(self::INSTALL), self::server());

        $this->assertNoStore($this->controller()->installStatus($this->request([]), self::server()), 200); // running
        $this->afterResponse->runPending();
        $this->assertNoStore($this->controller()->installStatus($this->request([]), self::server()), 200); // finished
        $this->assertNoStore($this->controller()->installStatus($this->request([]), self::server()), 200); // none
    }
}
