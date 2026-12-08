<?php

namespace ModpackInstaller\Tests;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\InstallException;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ModpackInstallerController;
use Pterodactyl\Models\Server;

/**
 * The controller side of install robustness: no install into a running server, at most two installs on the
 * panel at once, sizes checked against what CurseForge lists, warnings passed on, thumbnails from CurseForge only.
 */
class InstallRobustnessTest extends ControllerTestCase
{
    private const INSTALL = ['mod_id' => 1001, 'server_pack_file_id' => 2002];

    private static function server(int $n): Server
    {
        $server = new Server();
        $server->uuid = sprintf('00000000-0000-0000-0000-%012d', $n);

        return $server;
    }

    private function slotsFree(): bool
    {
        for ($i = 0; $i < ModpackInstallerController::MAX_CONCURRENT_INSTALLS; $i++) {
            $probe = Cache::lock(ModpackInstallerController::installSlotKey($i), 5);
            if (!$probe->get()) {
                return false;
            }
            $probe->release();
        }

        return true;
    }

    // ---- server must be stopped ---------------------------------------------------------------------------------

    public function test_a_running_server_is_refused_before_anything_is_requested(): void
    {
        $this->fakeInstallable();
        foreach (['running', 'starting', 'stopping'] as $state) {
            $installer = new RecordingInstaller();
            $installer->state = $state;

            $response = $this->controller($installer)->install($this->request(self::INSTALL), self::server(1));

            $this->assertSame(422, $response->getStatusCode());
            $this->assertSame(
                "The server is $state. Stop it first (Console tab), then start the install again. Nothing was downloaded.",
                $this->body($response)['error']
            );
            $this->assertSame([], $installer->calls);
        }
        Http::assertNothingSent();
        $this->assertTrue($this->slotsFree());
    }

    public function test_an_unknown_power_state_is_refused_too(): void
    {
        $installer = new RecordingInstaller();
        $installer->state = 'unknown';

        $response = $this->controller($installer)->install($this->request(self::INSTALL), self::server(1));

        $this->assertSame('The server is not stopped. Stop it first (Console tab), then start the install again. Nothing was downloaded.', $this->body($response)['error']);
        Http::assertNothingSent();
    }

    public function test_a_node_that_cannot_report_its_state_stops_the_install(): void
    {
        $installer = new RecordingInstaller();
        $installer->stateFail = new InstallException('Could not check whether the server is running: node is down');

        $response = $this->controller($installer)->install($this->request(self::INSTALL), self::server(1));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Could not check whether the server is running: node is down', $this->body($response)['error']);
        $this->assertSame([], $installer->calls);
        Http::assertNothingSent();
    }

    public function test_a_stopped_server_installs(): void
    {
        $this->fakeInstallable();
        $installer = new RecordingInstaller();

        $response = $this->controller($installer)->install($this->request(self::INSTALL), self::server(1));

        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame(1, $installer->stateChecks);
        $this->assertCount(1, $installer->calls);
    }

    // ---- at most two installs on the panel ----------------------------------------------------------------------

    public function test_a_third_install_on_the_panel_waits_for_a_free_slot(): void
    {
        $this->fakeInstallable();
        $first = new RecordingInstaller();
        $second = new RecordingInstaller();
        $third = new RecordingInstaller();
        $thirdResponse = null;
        $sentBefore = null;
        $second->during = function () use (&$thirdResponse, &$sentBefore, $third) {
            $sentBefore = count($this->sent());
            $thirdResponse = $this->controller($third)->install($this->request(self::INSTALL), self::server(3));
        };
        $first->during = function () use ($second) {
            $this->assertSame(202, $this->controller($second)->install($this->request(self::INSTALL), self::server(2))->getStatusCode());
        };

        $this->assertSame(202, $this->controller($first)->install($this->request(self::INSTALL), self::server(1))->getStatusCode());

        $this->assertSame(422, $thirdResponse->getStatusCode());
        $this->assertSame('2 modpack installs are already running on this panel. Try again shortly.', $this->body($thirdResponse)['error']);
        $this->assertSame([], $third->calls);
        $this->assertSame(0, $third->stateChecks, 'A refused install must not even ask the node.');
        $this->assertCount($sentBefore, $this->sent(), 'A refused install must not call CurseForge.');

        // Both slots are free again, and the third server can install now.
        $this->assertTrue($this->slotsFree());
        $this->assertSame(202, $this->controller($third)->install($this->request(self::INSTALL), self::server(3))->getStatusCode());
    }

    public function test_a_busy_server_gets_its_own_message_even_when_the_panel_is_full(): void
    {
        $this->fakeInstallable();
        $first = new RecordingInstaller();
        $second = new RecordingInstaller();
        $again = null;
        $second->during = function () use (&$again) {
            $again = $this->controller()->install($this->request(self::INSTALL), self::server(1));
        };
        $first->during = function () use ($second) {
            $this->controller($second)->install($this->request(self::INSTALL), self::server(2));
        };

        $this->controller($first)->install($this->request(self::INSTALL), self::server(1));

        $this->assertStringContainsString('already running on this server', $this->body($again)['error']);
    }

    public function test_slots_are_freed_after_every_kind_of_failure(): void
    {
        $this->fakeInstallable();

        $running = new RecordingInstaller();
        $running->state = 'running';
        $this->controller($running)->install($this->request(self::INSTALL), self::server(1));
        $this->assertTrue($this->slotsFree(), 'after a running server');

        $failing = new RecordingInstaller();
        $failing->fail = new InstallException('Download failed: boom');
        $this->controller($failing)->install($this->request(self::INSTALL), self::server(1));
        $this->assertTrue($this->slotsFree(), 'after a failed download');

        $bug = new RecordingInstaller();
        $bug->fail = new \LogicException('bug');
        try {
            $this->controller($bug)->install($this->request(self::INSTALL), self::server(1));
        } catch (\LogicException $e) {
        }
        $this->assertTrue($this->slotsFree(), 'after an unexpected exception');

        Http::fake([self::API . '/*' => Http::response('', 429)]);
        $this->controller()->install($this->request(self::INSTALL), self::server(1));
        $this->assertTrue($this->slotsFree(), 'after a CurseForge refusal');
    }

