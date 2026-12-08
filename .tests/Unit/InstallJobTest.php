<?php

namespace ModpackInstaller\Tests;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\InstallJobStore;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ModpackInstallerController;
use Pterodactyl\Models\Server;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The background install: the job state and its lifecycle, the status endpoint, the egg-install refusal, and the
 * panel-wide cap while jobs run after their responses.
 */
class InstallJobTest extends ControllerTestCase
{
    private const INSTALL = ['mod_id' => 1001, 'server_pack_file_id' => 2002];

    private int $clock = 1_800_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->jobs->now = fn (): int => $this->clock;
    }

    private static function server(int $n = 1): Server
    {
        $server = new Server();
        $server->uuid = sprintf('00000000-0000-0000-0000-%012d', $n);

        return $server;
    }

    private function denied(): \Illuminate\Http\Request
    {
        $request = $this->request([]);
        $request->setUserResolver(fn () => new class {
            public function can(string $permission, mixed $server): bool
            {
                return false;
            }
        });

        return $request;
    }

    // ---- states ------------------------------------------------------------------------------------------------

    public function test_no_job_reports_none(): void
    {
        $this->assertSame(['state' => 'none'], $this->jobStatus(self::server()));
    }

    public function test_a_started_job_is_running_until_it_has_run(): void
    {
        $this->fakeInstallable();
        $this->afterResponse->hold = true;

        $started = $this->body($this->controller()->install($this->request(self::INSTALL), self::server()));
        $status = $this->jobStatus(self::server());

        $this->assertSame($started['jobId'], $status['jobId']);
        $this->assertSame(['running', 'starting', null, null, []], [$status['state'], $status['step'], $status['percent'], $status['message'], $status['warnings']]);
        $this->assertSame($this->clock, $status['startedAt']);
        $this->assertSame('running', $this->jobStatus(self::server())['state'], 'A running job stays readable.');
    }

    public function test_each_step_is_visible_while_the_job_runs(): void
    {
        $this->fakeInstallable();
        $installer = new RecordingInstaller();
        $seen = [];
        // RecordingInstaller reports all its steps, then calls `during`.
        $installer->during = function () use (&$seen) {
            $seen[] = $this->jobStatus(self::server());
        };

        $this->controller($installer)->install($this->request(self::INSTALL), self::server());

        $this->assertSame(['running', 'cleaning_up', null], [$seen[0]['state'], $seen[0]['step'], $seen[0]['percent']]);
    }

    public function test_progress_steps_are_recorded_in_order(): void
    {
        $server = self::server();
        $this->jobs->start($server, 'aaaaaaaaaaaaaaaa');
        $seen = [];
        foreach ([['downloading', 0], ['downloading', 42], ['downloading', 140], ['verifying', null], ['extracting', null], ['cleaning_up', null]] as [$step, $percent]) {
            $this->jobs->progress($server, 'aaaaaaaaaaaaaaaa', $step, $percent);
            $job = $this->jobs->take($server);
            $seen[] = [$job['step'], $job['percent']];
        }

        $this->assertSame([['downloading', 0], ['downloading', 42], ['downloading', 100], ['verifying', null], ['extracting', null], ['cleaning_up', null]], $seen);
    }

    public function test_an_unknown_step_is_not_recorded(): void
    {
        $server = self::server();
        $this->jobs->start($server, 'aaaaaaaaaaaaaaaa');
        $this->jobs->progress($server, 'aaaaaaaaaaaaaaaa', 'CANARY-FILE-ab12.zip', 5);

        $this->assertSame('starting', $this->jobs->take($server)['step']);
    }

    public function test_an_installed_job_is_reported_once_with_its_warnings_and_then_deleted(): void
    {
        $this->fakeInstallable();
        $installer = new RecordingInstaller();
        $installer->warnings = ['The server root has a manifest.json file but no start script.'];

        $this->controller($installer)->install($this->request(self::INSTALL), self::server());

        $status = $this->jobStatus(self::server());
        $this->assertSame(['installed', 'done', null], [$status['state'], $status['step'], $status['message']]);
        $this->assertSame(['The server root has a manifest.json file but no start script.'], $status['warnings']);
        $this->assertNull(Cache::get(InstallJobStore::key(self::server())));
        $this->assertSame(['state' => 'none'], $this->jobStatus(self::server()));
    }

    public function test_a_failed_job_is_reported_once_and_then_deleted(): void
    {
        $this->fakeInstallable();
        $installer = new RecordingInstaller();
        $installer->fail = new \Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\InstallException('The download did not finish within 30 minutes.');

        $this->controller($installer)->install($this->request(self::INSTALL), self::server());

        $status = $this->jobStatus(self::server());
        $this->assertSame(['failed', 'done', 'The download did not finish within 30 minutes.', []], [$status['state'], $status['step'], $status['message'], $status['warnings']]);
        $this->assertSame(['state' => 'none'], $this->jobStatus(self::server()));
    }

    public function test_an_unread_result_expires_after_ten_minutes(): void
    {
        $this->assertSame(600, InstallJobStore::FINISHED_TTL);
        $this->assertGreaterThan(ModpackInstallerController::INSTALL_LOCK_SECONDS, InstallJobStore::RUNNING_TTL);
    }

    // ---- lost heartbeat ----------------------------------------------------------------------------------------

    public function test_a_job_without_a_heartbeat_for_two_minutes_is_reported_as_stopped_and_deleted(): void
    {
        $server = self::server();
        $this->jobs->start($server, 'aaaaaaaaaaaaaaaa');
        $this->jobs->progress($server, 'aaaaaaaaaaaaaaaa', 'downloading', 10);

        $this->clock += InstallJobStore::STALE_SECONDS;
        $this->assertSame('running', $this->jobStatus($server)['state'], 'Exactly at the limit it still counts as alive.');

        $this->clock += 1;
        $status = $this->jobStatus($server);
        $this->assertSame('failed', $status['state']);
        $this->assertStringStartsWith('The install stopped unexpectedly on the panel.', $status['message']);
        $this->assertSame(['state' => 'none'], $this->jobStatus($server));
    }

    public function test_extraction_gets_sixteen_minutes_without_a_heartbeat(): void
    {
        $server = self::server();
        $this->jobs->start($server, 'aaaaaaaaaaaaaaaa');
        $this->jobs->progress($server, 'aaaaaaaaaaaaaaaa', 'extracting', null);

        $this->clock += InstallJobStore::STALE_SECONDS_EXTRACTING;
        $this->assertSame('running', $this->jobStatus($server)['state']);
        $this->clock += 1;
        $this->assertSame('failed', $this->jobStatus($server)['state']);
        $this->assertSame(960, InstallJobStore::STALE_SECONDS_EXTRACTING);
    }

    public function test_a_late_update_from_an_old_job_does_not_overwrite_a_newer_one(): void
    {
        $server = self::server();
        $this->jobs->start($server, 'aaaaaaaaaaaaaaaa');
        $this->jobs->start($server, 'bbbbbbbbbbbbbbbb');

        $this->jobs->progress($server, 'aaaaaaaaaaaaaaaa', 'extracting', null);
        $this->jobs->finish($server, 'aaaaaaaaaaaaaaaa', InstallJobStore::INSTALLED, null);

        $job = $this->jobs->take($server);
        $this->assertSame(['bbbbbbbbbbbbbbbb', 'running', 'starting'], [$job['id'], $job['state'], $job['step']]);
    }

    public function test_only_the_known_fields_are_ever_written(): void
    {
        $server = self::server();
        $this->jobs->start($server, 'aaaaaaaaaaaaaaaa');
        $this->jobs->progress($server, 'aaaaaaaaaaaaaaaa', 'downloading', 3);
        $this->jobs->finish($server, 'aaaaaaaaaaaaaaaa', InstallJobStore::FAILED, 'x', ['w', 5, null]);

        $stored = Cache::get(InstallJobStore::key($server));
        $this->assertSame(['id', 'state', 'step', 'percent', 'message', 'warnings', 'startedAt', 'updatedAt'], array_keys($stored));
        $this->assertSame(['w'], $stored['warnings']);
        $this->assertSame('modpackinstaller:job:00000000-0000-0000-0000-000000000001', InstallJobStore::key($server));
    }

    // ---- egg install -------------------------------------------------------------------------------------------

    public function test_a_server_whose_egg_install_is_running_is_refused_before_anything_else(): void
    {
        $this->fakeInstallable();
        $server = self::server();
        $server->status = 'installing';
        $installer = new RecordingInstaller();

        $response = $this->controller($installer)->install($this->request(self::INSTALL), $server);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('The panel is still installing this server (egg install). Wait until it has finished, then try again.', $this->body($response)['error']);
        $this->assertSame(0, $installer->stateChecks, 'Wings reports such a server as offline, so it must not be asked.');
        $this->assertSame([], $installer->calls);
        $this->assertSame([], $this->sent(), 'No CurseForge request.');
        $lock = Cache::lock(ModpackInstallerController::installLockKey($server), 1);
        $this->assertTrue($lock->get(), 'No lock may be left behind.');
        $lock->release();
        $this->assertSame(['state' => 'none'], $this->jobStatus($server));
    }

    public function test_a_server_whose_egg_install_failed_is_refused_too(): void
    {
        $server = self::server();
        $server->status = 'install_failed';
        $installer = new RecordingInstaller();

        $response = $this->controller($installer)->install($this->request(self::INSTALL), $server);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Reinstall the server first', $this->body($response)['error']);
        $this->assertSame([], $this->sent());
    }

    public function test_an_installed_or_suspended_status_is_left_to_the_other_checks(): void
    {
        $this->fakeInstallable();
        foreach ([null, 'restoring_backup'] as $i => $status) {
            $server = self::server(10 + $i);
            $server->status = $status;
            $this->assertSame(202, $this->controller()->install($this->request(self::INSTALL), $server)->getStatusCode(), var_export($status, true));
        }
    }

    // ---- status endpoint access ----------------------------------------------------------------------------------

    public function test_the_status_endpoint_requires_file_create_and_reads_nothing_without_it(): void
    {
        $server = self::server();
        $this->jobs->start($server, 'aaaaaaaaaaaaaaaa');
        $this->jobs->finish($server, 'aaaaaaaaaaaaaaaa', InstallJobStore::INSTALLED, null);

        try {
            $this->controller()->installStatus($this->denied(), $server);
            $this->fail('A status read without file.create was not refused.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame('installed', $this->jobStatus($server)['state'], 'A refused read must not consume the result.');
    }

    public function test_the_status_of_one_server_is_not_visible_on_another(): void
    {
        $this->jobs->start(self::server(1), 'aaaaaaaaaaaaaaaa');

        $this->assertSame(['state' => 'none'], $this->jobStatus(self::server(2)));
        $this->assertSame('running', $this->jobStatus(self::server(1))['state']);
    }

    public function test_the_status_endpoint_makes_no_outside_request(): void
    {
        $server = self::server();
        $installer = new RecordingInstaller();
        $this->jobs->start($server, 'aaaaaaaaaaaaaaaa');

        $this->controller($installer)->installStatus($this->request([]), $server);

        $this->assertSame([], $this->sent());
        $this->assertSame(0, $installer->stateChecks);
        $this->assertSame([], $installer->calls);
    }

    // ---- cap and lock while jobs run after their responses -------------------------------------------------------

    public function test_two_running_jobs_fill_the_panel_and_a_third_install_is_refused_until_one_ends(): void
    {
        $this->fakeInstallable();
        $this->afterResponse->hold = true;

        $this->assertSame(202, $this->controller()->install($this->request(self::INSTALL), self::server(1))->getStatusCode());
        $this->assertSame(202, $this->controller()->install($this->request(self::INSTALL), self::server(2))->getStatusCode());
        $sent = count($this->sent());
        $third = new RecordingInstaller();
        $refused = $this->controller($third)->install($this->request(self::INSTALL), self::server(3));

        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame('2 modpack installs are already running on this panel. Try again shortly.', $this->body($refused)['error']);
        $this->assertSame(0, $third->stateChecks);
        $this->assertCount($sent, $this->sent());

        $this->afterResponse->runPending();
        $this->assertSame(202, $this->controller()->install($this->request(self::INSTALL), self::server(3))->getStatusCode());
    }

    public function test_the_job_is_scheduled_only_after_every_check_has_passed(): void
    {
        $this->fakeInstallable();
        $installer = new RecordingInstaller();
        $installer->state = 'running';
        $this->afterResponse->hold = true;

        $this->controller($installer)->install($this->request(self::INSTALL), self::server());

        $this->assertSame([], $this->afterResponse->pending);
        $this->assertSame(['state' => 'none'], $this->jobStatus(self::server()));
    }
}
