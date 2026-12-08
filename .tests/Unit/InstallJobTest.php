<?php

namespace ModpackInstaller\Tests;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\InstallJobStore;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ModpackInstallerController;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\WingsPackInstaller;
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
        $this->fakeInstallable();
        $this->controller()->install($this->request(self::INSTALL), self::server());
        $this->assertSame(600, InstallJobStore::FINISHED_TTL);

        $this->travel(599)->seconds();
        $this->assertIsArray(Cache::get(InstallJobStore::key(self::server())), 'Still there just before the TTL.');
        $this->travel(2)->seconds();
        $this->assertNull(Cache::get(InstallJobStore::key(self::server())), 'Gone after 10 minutes, unread.');
    }

    public function test_the_state_of_a_job_that_died_unread_expires_after_an_hour(): void
    {
        $this->fakeInstallable();
        $this->afterResponse->hold = true; // the job never runs: as if the process died right after the response
        $this->controller()->install($this->request(self::INSTALL), self::server());
        $this->assertSame(3600, InstallJobStore::RUNNING_TTL);
        $this->assertGreaterThan(ModpackInstallerController::INSTALL_LOCK_SECONDS, InstallJobStore::RUNNING_TTL);

        $this->travel(3599)->seconds();
        $this->assertIsArray(Cache::get(InstallJobStore::key(self::server())));
        $this->travel(2)->seconds();
        $this->assertNull(Cache::get(InstallJobStore::key(self::server())));
    }

    // ---- locks of a job that died ---------------------------------------------------------------------------------

    private function lockFree(string $name): bool
    {
        $lock = Cache::lock($name, 1);
        if (!$lock->get()) {
            return false;
        }
        $lock->release();

        return true;
    }

    public function test_the_locks_of_a_job_that_died_expire_on_their_own_even_if_nobody_reads_the_status(): void
    {
        $this->fakeInstallable();
        $server = self::server();
        $this->afterResponse->hold = true; // never runs, never releases
        $this->controller()->install($this->request(self::INSTALL), $server);

        $this->assertFalse($this->lockFree(ModpackInstallerController::installLockKey($server)));
        $this->assertFalse($this->lockFree(ModpackInstallerController::installSlotKey(0)));
        $this->travel(ModpackInstallerController::INSTALL_LOCK_SECONDS - 1)->seconds();
        $this->assertFalse($this->lockFree(ModpackInstallerController::installLockKey($server)));
        $this->travel(2)->seconds();
        $this->assertTrue($this->lockFree(ModpackInstallerController::installLockKey($server)));
        $this->assertTrue($this->lockFree(ModpackInstallerController::installSlotKey(0)));
    }

    public function test_stale_job_detection_releases_the_server_lock_and_the_slot_so_a_new_install_can_start(): void
    {
        $this->fakeInstallable();
        $server = self::server();
        $this->afterResponse->hold = true;
        $this->controller()->install($this->request(self::INSTALL), $server);
        $this->afterResponse->pending = []; // the process died: the job never runs and never releases anything

        $this->clock += InstallJobStore::STALE_SECONDS + 1;
        $status = $this->jobStatus($server);

        $this->assertSame('failed', $status['state']);
        $this->assertStringStartsWith('The install stopped unexpectedly on the panel.', $status['message']);
        $this->assertTrue($this->lockFree(ModpackInstallerController::installLockKey($server)), 'The server must not stay locked.');
        $this->assertTrue($this->lockFree(ModpackInstallerController::installSlotKey(0)), 'The slot must be free again.');
        $this->afterResponse->hold = false;
        $this->assertSame(202, $this->controller()->install($this->request(self::INSTALL), $server)->getStatusCode());
    }

    public function test_stale_job_detection_leaves_a_lock_alone_that_another_install_holds_now(): void
    {
        $this->fakeInstallable();
        $server = self::server();
        $this->afterResponse->hold = true;
        $this->controller()->install($this->request(self::INSTALL), $server);
        $this->afterResponse->pending = [];

        // The old locks expire, and a new install (by other means) holds the server lock with another owner.
        $this->travel(ModpackInstallerController::INSTALL_LOCK_SECONDS + 1)->seconds();
        $newLock = Cache::lock(ModpackInstallerController::installLockKey($server), 60);
        $this->assertTrue($newLock->get());

        $this->clock += InstallJobStore::STALE_SECONDS + 1;
        $this->jobStatus($server);

        $this->assertFalse($this->lockFree(ModpackInstallerController::installLockKey($server)), 'Another owner\'s lock was released.');
        $newLock->release();
    }

    public function test_a_live_job_keeps_its_locks_while_the_status_is_read(): void
    {
        $this->fakeInstallable();
        $server = self::server();
        $this->afterResponse->hold = true;
        $this->controller()->install($this->request(self::INSTALL), $server);

        $this->clock += InstallJobStore::STALE_SECONDS;
        $this->assertSame('running', $this->jobStatus($server)['state']);
        $this->assertFalse($this->lockFree(ModpackInstallerController::installLockKey($server)));
        $this->afterResponse->runPending();
        $this->assertTrue($this->lockFree(ModpackInstallerController::installLockKey($server)));
    }

    public function test_the_status_answer_never_includes_the_lock_tokens(): void
    {
        $this->fakeInstallable();
        $this->afterResponse->hold = true;
        $this->controller()->install($this->request(self::INSTALL), self::server());

        $answer = $this->controller()->installStatus($this->request([]), self::server())->getContent();

        $this->assertStringNotContainsString('locks', $answer);
        $this->assertStringNotContainsString('install-lock', $answer);
    }

    public function test_a_stored_lock_name_that_is_not_ours_is_never_released(): void
    {
        $server = self::server();
        $foreign = Cache::lock('some-other-extension:lock', 60);
        $this->assertTrue($foreign->get());
        // start() drops a foreign name...
        $this->jobs->start($server, 'aaaaaaaaaaaaaaaa', [['some-other-extension:lock', $foreign->owner()]]);
        $this->assertSame([], Cache::get(InstallJobStore::key($server))['locks']);
        // ...and take() refuses one that reached the cache some other way.
        Cache::put(InstallJobStore::key($server), [
            'id' => 'aaaaaaaaaaaaaaaa', 'state' => 'running', 'step' => 'downloading', 'percent' => 5, 'message' => null,
            'warnings' => [], 'startedAt' => $this->clock, 'updatedAt' => $this->clock,
            'locks' => [['some-other-extension:lock', $foreign->owner()]],
        ], 60);

        $this->clock += InstallJobStore::STALE_SECONDS + 1;
        $this->assertSame('failed', $this->jobStatus($server)['state']);

        $this->assertFalse($this->lockFree('some-other-extension:lock'));
        $foreign->release();
    }

    // ---- time limit ------------------------------------------------------------------------------------------------

    public function test_the_job_sets_a_time_limit_that_covers_the_longest_job(): void
    {
        // Longest successful job: list (15 s, the panel's Guzzle default), start (30 s), the download deadline plus one
        // poll that may overshoot it (2 s + 30 s), list + power state (15 s each), extraction, delete + list (15 s each).
        $worst = 15 + WingsPackInstaller::REQUEST_TIMEOUT + WingsPackInstaller::DOWNLOAD_DEADLINE
            + WingsPackInstaller::POLL_SECONDS + WingsPackInstaller::REQUEST_TIMEOUT + 15 + 15
            + WingsPackInstaller::EXTRACT_TIMEOUT + 15 + 15;
        $this->assertSame(2837, $worst);
        $this->assertGreaterThan($worst, ModpackInstallerController::JOB_TIME_LIMIT);
        $this->assertGreaterThanOrEqual(ModpackInstallerController::JOB_TIME_LIMIT, ModpackInstallerController::INSTALL_LOCK_SECONDS,
            'The locks must outlive a job that is still within its time limit.');
        $this->assertGreaterThan(WingsPackInstaller::EXTRACT_TIMEOUT, InstallJobStore::STALE_SECONDS_EXTRACTING);

        $this->fakeInstallable();
        $before = ini_get('max_execution_time');
        try {
            set_time_limit(0);
            $this->controller()->install($this->request(self::INSTALL), self::server());
            $this->assertSame('3000', ini_get('max_execution_time'), 'The job must set its own time limit when it starts.');
        } finally {
            set_time_limit((int) $before);
        }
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
        $this->assertSame(['id', 'state', 'step', 'percent', 'message', 'warnings', 'startedAt', 'updatedAt', 'locks'], array_keys($stored));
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