    public function test_slot_names_hold_no_curseforge_data(): void
    {
        $this->assertSame(2, ModpackInstallerController::MAX_CONCURRENT_INSTALLS);
        $this->assertSame('modpackinstaller:install-slot:0', ModpackInstallerController::installSlotKey(0));
        $this->assertSame('modpackinstaller:install-slot:1', ModpackInstallerController::installSlotKey(1));
    }

    // ---- sizes ------------------------------------------------------------------------------------------------

    public function test_the_size_curseforge_lists_is_passed_to_the_node(): void
    {
        $this->fakeInstallable([], ['fileLength' => 1234], ['https://*.forgecdn.net/*' => Http::response('', 200, ['Content-Length' => '1234'])]);
        $installer = new RecordingInstaller();

        $this->assertSame(202, $this->controller($installer)->install($this->request(self::INSTALL), self::server(1))->getStatusCode());

        $this->assertSame([1234], $installer->expectedSizes);
    }

    public function test_a_cdn_size_that_differs_from_the_listed_size_is_refused_before_downloading(): void
    {
        $this->fakeInstallable([], ['fileLength' => 1234], ['https://*.forgecdn.net/*' => Http::response('', 200, ['Content-Length' => '999'])]);
        $installer = new RecordingInstaller();

        $response = $this->controller($installer)->install($this->request(self::INSTALL), self::server(1));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(
            'The CurseForge download server reports 999 bytes for this file, but CurseForge lists 1234 bytes. Nothing was '
            . 'downloaded. Please try again later.',
            $this->body($response)['error']
        );
        $this->assertSame([], $installer->calls);
    }

    public function test_a_cdn_without_content_length_still_installs_and_the_node_checks_the_size(): void
    {
        $this->fakeInstallable([], ['fileLength' => 1234]);
        $installer = new RecordingInstaller();

        $this->assertSame(202, $this->controller($installer)->install($this->request(self::INSTALL), self::server(1))->getStatusCode());
        $this->assertSame([1234], $installer->expectedSizes);
    }

    public function test_a_file_without_a_listed_size_is_not_size_checked(): void
    {
        // One fake for all cases (a second Http::fake() would not replace the first); the file changes per case.
        $file = [];
        Http::fake(function ($request) use (&$file) {
            $url = $request->url();
            if (str_contains($url, 'forgecdn.net')) {
                return Http::response('', 200, ['Content-Length' => '999']);
            }
            if (str_ends_with($url, '/v1/mods/1001/files/2002')) {
                return Http::response(['data' => self::serverPackFile($file)]);
            }

            return Http::response(['data' => self::mod()]);
        });
        foreach ([[], ['fileLength' => 0], ['fileLength' => 'abc'], ['fileLength' => -5], ['fileLength' => null]] as $override) {
            $file = $override;
            $installer = new RecordingInstaller();

            $this->assertSame(202, $this->controller($installer)->install($this->request(self::INSTALL), self::server(1))->getStatusCode());
            $this->assertSame([null], $installer->expectedSizes);
        }
    }

    // ---- warnings -----------------------------------------------------------------------------------------------

    public function test_warnings_from_the_node_reach_the_response(): void
    {
        $this->fakeInstallable();
        $installer = new RecordingInstaller();
        $installer->warnings = ['The pack was installed, but the downloaded archive x.zip could not be removed.'];

        $response = $this->controller($installer)->install($this->request(self::INSTALL), self::server(1));

        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame(['status' => 'started', 'file' => 'ServerPack-1.0.zip'], array_diff_key($this->body($response), ['jobId' => 1]));
        $status = $this->jobStatus(self::server(1));
        $this->assertSame('installed', $status['state']);
        $this->assertSame(['The pack was installed, but the downloaded archive x.zip could not be removed.'], $status['warnings']);
    }

    public function test_a_clean_install_has_an_empty_warning_list(): void
    {
        $this->fakeInstallable();

        $this->controller()->install($this->request(self::INSTALL), self::server(1));

        $this->assertSame([], $this->jobStatus(self::server(1))['warnings']);
    }

    // ---- thumbnails ---------------------------------------------------------------------------------------------

    public function test_thumbnails_are_only_passed_on_from_curseforge_hosts(): void
    {
        $cases = [
            'https://media.forgecdn.net/avatars/thumbnails/1/2/64/64/x.png' => 'https://media.forgecdn.net/avatars/thumbnails/1/2/64/64/x.png',
            'https://static-cdn.curseforge.com/x.png' => 'https://static-cdn.curseforge.com/x.png',
            'https://tracker.example.com/x.png' => null,
            'https://forgecdn.net.example.com/x.png' => null,
            'http://media.forgecdn.net/x.png' => null,
            'javascript:alert(1)' => null,
            '//media.forgecdn.net/x.png' => null,
        ];
        $current = '';
        Http::fake(function () use (&$current) {
            return Http::response(['data' => [self::mod(['logo' => ['thumbnailUrl' => $current]])]]);
        });
        foreach ($cases as $thumb => $expected) {
            $current = $thumb;

            $body = $this->body($this->controller()->search($this->request(['query' => 'abc']), self::server(1)));

            $this->assertSame($expected, $body['results'][0]['thumbnailUrl'], $thumb);
        }
    }
}
