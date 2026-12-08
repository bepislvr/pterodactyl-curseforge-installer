<?php

namespace ModpackInstaller\Tests;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\CreateRunStore;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\CurseForgeClient;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\InstallException;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ModpackEgg;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ModpackInstallerController;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ServerCreationRun;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Admin\BlueprintAdminLibrary;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Client\BlueprintClientLibrary;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\FakeDb;

/**
 * Admin server creation (roadmap item 16): every refusal happens before a server exists, the server gets only our
 * own values, the run waits for the egg install, a failed run keeps the server and only then offers deletion.
 */
class ServerCreationTest extends ControllerTestCase
{
    private FakePanel $panel;
    private RecordingInstaller $installer;
    private FakeZipListing $zip;
    private CreateRunStore $runs;
    private int $clock = 1_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->panel = (new FakePanel())->withEgg();
        FakeDb::$data['modpackinstaller::' . ModpackEgg::SETTING] = 7;
        $this->installer = new RecordingInstaller();
        $this->installer->root = [['name' => 'startserver.sh', 'file' => true, 'directory' => false]];
        $this->zip = new FakeZipListing();
        $this->runs = new CreateRunStore();
        $this->runs->now = fn () => $this->clock;
    }

    private function creation(): ServerCreationRun
    {
        $run = new ServerCreationRun(
            new CurseForgeClient(new BlueprintClientLibrary()),
            $this->installer,
            $this->panel,
            $this->runs,
            $this->afterResponse,
            $this->zip,
            new ModpackEgg($this->panel, new BlueprintAdminLibrary()),
        );
        $run->now = fn () => $this->clock;
        $run->sleep = function (int $s) {
            $this->clock += $s;
        };

        return $run;
    }

    private static function input(array $overrides = []): array
    {
        return array_merge([
            'mod_id' => 1001, 'server_pack_file_id' => 2002, 'name' => 'My server', 'owner' => 'admin', 'node_id' => 1,
            'allocation_id' => 10, 'memory' => 6144, 'disk' => 20480, 'cpu' => 0,
            'image' => 'ghcr.io/pterodactyl/yolks:java_21', 'confirm_bootstrap' => false,
        ], $overrides);
    }

    private function curseForgeCalls(): int
    {
        return count(array_filter($this->sent(), fn ($r) => str_contains($r, 'api.curseforge.com')));
    }

    // ---- refusals before anything exists ------------------------------------------------------------------------

    public function test_an_allocation_on_another_node_is_refused_before_any_request(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        [$status, $body] = $this->creation()->start(self::input(['allocation_id' => 20]));

        $this->assertSame(422, $status);
        $this->assertSame('That allocation does not exist on the chosen node.', $body['error']);
        $this->assertSame([], $this->panel->created);
        $this->assertSame([], $this->sent());
    }

    public function test_a_used_or_unknown_allocation_is_refused(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        [$status, $body] = $this->creation()->start(self::input(['allocation_id' => 11]));
        $this->assertSame(422, $status);
        $this->assertSame('That allocation is already used by another server.', $body['error']);

        [$status, $body] = $this->creation()->start(self::input(['allocation_id' => 404]));
        $this->assertSame(422, $status);
        $this->assertSame('That allocation does not exist on the chosen node.', $body['error']);

        $this->assertSame([], $this->panel->created);
        $this->assertSame([], $this->sent());
    }

    public function test_unknown_owner_node_maintenance_blank_name_and_foreign_image_are_refused(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        $this->panel->nodes[1]['maintenance'] = true;
        $cases = [
            [['owner' => 'nobody'], 'No user with that username or e-mail address exists.'],
            [['node_id' => 9], 'That node does not exist.'],
            [[], 'That node is in maintenance mode.'],
            [['name' => '   '], 'Type a name for the server.'],
        ];
        foreach ($cases as [$in, $msg]) {
            [$status, $body] = $this->creation()->start(self::input($in));
            $this->assertSame([422, $msg], [$status, $body['error']]);
        }
        $this->panel->nodes[1]['maintenance'] = false;
        [$status, $body] = $this->creation()->start(self::input(['image' => 'evil/image:latest']));
        $this->assertSame([422, 'Choose one of the egg\'s Java images.'], [$status, $body['error']]);

        $this->assertSame([], $this->panel->created);
        $this->assertSame([], $this->sent());
    }

    public function test_without_the_imported_egg_nothing_happens_and_the_egg_is_not_imported(): void
    {
        unset(FakeDb::$data['modpackinstaller::' . ModpackEgg::SETTING]);
        [$status, $body] = $this->creation()->start(self::input());

        $this->assertSame(422, $status);
        $this->assertStringContainsString('Import the "Modpack server pack" egg first', $body['error']);
        $this->assertSame([], $this->panel->imports);
        $this->assertSame([], $this->panel->updates);
        $this->assertSame([], $this->panel->created);
    }

    public function test_an_egg_id_pointing_to_another_egg_counts_as_not_imported(): void
    {
        $this->panel->eggs[7]['name'] = 'Vanilla Minecraft';
        [$status] = $this->creation()->start(self::input());
        $this->assertSame(422, $status);
        $this->assertSame([], $this->panel->created);
    }

    // ---- pack types -----------------------------------------------------------------------------------------------

    public function test_a_manifest_format_pack_is_refused_before_the_server_is_created(): void
    {
        $this->fakeInstallable([], ['fileLength' => 184_729_659]);
        $this->zip->names = ['manifest.json', 'modlist.html', 'overrides/', 'overrides/config/a.toml'];

        [$status, $body] = $this->creation()->start(self::input());

        $this->assertSame(422, $status);
        $this->assertStringContainsString('client format', $body['error']);
        $this->assertStringContainsString('No server was created.', $body['error']);
        $this->assertSame([], $this->panel->created);
        $this->assertSame([], $this->installer->calls);
        $this->assertCount(1, $this->zip->urls);
        $this->assertStringStartsWith('https://edge.forgecdn.net/', $this->zip->urls[0]);
    }

    public function test_a_manifest_with_a_root_start_script_is_a_server_pack(): void
    {
        $this->fakeInstallable([], ['fileLength' => 200_000_000]);
        $this->zip->names = ['manifest.json', 'ServerStart.sh', 'mods/'];

        [$status] = $this->creation()->start(self::input());
        $this->assertSame(202, $status);
        $this->assertCount(1, $this->panel->created);
    }

    public function test_an_unreadable_archive_listing_does_not_refuse_and_says_so(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        foreach ([
            new InstallException('The CurseForge download server did not allow checking the pack\'s contents (HTTP 200), so it cannot be checked before creating the server. Nothing was created.'),
            new InstallException('The server pack\'s file list is too large to check.'),
            new InstallException('The server pack is not a readable zip archive.'),
            new \RuntimeException('anything else'),
        ] as $i => $failure) {
            $this->zip->fail = $failure;
            [$status, $body] = $this->creation()->start(self::input());

            $this->assertSame(202, $status, "case $i");
            $this->assertFalse($body['contentsChecked']);
            $this->assertStringContainsString('could not be checked before creating the server', $body['contentsNote']);
            $this->assertStringContainsString('offers to delete the server', $body['contentsNote']);
            $run = $this->runs->get($body['runId']);
            $this->assertFalse($run['contentsChecked']);
            $this->assertSame('done', $run['state'], 'A runnable pack still finishes normally.');
            $this->panel->allocations[10]['server_id'] = null;
        }
        $this->assertStringContainsString('(unexpected error)', $body['contentsNote']);
        $this->assertCount(4, $this->panel->created);
    }

    public function test_an_unchecked_manifest_pack_is_caught_after_the_install_and_offered_for_deletion(): void
    {
        $this->fakeInstallable([], ['fileLength' => 184_729_659]);
        $this->zip->fail = new InstallException('The server pack is not a readable zip archive.');
        $this->installer->root = [
            ['name' => 'manifest.json', 'file' => true, 'directory' => false],
            ['name' => 'modlist.html', 'file' => true, 'directory' => false],
            ['name' => 'overrides', 'file' => false, 'directory' => true],
        ];
        $this->installer->warnings = ['The server root has a manifest.json file but no start script (.sh, .bat or .cmd).'];

        [$status, $body] = $this->creation()->start(self::input());
        $this->assertSame(202, $status);
        $run = $this->runs->get($body['runId']);

        $this->assertSame('failed', $run['state']);
        $this->assertTrue($run['deletable']);
        $this->assertStringContainsString('it is in CurseForge\'s client format', $run['message']);
        $this->assertStringContainsString('delete it below', $run['message']);
        $this->assertNull($run['startScript']);
        $this->assertSame([], $this->panel->startScripts);
        $this->assertSame([], $this->panel->deleted, 'Never deleted automatically.');
        $this->assertLocksFree(101);

        [$status] = $this->creation()->deleteServer($body['runId'], 'My server');
        $this->assertSame(200, $status);
        $this->assertSame([101], $this->panel->deleted);
    }

    public function test_a_folder_named_like_a_script_does_not_hide_a_manifest_pack(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        $this->zip->fail = new InstallException('x');
        $this->installer->root = [['name' => 'manifest.json', 'file' => true, 'directory' => false], ['name' => 'start.sh', 'file' => false, 'directory' => true]];

        [, $body] = $this->creation()->start(self::input());
        $this->assertSame('failed', $this->runs->get($body['runId'])['state']);
    }

    public function test_a_manifest_next_to_a_start_script_after_the_install_is_fine(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        $this->zip->fail = new InstallException('x');
        $this->installer->root = [['name' => 'manifest.json', 'file' => true], ['name' => 'startserver.sh', 'file' => true]];

        [, $body] = $this->creation()->start(self::input());
        $run = $this->runs->get($body['runId']);
        $this->assertSame(['done', 'startserver.sh'], [$run['state'], $run['startScript']]);
    }

    public function test_a_bootstrap_pack_needs_the_admins_confirmation(): void
    {
        $this->fakeInstallable([], ['fileLength' => 7_806]);

        [$status, $body] = $this->creation()->start(self::input());
        $this->assertSame(422, $status);
        $this->assertTrue($body['needsBootstrapConfirm']);
        $this->assertStringContainsString('downloads the real server files from other websites', $body['error']);
        $this->assertSame([], $this->panel->created);

        [$status] = $this->creation()->start(self::input(['confirm_bootstrap' => true]));
        $this->assertSame(202, $status);
        $this->assertCount(1, $this->panel->created);
    }

    public function test_exactly_one_mebibyte_is_not_a_bootstrap_pack(): void
    {
        $this->fakeInstallable([], ['fileLength' => 1_048_576]);
        [$status] = $this->creation()->start(self::input());
        $this->assertSame(202, $status);
    }

    public function test_a_file_that_is_not_a_server_pack_is_refused_as_today(): void
    {
        $this->fakeInstallable([], ['isServerPack' => false]);
        [$status, $body] = $this->creation()->start(self::input());
        $this->assertSame(422, $status);
        $this->assertStringContainsString('is not a server pack', $body['error']);
        $this->assertSame([], $this->panel->created);
        $this->assertSame([], $this->zip->urls);
    }

    public function test_a_pack_whose_author_disabled_distribution_is_refused(): void
    {
        $this->fakeInstallable(['allowModDistribution' => false]);
        [$status, $body] = $this->creation()->start(self::input());
        $this->assertSame(422, $status);
        $this->assertTrue($body['distributionDisabled']);
        $this->assertSame([], $this->panel->created);
        $this->assertSame([], $this->zip->urls);
    }

    // ---- what the server gets -----------------------------------------------------------------------------------

    public function test_the_server_gets_only_the_admins_input_and_our_fixed_values(): void
    {
        $this->fakeInstallable(['name' => 'Pack Name', 'summary' => 'Pack summary'], ['fileLength' => 5_000_000, 'displayName' => 'Display']);

        [$status, $body] = $this->creation()->start(self::input(['name' => '  Typed name  ']));

        $this->assertSame(202, $status);
        $data = $this->panel->created[0];
        $this->assertSame('Typed name', $data['name']);
        $this->assertSame(ServerCreationRun::DESCRIPTION, $data['description']);
        $this->assertNull($data['external_id']);
        $this->assertSame(['START_SCRIPT' => ''], $data['environment']);
        $this->assertSame([7, 1, 1, 10, 1], [$data['egg_id'], $data['nest_id'], $data['node_id'], $data['allocation_id'], $data['owner_id']]);
        $this->assertSame('ghcr.io/pterodactyl/yolks:java_21', $data['image']);
        $this->assertFalse($data['start_on_completion']);
        $this->assertSame([6144, 20480, 0], [$data['memory'], $data['disk'], $data['cpu']]);
        $this->assertSame(['status' => 'started', 'runId' => $body['runId'], 'serverId' => 101, 'serverIdentifier' => '00000000',
            'contentsChecked' => true, 'contentsNote' => null], $body);
        $this->assertTrue($this->runs->get($body['runId'])['contentsChecked']);
    }

    public function test_the_egg_install_runs_and_the_server_is_never_started(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        $this->creation()->start(self::input());

        // skip_scripts false: the panel runs the egg's (empty) install, which is what the run waits for.
        $this->assertFalse($this->panel->created[0]['skip_scripts']);
        $this->assertFalse($this->panel->created[0]['start_on_completion']);
    }

    // ---- the run --------------------------------------------------------------------------------------------------

    public function test_a_run_waits_for_the_egg_install_then_installs_and_sets_the_single_start_script(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        $this->panel->states = [['installing', false], ['installing', false], [null, true]];

        [, $body] = $this->creation()->start(self::input());
        $run = $this->runs->get($body['runId']);

        $this->assertSame('done', $run['state']);
        $this->assertSame('startserver.sh', $run['startScript']);
        $this->assertSame([101 => 'startserver.sh'], $this->panel->startScripts);
        $this->assertStringContainsString('The server was not started', $run['message']);
        $this->assertStringContainsString('EULA', $run['message']);
        $this->assertFalse($run['deletable']);
        $this->assertSame(3, $this->panel->stateReads);
        $this->assertCount(1, $this->installer->calls);
        $this->assertSame([], $this->panel->deleted);
        $this->assertLocksFree(101);
    }

    public function test_no_or_several_start_scripts_leave_the_variable_empty_and_tell_the_admin(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        $cases = [
            [[], 'no known start script was found'],
            [[['name' => 'start.sh'], ['name' => 'run.sh']], '2 possible start scripts were found'],
            [[['name' => 'Install.sh'], ['name' => 'settings.sh'], ['name' => 'scripts', 'directory' => true, 'file' => false]], 'no known start script was found'],
            [[['name' => 'start.sh', 'directory' => true, 'file' => false]], 'no known start script was found'],
        ];
        foreach ($cases as $i => [$root, $text]) {
            $this->installer->root = $root;
            [, $body] = $this->creation()->start(self::input());
            $run = $this->runs->get($body['runId']);
            $this->assertSame('done', $run['state'], "case $i");
            $this->assertNull($run['startScript']);
            $this->assertStringContainsString($text, $run['message'], "case $i");
            $this->assertStringContainsString('Set "Start script"', $run['message']);
            $this->panel->allocations[10]['server_id'] = null;
        }
        $this->assertSame([], $this->panel->startScripts);
    }

    public function test_install_failed_stops_the_run_keeps_the_server_and_offers_deletion(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        $this->panel->states = [['installing', false], ['install_failed', false]];

        [, $body] = $this->creation()->start(self::input());
        $run = $this->runs->get($body['runId']);

        $this->assertSame('failed', $run['state']);
        $this->assertStringContainsString('egg install', $run['message']);
        $this->assertTrue($run['deletable']);
        $this->assertSame([], $this->installer->calls);
        $this->assertSame([], $this->panel->deleted, 'A failed run never deletes the server by itself.');
        $this->assertLocksFree(101);
    }

    public function test_still_installing_past_the_deadline_stops_the_run(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        $this->panel->states = [['installing', false]];

        $start = $this->clock;
        [, $body] = $this->creation()->start(self::input());
        $run = $this->runs->get($body['runId']);

        $this->assertSame('failed', $run['state']);
        $this->assertStringContainsString('still installing after 15 minutes', $run['message']);
        $this->assertTrue($run['deletable']);
        $this->assertGreaterThanOrEqual($start + ServerCreationRun::EGG_INSTALL_DEADLINE, $this->clock);
        $this->assertLessThan($start + ServerCreationRun::EGG_INSTALL_DEADLINE + 2 * ServerCreationRun::EGG_POLL_SECONDS, $this->clock);
        $this->assertSame([], $this->installer->calls);
        $this->assertSame([], $this->panel->deleted);
    }

    public function test_a_failed_pack_install_keeps_the_server_with_a_scrubbed_message(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000, 'fileName' => 'Secret-Pack.zip', 'downloadUrl' => 'https://edge.forgecdn.net/files/1/2/Secret-Pack.zip']);
        $this->installer->fail = new InstallException('Download failed for Secret-Pack.zip from https://edge.forgecdn.net/files/1/2/Secret-Pack.zip');

        [, $body] = $this->creation()->start(self::input());
        $run = $this->runs->get($body['runId']);

        $this->assertSame('failed', $run['state']);
        $this->assertTrue($run['deletable']);
        $this->assertStringNotContainsString('Secret-Pack', serialize($run));
        $this->assertStringNotContainsString('forgecdn', serialize($run));
        $this->assertSame([], $this->panel->deleted);
        $this->assertLocksFree(101);
    }

    public function test_a_server_started_during_the_wait_is_not_touched(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        $this->installer->state = 'running';

        [, $body] = $this->creation()->start(self::input());
        $run = $this->runs->get($body['runId']);
        $this->assertSame('failed', $run['state']);
        $this->assertStringContainsString('The server is running', $run['message']);
        $this->assertSame([], $this->installer->calls);
    }

    public function test_progress_is_reported_while_the_run_is_held(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        $this->afterResponse->hold = true;

        [$status, $body] = $this->creation()->start(self::input());
        $this->assertSame(202, $status);
        $run = $this->runs->get($body['runId']);
        $this->assertSame(['running', 'waiting_for_egg_install', false], [$run['state'], $run['step'], $run['deletable']]);
        $this->assertSame('ghcr.io/pterodactyl/yolks:java_21', $run['image']);

        $this->afterResponse->runPending();
        $this->assertSame('done', $this->runs->get($body['runId'])['state']);
    }

    public function test_the_panel_wide_cap_is_shared_with_server_page_installs(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        for ($i = 0; $i < ModpackInstallerController::MAX_CONCURRENT_INSTALLS; $i++) {
            Cache::lock(ModpackInstallerController::installSlotKey($i), 60)->get();
        }
        [$status, $body] = $this->creation()->start(self::input());
        $this->assertSame(422, $status);
        $this->assertStringContainsString('already running on this panel', $body['error']);
        $this->assertSame([], $this->sent());
        $this->assertSame([], $this->panel->created);
    }

    public function test_a_refusal_after_the_slot_was_taken_releases_it(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        $this->zip->names = ['manifest.json'];
        $this->creation()->start(self::input());
        for ($i = 0; $i < ModpackInstallerController::MAX_CONCURRENT_INSTALLS; $i++) {
            $this->assertTrue(Cache::lock(ModpackInstallerController::installSlotKey($i), 1)->get(), "slot $i free");
        }
    }

    public function test_a_stale_run_releases_its_locks_and_becomes_deletable(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        $this->afterResponse->hold = true;
        [, $body] = $this->creation()->start(self::input());
        $this->assertFalse(Cache::lock('modpackinstaller:install-lock:' . $this->panel->servers[101]['uuid'], 1)->get());

        $this->clock += CreateRunStore::STALE_SECONDS + 1;
        $run = $this->runs->get($body['runId']);
        $this->assertSame(['failed', true], [$run['state'], $run['deletable']]);
        $this->assertLocksFree(101);
    }

    public function test_the_run_time_limit_covers_the_egg_wait_and_the_longest_install(): void
    {
        $this->assertGreaterThanOrEqual(ServerCreationRun::EGG_INSTALL_DEADLINE + 2837, ServerCreationRun::RUN_TIME_LIMIT);
        $this->assertGreaterThan(ServerCreationRun::RUN_TIME_LIMIT, CreateRunStore::RUNNING_TTL);
    }

    // ---- the delete button --------------------------------------------------------------------------------------

    private function failedRun(): string
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        $this->panel->states = [['install_failed', false]];
        [, $body] = $this->creation()->start(self::input(['name' => 'Doomed']));

        return $body['runId'];
    }

    public function test_delete_needs_the_exact_name_and_then_deletes_only_that_server(): void
    {
        $runId = $this->failedRun();

        [$status, $body] = $this->creation()->deleteServer($runId, 'doomed');
        $this->assertSame([422, 'Type the server\'s exact name to confirm.'], [$status, $body['error']]);
        $this->assertSame([], $this->panel->deleted);

        [$status, $body] = $this->creation()->deleteServer($runId, ' Doomed ');
        $this->assertSame([200, ['deleted' => true]], [$status, $body]);
        $this->assertSame([101], $this->panel->deleted);
        $this->assertNull($this->runs->get($runId));

        [$status] = $this->creation()->deleteServer($runId, 'Doomed');
        $this->assertSame(422, $status);
        $this->assertSame([101], $this->panel->deleted);
    }

    public function test_delete_is_refused_for_a_successful_or_running_run(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        [, $done] = $this->creation()->start(self::input(['name' => 'Good']));
        [$status, $body] = $this->creation()->deleteServer($done['runId'], 'Good');
        $this->assertSame([422, 'Only a server whose run failed can be deleted here.'], [$status, $body['error']]);

        $this->panel->allocations[10]['server_id'] = null;
        $this->afterResponse->hold = true;
        [, $running] = $this->creation()->start(self::input(['name' => 'Busy']));
        [$status] = $this->creation()->deleteServer($running['runId'], 'Busy');
        $this->assertSame(422, $status);

        [$status, $body] = $this->creation()->deleteServer('0123456789abcdef', 'Good');
        $this->assertSame(422, $status);
        $this->assertStringContainsString('no longer known', $body['error']);
        $this->assertSame([], $this->panel->deleted);
    }

    public function test_delete_failure_on_the_panel_keeps_the_run(): void
    {
        $runId = $this->failedRun();
        $this->panel->deleteFail = new \RuntimeException('node down');
        [$status, $body] = $this->creation()->deleteServer($runId, 'Doomed');
        $this->assertSame(422, $status);
        $this->assertStringContainsString('could not delete', $body['error']);
        $this->assertNotNull($this->runs->get($runId));
    }

    public function test_a_failed_creation_on_the_panel_creates_nothing_and_frees_the_slot(): void
    {
        $this->fakeInstallable([], ['fileLength' => 5_000_000]);
        $this->panel->createFail = new \RuntimeException('Wings said no');
        [$status, $body] = $this->creation()->start(self::input());
        $this->assertSame([422, 'The panel could not create the server.'], [$status, $body['error']]);
        $this->assertTrue(Cache::lock(ModpackInstallerController::installSlotKey(0), 1)->get());
    }

    private function assertLocksFree(int $serverId): void
    {
        $server = Cache::lock('modpackinstaller:install-lock:' . $this->panel->servers[$serverId]['uuid'], 1);
        $this->assertTrue($server->get(), 'server lock free');
        $server->release();
        for ($i = 0; $i < ModpackInstallerController::MAX_CONCURRENT_INSTALLS; $i++) {
            $lock = Cache::lock(ModpackInstallerController::installSlotKey($i), 1);
            $this->assertTrue($lock->get(), "slot $i free");
            $lock->release();
        }
    }
}
